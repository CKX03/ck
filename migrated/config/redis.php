<?php
declare(strict_types=1);

/**
 * Redis cache layer (Predis client - pure PHP, installed by Composer, no PHP extension needed).
 *
 * Settings (env / .env, all optional):
 *   REDIS_ENABLED   true|false   (default true)
 *   REDIS_HOST      default 127.0.0.1   (Docker: "redis")
 *   REDIS_PORT      default 6379
 *   REDIS_PASSWORD  default empty
 *   REDIS_DB        default 0
 *
 * Design rules (CLAUDE.md / docs/architecture.md):
 *  - Multi-tenant isolation: every key embeds the tenant id ("medcare:t{tenant}:...").
 *  - PII: callers cache only short-lived result sets; keywords are hashed in keys and
 *    nothing here ever logs cached values or keys.
 *  - Fail-open: if Redis is disabled/unreachable/not installed, every helper falls back to
 *    the loader (the database), so the app and the pre-launch tests keep working.
 *  - Invalidation uses a per-tenant, per-entity version counter instead of key scans:
 *    writers call cache_bump_version(); readers embed the version in their keys.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

$__autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($__autoload)) {
    require_once $__autoload;
}
unset($__autoload);

define('REDIS_ENABLED', filter_var(env_string('REDIS_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN));
define('REDIS_HOST', env_string('REDIS_HOST', '127.0.0.1'));
define('REDIS_PORT', (int) env_string('REDIS_PORT', '6379'));
define('REDIS_PASSWORD', env_string('REDIS_PASSWORD'));
define('REDIS_DB', (int) env_string('REDIS_DB', '0'));

define('CACHE_PREFIX', 'medcare:');
define('CACHE_TTL_PATIENT_SEARCH', 60);  // seconds; short because results contain PII
define('CACHE_TTL_INVOICE_LIST', 60);

/**
 * Shared Predis client, or null when caching is unavailable.
 * A failed attempt is remembered so a down server costs at most one timeout per request.
 */
function redis_client(): ?Predis\Client
{
    static $client = null;
    static $failed = false;

    if ($client instanceof Predis\Client) {
        return $client;
    }
    if ($failed || !REDIS_ENABLED || !class_exists(Predis\Client::class)) {
        return null;
    }

    // Circuit breaker: while Redis is known to be down, skip the connect attempt (and its
    // timeout) entirely and serve from the database; one probe is retried after the cool-down.
    $breaker = CircuitBreaker::for('redis', 3, 30);
    if (!$breaker->allowRequest()) {
        $failed = true;
        return null;
    }

    try {
        $params = [
            'scheme'             => 'tcp',
            'host'               => REDIS_HOST,
            'port'               => REDIS_PORT,
            'database'           => REDIS_DB,
            'timeout'            => 1.0,
            'read_write_timeout' => 1.0,
        ];
        if (REDIS_PASSWORD !== '') {
            $params['password'] = REDIS_PASSWORD;
        }

        $candidate = new Predis\Client($params);
        $candidate->connect(); // Predis is lazy; force it so failures surface here
        $client = $candidate;
        $breaker->recordSuccess();
        return $client;
    } catch (Throwable $e) {
        $failed = true;
        $breaker->recordFailure();
        error_log('[REDIS] unavailable, falling back to database: ' . get_class($e)); // no message: may echo host/auth
        return null;
    }
}

/**
 * Current cache version for a tenant's entity ("patients", "invoices").
 */
function cache_version(int $tenantId, string $entity): int
{
    $redis = redis_client();
    if ($redis === null) {
        return 0;
    }
    try {
        return (int) $redis->get(CACHE_PREFIX . "t{$tenantId}:{$entity}:ver");
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Invalidate every cached read of an entity for ONE tenant (call after a committed write).
 */
function cache_bump_version(int $tenantId, string $entity): void
{
    $redis = redis_client();
    if ($redis === null) {
        return;
    }
    try {
        $redis->incr(CACHE_PREFIX . "t{$tenantId}:{$entity}:ver");
    } catch (Throwable) {
        // Cache is best-effort; entries expire by TTL anyway.
    }
}

/**
 * Build a tenant-scoped key. Variable parts (keywords, filters) are hashed so no PII
 * ever appears in a key name.
 */
function cache_key(int $tenantId, string $entity, string $operation, string ...$parts): string
{
    $version = cache_version($tenantId, $entity);
    return sprintf(
        '%st%d:%s:%s:v%d:%s',
        CACHE_PREFIX,
        $tenantId,
        $entity,
        $operation,
        $version,
        hash('sha256', implode("\x1f", $parts))
    );
}

/**
 * Return the cached array for $key, or run $loader, cache its result and return it.
 *
 * @param callable(): array<mixed> $loader
 * @return array<mixed>
 */
function cache_remember(string $key, int $ttl, callable $loader): array
{
    $redis = redis_client();
    if ($redis === null) {
        return $loader();
    }

    try {
        $hit = $redis->get($key);
        if (is_string($hit)) {
            $decoded = json_decode($hit, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
    } catch (Throwable) {
        CircuitBreaker::for('redis')->recordFailure(); // connected but commands failing/timing out
        return $loader();
    }

    $value = $loader();

    try {
        $redis->setex($key, $ttl, json_encode($value, JSON_THROW_ON_ERROR));
    } catch (Throwable) {
        // Not cacheable right now; the fresh value is still returned.
    }

    return $value;
}

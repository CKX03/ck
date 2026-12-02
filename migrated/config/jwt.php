<?php
declare(strict_types=1);

/**
 * JWT (JWS, HS256) helpers for MedCare CRM.
 *
 * - Secret : .env JWT_SECRET
 * - Expiry : .env JWT_EXP (seconds, default 300)
 * - Token is issued by authenticate_user() in includes/auth.php and stored in an
 *   HttpOnly, SameSite=Strict cookie ("medcare_jwt"). A valid token means the
 *   user does not need to log in again; an expired/invalid one forces re-login.
 * - Tokens carry identifiers only (no email, card data or national_id).
 */

if (defined('JWT_LOADED')) {
    return; // safe to be pulled in by both Composer autoload and require_once
}
define('JWT_LOADED', true);

require_once __DIR__ . '/config.php'; // loads .env + env_string()

const JWT_COOKIE = 'medcare_jwt';

function jwt_b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function jwt_b64url_decode(string $data): string|false
{
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $data)) {
        return false;
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function jwt_secret(): string
{
    $secret = env_string('JWT_SECRET');
    if ($secret === '') {
        throw new RuntimeException('JWT_SECRET is not configured.');
    }
    return $secret;
}

function jwt_ttl(): int
{
    $ttl = (int) env_string('JWT_EXP', '300');
    return $ttl > 0 ? $ttl : 300;
}

/**
 * Create a signed JWS (HS256). Returns the compact token.
 *
 * @param array<string,mixed> $claims
 */
function jwt_generate(array $claims): string
{
    $now     = time();
    $payload = $claims + [
        'iat' => $now,
        'exp' => $now + jwt_ttl(),
        'jti' => bin2hex(random_bytes(16)),
    ];

    $header  = jwt_b64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'], JSON_THROW_ON_ERROR));
    $body    = jwt_b64url_encode(json_encode($payload, JSON_THROW_ON_ERROR));
    $sig     = jwt_b64url_encode(hash_hmac('sha256', "$header.$body", jwt_secret(), true));

    return "$header.$body.$sig";
}

/**
 * Verify signature, algorithm and expiry. Returns claims or null if invalid.
 *
 * @return array<string,mixed>|null
 */
function jwt_validate(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$h, $p, $s] = $parts;

    $header  = jwt_b64url_decode($h);
    $payload = jwt_b64url_decode($p);
    $sig     = jwt_b64url_decode($s);
    if ($header === false || $payload === false || $sig === false) {
        return null;
    }

    try {
        $header = json_decode($header, true, 8, JSON_THROW_ON_ERROR);
        $claims = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        $secret = jwt_secret();
    } catch (Throwable) {
        return null;
    }

    // Pin the algorithm: rejects "none" and algorithm-confusion attacks.
    if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? null) !== 'HS256') {
        return null;
    }

    $expected = hash_hmac('sha256', "$h.$p", $secret, true);
    if (!hash_equals($expected, $sig)) {
        return null;
    }

    if (!isset($claims['exp']) || !is_int($claims['exp']) || $claims['exp'] <= time()) {
        return null;
    }
    if (!isset($claims['sub'], $claims['tid'])) {
        return null;
    }

    return $claims;
}

/** Read a bearer token from the Authorization header, else from the cookie. */
function jwt_from_request(): ?string
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        return $m[1];
    }
    $cookie = $_COOKIE[JWT_COOKIE] ?? null;
    return (is_string($cookie) && $cookie !== '') ? $cookie : null;
}

function jwt_set_cookie(string $token, int $expires): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(JWT_COOKIE, $token, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $_COOKIE[JWT_COOKIE] = $token;
}

function jwt_clear_cookie(): void
{
    if (!headers_sent()) {
        setcookie(JWT_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
    unset($_COOKIE[JWT_COOKIE]);
}

/**
 * Issue a token for an authenticated user (row from users) and set the cookie.
 *
 * @param array<string,mixed> $user
 */
function jwt_issue_for_user(array $user): string
{
    $token = jwt_generate([
        'sub'  => (int) $user['id'],
        'tid'  => (int) $user['tenant_id'],
        'usr'  => (string) $user['username'],
        'name' => (string) $user['full_name'],
        'role' => (string) $user['role'],
    ]);
    jwt_set_cookie($token, time() + jwt_ttl());
    return $token;
}

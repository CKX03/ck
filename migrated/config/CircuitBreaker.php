<?php
declare(strict_types=1);

/**
 * Circuit breaker for MedCare CRM (PHP 8.3).
 *
 * Protects the app from slow/failed dependencies (MariaDB, Redis, RabbitMQ): after a run of
 * failures the circuit OPENS and calls fail fast (or use a fallback) instead of hanging on
 * timeouts; after a cool-down ONE probe request is let through (HALF-OPEN) and a success
 * CLOSES the circuit again.
 *
 *   CLOSED --(N failures)--> OPEN --(cool-down)--> HALF_OPEN --(probe ok)--> CLOSED
 *                              ^                        |
 *                              +------(probe fails)-----+
 *
 * State is shared by every PHP process on the host through a small JSON file per service,
 * guarded by flock() - no Redis/APCu needed (the breaker must work when Redis itself is down).
 * In Docker, point CIRCUIT_BREAKER_DIR at a tmpfs (see docker-compose.yml).
 *
 * Settings (env / .env, all optional):
 *   CIRCUIT_BREAKER_ENABLED  true|false  (default true)
 *   CIRCUIT_BREAKER_DIR      state directory (default <sys temp>/medcare_circuit)
 *   CIRCUIT_FAILURE_THRESHOLD consecutive failures before opening (default 5)
 *   CIRCUIT_OPEN_SECONDS     cool-down before a probe is allowed (default 30)
 *   CIRCUIT_FAILURE_WINDOW   seconds after which old failures are forgotten (default 60)
 *
 * Compliance (CLAUDE.md / docs/architecture.md): state files and log lines contain only the
 * service name, state and counters - never SQL, parameters, DSNs, credentials or PII.
 * If the state file cannot be used the breaker fails OPEN-FOR-TRAFFIC (allows requests) so
 * the resilience layer can never itself take the application down.
 */
final class CircuitOpenException extends RuntimeException
{
    public function __construct(public readonly string $service, public readonly int $retryAfter)
    {
        parent::__construct("Circuit open for service '{$service}'");
    }
}

final class CircuitBreaker
{
    public const CLOSED    = 'closed';
    public const OPEN      = 'open';
    public const HALF_OPEN = 'half_open';

    /** @var array<string, self> */
    private static array $instances = [];

    private readonly Closure $clock;

    public function __construct(
        private readonly string $name,
        private readonly int $failureThreshold = 5,
        private readonly int $openSeconds = 30,
        private readonly int $failureWindow = 60,
        private readonly ?string $directory = null,
        private readonly bool $enabled = true,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Shared, env-configured breaker for a named dependency ("database", "redis", "rabbitmq").
     * The first call for a name fixes its thresholds for the rest of the request.
     */
    public static function for(string $name, ?int $failureThreshold = null, ?int $openSeconds = null): self
    {
        return self::$instances[$name] ??= new self(
            $name,
            max(1, $failureThreshold ?? self::envInt('CIRCUIT_FAILURE_THRESHOLD', 5)),
            max(1, $openSeconds ?? self::envInt('CIRCUIT_OPEN_SECONDS', 30)),
            max(1, self::envInt('CIRCUIT_FAILURE_WINDOW', 60)),
            null,
            filter_var(getenv('CIRCUIT_BREAKER_ENABLED') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        );
    }

    /**
     * Run $operation through the breaker.
     *
     *  - Circuit open: returns $fallback(null) if given, otherwise throws CircuitOpenException.
     *  - Operation throws: retried up to $retries more times (linear back-off), then ONE failure
     *    is recorded; $fallback($exception) is returned if given, otherwise the exception is rethrown.
     *
     * Only wrap infrastructure calls. Business errors (validation, "invoice not found") are not
     * dependency failures and must not be counted.
     *
     * @template T
     * @param callable(): T                 $operation
     * @param (callable(?Throwable): mixed)|null $fallback
     * @return T|mixed
     */
    public function call(callable $operation, ?callable $fallback = null, int $retries = 0, int $retryDelayMs = 200): mixed
    {
        if (!$this->allowRequest()) {
            if ($fallback !== null) {
                return $fallback(null);
            }
            throw new CircuitOpenException($this->name, $this->retryAfter());
        }

        $attempt = 0;
        while (true) {
            try {
                $result = $operation();
                $this->recordSuccess();
                return $result;
            } catch (Throwable $e) {
                if ($attempt < $retries) {
                    $attempt++;
                    usleep($retryDelayMs * 1000 * $attempt);
                    continue;
                }
                $this->recordFailure();
                if ($fallback !== null) {
                    return $fallback($e);
                }
                throw $e;
            }
        }
    }

    /**
     * Ask permission to call the dependency. In HALF_OPEN only one caller at a time is admitted.
     * Callers using this low-level API MUST follow up with recordSuccess() or recordFailure().
     */
    public function allowRequest(): bool
    {
        return (bool) $this->withState(function (array &$s): bool {
            $now = ($this->clock)();

            switch ($s['state']) {
                case self::OPEN:
                    if ($now - (int) $s['opened_at'] >= $this->openSeconds) {
                        $s['state']    = self::HALF_OPEN;
                        $s['probe_at'] = $now;
                        return true; // this caller is the probe
                    }
                    return false;

                case self::HALF_OPEN:
                    // A probe is in flight; if it vanished (crashed request) allow a new one later.
                    if ($now - (int) $s['probe_at'] >= $this->openSeconds) {
                        $s['probe_at'] = $now;
                        return true;
                    }
                    return false;

                default:
                    return true;
            }
        });
    }

    public function recordSuccess(): void
    {
        $this->withState(function (array &$s): void {
            $s['state']    = self::CLOSED;
            $s['failures'] = 0;
        });
    }

    public function recordFailure(): void
    {
        $this->withState(function (array &$s): void {
            $now = ($this->clock)();

            if ($s['state'] === self::HALF_OPEN) {
                $s['state']     = self::OPEN; // probe failed: back to cool-down
                $s['opened_at'] = $now;
                return;
            }
            if ($s['state'] === self::OPEN) {
                return; // stray late failure
            }

            if ((int) $s['failures'] > 0 && $now - (int) $s['last_failure'] > $this->failureWindow) {
                $s['failures'] = 0; // stale failures are forgotten
            }
            $s['failures']++;
            $s['last_failure'] = $now;

            if ($s['failures'] >= $this->failureThreshold) {
                $s['state']     = self::OPEN;
                $s['opened_at'] = $now;
            }
        });
    }

    public function state(): string
    {
        return (string) $this->withState(static fn (array &$s): string => (string) $s['state']);
    }

    /**
     * Seconds until a probe is allowed (0 unless OPEN). Suitable for a Retry-After header.
     */
    public function retryAfter(): int
    {
        return (int) $this->withState(function (array &$s): int {
            if ($s['state'] !== self::OPEN) {
                return 0;
            }
            return max(1, $this->openSeconds - (($this->clock)() - (int) $s['opened_at']));
        });
    }

    /**
     * Force the circuit closed (operations / tests).
     */
    public function reset(): void
    {
        $this->withState(function (array &$s): void {
            $s = self::defaults();
        });
    }

    /**
     * @return array{state: string, failures: int, last_failure: int, opened_at: int, probe_at: int}
     */
    private static function defaults(): array
    {
        return ['state' => self::CLOSED, 'failures' => 0, 'last_failure' => 0, 'opened_at' => 0, 'probe_at' => 0];
    }

    private static function envInt(string $key, int $default): int
    {
        $v = getenv($key);
        return ($v !== false && $v !== '' && ctype_digit($v)) ? (int) $v : $default;
    }

    private function stateFile(): string
    {
        $dir = $this->directory
            ?? ((($e = getenv('CIRCUIT_BREAKER_DIR')) !== false && $e !== '')
                ? $e
                : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medcare_circuit');

        return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9_-]/', '_', $this->name) . '.json';
    }

    /**
     * Run $fn against the shared state under an exclusive lock and persist any change.
     * Falls back to a private, non-persistent CLOSED state if storage is unusable (fail-open).
     *
     * @template T
     * @param callable(array<string, mixed>): T $fn Receives the state by reference.
     * @return T
     */
    private function withState(callable $fn): mixed
    {
        $transient = static function () use ($fn): mixed {
            $s = self::defaults();
            return $fn($s);
        };

        if (!$this->enabled) {
            return $transient();
        }

        $file = $this->stateFile();
        $dir  = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return $transient();
        }

        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return $transient();
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return $transient();
            }

            $state = self::defaults();
            $raw   = stream_get_contents($handle);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $state = array_merge($state, $decoded);
                }
            }

            $before = $state;
            $result = $fn($state);

            if ($state !== $before) {
                if ($state['state'] !== $before['state']) {
                    error_log(sprintf('[CIRCUIT] %s: %s -> %s', $this->name, $before['state'], $state['state']));
                }
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));
                fflush($handle);
            }

            flock($handle, LOCK_UN);
            return $result;
        } finally {
            fclose($handle);
        }
    }
}

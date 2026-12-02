<?php

declare(strict_types=1);

/**
 * Builds and tests PDO connections for MedCare CRM (PHP 8.3 / MariaDB).
 *
 * Mirrors config/db.php (same DSN shape, same PDO options, same "host:port" support)
 * and reads the same .env keys: DB_HOST, DB_PORT, DB_USER, DB_PASSWORD,
 * DB_NAME (legacy) and DB_NAME_MIGRATED (target schema).
 *
 * Compliance: credentials are never hard-coded, never returned from test(), and never
 * written to logs or exception messages. Root is refused (CLAUDE.md: never use root).
 */
final class ConnectionFactory
{
    /** @var array<string, string>|null */
    private static ?array $envCache = null;

    /**
     * Create a PDO connection.
     *
     * @param string|null $dbName Schema to use; defaults to DB_NAME_MIGRATED (falls back to DB_NAME).
     *
     * @throws RuntimeException on missing/unsafe configuration
     * @throws PDOException     on connection failure (message sanitised)
     */
    public static function create(?string $dbName = null): PDO
    {
        $host = self::env('DB_HOST', '127.0.0.1');
        $port = self::env('DB_PORT', '3306');
        $user = self::env('DB_USER');
        $pass = self::env('DB_PASSWORD');
        $name = $dbName ?? self::env('DB_NAME_MIGRATED', self::env('DB_NAME'));

        if ($user === '' || strtolower($user) === 'root') {
            throw new RuntimeException('DB_USER must be set to a traineeXX account (root is not allowed).');
        }
        if ($name === '') {
            throw new RuntimeException('No database name configured (DB_NAME_MIGRATED / DB_NAME).');
        }

        // Support legacy "host:port" notation, as config/db.php does.
        if (str_contains($host, ':')) {
            [$host, $port] = explode(':', $host, 2);
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);

        // The database is remote, so transient connect timeouts happen: retry a few times
        // (1s, then 2s back-off) before giving up.
        $attempts = 3;
        for ($attempt = 1; ; $attempt++) {
            try {
                return new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_STRINGIFY_FETCHES  => false,
                    PDO::ATTR_TIMEOUT            => 10,
                ]);
            } catch (PDOException $e) {
                if ($attempt >= $attempts) {
                    // Re-throw without the DSN/credentials; keep the driver error code.
                    throw new PDOException('Database connection failed: ' . self::sanitize($e->getMessage(), $pass), (int) $e->getCode());
                }
                sleep($attempt);
            }
        }
    }

    /**
     * Connection to the target (migrated) schema.
     */
    public static function migrated(): PDO
    {
        return self::create(self::env('DB_NAME_MIGRATED'));
    }

    /**
     * Connection to the legacy schema (read-only comparisons only).
     */
    public static function legacy(): PDO
    {
        return self::create(self::env('DB_NAME'));
    }

    /**
     * Try to connect and run a trivial query. Never throws; never exposes credentials.
     *
     * @return array{ok: bool, database: string, server_version: string, message: string}
     */
    public static function test(?string $dbName = null): array
    {
        $database = $dbName ?? self::env('DB_NAME_MIGRATED', self::env('DB_NAME'));

        try {
            $pdo = self::create($database);
            $row = $pdo->query('SELECT 1 AS ok, VERSION() AS version, DATABASE() AS db')->fetch();

            return [
                'ok'             => (int) ($row['ok'] ?? 0) === 1,
                'database'       => (string) ($row['db'] ?? $database),
                'server_version' => (string) ($row['version'] ?? ''),
                'message'        => 'Connection successful.',
            ];
        } catch (Throwable $e) {
            return [
                'ok'             => false,
                'database'       => $database,
                'server_version' => '',
                'message'        => self::sanitize($e->getMessage(), self::env('DB_PASSWORD')),
            ];
        }
    }

    /**
     * Read a setting from the process environment, falling back to the project .env file.
     * Real environment variables win, matching config/config.php.
     */
    private static function env(string $key, string $default = ''): string
    {
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }

        $file = self::loadEnvFile();
        return ($file[$key] ?? '') !== '' ? $file[$key] : $default;
    }

    /**
     * @return array<string, string>
     */
    private static function loadEnvFile(): array
    {
        if (self::$envCache !== null) {
            return self::$envCache;
        }

        self::$envCache = [];
        $path = __DIR__ . '/../.env';
        if (!is_readable($path)) {
            return self::$envCache;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $value = trim($value);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            self::$envCache[trim($key)] = $value;
        }

        return self::$envCache;
    }

    /**
     * Strip the password from any driver message.
     */
    private static function sanitize(string $message, string $password): string
    {
        return $password === '' ? $message : str_replace($password, '***', $message);
    }
}

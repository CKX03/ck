<?php

declare(strict_types=1);

/**
 * Test bootstrap.
 *
 * Loads migrated/.env into the process environment (credentials are never hard-coded
 * and never printed). Optional overrides, set in the shell before running PHPUnit:
 *   TEST_DB_NAME  isolated schema to use (e.g. medcare_php17_trainer)
 *                 default: DB_NAME_MIGRATED from .env (medcare_php8_17)
 */

require_once __DIR__ . '/../vendor/autoload.php';

$envFile = __DIR__ . '/../.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        $value = trim($value, " \t\"'");
        if (getenv($key) === false) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
        }
    }
}

/**
 * Build a PDO connection for tests. Refuses root; real prepared statements only.
 */
function medcare_test_pdo(): PDO
{
    $user = (string) getenv('DB_USER');
    if ($user === '' || strtolower($user) === 'root') {
        throw new RuntimeException('Tests must run as a traineeXX user, never root.');
    }

    $dbName = (string) (getenv('TEST_DB_NAME') ?: getenv('DB_NAME_MIGRATED'));
    if ($dbName === '' || str_contains($dbName, 'legacy')) {
        throw new RuntimeException('Tests must target the migrated/isolated schema, not the legacy one.');
    }

    // The database is remote: reuse ONE connection for the whole run (every test already isolates
    // itself with beginTransaction()/rollBack()) and retry transient connect timeouts.
    static $shared = null;
    if ($shared instanceof PDO) {
        try {
            $shared->query('SELECT 1');
            return $shared;
        } catch (PDOException) {
            $shared = null; // connection dropped: reconnect below
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('DB_HOST'),
        getenv('DB_PORT') ?: '3306',
        $dbName
    );

    $attempts = 3;
    for ($attempt = 1; ; $attempt++) {
        try {
            return $shared = new PDO($dsn, $user, (string) getenv('DB_PASSWORD'), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => 10,
            ]);
        } catch (PDOException $e) {
            if ($attempt >= $attempts) {
                throw $e;
            }
            sleep($attempt); // 1s, then 2s
        }
    }
}

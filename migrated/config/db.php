<?php
declare(strict_types=1);

/**
 * Database abstraction using PDO (PHP 8.3 / MariaDB compatible).
 *
 * Replaces the removed mysql_* extension. Uses real prepared statements
 * (ATTR_EMULATE_PREPARES => false) and exceptions for error handling.
 *
 * Multi-table writes should be wrapped with db_begin() / db_commit() / db_rollback().
 * Remember: queries on patients, appointments, invoices, payments and audit_logs
 * MUST be scoped to tenant_id (use parentheses around any OR conditions).
 *
 * Credentials: users.password_hash is VARCHAR(255) holding password_hash()
 * output (bcrypt/Argon2id). MD5 is never used; verification lives in
 * includes/auth.php via password_verify().
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

/**
 * Get (and lazily create) the shared PDO connection.
 */
function db_connect(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = DB_HOST;
    $port = '3306';

    // Support legacy "host:port" notation in DB_HOST.
    if (str_contains($host, ':')) {
        [$host, $port] = explode(':', $host, 2);
    } elseif (defined('DB_PORT') && DB_PORT !== '') {
        $port = (string) DB_PORT;
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, DB_NAME);

    // Resilience: one retry for transient network blips, then the circuit opens so a dead
    // database fails fast (HTTP 503) instead of hanging every request on a connect timeout.
    $breaker = CircuitBreaker::for('database', 3, 15);

    try {
        $pdo = $breaker->call(static function () use ($dsn): PDO {
            $connection = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
            $connection->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
            return $connection;
        }, null, 1, 300);
    } catch (CircuitOpenException $e) {
        error_log('[DB ERROR] Circuit open; failing fast.');
        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: ' . $e->retryAfter);
        }
        die('Service temporarily unavailable. Please retry shortly.');
    } catch (PDOException $e) {
        // Log without credentials/DSN details.
        error_log('[DB ERROR] Connection failed: ' . $e->getMessage());
        http_response_code(500);
        die('Database connection failed.');
    }

    return $pdo;
}

/**
 * Execute a prepared statement and return it.
 * Never log bound parameters (may contain PII / card data).
 *
 * @param array<int|string, mixed> $params
 */
function db_query(string $sql, array $params = []): PDOStatement
{
    $pdo = db_connect();
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        error_log('[DB ERROR] ' . $e->getMessage() . ' | SQL: ' . $sql);
        throw $e;
    }
}

/**
 * @param array<int|string, mixed> $params
 * @return array<int, array<string, mixed>>
 */
function db_fetch_all(string $sql, array $params = []): array
{
    return db_query($sql, $params)->fetchAll();
}

/**
 * @param array<int|string, mixed> $params
 * @return array<string, mixed>|null
 */
function db_fetch_one(string $sql, array $params = []): ?array
{
    $row = db_query($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/**
 * Execute a write statement and return affected rows.
 *
 * @param array<int|string, mixed> $params
 */
function db_execute(string $sql, array $params = []): int
{
    return db_query($sql, $params)->rowCount();
}

function db_last_insert_id(): string
{
    return db_connect()->lastInsertId();
}

function db_begin(): bool
{
    return db_connect()->beginTransaction();
}

function db_commit(): bool
{
    return db_connect()->commit();
}

function db_rollback(): bool
{
    $pdo = db_connect();
    return $pdo->inTransaction() ? $pdo->rollBack() : false;
}

<?php
declare(strict_types=1);

/**
 * MedCare CRM - Configuration (PHP 8.3)
 *
 * Settings come from environment variables; if they are not set (e.g. Laravel
 * Herd / php -S do not read .env), the project's .env file is loaded first.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1'); // development only: set to '0' in production
date_default_timezone_set('Asia/Singapore');

/**
 * Minimal .env loader: KEY=VALUE lines, # comments, optional quotes.
 * Never overrides variables already present in the real environment.
 */
function load_env_file(string $path): void
{
    if (!is_readable($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if ($key !== '' && getenv($key) === false) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
        }
    }
}

/**
 * Read an env var as string; empty/unset falls back to $default.
 */
function env_string(string $key, string $default = ''): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

load_env_file(__DIR__ . '/../.env');

define('APP_NAME', 'MedCare CRM');
define('APP_VERSION', '8.0.0-migrated');
define('TAX_RATE', 0.09);              // 9% GST

define('DB_HOST', env_string('DB_HOST', '127.0.0.1'));
define('DB_PORT', env_string('DB_PORT', '3306'));
define('DB_USER', env_string('DB_USER'));
define('DB_PASS', env_string('DB_PASSWORD')); // .env key is DB_PASSWORD
// The migrated app targets the PHP 8 schema (medcare_php8_XX) when provided.
define('DB_NAME', env_string('DB_NAME_MIGRATED', env_string('DB_NAME')));

define('LOG_FILE', __DIR__ . '/../logs/app.log');
define('LEGACY_CRYPTO_KEY', 'medcare_static_key_2015'); // Legacy static key (see helpers.php)

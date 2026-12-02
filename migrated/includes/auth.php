<?php
declare(strict_types=1);

/**
 * Authentication & Multi-Tenant Session Helpers (PHP 8.3 / PDO).
 *
 * Migrated from the legacy mysql_* / unsalted-MD5 implementation.
 * - Uses db.php prepared statements (no string-concatenated SQL).
 * - MD5 is NOT supported. Passwords are verified only with password_verify(),
 *   which handles the bcrypt ($2y$) hashes already stored in
 *   medcare_php8_XX.users.password_hash as well as Argon2id hashes.
 * - Stored password hashes are never modified by this file.
 * - New hashes (hash_password()) use Argon2id when available, else the
 *   PHP default (bcrypt).
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/jwt.php';

/**
 * Hash a password with the strongest algorithm this PHP build supports.
 * Requires users.password_hash to be VARCHAR(255).
 */
function hash_password(string $password): string
{
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    return password_hash($password, $algo);
}

/**
 * Authenticate a user and populate the session.
 */
function authenticate_user(string $username, string $password): bool
{
    static $dummyHash = null;

    $user = db_fetch_one(
        'SELECT id, tenant_id, username, full_name, role, email, password_hash '
        . 'FROM users WHERE username = :username AND is_active = 1 LIMIT 1',
        ['username' => $username]
    );

    if ($user === null) {
        // Equalise timing so unknown usernames cannot be enumerated.
        $dummyHash ??= hash_password('timing-equalisation-only');
        password_verify($password, $dummyHash);
        return false;
    }

    if (!password_verify($password, (string) $user['password_hash'])) {
        return false;
    }

    // Prevent session fixation.
    session_regenerate_id(true);

    set_session_from_user($user);

    // Issue the JWT (JWT_SECRET / JWT_EXP from .env) after a successful login.
    jwt_issue_for_user($user);

    db_execute('UPDATE users SET last_login = NOW() WHERE id = :id', ['id' => (int) $user['id']]);

    return true;
}

/**
 * @param array<string,mixed> $user
 */
function set_session_from_user(array $user): void
{
    $_SESSION['user_id']   = (int) $user['id'];
    $_SESSION['tenant_id'] = (int) $user['tenant_id'];
    $_SESSION['username']  = (string) $user['username'];
    $_SESSION['full_name'] = (string) $user['full_name'];
    $_SESSION['role']      = (string) $user['role'];
}

/**
 * The JWT is the source of truth. A valid token (re)builds the session so the
 * user need not log in again; a missing/invalid/expired token clears it.
 */
function restore_session_from_jwt(): void
{
    $token  = jwt_from_request();
    $claims = $token !== null ? jwt_validate($token) : null;

    if ($claims === null) {
        unset($_SESSION['user_id'], $_SESSION['tenant_id'], $_SESSION['username'],
              $_SESSION['full_name'], $_SESSION['role']);
        if ($token !== null) {
            jwt_clear_cookie();
        }
        return;
    }

    set_session_from_user([
        'id'        => $claims['sub'],
        'tenant_id' => $claims['tid'],
        'username'  => $claims['usr'] ?? '',
        'full_name' => $claims['name'] ?? '',
        'role'      => $claims['role'] ?? '',
    ]);
}

/**
 * Destroy the session and drop the JWT cookie.
 */
function logout_user(): void
{
    jwt_clear_cookie();
    $_SESSION = [];
    session_destroy();
}

function require_login(): void
{
    if (!isset($_SESSION['user_id'], $_SESSION['tenant_id'])) {
        header('Location: index.php');
        exit;
    }
}

// Runs on every request that includes auth.php (all pages, incl. index.php).
restore_session_from_jwt();

function current_tenant_id(): int
{
    return (int) ($_SESSION['tenant_id'] ?? 0);
}

function current_user_id(): int
{
    return (int) ($_SESSION['user_id'] ?? 0);
}

function current_user_role(): string
{
    return (string) ($_SESSION['role'] ?? '');
}

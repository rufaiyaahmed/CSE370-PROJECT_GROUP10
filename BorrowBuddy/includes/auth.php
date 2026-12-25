<?php
/**
 * BorrowBuddy - administrator authentication with PHP sessions.
 *
 * Only the administrator logs in. Students use private tracking
 * references instead of accounts.
 */

const ADMIN_IDLE_TIMEOUT = 7200;   // log out automatically after 2 hours without activity
const LOGIN_MAX_ATTEMPTS = 5;      // wrong passwords allowed before a short lock
const LOGIN_LOCK_SECONDS = 60;     // length of that lock

/**
 * Checks the User ID and password. On success, stores the admin in the
 * session and returns true.
 */
function admin_login(string $username, string $password): bool
{
    $stmt = db()->prepare(
        'SELECT a.user_id, a.username, a.password_hash, u.name
         FROM admin a
         JOIN `user` u ON u.user_id = a.user_id
         WHERE a.username = ?'
    );
    $stmt->execute([$username]);
    $admin = $stmt->fetch();

    // password_verify() compares the typed password with the stored hash.
    if (!$admin || !password_verify($password, $admin['password_hash'])) {
        return false;
    }

    // If PHP's recommended hashing algorithm changes, upgrade the stored hash.
    if (password_needs_rehash($admin['password_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE admin SET password_hash = ? WHERE user_id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $admin['user_id']]);
    }

    session_regenerate_id(true);   // new session ID after login (prevents session fixation)
    $_SESSION['admin_id']            = (int) $admin['user_id'];
    $_SESSION['admin_name']          = $admin['name'];
    $_SESSION['admin_username']      = $admin['username'];
    $_SESSION['admin_last_activity'] = time();
    // The demo password is public (README), so the dashboard asks to change it.
    $_SESSION['admin_uses_demo_password'] = hash_equals('admin123', $password);

    return true;
}

function admin_logout(): void
{
    unset($_SESSION['admin_id'], $_SESSION['admin_name'], $_SESSION['admin_username'],
          $_SESSION['admin_last_activity'], $_SESSION['admin_uses_demo_password']);
    session_regenerate_id(true);
}

function is_admin_logged_in(): bool
{
    if (empty($_SESSION['admin_id'])) {
        return false;
    }

    // Automatic logout after a long period without activity
    if (time() - ($_SESSION['admin_last_activity'] ?? 0) > ADMIN_IDLE_TIMEOUT) {
        admin_logout();
        return false;
    }

    $_SESSION['admin_last_activity'] = time();
    return true;
}

/** Put at the top of every admin page: visitors who are not logged in are sent to the login page. */
function require_admin(): void
{
    if (!is_admin_logged_in()) {
        flash('error', 'Please log in to access the admin dashboard.');
        redirect(url('admin/login.php'));
    }
}

function current_admin_id(): int
{
    return (int) ($_SESSION['admin_id'] ?? 0);
}

function current_admin_name(): string
{
    return $_SESSION['admin_name'] ?? 'Administrator';
}

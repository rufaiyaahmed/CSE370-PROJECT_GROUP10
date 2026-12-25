<?php
/**
 * BorrowBuddy - loaded at the top of every page:
 *   require_once __DIR__ . '/../includes/bootstrap.php';
 *
 * Sets up folder paths, configuration, error handling, the PHP session and
 * all helper functions.
 */

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('ITEM_UPLOAD_DIR', PUBLIC_PATH . '/uploads/items');       // public item photos
define('EVIDENCE_UPLOAD_DIR', ROOT_PATH . '/uploads/evidence');  // PRIVATE damage evidence (outside public/)

require_once ROOT_PATH . '/config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

$appSettings = app_config()['app'];

date_default_timezone_set($appSettings['timezone'] ?? 'Asia/Dhaka');
define('APP_DEBUG', !empty($appSettings['debug']));
define('DAILY_FINE_RATE', (float) ($appSettings['daily_fine_rate'] ?? 10));
define('MAX_UPLOAD_BYTES', (int) round(($appSettings['max_upload_mb'] ?? 2) * 1024 * 1024));
define('BASE_URL', detect_base_url());

// Errors are always logged; details are only shown on screen in debug mode.
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
set_exception_handler('show_error_page');

// The session stores the admin login, flash messages, the CSRF token and
// the student's verified tracking reference.
if (session_status() === PHP_SESSION_NONE) {
    session_name('borrowbuddy');
    session_set_cookie_params([
        'lifetime' => 0,                 // deleted when the browser is closed
        'path'     => BASE_URL . '/',
        'httponly' => true,              // JavaScript cannot read the cookie
        'samesite' => 'Lax',             // not sent with forms posted from other websites
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

// Basic browser security headers
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

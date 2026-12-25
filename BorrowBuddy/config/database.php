<?php
/**
 * BorrowBuddy - configuration loader and database connection (PDO).
 *
 * Settings come from config/config.php (your local file, not uploaded to
 * GitHub). When that file does not exist yet, config.example.php with the
 * default XAMPP settings is used instead.
 */

/**
 * Returns the configuration array (loaded only once).
 */
function app_config(): array
{
    static $config = null;

    if ($config === null) {
        $localFile = __DIR__ . '/config.php';
        $config = require (is_file($localFile) ? $localFile : __DIR__ . '/config.example.php');
    }

    return $config;
}

/**
 * Returns the shared PDO connection used by every page.
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $pdo = db_connect(true);
    }

    return $pdo;
}

/**
 * Opens a new PDO connection to MySQL.
 * $selectDatabase = false connects to the server only. The setup script
 * uses this before the borrowbuddy database exists.
 */
function db_connect(bool $selectDatabase = true): PDO
{
    $db = app_config()['db'];

    $dsn = 'mysql:host=' . $db['host'] . ';port=' . (int) $db['port'] . ';charset=utf8mb4';
    if ($selectDatabase) {
        $dsn .= ';dbname=' . $db['name'];
    }

    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // SQL errors become exceptions
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // rows as ['column' => value]
        PDO::ATTR_EMULATE_PREPARES   => false,                  // real prepared statements
    ]);

    // Use the same clock as PHP, so CURDATE() in SQL equals date('Y-m-d') in PHP.
    $pdo->exec("SET time_zone = '" . date('P') . "'");

    // Strict mode: MySQL rejects invalid data instead of silently changing it.
    $pdo->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,"
        . "NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

    return $pdo;
}

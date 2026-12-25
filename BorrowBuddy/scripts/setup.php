<?php
/**
 * BorrowBuddy - database setup script (command line only).
 *
 * Run from the project folder:
 *   php scripts/setup.php                   Creates the database (if needed), the tables, the
 *                                           default administrator and, in an empty database,
 *                                           the demo data. Safe to run again: existing data
 *                                           is kept. The live website runs it after every update.
 *   php scripts/setup.php --reset           Deletes ONLY BorrowBuddy's tables and loads fresh
 *                                           demo data. The admin password stays the same.
 *   php scripts/setup.php --admin-password  Sets a new administrator password (typed in, or
 *                                           read from standard input).
 *
 * On Windows you can simply double-click setup.bat instead.
 */

// This script changes the database, so it must never run from a browser.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../config/database.php';

$root = dirname(__DIR__);
$reset = in_array('--reset', $argv, true);
$newAdminPassword = in_array('--admin-password', $argv, true);
$quiet = in_array('--quiet', $argv, true);   // short output, used by deploy.bat on the server

// BorrowBuddy's own tables (in creation order) and its view
const APP_TABLES = ['user', 'student', 'admin', 'item', 'borrow_request', 'transaction',
                    'overdue_fine', 'damage_report', 'review', 'saves', 'notification'];
const APP_VIEW = 'transaction_details';
const DEFAULT_ADMIN_PASSWORD = 'admin123';

line('');
line('BorrowBuddy - database setup');
line('============================');

// ---------------------------------------------------------------------
// 1. Check the PHP extensions the application needs
// ---------------------------------------------------------------------
foreach (['pdo_mysql', 'fileinfo', 'mbstring'] as $extension) {
    if (!extension_loaded($extension)) {
        fail("The PHP extension '$extension' is not enabled. Enable it in php.ini (remove the ';' in front of extension=$extension).");
    }
}

// ---------------------------------------------------------------------
// 2. Create config/config.php from the example file on the first run
// ---------------------------------------------------------------------
$configFile = $root . '/config/config.php';
if (!is_file($configFile)) {
    copy($root . '/config/config.example.php', $configFile);
    line('[ok] Created config/config.php (edit it if your MySQL password is not empty)');
}

$config = app_config();
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Dhaka');
$dbName = $config['db']['name'];

if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    fail('Invalid database name in config.php. Use only letters, numbers and underscores.');
}

// ---------------------------------------------------------------------
// 3. Connect to the MySQL server (without selecting a database yet)
// ---------------------------------------------------------------------
try {
    $pdo = db_connect(false);
} catch (PDOException $e) {
    fail("Could not connect to MySQL at {$config['db']['host']}:{$config['db']['port']} as user '{$config['db']['user']}'.\n"
        . "       Reason: {$e->getMessage()}\n"
        . "       -> Start MySQL in the XAMPP Control Panel, then run this script again.\n"
        . "       -> If your MySQL user has a password, put it in config/config.php.");
}
line('[ok] Connected to MySQL server ' . $pdo->query('SELECT VERSION()')->fetchColumn());

// ---------------------------------------------------------------------
// 4. Make sure the database exists. Hosting companies often create it in
//    their control panel and do not allow CREATE DATABASE: that is fine.
// ---------------------------------------------------------------------
$stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
$stmt->execute([$dbName]);
if ((int) $stmt->fetchColumn() === 0) {
    try {
        $pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        line("[ok] Created the database `$dbName`");
    } catch (PDOException $e) {
        fail("The database `$dbName` was not found, and this MySQL user cannot create it.\n"
            . "       -> Create it in your hosting control panel or in phpMyAdmin, then run this script again.");
    }
}
$pdo->exec("USE `$dbName`");
line("[ok] Database `$dbName` is ready");

// ---------------------------------------------------------------------
// Separate task: --admin-password only changes the administrator password
// ---------------------------------------------------------------------
if ($newAdminPassword) {
    change_admin_password($pdo);
    exit(0);
}

// ---------------------------------------------------------------------
// 5. Optional reset: drop ONLY BorrowBuddy's tables (never the database)
//    and remember the admin password, so a reset never weakens it.
// ---------------------------------------------------------------------
$keptAdminHash = null;
if ($reset) {
    $keptAdminHash = current_admin_hash($pdo);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec('DROP VIEW IF EXISTS `' . APP_VIEW . '`');
    foreach (array_reverse(APP_TABLES) as $table) {
        $pdo->exec("DROP TABLE IF EXISTS `$table`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    line("[ok] Removed BorrowBuddy's tables (--reset)");
}

// ---------------------------------------------------------------------
// 6. Create the tables and the view (existing tables are kept)
// ---------------------------------------------------------------------
$count = run_sql_file($pdo, $root . '/database/schema.sql');
line("[ok] Tables and view are ready ($count statements from database/schema.sql)");

// ---------------------------------------------------------------------
// 7. Default administrator, password stored with password_hash()
// ---------------------------------------------------------------------
create_default_admin($pdo, $keptAdminHash);

// ---------------------------------------------------------------------
// 8. Demonstration data, only for an empty database (all or nothing,
//    inside one transaction). Existing data is never touched.
// ---------------------------------------------------------------------
$isEmpty = (int) $pdo->query('SELECT (SELECT COUNT(*) FROM item) + (SELECT COUNT(*) FROM student)')->fetchColumn() === 0;
if ($isEmpty) {
    $pdo->beginTransaction();
    try {
        $count = run_sql_file($pdo, $root . '/database/seed.sql');
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        fail('Could not load the demo data: ' . $e->getMessage());
    }
    line("[ok] Demo data loaded ($count statements from database/seed.sql)");
} else {
    line('[ok] Existing data kept (use --reset to start again with fresh demo data)');
}

// ---------------------------------------------------------------------
// 9. Make sure the upload folders exist. After --reset, uploaded photos
//    belonged to the deleted data, so they are removed as well (only
//    files with BorrowBuddy's own upload names, e.g. item_<random>.jpg).
// ---------------------------------------------------------------------
$removed = 0;
foreach ([$root . '/public/uploads/items', $root . '/uploads/evidence'] as $folder) {
    if (!is_dir($folder)) {
        mkdir($folder, 0755, true);
    }
    if ($reset) {
        foreach (scandir($folder) as $file) {
            if (preg_match('/^[a-z]+_[a-f0-9]{32}\.(jpg|png|gif|webp)$/', $file) && unlink($folder . '/' . $file)) {
                $removed++;
            }
        }
    }
}
line('[ok] Upload folders are ready' . ($removed ? " (removed $removed old uploaded photos)" : ''));

// ---------------------------------------------------------------------
// 10. Summary
// ---------------------------------------------------------------------
if ($quiet) {
    line('[ok] Setup complete');
    exit(0);
}
line('');
line('Rows per table:');
foreach (APP_TABLES as $table) {
    $rows = $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    line(sprintf('  %-16s %4d', $table, $rows));
}

$usesDefaultPassword = password_verify(DEFAULT_ADMIN_PASSWORD, (string) current_admin_hash($pdo));
line('');
line('Setup complete!');
line('  Start the website : start.bat   (or: php -S localhost:8000 -t public)');
line('  Public website    : http://localhost:8000/');
line('  Admin login       : http://localhost:8000/admin/login.php');
line('  Admin User ID     : admin');
line('  Admin password    : ' . ($usesDefaultPassword ? DEFAULT_ADMIN_PASSWORD : '(your own password)'));
if ($usesDefaultPassword) {
    line('  On a public website, set your own: php scripts/setup.php --admin-password');
}
line('');


// =====================================================================
// Helper functions
// =====================================================================

/** Prints one line of output. */
function line(string $text): void
{
    echo $text . PHP_EOL;
}

/** Prints an error message and stops the script. */
function fail(string $message): void
{
    fwrite(STDERR, PHP_EOL . '[ERROR] ' . $message . PHP_EOL . PHP_EOL);
    exit(1);
}

/** The administrator's stored password hash, or null when there is none (yet). */
function current_admin_hash(PDO $pdo): ?string
{
    try {
        $hash = $pdo->query("SELECT password_hash FROM admin WHERE username = 'admin'")->fetchColumn();
    } catch (PDOException) {
        return null;                 // the admin table does not exist yet
    }
    return is_string($hash) ? $hash : null;
}

/**
 * Creates the default administrator (User ID "admin") if it does not exist
 * yet. A new account gets the password "admin123", or keeps the hash it had
 * before --reset. Passwords are stored only as password_hash() values.
 */
function create_default_admin(PDO $pdo, ?string $keptHash = null): void
{
    $exists = (int) $pdo->query("SELECT COUNT(*) FROM admin WHERE username = 'admin'")->fetchColumn();
    if ($exists > 0) {
        line('[ok] Administrator account already exists (User ID: admin)');
        return;
    }

    $pdo->beginTransaction();
    // The administrator is USER #1 (the demo damage reports refer to admin #1).
    $pdo->exec("INSERT INTO `user` (user_id, name, email)
                VALUES (1, 'System Administrator', 'admin@borrowbuddy.local')
                ON DUPLICATE KEY UPDATE user_id = user_id");
    $stmt = $pdo->prepare('INSERT INTO admin (user_id, username, password_hash) VALUES (1, ?, ?)');
    $stmt->execute(['admin', $keptHash ?? password_hash(DEFAULT_ADMIN_PASSWORD, PASSWORD_DEFAULT)]);
    $pdo->commit();

    line('[ok] Created the administrator account (User ID: admin, '
        . ($keptHash ? 'password unchanged' : 'Password: ' . DEFAULT_ADMIN_PASSWORD) . ')');
}

/**
 * --admin-password: reads a new password (typed in, or piped in on standard
 * input) and stores its hash. Used to give a public website its own password.
 */
function change_admin_password(PDO $pdo): void
{
    if (current_admin_hash($pdo) === null) {
        fail('There is no administrator account yet. Run "php scripts/setup.php" first.');
    }
    if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
        echo 'New administrator password (at least 8 characters): ';
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");

    if (strlen($password) < 8 || strlen($password) > 72) {
        fail('The password must be 8 to 72 characters long. Nothing was changed.');
    }
    $pdo->prepare("UPDATE admin SET password_hash = ? WHERE username = 'admin'")
        ->execute([password_hash($password, PASSWORD_DEFAULT)]);
    line('[ok] The administrator password was changed (User ID: admin)');
}

/**
 * Runs every SQL statement of a .sql file and returns how many ran.
 * The SQL files contain "CREATE DATABASE" and "USE" lines for people who
 * import them in phpMyAdmin; they are skipped here because this script
 * already selected the database named in config.php.
 */
function run_sql_file(PDO $pdo, string $file): int
{
    $count = 0;
    foreach (split_sql_statements(file_get_contents($file)) as $statement) {
        if (preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $statement)) {
            continue;
        }
        $pdo->exec($statement);
        $count++;
    }
    return $count;
}

/**
 * Splits SQL text into single statements at each ";".
 * Semicolons inside quotes and comments are ignored.
 */
function split_sql_statements(string $sql): array
{
    $statements = [];
    $current = '';
    $quote = null;               // the quote character we are inside of, if any
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        // Inside a string or a `quoted name`: copy until the closing quote.
        if ($quote !== null) {
            $current .= $char;
            if ($char === '\\' && $quote !== '`') {        // escaped character, e.g. \'
                $current .= $next;
                $i++;
            } elseif ($char === $quote) {
                if ($next === $quote) {                    // doubled quote, e.g. ''
                    $current .= $next;
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        // "-- comment" or "# comment" until the end of the line
        if (($char === '-' && $next === '-' && ctype_space($sql[$i + 2] ?? ' ')) || $char === '#') {
            $end = strpos($sql, "\n", $i);
            $i = ($end === false) ? $length : $end;
            $current .= "\n";
            continue;
        }

        // /* block comment */
        if ($char === '/' && $next === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = ($end === false) ? $length : $end + 1;
            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
        } elseif ($char === ';') {
            if (trim($current) !== '') {
                $statements[] = trim($current);
            }
            $current = '';
            continue;
        }

        $current .= $char;
    }

    if (trim($current) !== '') {
        $statements[] = trim($current);
    }

    return $statements;
}

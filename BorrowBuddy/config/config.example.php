<?php
/**
 * BorrowBuddy - example configuration.
 *
 * Copy this file to "config.php" (in this same folder) and change the
 * values to match your computer. config.php is listed in .gitignore, so
 * your real database password is never uploaded to GitHub.
 *
 * If config.php does not exist, the application uses this file, whose
 * values are the default XAMPP settings.
 */
return [
    'db' => [
        'host' => '127.0.0.1',     // "localhost" also works
        'port' => 3306,            // default MySQL / MariaDB port in XAMPP
        'name' => 'borrowbuddy',   // database name
        'user' => 'root',          // XAMPP default user
        'pass' => '',              // XAMPP default: empty password
    ],
    'app' => [
        'timezone'        => 'Asia/Dhaka',  // used by PHP and MySQL date functions
        'daily_fine_rate' => 10.00,         // BDT per overdue day for new transactions
        'max_upload_mb'   => 2,             // maximum image size for uploads
        'debug'           => false,         // true = show error details (local testing only)
        'base_url'        => '',            // leave empty: detected automatically
    ],
];

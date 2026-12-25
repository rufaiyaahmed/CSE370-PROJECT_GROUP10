<?php
/**
 * Public website header + navigation bar.
 * Each page sets $pageTitle before including this file.
 */
$currentPage = basename($_SERVER['SCRIPT_NAME']);
if ($currentPage === 'item_details.php') {
    $currentPage = 'items.php';      // item details belongs to "Browse Items"
}

$navLinks = [
    'index.php'           => 'Home',
    'items.php'           => 'Browse Items',
    'lend_item.php'       => 'Lend an Item',
    'borrow_item.php'     => 'Borrow',
    'track_request.php'   => 'Track Request',
    'damage_response.php' => 'Damage Response',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? 'BorrowBuddy') ?> | BorrowBuddy</title>
    <meta name="description" content="BorrowBuddy lets university students borrow and lend calculators, textbooks, lab kits and other academic items.">
    <link rel="icon" type="image/svg+xml" href="<?= asset('images/logo.svg') ?>">
    <link rel="stylesheet" href="<?= asset('css/style.css') ?>">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to content</a>

<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="<?= url('index.php') ?>" aria-label="BorrowBuddy home">
            <img src="<?= asset('images/logo.svg') ?>" alt="" width="38" height="38">
            <span class="brand-text">Borrow<span>Buddy</span></span>
        </a>

        <button class="nav-toggle" type="button" aria-label="Open menu" aria-expanded="false"
                aria-controls="site-nav" data-nav-toggle>
            <?= icon('menu') ?>
        </button>

        <nav class="site-nav" id="site-nav" aria-label="Main navigation">
            <?php foreach ($navLinks as $file => $label): ?>
                <a href="<?= url($file) ?>"<?= $currentPage === $file ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>

            <?php if (is_admin_logged_in()): ?>
                <a href="<?= url('admin/dashboard.php') ?>" class="btn btn-navy btn-sm nav-admin"><?= icon('dashboard') ?> Dashboard</a>
            <?php else: ?>
                <a href="<?= url('admin/login.php') ?>" class="btn btn-navy btn-sm nav-admin"><?= icon('shield') ?> Admin</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main class="site-main" id="main-content">
    <?php if (!empty($_SESSION['flash'])): ?>
        <div class="container flash-area"><?php render_flashes(); ?></div>
    <?php endif; ?>

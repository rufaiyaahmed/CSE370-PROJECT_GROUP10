<?php
/**
 * Admin layout: sidebar + top bar.
 * Admin pages call require_admin(), set $pageTitle (and optionally
 * $pageSubtitle), then include this file.
 */
$currentPage = basename($_SERVER['SCRIPT_NAME']);
$activeMap = ['item_form.php' => 'items.php', 'damage_form.php' => 'damage_reports.php'];
$activePage = $activeMap[$currentPage] ?? $currentPage;

// Small counters beside the menu links: things that need the admin's attention
$sidebarCounts = db()->query(
    "SELECT
        (SELECT COUNT(*) FROM item WHERE approval_status = 'Pending' AND is_archived = 0) AS items,
        (SELECT COUNT(*) FROM borrow_request WHERE status = 'Pending') AS requests,
        (SELECT COUNT(*) FROM `transaction` WHERE status = 'Active' AND expected_return_date < CURDATE()) AS transactions,
        (SELECT COUNT(*) FROM damage_report WHERE report_status <> 'Resolved') AS damage"
)->fetch();

// file => [label, icon, counter, counter tooltip]
$sidebarLinks = [
    'dashboard.php'      => ['Dashboard', 'dashboard', 0, ''],
    'items.php'          => ['Items', 'box', (int) $sidebarCounts['items'], 'listings waiting for approval'],
    'requests.php'       => ['Borrow Requests', 'inbox', (int) $sidebarCounts['requests'], 'pending requests'],
    'transactions.php'   => ['Transactions', 'swap', (int) $sidebarCounts['transactions'], 'overdue transactions'],
    'fines.php'          => ['Overdue Fines', 'cash', 0, ''],
    'damage_reports.php' => ['Damage Reports', 'alert', (int) $sidebarCounts['damage'], 'unresolved damage reports'],
];
$adminName = current_admin_name();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? 'Admin') ?> | BorrowBuddy Admin</title>
    <link rel="icon" type="image/svg+xml" href="<?= asset('images/logo.svg') ?>">
    <link rel="stylesheet" href="<?= asset('css/style.css') ?>">
    <link rel="stylesheet" href="<?= asset('css/admin.css') ?>">
</head>
<body class="admin-body">
<div class="admin-layout">

    <aside class="sidebar" id="admin-sidebar" aria-label="Admin menu">
        <a class="brand brand-light" href="<?= url('admin/dashboard.php') ?>">
            <img src="<?= asset('images/logo.svg') ?>" alt="" width="36" height="36">
            <span class="brand-text">Borrow<span>Buddy</span></span>
        </a>
        <span class="sidebar-tag">Admin panel</span>

        <nav class="sidebar-nav">
            <?php foreach ($sidebarLinks as $file => [$label, $iconName, $count, $countTitle]): ?>
                <a href="<?= url('admin/' . $file) ?>"<?= $activePage === $file ? ' class="active" aria-current="page"' : '' ?>>
                    <?= icon($iconName) ?>
                    <span><?= e($label) ?></span>
                    <?php if ($count > 0): ?>
                        <span class="nav-count" title="<?= e($count . ' ' . $countTitle) ?>"><?= $count ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
            <a href="<?= url('index.php') ?>" target="_blank" rel="noopener"><?= icon('external') ?><span>View website</span></a>
            <a href="<?= url('admin/password.php') ?>"<?= $activePage === 'password.php' ? ' class="active" aria-current="page"' : '' ?>><?= icon('key') ?><span>Change password</span></a>
            <form method="post" action="<?= url('admin/logout.php') ?>">
                <?= csrf_field() ?>
                <button type="submit" class="sidebar-logout"><?= icon('logout') ?><span>Logout</span></button>
            </form>
        </div>
    </aside>
    <div class="sidebar-backdrop" data-sidebar-close></div>

    <div class="admin-main">
        <header class="admin-topbar">
            <button class="nav-toggle" type="button" aria-label="Open menu" aria-expanded="false"
                    aria-controls="admin-sidebar" data-nav-toggle>
                <?= icon('menu') ?>
            </button>
            <div class="topbar-title">
                <h1><?= e($pageTitle ?? 'Admin') ?></h1>
                <?php if (!empty($pageSubtitle)): ?><p><?= e($pageSubtitle) ?></p><?php endif; ?>
            </div>
            <div class="admin-user">
                <span class="avatar avatar-lg"><?= e(mb_substr($adminName, 0, 1)) ?></span>
                <span class="admin-user-text"><?= e($adminName) ?><small>Signed in as <?= e($_SESSION['admin_username'] ?? 'admin') ?></small></span>
            </div>
        </header>

        <div class="admin-content">
            <?php render_flashes(); ?>

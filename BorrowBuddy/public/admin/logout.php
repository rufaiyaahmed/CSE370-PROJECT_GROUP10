<?php
/**
 * Administrator logout. Only accepts a POST request with a valid CSRF
 * token, so another website cannot log the administrator out.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    admin_logout();
    flash('success', 'You have been logged out.');
    redirect(url('admin/login.php'));
}

// Opening this address directly does not log anyone out.
redirect(url(is_admin_logged_in() ? 'admin/dashboard.php' : 'admin/login.php'));

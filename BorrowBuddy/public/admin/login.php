<?php
/**
 * Administrator login.
 * The password is checked with password_verify() against the hash stored
 * in the ADMIN table; a successful login is remembered in the PHP session.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';

if (is_admin_logged_in()) {
    redirect(url('admin/dashboard.php'));
}

$username = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $username = input('username');
    $password = (string) ($_POST['password'] ?? '');
    $secondsLocked = ($_SESSION['login_locked_until'] ?? 0) - time();

    if ($secondsLocked > 0) {
        $error = "Too many failed attempts. Please wait {$secondsLocked} seconds and try again.";
    } elseif ($username === '' || $password === '') {
        $error = 'Please enter your User ID and password.';
    } elseif (admin_login($username, $password)) {
        unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
        flash('success', 'Welcome back, ' . current_admin_name() . '!');
        redirect(url('admin/dashboard.php'));
    } else {
        // Count wrong attempts; after too many, block the form for a short time.
        $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
        if ($_SESSION['login_attempts'] >= LOGIN_MAX_ATTEMPTS) {
            $_SESSION['login_attempts'] = 0;
            $_SESSION['login_locked_until'] = time() + LOGIN_LOCK_SECONDS;
            $error = 'Too many failed attempts. Please wait ' . LOGIN_LOCK_SECONDS . ' seconds and try again.';
        } else {
            $error = 'Incorrect User ID or password. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Login | BorrowBuddy</title>
    <link rel="icon" type="image/svg+xml" href="<?= asset('images/logo.svg') ?>">
    <link rel="stylesheet" href="<?= asset('css/style.css') ?>">
    <link rel="stylesheet" href="<?= asset('css/admin.css') ?>">
</head>
<body>
<div class="login-page">
    <aside class="login-side">
        <a class="brand brand-light" href="<?= url('index.php') ?>">
            <img src="<?= asset('images/logo.svg') ?>" alt="" width="40" height="40">
            <span class="brand-text">Borrow<span>Buddy</span></span>
        </a>
        <div>
            <h2>Manage borrowing across campus.</h2>
            <ul>
                <li><?= icon('check') ?> Approve item listings and borrow requests</li>
                <li><?= icon('check') ?> Record returns and track overdue fines</li>
                <li><?= icon('check') ?> Handle damage reports and disputes</li>
            </ul>
        </div>
        <small>CSE370 Database Systems Project</small>
    </aside>

    <main class="login-main">
        <div class="card login-card">
            <span class="eyebrow">Administrator</span>
            <h1>Sign in</h1>
            <p class="muted">Use your administrator User ID and password.</p>

            <?php render_flashes(); ?>
            <?php if ($error): ?>
                <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
            <?php endif; ?>

            <form method="post" action="<?= url('admin/login.php') ?>">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label for="username">User ID</label>
                    <input type="text" id="username" name="username" value="<?= e($username) ?>"
                           autocomplete="username" required autofocus>
                </div>
                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="password-field">
                        <input type="password" id="password" name="password" autocomplete="current-password" required>
                        <button type="button" class="password-toggle" data-password-toggle="password">Show</button>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-lg"><?= icon('shield') ?> Log in</button>
            </form>

            <p class="text-center" style="margin: 18px 0 0;">
                <a href="<?= url('index.php') ?>"><?= icon('arrow-left') ?> Back to the website</a>
            </p>
        </div>
    </main>
</div>
<script src="<?= asset('js/main.js') ?>"></script>
</body>
</html>

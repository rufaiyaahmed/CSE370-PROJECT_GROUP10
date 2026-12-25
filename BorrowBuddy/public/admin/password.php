<?php
/**
 * Change the administrator password.
 * Needs the current password; the new one is stored only as a
 * password_hash() value. Important on a public website, where the demo
 * password "admin123" must be replaced.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $current = (string) ($_POST['current_password'] ?? '');
    $new     = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    $stmt = db()->prepare('SELECT password_hash FROM admin WHERE user_id = ?');
    $stmt->execute([current_admin_id()]);
    $hash = (string) $stmt->fetchColumn();

    if (!password_verify($current, $hash)) {
        $errors['current_password'] = 'Your current password is not correct.';
    }
    if (strlen($new) < 8 || strlen($new) > 72) {
        $errors['new_password'] = 'Use 8 to 72 characters.';
    } elseif ($new === $current) {
        $errors['new_password'] = 'Choose a password that is different from the current one.';
    }
    if ($confirm !== $new) {
        $errors['confirm_password'] = 'The two new passwords do not match.';
    }

    if (!$errors) {
        db()->prepare('UPDATE admin SET password_hash = ? WHERE user_id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), current_admin_id()]);
        session_regenerate_id(true);
        $_SESSION['admin_uses_demo_password'] = false;
        flash('success', 'Your password was changed. Use the new password the next time you log in.');
        redirect(url('admin/dashboard.php'));
    }
}

$pageTitle = 'Change password';
$pageSubtitle = 'Password of the administrator account "' . ($_SESSION['admin_username'] ?? 'admin') . '"';
require __DIR__ . '/../../includes/admin_header.php';
?>

<form class="card form-panel password-panel" method="post" action="<?= url('admin/password.php') ?>" novalidate>
    <?= csrf_field() ?>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert"><span>Please correct the highlighted fields and try again.</span></div>
    <?php endif; ?>

    <div class="form-group<?= error_class($errors, 'current_password') ?>">
        <label for="current_password">Current password<span class="required">*</span></label>
        <div class="password-field">
            <input type="password" id="current_password" name="current_password" autocomplete="current-password" required autofocus>
            <button type="button" class="password-toggle" data-password-toggle="current_password">Show</button>
        </div>
        <?= field_error($errors, 'current_password') ?>
    </div>
    <div class="form-group<?= error_class($errors, 'new_password') ?>">
        <label for="new_password">New password<span class="required">*</span></label>
        <div class="password-field">
            <input type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="8" maxlength="72" required>
            <button type="button" class="password-toggle" data-password-toggle="new_password">Show</button>
        </div>
        <span class="help-text">At least 8 characters. A short sentence is easy to remember and hard to guess.</span>
        <?= field_error($errors, 'new_password') ?>
    </div>
    <div class="form-group<?= error_class($errors, 'confirm_password') ?>">
        <label for="confirm_password">Repeat the new password<span class="required">*</span></label>
        <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" maxlength="72" required>
        <?= field_error($errors, 'confirm_password') ?>
    </div>

    <div class="form-actions">
        <a class="btn btn-ghost" href="<?= url('admin/dashboard.php') ?>">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('key') ?> Save new password</button>
    </div>
</form>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

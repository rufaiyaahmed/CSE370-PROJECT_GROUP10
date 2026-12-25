<?php
/**
 * Lend an Item (Feature 1): a student submits an item for lending.
 * The listing stays "Pending" (hidden from the public) until an
 * administrator approves it. The student receives an LS-... reference
 * to follow the approval.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$form = [
    'full_name' => '', 'student_id' => '', 'email' => '', 'phone' => '',
    'item_name' => '', 'category' => '', 'item_condition' => 'Good',
    'max_borrow_days' => '7', 'description' => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    foreach (array_keys($form) as $field) {
        $form[$field] = input($field);
    }

    // 1. Validate every field on the server
    $student = validate_student_details($form, $errors);

    if (text_length($form['item_name']) < 3 || text_length($form['item_name']) > 100) {
        $errors['item_name'] = 'The item name must be 3 to 100 characters long.';
    }
    if (!in_array($form['category'], item_categories(), true)) {
        $errors['category'] = 'Please choose a category.';
    }
    if (!in_array($form['item_condition'], item_conditions(), true)) {
        $errors['item_condition'] = 'Please choose the condition of the item.';
    }
    $maxDays = filter_var($form['max_borrow_days'], FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => MAX_BORROW_DAYS]]);
    if ($maxDays === false) {
        $errors['max_borrow_days'] = 'Choose a borrowing period between 1 and ' . MAX_BORROW_DAYS . ' days.';
    }
    if (text_length($form['description']) < 10 || text_length($form['description']) > 1000) {
        $errors['description'] = 'Describe the item in 10 to 1000 characters.';
    }

    // 2. Save the optional photo only when everything else is valid
    $imageFile = null;
    if (!$errors) {
        try {
            $imageFile = upload_image('image', ITEM_UPLOAD_DIR, 'item_');
        } catch (UserInputException $e) {
            $errors['image'] = $e->getMessage();
        }
    }

    // 3. Save the student and the listing together (database transaction)
    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $owner = find_or_create_student($student);
            $trackingCode = generate_tracking_code('LS');

            $stmt = $pdo->prepare(
                "INSERT INTO item (item_name, description, category, item_condition, max_borrow_days,
                                   image_path, owner_student_id, tracking_code,
                                   availability_status, approval_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Available', 'Pending')"
            );
            $stmt->execute([
                $form['item_name'], $form['description'], $form['category'], $form['item_condition'],
                $maxDays, $imageFile, $owner['student_id'], $trackingCode,
            ]);

            notify($owner['user_id'], 'Listing', 'Your listing "' . $form['item_name'] . '" was submitted and is waiting for approval.');
            $pdo->commit();

            remember_tracking_code($trackingCode);
            $_SESSION['submitted_listing'] = ['code' => $trackingCode, 'item_name' => $form['item_name']];
            redirect(url('lend_item.php?submitted=1'));
        } catch (UserInputException $e) {      // a problem the student can fix
            $pdo->rollBack();
            delete_upload(ITEM_UPLOAD_DIR, $imageFile);
            $errors['general'] = $e->getMessage();
        } catch (Throwable $e) {               // unexpected error: undo and report it
            $pdo->rollBack();
            delete_upload(ITEM_UPLOAD_DIR, $imageFile);
            throw $e;
        }
    }
}

// After a successful submission the page shows the tracking reference once.
$submitted = null;
if (isset($_GET['submitted']) && isset($_SESSION['submitted_listing'])) {
    $submitted = $_SESSION['submitted_listing'];
    unset($_SESSION['submitted_listing']);
}

$pageTitle = 'Lend an Item';
require __DIR__ . '/../includes/header.php';
?>

<section class="page-header">
    <div class="container">
        <div class="breadcrumb"><a href="<?= url('index.php') ?>">Home</a> / Lend an item</div>
        <h1>Lend an item</h1>
        <p>Share something you are not using. An administrator reviews every listing before it appears on BorrowBuddy.</p>
    </div>
</section>

<section class="section-tight">
    <div class="container">

    <?php if ($submitted): ?>
        <div class="card success-card">
            <div class="success-icon"><?= icon('check') ?></div>
            <h2>Thank you! Your listing was submitted.</h2>
            <p class="muted">"<?= e($submitted['item_name']) ?>" is now waiting for approval. Save your private tracking reference to check its status:</p>
            <div class="code-box">
                <code><?= e($submitted['code']) ?></code>
                <button type="button" class="btn btn-sm" data-copy="<?= e($submitted['code']) ?>"><?= icon('copy') ?> Copy</button>
            </div>
            <p class="help-text" style="justify-content: center;"><?= icon('shield') ?> Keep this reference private. It is the only way to see your listing's status.</p>
            <div class="form-actions" style="justify-content: center; margin-top: 20px;">
                <a class="btn btn-primary" href="<?= url('track_request.php') ?>"><?= icon('search') ?> Track my listing</a>
                <a class="btn btn-outline" href="<?= url('lend_item.php') ?>"><?= icon('plus') ?> List another item</a>
            </div>
        </div>
    <?php else: ?>

        <div class="form-layout">
            <form class="card" method="post" enctype="multipart/form-data" novalidate>
                <?= csrf_field() ?>

                <?php if ($errors): ?>
                    <div class="alert alert-error" role="alert">
                        <span><?= e($errors['general'] ?? 'Please correct the highlighted fields and try again.') ?></span>
                    </div>
                <?php endif; ?>

                <div class="form-section">
                    <h2 class="form-section-title"><span class="step-number">1</span> Your details</h2>
                    <div class="form-grid">
                        <div class="form-group<?= error_class($errors, 'full_name') ?>">
                            <label for="full_name">Full name<span class="required">*</span></label>
                            <input type="text" id="full_name" name="full_name" value="<?= e($form['full_name']) ?>" maxlength="100" required autocomplete="name">
                            <?= field_error($errors, 'full_name') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'student_id') ?>">
                            <label for="student_id">University student ID<span class="required">*</span></label>
                            <input type="text" id="student_id" name="student_id" value="<?= e($form['student_id']) ?>" maxlength="20" required placeholder="e.g. 22101077">
                            <?= field_error($errors, 'student_id') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'email') ?>">
                            <label for="email">Email address<span class="required">*</span></label>
                            <input type="email" id="email" name="email" value="<?= e($form['email']) ?>" maxlength="100" required autocomplete="email">
                            <?= field_error($errors, 'email') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'phone') ?>">
                            <label for="phone">Contact number<span class="required">*</span></label>
                            <input type="tel" id="phone" name="phone" value="<?= e($form['phone']) ?>" maxlength="20" required autocomplete="tel" placeholder="e.g. 01712345678">
                            <?= field_error($errors, 'phone') ?>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <h2 class="form-section-title"><span class="step-number">2</span> About the item</h2>
                    <div class="form-grid">
                        <div class="form-group full<?= error_class($errors, 'item_name') ?>">
                            <label for="item_name">Item name<span class="required">*</span></label>
                            <input type="text" id="item_name" name="item_name" value="<?= e($form['item_name']) ?>" maxlength="100" required placeholder="e.g. Casio fx-991EX Scientific Calculator">
                            <?= field_error($errors, 'item_name') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'category') ?>">
                            <label for="category">Category<span class="required">*</span></label>
                            <select id="category" name="category" required>
                                <option value="">Choose a category</option>
                                <?php foreach (item_categories() as $option): ?>
                                    <option value="<?= e($option) ?>"<?= $form['category'] === $option ? ' selected' : '' ?>><?= e($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'category') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'item_condition') ?>">
                            <label for="item_condition">Condition<span class="required">*</span></label>
                            <select id="item_condition" name="item_condition" required>
                                <?php foreach (item_conditions() as $option): ?>
                                    <option value="<?= e($option) ?>"<?= $form['item_condition'] === $option ? ' selected' : '' ?>><?= e($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'item_condition') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'max_borrow_days') ?>">
                            <label for="max_borrow_days">Maximum borrowing duration (days)<span class="required">*</span></label>
                            <input type="number" id="max_borrow_days" name="max_borrow_days" value="<?= e($form['max_borrow_days']) ?>" min="1" max="<?= MAX_BORROW_DAYS ?>" required>
                            <?= field_error($errors, 'max_borrow_days') ?>
                        </div>
                        <div class="form-group full<?= error_class($errors, 'description') ?>">
                            <label for="description">Description<span class="required">*</span></label>
                            <textarea id="description" name="description" maxlength="1000" required placeholder="What is included? Any marks, missing parts or special instructions?"><?= e($form['description']) ?></textarea>
                            <?= field_error($errors, 'description') ?>
                        </div>
                        <div class="form-group full<?= error_class($errors, 'image') ?>">
                            <label for="image">Photo (optional)</label>
                            <div class="file-drop">
                                <div class="image-preview" id="image-preview"><?= icon('upload') ?></div>
                                <div>
                                    <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/gif,image/webp"
                                           data-preview="image-preview" data-max-bytes="<?= MAX_UPLOAD_BYTES ?>">
                                    <p class="help-text">JPG, PNG, GIF or WEBP, up to <?= round(MAX_UPLOAD_BYTES / 1048576, 1) ?> MB.</p>
                                </div>
                            </div>
                            <span class="field-error" id="image-error"><?= e($errors['image'] ?? '') ?></span>
                        </div>
                    </div>
                </div>

                <div class="form-actions">
                    <a class="btn btn-ghost" href="<?= url('items.php') ?>">Cancel</a>
                    <button type="submit" class="btn btn-primary btn-lg"><?= icon('upload') ?> Submit listing</button>
                </div>
            </form>

            <aside class="card side-card">
                <h3>How lending works</h3>
                <ul class="check-list">
                    <li><?= icon('check') ?><span>An administrator checks your listing before it is shown to other students.</span></li>
                    <li><?= icon('check') ?><span>You choose the maximum number of days your item can be borrowed.</span></li>
                    <li><?= icon('check') ?><span>Borrowers pay <?= e(format_money(DAILY_FINE_RATE)) ?> for each day they return it late.</span></li>
                    <li><?= icon('check') ?><span>If your item is damaged, the administrator records a damage report and agrees on compensation.</span></li>
                    <li><?= icon('check') ?><span>Only your first name and last initial are shown publicly.</span></li>
                </ul>
            </aside>
        </div>

    <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

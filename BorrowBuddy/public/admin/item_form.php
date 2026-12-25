<?php
/**
 * Admin - Add or edit an item (Feature 1).
 * Items added by the administrator are approved straight away. The owner is
 * either a student or the BorrowBuddy inventory (no student owner).
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// Editing an existing item?
$itemId = (int) ($_GET['id'] ?? 0);
$item = null;
if ($itemId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM item WHERE item_id = ?');
    $stmt->execute([$itemId]);
    $item = $stmt->fetch() ?: null;
    if (!$item) {
        flash('error', 'That item does not exist.');
        redirect(url('admin/items.php'));
    }
}
$isEdit = $item !== null;
$isBorrowed = $isEdit && $item['availability_status'] === 'Borrowed';

// Students who can be chosen as the owner
$students = $pdo->query(
    'SELECT s.student_id, u.name FROM student s JOIN `user` u ON u.user_id = s.user_id ORDER BY u.name'
)->fetchAll();
$studentIds = array_column($students, 'student_id');

$form = [
    'item_name'           => $item['item_name'] ?? '',
    'category'            => $item['category'] ?? '',
    'item_condition'      => $item['item_condition'] ?? 'Good',
    'max_borrow_days'     => (string) ($item['max_borrow_days'] ?? '7'),
    'description'         => $item['description'] ?? '',
    'owner_student_id'    => $item['owner_student_id'] ?? '',
    'approval_status'     => $item['approval_status'] ?? 'Approved',
    'availability_status' => $item['availability_status'] ?? 'Available',
    'admin_note'          => $item['admin_note'] ?? '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    foreach (array_keys($form) as $field) {
        $form[$field] = input($field);
    }

    if (text_length($form['item_name']) < 3 || text_length($form['item_name']) > 100) {
        $errors['item_name'] = 'The item name must be 3 to 100 characters long.';
    }
    if (!in_array($form['category'], item_categories(), true)) {
        $errors['category'] = 'Please choose a category.';
    }
    if (!in_array($form['item_condition'], item_conditions(), true)) {
        $errors['item_condition'] = 'Please choose a condition.';
    }
    $maxDays = filter_var($form['max_borrow_days'], FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => MAX_BORROW_DAYS]]);
    if ($maxDays === false) {
        $errors['max_borrow_days'] = 'Choose between 1 and ' . MAX_BORROW_DAYS . ' days.';
    }
    if (text_length($form['description']) < 10 || text_length($form['description']) > 1000) {
        $errors['description'] = 'The description must be 10 to 1000 characters long.';
    }
    if ($form['owner_student_id'] !== '' && !in_array($form['owner_student_id'], $studentIds, true)) {
        $errors['owner_student_id'] = 'Please choose an owner from the list.';
    }
    if (!in_array($form['approval_status'], ['Pending', 'Approved', 'Rejected'], true)) {
        $errors['approval_status'] = 'Please choose an approval status.';
    }
    if (text_length($form['admin_note']) > 255) {
        $errors['admin_note'] = 'Keep the note under 255 characters.';
    }

    // A borrowed item keeps "Borrowed" until its return is recorded.
    if ($isBorrowed) {
        $form['availability_status'] = 'Borrowed';
        if ($form['approval_status'] !== 'Approved') {
            $errors['approval_status'] = 'This item is borrowed right now, so it must stay approved until it is returned.';
        }
    } elseif (!in_array($form['availability_status'], ['Available', 'Unavailable'], true)) {
        $errors['availability_status'] = 'Choose Available or Unavailable.';
    }

    // Optional new photo, or removal of the current photo
    $newImage = null;
    if (!$errors) {
        try {
            $newImage = upload_image('image', ITEM_UPLOAD_DIR, 'item_');
        } catch (UserInputException $e) {
            $errors['image'] = $e->getMessage();
        }
    }

    if (!$errors) {
        $oldImage = $item['image_path'] ?? null;
        $imagePath = $oldImage;
        if ($newImage !== null) {
            $imagePath = $newImage;
        } elseif (isset($_POST['remove_image'])) {
            $imagePath = null;
        }

        $values = [
            $form['item_name'], $form['description'], $form['category'], $form['item_condition'],
            $maxDays, $form['availability_status'], $form['approval_status'], $imagePath,
            $form['owner_student_id'] !== '' ? $form['owner_student_id'] : null,
            $form['admin_note'] !== '' ? $form['admin_note'] : null,
        ];

        $pdo->beginTransaction();
        try {
            if ($isEdit) {
                $values[] = $itemId;
                $pdo->prepare(
                    'UPDATE item
                     SET item_name = ?, description = ?, category = ?, item_condition = ?, max_borrow_days = ?,
                         availability_status = ?, approval_status = ?, image_path = ?, owner_student_id = ?, admin_note = ?
                     WHERE item_id = ?'
                )->execute($values);

                // An item that is no longer approved cannot be borrowed: cancel its pending requests.
                if ($item['approval_status'] === 'Approved' && $form['approval_status'] !== 'Approved') {
                    cancel_pending_requests($itemId, $form['item_name'], 'The item is no longer offered on BorrowBuddy.');
                }
            } else {
                $pdo->prepare(
                    'INSERT INTO item (item_name, description, category, item_condition, max_borrow_days,
                                       availability_status, approval_status, image_path, owner_student_id, admin_note)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute($values);
                $itemId = (int) $pdo->lastInsertId();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            delete_upload(ITEM_UPLOAD_DIR, $newImage);
            throw $e;
        }

        // Remove the old photo file once the database no longer uses it
        if ($oldImage !== null && $oldImage !== $imagePath) {
            delete_upload(ITEM_UPLOAD_DIR, $oldImage);
        }

        flash('success', $isEdit ? "\"{$form['item_name']}\" was updated." : "\"{$form['item_name']}\" was added to the inventory.");
        redirect(url('admin/items.php'));
    }
}

$pageTitle = $isEdit ? 'Edit item' : 'Add new item';
$pageSubtitle = $isEdit ? 'Item #' . $itemId . ' · ' . $item['item_name'] : 'Items added here are approved immediately';
require __DIR__ . '/../../includes/admin_header.php';
?>

<p><a href="<?= url('admin/items.php') ?>"><?= icon('arrow-left') ?> Back to items</a></p>

<form class="card form-panel" method="post" enctype="multipart/form-data" novalidate>
    <?= csrf_field() ?>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert"><span>Please correct the highlighted fields and try again.</span></div>
    <?php endif; ?>

    <div class="form-section">
        <h2 class="form-section-title"><span class="step-number">1</span> Item details</h2>
        <div class="form-grid">
            <div class="form-group full<?= error_class($errors, 'item_name') ?>">
                <label for="item_name">Item name<span class="required">*</span></label>
                <input type="text" id="item_name" name="item_name" value="<?= e($form['item_name']) ?>" maxlength="100" required>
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
                <select id="item_condition" name="item_condition">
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
            <div class="form-group<?= error_class($errors, 'owner_student_id') ?>">
                <label for="owner_student_id">Owner</label>
                <select id="owner_student_id" name="owner_student_id">
                    <option value="">BorrowBuddy inventory (no student owner)</option>
                    <?php foreach ($students as $student): ?>
                        <option value="<?= e($student['student_id']) ?>"<?= $form['owner_student_id'] === $student['student_id'] ? ' selected' : '' ?>>
                            <?= e($student['name']) ?> (<?= e($student['student_id']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($errors, 'owner_student_id') ?>
            </div>
            <div class="form-group full<?= error_class($errors, 'description') ?>">
                <label for="description">Description<span class="required">*</span></label>
                <textarea id="description" name="description" maxlength="1000" required><?= e($form['description']) ?></textarea>
                <?= field_error($errors, 'description') ?>
            </div>
            <div class="form-group full<?= error_class($errors, 'image') ?>">
                <label for="image">Photo (optional)</label>
                <?php if (!empty($item['image_path'])): ?>
                    <div class="current-image">
                        <img src="<?= e(item_image_url($item['image_path'])) ?>" alt="Current photo">
                        <label class="checkbox"><input type="checkbox" name="remove_image" value="1"> Remove the current photo</label>
                    </div>
                <?php endif; ?>
                <div class="file-drop">
                    <div class="image-preview" id="image-preview"><?= icon('upload') ?></div>
                    <div>
                        <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/gif,image/webp"
                               data-preview="image-preview" data-max-bytes="<?= MAX_UPLOAD_BYTES ?>">
                        <p class="help-text">JPG, PNG, GIF or WEBP, up to <?= round(MAX_UPLOAD_BYTES / 1048576, 1) ?> MB. A new photo replaces the current one.</p>
                    </div>
                </div>
                <span class="field-error" id="image-error"><?= e($errors['image'] ?? '') ?></span>
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title"><span class="step-number">2</span> Status</h2>
        <div class="form-grid">
            <div class="form-group<?= error_class($errors, 'approval_status') ?>">
                <label for="approval_status">Approval status</label>
                <select id="approval_status" name="approval_status">
                    <?php foreach (['Pending', 'Approved', 'Rejected'] as $option): ?>
                        <option value="<?= $option ?>"<?= $form['approval_status'] === $option ? ' selected' : '' ?>><?= $option ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($errors, 'approval_status') ?>
                <p class="help-text">Only approved items appear on the public website.</p>
            </div>
            <div class="form-group<?= error_class($errors, 'availability_status') ?>">
                <label for="availability_status">Availability</label>
                <?php if ($isBorrowed): ?>
                    <input type="text" value="Borrowed" disabled>
                    <input type="hidden" name="availability_status" value="Borrowed">
                    <p class="help-text">Borrowed until the return is recorded on the Transactions page.</p>
                <?php else: ?>
                    <select id="availability_status" name="availability_status">
                        <?php foreach (['Available', 'Unavailable'] as $option): ?>
                            <option value="<?= $option ?>"<?= $form['availability_status'] === $option ? ' selected' : '' ?>><?= $option ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="help-text">"Borrowed" is set automatically when a request is approved.</p>
                <?php endif; ?>
                <?= field_error($errors, 'availability_status') ?>
            </div>
            <div class="form-group full<?= error_class($errors, 'admin_note') ?>">
                <label for="admin_note">Note for the owner (optional)</label>
                <input type="text" id="admin_note" name="admin_note" value="<?= e($form['admin_note']) ?>" maxlength="255"
                       placeholder="For example, the reason a listing was rejected">
                <?= field_error($errors, 'admin_note') ?>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <a class="btn btn-ghost" href="<?= url('admin/items.php') ?>">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= $isEdit ? 'Save changes' : 'Add item' ?></button>
    </div>
</form>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

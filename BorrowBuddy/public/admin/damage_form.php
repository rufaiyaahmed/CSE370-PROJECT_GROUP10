<?php
/**
 * Admin - Create or manage a damage report (Feature 4).
 *
 * One report per transaction (UNIQUE key). The administrator records the
 * damage, uploads photo evidence (stored privately outside public/), can
 * record the borrower's response, sets the compensation and its payment
 * status, and finally resolves the report.
 *
 * Rule (also a CHECK constraint in MySQL): no compensation means the
 * payment status is "Not Applicable"; otherwise it is Unpaid or Paid.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

$reportId = (int) ($_GET['id'] ?? 0);
$report = null;

if ($reportId > 0) {
    $stmt = $pdo->prepare(
        'SELECT d.*, td.item_id, td.item_name, td.category, td.borrower_name, td.borrower_email, td.borrower_phone,
                td.borrower_user_id, td.student_id, td.tracking_code, td.borrow_date, td.expected_return_date,
                td.actual_return_date, td.status AS transaction_status, i.availability_status, au.name AS admin_name
         FROM damage_report d
         JOIN transaction_details td ON td.transaction_id = d.transaction_id
         JOIN item i                 ON i.item_id = td.item_id
         JOIN `user` au              ON au.user_id = d.admin_id
         WHERE d.report_id = ?'
    );
    $stmt->execute([$reportId]);
    $report = $stmt->fetch() ?: null;
    if (!$report) {
        flash('error', 'That damage report does not exist.');
        redirect(url('admin/damage_reports.php'));
    }
}
$isEdit = $report !== null;

/** Transaction details needed by the form (or null). */
function damage_transaction(int $transactionId): ?array
{
    $stmt = db()->prepare(
        'SELECT td.*, i.availability_status
         FROM transaction_details td
         JOIN item i ON i.item_id = td.item_id
         WHERE td.transaction_id = ?'
    );
    $stmt->execute([$transactionId]);
    return $stmt->fetch() ?: null;
}

// Creating: transactions that do not have a report yet (returned ones first)
$choices = [];
$selected = $isEdit ? $report : null;
if (!$isEdit) {
    $choices = $pdo->query(
        "SELECT transaction_id, item_name, borrower_name, student_id, status, borrow_date, actual_return_date
         FROM transaction_details
         WHERE damage_report_id IS NULL
         ORDER BY (status = 'Returned') DESC, COALESCE(actual_return_date, borrow_date) DESC, transaction_id DESC"
    )->fetchAll();

    $preselected = (int) ($_GET['transaction_id'] ?? 0);
    if ($preselected > 0) {
        $selected = damage_transaction($preselected);
        if ($selected && $selected['damage_report_id']) {
            flash('info', 'This transaction already has a damage report.');
            redirect(url('admin/damage_form.php?id=' . (int) $selected['damage_report_id']));
        }
    }
}

$form = [
    'transaction_id'      => (string) ($selected['transaction_id'] ?? ''),
    'description'         => $report['description'] ?? '',
    'borrower_response'   => $report['borrower_response'] ?? '',
    'compensation_amount' => $isEdit ? number_format((float) $report['compensation_amount'], 2, '.', '') : '0',
    'payment_status'      => $report['payment_status'] ?? 'Not Applicable',
    'report_status'       => $report['report_status'] ?? 'Open',
    'final_resolution'    => $report['final_resolution'] ?? '',
];
$markUnavailable = false;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    foreach (array_keys($form) as $field) {
        $form[$field] = input($field);
    }
    if ($isEdit) {
        $form['transaction_id'] = (string) $report['transaction_id'];
    }
    $markUnavailable = isset($_POST['mark_unavailable']);

    // --- Validation ---
    if (!$isEdit) {
        $selected = ctype_digit($form['transaction_id']) ? damage_transaction((int) $form['transaction_id']) : null;
        if (!$selected) {
            $errors['transaction_id'] = 'Please choose the transaction this damage belongs to.';
        } elseif ($selected['damage_report_id']) {
            $errors['transaction_id'] = 'This transaction already has a damage report.';
        }
    }
    if (text_length($form['description']) < 10 || text_length($form['description']) > 2000) {
        $errors['description'] = 'Describe the damage in 10 to 2000 characters.';
    }
    if (text_length($form['borrower_response']) > 2000) {
        $errors['borrower_response'] = 'Keep the response under 2000 characters.';
    }

    $amount = 0.0;
    if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $form['compensation_amount']) || (float) $form['compensation_amount'] > 100000) {
        $errors['compensation_amount'] = 'Enter an amount from 0 to 100000 (up to 2 decimals).';
    } else {
        $amount = round((float) $form['compensation_amount'], 2);
    }

    // No compensation -> "Not Applicable"; with compensation -> Unpaid or Paid
    if ($amount == 0) {
        $form['payment_status'] = 'Not Applicable';
    } elseif (!in_array($form['payment_status'], ['Unpaid', 'Paid'], true)) {
        $form['payment_status'] = 'Unpaid';
    }

    if (!in_array($form['report_status'], ['Open', 'Under Review', 'Resolved'], true)) {
        $errors['report_status'] = 'Please choose a report status.';
    }
    if ($form['report_status'] === 'Resolved' && text_length($form['final_resolution']) < 5) {
        $errors['final_resolution'] = 'Write the final resolution before marking the report as resolved.';
    } elseif (text_length($form['final_resolution']) > 2000) {
        $errors['final_resolution'] = 'Keep the resolution under 2000 characters.';
    }

    // --- Optional photo evidence (private folder) ---
    $newEvidence = null;
    if (!$errors) {
        try {
            $newEvidence = upload_image('evidence', EVIDENCE_UPLOAD_DIR, 'evidence_');
        } catch (UserInputException $e) {
            $errors['evidence'] = $e->getMessage();
        }
    }

    if (!$errors) {
        $oldEvidence = $report['evidence_image'] ?? null;
        $evidence = $oldEvidence;
        if ($newEvidence !== null) {
            $evidence = $newEvidence;
        } elseif (isset($_POST['remove_evidence'])) {
            $evidence = null;
        }

        $values = [
            $form['description'], $evidence, $form['borrower_response'] !== '' ? $form['borrower_response'] : null,
            $amount, $form['report_status'], $form['payment_status'],
            $form['final_resolution'] !== '' ? $form['final_resolution'] : null,
        ];
        $borrowerUserId = (int) $selected['borrower_user_id'];
        $itemName = $selected['item_name'];

        $pdo->beginTransaction();
        try {
            if ($isEdit) {
                $values[] = $reportId;
                $pdo->prepare(
                    'UPDATE damage_report
                     SET description = ?, evidence_image = ?, borrower_response = ?, compensation_amount = ?,
                         report_status = ?, payment_status = ?, final_resolution = ?
                     WHERE report_id = ?'
                )->execute($values);

                if ($form['report_status'] === 'Resolved' && $report['report_status'] !== 'Resolved') {
                    notify($borrowerUserId, 'Damage', "The damage report for \"$itemName\" was resolved: " . $form['final_resolution']);
                }
            } else {
                array_unshift($values, (int) $selected['transaction_id'], current_admin_id());
                $pdo->prepare(
                    'INSERT INTO damage_report (transaction_id, admin_id, description, evidence_image, borrower_response,
                                                compensation_amount, report_status, payment_status, final_resolution)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute($values);
                $reportId = (int) $pdo->lastInsertId();

                notify($borrowerUserId, 'Damage', "A damage report was opened for \"$itemName\"."
                    . ' Open the Damage Response page with your tracking reference to read it and reply.');
            }

            // Optionally take the item out of circulation until it is repaired
            if ($markUnavailable) {
                $pdo->prepare("UPDATE item SET availability_status = 'Unavailable' WHERE item_id = ? AND availability_status = 'Available'")
                    ->execute([$selected['item_id']]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            delete_upload(EVIDENCE_UPLOAD_DIR, $newEvidence);
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
                flash('error', 'This transaction already has a damage report.');
                redirect(url('admin/damage_reports.php'));
            }
            throw $e;
        }

        if ($oldEvidence !== null && $oldEvidence !== $evidence) {
            delete_upload(EVIDENCE_UPLOAD_DIR, $oldEvidence);
        }

        flash('success', $isEdit ? "Damage report #$reportId was updated." : "Damage report #$reportId was created for \"$itemName\".");
        redirect(url('admin/damage_reports.php'));
    }
}

$pageTitle = $isEdit ? 'Damage report #' . $reportId : 'New damage report';
$pageSubtitle = $isEdit ? $report['item_name'] . ' · ' . $report['borrower_name'] : 'Record damage found on a borrowed item';
require __DIR__ . '/../../includes/admin_header.php';
?>

<p><a href="<?= url('admin/damage_reports.php') ?>"><?= icon('arrow-left') ?> Back to damage reports</a></p>

<?php if ($selected): ?>
    <section class="panel form-panel">
        <div class="panel-header">
            <div>
                <h2>Transaction #<?= (int) $selected['transaction_id'] ?></h2>
                <p><?= e($selected['tracking_code']) ?></p>
            </div>
            <?= status_badge($selected[$isEdit ? 'transaction_status' : 'status']) ?>
        </div>
        <div class="panel-body info-grid">
            <div><span class="label">Item</span><?= e($selected['item_name']) ?></div>
            <div><span class="label">Borrower</span><?= e($selected['borrower_name']) ?> (<?= e($selected['student_id']) ?>)</div>
            <div><span class="label">Email</span><?= e($selected['borrower_email']) ?></div>
            <div><span class="label">Contact number</span><?= e($selected['borrower_phone'] ?? '—') ?></div>
            <div><span class="label">Borrowed</span><?= e(format_date($selected['borrow_date'])) ?></div>
            <div><span class="label">Due</span><?= e(format_date($selected['expected_return_date'])) ?></div>
            <div><span class="label">Returned</span><?= e(format_date($selected['actual_return_date'])) ?></div>
            <div><span class="label">Item availability</span><?= status_badge($selected['availability_status']) ?></div>
            <?php if ($isEdit): ?>
                <div><span class="label">Report created</span><?= e(format_datetime($report['created_at'])) ?></div>
                <div><span class="label">Recorded by</span><?= e($report['admin_name']) ?></div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<form class="card form-panel" method="post" enctype="multipart/form-data" novalidate>
    <?= csrf_field() ?>

    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert"><span>Please correct the highlighted fields and try again.</span></div>
    <?php endif; ?>

    <div class="form-section">
        <h2 class="form-section-title"><span class="step-number">1</span> Damage</h2>
        <div class="form-grid">
            <?php if (!$isEdit): ?>
                <div class="form-group full<?= error_class($errors, 'transaction_id') ?>">
                    <label for="transaction_id">Transaction<span class="required">*</span></label>
                    <select id="transaction_id" name="transaction_id" required>
                        <option value="">Choose the borrowing this damage belongs to</option>
                        <?php foreach ($choices as $choice): ?>
                            <option value="<?= (int) $choice['transaction_id'] ?>"<?= $form['transaction_id'] === (string) $choice['transaction_id'] ? ' selected' : '' ?>>
                                #<?= (int) $choice['transaction_id'] ?> &middot; <?= e($choice['item_name']) ?> &middot; <?= e($choice['borrower_name']) ?>
                                (<?= $choice['status'] === 'Returned' ? 'returned ' . e(format_date($choice['actual_return_date'])) : 'still borrowed' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'transaction_id') ?>
                    <?php if (!$choices): ?><p class="help-text">Every transaction already has a damage report.</p><?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="form-group full<?= error_class($errors, 'description') ?>">
                <label for="description">What is damaged?<span class="required">*</span></label>
                <textarea id="description" name="description" maxlength="2000" required
                          placeholder="For example: the screen has a crack across the top-left corner."><?= e($form['description']) ?></textarea>
                <?= field_error($errors, 'description') ?>
            </div>

            <div class="form-group full<?= error_class($errors, 'evidence') ?>">
                <label for="evidence">Photo evidence (optional, private)</label>
                <?php if (!empty($report['evidence_image'])): ?>
                    <div class="current-image">
                        <a href="<?= url('evidence.php?report=' . $reportId) ?>" target="_blank" rel="noopener">
                            <img src="<?= url('evidence.php?report=' . $reportId) ?>" alt="Current photo evidence">
                        </a>
                        <label class="checkbox"><input type="checkbox" name="remove_evidence" value="1"> Remove this photo</label>
                    </div>
                <?php endif; ?>
                <div class="file-drop">
                    <div class="image-preview" id="evidence-preview"><?= icon('upload') ?></div>
                    <div>
                        <input type="file" id="evidence" name="evidence" accept="image/jpeg,image/png,image/gif,image/webp"
                               data-preview="evidence-preview" data-max-bytes="<?= MAX_UPLOAD_BYTES ?>">
                        <p class="help-text">JPG, PNG, GIF or WEBP, up to <?= round(MAX_UPLOAD_BYTES / 1048576, 1) ?> MB.
                            Only administrators and the borrower can see it.</p>
                    </div>
                </div>
                <span class="field-error" id="evidence-error"><?= e($errors['evidence'] ?? '') ?></span>
            </div>

            <div class="form-group full<?= error_class($errors, 'borrower_response') ?>">
                <label for="borrower_response">Borrower's response</label>
                <textarea id="borrower_response" name="borrower_response" maxlength="2000"
                          placeholder="The borrower can reply on the Damage Response page, or you can record their reply here."><?= e($form['borrower_response']) ?></textarea>
                <?= field_error($errors, 'borrower_response') ?>
            </div>

            <?php $availability = $selected['availability_status'] ?? null; ?>
            <div class="form-group full">
                <?php if ($availability === 'Unavailable'): ?>
                    <p class="help-text mb-0"><?= icon('info') ?> The item is already marked Unavailable. Make it available again on the Items page after it is repaired.</p>
                <?php elseif ($availability === 'Borrowed'): ?>
                    <p class="help-text mb-0"><?= icon('info') ?> The item is still borrowed. Tick "damaged" when you record its return to mark it Unavailable.</p>
                <?php else: ?>
                    <label class="checkbox">
                        <input type="checkbox" name="mark_unavailable" value="1"<?= $markUnavailable ? ' checked' : '' ?>>
                        Mark the item as Unavailable until it is repaired
                    </label>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="form-section">
        <h2 class="form-section-title"><span class="step-number">2</span> Compensation and outcome</h2>
        <div class="form-grid">
            <div class="form-group<?= error_class($errors, 'compensation_amount') ?>">
                <label for="compensation_amount">Compensation (BDT)</label>
                <input type="number" id="compensation_amount" name="compensation_amount" min="0" max="100000" step="0.01"
                       value="<?= e($form['compensation_amount']) ?>">
                <?= field_error($errors, 'compensation_amount') ?>
                <p class="help-text">Separate from any overdue fine. Use 0 if no payment is needed.</p>
            </div>
            <div class="form-group">
                <label for="payment_status">Compensation payment</label>
                <select id="payment_status" name="payment_status">
                    <?php foreach (['Not Applicable', 'Unpaid', 'Paid'] as $option): ?>
                        <option value="<?= $option ?>"<?= $form['payment_status'] === $option ? ' selected' : '' ?>><?= $option ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="help-text">"Not Applicable" when there is no compensation.</p>
            </div>
            <div class="form-group<?= error_class($errors, 'report_status') ?>">
                <label for="report_status">Report status</label>
                <select id="report_status" name="report_status">
                    <?php foreach (['Open', 'Under Review', 'Resolved'] as $option): ?>
                        <option value="<?= $option ?>"<?= $form['report_status'] === $option ? ' selected' : '' ?>><?= $option ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($errors, 'report_status') ?>
            </div>
            <div class="form-group full<?= error_class($errors, 'final_resolution') ?>">
                <label for="final_resolution">Final resolution</label>
                <textarea id="final_resolution" name="final_resolution" maxlength="2000"
                          placeholder="Required when the report is resolved, e.g. 'Borrower paid for the repair; item fixed and back in circulation.'"><?= e($form['final_resolution']) ?></textarea>
                <?= field_error($errors, 'final_resolution') ?>
            </div>
        </div>
    </div>

    <div class="form-actions">
        <a class="btn btn-ghost" href="<?= url('admin/damage_reports.php') ?>">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= $isEdit ? 'Save changes' : 'Create report' ?></button>
    </div>
</form>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

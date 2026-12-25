<?php
/**
 * Damage Report / Response (Feature 4): a borrower opens the damage report
 * linked to their borrowing with the private BR-... tracking reference,
 * and writes a response. Only the holder of the reference can see it.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$pageUrl = url('damage_response.php');

/** The damage report that belongs to a borrow request's tracking reference. */
function find_damage_report(PDO $pdo, string $code): ?array
{
    $stmt = $pdo->prepare(
        "SELECT d.*, t.item_name, t.borrower_name, t.borrow_date, t.expected_return_date,
                t.actual_return_date, t.status AS transaction_status
         FROM damage_report d
         JOIN transaction_details t ON t.transaction_id = d.transaction_id
         WHERE t.tracking_code = ?"
    );
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    handle_tracking_form($pageUrl);   // "lookup" and "forget" actions

    if (($_POST['action'] ?? '') === 'respond') {
        $code = remembered_tracking_code();
        $report = $code ? find_damage_report($pdo, $code) : null;
        $response = input('borrower_response');

        if (!$report) {
            flash('error', 'No damage report was found for your tracking reference.');
        } elseif ($report['report_status'] === 'Resolved') {
            flash('error', 'This damage report is already resolved, so it cannot be changed.');
        } elseif (text_length($response) < 5 || text_length($response) > 2000) {
            flash('error', 'Please write a response of 5 to 2000 characters.');
            $_SESSION['draft_response'] = $response;
        } else {
            // Save the response. A new report moves to "Under Review".
            $stmt = $pdo->prepare(
                "UPDATE damage_report
                 SET borrower_response = ?,
                     report_status = IF(report_status = 'Open', 'Under Review', report_status)
                 WHERE report_id = ?"
            );
            $stmt->execute([$response, $report['report_id']]);
            flash('success', 'Thank you. Your response was saved and the administrator will review it.');
        }
    }
    redirect($pageUrl);
}

$code = remembered_tracking_code();
$report = null;
$isListingCode = $code !== null && strpos($code, 'LS-') === 0;
if ($code !== null && !$isListingCode) {
    $report = find_damage_report($pdo, $code);
}
$draft = $_SESSION['draft_response'] ?? null;
unset($_SESSION['draft_response']);

$pageTitle = 'Damage Report Response';
require __DIR__ . '/../includes/header.php';
?>

<section class="page-header">
    <div class="container">
        <div class="breadcrumb"><a href="<?= url('index.php') ?>">Home</a> / Damage response</div>
        <h1>Damage report and response</h1>
        <p>If an item you borrowed was reported as damaged, you can read the report and give your side of the story here.</p>
    </div>
</section>

<section class="section-tight">
    <div class="container">

<?php if ($code === null): ?>
    <?php
    $lookupTitle = 'Open your damage report';
    $lookupText = 'Enter the borrow request reference (BR-...) that you received when you requested the item.';
    require __DIR__ . '/../includes/tracking_form.php';
    ?>

<?php elseif ($isListingCode || !$report): ?>
    <div class="card lookup-card">
        <div class="lookup-icon"><?= icon('check') ?></div>
        <h2><?= $isListingCode ? 'This is an item listing reference' : 'No damage report' ?></h2>
        <p class="muted">
            <?= $isListingCode
                ? 'Damage reports are linked to borrowing. Please enter the borrow request reference (BR-...) instead.'
                : 'Good news: there is no damage report for borrow request ' . e($code) . '.' ?>
        </p>
        <div class="form-actions" style="justify-content: center;">
            <a class="btn btn-outline" href="<?= url('track_request.php') ?>">View request status</a>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="forget">
                <button type="submit" class="btn btn-primary">Use a different reference</button>
            </form>
        </div>
    </div>

<?php else: ?>
    <div class="status-layout">
        <div class="card">
            <div class="status-head">
                <div>
                    <span class="ref-label"><?= e($code) ?></span>
                    <h2><?= e($report['item_name']) ?></h2>
                    <span class="muted">Report #<?= (int) $report['report_id'] ?> &middot; filed on <?= e(format_datetime($report['created_at'])) ?></span>
                </div>
                <div><?= status_badge($report['report_status']) ?></div>
            </div>

            <h3 style="margin-top: 22px;">What was reported</h3>
            <p><?= nl2br(e($report['description'])) ?></p>

            <?php if ($report['evidence_image']): ?>
                <h3>Photo evidence</h3>
                <img class="evidence-photo" src="<?= url('evidence.php?report=' . (int) $report['report_id']) ?>" alt="Photo of the reported damage">
            <?php endif; ?>

            <h3 style="margin-top: 22px;">Your response</h3>
            <?php if ($report['report_status'] === 'Resolved'): ?>
                <?php if ($report['borrower_response']): ?>
                    <blockquote class="quote"><?= nl2br(e($report['borrower_response'])) ?></blockquote>
                <?php else: ?>
                    <p class="muted">You did not send a response before the report was resolved.</p>
                <?php endif; ?>
            <?php else: ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="respond">
                    <div class="form-group">
                        <label for="borrower_response">Explain what happened or whether you agree with the report<span class="required">*</span></label>
                        <textarea id="borrower_response" name="borrower_response" minlength="5" maxlength="2000" required
                                  placeholder="Write your response here..."><?= e($draft ?? $report['borrower_response'] ?? '') ?></textarea>
                        <p class="help-text">You can update your response until the report is resolved.</p>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= $report['borrower_response'] ? 'Update response' : 'Send response' ?></button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <div>
            <div class="card">
                <h3>Compensation</h3>
                <div class="money-box">
                    <div class="amount"><?= e(format_money($report['compensation_amount'])) ?></div>
                    <div style="margin-top: 8px;"><?= status_badge($report['payment_status']) ?></div>
                </div>
                <p class="help-text" style="margin-top: 10px;">Damage compensation is separate from any overdue fine.</p>
            </div>

            <div class="card" style="margin-top: 20px;">
                <h3>Borrowing</h3>
                <dl class="detail-list" style="grid-template-columns: 1fr; margin-top: 0;">
                    <div><dt>Borrowed on</dt><dd><?= e(format_date($report['borrow_date'])) ?></dd></div>
                    <div><dt>Return deadline</dt><dd><?= e(format_date($report['expected_return_date'])) ?></dd></div>
                    <div><dt>Returned on</dt><dd><?= e(format_date($report['actual_return_date'])) ?></dd></div>
                </dl>
            </div>

            <?php if ($report['report_status'] === 'Resolved'): ?>
                <div class="card" style="margin-top: 20px;">
                    <h3>Final resolution</h3>
                    <p class="mb-0"><?= nl2br(e($report['final_resolution'] ?? '')) ?></p>
                </div>
            <?php endif; ?>

            <form method="post" style="margin-top: 16px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="forget">
                <button type="submit" class="btn btn-ghost btn-block"><?= icon('search') ?> Use a different reference</button>
            </form>
        </div>
    </div>
<?php endif; ?>

    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

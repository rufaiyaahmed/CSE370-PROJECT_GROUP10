<?php
/**
 * Track Request: a student enters the private reference received after
 * submitting a borrow request (BR-...) or an item listing (LS-...).
 *
 * For a borrow request it shows the approval status, the borrowing
 * transaction, the return deadline, any overdue fine (Feature 3) and any
 * damage report (Feature 4). No login is needed; nobody can open a record
 * by changing a number in the address bar.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$pageUrl = url('track_request.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    handle_tracking_form($pageUrl);   // "lookup" and "forget" actions

    // The student cancels their own pending request
    if (($_POST['action'] ?? '') === 'cancel') {
        $stmt = $pdo->prepare(
            "UPDATE borrow_request SET status = 'Cancelled'
             WHERE tracking_code = ? AND status = 'Pending'"
        );
        $stmt->execute([(string) remembered_tracking_code()]);

        if ($stmt->rowCount() === 1) {
            flash('success', 'Your borrow request was cancelled.');
        } else {
            flash('error', 'Only pending requests can be cancelled.');
        }
    }
    redirect($pageUrl);
}

$code = remembered_tracking_code();
$request = $listing = $transaction = $damage = null;

if ($code !== null && strpos($code, 'BR-') === 0) {
    // Borrow request + item + borrower name
    $stmt = $pdo->prepare(
        "SELECT r.*, i.item_name, i.category, i.image_path, u.name AS student_name,
                DATEDIFF(r.requested_return_date, r.requested_borrow_date) AS requested_days
         FROM borrow_request r
         JOIN item i    ON i.item_id = r.item_id
         JOIN student s ON s.student_id = r.student_id
         JOIN `user` u  ON u.user_id = s.user_id
         WHERE r.tracking_code = ?"
    );
    $stmt->execute([$code]);
    $request = $stmt->fetch() ?: null;

    if ($request) {
        // The borrowing transaction (with overdue days and fine calculated by MySQL)
        $stmt = $pdo->prepare('SELECT * FROM transaction_details WHERE request_id = ?');
        $stmt->execute([$request['request_id']]);
        $transaction = $stmt->fetch() ?: null;

        if ($transaction && $transaction['damage_report_id']) {
            $stmt = $pdo->prepare('SELECT report_id, report_status, payment_status, compensation_amount, borrower_response
                                   FROM damage_report WHERE report_id = ?');
            $stmt->execute([$transaction['damage_report_id']]);
            $damage = $stmt->fetch() ?: null;
        }
    }
} elseif ($code !== null && strpos($code, 'LS-') === 0) {
    $stmt = $pdo->prepare(
        "SELECT i.*, u.name AS owner_name,
                (SELECT COUNT(*) FROM `transaction` t WHERE t.item_id = i.item_id) AS times_borrowed
         FROM item i
         LEFT JOIN student s ON s.student_id = i.owner_student_id
         LEFT JOIN `user` u  ON u.user_id = s.user_id
         WHERE i.tracking_code = ?"
    );
    $stmt->execute([$code]);
    $listing = $stmt->fetch() ?: null;
}

// A remembered reference that no longer exists (for example after a database reset)
if ($code !== null && !$request && !$listing) {
    forget_tracking_code();
    $code = null;
}

$pageTitle = 'Track Request';
require __DIR__ . '/../includes/header.php';
?>

<section class="page-header">
    <div class="container">
        <div class="breadcrumb"><a href="<?= url('index.php') ?>">Home</a> / Track request</div>
        <h1>Track your request</h1>
        <p>Check the status of a borrow request or an item listing with your private tracking reference.</p>
    </div>
</section>

<section class="section-tight">
    <div class="container">

<?php if ($code === null): ?>
    <?php require __DIR__ . '/../includes/tracking_form.php'; ?>

<?php elseif ($request): ?>
    <?php
    // Work out each step of the timeline
    $status = $request['status'];
    $reviewStep = [
        'Pending'   => ['current', 'Waiting for approval', 'An administrator will review your request soon.'],
        'Approved'  => ['done', 'Request approved', 'Your borrowing started when the request was approved.'],
        'Rejected'  => ['failed', 'Request rejected', $request['admin_note'] ?: 'The administrator could not approve this request.'],
        'Cancelled' => ['failed', 'Request cancelled', $request['admin_note'] ?: 'This request was cancelled.'],
    ][$status];
    $isActive = $transaction && $transaction['status'] === 'Active';
    $daysLeft = $isActive ? days_between(today(), $transaction['expected_return_date']) : 0;
    ?>
    <div class="status-layout">
        <div class="card">
            <div class="status-head">
                <div>
                    <span class="ref-label"><?= e($request['tracking_code']) ?></span>
                    <h2><?= e($request['item_name']) ?></h2>
                    <span class="muted">Requested by <?= e($request['student_name']) ?> on <?= e(format_datetime($request['request_date'])) ?></span>
                </div>
                <div><?= status_badge($status) ?></div>
            </div>

            <dl class="detail-list">
                <div><dt>Requested borrowing date</dt><dd><?= e(format_date($request['requested_borrow_date'])) ?></dd></div>
                <div><dt>Requested return date</dt><dd><?= e(format_date($request['requested_return_date'])) ?></dd></div>
                <div><dt>Requested duration</dt><dd><?= plural((int) $request['requested_days'], 'day') ?></dd></div>
                <div><dt>Purpose</dt><dd><?= e($request['purpose'] ?: 'Not given') ?></dd></div>
            </dl>

            <?php if ($transaction): ?>
                <h3 style="margin-top: 24px;">Borrowing details</h3>
                <dl class="detail-list">
                    <div><dt>Borrowed on</dt><dd><?= e(format_date($transaction['borrow_date'])) ?></dd></div>
                    <div><dt>Return deadline</dt><dd><?= e(format_date($transaction['expected_return_date'])) ?></dd></div>
                    <div><dt>Returned on</dt><dd><?= e(format_date($transaction['actual_return_date'])) ?></dd></div>
                    <div><dt>Status</dt><dd>
                        <?= $transaction['is_overdue'] ? status_badge('Overdue') : status_badge($transaction['status']) ?>
                    </dd></div>
                </dl>

                <?php if ($isActive && !$transaction['is_overdue']): ?>
                    <div class="callout" style="margin-top: 16px;">
                        <?= icon('clock') ?>
                        <p><?= $daysLeft === 0 ? 'Please return the item <strong>today</strong>.' : 'Please return the item within <strong>' . plural($daysLeft, 'day') . '</strong>.' ?>
                            After the deadline a fine of <?= e(format_money($transaction['daily_fine_rate'])) ?> is added for every late day.</p>
                    </div>
                <?php elseif ($isActive): ?>
                    <div class="callout callout-danger" style="margin-top: 16px;">
                        <?= icon('alert') ?>
                        <p>This item is <strong><?= plural((int) $transaction['overdue_days'], 'day') ?> overdue</strong>. Please return it as soon as possible; the fine grows every day.</p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($status === 'Pending'): ?>
                <form method="post" style="margin-top: 22px;"
                      data-confirm="Cancel this borrow request? This cannot be undone.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <button type="submit" class="btn btn-danger"><?= icon('x') ?> Cancel this request</button>
                </form>
            <?php endif; ?>
        </div>

        <div>
            <div class="card">
                <h3>Progress</h3>
                <ol class="timeline">
                    <li class="done">
                        <span class="dot"><?= icon('check') ?></span>
                        <strong>Request submitted</strong>
                        <span><?= e(format_datetime($request['request_date'])) ?></span>
                    </li>
                    <li class="<?= $reviewStep[0] ?>">
                        <span class="dot"><?= icon($reviewStep[0] === 'failed' ? 'x' : ($reviewStep[0] === 'done' ? 'check' : 'clock')) ?></span>
                        <strong><?= e($reviewStep[1]) ?></strong>
                        <span><?= e($reviewStep[2]) ?></span>
                    </li>
                    <?php if ($status !== 'Rejected' && $status !== 'Cancelled'): ?>
                        <li class="<?= $transaction ? 'done' : '' ?>">
                            <span class="dot"><?= icon('box') ?></span>
                            <strong>Item borrowed</strong>
                            <span><?= $transaction ? e(format_date($transaction['borrow_date'])) : 'After approval' ?></span>
                        </li>
                        <?php
                        $returned = $transaction && $transaction['status'] === 'Returned';
                        $overdue = $isActive && $transaction['is_overdue'];
                        $returnClass = $returned ? 'done' : ($overdue ? 'failed' : ($isActive ? 'current' : ''));
                        ?>
                        <li class="<?= $returnClass ?>">
                            <span class="dot"><?= icon($returned ? 'check' : ($overdue ? 'alert' : 'clock')) ?></span>
                            <strong>Item returned</strong>
                            <span><?php
                                if ($returned) {
                                    echo e(format_date($transaction['actual_return_date']));
                                } elseif ($overdue) {
                                    echo 'Overdue: it was due on ' . e(format_date($transaction['expected_return_date']));
                                } elseif ($isActive) {
                                    echo 'Due on ' . e(format_date($transaction['expected_return_date']));
                                } else {
                                    echo 'Not yet';
                                }
                            ?></span>
                        </li>
                    <?php endif; ?>
                </ol>
            </div>

            <?php if ($transaction): ?>
                <div class="card" style="margin-top: 20px;">
                    <h3>Overdue fine</h3>
                    <?php
                    if ($transaction['fine_id']) {
                        $fineLabel = $transaction['fine_payment_status'];                 // Paid / Unpaid
                    } elseif ($isActive && (int) $transaction['overdue_days'] > 0) {
                        $fineLabel = 'Accruing';                                          // still growing
                    } else {
                        $fineLabel = 'No fine';
                    }
                    ?>
                    <div class="money-box">
                        <div class="amount"><?= e(format_money($transaction['fine_amount'])) ?></div>
                        <div class="muted" style="font-size: .88rem;">
                            <?= plural((int) $transaction['overdue_days'], 'day') ?> late &times; <?= e(format_money($transaction['daily_fine_rate'])) ?> per day
                        </div>
                        <div style="margin-top: 8px;"><?= status_badge($fineLabel) ?></div>
                    </div>
                    <?php if ($fineLabel === 'Accruing'): ?>
                        <p class="help-text" style="margin-top: 10px;">The fine becomes final when you return the item.</p>
                    <?php elseif ($fineLabel === 'Unpaid'): ?>
                        <p class="help-text" style="margin-top: 10px;">Please pay this fine to the BorrowBuddy administrator.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($damage): ?>
                <div class="card" style="margin-top: 20px;">
                    <h3>Damage report</h3>
                    <p class="mb-0"><?= status_badge($damage['report_status']) ?>
                        <?php if ((float) $damage['compensation_amount'] > 0): ?>
                            <span class="muted"> &middot; Compensation <?= e(format_money($damage['compensation_amount'])) ?> (<?= e($damage['payment_status']) ?>)</span>
                        <?php endif; ?>
                    </p>
                    <a class="btn btn-primary btn-block" style="margin-top: 14px;" href="<?= url('damage_response.php') ?>">
                        <?= icon('alert') ?> <?= $damage['borrower_response'] ? 'View damage report' : 'View report and respond' ?>
                    </a>
                </div>
            <?php endif; ?>

            <form method="post" style="margin-top: 16px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="forget">
                <button type="submit" class="btn btn-ghost btn-block"><?= icon('search') ?> Check a different reference</button>
            </form>
        </div>
    </div>

<?php else: /* item listing (LS-...) */ ?>
    <div class="status-layout">
        <div class="card">
            <div class="status-head">
                <div>
                    <span class="ref-label"><?= e($listing['tracking_code']) ?></span>
                    <h2><?= e($listing['item_name']) ?></h2>
                    <span class="muted">Listed by <?= e($listing['owner_name'] ?? 'BorrowBuddy') ?> on <?= e(format_datetime($listing['created_at'])) ?></span>
                </div>
                <div><?= status_badge($listing['is_archived'] ? 'Archived' : $listing['approval_status']) ?></div>
            </div>

            <dl class="detail-list">
                <div><dt>Category</dt><dd><?= e($listing['category']) ?></dd></div>
                <div><dt>Condition</dt><dd><?= e($listing['item_condition']) ?></dd></div>
                <div><dt>Maximum borrowing time</dt><dd><?= plural((int) $listing['max_borrow_days'], 'day') ?></dd></div>
                <div><dt>Times borrowed</dt><dd><?= (int) $listing['times_borrowed'] ?></dd></div>
                <div><dt>Availability</dt><dd><?= status_badge($listing['availability_status']) ?></dd></div>
            </dl>

            <?php if ($listing['is_archived']): ?>
                <div class="callout callout-warning" style="margin-top: 18px;"><?= icon('archive') ?><p>This listing was removed from the website by an administrator.</p></div>
            <?php elseif ($listing['approval_status'] === 'Pending'): ?>
                <div class="callout" style="margin-top: 18px;"><?= icon('clock') ?><p>Your listing is waiting for an administrator to approve it.</p></div>
            <?php elseif ($listing['approval_status'] === 'Rejected'): ?>
                <div class="callout callout-danger" style="margin-top: 18px;"><?= icon('x') ?>
                    <p><strong>Your listing was not approved.</strong> <?= e($listing['admin_note'] ?? '') ?></p></div>
            <?php else: ?>
                <div class="callout" style="margin-top: 18px;"><?= icon('check') ?><p>Your item is approved and visible to other students.</p></div>
                <a class="btn btn-primary" style="margin-top: 16px;" href="<?= url('item_details.php?id=' . (int) $listing['item_id']) ?>">View public listing</a>
            <?php endif; ?>
        </div>

        <div>
            <div class="card">
                <h3>Progress</h3>
                <ol class="timeline">
                    <li class="done">
                        <span class="dot"><?= icon('check') ?></span>
                        <strong>Listing submitted</strong>
                        <span><?= e(format_datetime($listing['created_at'])) ?></span>
                    </li>
                    <li class="<?= ['Pending' => 'current', 'Approved' => 'done', 'Rejected' => 'failed'][$listing['approval_status']] ?>">
                        <span class="dot"><?= icon($listing['approval_status'] === 'Rejected' ? 'x' : ($listing['approval_status'] === 'Approved' ? 'check' : 'clock')) ?></span>
                        <strong><?= ['Pending' => 'Waiting for approval', 'Approved' => 'Approved', 'Rejected' => 'Not approved'][$listing['approval_status']] ?></strong>
                        <span>Reviewed by an administrator</span>
                    </li>
                </ol>
            </div>
            <form method="post" style="margin-top: 16px;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="forget">
                <button type="submit" class="btn btn-ghost btn-block"><?= icon('search') ?> Check a different reference</button>
            </form>
        </div>
    </div>
<?php endif; ?>

    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

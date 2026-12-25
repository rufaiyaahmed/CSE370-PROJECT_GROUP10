<?php
/**
 * Admin - Damage reports (Feature 4).
 * Lists reports with filters; creating and editing: damage_form.php.
 * Compensation is a separate record from overdue fines: an item can have
 * both a late fine and a damage compensation.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// ---------------------------------------------------------------------
// Action: mark compensation as paid (POST + CSRF token)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $reportId = (int) ($_POST['report_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');

    $stmt = $pdo->prepare(
        'SELECT d.report_id, d.payment_status, d.compensation_amount, td.item_name, td.borrower_user_id
         FROM damage_report d
         JOIN transaction_details td ON td.transaction_id = d.transaction_id
         WHERE d.report_id = ?'
    );
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();

    if ($action === 'mark_paid' && $report && $report['payment_status'] === 'Unpaid') {
        $amount = format_money($report['compensation_amount']);
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE damage_report SET payment_status = 'Paid' WHERE report_id = ? AND payment_status = 'Unpaid'")
            ->execute([$reportId]);
        notify((int) $report['borrower_user_id'], 'Damage',
            "Your damage compensation of $amount for \"{$report['item_name']}\" was marked as paid.");
        $pdo->commit();
        flash('success', "The compensation of $amount for report #$reportId was marked as paid.");
    } else {
        flash('error', 'This report could not be updated. It may have changed already.');
    }
    redirect(current_url());
}

// ---------------------------------------------------------------------
// List with status tabs, payment filter and search
// ---------------------------------------------------------------------
$statusFilters = [
    'all'          => ['All reports', '1 = 1'],
    'unresolved'   => ['Unresolved', "d.report_status <> 'Resolved'"],
    'Open'         => ['Open', "d.report_status = 'Open'"],
    'Under Review' => ['Under review', "d.report_status = 'Under Review'"],
    'Resolved'     => ['Resolved', "d.report_status = 'Resolved'"],
];
$status  = (string) ($_GET['status'] ?? 'all');
$payment = (string) ($_GET['payment'] ?? '');
$search  = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

if (!isset($statusFilters[$status])) {
    $status = 'all';
}
if (!in_array($payment, ['Unpaid', 'Paid', 'Not Applicable'], true)) {
    $payment = '';
}

$where = [$statusFilters[$status][1]];
$params = [];
if ($payment !== '') {
    $where[] = 'd.payment_status = ?';
    $params[] = $payment;
}
if ($search !== '') {
    $where[] = '(td.item_name LIKE ? OR td.borrower_name LIKE ? OR td.student_id LIKE ? OR td.tracking_code LIKE ?)';
    array_push($params, "%$search%", "%$search%", "%$search%", "%$search%");
}

$stmt = $pdo->prepare(
    "SELECT d.*, td.item_name, td.category, td.borrower_name, td.student_id, td.tracking_code,
            td.status AS transaction_status, td.actual_return_date, au.name AS admin_name
     FROM damage_report d
     JOIN transaction_details td ON td.transaction_id = d.transaction_id
     JOIN `user` au              ON au.user_id = d.admin_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY FIELD(d.report_status, 'Open', 'Under Review', 'Resolved'), d.created_at DESC"
);
$stmt->execute($params);
$reports = $stmt->fetchAll();

// Tab counts (GROUP BY report status)
$counts = ['Open' => 0, 'Under Review' => 0, 'Resolved' => 0];
foreach ($pdo->query('SELECT report_status, COUNT(*) AS total FROM damage_report GROUP BY report_status') as $row) {
    $counts[$row['report_status']] = (int) $row['total'];
}
$tabCounts = [
    'all'          => array_sum($counts),
    'unresolved'   => $counts['Open'] + $counts['Under Review'],
    'Open'         => $counts['Open'],
    'Under Review' => $counts['Under Review'],
    'Resolved'     => $counts['Resolved'],
];

$pageTitle = 'Damage reports';
$pageSubtitle = 'Record damage, borrower responses and compensation';
require __DIR__ . '/../../includes/admin_header.php';
?>

<div class="tabs">
    <?php foreach ($statusFilters as $key => [$label]): ?>
        <a class="chip<?= $status === $key ? ' active' : '' ?>" href="<?= url('admin/damage_reports.php?status=' . urlencode($key)) ?>">
            <?= e($label) ?> <span class="count"><?= $tabCounts[$key] ?></span>
        </a>
    <?php endforeach; ?>
</div>

<div class="toolbar">
    <form class="toolbar-filters" method="get" action="<?= url('admin/damage_reports.php') ?>">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <div class="search-field">
            <?= icon('search') ?>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Item, borrower, student ID or reference" aria-label="Search damage reports">
        </div>
        <select name="payment" data-autosubmit aria-label="Compensation payment">
            <option value="">Any payment status</option>
            <?php foreach (['Unpaid', 'Paid', 'Not Applicable'] as $option): ?>
                <option value="<?= $option ?>"<?= $payment === $option ? ' selected' : '' ?>><?= $option ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-outline" type="submit">Filter</button>
        <?php if ($search !== '' || $payment !== ''): ?>
            <a class="btn btn-ghost" href="<?= url('admin/damage_reports.php?status=' . urlencode($status)) ?>">Clear</a>
        <?php endif; ?>
    </form>
    <a class="btn btn-primary" href="<?= url('admin/damage_form.php') ?>"><?= icon('plus') ?> New damage report</a>
</div>

<section class="panel">
    <?php if ($reports): ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Report</th>
                    <th>Item</th>
                    <th>Borrower</th>
                    <th class="num">Compensation</th>
                    <th>Payment</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($reports as $row):
                    $rowId = 'report-' . (int) $row['report_id']; ?>
                    <tr>
                        <td>
                            <span class="cell-strong">#<?= (int) $row['report_id'] ?></span>
                            <span class="cell-sub nowrap"><?= e(format_date($row['created_at'])) ?></span>
                            <span class="cell-sub nowrap">Transaction #<?= (int) $row['transaction_id'] ?></span>
                        </td>
                        <td><?= e($row['item_name']) ?><span class="cell-sub"><?= e($row['category']) ?></span></td>
                        <td><?= e($row['borrower_name']) ?><span class="cell-sub"><?= e($row['student_id']) ?></span></td>
                        <td class="num nowrap"><?= (float) $row['compensation_amount'] > 0 ? e(format_money($row['compensation_amount'])) : '<span class="muted">None</span>' ?></td>
                        <td><?= status_badge($row['payment_status']) ?></td>
                        <td>
                            <?= status_badge($row['report_status']) ?>
                            <?php if ($row['borrower_response']): ?><span class="cell-sub">Borrower replied</span><?php endif; ?>
                        </td>
                        <td>
                            <div class="actions">
                                <button type="button" class="btn btn-ghost btn-sm" data-toggle-row="<?= $rowId ?>" aria-expanded="false" aria-controls="<?= $rowId ?>">
                                    <?= icon('eye') ?> <span>Details</span>
                                </button>
                                <a class="btn btn-outline btn-sm" href="<?= url('admin/damage_form.php?id=' . (int) $row['report_id']) ?>"><?= icon('edit') ?> Manage</a>
                                <?php if ($row['payment_status'] === 'Unpaid'): ?>
                                    <form method="post" action="<?= e(current_url()) ?>"
                                          data-confirm="Mark the compensation of <?= e(format_money($row['compensation_amount'])) ?> for report #<?= (int) $row['report_id'] ?> as paid?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="report_id" value="<?= (int) $row['report_id'] ?>">
                                        <input type="hidden" name="action" value="mark_paid">
                                        <button class="btn btn-success btn-sm" type="submit"><?= icon('cash') ?> Mark paid</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <tr class="detail-row" id="<?= $rowId ?>" hidden>
                        <td colspan="7">
                            <div class="detail-box">
                                <div class="wide"><span class="label">Damage description</span><?= nl2br(e($row['description'])) ?></div>
                                <div class="wide"><span class="label">Borrower's response</span>
                                    <?= $row['borrower_response'] ? nl2br(e($row['borrower_response'])) : '<span class="muted">No response yet</span>' ?>
                                </div>
                                <?php if ($row['final_resolution']): ?>
                                    <div class="wide"><span class="label">Final resolution</span><?= nl2br(e($row['final_resolution'])) ?></div>
                                <?php endif; ?>
                                <div><span class="label">Reference</span><?= e($row['tracking_code']) ?></div>
                                <div><span class="label">Returned on</span><?= e(format_date($row['actual_return_date'])) ?></div>
                                <div><span class="label">Recorded by</span><?= e($row['admin_name']) ?></div>
                                <div><span class="label">Photo evidence</span>
                                    <?php if ($row['evidence_image']): ?>
                                        <a href="<?= url('evidence.php?report=' . (int) $row['report_id']) ?>" target="_blank" rel="noopener"><?= icon('eye') ?> View photo</a>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="panel-empty">No damage reports match these filters.</div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

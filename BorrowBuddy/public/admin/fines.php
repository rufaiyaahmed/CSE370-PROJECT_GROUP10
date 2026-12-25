<?php
/**
 * Admin - Overdue fines (Feature 3).
 *
 *   Overdue days = MAX(0, (actual return date, or today if not returned) - expected return date)
 *   Fine         = overdue days x daily fine rate (BDT 10 by default)
 *
 * The amount is always calculated (transaction_details view), never stored.
 * While a late item is still out, its fine is "Accruing" (it grows every
 * day). When the item is returned, the fine becomes final and an
 * OVERDUE_FINE row records whether it has been paid. Paying happens in
 * person; there is no online payment.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// ---------------------------------------------------------------------
// Actions: mark a final fine as paid / unpaid (POST + CSRF token)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $fineId = (int) ($_POST['fine_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');

    $stmt = $pdo->prepare(
        'SELECT f.fine_id, f.payment_status, td.transaction_id, td.item_name, td.fine_amount, td.borrower_user_id
         FROM overdue_fine f
         JOIN transaction_details td ON td.transaction_id = f.transaction_id
         WHERE f.fine_id = ?'
    );
    $stmt->execute([$fineId]);
    $fine = $stmt->fetch();

    if (!$fine) {
        flash('error', 'That fine no longer exists.');
        redirect(current_url());
    }

    $amount = format_money($fine['fine_amount']);

    if ($action === 'mark_paid' && $fine['payment_status'] === 'Unpaid') {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE overdue_fine SET payment_status = 'Paid', paid_date = CURDATE() WHERE fine_id = ? AND payment_status = 'Unpaid'")
            ->execute([$fineId]);
        notify((int) $fine['borrower_user_id'], 'Fine', "Your overdue fine of $amount for \"{$fine['item_name']}\" was marked as paid. Thank you!");
        $pdo->commit();
        flash('success', "The fine of $amount for transaction #{$fine['transaction_id']} was marked as paid.");
    } elseif ($action === 'mark_unpaid' && $fine['payment_status'] === 'Paid') {
        $pdo->prepare("UPDATE overdue_fine SET payment_status = 'Unpaid', paid_date = NULL WHERE fine_id = ? AND payment_status = 'Paid'")
            ->execute([$fineId]);
        flash('success', "The fine for transaction #{$fine['transaction_id']} was set back to unpaid.");
    } else {
        flash('error', 'This fine has already been updated.');
    }
    redirect(current_url());
}

// ---------------------------------------------------------------------
// Totals (SUM with conditions) and the filtered list
// ---------------------------------------------------------------------
$totals = $pdo->query(
    "SELECT
        COALESCE(SUM(CASE WHEN status = 'Active' THEN fine_amount END), 0)             AS accruing,
        COALESCE(SUM(status = 'Active' AND overdue_days > 0), 0)                       AS accruing_count,
        COALESCE(SUM(CASE WHEN fine_payment_status = 'Unpaid' THEN fine_amount END), 0) AS unpaid,
        COALESCE(SUM(fine_payment_status = 'Unpaid'), 0)                               AS unpaid_count,
        COALESCE(SUM(CASE WHEN fine_payment_status = 'Paid' THEN fine_amount END), 0)   AS collected,
        COALESCE(SUM(fine_payment_status = 'Paid'), 0)                                 AS paid_count
     FROM transaction_details"
)->fetch();
$outstanding = (float) $totals['accruing'] + (float) $totals['unpaid'];

$views = [
    'outstanding' => ['Outstanding', "((status = 'Active' AND overdue_days > 0) OR fine_payment_status = 'Unpaid')",
                      (int) $totals['accruing_count'] + (int) $totals['unpaid_count']],
    'accruing'    => ['Accruing (not returned)', "status = 'Active' AND overdue_days > 0", (int) $totals['accruing_count']],
    'unpaid'      => ['Unpaid', "fine_payment_status = 'Unpaid'", (int) $totals['unpaid_count']],
    'paid'        => ['Paid', "fine_payment_status = 'Paid'", (int) $totals['paid_count']],
    'all'         => ['All fines', 'overdue_days > 0', null],
];
$view = (string) ($_GET['view'] ?? 'outstanding');
if (!isset($views[$view])) {
    $view = 'outstanding';
}
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$where = [$views[$view][1]];
$params = [];
if ($search !== '') {
    $where[] = '(item_name LIKE ? OR borrower_name LIKE ? OR student_id LIKE ? OR tracking_code LIKE ?)';
    array_push($params, "%$search%", "%$search%", "%$search%", "%$search%");
}

$stmt = $pdo->prepare(
    'SELECT * FROM transaction_details
     WHERE ' . implode(' AND ', $where) . "
     ORDER BY FIELD(COALESCE(fine_payment_status, 'Accruing'), 'Accruing', 'Unpaid', 'Paid'), fine_amount DESC, transaction_id DESC"
);
$stmt->execute($params);
$fines = $stmt->fetchAll();

$pageTitle = 'Overdue fines';
$pageSubtitle = 'Fines are calculated from the dates; mark them paid when the borrower pays';
require __DIR__ . '/../../includes/admin_header.php';
?>

<div class="summary-grid">
    <div class="kpi">
        <span class="kpi-label">Outstanding in total</span>
        <span class="kpi-value"><?= e(format_money($outstanding)) ?></span>
        <span class="kpi-note">Accruing + unpaid</span>
    </div>
    <div class="kpi">
        <span class="kpi-label">Accruing on overdue items</span>
        <span class="kpi-value"><?= e(format_money($totals['accruing'])) ?></span>
        <span class="kpi-note"><?= plural((int) $totals['accruing_count'], 'item') ?> not returned yet</span>
    </div>
    <div class="kpi">
        <span class="kpi-label">Unpaid final fines</span>
        <span class="kpi-value"><?= e(format_money($totals['unpaid'])) ?></span>
        <span class="kpi-note"><?= plural((int) $totals['unpaid_count'], 'fine') ?> waiting for payment</span>
    </div>
    <div class="kpi">
        <span class="kpi-label">Collected</span>
        <span class="kpi-value"><?= e(format_money($totals['collected'])) ?></span>
        <span class="kpi-note"><?= plural((int) $totals['paid_count'], 'fine') ?> paid</span>
    </div>
</div>

<div class="tabs">
    <?php foreach ($views as $key => [$label, , $count]): ?>
        <a class="chip<?= $view === $key ? ' active' : '' ?>" href="<?= url('admin/fines.php?view=' . $key) ?>">
            <?= e($label) ?><?php if ($count !== null): ?> <span class="count"><?= $count ?></span><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<div class="toolbar">
    <form class="toolbar-filters" method="get" action="<?= url('admin/fines.php') ?>">
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <div class="search-field">
            <?= icon('search') ?>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Item, borrower, student ID or reference" aria-label="Search fines">
        </div>
        <button class="btn btn-outline" type="submit">Search</button>
        <?php if ($search !== ''): ?>
            <a class="btn btn-ghost" href="<?= url('admin/fines.php?view=' . $view) ?>">Clear</a>
        <?php endif; ?>
    </form>
</div>

<section class="panel">
    <?php if ($fines): ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Transaction</th>
                    <th>Borrower</th>
                    <th>Due date</th>
                    <th>Returned</th>
                    <th class="num">Days late</th>
                    <th class="num">Rate / day</th>
                    <th class="num">Fine</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($fines as $row):
                    $isAccruing = $row['status'] === 'Active';
                    $fineStatus = $isAccruing ? 'Accruing' : ($row['fine_payment_status'] ?? 'Unpaid'); ?>
                    <tr>
                        <td><span class="cell-strong">#<?= (int) $row['transaction_id'] ?></span><span class="cell-sub"><?= e($row['item_name']) ?></span></td>
                        <td><?= e($row['borrower_name']) ?><span class="cell-sub"><?= e($row['student_id']) ?></span></td>
                        <td class="nowrap"><?= e(format_date($row['expected_return_date'])) ?></td>
                        <td class="nowrap"><?= $row['actual_return_date'] ? e(format_date($row['actual_return_date'])) : '<span class="text-danger">Not returned</span>' ?></td>
                        <td class="num text-danger"><?= (int) $row['overdue_days'] ?></td>
                        <td class="num nowrap"><?= e(format_money($row['daily_fine_rate'])) ?></td>
                        <td class="num nowrap cell-strong"><?= e(format_money($row['fine_amount'])) ?></td>
                        <td>
                            <?= status_badge($fineStatus) ?>
                            <?php if ($row['fine_paid_date']): ?><span class="cell-sub">on <?= e(format_date($row['fine_paid_date'])) ?></span><?php endif; ?>
                        </td>
                        <td>
                            <div class="actions">
                                <?php if ($fineStatus === 'Unpaid'): ?>
                                    <form method="post" action="<?= e(current_url()) ?>"
                                          data-confirm="Mark the fine of <?= e(format_money($row['fine_amount'])) ?> for transaction #<?= (int) $row['transaction_id'] ?> as paid?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="fine_id" value="<?= (int) $row['fine_id'] ?>">
                                        <input type="hidden" name="action" value="mark_paid">
                                        <button class="btn btn-success btn-sm" type="submit"><?= icon('cash') ?> Mark paid</button>
                                    </form>
                                <?php elseif ($fineStatus === 'Paid'): ?>
                                    <form method="post" action="<?= e(current_url()) ?>"
                                          data-confirm="Set this fine back to unpaid?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="fine_id" value="<?= (int) $row['fine_id'] ?>">
                                        <input type="hidden" name="action" value="mark_unpaid">
                                        <button class="btn btn-ghost btn-sm" type="submit">Undo payment</button>
                                    </form>
                                <?php else: ?>
                                    <a class="btn btn-outline btn-sm" href="<?= url('admin/transactions.php?view=overdue&q=' . urlencode($row['tracking_code'])) ?>">
                                        <?= icon('check') ?> Record return
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="panel-empty">No fines match these filters.</div>
    <?php endif; ?>
</section>

<p class="muted page-note">An accruing fine becomes final when the return is recorded on the Transactions page. Only final fines can be marked as paid.</p>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

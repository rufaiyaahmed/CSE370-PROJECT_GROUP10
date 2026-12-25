<?php
/**
 * Admin - Transactions (Feature 3).
 * Lists active, overdue and returned borrowings and records returns.
 *
 * Overdue days and fines are NOT stored. They are calculated by the
 * `transaction_details` view:
 *   overdue_days = GREATEST(DATEDIFF(COALESCE(actual_return_date, CURDATE()), expected_return_date), 0)
 *   fine_amount  = overdue_days * daily_fine_rate
 * When a late item is returned, an OVERDUE_FINE row is created to record
 * whether the (now final) fine has been paid.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// ---------------------------------------------------------------------
// Action: record a return (POST + CSRF token)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $transactionId = (int) ($_POST['transaction_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');

    if ($action !== 'return') {
        flash('error', 'Unknown action.');
        redirect(current_url());
    }

    $returnDate = input('return_date');
    $damaged = isset($_POST['damaged']);

    $pdo->beginTransaction();
    try {
        // Lock the transaction while the return is recorded
        $stmt = $pdo->prepare(
            'SELECT t.transaction_id, t.item_id, t.status, t.borrow_date, i.item_name, s.user_id
             FROM `transaction` t
             JOIN item i           ON i.item_id = t.item_id
             JOIN borrow_request r ON r.request_id = t.request_id
             JOIN student s        ON s.student_id = r.student_id
             WHERE t.transaction_id = ?
             FOR UPDATE'
        );
        $stmt->execute([$transactionId]);
        $transaction = $stmt->fetch();

        $problem = null;
        if (!$transaction || $transaction['status'] !== 'Active') {
            $problem = 'This transaction is not active, so no return can be recorded.';
        } elseif (!is_valid_date($returnDate) || $returnDate < $transaction['borrow_date'] || $returnDate > today()) {
            $problem = 'The return date must be between the borrowing date (' . format_date($transaction['borrow_date']) . ') and today.';
        }
        if ($problem !== null) {
            $pdo->rollBack();
            flash('error', $problem);
            redirect(current_url());
        }

        // 1. Close the transaction
        $pdo->prepare("UPDATE `transaction` SET actual_return_date = ?, status = 'Returned' WHERE transaction_id = ?")
            ->execute([$returnDate, $transactionId]);

        // 2. The item can be borrowed again, unless it came back damaged
        $pdo->prepare('UPDATE item SET availability_status = ? WHERE item_id = ?')
            ->execute([$damaged ? 'Unavailable' : 'Available', $transaction['item_id']]);

        // 3. Final fine, calculated from the dates by the view
        $stmt = $pdo->prepare('SELECT overdue_days, fine_amount FROM transaction_details WHERE transaction_id = ?');
        $stmt->execute([$transactionId]);
        $fine = $stmt->fetch();
        $overdueDays = (int) $fine['overdue_days'];

        if ($overdueDays > 0) {
            $pdo->prepare("INSERT INTO overdue_fine (transaction_id, payment_status) VALUES (?, 'Unpaid')")
                ->execute([$transactionId]);
        }

        $itemName = $transaction['item_name'];
        notify((int) $transaction['user_id'], 'Return',
            $overdueDays > 0
                ? "The return of \"$itemName\" was recorded. It was " . plural($overdueDays, 'day') . ' late, so a fine of '
                    . format_money($fine['fine_amount']) . ' is due.'
                : "The return of \"$itemName\" was recorded. Thank you for returning it on time!");

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $message = "The return of \"$itemName\" was recorded"
        . ($overdueDays > 0 ? ': ' . plural($overdueDays, 'day') . ' late, fine ' . format_money($fine['fine_amount']) . ' (unpaid).' : ' on time.');
    flash('success', $message);

    if ($damaged) {
        flash('info', 'The item was marked Unavailable. Describe the damage below to open a damage report.');
        redirect(url('admin/damage_form.php?transaction_id=' . $transactionId));
    }
    redirect(current_url());
}

// ---------------------------------------------------------------------
// List: views (tabs), item history and search
// ---------------------------------------------------------------------
$view   = (string) ($_GET['view'] ?? 'all');
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$itemId = (int) ($_GET['item_id'] ?? 0);

$views = [
    'all'      => ['All', '1 = 1'],
    'active'   => ['Active', "status = 'Active'"],
    'overdue'  => ['Overdue', "status = 'Active' AND expected_return_date < CURDATE()"],
    'returned' => ['Returned', "status = 'Returned'"],
];
if (!isset($views[$view])) {
    $view = 'all';
}

// Item history (link from the Items page)
$historyItem = null;
if ($itemId > 0) {
    $stmt = $pdo->prepare('SELECT item_id, item_name FROM item WHERE item_id = ?');
    $stmt->execute([$itemId]);
    $historyItem = $stmt->fetch() ?: null;
    if (!$historyItem) {
        $itemId = 0;
    }
}

$where = [$views[$view][1]];
$params = [];
if ($itemId > 0) {
    $where[] = 'item_id = ?';
    $params[] = $itemId;
}
if ($search !== '') {
    $where[] = '(item_name LIKE ? OR borrower_name LIKE ? OR student_id LIKE ? OR tracking_code LIKE ?)';
    array_push($params, "%$search%", "%$search%", "%$search%", "%$search%");
}

$stmt = $pdo->prepare(
    'SELECT * FROM transaction_details
     WHERE ' . implode(' AND ', $where) . "
     ORDER BY (status = 'Active') DESC,
              CASE WHEN status = 'Active' THEN expected_return_date END ASC,
              actual_return_date DESC, transaction_id DESC"
);
$stmt->execute($params);
$transactions = $stmt->fetchAll();

// Tab counts (for the selected item when showing an item's history)
$stmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            COALESCE(SUM(status = 'Active'), 0) AS active,
            COALESCE(SUM(status = 'Active' AND expected_return_date < CURDATE()), 0) AS overdue,
            COALESCE(SUM(status = 'Returned'), 0) AS returned
     FROM `transaction`" . ($itemId > 0 ? ' WHERE item_id = ?' : '')
);
$stmt->execute($itemId > 0 ? [$itemId] : []);
$counts = $stmt->fetch();
$tabCounts = ['all' => $counts['all_count'], 'active' => $counts['active'], 'overdue' => $counts['overdue'], 'returned' => $counts['returned']];

/** Link to this page with the current filters, changing only $changes. */
function transactions_link(array $changes): string
{
    global $view, $search, $itemId;
    $query = array_filter(
        array_merge(['view' => $view, 'q' => $search, 'item_id' => $itemId ?: ''], $changes),
        fn($value) => $value !== '' && $value !== null
    );
    return url('admin/transactions.php' . ($query ? '?' . http_build_query($query) : ''));
}

$pageTitle = 'Transactions';
$pageSubtitle = 'Track borrowed items, record returns and see fines';
require __DIR__ . '/../../includes/admin_header.php';
?>

<?php if ($historyItem): ?>
    <div class="alert alert-info">
        <span>Showing the borrowing history of <strong>#<?= (int) $historyItem['item_id'] ?> <?= e($historyItem['item_name']) ?></strong>.</span>
        <a class="btn btn-outline btn-sm" href="<?= transactions_link(['item_id' => '']) ?>">Show all items</a>
    </div>
<?php endif; ?>

<div class="tabs">
    <?php foreach ($views as $key => [$label]): ?>
        <a class="chip<?= $view === $key ? ' active' : '' ?>" href="<?= transactions_link(['view' => $key]) ?>">
            <?= e($label) ?> <span class="count"><?= (int) $tabCounts[$key] ?></span>
        </a>
    <?php endforeach; ?>
</div>

<div class="toolbar">
    <form class="toolbar-filters" method="get" action="<?= url('admin/transactions.php') ?>">
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <?php if ($itemId > 0): ?><input type="hidden" name="item_id" value="<?= $itemId ?>"><?php endif; ?>
        <div class="search-field">
            <?= icon('search') ?>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Item, borrower, student ID or reference" aria-label="Search transactions">
        </div>
        <button class="btn btn-outline" type="submit">Search</button>
        <?php if ($search !== ''): ?>
            <a class="btn btn-ghost" href="<?= transactions_link(['q' => '']) ?>">Clear</a>
        <?php endif; ?>
    </form>
    <p class="muted mb-0">Fine = days late &times; daily rate (<?= e(format_money(DAILY_FINE_RATE)) ?> for new loans)</p>
</div>

<section class="panel">
    <?php if ($transactions): ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Transaction</th>
                    <th>Borrower</th>
                    <th>Borrowed</th>
                    <th>Due</th>
                    <th>Returned</th>
                    <th class="num">Fine</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($transactions as $row):
                    $rowId = 'transaction-' . (int) $row['transaction_id'];
                    $isActive = $row['status'] === 'Active';
                    $isOverdue = (bool) $row['is_overdue'];
                    $daysLate = (int) $row['overdue_days'];
                    if ($daysLate === 0) {
                        $fineStatus = 'No fine';
                    } elseif ($isActive) {
                        $fineStatus = 'Accruing';
                    } else {
                        $fineStatus = $row['fine_payment_status'] ?? 'Unpaid';
                    } ?>
                    <tr>
                        <td>
                            <div class="cell-title">#<?= (int) $row['transaction_id'] ?> <?= e($row['item_name']) ?></div>
                            <span class="cell-sub nowrap"><?= e($row['tracking_code']) ?> &middot; <?= e($row['category']) ?></span>
                        </td>
                        <td><?= e($row['borrower_name']) ?><span class="cell-sub"><?= e($row['student_id']) ?></span></td>
                        <td class="nowrap"><?= e(format_date($row['borrow_date'])) ?></td>
                        <td class="nowrap<?= $isOverdue ? ' text-danger' : '' ?>"><?= e(format_date($row['expected_return_date'])) ?></td>
                        <td class="nowrap"><?= $row['actual_return_date'] ? e(format_date($row['actual_return_date'])) : '<span class="muted">Not yet</span>' ?></td>
                        <td class="num nowrap">
                            <?php if ($daysLate > 0): ?>
                                <?= e(format_money($row['fine_amount'])) ?>
                                <span class="cell-sub"><span class="text-danger"><?= plural($daysLate, 'day') ?> late</span> &middot; <?= e($fineStatus) ?></span>
                            <?php else: ?>
                                <span class="muted">No fine</span>
                            <?php endif; ?>
                        </td>
                        <td><?= status_badge($isOverdue ? 'Overdue' : $row['status']) ?></td>
                        <td>
                            <div class="actions">
                                <?php if ($isActive): ?>
                                    <button type="button" class="btn btn-success btn-sm" data-toggle-row="<?= $rowId ?>" aria-expanded="false" aria-controls="<?= $rowId ?>">
                                        <?= icon('check') ?> <span>Record return</span>
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-ghost btn-sm" data-toggle-row="<?= $rowId ?>" aria-expanded="false" aria-controls="<?= $rowId ?>">
                                        <?= icon('eye') ?> <span>Details</span>
                                    </button>
                                <?php endif; ?>
                                <?php if ($row['damage_report_id']): ?>
                                    <a class="btn btn-outline btn-sm" href="<?= url('admin/damage_form.php?id=' . (int) $row['damage_report_id']) ?>"><?= icon('alert') ?> Damage report</a>
                                <?php elseif (!$isActive): ?>
                                    <a class="btn btn-ghost btn-sm" href="<?= url('admin/damage_form.php?transaction_id=' . (int) $row['transaction_id']) ?>"><?= icon('plus') ?> Report damage</a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <tr class="detail-row" id="<?= $rowId ?>" hidden>
                        <td colspan="8">
                            <div class="detail-box">
                                <div><span class="label">Borrower email</span><a href="mailto:<?= e($row['borrower_email']) ?>"><?= e($row['borrower_email']) ?></a></div>
                                <div><span class="label">Contact number</span><?= e($row['borrower_phone'] ?? '—') ?></div>
                                <div><span class="label">Borrow request</span>#<?= (int) $row['request_id'] ?></div>
                                <div><span class="label">Daily fine rate</span><?= e(format_money($row['daily_fine_rate'])) ?></div>
                                <div><span class="label">Fine status</span><?= status_badge($fineStatus) ?>
                                    <?php if ($row['fine_paid_date']): ?> on <?= e(format_date($row['fine_paid_date'])) ?><?php endif; ?>
                                </div>
                                <div><span class="label">Damage report</span>
                                    <?= $row['damage_report_id'] ? '#' . (int) $row['damage_report_id'] : '<span class="muted">None</span>' ?>
                                </div>

                                <?php if ($isActive): ?>
                                    <form class="inline-form wide" method="post" action="<?= e(current_url()) ?>"
                                          data-confirm="Record the return of &quot;<?= e($row['item_name']) ?>&quot;?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="transaction_id" value="<?= (int) $row['transaction_id'] ?>">
                                        <input type="hidden" name="action" value="return">
                                        <label for="return-date-<?= (int) $row['transaction_id'] ?>"><strong>Returned on</strong></label>
                                        <input type="date" id="return-date-<?= (int) $row['transaction_id'] ?>" name="return_date"
                                               value="<?= today() ?>" min="<?= e($row['borrow_date']) ?>" max="<?= today() ?>" required>
                                        <label class="checkbox"><input type="checkbox" name="damaged" value="1"> The item came back damaged</label>
                                        <button class="btn btn-primary btn-sm" type="submit"><?= icon('check') ?> Save return</button>
                                        <span class="muted">
                                            <?php if ($isOverdue): ?>
                                                Returning today: <?= plural($daysLate, 'day') ?> late, fine <?= e(format_money($row['fine_amount'])) ?>.
                                            <?php else: ?>
                                                On time if returned by <?= e(format_date($row['expected_return_date'])) ?>.
                                            <?php endif; ?>
                                        </span>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="panel-empty">
            <?= $historyItem ? 'This item has not been borrowed yet.' : 'No transactions match these filters.' ?>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

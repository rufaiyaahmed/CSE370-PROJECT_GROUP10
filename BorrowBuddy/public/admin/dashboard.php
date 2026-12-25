<?php
/**
 * Admin dashboard: live statistics from MySQL and the most urgent work
 * (pending requests, overdue items, pending listings, recent activity).
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// Every statistic comes straight from the database (one subquery each).
// Outstanding fines = fines still growing on overdue items + final fines not yet paid.
$stats = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM item WHERE approval_status = 'Approved' AND is_archived = 0) AS total_items,
        (SELECT COUNT(*) FROM item WHERE approval_status = 'Approved' AND is_archived = 0
                                     AND availability_status = 'Available') AS available_items,
        (SELECT COUNT(*) FROM item WHERE approval_status = 'Approved' AND is_archived = 0
                                     AND availability_status = 'Borrowed') AS borrowed_items,
        (SELECT COUNT(*) FROM borrow_request WHERE status = 'Pending') AS pending_requests,
        (SELECT COUNT(*) FROM `transaction` WHERE status = 'Active') AS active_transactions,
        (SELECT COUNT(*) FROM `transaction`
          WHERE status = 'Active' AND expected_return_date < CURDATE()) AS overdue_transactions,
        (SELECT COALESCE(SUM(fine_amount), 0) FROM transaction_details
          WHERE status = 'Active' OR fine_payment_status = 'Unpaid') AS outstanding_fines,
        (SELECT COUNT(*) FROM damage_report WHERE report_status <> 'Resolved') AS open_damage_reports,
        (SELECT COUNT(*) FROM item WHERE approval_status = 'Pending' AND is_archived = 0) AS pending_listings"
)->fetch();

// Items per category (GROUP BY), largest first
$categories = $pdo->query(
    "SELECT category, COUNT(*) AS total
     FROM item
     WHERE approval_status = 'Approved' AND is_archived = 0
     GROUP BY category
     ORDER BY total DESC, category"
)->fetchAll();
$largestCategory = $categories ? max(array_column($categories, 'total')) : 1;

// Oldest pending borrow requests first
$pendingRequests = $pdo->query(
    "SELECT r.request_id, r.request_date, r.requested_borrow_date, r.requested_return_date,
            r.student_id, u.name AS student_name, i.item_name, i.availability_status
     FROM borrow_request r
     JOIN student s ON s.student_id = r.student_id
     JOIN `user` u  ON u.user_id = s.user_id
     JOIN item i    ON i.item_id = r.item_id
     WHERE r.status = 'Pending'
     ORDER BY r.request_date ASC
     LIMIT 5"
)->fetchAll();

// Most overdue items first (overdue_days and fine_amount come from the view)
$overdue = $pdo->query(
    "SELECT transaction_id, item_name, borrower_name, student_id, expected_return_date, overdue_days, fine_amount
     FROM transaction_details
     WHERE status = 'Active' AND expected_return_date < CURDATE()
     ORDER BY overdue_days DESC
     LIMIT 5"
)->fetchAll();

// Listings waiting for approval
$pendingListings = $pdo->query(
    "SELECT i.item_id, i.item_name, i.category, i.created_at, u.name AS owner_name
     FROM item i
     LEFT JOIN student s ON s.student_id = i.owner_student_id
     LEFT JOIN `user` u  ON u.user_id = s.user_id
     WHERE i.approval_status = 'Pending' AND i.is_archived = 0
     ORDER BY i.created_at ASC
     LIMIT 5"
)->fetchAll();

// Latest notifications sent to students (supporting NOTIFICATION table)
$activity = $pdo->query(
    "SELECT n.type, n.message, n.created_at, u.name
     FROM notification n
     JOIN `user` u ON u.user_id = n.user_id
     ORDER BY n.created_at DESC, n.notification_id DESC
     LIMIT 6"
)->fetchAll();

$pageTitle = 'Dashboard';
$pageSubtitle = 'Overview of items, borrowing, fines and damage reports';
require __DIR__ . '/../../includes/admin_header.php';

/** One KPI tile. $flag = [css class, icon, text] shown when the number needs attention. */
function kpi_tile(string $href, string $iconName, string $label, string $value, string $note, ?array $flag = null, bool $teal = false): void
{
    ?>
    <a class="kpi" href="<?= e($href) ?>">
        <div class="kpi-top">
            <span class="kpi-icon<?= $teal ? ' teal' : '' ?>"><?= icon($iconName) ?></span>
            <?php if ($flag): ?>
                <span class="kpi-flag <?= $flag[0] ?>"><?= icon($flag[1]) ?><?= e($flag[2]) ?></span>
            <?php endif; ?>
        </div>
        <span class="kpi-label"><?= e($label) ?></span>
        <span class="kpi-value"><?= $value ?></span>
        <span class="kpi-note"><?= e($note) ?></span>
    </a>
    <?php
}
?>

<?php if (!empty($_SESSION['admin_uses_demo_password'])): ?>
    <div class="callout callout-warning demo-password-warning">
        <?= icon('key') ?>
        <p>You are using the demo password <strong>admin123</strong>, which is written in the README.
            If this website is public, <a href="<?= url('admin/password.php') ?>">change the password</a> now.</p>
    </div>
<?php endif; ?>

<div class="kpi-grid">
    <?php
    kpi_tile(url('admin/items.php?status=Approved'), 'box', 'Total items', (string) $stats['total_items'],
        'Approved items in the inventory', null, true);
    kpi_tile(url('admin/items.php?status=Approved&availability=Available'), 'check', 'Available items', (string) $stats['available_items'],
        'Ready to be borrowed', null, true);
    kpi_tile(url('admin/items.php?status=Approved&availability=Borrowed'), 'swap', 'Borrowed items', (string) $stats['borrowed_items'],
        'Currently with students', null, true);
    kpi_tile(url('admin/requests.php?status=Pending'), 'inbox', 'Pending borrow requests', (string) $stats['pending_requests'],
        'Waiting for your decision', $stats['pending_requests'] > 0 ? ['warning', 'clock', 'Needs review'] : null);
    kpi_tile(url('admin/transactions.php?view=active'), 'clock', 'Active transactions', (string) $stats['active_transactions'],
        'Items out on loan right now');
    kpi_tile(url('admin/transactions.php?view=overdue'), 'alert', 'Overdue transactions', (string) $stats['overdue_transactions'],
        'Past the return deadline', $stats['overdue_transactions'] > 0 ? ['critical', 'alert', 'Overdue'] : ['good', 'check', 'All on time']);
    kpi_tile(url('admin/fines.php'), 'cash', 'Outstanding fines',
        '<small style="font-size: .5em; font-weight: 600; color: var(--gray-500);">BDT</small> ' . e(number_format((float) $stats['outstanding_fines'], 2)),
        'Unpaid fines + fines still growing', (float) $stats['outstanding_fines'] > 0 ? ['warning', 'cash', 'Unpaid'] : null);
    kpi_tile(url('admin/damage_reports.php?status=unresolved'), 'alert', 'Open damage reports', (string) $stats['open_damage_reports'],
        'Open or under review', $stats['open_damage_reports'] > 0 ? ['critical', 'alert', 'Action needed'] : null);
    ?>
</div>

<div class="dash-grid">
    <div class="dash-stack">
        <section class="panel">
            <div class="panel-header">
                <div>
                    <h2>Pending borrow requests</h2>
                    <p>Oldest first</p>
                </div>
                <a class="btn btn-outline btn-sm" href="<?= url('admin/requests.php?status=Pending') ?>">Review all</a>
            </div>
            <?php if ($pendingRequests): ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Request</th><th>Student</th><th>Item</th><th>Dates</th></tr></thead>
                        <tbody>
                        <?php foreach ($pendingRequests as $row): ?>
                            <tr>
                                <td><span class="cell-strong">#<?= (int) $row['request_id'] ?></span><span class="cell-sub nowrap"><?= e(format_date($row['request_date'])) ?></span></td>
                                <td><?= e($row['student_name']) ?><span class="cell-sub"><?= e($row['student_id']) ?></span></td>
                                <td><?= e($row['item_name']) ?><span class="cell-sub"><?= status_badge($row['availability_status']) ?></span></td>
                                <td class="nowrap"><?= e(format_date($row['requested_borrow_date'])) ?><span class="cell-sub">to <?= e(format_date($row['requested_return_date'])) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="panel-empty">No pending requests. Everything is up to date.</div>
            <?php endif; ?>
        </section>

        <section class="panel">
            <div class="panel-header">
                <div>
                    <h2>Overdue transactions</h2>
                    <p>Fines grow by the daily rate until the item is returned</p>
                </div>
                <a class="btn btn-outline btn-sm" href="<?= url('admin/transactions.php?view=overdue') ?>">View all</a>
            </div>
            <?php if ($overdue): ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Transaction</th><th>Borrower</th><th>Due date</th><th class="num">Days late</th><th class="num">Fine so far</th></tr></thead>
                        <tbody>
                        <?php foreach ($overdue as $row): ?>
                            <tr>
                                <td><span class="cell-strong">#<?= (int) $row['transaction_id'] ?></span><span class="cell-sub"><?= e($row['item_name']) ?></span></td>
                                <td><?= e($row['borrower_name']) ?><span class="cell-sub"><?= e($row['student_id']) ?></span></td>
                                <td class="nowrap"><?= e(format_date($row['expected_return_date'])) ?></td>
                                <td class="num text-danger"><?= (int) $row['overdue_days'] ?></td>
                                <td class="num"><?= e(format_money($row['fine_amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="panel-empty">No overdue items.</div>
            <?php endif; ?>
        </section>
    </div>

    <div class="dash-stack">
        <section class="panel">
            <div class="panel-header">
                <div>
                    <h2>Items by category</h2>
                    <p>Approved items in the inventory</p>
                </div>
            </div>
            <div class="panel-body">
                <?php if ($categories): ?>
                    <ul class="bar-list">
                        <?php foreach ($categories as $row): ?>
                            <li class="bar-row" title="<?= e($row['category'] . ': ' . plural((int) $row['total'], 'item')) ?>">
                                <span class="bar-name"><?= e($row['category']) ?></span>
                                <span class="bar-track">
                                    <span class="bar-fill" style="--share: <?= round($row['total'] / $largestCategory, 3) ?>;"></span>
                                    <span class="bar-value"><?= (int) $row['total'] ?></span>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="muted mb-0">No approved items yet.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel">
            <div class="panel-header">
                <div>
                    <h2>Listings awaiting approval</h2>
                    <p><?= plural((int) $stats['pending_listings'], 'listing') ?> submitted by students</p>
                </div>
                <a class="btn btn-outline btn-sm" href="<?= url('admin/items.php?status=Pending') ?>">Review</a>
            </div>
            <?php if ($pendingListings): ?>
                <ul class="activity">
                    <?php foreach ($pendingListings as $row): ?>
                        <li>
                            <span class="avatar"><?= e(mb_substr($row['owner_name'] ?? 'B', 0, 1)) ?></span>
                            <div>
                                <strong><?= e($row['item_name']) ?></strong>
                                <time><?= e($row['category']) ?> &middot; by <?= e($row['owner_name'] ?? 'BorrowBuddy') ?> &middot; <?= e(format_date($row['created_at'])) ?></time>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="panel-empty">No listings are waiting.</div>
            <?php endif; ?>
        </section>

        <section class="panel">
            <div class="panel-header">
                <div>
                    <h2>Recent activity</h2>
                    <p>Latest notifications sent to students</p>
                </div>
            </div>
            <?php if ($activity): ?>
                <ul class="activity">
                    <?php foreach ($activity as $row): ?>
                        <li>
                            <span class="avatar"><?= e(mb_substr($row['name'], 0, 1)) ?></span>
                            <div>
                                <?= e($row['message']) ?>
                                <time><?= e($row['name']) ?> &middot; <?= e($row['type']) ?> &middot; <?= e(format_datetime($row['created_at'])) ?></time>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="panel-empty">No activity yet.</div>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

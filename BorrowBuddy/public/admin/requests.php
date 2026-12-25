<?php
/**
 * Admin - Borrow requests (Feature 2).
 *
 * Approving a request is done inside ONE MySQL transaction:
 *   1. lock the request and its item (SELECT ... FOR UPDATE)
 *   2. check the request is still Pending and the item is still Available
 *   3. create the TRANSACTION row (borrowing starts today)
 *   4. set the request to Approved
 *   5. set the item to Borrowed
 * If any step fails, everything is rolled back, so the data can never end
 * up half-approved. A UNIQUE index on the transaction table also makes it
 * impossible for one item to have two active transactions.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// ---------------------------------------------------------------------
// Actions: approve / reject (POST + CSRF token)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $requestId = (int) ($_POST['request_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'approve') {
        $pdo->beginTransaction();
        try {
            // 1. Lock the request and its item until COMMIT
            $stmt = $pdo->prepare(
                'SELECT r.request_id, r.status, r.item_id, r.tracking_code,
                        i.item_name, i.availability_status, i.approval_status, i.is_archived, s.user_id
                 FROM borrow_request r
                 JOIN item i    ON i.item_id = r.item_id
                 JOIN student s ON s.student_id = r.student_id
                 WHERE r.request_id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$requestId]);
            $request = $stmt->fetch();

            // 2. Check that approving is still possible
            $problem = null;
            if (!$request) {
                $problem = 'That request no longer exists.';
            } elseif ($request['status'] !== 'Pending') {
                $problem = 'This request has already been ' . strtolower($request['status']) . '.';
            } elseif ($request['is_archived'] || $request['approval_status'] !== 'Approved') {
                $problem = "\"{$request['item_name']}\" is no longer offered on BorrowBuddy, so it cannot be lent. Reject this request instead.";
            } elseif ($request['availability_status'] === 'Borrowed') {
                $problem = "\"{$request['item_name']}\" is borrowed by someone else right now. Approve this request after the item has been returned.";
            } elseif ($request['availability_status'] !== 'Available') {
                $problem = "\"{$request['item_name']}\" is marked Unavailable. Mark it as available on the Items page first.";
            }

            if ($problem !== null) {
                $pdo->rollBack();
                flash('error', $problem);
                redirect(current_url());
            }

            // 3. Create the transaction. Borrowing starts today and lasts as many days as the
            //    student asked for (never more than the item's current maximum).
            $pdo->prepare(
                "INSERT INTO `transaction` (request_id, item_id, borrow_date, expected_return_date, status, daily_fine_rate)
                 SELECT r.request_id, r.item_id, CURDATE(),
                        CURDATE() + INTERVAL LEAST(DATEDIFF(r.requested_return_date, r.requested_borrow_date), i.max_borrow_days) DAY,
                        'Active', ?
                 FROM borrow_request r
                 JOIN item i ON i.item_id = r.item_id
                 WHERE r.request_id = ?"
            )->execute([DAILY_FINE_RATE, $requestId]);
            $transactionId = (int) $pdo->lastInsertId();

            // 4. + 5. Update the request and the item
            $pdo->prepare("UPDATE borrow_request SET status = 'Approved', admin_note = NULL WHERE request_id = ?")
                ->execute([$requestId]);
            $pdo->prepare("UPDATE item SET availability_status = 'Borrowed' WHERE item_id = ?")
                ->execute([$request['item_id']]);

            $stmt = $pdo->prepare('SELECT expected_return_date FROM `transaction` WHERE transaction_id = ?');
            $stmt->execute([$transactionId]);
            $dueDate = (string) $stmt->fetchColumn();

            notify((int) $request['user_id'], 'Request',
                "Your request for \"{$request['item_name']}\" was approved. Please return it by " . format_date($dueDate) . '.');

            $pdo->commit();
            flash('success', "Request #$requestId was approved. Transaction #$transactionId started today; the item is due back on "
                . format_date($dueDate) . '.');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // 1062 = duplicate key: the item already has an active transaction (or this request has one)
            if (($e->errorInfo[1] ?? null) === 1062) {
                flash('error', 'This item already has an active transaction, so the request cannot be approved now.');
            } else {
                throw $e;
            }
        }
        redirect(current_url());
    }

    if ($action === 'reject') {
        $note = mb_substr(input('admin_note'), 0, 255);

        $stmt = $pdo->prepare(
            'SELECT r.status, i.item_name, s.user_id
             FROM borrow_request r
             JOIN item i    ON i.item_id = r.item_id
             JOIN student s ON s.student_id = r.student_id
             WHERE r.request_id = ?'
        );
        $stmt->execute([$requestId]);
        $request = $stmt->fetch();

        if (!$request || $request['status'] !== 'Pending') {
            flash('error', 'Only pending requests can be rejected.');
            redirect(current_url());
        }

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE borrow_request SET status = 'Rejected', admin_note = ? WHERE request_id = ? AND status = 'Pending'")
            ->execute([$note !== '' ? $note : null, $requestId]);
        notify((int) $request['user_id'], 'Request',
            "Your request for \"{$request['item_name']}\" was not approved." . ($note !== '' ? " Reason: $note" : ''));
        $pdo->commit();

        flash('success', "Request #$requestId was rejected.");
        redirect(current_url());
    }

    flash('error', 'Unknown action.');
    redirect(current_url());
}

// ---------------------------------------------------------------------
// List with status tabs and search
// ---------------------------------------------------------------------
$status = (string) ($_GET['status'] ?? 'all');
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$statuses = ['Pending', 'Approved', 'Rejected', 'Cancelled'];

if ($status !== 'all' && !in_array($status, $statuses, true)) {
    $status = 'all';
}

$where = ['1 = 1'];
$params = [];
if ($status !== 'all') {
    $where[] = 'r.status = ?';
    $params[] = $status;
}
if ($search !== '') {
    $where[] = '(u.name LIKE ? OR r.student_id LIKE ? OR u.email LIKE ? OR i.item_name LIKE ? OR r.tracking_code LIKE ?)';
    array_push($params, "%$search%", "%$search%", "%$search%", "%$search%", "%$search%");
}

$stmt = $pdo->prepare(
    "SELECT r.*, u.name AS student_name, u.email, u.phone,
            i.item_name, i.category, i.availability_status, i.approval_status AS item_approval,
            i.is_archived, i.max_borrow_days, i.image_path,
            DATEDIFF(r.requested_return_date, r.requested_borrow_date) AS requested_days,
            t.transaction_id, t.status AS transaction_status, t.expected_return_date
     FROM borrow_request r
     JOIN student s ON s.student_id = r.student_id
     JOIN `user` u  ON u.user_id = s.user_id
     JOIN item i    ON i.item_id = r.item_id
     LEFT JOIN `transaction` t ON t.request_id = r.request_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY (r.status = 'Pending') DESC,
              CASE WHEN r.status = 'Pending' THEN r.request_date END ASC,
              r.request_date DESC"
);
$stmt->execute($params);
$requests = $stmt->fetchAll();

// Numbers for the tabs (GROUP BY status)
$counts = array_fill_keys($statuses, 0);
foreach ($pdo->query('SELECT status, COUNT(*) AS total FROM borrow_request GROUP BY status') as $row) {
    $counts[$row['status']] = (int) $row['total'];
}
$tabs = ['all' => ['All requests', array_sum($counts)]];
foreach ($statuses as $name) {
    $tabs[$name] = [$name, $counts[$name]];
}

$pageTitle = 'Borrow requests';
$pageSubtitle = 'Approve or reject requests from students';
require __DIR__ . '/../../includes/admin_header.php';
?>

<div class="tabs">
    <?php foreach ($tabs as $key => [$label, $count]): ?>
        <a class="chip<?= $status === $key ? ' active' : '' ?>" href="<?= url('admin/requests.php?status=' . urlencode($key)) ?>">
            <?= e($label) ?> <span class="count"><?= (int) $count ?></span>
        </a>
    <?php endforeach; ?>
</div>

<div class="toolbar">
    <form class="toolbar-filters" method="get" action="<?= url('admin/requests.php') ?>">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <div class="search-field">
            <?= icon('search') ?>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Student, student ID, item or reference" aria-label="Search requests">
        </div>
        <button class="btn btn-outline" type="submit">Search</button>
        <?php if ($search !== ''): ?>
            <a class="btn btn-ghost" href="<?= url('admin/requests.php?status=' . urlencode($status)) ?>">Clear</a>
        <?php endif; ?>
    </form>
    <p class="muted mb-0">Approving starts the borrowing today at <?= e(format_money(DAILY_FINE_RATE)) ?> per late day.</p>
</div>

<section class="panel">
    <?php if ($requests): ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Request</th>
                    <th>Borrower</th>
                    <th>Item</th>
                    <th>Requested period</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($requests as $row):
                    $rowId = 'request-' . (int) $row['request_id'];
                    $isPending = $row['status'] === 'Pending';
                    $itemOffered = !$row['is_archived'] && $row['item_approval'] === 'Approved';
                    $canApprove = $isPending && $itemOffered && $row['availability_status'] === 'Available';
                    $slug = category_slug($row['category']); ?>
                    <tr>
                        <td>
                            <span class="cell-strong">#<?= (int) $row['request_id'] ?></span>
                            <span class="cell-sub nowrap"><?= e($row['tracking_code']) ?></span>
                            <span class="cell-sub"><?= e(format_date($row['request_date'])) ?></span>
                        </td>
                        <td>
                            <?= e($row['student_name']) ?>
                            <span class="cell-sub"><?= e($row['student_id']) ?></span>
                        </td>
                        <td>
                            <div class="cell-item">
                                <span class="cell-thumb thumb-<?= $slug ?>">
                                    <?php if ($row['image_path']): ?>
                                        <img class="thumb-photo" src="<?= e(item_image_url($row['image_path'])) ?>" alt="">
                                    <?php else: ?>
                                        <img src="<?= asset('images/categories/' . $slug . '.svg') ?>" alt="">
                                    <?php endif; ?>
                                </span>
                                <div>
                                    <div class="cell-title"><?= e($row['item_name']) ?></div>
                                    <?php if ($isPending): ?>
                                        <span class="cell-sub"><?= $itemOffered ? status_badge($row['availability_status']) : status_badge('Unavailable') ?></span>
                                    <?php else: ?>
                                        <span class="cell-sub"><?= e($row['category']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td class="nowrap">
                            <?= e(format_date($row['requested_borrow_date'])) ?>
                            <span class="cell-sub">to <?= e(format_date($row['requested_return_date'])) ?> &middot; <?= plural((int) $row['requested_days'], 'day') ?></span>
                        </td>
                        <td><?= status_badge($row['status']) ?></td>
                        <td>
                            <div class="actions">
                                <button type="button" class="btn btn-ghost btn-sm" data-toggle-row="<?= $rowId ?>" aria-expanded="false" aria-controls="<?= $rowId ?>">
                                    <?= icon('eye') ?> <span>Details</span>
                                </button>
                                <?php if ($isPending): ?>
                                    <?php if ($canApprove): ?>
                                        <form method="post" action="<?= e(current_url()) ?>"
                                              data-confirm="Approve request #<?= (int) $row['request_id'] ?>? &quot;<?= e($row['item_name']) ?>&quot; will be marked as borrowed by <?= e($row['student_name']) ?> from today.">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $row['request_id'] ?>">
                                            <input type="hidden" name="action" value="approve">
                                            <button class="btn btn-success btn-sm" type="submit"><?= icon('check') ?> Approve</button>
                                        </form>
                                    <?php else: ?>
                                        <button class="btn btn-success btn-sm" type="button" disabled
                                                title="The item is not available right now"><?= icon('check') ?> Approve</button>
                                    <?php endif; ?>
                                    <form method="post" action="<?= e(current_url()) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="request_id" value="<?= (int) $row['request_id'] ?>">
                                        <input type="hidden" name="action" value="reject">
                                        <input type="hidden" name="admin_note" value="">
                                        <button class="btn btn-danger btn-sm" type="submit"
                                                data-prompt="Reason for rejecting this request (optional, shown to the student):"
                                                data-prompt-field="admin_note"><?= icon('x') ?> Reject</button>
                                    </form>
                                <?php elseif ($row['transaction_id']): ?>
                                    <a class="btn btn-outline btn-sm" href="<?= url('admin/transactions.php?view=all&q=' . urlencode($row['tracking_code'])) ?>">
                                        <?= icon('swap') ?> Transaction #<?= (int) $row['transaction_id'] ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <tr class="detail-row" id="<?= $rowId ?>" hidden>
                        <td colspan="6">
                            <div class="detail-box">
                                <div><span class="label">Email</span><a href="mailto:<?= e($row['email']) ?>"><?= e($row['email']) ?></a></div>
                                <div><span class="label">Contact number</span><?= e($row['phone'] ?? '—') ?></div>
                                <div><span class="label">Requested on</span><?= e(format_datetime($row['request_date'])) ?></div>
                                <div><span class="label">Item limit</span>Up to <?= plural((int) $row['max_borrow_days'], 'day') ?></div>
                                <div><span class="label">Item status</span>
                                    <?= status_badge($row['availability_status']) ?>
                                    <?php if (!$itemOffered): ?> <?= status_badge($row['is_archived'] ? 'Archived' : $row['item_approval']) ?><?php endif; ?>
                                </div>
                                <div><span class="label">Transaction</span>
                                    <?php if ($row['transaction_id']): ?>
                                        #<?= (int) $row['transaction_id'] ?> &middot; <?= e($row['transaction_status']) ?>, due <?= e(format_date($row['expected_return_date'])) ?>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </div>
                                <div class="wide"><span class="label">Purpose</span><?= $row['purpose'] ? e($row['purpose']) : '<span class="muted">Not given</span>' ?></div>
                                <?php if ($row['admin_note']): ?>
                                    <div class="wide"><span class="label">Admin note</span><?= e($row['admin_note']) ?></div>
                                <?php endif; ?>
                                <?php if ($isPending && $row['requested_borrow_date'] !== today()): ?>
                                    <div class="wide muted">If approved, the borrowing starts on the day of approval and lasts
                                        <?= plural(min((int) $row['requested_days'], (int) $row['max_borrow_days']), 'day') ?>.</div>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="panel-empty">No borrow requests match these filters.</div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

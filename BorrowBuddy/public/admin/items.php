<?php
/**
 * Admin - Items (Feature 1).
 * View all items, approve or reject student listings, change availability,
 * archive / restore and delete items. Adding and editing: item_form.php.
 *
 * Items with borrowing history are never deleted (only archived), so old
 * requests and transactions always keep their item.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_admin();

$pdo = db();

// ---------------------------------------------------------------------
// Actions (all sent with POST + CSRF token)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    $itemId = (int) ($_POST['item_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');

    $stmt = $pdo->prepare(
        'SELECT i.*, s.user_id AS owner_user_id,
                (SELECT COUNT(*) FROM borrow_request r WHERE r.item_id = i.item_id) AS request_count
         FROM item i
         LEFT JOIN student s ON s.student_id = i.owner_student_id
         WHERE i.item_id = ?'
    );
    $stmt->execute([$itemId]);
    $item = $stmt->fetch();

    if (!$item) {
        flash('error', 'That item no longer exists.');
        redirect(current_url());
    }

    $name = $item['item_name'];
    $ownerUserId = $item['owner_user_id'] ? (int) $item['owner_user_id'] : null;
    $isBorrowed = $item['availability_status'] === 'Borrowed';

    switch ($action) {
        case 'approve':
            $pdo->prepare("UPDATE item SET approval_status = 'Approved', admin_note = NULL WHERE item_id = ?")
                ->execute([$itemId]);
            if ($ownerUserId) {
                notify($ownerUserId, 'Listing', "Your listing \"$name\" was approved and is now visible to other students.");
            }
            flash('success', "\"$name\" was approved and is now visible on the website.");
            break;

        case 'reject':
            if ($isBorrowed) {
                flash('error', "\"$name\" is borrowed right now. Record its return before rejecting it.");
                break;
            }
            $note = mb_substr(input('admin_note'), 0, 255);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE item SET approval_status = 'Rejected', admin_note = ? WHERE item_id = ?")
                ->execute([$note !== '' ? $note : null, $itemId]);
            cancel_pending_requests($itemId, $name, 'The item is no longer offered on BorrowBuddy.');
            if ($ownerUserId) {
                notify($ownerUserId, 'Listing', "Your listing \"$name\" was not approved." . ($note !== '' ? " Reason: $note" : ''));
            }
            $pdo->commit();
            flash('success', "\"$name\" was rejected.");
            break;

        case 'available':
        case 'unavailable':
            if ($isBorrowed) {
                flash('error', "\"$name\" is borrowed right now. Record its return on the Transactions page first.");
                break;
            }
            $newStatus = $action === 'available' ? 'Available' : 'Unavailable';
            $pdo->prepare('UPDATE item SET availability_status = ? WHERE item_id = ?')->execute([$newStatus, $itemId]);
            flash('success', "\"$name\" is now marked as $newStatus.");
            break;

        case 'archive':
            if ($isBorrowed) {
                flash('error', "\"$name\" is borrowed right now and cannot be archived until it is returned.");
                break;
            }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE item SET is_archived = 1 WHERE item_id = ?')->execute([$itemId]);
            $cancelled = cancel_pending_requests($itemId, $name, 'The item was removed from BorrowBuddy.');
            $pdo->commit();
            flash('success', "\"$name\" was archived. Its borrowing history is kept"
                . ($cancelled ? " and $cancelled pending " . ($cancelled === 1 ? 'request was' : 'requests were') . ' cancelled.' : '.'));
            break;

        case 'restore':
            $pdo->prepare('UPDATE item SET is_archived = 0 WHERE item_id = ?')->execute([$itemId]);
            flash('success', "\"$name\" was restored.");
            break;

        case 'delete':
            // Deleting is only allowed when no borrow request refers to the item
            if ((int) $item['request_count'] > 0) {
                flash('error', "\"$name\" has borrowing history, so it cannot be deleted. Archive it instead.");
                break;
            }
            $pdo->prepare('DELETE FROM item WHERE item_id = ?')->execute([$itemId]);
            delete_upload(ITEM_UPLOAD_DIR, $item['image_path']);
            flash('success', "\"$name\" was deleted permanently.");
            break;

        default:
            flash('error', 'Unknown action.');
    }

    redirect(current_url());
}

// ---------------------------------------------------------------------
// List with search and filters
// ---------------------------------------------------------------------
$status       = (string) ($_GET['status'] ?? 'all');
$search       = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$category     = (string) ($_GET['category'] ?? '');
$availability = (string) ($_GET['availability'] ?? '');

if (!in_array($status, ['all', 'Pending', 'Approved', 'Rejected', 'archived'], true)) {
    $status = 'all';
}
if (!in_array($category, item_categories(), true)) {
    $category = '';
}
if (!in_array($availability, ['Available', 'Borrowed', 'Unavailable'], true)) {
    $availability = '';
}

$where = [];
$params = [];

if ($status === 'archived') {
    $where[] = 'i.is_archived = 1';
} else {
    $where[] = 'i.is_archived = 0';
    if ($status !== 'all') {
        $where[] = 'i.approval_status = ?';
        $params[] = $status;
    }
}
if ($search !== '') {
    $where[] = '(i.item_name LIKE ? OR u.name LIKE ? OR i.owner_student_id LIKE ?)';
    array_push($params, "%$search%", "%$search%", "%$search%");
}
if ($category !== '') {
    $where[] = 'i.category = ?';
    $params[] = $category;
}
if ($availability !== '') {
    $where[] = 'i.availability_status = ?';
    $params[] = $availability;
}

$stmt = $pdo->prepare(
    "SELECT i.*, u.name AS owner_name,
            (SELECT COUNT(*) FROM borrow_request r WHERE r.item_id = i.item_id) AS request_count
     FROM item i
     LEFT JOIN student s ON s.student_id = i.owner_student_id
     LEFT JOIN `user` u  ON u.user_id = s.user_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY (i.approval_status = 'Pending') DESC, i.created_at DESC"
);
$stmt->execute($params);
$items = $stmt->fetchAll();

// Numbers for the status tabs
$counts = $pdo->query(
    "SELECT SUM(is_archived = 0) AS all_items,
            SUM(is_archived = 0 AND approval_status = 'Pending')  AS pending,
            SUM(is_archived = 0 AND approval_status = 'Approved') AS approved,
            SUM(is_archived = 0 AND approval_status = 'Rejected') AS rejected,
            SUM(is_archived = 1) AS archived
     FROM item"
)->fetch();

$tabs = [
    'all'      => ['All items', $counts['all_items']],
    'Pending'  => ['Pending approval', $counts['pending']],
    'Approved' => ['Approved', $counts['approved']],
    'Rejected' => ['Rejected', $counts['rejected']],
    'archived' => ['Archived', $counts['archived']],
];

$pageTitle = 'Items';
$pageSubtitle = 'Approve listings and manage the inventory';
require __DIR__ . '/../../includes/admin_header.php';
?>

<div class="tabs">
    <?php foreach ($tabs as $key => [$label, $count]): ?>
        <a class="chip<?= $status === $key ? ' active' : '' ?>" href="<?= url('admin/items.php?status=' . urlencode($key)) ?>">
            <?= e($label) ?> <span class="count"><?= (int) $count ?></span>
        </a>
    <?php endforeach; ?>
</div>

<div class="toolbar">
    <form class="toolbar-filters" method="get" action="<?= url('admin/items.php') ?>">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <div class="search-field">
            <?= icon('search') ?>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Item, owner or student ID" aria-label="Search items">
        </div>
        <select name="category" data-autosubmit aria-label="Category">
            <option value="">All categories</option>
            <?php foreach (item_categories() as $option): ?>
                <option value="<?= e($option) ?>"<?= $category === $option ? ' selected' : '' ?>><?= e($option) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="availability" data-autosubmit aria-label="Availability">
            <option value="">Any availability</option>
            <?php foreach (['Available', 'Borrowed', 'Unavailable'] as $option): ?>
                <option value="<?= $option ?>"<?= $availability === $option ? ' selected' : '' ?>><?= $option ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-outline" type="submit">Filter</button>
        <?php if ($search !== '' || $category !== '' || $availability !== ''): ?>
            <a class="btn btn-ghost" href="<?= url('admin/items.php?status=' . urlencode($status)) ?>">Clear</a>
        <?php endif; ?>
    </form>
    <a class="btn btn-primary" href="<?= url('admin/item_form.php') ?>"><?= icon('plus') ?> Add new item</a>
</div>

<section class="panel">
    <?php if ($items): ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Item</th>
                    <th>Owner</th>
                    <th>Condition</th>
                    <th class="num">Max days</th>
                    <th>Availability</th>
                    <th>Approval</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $row):
                    $slug = category_slug($row['category']);
                    $borrowed = $row['availability_status'] === 'Borrowed';
                    $returnTo = e(current_url()); ?>
                    <tr<?= $row['is_archived'] ? ' class="row-muted"' : '' ?>>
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
                                    <div class="cell-title">#<?= (int) $row['item_id'] ?> <?= e($row['item_name']) ?></div>
                                    <span class="cell-sub"><?= e($row['category']) ?> &middot; added <?= e(format_date($row['created_at'])) ?></span>
                                    <?php if ($row['admin_note']): ?><span class="cell-sub">Note: <?= e($row['admin_note']) ?></span><?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?php if ($row['owner_student_id']): ?>
                                <?= e($row['owner_name']) ?><span class="cell-sub"><?= e($row['owner_student_id']) ?></span>
                            <?php else: ?>
                                <span class="muted">BorrowBuddy inventory</span>
                            <?php endif; ?>
                        </td>
                        <td><?= e($row['item_condition']) ?></td>
                        <td class="num"><?= (int) $row['max_borrow_days'] ?></td>
                        <td><?= status_badge($row['availability_status']) ?></td>
                        <td><?= status_badge($row['is_archived'] ? 'Archived' : $row['approval_status']) ?></td>
                        <td>
                            <div class="actions actions-wide">
                                <a class="btn btn-outline btn-sm" href="<?= url('admin/item_form.php?id=' . (int) $row['item_id']) ?>"><?= icon('edit') ?> Edit</a>

                                <?php if (!$row['is_archived'] && $row['approval_status'] !== 'Approved'): ?>
                                    <form method="post" action="<?= $returnTo ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                                        <input type="hidden" name="action" value="approve">
                                        <button class="btn btn-success btn-sm" type="submit"><?= icon('check') ?> Approve</button>
                                    </form>
                                <?php endif; ?>

                                <?php if (!$row['is_archived'] && $row['approval_status'] === 'Pending'): ?>
                                    <form method="post" action="<?= $returnTo ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                                        <input type="hidden" name="action" value="reject">
                                        <input type="hidden" name="admin_note" value="">
                                        <button class="btn btn-danger btn-sm" type="submit"
                                                data-prompt="Reason for rejecting this listing (optional, shown to the student):"
                                                data-prompt-field="admin_note"><?= icon('x') ?> Reject</button>
                                    </form>
                                <?php endif; ?>

                                <?php if (!$row['is_archived'] && $row['approval_status'] === 'Approved' && !$borrowed): ?>
                                    <form method="post" action="<?= $returnTo ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                                        <?php if ($row['availability_status'] === 'Available'): ?>
                                            <input type="hidden" name="action" value="unavailable">
                                            <button class="btn btn-outline btn-sm" type="submit">Mark unavailable</button>
                                        <?php else: ?>
                                            <input type="hidden" name="action" value="available">
                                            <button class="btn btn-outline btn-sm" type="submit">Mark available</button>
                                        <?php endif; ?>
                                    </form>
                                <?php endif; ?>

                                <?php if ((int) $row['request_count'] > 0): ?>
                                    <a class="btn btn-ghost btn-sm" href="<?= url('admin/transactions.php?item_id=' . (int) $row['item_id']) ?>"><?= icon('clock') ?> History</a>
                                <?php endif; ?>

                                <?php if ($row['is_archived']): ?>
                                    <form method="post" action="<?= $returnTo ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                                        <input type="hidden" name="action" value="restore">
                                        <button class="btn btn-outline btn-sm" type="submit">Restore</button>
                                    </form>
                                <?php elseif (!$borrowed): ?>
                                    <form method="post" action="<?= $returnTo ?>"
                                          data-confirm="Archive &quot;<?= e($row['item_name']) ?>&quot;? It will be hidden from the website, but its history is kept.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                                        <input type="hidden" name="action" value="archive">
                                        <button class="btn btn-ghost btn-sm" type="submit"><?= icon('archive') ?> Archive</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ((int) $row['request_count'] === 0): ?>
                                    <form method="post" action="<?= $returnTo ?>"
                                          data-confirm="Delete &quot;<?= e($row['item_name']) ?>&quot; permanently? This cannot be undone.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button class="btn btn-danger btn-sm" type="submit" title="Delete permanently"><?= icon('trash') ?></button>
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
        <div class="panel-empty">No items match these filters.</div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/../../includes/admin_footer.php'; ?>

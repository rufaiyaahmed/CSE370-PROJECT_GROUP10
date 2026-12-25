<?php
/**
 * Item Details (Feature 1): everything about one approved item, its
 * borrowing statistics, reviews and similar items.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$itemId = (int) ($_GET['id'] ?? 0);

// Only approved, non-archived items are public
$stmt = $pdo->prepare(
    "SELECT i.*, u.name AS owner_name
     FROM item i
     LEFT JOIN student s ON s.student_id = i.owner_student_id
     LEFT JOIN `user` u  ON u.user_id = s.user_id
     WHERE i.item_id = ? AND i.approval_status = 'Approved' AND i.is_archived = 0"
);
$stmt->execute([$itemId]);
$item = $stmt->fetch();

if (!$item) {
    http_response_code(404);
    $pageTitle = 'Item not found';
    require __DIR__ . '/../includes/header.php';
    ?>
    <section class="section">
        <div class="container container-narrow">
            <div class="empty-state">
                <?= icon('search') ?>
                <h3>This item could not be found</h3>
                <p>It may have been removed, or it has not been approved yet.</p>
                <a class="btn btn-primary" href="<?= url('items.php') ?>">Browse items</a>
            </div>
        </div>
    </section>
    <?php
    require __DIR__ . '/../includes/footer.php';
    exit;
}

// How many times it was borrowed, and when it is due back if borrowed now
$stmt = $pdo->prepare(
    "SELECT COUNT(*) AS times_borrowed,
            MAX(CASE WHEN status = 'Active' THEN expected_return_date END) AS due_back
     FROM `transaction`
     WHERE item_id = ?"
);
$stmt->execute([$itemId]);
$history = $stmt->fetch();

// Reviews (supporting REVIEW table): average rating with AVG()
$stmt = $pdo->prepare('SELECT ROUND(AVG(rating), 1) AS average, COUNT(*) AS total FROM review WHERE item_id = ?');
$stmt->execute([$itemId]);
$rating = $stmt->fetch();

$stmt = $pdo->prepare(
    'SELECT r.rating, r.feedback, r.review_date, u.name
     FROM review r
     JOIN student s ON s.student_id = r.student_id
     JOIN `user` u  ON u.user_id = s.user_id
     WHERE r.item_id = ?
     ORDER BY r.review_date DESC
     LIMIT 3'
);
$stmt->execute([$itemId]);
$reviews = $stmt->fetchAll();

// Number of students who saved this item (supporting SAVES table)
$stmt = $pdo->prepare('SELECT COUNT(*) FROM saves WHERE item_id = ?');
$stmt->execute([$itemId]);
$savedCount = (int) $stmt->fetchColumn();

// Similar items from the same category
$stmt = $pdo->prepare(
    "SELECT i.item_id, i.item_name, i.category, i.item_condition, i.availability_status,
            i.max_borrow_days, i.image_path, u.name AS owner_name
     FROM item i
     LEFT JOIN student s ON s.student_id = i.owner_student_id
     LEFT JOIN `user` u  ON u.user_id = s.user_id
     WHERE i.category = ? AND i.item_id <> ?
       AND i.approval_status = 'Approved' AND i.is_archived = 0
     ORDER BY (i.availability_status = 'Available') DESC, i.created_at DESC
     LIMIT 4"
);
$stmt->execute([$item['category'], $itemId]);
$similarItems = $stmt->fetchAll();

$slug = category_slug($item['category']);
$pageTitle = $item['item_name'];
require __DIR__ . '/../includes/header.php';
?>

<section class="section-tight">
    <div class="container">
        <div class="breadcrumb on-light">
            <a href="<?= url('index.php') ?>">Home</a> /
            <a href="<?= url('items.php') ?>">Browse items</a> /
            <a href="<?= url('items.php?category=' . urlencode($item['category'])) ?>"><?= e($item['category']) ?></a>
        </div>

        <div class="details-grid">
            <div class="details-media">
                <div class="item-thumb thumb-<?= $slug ?>">
                    <?php if ($item['image_path']): ?>
                        <img class="thumb-photo" src="<?= e(item_image_url($item['image_path'])) ?>" alt="<?= e($item['item_name']) ?>">
                    <?php else: ?>
                        <img class="thumb-icon" src="<?= asset('images/categories/' . $slug . '.svg') ?>" alt="">
                    <?php endif; ?>
                </div>
            </div>

            <div class="details-info">
                <span class="item-category"><?= e($item['category']) ?></span>
                <h1><?= e($item['item_name']) ?></h1>

                <div class="details-badges">
                    <?= status_badge($item['availability_status']) ?>
                    <span class="badge badge-gray">Condition: <?= e($item['item_condition']) ?></span>
                    <?php if ((int) $rating['total'] > 0): ?>
                        <span class="rating"><?= icon('star') ?> <?= e($rating['average']) ?>
                            <span class="muted" style="font-weight: 500;">(<?= plural((int) $rating['total'], 'review') ?>)</span></span>
                    <?php endif; ?>
                </div>

                <p><?= nl2br(e($item['description'])) ?></p>

                <div class="facts">
                    <div class="fact">
                        <span class="label">Maximum borrowing time</span>
                        <strong><?= plural((int) $item['max_borrow_days'], 'day') ?></strong>
                    </div>
                    <div class="fact">
                        <span class="label">Listed by</span>
                        <strong><?= e(owner_label($item['owner_name'])) ?></strong>
                    </div>
                    <div class="fact">
                        <span class="label">Borrowed so far</span>
                        <strong><?= plural((int) $history['times_borrowed'], 'time') ?></strong>
                    </div>
                    <div class="fact">
                        <span class="label">Saved by</span>
                        <strong><?= plural($savedCount, 'student') ?></strong>
                    </div>
                </div>

                <?php if ($item['availability_status'] === 'Available'): ?>
                    <a class="btn btn-primary btn-lg" href="<?= url('borrow_item.php?item=' . $itemId) ?>">
                        <?= icon('inbox') ?> Request to borrow
                    </a>
                    <p class="help-text" style="margin-top: 12px;"><?= icon('info') ?>
                        Late returns cost <?= e(format_money(DAILY_FINE_RATE)) ?> per day.</p>
                <?php elseif ($item['availability_status'] === 'Borrowed'): ?>
                    <div class="callout callout-warning">
                        <?= icon('clock') ?>
                        <p>This item is currently borrowed<?= $history['due_back'] ? ' and is expected back by <strong>' . e(format_date($history['due_back'])) . '</strong>' : '' ?>.
                            Please check again later.</p>
                    </div>
                <?php else: ?>
                    <div class="callout callout-danger">
                        <?= icon('alert') ?>
                        <p>This item is unavailable at the moment (for example, it is being repaired).</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<?php if ($reviews): ?>
<section class="section-tight">
    <div class="container container-narrow" style="margin-left: auto; margin-right: auto;">
        <div class="card">
            <div class="card-title"><h2>What borrowers say</h2></div>
            <?php foreach ($reviews as $review): ?>
                <div class="review">
                    <div class="review-head">
                        <strong><?= e(owner_label($review['name'])) ?></strong>
                        <span class="rating"><?= str_repeat(icon('star'), (int) $review['rating']) ?></span>
                    </div>
                    <?php if ($review['feedback']): ?><p class="mb-0"><?= e($review['feedback']) ?></p><?php endif; ?>
                    <small class="muted"><?= e(format_date($review['review_date'])) ?></small>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($similarItems): ?>
<section class="section-tight">
    <div class="container">
        <div class="section-header">
            <div><h2>More in <?= e($item['category']) ?></h2></div>
            <a class="btn btn-outline" href="<?= url('items.php?category=' . urlencode($item['category'])) ?>">See all</a>
        </div>
        <div class="item-grid">
            <?php foreach ($similarItems as $item) {
                require __DIR__ . '/../includes/item_card.php';
            } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>

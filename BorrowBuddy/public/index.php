<?php
/**
 * Homepage: hero with search, live statistics, categories,
 * featured items and a short "how it works" guide.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();

// Live numbers straight from the database
$stats = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM item
          WHERE approval_status = 'Approved' AND is_archived = 0) AS listed,
        (SELECT COUNT(*) FROM item
          WHERE approval_status = 'Approved' AND is_archived = 0
            AND availability_status = 'Available') AS available,
        (SELECT COUNT(*) FROM student) AS students,
        (SELECT COUNT(*) FROM `transaction` WHERE status = 'Returned') AS completed"
)->fetch();

// Number of approved items in each category (GROUP BY)
$categoryCounts = $pdo->query(
    "SELECT category, COUNT(*) AS total
     FROM item
     WHERE approval_status = 'Approved' AND is_archived = 0
     GROUP BY category"
)->fetchAll(PDO::FETCH_KEY_PAIR);

// Featured items: the newest approved items that can be borrowed right now
$featured = $pdo->query(
    "SELECT i.item_id, i.item_name, i.category, i.item_condition, i.availability_status,
            i.max_borrow_days, i.image_path, u.name AS owner_name
     FROM item i
     LEFT JOIN student s ON s.student_id = i.owner_student_id
     LEFT JOIN `user` u  ON u.user_id = s.user_id
     WHERE i.approval_status = 'Approved' AND i.is_archived = 0
       AND i.availability_status = 'Available'
     ORDER BY i.created_at DESC
     LIMIT 8"
)->fetchAll();

$heroItems = array_slice($featured, 0, 3);

$pageTitle = 'Borrow and lend academic items';
require __DIR__ . '/../includes/header.php';
?>

<section class="hero">
    <div class="container hero-grid">
        <div>
            <span class="hero-tag"><?= icon('users') ?> Made for university students</span>
            <h1>Borrow what you need.<br><em>Lend</em> what you don't.</h1>
            <p class="hero-lead">Calculators, textbooks, Arduino kits and lab equipment, shared between students.
                No account needed: request an item and follow it with a private tracking reference.</p>

            <form class="hero-search" action="<?= url('items.php') ?>" method="get" role="search">
                <label for="hero-search" class="sr-only">Search items by name</label>
                <input type="search" id="hero-search" name="q" placeholder="Search for a calculator, book, Arduino kit...">
                <button class="btn btn-primary" type="submit"><?= icon('search') ?> Search</button>
            </form>

            <div class="hero-actions">
                <a class="btn btn-light" href="<?= url('items.php') ?>">Browse all items <?= icon('arrow-right') ?></a>
                <a class="btn btn-light" href="<?= url('lend_item.php') ?>"><?= icon('plus') ?> Lend an item</a>
            </div>
        </div>

        <div class="hero-visual" aria-hidden="true">
            <?php foreach ($heroItems as $item): ?>
                <div class="hero-card">
                    <div class="item-thumb thumb-<?= category_slug($item['category']) ?>">
                        <?php if ($item['image_path']): ?>
                            <img class="thumb-photo" src="<?= e(item_image_url($item['image_path'])) ?>" alt="">
                        <?php else: ?>
                            <img class="thumb-icon" src="<?= asset('images/categories/' . category_slug($item['category']) . '.svg') ?>" alt="">
                        <?php endif; ?>
                        <span class="thumb-status"><?= status_badge($item['availability_status']) ?></span>
                    </div>
                    <div class="hero-card-body">
                        <strong><?= e($item['item_name']) ?></strong>
                        <span><?= e($item['category']) ?> &middot; up to <?= plural((int) $item['max_borrow_days'], 'day') ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="stats-strip">
    <div class="container">
        <div class="stats-grid">
            <div class="stat">
                <div class="stat-value"><?= (int) $stats['listed'] ?></div>
                <div class="stat-label">Items listed</div>
            </div>
            <div class="stat">
                <div class="stat-value"><?= (int) $stats['available'] ?></div>
                <div class="stat-label">Available right now</div>
            </div>
            <div class="stat">
                <div class="stat-value"><?= (int) $stats['students'] ?></div>
                <div class="stat-label">Students sharing</div>
            </div>
            <div class="stat">
                <div class="stat-value"><?= (int) $stats['completed'] ?></div>
                <div class="stat-label">Completed borrowings</div>
            </div>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="section-header">
            <div>
                <span class="eyebrow">Categories</span>
                <h2>Find what your course needs</h2>
            </div>
        </div>
        <div class="category-grid">
            <?php foreach (item_categories() as $category): ?>
                <a class="category-tile" href="<?= url('items.php?category=' . urlencode($category)) ?>">
                    <span class="cat-icon thumb-<?= category_slug($category) ?>">
                        <img src="<?= asset('images/categories/' . category_slug($category) . '.svg') ?>" alt="">
                    </span>
                    <?= e($category) ?>
                    <small><?= plural((int) ($categoryCounts[$category] ?? 0), 'item') ?></small>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section" style="padding-top: 0;">
    <div class="container">
        <div class="section-header">
            <div>
                <span class="eyebrow">Featured</span>
                <h2>Available to borrow now</h2>
                <p>The newest items approved by our administrators.</p>
            </div>
            <a class="btn btn-outline" href="<?= url('items.php') ?>">View all items <?= icon('arrow-right') ?></a>
        </div>

        <?php if ($featured): ?>
            <div class="item-grid">
                <?php foreach ($featured as $item) {
                    require __DIR__ . '/../includes/item_card.php';
                } ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <?= icon('box') ?>
                <h3>No items are available right now</h3>
                <p>Check back soon, or be the first to lend something.</p>
                <a class="btn btn-primary" href="<?= url('lend_item.php') ?>">Lend an item</a>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section" style="padding-top: 0;">
    <div class="container">
        <div class="section-header">
            <div>
                <span class="eyebrow">How it works</span>
                <h2>Three simple steps</h2>
            </div>
        </div>
        <div class="steps-grid">
            <div class="card step-card">
                <div class="step-number">1</div>
                <h3>Find an item</h3>
                <p>Search by name or filter by category and availability. Every listing is checked by an administrator first.</p>
            </div>
            <div class="card step-card">
                <div class="step-number">2</div>
                <h3>Send a request</h3>
                <p>Choose your dates and fill in your student details. No account or password is needed.</p>
            </div>
            <div class="card step-card">
                <div class="step-number">3</div>
                <h3>Track with your reference</h3>
                <p>Use your private tracking reference to see approval, your return deadline and any fine.</p>
            </div>
        </div>
    </div>
</section>

<section class="section" style="padding-top: 0;">
    <div class="container">
        <div class="cta-band">
            <div>
                <h2>Have a calculator or textbook you are not using?</h2>
                <p>List it on BorrowBuddy and help another student. You choose how long it can be borrowed.</p>
            </div>
            <a class="btn btn-navy btn-lg" href="<?= url('lend_item.php') ?>"><?= icon('plus') ?> Lend an item</a>
        </div>
    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

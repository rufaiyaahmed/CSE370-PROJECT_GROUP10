<?php
/**
 * Browse Items (Feature 1): search items by name and filter them by
 * category and availability. Only APPROVED, non-archived items appear on
 * the public website.
 *
 * The same page answers the live search: with ?ajax=1 it returns only the
 * results grid, which JavaScript puts into the page.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$search       = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$category     = (string) ($_GET['category'] ?? '');
$availability = (string) ($_GET['availability'] ?? '');
$sort         = (string) ($_GET['sort'] ?? 'newest');

// Ignore filter values that are not in our lists
if (!in_array($category, item_categories(), true)) {
    $category = '';
}
if (!in_array($availability, ['Available', 'Borrowed', 'Unavailable'], true)) {
    $availability = '';
}
if (!in_array($sort, ['newest', 'name'], true)) {
    $sort = 'newest';
}

// Build the query step by step; user input only ever goes into "?" placeholders.
$sql = "SELECT i.item_id, i.item_name, i.category, i.item_condition, i.availability_status,
               i.max_borrow_days, i.image_path, u.name AS owner_name
        FROM item i
        LEFT JOIN student s ON s.student_id = i.owner_student_id
        LEFT JOIN `user` u  ON u.user_id = s.user_id
        WHERE i.approval_status = 'Approved' AND i.is_archived = 0";
$params = [];

if ($search !== '') {
    $sql .= ' AND i.item_name LIKE ?';
    $params[] = '%' . $search . '%';
}
if ($category !== '') {
    $sql .= ' AND i.category = ?';
    $params[] = $category;
}
if ($availability !== '') {
    $sql .= ' AND i.availability_status = ?';
    $params[] = $availability;
}

$sql .= $sort === 'name'
    ? ' ORDER BY i.item_name ASC'
    : " ORDER BY (i.availability_status = 'Available') DESC, i.created_at DESC";

$stmt = db()->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll();

// Live search request: send back only the results grid
if (isset($_GET['ajax'])) {
    require __DIR__ . '/../includes/item_results.php';
    exit;
}

$pageTitle = 'Browse Items';
require __DIR__ . '/../includes/header.php';
?>

<section class="page-header">
    <div class="container">
        <div class="breadcrumb"><a href="<?= url('index.php') ?>">Home</a> / Browse items</div>
        <h1>Browse items</h1>
        <p>Every item was checked by an administrator. Pick an available item and send a borrow request.</p>
    </div>
</section>

<section class="section-tight">
    <div class="container">
        <form id="browse-filters" class="filter-bar" action="<?= url('items.php') ?>" method="get" role="search">
            <div class="form-group filter-search">
                <label for="q">Search by name</label>
                <div class="search-field">
                    <?= icon('search') ?>
                    <input type="search" id="q" name="q" value="<?= e($search) ?>" placeholder="e.g. calculator, Arduino, textbook" autocomplete="off">
                </div>
            </div>
            <div class="form-group">
                <label for="category">Category</label>
                <select id="category" name="category">
                    <option value="">All categories</option>
                    <?php foreach (item_categories() as $option): ?>
                        <option value="<?= e($option) ?>"<?= $category === $option ? ' selected' : '' ?>><?= e($option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="availability">Availability</label>
                <select id="availability" name="availability">
                    <option value="">Any availability</option>
                    <?php foreach (['Available', 'Borrowed', 'Unavailable'] as $option): ?>
                        <option value="<?= $option ?>"<?= $availability === $option ? ' selected' : '' ?>><?= $option ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="sort">Sort by</label>
                <select id="sort" name="sort">
                    <option value="newest"<?= $sort === 'newest' ? ' selected' : '' ?>>Available first</option>
                    <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>Name (A to Z)</option>
                </select>
            </div>
            <div class="form-group">
                <button class="btn btn-primary" type="submit"><?= icon('search') ?> Search</button>
            </div>
        </form>

        <div id="item-results" aria-live="polite">
            <?php require __DIR__ . '/../includes/item_results.php'; ?>
        </div>
    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

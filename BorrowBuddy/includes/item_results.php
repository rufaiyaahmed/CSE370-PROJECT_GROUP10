<?php
/**
 * Results grid of the Browse Items page. Also sent back on its own to the
 * live search (AJAX) request. Expects $items.
 */
?>
<p class="results-count"><?= plural(count($items), 'item') ?> found</p>

<?php if ($items): ?>
    <div class="item-grid">
        <?php foreach ($items as $item) {
            require __DIR__ . '/item_card.php';
        } ?>
    </div>
<?php else: ?>
    <div class="empty-state">
        <?= icon('search') ?>
        <h3>No items match your search</h3>
        <p>Try another name, or clear the filters to see every item.</p>
        <a class="btn btn-outline" href="<?= url('items.php') ?>">Clear filters</a>
    </div>
<?php endif; ?>

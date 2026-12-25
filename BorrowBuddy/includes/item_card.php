<?php
/**
 * One item card for the public website.
 * Expects $item: a row from the item table plus "owner_name".
 */
$slug = category_slug($item['category']);
$owner = owner_label($item['owner_name'] ?? null);
?>
<article class="item-card">
    <a class="item-card-link" href="<?= url('item_details.php?id=' . (int) $item['item_id']) ?>">
        <div class="item-thumb thumb-<?= $slug ?>">
            <?php if (!empty($item['image_path'])): ?>
                <img class="thumb-photo" src="<?= e(item_image_url($item['image_path'])) ?>" alt="<?= e($item['item_name']) ?>" loading="lazy">
            <?php else: ?>
                <img class="thumb-icon" src="<?= asset('images/categories/' . $slug . '.svg') ?>" alt="">
            <?php endif; ?>
            <span class="thumb-status"><?= status_badge($item['availability_status']) ?></span>
        </div>
        <div class="item-card-body">
            <span class="item-category"><?= e($item['category']) ?></span>
            <h3 class="item-title"><?= e($item['item_name']) ?></h3>
            <div class="item-meta">
                <span><?= icon('tag') ?><?= e($item['item_condition']) ?></span>
                <span><?= icon('calendar') ?>Up to <?= plural((int) $item['max_borrow_days'], 'day') ?></span>
            </div>
            <div class="item-owner">
                <span class="avatar"><?= e(mb_substr($owner, 0, 1)) ?></span>
                <span><?= e($owner) ?></span>
            </div>
        </div>
    </a>
</article>

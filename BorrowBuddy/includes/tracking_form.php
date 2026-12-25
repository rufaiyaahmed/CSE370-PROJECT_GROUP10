<?php
/**
 * Form where a student enters a private tracking reference.
 * Optional: $lookupTitle and $lookupText to change the wording.
 */
?>
<div class="card lookup-card">
    <div class="lookup-icon"><?= icon('search') ?></div>
    <h2><?= e($lookupTitle ?? 'Enter your tracking reference') ?></h2>
    <p class="muted"><?= e($lookupText ?? 'You received a private reference such as BR-7KQ2-M9XP-4TZA after submitting a request, or LS-... after listing an item.') ?></p>

    <form method="post" class="lookup-form" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="lookup">
        <label for="tracking_code" class="sr-only">Tracking reference</label>
        <input type="text" id="tracking_code" name="tracking_code" class="input-code"
               placeholder="BR-XXXX-XXXX-XXXX" maxlength="30" required spellcheck="false" autocapitalize="characters">
        <button type="submit" class="btn btn-primary"><?= icon('search') ?> Check status</button>
    </form>

    <p class="help-text"><?= icon('shield') ?> Keep your reference private: anyone who has it can see this request.</p>
</div>

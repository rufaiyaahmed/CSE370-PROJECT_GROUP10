<?php
/**
 * Borrow an Item (Feature 2): a student requests an available item
 * without logging in. The request stays "Pending" until an administrator
 * approves or rejects it. The student receives a BR-... tracking reference.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$today = today();
$latestStart = add_days($today, MAX_ADVANCE_DAYS);

// Items that can be requested right now: approved, not archived, available
$availableItems = $pdo->query(
    "SELECT item_id, item_name, category, item_condition, max_borrow_days, image_path, owner_student_id
     FROM item
     WHERE approval_status = 'Approved' AND is_archived = 0 AND availability_status = 'Available'
     ORDER BY item_name"
)->fetchAll();
$itemsById = array_column($availableItems, null, 'item_id');

$form = [
    'item_id' => (string) (int) ($_GET['item'] ?? 0),
    'full_name' => '', 'student_id' => '', 'email' => '', 'phone' => '',
    'borrow_date' => $today, 'return_date' => '', 'purpose' => '',
];
$errors = [];

// A link from an item that is no longer available
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && (int) $form['item_id'] > 0 && !isset($itemsById[(int) $form['item_id']])) {
    $notice = 'The item you selected is not available right now. Please choose another item.';
    $form['item_id'] = '0';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();

    foreach (array_keys($form) as $field) {
        $form[$field] = input($field);
    }

    // 1. Validate on the server
    $student = validate_student_details($form, $errors);
    $item = $itemsById[(int) $form['item_id']] ?? null;

    if (!$item) {
        $errors['item_id'] = 'Please choose an item that is available right now.';
    }

    if (!is_valid_date($form['borrow_date'])) {
        $errors['borrow_date'] = 'Enter a valid borrowing date.';
    } elseif ($form['borrow_date'] < $today) {
        $errors['borrow_date'] = 'The borrowing date cannot be in the past.';
    } elseif ($form['borrow_date'] > $latestStart) {
        $errors['borrow_date'] = 'The borrowing date can be at most ' . MAX_ADVANCE_DAYS . ' days from today.';
    }

    if (!is_valid_date($form['return_date'])) {
        $errors['return_date'] = 'Enter a valid expected return date.';
    } elseif (!isset($errors['borrow_date'])) {
        $days = days_between($form['borrow_date'], $form['return_date']);
        if ($days < 1) {
            $errors['return_date'] = 'The return date must be after the borrowing date.';
        } elseif ($item && $days > (int) $item['max_borrow_days']) {
            $errors['return_date'] = 'This item can be borrowed for at most ' . plural((int) $item['max_borrow_days'], 'day') . '.';
        }
    }

    if (text_length($form['purpose']) > 255) {
        $errors['purpose'] = 'Keep the purpose under 255 characters.';
    }

    if ($item && !isset($errors['student_id']) && $item['owner_student_id'] !== null
        && strcasecmp($item['owner_student_id'], $student['student_id']) === 0) {
        $errors['student_id'] = 'You cannot borrow an item that you listed yourself.';
    }

    // 2. Save the request (and the student, if new) in one transaction
    if (!$errors) {
        $pdo->beginTransaction();
        try {
            $borrower = find_or_create_student($student);

            // A student may have only one pending request for the same item
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM borrow_request
                 WHERE student_id = ? AND item_id = ? AND status = 'Pending'"
            );
            $stmt->execute([$borrower['student_id'], $item['item_id']]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new UserInputException('You already have a pending request for this item. Use your tracking reference to follow it.');
            }

            $trackingCode = generate_tracking_code('BR');
            $stmt = $pdo->prepare(
                'INSERT INTO borrow_request (tracking_code, student_id, item_id,
                                             requested_borrow_date, requested_return_date, purpose)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $trackingCode, $borrower['student_id'], $item['item_id'],
                $form['borrow_date'], $form['return_date'],
                $form['purpose'] !== '' ? $form['purpose'] : null,
            ]);

            notify($borrower['user_id'], 'Request', 'Your borrow request for "' . $item['item_name'] . '" was received and is waiting for approval.');
            $pdo->commit();

            remember_tracking_code($trackingCode);
            $_SESSION['submitted_request'] = [
                'code'        => $trackingCode,
                'item_name'   => $item['item_name'],
                'borrow_date' => $form['borrow_date'],
                'return_date' => $form['return_date'],
            ];
            redirect(url('borrow_item.php?submitted=1'));
        } catch (UserInputException $e) {      // a problem the student can fix
            $pdo->rollBack();
            $errors['general'] = $e->getMessage();
        } catch (Throwable $e) {               // unexpected error: undo and report it
            $pdo->rollBack();
            throw $e;
        }
    }
}

// After a successful submission the page shows the tracking reference once.
$submitted = null;
if (isset($_GET['submitted']) && isset($_SESSION['submitted_request'])) {
    $submitted = $_SESSION['submitted_request'];
    unset($_SESSION['submitted_request']);
}

$pageTitle = 'Borrow an Item';
require __DIR__ . '/../includes/header.php';
?>

<section class="page-header">
    <div class="container">
        <div class="breadcrumb"><a href="<?= url('index.php') ?>">Home</a> / Borrow an item</div>
        <h1>Borrow an item</h1>
        <p>Send a request for an available item. No account is needed: you will get a private reference to track it.</p>
    </div>
</section>

<section class="section-tight">
    <div class="container">

    <?php if ($submitted): ?>
        <div class="card success-card">
            <div class="success-icon"><?= icon('check') ?></div>
            <h2>Your borrow request was sent!</h2>
            <p class="muted">You asked to borrow <strong><?= e($submitted['item_name']) ?></strong>
                from <?= e(format_date($submitted['borrow_date'])) ?> to <?= e(format_date($submitted['return_date'])) ?>.
                Save your private tracking reference:</p>
            <div class="code-box">
                <code><?= e($submitted['code']) ?></code>
                <button type="button" class="btn btn-sm" data-copy="<?= e($submitted['code']) ?>"><?= icon('copy') ?> Copy</button>
            </div>
            <div class="callout" style="text-align: left;">
                <?= icon('info') ?>
                <p>An administrator will review your request. Borrowing starts on the day it is approved,
                    and you keep the same number of days you asked for.</p>
            </div>
            <div class="form-actions" style="justify-content: center; margin-top: 20px;">
                <a class="btn btn-primary" href="<?= url('track_request.php') ?>"><?= icon('search') ?> Track this request</a>
                <a class="btn btn-outline" href="<?= url('items.php') ?>">Browse more items</a>
            </div>
        </div>

    <?php elseif (!$availableItems): ?>
        <div class="empty-state">
            <?= icon('box') ?>
            <h3>No items are available right now</h3>
            <p>All items are currently borrowed or unavailable. Please check again soon.</p>
            <a class="btn btn-primary" href="<?= url('items.php') ?>">Browse items</a>
        </div>

    <?php else: ?>
        <?php if ($notice): ?>
            <div class="alert alert-warning" role="alert"><span><?= e($notice) ?></span></div>
        <?php endif; ?>

        <div class="form-layout">
            <form class="card" id="borrow-form" method="post" action="<?= url('borrow_item.php') ?>" novalidate>
                <?= csrf_field() ?>

                <?php if ($errors): ?>
                    <div class="alert alert-error" role="alert">
                        <span><?= e($errors['general'] ?? 'Please correct the highlighted fields and try again.') ?></span>
                    </div>
                <?php endif; ?>

                <div class="form-section">
                    <h2 class="form-section-title"><span class="step-number">1</span> Choose an item</h2>
                    <div class="form-group<?= error_class($errors, 'item_id') ?>">
                        <label for="item_id">Item<span class="required">*</span></label>
                        <select id="item_id" name="item_id" required>
                            <option value="">Select an available item</option>
                            <?php foreach ($availableItems as $option):
                                $slug = category_slug($option['category']); ?>
                                <option value="<?= (int) $option['item_id'] ?>"
                                        data-name="<?= e($option['item_name']) ?>"
                                        data-category="<?= e($option['category']) ?>"
                                        data-condition="<?= e($option['item_condition']) ?>"
                                        data-max-days="<?= (int) $option['max_borrow_days'] ?>"
                                        data-slug="<?= $slug ?>"
                                        data-icon="<?= asset('images/categories/' . $slug . '.svg') ?>"
                                        data-image="<?= e((string) item_image_url($option['image_path'])) ?>"
                                    <?= (int) $form['item_id'] === (int) $option['item_id'] ? ' selected' : '' ?>>
                                    <?= e($option['item_name']) ?> (up to <?= (int) $option['max_borrow_days'] ?> days)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'item_id') ?>
                    </div>

                    <div class="selected-item" id="selected-item" hidden style="margin-top: 14px;">
                        <div class="mini-thumb"></div>
                        <div>
                            <strong data-field="name"></strong>
                            <div class="muted" data-field="meta" style="font-size: .88rem;"></div>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <h2 class="form-section-title"><span class="step-number">2</span> Borrowing dates</h2>
                    <div class="form-grid">
                        <div class="form-group<?= error_class($errors, 'borrow_date') ?>">
                            <label for="borrow_date">Borrowing date<span class="required">*</span></label>
                            <input type="date" id="borrow_date" name="borrow_date" value="<?= e($form['borrow_date']) ?>"
                                   min="<?= $today ?>" max="<?= $latestStart ?>" required>
                            <?= field_error($errors, 'borrow_date') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'return_date') ?>">
                            <label for="return_date">Expected return date<span class="required">*</span></label>
                            <input type="date" id="return_date" name="return_date" value="<?= e($form['return_date']) ?>"
                                   min="<?= add_days($today, 1) ?>" required>
                            <?= field_error($errors, 'return_date') ?>
                        </div>
                        <div class="form-group full">
                            <p class="duration-note mb-0" id="duration-note" aria-live="polite"></p>
                        </div>
                        <div class="form-group full<?= error_class($errors, 'purpose') ?>">
                            <label for="purpose">Purpose of borrowing (optional)</label>
                            <textarea id="purpose" name="purpose" maxlength="255" style="min-height: 80px;"
                                      placeholder="e.g. CSE360 lab project, MAT215 exam preparation"><?= e($form['purpose']) ?></textarea>
                            <?= field_error($errors, 'purpose') ?>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <h2 class="form-section-title"><span class="step-number">3</span> Your details</h2>
                    <div class="form-grid">
                        <div class="form-group<?= error_class($errors, 'full_name') ?>">
                            <label for="full_name">Full name<span class="required">*</span></label>
                            <input type="text" id="full_name" name="full_name" value="<?= e($form['full_name']) ?>" maxlength="100" required autocomplete="name">
                            <?= field_error($errors, 'full_name') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'student_id') ?>">
                            <label for="student_id">University student ID<span class="required">*</span></label>
                            <input type="text" id="student_id" name="student_id" value="<?= e($form['student_id']) ?>" maxlength="20" required placeholder="e.g. 22101077">
                            <?= field_error($errors, 'student_id') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'email') ?>">
                            <label for="email">Email address<span class="required">*</span></label>
                            <input type="email" id="email" name="email" value="<?= e($form['email']) ?>" maxlength="100" required autocomplete="email">
                            <?= field_error($errors, 'email') ?>
                        </div>
                        <div class="form-group<?= error_class($errors, 'phone') ?>">
                            <label for="phone">Contact number<span class="required">*</span></label>
                            <input type="tel" id="phone" name="phone" value="<?= e($form['phone']) ?>" maxlength="20" required autocomplete="tel" placeholder="e.g. 01712345678">
                            <?= field_error($errors, 'phone') ?>
                        </div>
                    </div>
                </div>

                <div class="form-actions">
                    <a class="btn btn-ghost" href="<?= url('items.php') ?>">Cancel</a>
                    <button type="submit" class="btn btn-primary btn-lg"><?= icon('inbox') ?> Send borrow request</button>
                </div>
            </form>

            <aside class="card side-card">
                <h3>Before you request</h3>
                <ul class="check-list">
                    <li><?= icon('check') ?><span>Borrowing starts on the day an administrator approves your request (when you collect the item).</span></li>
                    <li><?= icon('check') ?><span>You keep the number of days you request, up to the item's maximum.</span></li>
                    <li><?= icon('check') ?><span>Late returns cost <?= e(format_money(DAILY_FINE_RATE)) ?> per day.</span></li>
                    <li><?= icon('check') ?><span>If the item is damaged, you may have to pay compensation.</span></li>
                    <li><?= icon('check') ?><span>Keep your tracking reference: it is the only way to see your request.</span></li>
                </ul>
            </aside>
        </div>
    <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>

<?php
/**
 * BorrowBuddy - helper functions shared by all pages.
 *
 * Sections:
 *   1. Settings lists      6. Students
 *   2. Output and links    7. Tracking references
 *   3. Flash messages      8. Image uploads
 *   4. CSRF protection     9. Notifications
 *   5. Validation/format  10. Icons and error page
 */

// =====================================================================
// 1. Settings lists
// =====================================================================

const MAX_BORROW_DAYS  = 30;   // the longest borrowing period an item may allow
const MAX_ADVANCE_DAYS = 7;    // a borrowing date can be at most 7 days from today

/**
 * An error caused by the user's input, with a message that is safe to show
 * on the page (e.g. "The image is too large"). Unexpected database errors
 * are NOT of this type, so their technical details are never shown.
 */
class UserInputException extends Exception
{
}

function item_categories(): array
{
    return ['Books', 'Calculators', 'Electronics', 'Lab Equipment', 'Stationery', 'Other'];
}

function item_conditions(): array
{
    return ['New', 'Like New', 'Good', 'Fair', 'Poor'];
}


// =====================================================================
// 2. Output and links
// =====================================================================

/** Escapes text before printing it inside HTML (prevents XSS attacks). */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Builds a link to a page inside the public folder, e.g. url('items.php'). */
function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

/** Link to a CSS / JS / image file. "?v=" makes the browser reload it after a change. */
function asset(string $path): string
{
    $file = PUBLIC_PATH . '/assets/' . $path;
    return url('assets/' . $path) . '?v=' . (is_file($file) ? filemtime($file) : 0);
}

/** Sends the browser to another page and stops the script. */
function redirect(string $location): void
{
    header('Location: ' . $location);
    exit;
}

/** Address of the current page with its filters, used to come back after a form. */
function current_url(): string
{
    $query = $_SERVER['QUERY_STRING'] ?? '';
    return ($_SERVER['SCRIPT_NAME'] ?? '/') . ($query !== '' ? '?' . $query : '');
}

/**
 * Finds the web address of the public folder, so every link works both with
 * "php -S localhost:8000 -t public" (address "/") and inside XAMPP htdocs
 * (address "/BorrowBuddy/public").
 */
function detect_base_url(): string
{
    $configured = trim((string) (app_config()['app']['base_url'] ?? ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    if (PHP_SAPI === 'cli') {
        return '';
    }

    $publicDir  = realpath(PUBLIC_PATH);
    $scriptFile = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    if ($publicDir === false || $scriptFile === false || stripos($scriptFile, $publicDir) !== 0) {
        return '';
    }

    // The running script's path inside public/, e.g. "/admin/items.php"
    $insidePublic = str_replace('\\', '/', substr($scriptFile, strlen($publicDir)));
    $scriptName   = $_SERVER['SCRIPT_NAME'] ?? '';
    $length       = strlen($insidePublic);

    if ($length === 0 || strcasecmp(substr($scriptName, -$length), $insidePublic) !== 0) {
        return '';
    }

    return rtrim(substr($scriptName, 0, -$length), '/');
}

/** Coloured label for any status, e.g. Available, Pending, Overdue, Paid. */
function status_badge(string $status): string
{
    $colors = [
        'Available' => 'green', 'Approved' => 'green', 'Returned' => 'green',
        'Paid' => 'green', 'Resolved' => 'green',
        'Borrowed' => 'blue', 'Active' => 'blue',
        'Pending' => 'amber', 'Under Review' => 'amber', 'Accruing' => 'amber',
        'Rejected' => 'red', 'Overdue' => 'red', 'Unpaid' => 'red', 'Open' => 'red',
        'Unavailable' => 'gray', 'Cancelled' => 'gray', 'Not Applicable' => 'gray',
        'Archived' => 'gray', 'No fine' => 'gray',
    ];

    return '<span class="badge badge-' . ($colors[$status] ?? 'gray') . '">' . e($status) . '</span>';
}

/** "Lab Equipment" -> "lab-equipment" (used for CSS classes and icon file names). */
function category_slug(string $category): string
{
    $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $category), '-'));
    return in_array($category, item_categories(), true) ? $slug : 'other';
}

/** Web address of an uploaded item photo, or null when the item has none. */
function item_image_url(?string $fileName): ?string
{
    return $fileName ? url('uploads/items/' . rawurlencode($fileName)) : null;
}

/**
 * Owner name shown on the public website: first name + last initial only,
 * e.g. "Rahim U.", to protect students' privacy.
 */
function owner_label(?string $fullName): string
{
    if ($fullName === null || trim($fullName) === '') {
        return 'BorrowBuddy Inventory';
    }
    $parts = preg_split('/\s+/', trim($fullName));
    $label = $parts[0];
    if (count($parts) > 1) {
        $label .= ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.';
    }
    return $label;
}


// =====================================================================
// 3. Flash messages (shown once on the next page)
// =====================================================================

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function render_flashes(): void
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    foreach ($messages as $message) {
        echo '<div class="alert alert-' . e($message['type']) . '" role="alert">'
            . '<span>' . e($message['message']) . '</span>'
            . '<button type="button" class="alert-close" aria-label="Dismiss message">&times;</button>'
            . '</div>';
    }
}


// =====================================================================
// 4. CSRF protection
//    Every form that changes data sends a secret token that only our own
//    pages know, so other websites cannot submit forms on a user's behalf.
// =====================================================================

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/** Stops the request (with a message) if the form's CSRF token is missing or wrong. */
function require_valid_csrf(): void
{
    $sent = $_POST['csrf_token'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        flash('error', 'The form could not be verified. The page may have expired or the upload was too large. Please try again.');
        redirect(current_url());
    }
}


// =====================================================================
// 5. Validation and formatting
// =====================================================================

/** A trimmed text value from the submitted form ('' if missing). */
function input(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

/** True for a real calendar date written as YYYY-MM-DD. */
function is_valid_date(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function today(): string
{
    return date('Y-m-d');
}

/** add_days('2026-01-10', 5) -> '2026-01-15' */
function add_days(string $date, int $days): string
{
    return (new DateTime($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/** Number of days from $from to $to (negative if $to is earlier). */
function days_between(string $from, string $to): int
{
    $diff = (new DateTime($from))->diff(new DateTime($to));
    return $diff->invert ? -$diff->days : $diff->days;
}

function format_date(?string $date): string
{
    return $date ? date('d M Y', strtotime($date)) : '—';
}

function format_datetime(?string $dateTime): string
{
    return $dateTime ? date('d M Y, g:i A', strtotime($dateTime)) : '—';
}

function format_money($amount): string
{
    return 'BDT ' . number_format((float) $amount, 2);
}

/** plural(1, 'day') -> "1 day", plural(3, 'day') -> "3 days" */
function plural(int $count, string $word): string
{
    return $count . ' ' . $word . ($count === 1 ? '' : 's');
}

/** Length of a text in characters (works with Bangla and other Unicode text). */
function text_length(string $text): int
{
    return mb_strlen($text, 'UTF-8');
}

/** " has-error" when a form field has an error (added to its .form-group). */
function error_class(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' has-error' : '';
}

/** The error message under a form field, if there is one. */
function field_error(array $errors, string $field): string
{
    return isset($errors[$field]) ? '<span class="field-error">' . e($errors[$field]) . '</span>' : '';
}


// =====================================================================
// 6. Students (no login: identified by student ID + email)
// =====================================================================

/**
 * Checks the student details collected by the Lend and Borrow forms.
 * Adds error messages to $errors and returns the cleaned values.
 */
function validate_student_details(array $form, array &$errors): array
{
    $student = [
        'name'       => preg_replace('/\s+/u', ' ', $form['full_name']),
        'student_id' => strtoupper($form['student_id']),
        'email'      => strtolower($form['email']),
        'phone'      => preg_replace('/[\s\-()]/', '', $form['phone']),
    ];

    if (!preg_match('/^[\p{L} .\'-]{3,100}$/u', $student['name'])) {
        $errors['full_name'] = 'Enter your full name (letters only, 3 to 100 characters).';
    }
    if (!preg_match('/^[A-Z0-9-]{4,20}$/', $student['student_id'])) {
        $errors['student_id'] = 'Enter a valid student ID (4 to 20 letters, numbers or dashes).';
    }
    if (!filter_var($student['email'], FILTER_VALIDATE_EMAIL) || strlen($student['email']) > 100) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if (!preg_match('/^\+?[0-9]{7,15}$/', $student['phone'])) {
        $errors['phone'] = 'Enter a valid contact number (7 to 15 digits).';
    }

    return $student;
}

/**
 * Returns the existing student with this ID, or creates the USER + STUDENT
 * rows for a new student. Call it inside a database transaction.
 *
 * A student ID must always be used with the same email address; this stops
 * someone from using another student's ID by mistake.
 *
 * @return array ['student_id' => string, 'user_id' => int]
 * @throws UserInputException with a message that can be shown to the student
 */
function find_or_create_student(array $student): array
{
    $pdo = db();

    $stmt = $pdo->prepare(
        'SELECT s.student_id, u.user_id, u.email
         FROM student s
         JOIN `user` u ON u.user_id = s.user_id
         WHERE s.student_id = ?'
    );
    $stmt->execute([$student['student_id']]);
    $existing = $stmt->fetch();

    if ($existing) {
        if (strcasecmp($existing['email'], $student['email']) !== 0) {
            throw new UserInputException('This student ID is already registered with a different email address. Please use the same email address as before.');
        }
        // Same student again: keep the newest contact number.
        $pdo->prepare('UPDATE `user` SET phone = ? WHERE user_id = ?')
            ->execute([$student['phone'], $existing['user_id']]);

        return ['student_id' => $existing['student_id'], 'user_id' => (int) $existing['user_id']];
    }

    // New student: the email address must not belong to someone else.
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM `user` WHERE email = ?');
    $stmt->execute([$student['email']]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new UserInputException('This email address is already linked to a different student ID.');
    }

    $pdo->prepare('INSERT INTO `user` (name, email, phone) VALUES (?, ?, ?)')
        ->execute([$student['name'], $student['email'], $student['phone']]);
    $userId = (int) $pdo->lastInsertId();

    $pdo->prepare('INSERT INTO student (student_id, user_id) VALUES (?, ?)')
        ->execute([$student['student_id'], $userId]);

    return ['student_id' => $student['student_id'], 'user_id' => $userId];
}


// =====================================================================
// 7. Private tracking references
//    BR-XXXX-XXXX-XXXX = borrow request, LS-XXXX-XXXX-XXXX = item listing.
//    12 random characters from a 32-letter alphabet give 32^12 (about
//    10^18) possibilities, so a reference cannot be guessed, unlike a
//    simple numeric ID.
// =====================================================================

function generate_tracking_code(string $prefix): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O or 1/I: easy to read

    do {
        $random = '';
        for ($i = 0; $i < 12; $i++) {
            $random .= $alphabet[random_int(0, strlen($alphabet) - 1)];   // cryptographically secure
        }
        $code = $prefix . '-' . implode('-', str_split($random, 4));
    } while (tracking_code_exists($code));

    return $code;
}

function tracking_code_exists(string $code): bool
{
    $table = strpos($code, 'LS-') === 0 ? 'item' : 'borrow_request';
    $stmt = db()->prepare("SELECT COUNT(*) FROM $table WHERE tracking_code = ?");
    $stmt->execute([$code]);
    return (int) $stmt->fetchColumn() > 0;
}

/** Accepts "br-h7kd 2qmw 9xta" and returns "BR-H7KD-2QMW-9XTA" ('' if invalid). */
function normalize_tracking_code(string $input): string
{
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input));
    if (!preg_match('/^(BR|LS)([A-Z0-9]{12})$/', $clean, $match)) {
        return '';
    }
    return $match[1] . '-' . implode('-', str_split($match[2], 4));
}

/** The verified reference is kept in the session, never in the page address. */
function remember_tracking_code(string $code): void
{
    $_SESSION['tracking_code'] = $code;
}

function remembered_tracking_code(): ?string
{
    return $_SESSION['tracking_code'] ?? null;
}

function forget_tracking_code(): void
{
    unset($_SESSION['tracking_code']);
}

/**
 * Handles the two reference forms used on the Track and Damage Response
 * pages: "lookup" (enter a reference) and "forget" (clear it).
 */
function handle_tracking_form(string $returnTo): void
{
    $action = $_POST['action'] ?? '';

    if ($action === 'lookup') {
        $code = normalize_tracking_code(input('tracking_code'));
        if ($code === '' || !tracking_code_exists($code)) {
            flash('error', 'No record was found for that tracking reference. Please check it and try again.');
            redirect($returnTo);
        }
        session_regenerate_id(true);
        remember_tracking_code($code);
        redirect($returnTo);
    }

    if ($action === 'forget') {
        forget_tracking_code();
        flash('info', 'The tracking reference was removed from this browser.');
        redirect($returnTo);
    }
}


// =====================================================================
// 8. Image uploads
// =====================================================================

/**
 * Saves an uploaded image and returns its new file name, or null when no
 * file was chosen. The real file type is checked from the file's content,
 * and the file gets a random name with an image extension, so an uploaded
 * file can never be run as PHP code.
 *
 * @throws UserInputException with a message that can be shown to the user
 */
function upload_image(string $field, string $directory, string $prefix): ?string
{
    $file = $_FILES[$field] ?? null;
    if ($file === null || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $maxMb = round(MAX_UPLOAD_BYTES / 1048576, 1);
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > MAX_UPLOAD_BYTES) {
        throw new UserInputException("The image is too large. The maximum size is {$maxMb} MB.");
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new UserInputException('The image could not be uploaded. Please try again.');
    }

    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($allowed[$mimeType]) || @getimagesize($file['tmp_name']) === false) {
        throw new UserInputException('Only JPG, PNG, GIF or WEBP images are allowed.');
    }

    if (!is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    $fileName = $prefix . bin2hex(random_bytes(16)) . '.' . $allowed[$mimeType];
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $fileName)) {
        throw new UserInputException('The image could not be saved on the server.');
    }

    return $fileName;
}

/** Deletes a file created by upload_image() (other names are ignored for safety). */
function delete_upload(string $directory, ?string $fileName): void
{
    if ($fileName && preg_match('/^[a-z]+_[a-f0-9]{32}\.(jpg|png|gif|webp)$/', $fileName)) {
        $path = $directory . '/' . $fileName;
        if (is_file($path)) {
            unlink($path);
        }
    }
}


// =====================================================================
// 9. Notifications (supporting NOTIFICATION table)
// =====================================================================

/** Records a message for a student, e.g. "Your request was approved". */
function notify(int $userId, string $type, string $message): void
{
    db()->prepare('INSERT INTO notification (user_id, type, message) VALUES (?, ?, ?)')
        ->execute([$userId, $type, mb_strimwidth($message, 0, 255, '...', 'UTF-8')]);
}

/**
 * Cancels every pending borrow request for an item that was archived or is
 * no longer approved, and tells each student why. Returns how many.
 */
function cancel_pending_requests(int $itemId, string $itemName, string $reason): int
{
    $pdo = db();
    $stmt = $pdo->prepare(
        "SELECT r.request_id, s.user_id
         FROM borrow_request r
         JOIN student s ON s.student_id = r.student_id
         WHERE r.item_id = ? AND r.status = 'Pending'"
    );
    $stmt->execute([$itemId]);
    $pendingRequests = $stmt->fetchAll();

    $cancel = $pdo->prepare("UPDATE borrow_request SET status = 'Cancelled', admin_note = ? WHERE request_id = ?");
    foreach ($pendingRequests as $request) {
        $cancel->execute([$reason, $request['request_id']]);
        notify((int) $request['user_id'], 'Request', 'Your borrow request for "' . $itemName . '" was cancelled: ' . $reason);
    }

    return count($pendingRequests);
}


// =====================================================================
// 10. Icons and the error page
// =====================================================================

/** Small inline SVG icon (outline style), e.g. icon('search'). */
function icon(string $name): string
{
    $paths = [
        'dashboard'   => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'box'         => '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>',
        'inbox'       => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5.1L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.8 4H7.2a2 2 0 0 0-1.7 1.1z"/>',
        'swap'        => '<path d="M17 2l4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15"/><path d="M7 22l-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
        'clock'       => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>',
        'alert'       => '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'logout'      => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>',
        'external'    => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14L21 3"/>',
        'search'      => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
        'plus'        => '<path d="M12 5v14M5 12h14"/>',
        'menu'        => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'check'       => '<path d="M20 6L9 17l-5-5"/>',
        'x'           => '<path d="M18 6L6 18M6 6l12 12"/>',
        'edit'        => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/>',
        'archive'     => '<rect x="2" y="4" width="20" height="5" rx="1"/><path d="M4 9v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9"/><path d="M10 13h4"/>',
        'trash'       => '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/>',
        'eye'         => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'cash'        => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
        'users'       => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>',
        'calendar'    => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'tag'         => '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><path d="M7 7h.01"/>',
        'shield'      => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'key'         => '<circle cx="7.5" cy="15.5" r="5.5"/><path d="M21 2l-9.6 9.6"/><path d="M15.5 7.5l3 3L22 7l-3-3"/>',
        'copy'        => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'arrow-right' => '<path d="M5 12h14"/><path d="M12 5l7 7-7 7"/>',
        'arrow-left'  => '<path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/>',
        'upload'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5"/><path d="M12 3v12"/>',
        'star'        => '<path d="M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8-6.2-3.2-6.2 3.2L7 14.2 2 9.3l6.9-1z"/>',
        'bookmark'    => '<path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>',
        'info'        => '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
    ];

    return '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/**
 * Last-resort error page for unexpected errors (set in bootstrap.php).
 * Details are written to the PHP error log, and shown only in debug mode.
 */
function show_error_page(Throwable $error): void
{
    error_log('[BorrowBuddy] ' . $error);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $error . PHP_EOL);
        exit(1);
    }

    $text = $error->getMessage();
    $hint = 'Something went wrong while processing your request. Please go back and try again.';
    if ($error instanceof PDOException) {
        if (strpos($text, '[2002]') !== false || strpos($text, 'refused') !== false) {
            $hint = 'Cannot connect to MySQL. Start MySQL in the XAMPP Control Panel and reload this page.';
        } elseif (strpos($text, '[1049]') !== false || strpos($text, '1146') !== false) {
            $hint = 'The BorrowBuddy database is missing. Run setup.bat (or: php scripts/setup.php) and reload this page.';
        } elseif (strpos($text, '[1045]') !== false) {
            $hint = 'MySQL refused the username or password. Check the settings in config/config.php.';
        }
    }

    if (!headers_sent()) {
        http_response_code(500);
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Error | BorrowBuddy</title>'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
        . '<body style="font-family:Segoe UI,system-ui,sans-serif;background:#f6f8fb;color:#13233a;padding:40px 16px">'
        . '<div style="max-width:560px;margin:auto;background:#fff;border-radius:16px;padding:28px;box-shadow:0 6px 24px rgba(16,41,77,.1)">'
        . '<h1 style="margin-top:0;font-size:22px;color:#10294d">Something went wrong</h1>'
        . '<p style="line-height:1.6">' . e($hint) . '</p>'
        . (defined('APP_DEBUG') && APP_DEBUG ? '<pre style="white-space:pre-wrap;background:#fdeaea;padding:12px;border-radius:8px;font-size:13px">' . e($error) . '</pre>' : '')
        . '<p><a href="javascript:history.back()" style="color:#0d9488">&larr; Go back</a></p>'
        . '</div></body></html>';
    exit;
}

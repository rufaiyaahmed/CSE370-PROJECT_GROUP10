<?php
/**
 * BorrowBuddy - end-to-end smoke test (command line only).
 *
 * Uses the running website like a browser (cURL with cookies) and checks
 * the MySQL data after each step: public pages, lending, borrowing,
 * approvals, returns, fines, damage reports, tracking, security rules.
 *
 * IMPORTANT: the test adds and changes data. Afterwards, restore the
 * original demo data with:   php scripts/setup.php --reset
 *
 * Usage:
 *   1. Start MySQL and the website:   start.bat   (or php -S localhost:8000 -t public)
 *   2. Run:                           php tests/smoke_test.php [http://localhost:8000]
 *
 * If the administrator password is not "admin123", put it in the
 * environment variable BB_ADMIN_PASSWORD before running the test.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../config/database.php';
date_default_timezone_set(app_config()['app']['timezone'] ?? 'Asia/Dhaka');   // before connecting

const ITEM_UPLOADS     = __DIR__ . '/../public/uploads/items';
const EVIDENCE_UPLOADS = __DIR__ . '/../uploads/evidence';

$base = rtrim($argv[1] ?? 'http://localhost:8000', '/');
$adminPassword = (string) (getenv('BB_ADMIN_PASSWORD') ?: 'admin123');
$today = date('Y-m-d');
$day = fn(int $offset): string => date('Y-m-d', strtotime($today . sprintf(' %+d day', $offset)));   // $day(3) = in 3 days


// =====================================================================
// Small test helpers
// =====================================================================

/** A browser with its own cookies (= its own PHP session). */
final class Browser
{
    private CurlHandle $curl;
    public int $status = 0;
    public string $url = '';
    public string $type = '';
    public string $html = '';

    public function __construct(private string $base)
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,   // follow redirects (POST -> redirect -> GET)
            CURLOPT_COOKIEFILE     => '',     // keep cookies in memory
            CURLOPT_TIMEOUT        => 30,
        ]);
    }

    public function get(string $path): string
    {
        curl_setopt($this->curl, CURLOPT_HTTPGET, true);
        return $this->send($path);
    }

    /** POST with the CSRF token taken from $formPage (or from the last page). */
    public function post(string $path, array $fields, ?string $formPage = null): string
    {
        if (!array_key_exists('csrf_token', $fields)) {
            $html = $formPage !== null ? $this->get($formPage) : $this->html;
            $fields['csrf_token'] = preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : '';
        }
        curl_setopt($this->curl, CURLOPT_POSTFIELDS, $fields);   // multipart/form-data (files allowed)
        return $this->send($path);
    }

    private function send(string $path): string
    {
        curl_setopt($this->curl, CURLOPT_URL, $this->base . $path);
        $this->html   = (string) curl_exec($this->curl);
        $this->status = (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        $this->url    = (string) curl_getinfo($this->curl, CURLINFO_EFFECTIVE_URL);
        $this->type   = (string) curl_getinfo($this->curl, CURLINFO_CONTENT_TYPE);
        return $this->html;
    }
}

$passed = 0;
$failed = [];

function check(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed[] = $label;
        echo "  FAIL  $label\n";
    }
}

function section(string $title): void
{
    echo "\n== $title\n";
}

function value(string $sql, array $params = [])
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function row(string $sql, array $params = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch() ?: [];
}

function has(string $html, string $text): bool
{
    return strpos($html, $text) !== false;
}

function tracking_code(string $prefix, string $html): string
{
    return preg_match('/' . $prefix . '-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}/', $html, $m) ? $m[0] : '';
}

/** A real 1x1 PNG image and a fake "image" that is really PHP code. */
function test_files(): array
{
    $dir = sys_get_temp_dir();
    $png = $dir . '/bb_test_photo.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    $fake = $dir . '/bb_test_fake.jpg';
    file_put_contents($fake, '<?php echo "this must never run"; ?>');
    return [$png, $fake];
}

[$pngFile, $fakeFile] = test_files();
$photo = fn() => new CURLFile($pngFile, 'image/png', 'photo.png');

try {
    db()->query('SELECT 1');
} catch (Throwable $e) {
    exit("Cannot connect to MySQL: {$e->getMessage()}\n");
}
$probe = @file_get_contents($base . '/');
if ($probe === false) {
    exit("The website is not running at $base. Start it with start.bat first.\n");
}

echo "BorrowBuddy smoke test against $base (today is $today)\n";


// =====================================================================
// 1. Public pages (no login)
// =====================================================================
section('Public pages');
$guest = new Browser($base);

$guest->get('/');
check($guest->status === 200 && has($guest->html, 'BorrowBuddy'), 'Homepage loads');

$guest->get('/items.php');
check($guest->status === 200 && has($guest->html, 'Arduino Uno Starter Kit'), 'Browse page lists approved items');
check(!has($guest->html, 'Casio fx-82MS Calculator') && !has($guest->html, 'Lab Coat'), 'Pending and rejected listings are hidden');

$guest->get('/items.php?q=arduino');
check(has($guest->html, 'Arduino Uno Starter Kit') && !has($guest->html, 'Digital Multimeter'), 'Search by name works');

$guest->get('/items.php?category=Books');
check(has($guest->html, 'Python Crash Course') && !has($guest->html, 'Arduino Uno'), 'Category filter works');

$guest->get('/items.php?availability=Borrowed');
check(has($guest->html, 'Arduino Uno') && !has($guest->html, 'Casio fx-991EX'), 'Availability filter works');

$guest->get('/items.php?q=casio&ajax=1');
check(!has($guest->html, '<html') && has($guest->html, 'Casio fx-991EX'), 'Live search (AJAX) returns only the results');

$guest->get('/items.php?q=' . rawurlencode("' OR 1=1 -- "));
check($guest->status === 200 && !has($guest->html, 'Arduino Uno'), 'SQL injection text in search is treated as plain text');

$guest->get('/item_details.php?id=1');
check($guest->status === 200 && has($guest->html, 'Casio fx-991EX'), 'Item details page loads');
check(has($guest->html, 'Rahim U.') && !has($guest->html, 'Rahim Uddin') && !has($guest->html, '01711200101')
    && !has($guest->html, '@g.bracu.ac.bd'), 'Owner shown as "Rahim U." without contact details');

$guest->get('/item_details.php?id=11');
check($guest->status === 404, 'Pending item details are not public (404)');
$guest->get('/item_details.php?id=99999');
check($guest->status === 404, 'Unknown item gives 404');


// =====================================================================
// 2. Lend an item (Feature 1)
// =====================================================================
section('Lend an item');
$lender = new Browser($base);
$itemCount = (int) value('SELECT COUNT(*) FROM item');

$listing = [
    'full_name' => 'Test Lender', 'student_id' => '24101001', 'email' => 'test.lender@g.bracu.ac.bd', 'phone' => '01700000001',
    'item_name' => 'Smoke Test Calculator <b>fx</b>', 'category' => 'Calculators', 'item_condition' => 'Good',
    'max_borrow_days' => '5', 'description' => 'Calculator created by the automated smoke test.',
];

$lender->post('/lend_item.php', ['email' => 'not-an-email'] + $listing, '/lend_item.php');
check(has($lender->html, 'Enter a valid email address.') && (int) value('SELECT COUNT(*) FROM item') === $itemCount,
    'Invalid email is rejected and nothing is saved');

$lender->post('/lend_item.php', $listing + ['image' => new CURLFile($fakeFile, 'image/jpeg', 'photo.jpg')], '/lend_item.php');
check(has($lender->html, 'Only JPG, PNG, GIF or WEBP images are allowed.'), 'A PHP file disguised as .jpg is rejected');

$lender->post('/lend_item.php', $listing + ['image' => $photo()], '/lend_item.php');
$listingCode = tracking_code('LS', $lender->html);
$newItem = row('SELECT * FROM item WHERE tracking_code = ?', [$listingCode]);
check($listingCode !== '' && has($lender->url, 'submitted=1'), "Listing submitted, reference $listingCode shown");
check(($newItem['approval_status'] ?? '') === 'Pending' && ($newItem['owner_student_id'] ?? '') === '24101001', 'Listing saved as Pending with the student as owner');
check(!empty($newItem['image_path']) && is_file(ITEM_UPLOADS . '/' . $newItem['image_path'])
    && preg_match('/^item_[a-f0-9]{32}\.png$/', $newItem['image_path']), 'Photo saved with a random .png name');
check((int) value('SELECT COUNT(*) FROM student WHERE student_id = ?', ['24101001']) === 1, 'New student stored (USER + STUDENT rows)');
$newItemId = (int) ($newItem['item_id'] ?? 0);

$guest->get('/items.php');
check(!has($guest->html, 'Smoke Test Calculator'), 'The new listing is not public before approval');

$lender->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => strtolower($listingCode)], '/track_request.php');
check(has($lender->html, 'Pending') && !has($lender->url, 'LS-'), 'Listing can be tracked (reference not in the address bar)');
check(has($lender->html, 'Smoke Test Calculator &lt;b&gt;fx&lt;/b&gt;'), 'HTML in user input is escaped (no XSS)');

$guest->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => 'BR-AAAA-BBBB-CCCC'], '/track_request.php');
check(has($guest->html, 'No record was found'), 'Unknown tracking reference is refused');


// =====================================================================
// 3. Admin login, logout and protected pages
// =====================================================================
section('Admin authentication');
$admin = new Browser($base);

foreach (['dashboard', 'items', 'item_form', 'requests', 'transactions', 'fines', 'damage_reports', 'damage_form', 'password'] as $page) {
    $admin->get("/admin/$page.php");
    check(has($admin->url, '/admin/login.php'), "Not logged in: admin/$page.php redirects to login");
}

$admin->post('/admin/login.php', ['username' => 'admin', 'password' => 'wrong-password'], '/admin/login.php');
check(has($admin->html, 'Incorrect User ID or password.'), 'Wrong password is refused');

$admin->post('/admin/login.php', ['username' => 'admin', 'password' => $adminPassword], '/admin/login.php');
check(has($admin->url, '/admin/dashboard.php') && has($admin->html, 'Total items'), 'Login with the admin password opens the dashboard');
check(has($admin->html, 'You are using the demo password') === ($adminPassword === 'admin123'),
    'Dashboard warns only while the public demo password admin123 is in use');

$outstanding = (float) value("SELECT COALESCE(SUM(fine_amount), 0) FROM transaction_details WHERE status = 'Active' OR fine_payment_status = 'Unpaid'");
check(has($admin->html, number_format($outstanding, 2)), 'Dashboard shows outstanding fines from MySQL (BDT ' . number_format($outstanding, 2) . ')');


// =====================================================================
// 4. Admin item management (Feature 1)
// =====================================================================
section('Admin: items');
$admin->post('/admin/items.php?status=Pending', ['action' => 'approve', 'item_id' => $newItemId], '/admin/items.php?status=Pending');
check(value('SELECT approval_status FROM item WHERE item_id = ?', [$newItemId]) === 'Approved', 'Listing approved');
$guest->get('/items.php');
check(has($guest->html, 'Smoke Test Calculator'), 'Approved listing appears on the browse page');

$admin->post('/admin/items.php', ['action' => 'reject', 'item_id' => 12, 'admin_note' => 'Smoke test rejection'], '/admin/items.php');
$item12 = row('SELECT approval_status, admin_note FROM item WHERE item_id = 12');
check($item12 === ['approval_status' => 'Rejected', 'admin_note' => 'Smoke test rejection'], 'Listing rejected with a reason');

$admin->post('/admin/items.php', ['action' => 'approve', 'item_id' => 11, 'csrf_token' => 'forged']);
check(value('SELECT approval_status FROM item WHERE item_id = 11') === 'Pending' && has($admin->html, 'could not be verified'),
    'Action without a valid CSRF token is blocked');

$inventory = [
    'item_name' => 'Smoke Test Inventory Item', 'category' => 'Other', 'item_condition' => 'Good', 'max_borrow_days' => '5',
    'description' => 'Inventory item created by the smoke test.', 'owner_student_id' => '',
    'approval_status' => 'Approved', 'availability_status' => 'Available', 'admin_note' => '',
];
$admin->post('/admin/item_form.php', $inventory, '/admin/item_form.php');
$inventoryId = (int) value("SELECT item_id FROM item WHERE item_name = 'Smoke Test Inventory Item'");
check($inventoryId > 0 && value('SELECT owner_student_id FROM item WHERE item_id = ?', [$inventoryId]) === null,
    'Admin added an inventory item (no student owner)');

$admin->post("/admin/item_form.php?id=$inventoryId", ['max_borrow_days' => '9'] + $inventory, "/admin/item_form.php?id=$inventoryId");
check((int) value('SELECT max_borrow_days FROM item WHERE item_id = ?', [$inventoryId]) === 9, 'Admin edited the item');

$admin->post('/admin/item_form.php', ['max_borrow_days' => '45'] + $inventory, '/admin/item_form.php');
check(has($admin->html, 'Choose between 1 and 30 days.'), 'Item form validates the maximum borrowing days');

$admin->post('/admin/items.php', ['action' => 'archive', 'item_id' => $inventoryId], '/admin/items.php');
$guest->get('/items.php');
check((int) value('SELECT is_archived FROM item WHERE item_id = ?', [$inventoryId]) === 1 && !has($guest->html, 'Smoke Test Inventory'),
    'Archived item is hidden from the website');
$admin->post('/admin/items.php?status=archived', ['action' => 'restore', 'item_id' => $inventoryId], '/admin/items.php?status=archived');
check((int) value('SELECT is_archived FROM item WHERE item_id = ?', [$inventoryId]) === 0, 'Archived item restored');
$admin->post('/admin/items.php', ['action' => 'delete', 'item_id' => $inventoryId], '/admin/items.php');
check((int) value('SELECT COUNT(*) FROM item WHERE item_id = ?', [$inventoryId]) === 0, 'Item without history deleted');
$admin->post('/admin/items.php', ['action' => 'delete', 'item_id' => 1], '/admin/items.php');
check((int) value('SELECT COUNT(*) FROM item WHERE item_id = 1') === 1 && has($admin->html, 'has borrowing history'),
    'Item with borrowing history cannot be deleted');


// =====================================================================
// 5. Borrow requests (Feature 2)
// =====================================================================
section('Borrow requests');
$studentB = new Browser($base);
$studentC = new Browser($base);
$borrowB = [
    'full_name' => 'Test Borrower', 'student_id' => '24101002', 'email' => 'test.borrower@g.bracu.ac.bd', 'phone' => '01700000002',
    'item_id' => (string) $newItemId, 'borrow_date' => $today, 'return_date' => $day(3), 'purpose' => 'Smoke test',
];

$studentB->get('/borrow_item.php');
check(has($studentB->html, 'value="' . $newItemId . '"'), 'The approved item can be chosen on the borrow form');

$studentB->post('/borrow_item.php', ['borrow_date' => $day(-1)] + $borrowB, '/borrow_item.php');
check(has($studentB->html, 'The borrowing date cannot be in the past.'), 'Borrowing date in the past is refused');
$studentB->post('/borrow_item.php', ['return_date' => $day(6)] + $borrowB, '/borrow_item.php');
check(has($studentB->html, 'This item can be borrowed for at most 5 days.'), 'Longer than the maximum duration is refused');
$studentB->post('/borrow_item.php', ['return_date' => $today] + $borrowB, '/borrow_item.php');
check(has($studentB->html, 'The return date must be after the borrowing date.'), 'Return date must be after the borrowing date');
$studentB->post('/borrow_item.php', ['student_id' => '24101001', 'email' => 'test.lender@g.bracu.ac.bd'] + $borrowB, '/borrow_item.php');
check(has($studentB->html, 'You cannot borrow an item that you listed yourself.'), 'Owner cannot borrow their own item');
$studentB->post('/borrow_item.php', ['student_id' => '21101001'] + $borrowB, '/borrow_item.php');
check(has($studentB->html, 'already registered with a different email'), "Another student's ID cannot be used with a different email");

$requestCount = (int) value('SELECT COUNT(*) FROM borrow_request');
$studentB->post('/borrow_item.php', $borrowB, '/borrow_item.php');
$codeB = tracking_code('BR', $studentB->html);
$requestB = row('SELECT * FROM borrow_request WHERE tracking_code = ?', [$codeB]);
check($codeB !== '' && ($requestB['status'] ?? '') === 'Pending', "Borrow request submitted, reference $codeB");
check((int) value('SELECT COUNT(*) FROM borrow_request') === $requestCount + 1, 'Exactly one request row was added');

$studentB->post('/borrow_item.php', $borrowB, '/borrow_item.php');
check(has($studentB->html, 'You already have a pending request for this item.'), 'Duplicate pending request is refused');

$studentC->post('/borrow_item.php', [
    'full_name' => 'Second Borrower', 'student_id' => '24101003', 'email' => 'second.borrower@g.bracu.ac.bd', 'phone' => '01700000003',
    'item_id' => (string) $newItemId, 'borrow_date' => $day(1), 'return_date' => $day(4), 'purpose' => '',
], '/borrow_item.php');
$codeC = tracking_code('BR', $studentC->html);
$requestC = row('SELECT * FROM borrow_request WHERE tracking_code = ?', [$codeC]);
check($codeC !== '' && ($requestC['status'] ?? '') === 'Pending', "Second student's request submitted, reference $codeC");

$studentB->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => $codeB], '/track_request.php');
check(has($studentB->html, 'Pending') && has($studentB->html, 'Smoke Test Calculator'), 'Student B can track the request');
$studentC->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => $codeC], '/track_request.php');


// =====================================================================
// 6. Approving and rejecting requests (one MySQL transaction)
// =====================================================================
section('Admin: approve / reject requests');
$admin->post('/admin/requests.php?status=Pending', ['action' => 'approve', 'request_id' => $requestB['request_id']], '/admin/requests.php?status=Pending');
$transactionB = row('SELECT * FROM `transaction` WHERE request_id = ?', [$requestB['request_id']]);
check(value('SELECT status FROM borrow_request WHERE request_id = ?', [$requestB['request_id']]) === 'Approved', 'Request approved');
check(($transactionB['status'] ?? '') === 'Active' && $transactionB['borrow_date'] === $today && $transactionB['expected_return_date'] === $day(3),
    'Approval created an Active transaction (today -> ' . $day(3) . ')');
check(value('SELECT availability_status FROM item WHERE item_id = ?', [$newItemId]) === 'Borrowed', 'Item is now Borrowed');
check((float) $transactionB['daily_fine_rate'] === 10.0, 'Daily fine rate is BDT 10');

$admin->post('/admin/requests.php', ['action' => 'approve', 'request_id' => $requestC['request_id']], '/admin/requests.php');
check(has($admin->html, 'is borrowed by someone else') && value('SELECT status FROM borrow_request WHERE request_id = ?', [$requestC['request_id']]) === 'Pending',
    'A second request for a borrowed item cannot be approved');
check((int) value("SELECT COUNT(*) FROM `transaction` WHERE item_id = ? AND status = 'Active'", [$newItemId]) === 1, 'Still only one active transaction for the item');

$admin->post('/admin/requests.php', ['action' => 'reject', 'request_id' => $requestC['request_id'], 'admin_note' => 'Item already borrowed'], '/admin/requests.php');
check(value('SELECT status FROM borrow_request WHERE request_id = ?', [$requestC['request_id']]) === 'Rejected', 'Request rejected');
$studentC->get('/track_request.php');
check(has($studentC->html, 'Rejected') && has($studentC->html, 'Item already borrowed'), 'Student sees the rejection and its reason');

$studentB->get('/borrow_item.php');
check(!has($studentB->html, 'value="' . $newItemId . '"'), 'Borrowed item is no longer offered on the borrow form');
$studentB->post('/borrow_item.php', ['student_id' => '24101009', 'email' => 'someone.else@g.bracu.ac.bd'] + $borrowB, '/borrow_item.php');
check(has($studentB->html, 'Please choose an item that is available right now.'), 'Request for a borrowed item is refused');

$studentD = new Browser($base);
$studentD->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => 'BR-F7TS-2KXW-9PJL'], '/track_request.php');
$studentD->post('/track_request.php', ['action' => 'cancel']);
check(value("SELECT status FROM borrow_request WHERE tracking_code = 'BR-F7TS-2KXW-9PJL'") === 'Cancelled', 'Student cancelled their own pending request');

$studentD->get('/item_details.php?id=' . $newItemId);
check(has($studentD->html, 'Borrowed'), 'Item details show the item as Borrowed');


// =====================================================================
// 7. Returns and overdue fines (Feature 3)
// =====================================================================
section('Transactions, returns and fines');
$transactionId = (int) $transactionB['transaction_id'];

$admin->post('/admin/transactions.php', ['action' => 'return', 'transaction_id' => $transactionId, 'return_date' => $day(-1)], '/admin/transactions.php');
check(has($admin->html, 'The return date must be between the borrowing date'), 'Return date before the borrowing date is refused');

$lateDays = (int) value('SELECT DATEDIFF(CURDATE(), expected_return_date) FROM `transaction` WHERE transaction_id = 3');
$admin->post('/admin/transactions.php?view=overdue', ['action' => 'return', 'transaction_id' => 3, 'return_date' => $today], '/admin/transactions.php?view=overdue');
$t3 = row('SELECT * FROM transaction_details WHERE transaction_id = 3');
check($t3['status'] === 'Returned' && $t3['actual_return_date'] === $today, 'Overdue transaction #3 returned today');
check((int) $t3['overdue_days'] === $lateDays && (float) $t3['fine_amount'] === $lateDays * 10.0,
    "Fine calculated: $lateDays days x BDT 10 = BDT " . number_format($lateDays * 10, 2));
check($t3['fine_payment_status'] === 'Unpaid', 'Final fine recorded as Unpaid');
check(value('SELECT availability_status FROM item WHERE item_id = 2') === 'Available', 'Returned item is Available again');

$admin->post('/admin/transactions.php', ['action' => 'return', 'transaction_id' => $transactionId, 'return_date' => $today, 'damaged' => '1'], '/admin/transactions.php');
check(has($admin->url, 'damage_form.php?transaction_id=' . $transactionId), 'Damaged return leads to the damage report form');
check(value('SELECT availability_status FROM item WHERE item_id = ?', [$newItemId]) === 'Unavailable', 'Damaged item marked Unavailable');
check((int) value('SELECT COUNT(*) FROM overdue_fine WHERE transaction_id = ?', [$transactionId]) === 0, 'No fine for an on-time return');

$admin->get('/admin/fines.php');
check(has($admin->html, 'BDT ' . number_format($lateDays * 10, 2)), 'Fines page lists the new fine');

$fineId = (int) $t3['fine_id'];
$admin->post('/admin/fines.php', ['action' => 'mark_paid', 'fine_id' => $fineId], '/admin/fines.php');
check(row('SELECT payment_status, paid_date FROM overdue_fine WHERE fine_id = ?', [$fineId]) === ['payment_status' => 'Paid', 'paid_date' => $today],
    'Fine marked as paid today');
$admin->post('/admin/fines.php?view=paid', ['action' => 'mark_unpaid', 'fine_id' => $fineId], '/admin/fines.php?view=paid');
check(row('SELECT payment_status, paid_date FROM overdue_fine WHERE fine_id = ?', [$fineId]) === ['payment_status' => 'Unpaid', 'paid_date' => null],
    'Payment can be undone');
$admin->post('/admin/fines.php', ['action' => 'mark_paid', 'fine_id' => $fineId], '/admin/fines.php');

$studentT3 = new Browser($base);
$studentT3->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => 'BR-T9WB-5JHS-6MQE'], '/track_request.php');
check(has($studentT3->html, 'BDT ' . number_format($lateDays * 10, 2)) && has($studentT3->html, 'Paid'), 'Student sees the fine and its payment status');

$studentOverdue = new Browser($base);
$studentOverdue->post('/track_request.php', ['action' => 'lookup', 'tracking_code' => 'BR-K8QF-4YTM-5BWC'], '/track_request.php');
$accruing = (float) value('SELECT fine_amount FROM transaction_details WHERE transaction_id = 5');
check(has($studentOverdue->html, 'BDT ' . number_format($accruing, 2)) && has($studentOverdue->html, 'Accruing'), 'Active overdue loan shows a growing (accruing) fine');


// =====================================================================
// 8. Damage reports (Feature 4)
// =====================================================================
section('Damage reports');
$damage = [
    'transaction_id' => (string) $transactionId, 'description' => 'Smoke test: cracked display.', 'borrower_response' => '',
    'compensation_amount' => '250', 'payment_status' => 'Unpaid', 'report_status' => 'Open', 'final_resolution' => '',
];
$admin->post('/admin/damage_form.php', $damage + ['evidence' => $photo()], '/admin/damage_form.php?transaction_id=' . $transactionId);
$report = row('SELECT * FROM damage_report WHERE transaction_id = ?', [$transactionId]);
$reportId = (int) ($report['report_id'] ?? 0);
check($reportId > 0 && $report['compensation_amount'] === '250.00' && $report['payment_status'] === 'Unpaid' && (int) $report['admin_id'] === 1,
    'Damage report created with compensation BDT 250.00');
check(!empty($report['evidence_image']) && is_file(EVIDENCE_UPLOADS . '/' . $report['evidence_image'])
    && !is_file(ITEM_UPLOADS . '/' . $report['evidence_image']), 'Evidence stored privately outside the public folder');

$admin->get("/evidence.php?report=$reportId");
check($admin->status === 200 && $admin->type === 'image/png', 'Admin can view the evidence photo');
$guest->get("/evidence.php?report=$reportId");
check($guest->status === 404, 'Visitor without the reference cannot view the evidence');
$studentB->get("/evidence.php?report=$reportId");
check($studentB->status === 200, 'Borrower with the right reference can view the evidence');
$studentC->get("/evidence.php?report=$reportId");
check($studentC->status === 404, 'Another student cannot view the evidence');

$studentB->get('/damage_response.php');
check(has($studentB->html, 'Smoke test: cracked display.'), 'Borrower sees the damage report');
$studentB->post('/damage_response.php', ['action' => 'respond', 'borrower_response' => 'It was already cracked when I got it.']);
$report = row('SELECT * FROM damage_report WHERE report_id = ?', [$reportId]);
check($report['borrower_response'] === 'It was already cracked when I got it.' && $report['report_status'] === 'Under Review',
    'Borrower response saved; report moved to Under Review');

$admin->post("/admin/damage_form.php?id=$reportId", ['report_status' => 'Resolved', 'borrower_response' => $report['borrower_response']] + $damage, "/admin/damage_form.php?id=$reportId");
check(has($admin->html, 'Write the final resolution') && value('SELECT report_status FROM damage_report WHERE report_id = ?', [$reportId]) === 'Under Review',
    'A report cannot be resolved without a final resolution');

$admin->post("/admin/damage_form.php?id=$reportId", [
    'report_status' => 'Resolved', 'payment_status' => 'Paid', 'borrower_response' => $report['borrower_response'],
    'final_resolution' => 'Borrower paid half of the repair cost.',
] + $damage, "/admin/damage_form.php?id=$reportId");
$report = row('SELECT * FROM damage_report WHERE report_id = ?', [$reportId]);
check($report['report_status'] === 'Resolved' && $report['payment_status'] === 'Paid', 'Report resolved and compensation marked paid');

$studentB->post('/damage_response.php', ['action' => 'respond', 'borrower_response' => 'One more reply.'], '/damage_response.php');
check(has($studentB->html, 'already resolved'), 'A resolved report cannot be changed by the borrower');

$admin->post('/admin/damage_reports.php', ['action' => 'mark_paid', 'report_id' => 1], '/admin/damage_reports.php');
check(value('SELECT payment_status FROM damage_report WHERE report_id = 1') === 'Paid', 'Compensation of report #1 marked as paid');

$seed3 = row('SELECT * FROM damage_report WHERE report_id = 3');
$admin->post('/admin/damage_form.php?id=3', [
    'description' => $seed3['description'], 'borrower_response' => (string) $seed3['borrower_response'], 'compensation_amount' => '0',
    'payment_status' => 'Paid', 'report_status' => 'Under Review', 'final_resolution' => '',
], '/admin/damage_form.php?id=3');
check(value('SELECT payment_status FROM damage_report WHERE report_id = 3') === 'Not Applicable', 'No compensation always means "Not Applicable"');

$admin->get('/admin/damage_form.php?transaction_id=' . $transactionId);
check(has($admin->url, "damage_form.php?id=$reportId"), 'Only one damage report per transaction');


// =====================================================================
// 9. Changing the administrator password
// =====================================================================
section('Admin password');
$adminHash = fn(): string => (string) value("SELECT password_hash FROM admin WHERE username = 'admin'");
$newPassword = 'Smoke-Test-Password-2026';

$admin->post('/admin/password.php', ['current_password' => 'not-my-password', 'new_password' => $newPassword, 'confirm_password' => $newPassword], '/admin/password.php');
check(has($admin->html, 'Your current password is not correct.') && password_verify($adminPassword, $adminHash()), 'A wrong current password is refused');
$admin->post('/admin/password.php', ['current_password' => $adminPassword, 'new_password' => 'short', 'confirm_password' => 'short'], '/admin/password.php');
check(has($admin->html, 'Use 8 to 72 characters.'), 'A too-short new password is refused');
$admin->post('/admin/password.php', ['current_password' => $adminPassword, 'new_password' => $newPassword, 'confirm_password' => 'Something-Else-2026'], '/admin/password.php');
check(has($admin->html, 'The two new passwords do not match.'), 'Both new passwords must match');

$admin->post('/admin/password.php', ['current_password' => $adminPassword, 'new_password' => $newPassword, 'confirm_password' => $newPassword], '/admin/password.php');
check(has($admin->html, 'Your password was changed.') && password_verify($newPassword, $adminHash()) && !has($admin->html, 'You are using the demo password'),
    'Password changed: stored as a new hash, demo warning gone');
$other = new Browser($base);
$other->post('/admin/login.php', ['username' => 'admin', 'password' => $adminPassword], '/admin/login.php');
check(!has($other->url, 'dashboard.php'), 'The old password no longer works');
$other->post('/admin/login.php', ['username' => 'admin', 'password' => $newPassword], '/admin/login.php');
check(has($other->url, '/admin/dashboard.php'), 'The new password works');

// Put the original password back for the rest of the test
$admin->post('/admin/password.php', ['current_password' => $newPassword, 'new_password' => $adminPassword, 'confirm_password' => $adminPassword], '/admin/password.php');
check(password_verify($adminPassword, $adminHash()), 'Original password restored');


// =====================================================================
// 10. Logout and login protection
// =====================================================================
section('Logout and login lockout');
$admin->get('/admin/logout.php');
check(has($admin->url, '/admin/dashboard.php'), 'Logout needs a POST form (a plain link does nothing)');
$admin->post('/admin/logout.php', [], '/admin/dashboard.php');
check(has($admin->url, '/admin/login.php') && has($admin->html, 'You have been logged out.'), 'Admin logged out');
$admin->get('/admin/requests.php');
check(has($admin->url, '/admin/login.php'), 'Admin pages are locked again after logout');

$attacker = new Browser($base);
for ($i = 0; $i < 5; $i++) {
    $attacker->post('/admin/login.php', ['username' => 'admin', 'password' => "guess$i"], '/admin/login.php');
}
check(has($attacker->html, 'Too many failed attempts'), 'Login is blocked after 5 wrong passwords');
$attacker->post('/admin/login.php', ['username' => 'admin', 'password' => $adminPassword], '/admin/login.php');
check(!has($attacker->url, 'dashboard.php'), 'Even the right password waits until the block ends');


// =====================================================================
// 11. Data consistency
// =====================================================================
section('Data consistency');
check((int) value("SELECT COUNT(*) FROM (SELECT item_id FROM `transaction` WHERE status = 'Active' GROUP BY item_id HAVING COUNT(*) > 1) x") === 0,
    'No item has two active transactions');
check((int) value("SELECT COUNT(*) FROM item i WHERE availability_status = 'Borrowed'
                   AND NOT EXISTS (SELECT 1 FROM `transaction` t WHERE t.item_id = i.item_id AND t.status = 'Active')") === 0,
    'Every Borrowed item has an active transaction');
check((int) value("SELECT COUNT(*) FROM `transaction` t JOIN item i ON i.item_id = t.item_id
                   WHERE t.status = 'Active' AND i.availability_status <> 'Borrowed'") === 0,
    'Every active transaction belongs to a Borrowed item');
check((int) value("SELECT COUNT(*) FROM transaction_details WHERE status = 'Returned' AND overdue_days > 0 AND fine_id IS NULL") === 0,
    'Every late return has a fine record');


// =====================================================================
@unlink($pngFile);
@unlink($fakeFile);

$total = $passed + count($failed);
echo "\n" . str_repeat('=', 60) . "\n";
echo "Result: $passed of $total checks passed.\n";
if ($failed) {
    echo "Failed:\n - " . implode("\n - ", $failed) . "\n";
}
echo "Restore the demo data with:  php scripts/setup.php --reset\n";
exit($failed ? 1 : 0);

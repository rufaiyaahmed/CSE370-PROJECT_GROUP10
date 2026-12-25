<?php
/**
 * Shows a damage report's photo evidence.
 *
 * Evidence photos are PRIVATE: they are stored in uploads/evidence, outside
 * the public folder, so the web server can never send them directly. This
 * script sends a photo only to:
 *   - a logged-in administrator, or
 *   - the borrower whose verified tracking reference owns the report.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$reportId = (int) ($_GET['report'] ?? 0);

$stmt = db()->prepare(
    'SELECT d.evidence_image, r.tracking_code
     FROM damage_report d
     JOIN `transaction` t   ON t.transaction_id = d.transaction_id
     JOIN borrow_request r  ON r.request_id = t.request_id
     WHERE d.report_id = ?'
);
$stmt->execute([$reportId]);
$report = $stmt->fetch();

$allowed = $report && $report['evidence_image']
    && (is_admin_logged_in() || remembered_tracking_code() === $report['tracking_code']);

$path = $allowed ? EVIDENCE_UPLOAD_DIR . '/' . basename($report['evidence_image']) : '';

if (!$allowed || !is_file($path)) {
    http_response_code(404);
    exit('Image not found.');
}

// Send the file with the correct image type, never as HTML or PHP
$mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
    http_response_code(404);
    exit('Image not found.');
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('Content-Disposition: inline; filename="damage-report-' . $reportId . '"');
readfile($path);

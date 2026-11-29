<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/helpers/rotman_review.php';

$rows = $conn->query(
    "SELECT id FROM rotman_applications
     WHERE status = 'approved' AND emailed_at IS NULL
       AND (email_attempted_at IS NULL OR email_attempted_at < NOW() - INTERVAL 15 MINUTE)
     ORDER BY email_attempted_at, id LIMIT 10"
)->fetch_all(MYSQLI_ASSOC);

foreach ($rows as $row) {
    $id = (int) $row['id'];
    try {
        rotman_review_application($conn, $id, 0, 'retry', 'rotman_send_approved_application');
    } catch (Throwable $error) {
        error_log('Rotman approval email retry failed for application ' . $id . ' (' . $error->getCode() . ')');
    }
}

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/helpers/edu_mandate_review.php';
require_once dirname(__DIR__) . '/helpers/edu_mandate_uploads.php';

try {
    edu_mandate_remove_pending_uploads($conn);
} catch (Throwable $error) {
    error_log('EDU Mandate upload cleanup failed (' . $error->getCode() . ')');
}

$receipts = $conn->query(
    'SELECT id FROM edu_mandate_applications
     WHERE receipt_queued_at IS NOT NULL AND receipt_sent_at IS NULL
       AND (receipt_attempted_at IS NULL OR receipt_attempted_at < NOW() - INTERVAL 10 MINUTE)
     ORDER BY receipt_attempted_at, id LIMIT 10'
)->fetch_all(MYSQLI_ASSOC);
foreach ($receipts as $row) {
    try {
        edu_mandate_send_receipt($conn, (int) $row['id']);
    } catch (Throwable $error) {
        error_log('EDU Mandate receipt retry failed for application ' . $row['id'] . ' (' . $error->getCode() . ')');
    }
}

require_once dirname(__DIR__) . '/helpers/scholarship_review.php';
foreach (['italy', 'china'] as $country) {
    $program = scholarship_program($country);
    $table = $program['tables'] . '_applications';
    try {
        $scholarshipReceipts = $conn->query(
            "SELECT id FROM {$table}
             WHERE receipt_sent_at IS NULL
               AND (receipt_attempted_at IS NULL OR receipt_attempted_at < NOW() - INTERVAL 10 MINUTE)
             ORDER BY receipt_attempted_at, id LIMIT 10"
        )->fetch_all(MYSQLI_ASSOC);
        foreach ($scholarshipReceipts as $row) {
            try {
                scholarship_send_receipt($program, $conn, (int) $row['id']);
            } catch (Throwable $error) {
                error_log($program['name'] . ' receipt retry failed for application ' . $row['id'] . ' (' . $error->getCode() . ')');
            }
        }
    } catch (Throwable $error) {
        error_log($program['name'] . ' receipt queue lookup failed (' . $error->getCode() . ')');
    }

    try {
        $scholarshipApprovals = $conn->query(
            "SELECT id FROM {$table}
             WHERE status = 'approved' AND emailed_at IS NULL AND approval_recipients IS NOT NULL
               AND (email_attempted_at IS NULL OR email_attempted_at < NOW() - INTERVAL 10 MINUTE)
             ORDER BY email_attempted_at, id LIMIT 10"
        )->fetch_all(MYSQLI_ASSOC);
        foreach ($scholarshipApprovals as $row) {
            try {
                scholarship_review($program, $conn, (int) $row['id'], 0, 'retry');
            } catch (Throwable $error) {
                error_log($program['name'] . ' approval retry failed for application ' . $row['id'] . ' (' . $error->getCode() . ')');
            }
        }
    } catch (Throwable $error) {
        error_log($program['name'] . ' approval queue lookup failed (' . $error->getCode() . ')');
    }
}

$approvals = $conn->query(
    "SELECT id FROM edu_mandate_applications
     WHERE status = 'approved' AND emailed_at IS NULL
       AND (email_attempted_at IS NULL OR email_attempted_at < NOW() - INTERVAL 10 MINUTE)
     ORDER BY email_attempted_at, id LIMIT 10"
)->fetch_all(MYSQLI_ASSOC);
foreach ($approvals as $row) {
    try {
        edu_mandate_review($conn, (int) $row['id'], 0, 'retry');
    } catch (Throwable $error) {
        error_log('EDU Mandate approval retry failed for application ' . $row['id'] . ' (' . $error->getCode() . ')');
    }
}

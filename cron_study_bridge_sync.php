<?php
declare(strict_types=1);

/**
 * Twice-daily StudyBridge refresh: catalogue, students, applications and wallets. Reads only, never pays.
 *
 * cPanel: 0 4,16 * * * /usr/local/bin/php /home/USERNAME/public_html/cron_study_bridge_sync.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/study_bridge.php';

$failed = false;
foreach (array_keys(SB_CATALOG) as $kind) {
    try {
        $run = '';
        for ($page = 1; ; $page++) {
            $step = sb_sync_catalog_page($conn, $kind, $page, $run);
            $run = $step['run'];
            if ($step['done']) {
                break;
            }
            usleep(700_000); // stays under 120 calls per minute
        }
        echo $kind, ': ', $step['saved'], " saved\n";
    } catch (Throwable $error) {
        $failed = true;
        fwrite(STDERR, $kind . ': ' . $error->getMessage() . "\n");
    }
}
foreach (sb_sync_tracking($conn) as $part => $message) {
    $failed = true;
    fwrite(STDERR, $part . ': ' . $message . "\n");
}
try {
    $queue = sb_flush_student_queue($conn);
    echo 'students waiting sent: ', $queue['sent'], "\n";
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, 'waiting students: ' . $error->getMessage() . "\n");
}
exit($failed ? 1 : 0);

<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/datetime_utc.php';

$viewer = pcvc_application_report_viewer($conn);
$id = filter_var($_GET['application'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
session_write_close();
if (!$id || $viewer['id'] < 1 || !pcvc_viewer_can_see_application($conn, $id, $viewer)) {
    http_response_code(404);
    exit('Application not found.');
}

$application = $conn->execute_query(
    'SELECT first_name, last_name, application_id FROM student_applications WHERE id = ? LIMIT 1', [$id]
)->fetch_assoc();
if (!$application) {
    http_response_code(404);
    exit('Application not found.');
}

$student = trim($application['first_name'] . ' ' . $application['last_name']) ?: 'Applicant';
$reference = trim((string) $application['application_id']) ?: 'MIS #' . $id;
$limit = 25;
$page = filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$rows = $conn->execute_query(
    'SELECT staff_name, student_name, requested_at, document_labels, whatsapp_recipient, email_recipient,
        whatsapp_status, email_status, legacy_watcher_id,
        requested_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE AS result_overdue
     FROM missing_document_notifications WHERE application_id = ?
     ORDER BY requested_at DESC, id DESC LIMIT ? OFFSET ?',
    [$id, $limit + 1, ($page - 1) * $limit]
)->fetch_all(MYSQLI_ASSOC);
$hasNext = count($rows) > $limit;
if ($hasNext) {
    array_pop($rows);
}
$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$link = static fn(int $number): string => '?application=' . $id . '&page=' . $number;
$displayZone = new DateTimeZone('Africa/Nairobi');
$channels = ['whatsapp' => 'WhatsApp', 'email' => 'Email'];
$labels = ['sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped', 'pending' => 'Sending', 'unknown' => 'Result unconfirmed'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Missing-document notification history</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #edf3ee; color: #172c25; font: 1rem/1.5 system-ui, sans-serif; }
        main { width: min(56rem, calc(100% - 2rem)); margin: 2rem auto; }
        header, article, .empty { padding: 1.25rem; border: 1px solid #d1dfd5; border-radius: .85rem; background: #fff; }
        h1 { margin: .55rem 0 .25rem; font-size: clamp(1.45rem, 4vw, 2rem); }
        h2 { margin: 0; font-size: 1rem; }
        a { color: #155743; font-weight: 650; text-underline-offset: .2em; }
        p { margin: 0; }
        header p, .muted { color: #465f54; }
        article { margin-top: .85rem; }
        .record-heading, nav { display: flex; align-items: baseline; flex-wrap: wrap; justify-content: space-between; gap: .5rem; }
        .people { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; margin-block: .75rem; }
        dt { color: #465f54; font-size: .86rem; }
        dd { margin: .15rem 0 0; font-weight: 650; overflow-wrap: anywhere; }
        ul { margin: .35rem 0 .75rem; padding-left: 1.25rem; }
        .channels { display: flex; flex-wrap: wrap; gap: .45rem 1.25rem; font-size: .9rem; overflow-wrap: anywhere; }
        .status { display: inline-block; padding: .14rem .45rem; border-radius: .35rem; background: #edf2ee; font-weight: 650; }
        .sent { background: #def3e6; color: #15553e; }
        .failed, .skipped { background: #fff1d9; color: #81430b; }
        nav, .empty { margin-top: 1rem; }
        @media (max-width: 32rem) { main { margin-block: 1rem; } .people { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<main>
    <header>
        <a href="application-list.php?application=<?= $id ?>">Open student application</a>
        <h1>Notification history</h1>
        <p><?= $h($student) ?> · <?= $h($reference) ?></p>
    </header>
    <?php if ($rows === []): ?>
        <p class="empty"><?= $page > 1 ? 'No more notification records.' : 'No missing-document notifications are recorded for this application.' ?></p>
    <?php endif; ?>
    <?php foreach ($rows as $row):
        $utc = pcvc_mysql_utc_to_iso8601_z($row['requested_at']);
        $timestamp = new DateTimeImmutable($utc);
        $docs = json_decode($row['document_labels'], true);
    ?>
        <article>
            <div class="record-heading">
                <h2>Missing-document request</h2>
                <time datetime="<?= $h($utc) ?>"><?= $h($timestamp->setTimezone($displayZone)->format('M j, Y · g:i:s A T')) ?></time>
            </div>
            <dl class="people">
                <div><dt>Staff who sent the request</dt><dd><?= $h($row['staff_name']) ?></dd></div>
                <div><dt>Student</dt><dd><?= $h($row['student_name']) ?></dd></div>
            </dl>
            <h2>Documents requested</h2>
            <ul>
                <?php foreach (is_array($docs) ? $docs : [] as $doc): ?>
                    <?php if (is_string($doc)): ?><li><?= $h($doc) ?></li><?php endif; ?>
                <?php endforeach; ?>
            </ul>
            <?php if ($row['legacy_watcher_id'] !== null): ?>
                <p class="muted">Earlier record. The delivery channel and outcome were unavailable.</p>
            <?php else: ?>
                <div class="channels">
                    <?php foreach ($channels as $channel => $label):
                        $status = $row[$channel . '_status'];
                        if ($status === 'not_requested') {
                            continue;
                        }
                        if ($status === 'pending' && $row['result_overdue']) {
                            $status = 'unknown';
                        }
                        $recipient = (string) $row[$channel . '_recipient'];
                    ?>
                        <p><span class="status <?= $h($status) ?>"><?= $label ?> · <?= $h($labels[$status] ?? 'Result unconfirmed') ?></span>
                            <?php if ($recipient !== ''): ?> <?= $h($channel === 'whatsapp' && ctype_digit($recipient) ? '+' . $recipient : $recipient) ?><?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if ($page > 1 || $hasNext): ?>
        <nav aria-label="Notification history pages">
            <?php if ($page > 1): ?><a href="<?= $h($link($page - 1)) ?>">Newer requests</a><?php endif; ?>
            <?php if ($hasNext): ?><a href="<?= $h($link($page + 1)) ?>">Older requests</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
</body>
</html>

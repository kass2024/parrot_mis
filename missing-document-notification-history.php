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
require_once __DIR__ . '/helpers/missing_document_notification_history.php';

$viewer = pcvc_application_report_viewer($conn);
session_write_close();
if ($viewer['id'] < 1) {
    http_response_code(403);
    exit('Sign in to view notification history.');
}

$displayZone = new DateTimeZone('Africa/Nairobi');
$today = new DateTimeImmutable('today', $displayZone);
$periodError = '';
try {
    $period = pcvc_missing_doc_history_period($_GET, $today);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    $periodError = $error->getMessage();
    $period = pcvc_missing_doc_history_period(['period' => $_GET['period'] ?? 'today'], $today);
}

$mode = $period['query']['period'];
$limit = 25;
$page = filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$rows = [];
$total = 0;
$pages = 1;
if ($periodError === '') {
    [$visibility, $accessParams] = pcvc_application_viewer_condition($conn, $viewer);
    $from = "FROM missing_document_notifications n
        JOIN student_applications ON student_applications.id = n.application_id
        WHERE n.requested_at >= ? AND n.requested_at < ? AND ({$visibility})";
    $params = [...$period['bounds'], ...$accessParams];
    $total = (int) $conn->execute_query("SELECT COUNT(*) {$from}", $params)->fetch_column();
    $pages = max(1, (int) ceil($total / $limit));
    $page = min($page, $pages);
    if ($total > 0) {
        $rows = $conn->execute_query(
            "SELECT n.application_id, n.staff_name, n.student_name, n.requested_at, n.document_labels,
                n.whatsapp_recipient, n.email_recipient, n.whatsapp_status, n.email_status, n.legacy_watcher_id,
                n.requested_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE AS result_overdue
             {$from} ORDER BY n.requested_at DESC, n.id DESC LIMIT ? OFFSET ?",
            [...$params, $limit, ($page - 1) * $limit]
        )->fetch_all(MYSQLI_ASSOC);
    }
}
$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$link = static fn(int $number): string => '?' . http_build_query($period['query'] + ['page' => $number]);
$modes = ['today' => 'Today', 'range' => 'Date range', 'month' => 'Month'];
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
        .period-tabs { justify-content: start; margin: 1rem 0 .55rem; }
        .period-tabs a, .period-form button {
            padding: .45rem .75rem; border: 1px solid #bbcfc2; border-radius: .45rem; background: white; text-decoration: none;
        }
        .period-tabs a[aria-current], .period-form button { background: #185440; color: white; }
        .period-form { display: flex; flex-wrap: wrap; align-items: end; margin-block: .85rem; gap: .65rem; }
        .period-form label { display: grid; gap: .2rem; font-size: .9rem; font-weight: 650; }
        .period-form input { min-height: 2.55rem; padding: .4rem; border: 1px solid #96afa0; border-radius: .4rem; font: inherit; }
        .period-form button { min-height: 2.55rem; font: inherit; font-weight: 650; cursor: pointer; }
        .period-error { color: #982819; }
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
        <a href="application-list.php">Student Application Report</a>
        <h1>Notification history</h1>
        <nav class="period-tabs" aria-label="Notification period">
            <?php foreach ($modes as $value => $label): ?>
                <a href="?period=<?= $value ?>"<?= $mode === $value ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($mode !== 'today'): ?>
            <form method="get" class="period-form" aria-label="Filter notifications by date">
                <input type="hidden" name="period" value="<?= $mode ?>">
                <?php if ($mode === 'range'): ?>
                    <label>From date <input type="date" name="from" value="<?= $h($period['query']['from']) ?>" required></label>
                    <label>Through date <input type="date" name="to" value="<?= $h($period['query']['to']) ?>" required></label>
                <?php else: ?>
                    <label>Month <input type="month" name="month" placeholder="YYYY-MM" value="<?= $h($period['query']['month']) ?>" required></label>
                <?php endif; ?>
                <button>Apply</button>
            </form>
        <?php endif; ?>
        <?php if ($periodError !== ''): ?>
            <p class="period-error" role="alert"><?= $h($periodError) ?></p>
        <?php else: ?>
            <p><?= $h($period['caption']) ?> · <?= number_format($total) ?> <?= $total === 1 ? 'request' : 'requests' ?> · East Africa Time</p>
        <?php endif; ?>
    </header>
    <?php if ($rows === [] && $periodError === ''): ?>
        <p class="empty">No missing-document notifications were recorded for this period.</p>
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
                <div><dt>Student</dt><dd><a href="application-list.php?application=<?= (int) $row['application_id'] ?>"><?= $h($row['student_name']) ?></a></dd></div>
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
    <?php if ($pages > 1): ?>
        <nav aria-label="Notification history pages">
            <?php if ($page > 1): ?><a href="<?= $h($link($page - 1)) ?>">Newer requests</a><?php endif; ?>
            <p>Page <?= $page ?> of <?= $pages ?></p>
            <?php if ($page < $pages): ?><a href="<?= $h($link($page + 1)) ?>">Older requests</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
</body>
</html>

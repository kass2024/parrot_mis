<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/admission_report.php';

if (!pcvc_admission_report_can_view(pcvc_application_report_viewer($conn))) {
    http_response_code(403);
    exit('Internal admissions access required.');
}
session_write_close();

if (isset($_GET['letter'])) {
    $id = filter_var($_GET['letter'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $letter = $id ? $conn->execute_query(
        'SELECT application_source, application_id, storage_name, original_name, pcloud_file_id, content_sha256
         FROM applicant_admission_letters WHERE id = ?',
        [$id]
    )->fetch_assoc() : null;
    $path = $letter && isset(PCVC_ADMISSION_SOURCES[$letter['application_source']])
        ? pcvc_admission_letter_path($letter['storage_name']) : null;
    if (!$letter || !isset(PCVC_ADMISSION_SOURCES[$letter['application_source']])
        || ($path === null && !$letter['pcloud_file_id']) || !$conn->execute_query(
        'SELECT 1 FROM ' . $letter['application_source'] . ' WHERE id = ?', [(int) $letter['application_id']]
    )->fetch_row()) {
        http_response_code(404);
        exit('Admission letter not found.');
    }
    $cloudPdf = null;
    if ($path === null) {
        try {
            require_once __DIR__ . '/helpers/admission_pcloud.php';
            $cloudPdf = pcvc_admission_pcloud_read((string)$letter['pcloud_file_id'], (string)$letter['content_sha256']);
        } catch (Throwable $error) {
            error_log('Admission PDF retrieval failed for archive ID ' . $id . ': ' . $error->getCode());
            http_response_code(503);
            exit('Admission letter storage is temporarily unavailable.');
        }
    }
    $name = preg_replace('/[^a-zA-Z0-9 ._-]+/', '_', $letter['original_name']) ?: 'admission-letter.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . ($cloudPdf === null ? filesize($path) : strlen($cloudPdf)));
    header('X-Content-Type-Options: nosniff');
    if ($cloudPdf === null) {
        readfile($path);
    } else {
        echo $cloudPdf;
    }
    exit;
}

$error = '';
try {
    $period = pcvc_admission_report_period($_GET);
    $rows = pcvc_admission_report_rows($conn, $period);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    $error = $exception->getMessage();
    $period = pcvc_admission_report_period([]);
    $rows = [];
}
$h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$groups = ['admitted' => [], 'not-admitted' => []];
foreach ($rows as $row) {
    $groups[$row['admitted'] ? 'admitted' : 'not-admitted'][] = $row;
}
$statuses = ['all' => 'All applications', 'admitted' => 'Admitted', 'not-admitted' => 'Not admitted'];
$status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : 'all';
$basis = 'Application months are based on Applied On. Admission groups use the Admit flag in Applicants Management.';
$dates = ['from' => $period['from'], 'to' => $period['to']];
$url = static fn (array $extra = []): string => 'admission-report.php?' . http_build_query($dates + $extra);

if ($error === '' && ($_GET['export'] ?? null) === 'pdf') {
    require_once __DIR__ . '/vendor/autoload.php';
    @set_time_limit(120);
    $letterGroups = pcvc_admission_report_letter_groups($conn, $groups['admitted']);
    ob_start();
    ?>
    <meta charset="utf-8">
    <style>
        @page { margin: 24pt 28pt; }
        body { color: #172823; font: 9pt DejaVu Sans, sans-serif; }
        h1 { color: #204d3a; font-size: 22pt; margin: 0 0 4pt; }
        h2 { margin: 12pt 0 6pt; font-size: 13pt; }
        h2, thead { page-break-after: avoid; }
        p { margin: 5pt 0 8pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 14pt; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        td, th { padding: 4pt; text-align: left; vertical-align: top; border: 1px solid #c4d5ca; word-wrap: break-word; }
        th { background: #eaf3ed; }
        small { color: #425c51; }
    </style>
    <h1>Admission Report</h1>
    <p>Parrot Canada Visa Consultant Co. Ltd. &nbsp;·&nbsp; <?= $h($period['label']) ?></p>
    <p><?= count($rows) ?> applications &nbsp;·&nbsp; <?= count($groups['admitted']) ?> admitted &nbsp;·&nbsp; <?= count($groups['not-admitted']) ?> not admitted</p>
    <p><?= $h($basis) ?></p>
    <?php foreach ($groups as $key => $applications): ?>
        <h2><?= $h($statuses[$key]) ?> (<?= count($applications) ?>)</h2>
        <?php if ($applications === []): ?><p>No applications in this group.</p><?php else: ?>
        <table>
            <thead><tr><th style="width:25%">Applicant</th><th style="width:27%">University and program</th><th style="width:13%">Destination</th><th style="width:12%">Applied on</th><th style="width:13%">Status</th><th style="width:10%">Letters</th></tr></thead>
            <tbody>
            <?php foreach ($applications as $row): ?>
                <?php $letters = $letterGroups[$row['source']][$row['id']] ?? []; ?>
                <tr>
                    <td><strong><?= $h($row['name'] ?: $row['email']) ?></strong><br><small><?= $h($row['email']) ?><?= $row['phone'] ? '<br>' . $h($row['phone']) : '' ?><br><?= $h($row['reference_id']) ?></small></td>
                    <td><?= $h($row['university'] ?: '—') ?><?= $row['program'] ? '<br>' . $h($row['program']) : '' ?></td>
                    <td><?= $h($row['destination'] ?: '—') ?></td>
                    <td><?= $h($row['applied_on']) ?></td>
                    <td><?= $h($row['status_label']) ?></td>
                    <td><?= $letters ? count($letters) . ' on file' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php
    $html = ob_get_clean();
    $pdf = new Dompdf\Dompdf();
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    $pdf->getCanvas()->page_text(700, 570, 'Page {PAGE_NUM} of {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.2, 0.25, 0.22]);
    $pdf->stream('admission-report-' . $period['from'] . '-to-' . $period['to'] . '.pdf', ['Attachment' => true]);
    exit;
}

$visibleRows = $status === 'all' ? $rows : $groups[$status];
$pageSize = 50;
$lastPage = max(1, (int) ceil(count($visibleRows) / $pageSize));
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$page = min($lastPage, $page);
$offset = ($page - 1) * $pageSize;
$applications = array_slice($visibleRows, $offset, $pageSize);
$letterGroups = pcvc_admission_report_letter_groups($conn, $applications);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admission Report</title>
    <link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
    <link rel="stylesheet" href="assets/edu-mandate/review.css?v=2">
    <style>
        .period-controls { display: flex; flex-wrap: wrap; align-items: end; gap: .85rem; }
        .period-controls label { flex: 1 1 150px; max-width: 245px; }
        .period-controls input { margin-bottom: 0; }
        .period-panel { margin-bottom: 1rem; }
        .report-header p { margin: .35rem 0 0; }
        .report-totals { display: flex; flex-wrap: wrap; gap: .6rem; margin: 0 0 1rem; }
        .report-totals .filter { display: flex; align-items: center; gap: .55rem; }
        .report-totals strong { font-variant-numeric: tabular-nums; }
        .report-empty { padding: 1.2rem; }
        .report-table td { overflow-wrap: anywhere; }
        .report-table td small { display: block; margin-top: .25rem; }
        .report-table .letter { display: block; margin-bottom: .35rem; color: var(--green-dark); }
        .report-table .application-id { white-space: normal; }
        @media (max-width: 570px) {
            .period-controls label { max-width: none; }
            .period-controls button { width: 100%; }
        }
    </style>
</head>
<body>
<main class="mandate-shell review-shell">
    <header class="review-header report-header">
        <div>
            <h1>Admission Report</h1>
            <p class="hint"><?= $h($period['label']) ?></p>
        </div>
        <?php if ($error === ''): ?><a class="button" href="<?= $h($url(['export' => 'pdf'])) ?>">Download full PDF</a><?php endif; ?>
    </header>
    <section class="panel period-panel" aria-labelledby="period-heading">
        <h2 id="period-heading">Application period</h2>
        <p class="hint"><?= $h($basis) ?> Select the same month in both fields for a monthly report.</p>
        <form method="get" class="period-controls">
            <input type="hidden" name="status" value="<?= $h($status) ?>">
            <label for="from">From month
                <input id="from" name="from" type="month" value="<?= $h($period['from']) ?>" required>
            </label>
            <label for="to">Through month
                <input id="to" name="to" type="month" value="<?= $h($period['to']) ?>" required>
            </label>
            <button type="submit" class="button secondary">Apply</button>
        </form>
        <?php if ($error !== ''): ?><p class="hint" role="alert"><?= $h($error) ?></p><?php endif; ?>
    </section>

    <nav class="report-totals" aria-label="Admission outcome">
        <?php foreach ($statuses as $key => $label): ?>
            <a class="filter<?= $key === $status ? ' active' : '' ?>" <?= $key === $status ? 'aria-current="page"' : '' ?>
               href="<?= $h($url(['status' => $key])) ?>"><?= $h($label) ?> <strong><?= $key === 'all' ? count($rows) : count($groups[$key]) ?></strong></a>
        <?php endforeach; ?>
    </nav>

    <div class="review-table report-table">
        <?php if ($applications === []): ?>
            <p class="hint report-empty">No applications found for this period and outcome.</p>
        <?php else: ?>
        <table>
            <thead><tr><th scope="col">Applicant</th><th scope="col">University and program</th><th scope="col">Destination</th><th scope="col">Applied on</th><th scope="col">Outcome</th><th scope="col">Admission letters</th></tr></thead>
            <tbody>
            <?php foreach ($applications as $row): ?>
                <?php $letters = $letterGroups[$row['source']][$row['id']] ?? []; ?>
                <tr>
                    <td data-label="Applicant">
                        <strong><?= $h($row['name'] ?: $row['email']) ?></strong>
                        <small><?= $h($row['email']) ?></small>
                        <?php if ($row['phone']): ?><small><?= $h($row['phone']) ?></small><?php endif; ?>
                        <?php if ($row['reference_id']): ?><small class="application-id"><?= $h($row['reference_id']) ?></small><?php endif; ?>
                    </td>
                    <td data-label="University and program">
                        <?= $h($row['university'] ?: '—') ?>
                        <?php if ($row['program']): ?><small><?= $h($row['program']) ?></small><?php endif; ?>
                    </td>
                    <td data-label="Destination"><?= $h($row['destination'] ?: '—') ?></td>
                    <td data-label="Applied on"><?= $h($row['applied_on']) ?></td>
                    <td data-label="Outcome">
                        <span class="review-status <?= $row['admitted'] ? 'approved' : 'pending' ?>"><?= $row['admitted'] ? 'Admitted' : 'Not admitted' ?></span>
                        <small><?= $h($row['status_label']) ?></small>
                    </td>
                    <td data-label="Admission letters">
                        <?php if ($letters): ?>
                            <?php foreach ($letters as $letter): ?>
                                <a class="letter" href="admission-report.php?letter=<?= (int) $letter['id'] ?>">Download <?= $h($letter['university_name']) ?> PDF</a>
                            <?php endforeach; ?>
                        <?php elseif ($row['admitted']): ?>
                            <small>No letter on file</small>
                        <?php else: ?>
                            <small>—</small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php if ($lastPage > 1): ?>
    <nav class="paging" aria-label="Report pages">
        <?php if ($page > 1): ?><a class="button secondary small" href="<?= $h($url(['status' => $status, 'page' => $page - 1])) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?> of <?= $lastPage ?></span>
        <?php if ($page < $lastPage): ?><a class="button secondary small" href="<?= $h($url(['status' => $status, 'page' => $page + 1])) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
</main>
</body>
</html>

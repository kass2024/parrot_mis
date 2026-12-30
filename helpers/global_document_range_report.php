<?php
declare(strict_types=1);

require_once __DIR__ . '/global_document_batch_filter.php';

function pcvc_global_range_report_pdf(array $report, array $filters): string
{
    $escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $period = $filters['query']['from'];
    if ($filters['query']['to'] !== $period) {
        $period .= ' through ' . $filters['query']['to'];
    }
    $applications = $created = [];
    foreach ($report['students'] as $student) {
        $applications += $student['applications'];
    }
    foreach ($report['documents'] as $doc) {
        foreach (array_intersect_key($doc['placements'], $applications) as $appId => $placement) {
            if ($placement['created']) {
                $created[$appId] = true;
            }
        }
    }

    ob_start();
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 30pt 32pt 37pt; }
        body { font: 9pt/1.35 "DejaVu Sans", sans-serif; color: #19352d; }
        h1 { font-size: 21pt; margin: 0 0 5pt; color: #16523f; }
        p { margin: 0 0 5pt; }
        .muted { color: #4c6158; }
        .summary { margin: 12pt 0 8pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { text-align: left; padding: 5pt 6pt; vertical-align: top; word-wrap: break-word; border-bottom: 1px solid #d6e4d9; }
        th { background: #e6f2e8; font-size: 8pt; }
        td { font-size: 8.5pt; }
        .uploads { margin-top: 9pt; }
        .uploads tr:nth-child(even) td { background: #f4f8f5; }
        .notes { font-size: 8pt; color: #4c6158; }
    </style>
</head>
<body>
<h1>Student document upload report</h1>
<p><strong>Upload period</strong> <?= $escape($period) ?> UTC</p>
<?php if ($filters['student'] !== ''): ?><p><strong>Student search</strong> <?= $escape($filters['student']) ?></p><?php endif; ?>
<p class="muted">Generated <?= $escape(gmdate('Y-m-d H:i:s')) ?> UTC</p>
<table class="summary" aria-label="Report totals">
    <thead><tr><th>Student entries</th><th>Documents</th><th>Batches</th><th>Pending</th><th>Unidentified</th><th>New applications</th></tr></thead>
    <tbody><tr>
        <td><?= count($report['students']) ?></td><td><?= count($report['documents']) ?></td><td><?= count($report['batches']) ?></td>
        <td><?= $report['pending'] ?></td><td><?= count($report['unidentified']) ?></td><td><?= count($created) ?></td>
    </tr></tbody>
</table>
<p class="notes">Document totals count each upload once, including files filed on multiple application records. Split files use the upload time of the original packet.</p>
<?php if (!$report['documents']): ?>
    <p>No documents match the selected dates and student filter.</p>
<?php else: ?>
<table class="uploads" aria-label="Student documents and uploaders">
    <thead><tr>
        <th style="width:17%">Student name</th>
        <th style="width:18%">Email</th>
        <th style="width:12%">Phone</th>
        <th style="width:34%">Uploaded document</th>
        <th style="width:19%">Uploaded by</th>
    </tr></thead>
    <tbody>
    <?php foreach (pcvc_global_upload_rows($report, $report['students'], true) as [$student, $doc]):
        $placements = array_intersect_key($doc['placements'], $student['applications'] ?? []);
        ?>
        <tr>
            <td>
                <strong><?= $escape($student['name'] ?? 'Unidentified student') ?></strong>
                <?php if ($student['nationalities'] ?? []): ?><br><span class="notes"><?= $escape(implode(', ', array_keys($student['nationalities']))) ?></span><?php endif; ?>
                <?php if ($student && !$student['applications']): ?><br><span class="notes">Identity needs verification</span><?php endif; ?>
            </td>
            <td><?= $escape(implode(', ', array_keys($student['emails'] ?? [])) ?: 'Unavailable') ?></td>
            <td><?= $escape(implode(', ', $student['phones'] ?? []) ?: 'Unavailable') ?></td>
            <td>
                <strong><?= $escape($doc['name']) ?></strong>
                <br><?= $escape($doc['type'] ?? 'Pending classification') ?> · <?= $escape(pcvc_global_upload_status_label($doc)) ?>
                <?php if ($doc['source_name']): ?><br><span class="notes">From <?= $escape($doc['source_name']) ?> · Pages <?= (int)$doc['page_start'] ?>–<?= (int)$doc['page_end'] ?></span><?php endif; ?>
                <?php if ($doc['multiple_owners']): ?><br><span class="notes">Multiple applicants detected</span><?php endif; ?>
                <?php foreach ($placements as $placement): ?>
                    <br><span class="notes"><?= $escape($placement['reference']) ?> · <?= $escape($placement['type'] ?? 'Other') ?>
                        · <?= $placement['duplicate'] ? 'Already on file' : 'Attached' ?>
                        <?= $placement['created'] ? ' · New application created' : '' ?>
                    </span>
                    <?php if ($placement['filed_by']): ?><br><span class="notes"><?= $escape($placement['filed_by']) ?></span><?php endif; ?>
                <?php endforeach; ?>
            </td>
            <td><?= $escape($doc['uploaded_by']) ?><br><span class="notes"><?= $escape($doc['uploaded_at']) ?> UTC</span>
                <br><span class="notes">Batch <?= $escape(strtoupper(substr($doc['batch'], 0, 12))) ?></span>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
</body>
</html>
    <?php
    $html = ob_get_clean();
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $pdf = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
    $pdf->setPaper('A4', 'landscape');
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $canvas->page_text(32, $canvas->get_height() - 25, 'Student document upload report  |  Page {PAGE_NUM} of {PAGE_COUNT}',
        $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal'), 8, [0.30, 0.38, 0.35]);
    return $pdf->output();
}

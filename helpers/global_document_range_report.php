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
    $sections = $report['students'];
    if ($report['unidentified']) {
        $sections[] = ['name' => 'Unidentified documents', 'files' => $report['unidentified']];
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
        h2 { font-size: 13pt; margin: 14pt 0 3pt; page-break-after: avoid; color: #174b3b; }
        p { margin: 0 0 5pt; }
        .muted { color: #4c6158; }
        .summary { margin: 12pt 0 8pt; }
        .contacts { margin-bottom: 5pt; overflow-wrap: break-word; word-wrap: break-word; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { text-align: left; padding: 5pt 6pt; vertical-align: top; word-wrap: break-word; border-bottom: 1px solid #d6e4d9; }
        th { background: #e6f2e8; font-size: 8pt; }
        td { font-size: 8.5pt; }
        .placement td { padding: 3pt 6pt 3pt 17pt; background: #f5f9f6; }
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
<?php if (!$sections): ?><p>No documents match the selected dates and student filter.</p><?php endif; ?>
<?php foreach ($sections as $section):
    $identified = isset($section['applications']);
    $apps = $section['applications'] ?? [];
    ?>
    <h2><?= $escape($section['name']) ?></h2>
    <?php if ($identified): ?>
        <p class="contacts">
            <strong>Email</strong> <?= $escape(implode(', ', array_keys($section['emails'])) ?: 'Unavailable') ?>
            <br><strong>Phone</strong> <?= $escape(implode(', ', $section['phones']) ?: 'Unavailable') ?>
            <?php if ($section['nationalities']): ?><br><strong>Nationality</strong> <?= $escape(implode(', ', array_keys($section['nationalities']))) ?><?php endif; ?>
        </p>
        <?php if (!$apps): ?>
            <p class="notes">Applicant details from document analysis. Identity and contact information need staff verification.</p>
        <?php else: ?>
            <?php foreach ($apps as $application): ?>
                <p class="notes"><strong><?= $escape($application['reference']) ?></strong>
                    <?php if ($application['destination']): ?> · <?= $escape($application['destination']) ?><?php endif; ?>
                    <?php if ($application['status']): ?> · <?= $escape($application['status']) ?><?php endif; ?>
                </p>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php else: ?>
        <p class="notes">Staff review is needed before these documents can be assigned to a student.</p>
    <?php endif; ?>
    <table aria-label="Uploaded documents">
        <thead><tr><th style="width:43%">Document and type</th><th style="width:34%">Upload details</th><th style="width:23%">Filing status</th></tr></thead>
        <tbody>
        <?php foreach ($section['files'] as $id => $_):
            $doc = $report['documents'][$id];
            ?>
            <tr>
                <td><strong><?= $escape($doc['name']) ?></strong><br><?= $escape($doc['type'] ?? 'Pending classification') ?>
                    <?php if ($doc['source_name']): ?><br><span class="notes">From <?= $escape($doc['source_name']) ?> · Pages <?= (int)$doc['page_start'] ?>–<?= (int)$doc['page_end'] ?></span><?php endif; ?>
                </td>
                <td><?= $escape($doc['uploaded_at']) ?> UTC<br><?= $escape($doc['uploaded_by']) ?>
                    <br><span class="notes">Batch <?= $escape(strtoupper(substr($doc['batch'], 0, 12))) ?></span>
                </td>
                <td><?= $escape(pcvc_global_upload_status_label($doc)) ?>
                    <?php if ($doc['multiple_owners']): ?><br><span class="notes">Multiple applicants detected</span><?php endif; ?>
                </td>
            </tr>
            <?php foreach (array_intersect_key($doc['placements'], $apps) as $placement): ?>
                <tr class="placement"><td colspan="3">
                    <strong><?= $escape($placement['reference']) ?></strong> · <?= $escape($placement['type'] ?? 'Other') ?>
                    · <?= $placement['duplicate'] ? 'Already on file' : 'Attached' ?>
                    <?= $placement['created'] ? ' · New application created' : '' ?>
                    <?php if ($placement['filed_at']): ?><br><span class="notes"><?= $escape($placement['filed_at']) ?> UTC · <?= $escape($placement['filed_by']) ?></span><?php endif; ?>
                </td></tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endforeach; ?>
</body>
</html>
    <?php
    $html = ob_get_clean();
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $pdf = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
    $pdf->setPaper('A4');
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $canvas->page_text(32, $canvas->get_height() - 25, 'Student document upload report  |  Page {PAGE_NUM} of {PAGE_COUNT}',
        $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal'), 8, [0.30, 0.38, 0.35]);
    return $pdf->output();
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/global_document_attach.php';

/** Generate a report from the batch's current placement and review states. */
function pcvc_global_batch_report_pdf(mysqli $conn, string $batch, ?int $linkId): ?string
{
    $scope = $linkId === null ? '' : ' AND f.link_id = ?';
    $params = $linkId === null ? [$batch] : [$batch, $linkId];
    $rows = $conn->execute_query("SELECT f.id, f.original_name, f.analysis, f.state, f.document_key, f.upload_source, f.uploaded_by_name,
        f.uploaded_at >= NOW() - INTERVAL 10 MINUTE AS in_progress,
        a.application_id, a.created_application, a.attached_by_name, a.attachment_method, s.application_id AS reference,
        s.first_name, s.middle_name, s.last_name, s.submitted, s.incomplete_app
        FROM global_document_files f
        LEFT JOIN global_document_attachments a ON a.file_id = f.id
        LEFT JOIN student_applications s ON s.id = a.application_id
        WHERE f.batch = ?$scope ORDER BY f.id, a.is_duplicate, a.application_id", $params);

    $documents = [];
    $created = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $documents[$id] ??= ['file' => pcvc_global_document_status($row), 'analysis' => $row['analysis'], 'owner' => '',
            'references' => [], 'uploaded_by' => pcvc_global_uploaded_by($row), 'filed_by' => []];
        if ($row['application_id'] === null) {
            continue;
        }
        $appId = (int)$row['application_id'];
        $name = pcvc_global_full_name($row);
        $reference = trim((string)$row['reference']) ?: 'MIS #' . $appId;
        if ($documents[$id]['owner'] === '') {
            $documents[$id]['owner'] = $name;
        }
        $documents[$id]['references'][$appId] = $reference;
        $documents[$id]['filed_by'][$appId] = pcvc_global_filed_by($row);
        if ($row['created_application']) {
            $created[$appId] = [
                'name' => $name !== '' ? $name : 'Name unavailable',
                'reference' => $reference,
                'status' => $row['incomplete_app'] || !$row['submitted'] ? 'Incomplete' : 'Submitted',
            ];
        }
    }
    if (!$documents) {
        return null;
    }

    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ob_start();
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 30px 36px; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #18352f; }
    h1 { margin: 0 0 5px; font-size: 20pt; color: #16523f; }
    h2 { margin: 16px 0 6px; font-size: 12pt; }
    p { margin: 0 0 7px; }
    .meta { color: #4b625a; }
    table { width: 100%; table-layout: fixed; border-collapse: collapse; }
    thead { display: table-header-group; }
    td, th { padding: 6px 7px; text-align: left; vertical-align: top; word-wrap: break-word; border-bottom: 1px solid #d7e5db; }
    th { background: #e5f1e8; }
    h2 { page-break-after: avoid; }
</style>
</head>
<body>
<h1>Global Document Attach report</h1>
<p class="meta">Batch <?= $escape(strtoupper(substr($batch, 0, 12))) ?> &middot; <?= $escape(gmdate('j M Y, H:i')) ?> UTC</p>
<p><?= count(array_filter($documents, static fn(array $row): bool => $row['file']['state'] !== 'split')) ?> individual documents &middot;
   <?= count($created) ?> new application<?= count($created) === 1 ? '' : 's' ?></p>
<h2>Uploaded documents</h2>
<table>
    <thead><tr><th style="width:32%">File</th><th style="width:21%">Document type</th><th style="width:23%">Applicant</th><th style="width:24%">MIS status</th></tr></thead>
    <tbody>
    <?php foreach ($documents as $document):
        $file = $document['file'];
        $analysis = json_decode((string)$document['analysis'], true) ?: [];
        $owner = $document['owner'];
        $extracted = '';
        if ($owner === '' && ($analysis['owner'] ?? '') === 'single') {
            $extracted = pcvc_global_full_name(pcvc_global_profile((array)($analysis['profile'] ?? [])));
        }
        $status = match ($file['state']) {
            'processing' => 'Analyzing',
            'ready' => 'Awaiting attachment',
            'review' => 'Needs staff review',
            'attached' => $document['references'] ? 'Attached' : 'Application link unavailable',
            'duplicate' => $document['references'] ? 'Already on file' : 'Application link unavailable',
            'split' => 'Split into ' . $file['split_count'] . ' documents',
            default => 'Pending',
        };
        ?>
        <tr>
            <td><?= $escape($file['name']) ?>
                <?php if ($linkId === null): ?><br><span class="meta">Uploaded by <?= $escape($document['uploaded_by']) ?></span><?php endif; ?>
            </td>
            <td><?= $escape($file['type'] ?? 'Pending') ?></td>
            <td><?= $escape($file['state'] === 'split' ? 'See the individual documents' : ($owner !== '' ? $owner : ($extracted !== '' ? $extracted : (($analysis['owner'] ?? '') === 'multiple' ? 'Multiple applicants detected' : 'Unidentified')))) ?>
                <?php if ($extracted !== ''): ?><br><span class="meta">From AI analysis</span><?php endif; ?>
            </td>
            <td><?= $escape($status) ?>
                <?php if ($document['references']): ?><br><span class="meta"><?= $escape(implode(', ', $document['references'])) ?></span><?php endif; ?>
                <?php if ($linkId === null): ?>
                    <?php foreach ($document['filed_by'] as $appId => $actor): ?>
                        <br><span class="meta"><?= $escape($document['references'][$appId]) ?> · Filed by <?= $escape($actor) ?></span>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<h2>New applications created</h2>
<?php if ($created): ?>
<table>
    <thead><tr><th style="width:45%">Applicant</th><th style="width:33%">Application reference</th><th style="width:22%">Status</th></tr></thead>
    <tbody>
    <?php foreach ($created as $app): ?>
        <tr><td><?= $escape($app['name']) ?></td><td><?= $escape($app['reference']) ?></td><td><?= $escape($app['status']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p>No new applications created in this batch.</p>
<?php endif; ?>
</body>
</html>
    <?php
    $html = ob_get_clean();
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $pdf = new Dompdf\Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
    $pdf->setPaper('A4');
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    return $pdf->output();
}

<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/company_view_as.php';
require_once __DIR__ . '/helpers/staff_level_clearance.php';
require_once __DIR__ . '/helpers/global_document_attach.php';
require_once __DIR__ . '/helpers/global_document_batch_filter.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$adminId = (int)($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
$account = $adminId > 0 ? $conn->execute_query('SELECT role, account_type, company_name, account_status FROM admins WHERE id = ?', [$adminId])->fetch_assoc() : null;
$role = (string) ($account['role'] ?? '');
$denied = $account && pcvc_staff_level_clearance_is_target($role) ? pcvc_staff_level_clearance_denied($conn, $adminId) : [];
$manage = $account && pcvc_global_document_staff_access($account, pcvc_is_viewing_as_company(), $denied);
$manageLinks = $manage && pcvc_is_superadmin_role($role);
$csrf = $_SESSION['global_document_csrf'] ??= bin2hex(random_bytes(24));
$token = (string)($_GET['token'] ?? '');
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (isset($_GET['file'])) {
    $row = $adminId > 0 ? $conn->execute_query('SELECT * FROM global_document_files WHERE id = ?', [(int)$_GET['file']])->fetch_assoc() : null;
    $allowed = $row && ($manage || pcvc_global_can_download($conn, (int)$row['id'], pcvc_application_report_viewer($conn)));
    $path = $allowed ? pcvc_secure_file_resolve($row['file_path']) : null;
    if (!$path) {
        http_response_code(404);
        exit('Document unavailable.');
    }
    session_write_close();
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($row['original_name']));
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$link = preg_match('/^[a-f0-9]{64}$/D', $token) ? $conn->execute_query(
    'SELECT id, created_by FROM global_document_links WHERE token_hash = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())',
    [hash('sha256', $token)]
)->fetch_assoc() : null;
$public = $token !== '';
$batch = (string)($_GET['batch'] ?? '');
$batchMatchesLink = $link && ($_SESSION['global_upload_batches'][$batch] ?? null) === (int)$link['id'];
$reapply = ($_GET['reapply'] ?? '') === '1';
$error = '';
$filters = ['query' => [], 'times' => [], 'student' => ''];
$filterError = '';
if ($manage && !$public) {
    try {
        $filters = pcvc_global_upload_filters($_GET);
    } catch (DomainException $exception) {
        $filterError = $exception->getMessage();
    }
}
$batchUrl = static fn(array $params = []): string => '?' . http_build_query($params + $filters['query']);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'range_report') {
    if (!$manage || $public) {
        http_response_code(403);
        exit('Staff access is required for the detailed range report.');
    }
    if ($filterError !== '' || !$filters['times']) {
        http_response_code(400);
        exit($filterError ?: 'Choose upload dates before downloading the report.');
    }
    session_write_close();
    require_once __DIR__ . '/helpers/global_document_range_report.php';
    try {
        @set_time_limit(120);
        $pdf = pcvc_global_range_report_pdf(pcvc_global_upload_students($conn, $filters), $filters);
    } catch (Throwable $exception) {
        error_log('Global Document Attach range report failed: ' . get_class($exception));
        http_response_code(500);
        exit('The detailed upload report could not be generated.');
    }
    $filename = 'uploaded-documents-' . $filters['query']['from'] . '-to-' . $filters['query']['to'] . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'report') {
    if ($public ? !$batchMatchesLink : !$manage) {
        http_response_code(403);
        exit('This batch report is unavailable in the current session.');
    }
    if (!preg_match('/^[a-f0-9]{32}$/D', $batch)) {
        http_response_code(404);
        exit('Upload batch not found.');
    }
    session_write_close();
    require_once __DIR__ . '/helpers/global_document_batch_report.php';
    try {
        $pdf = pcvc_global_batch_report_pdf($conn, $batch, $public ? (int)$link['id'] : null);
    } catch (Throwable $exception) {
        error_log('Global Document Attach report failed: ' . get_class($exception));
        http_response_code(500);
        exit('The batch report could not be generated. Please retry.');
    }
    if ($pdf === null) {
        http_response_code(404);
        exit('No documents uploaded in this batch.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="upload-report-' . substr($batch, 0, 12) . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

if (($_GET['action'] ?? '') === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$batchMatchesLink) {
        http_response_code(403);
        exit(json_encode(['error' => 'The upload session expired.']));
    }
    session_write_close();
    $items = $conn->execute_query('SELECT f.*, f.uploaded_at >= NOW() - INTERVAL 10 MINUTE AS in_progress,
        EXISTS(SELECT 1 FROM global_document_attachments a WHERE a.file_id = f.id AND a.created_application = 1) AS created_application
        FROM global_document_files f WHERE f.link_id = ? AND f.batch = ? ORDER BY f.id', [(int)$link['id'], $batch]);
    echo json_encode(['files' => array_map('pcvc_global_document_status', $items->fetch_all(MYSQLI_ASSOC))], JSON_THROW_ON_ERROR);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (in_array($action, ['upload', 'file_batch'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        $batch = (string)($_POST['batch'] ?? '');
        if (!$link || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))
            || ($_SESSION['global_upload_batches'][$batch] ?? null) !== (int)$link['id']) {
            http_response_code(403);
            exit(json_encode(['error' => 'The upload session expired. Reload the link.']));
        }
        $actor = pcvc_global_account($conn, $adminId);
        session_write_close();
        try {
            set_time_limit(150);
            if ($action === 'file_batch') {
                pcvc_global_automatic_file($conn, (int)$link['id'], $batch, (int)$link['created_by'], $actor);
                exit(json_encode(['ok' => true]));
            }
            [$id, $duplicate] = pcvc_global_store_upload($conn, (int)$link['id'], $batch, $_FILES['document'] ?? [], $actor);
            $row = $conn->execute_query('SELECT * FROM global_document_files WHERE id = ?', [$id])->fetch_assoc();
            echo json_encode(['ok' => true, 'duplicate' => $duplicate, 'file' => pcvc_global_document_status($row)], JSON_THROW_ON_ERROR);
        } catch (DomainException $exception) {
            http_response_code(422);
            echo json_encode(['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            error_log('Global Document Attach upload failed: ' . get_class($exception));
            http_response_code(500);
            echo json_encode(['error' => 'The file could not be processed. Please retry.']);
        }
        exit;
    }
    if (!$manage || $public || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))
        || (!$manageLinks && in_array($action, ['issue', 'revoke'], true))) {
        http_response_code(403);
        exit('Access denied.');
    }
    try {
        if ($action === 'issue') {
            pcvc_global_issue_shared_link($conn, $adminId);
        } elseif ($action === 'revoke') {
            $conn->execute_query('UPDATE global_document_links SET revoked_at = NOW(), shared_slot = NULL, share_token = NULL WHERE id = ? AND revoked_at IS NULL', [(int)($_POST['link_id'] ?? 0)]);
        } elseif ($action === 'retry_batch') {
            [$resolved, $remaining] = pcvc_global_retry_batch($conn, $batch, pcvc_global_account($conn, $adminId));
            $_SESSION['global_document_notice'] = "$resolved pending document(s) resolved. $remaining still pending.";
        } elseif ($action === 'save') {
            if (($_POST['confirmed'] ?? '') !== '1') {
                throw new DomainException('Confirm that the selected files belong to this applicant.');
            }
            $target = (string)($_POST['target'] ?? '');
            $override = $target === 'manual' && ($_POST['ignore_extracted_identity'] ?? '') === '1';
            if ($target === 'manual') {
                $ref = trim((string)($_POST['application_ref'] ?? ''));
                $apps = $ref === '' ? [] : $conn->execute_query('SELECT id FROM student_applications WHERE application_id = ? OR id = ? LIMIT 2',
                    [$ref, ctype_digit($ref) ? (int)$ref : 0])->fetch_all(MYSQLI_ASSOC);
                if (count($apps) !== 1) {
                    throw new DomainException('Enter a unique application reference or MIS record ID.');
                }
                $target = (string)$apps[0]['id'];
            }
            [$appIds, $count, $duplicates, $created] = pcvc_global_attach($conn, (array)($_POST['ids'] ?? []), $batch,
                $adminId, array_intersect_key((array)($_POST['names'] ?? []), array_flip(['first_name','middle_name','last_name'])),
                $target, (array)($_POST['keys'] ?? []), isset($_POST['fill']), (array)($_POST['application_ids'] ?? []),
                pcvc_global_account($conn, $adminId), 'manual', $override);
            $destination = $created ? 'new application #' . $appIds[0] : count($appIds) . ' matching application(s)';
            $_SESSION['global_document_notice'] = "$count file attachment(s) saved to $destination. $duplicates already on file.";
        } else {
            throw new DomainException('Choose a valid action.');
        }
        header('Location: global-document-attach.php' . $batchUrl(preg_match('/^[a-f0-9]{32}$/D', $batch) ? ['batch' => $batch] : []), true, 303);
        exit;
    } catch (DomainException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Global Document Attach save failed: ' . get_class($exception));
        $error = 'The change could not be saved. Please retry.';
    }
}

if ($public && !$link) {
    http_response_code(404);
    exit('This upload link is invalid, expired, or revoked.');
}
if (!$public && !$manage) {
    http_response_code(403);
    exit('Staff access to Global Document Attach is required.');
}
if ($public && !$batchMatchesLink) {
    $batch = bin2hex(random_bytes(16));
    $batches = $_SESSION['global_upload_batches'] ?? [];
    $_SESSION['global_upload_batches'] = array_slice($batches, -7, null, true) + [$batch => (int)$link['id']];
}

$notice = $_SESSION['global_document_notice'] ?? '';
unset($_SESSION['global_document_notice']);
$shareToken = !$public ? (string)($conn->query('SELECT share_token FROM global_document_links WHERE shared_slot = 1 AND revoked_at IS NULL')->fetch_row()[0] ?? '') : '';
$base = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://')
    . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$shareUrl = $shareToken ? $base . '/global-document-attach.php?token=' . $shareToken : '';

$links = $batches = $groups = $saved = $packets = [];
$processing = 0;
$batchPending = 0;
$destinations = [];
$batchPage = filter_var($_GET['batch_page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$hasMoreBatches = false;
$studentView = ['students' => [], 'documents' => [], 'batches' => [], 'unidentified' => [], 'pending' => 0];
$showStudents = $filters['query'] !== [] && $filterError === '';
$studentPage = filter_var($_GET['student_page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$studentPages = 1;
$showOther = !$public && ($_GET['view'] ?? '') === 'other';
$otherFiles = [];
$otherPage = filter_var($_GET['other_page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$otherPages = 1;
$otherTotal = 0;
$otherQuery = ['view' => 'other'] + array_intersect_key($filters['query'], ['from' => true, 'to' => true]);
$otherUrl = static fn(array $params = []): string => '?' . http_build_query($params + $otherQuery) . '#other-documents';
if (!$public) {
    if ($manageLinks) {
        $links = $conn->query('SELECT id, expires_at FROM global_document_links WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY expires_at IS NULL DESC, id DESC LIMIT 30')->fetch_all(MYSQLI_ASSOC);
    }
    $batchOffset = ($batchPage - 1) * 100;
    if ($showStudents) {
        $studentView = pcvc_global_upload_students($conn, $filters);
        $studentPages = max(1, (int)ceil(count($studentView['students']) / 30));
        $studentPage = min($studentPage, $studentPages);
        $batches = array_slice($studentView['batches'], $batchOffset, 101);
    } elseif ($filterError === '') {
        $batches = $conn->query("SELECT batch, SUM(state <> 'split') AS total, MAX(uploaded_at) AS latest,
            SUM(state IN ('ready','review','processing')) AS pending,
            GROUP_CONCAT(DISTINCT CASE WHEN upload_source = 'shared_link' THEN 'Shared link (no sign-in)'
                ELSE COALESCE(uploaded_by_name, 'Uploader not recorded') END SEPARATOR ', ') AS uploaders
            FROM global_document_files
            GROUP BY batch ORDER BY latest DESC, MAX(id) DESC LIMIT 101 OFFSET $batchOffset")->fetch_all(MYSQLI_ASSOC);
    }
    $hasMoreBatches = count($batches) === 101;
    if ($hasMoreBatches) {
        array_pop($batches);
    }
    if ($showOther && $filterError === '') {
        $uploadTime = 'COALESCE(source.uploaded_at, f.uploaded_at)';
        $dateWhere = $filters['times'] ? "AND {$uploadTime} >= ? AND {$uploadTime} < ?" : '';
        $unassigned = "FROM global_document_files f
            LEFT JOIN global_document_files source ON source.id = f.source_file_id
            WHERE (f.state IN ('ready','review') OR (f.state = 'processing' AND f.uploaded_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE))
              AND f.application_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM global_document_attachments a WHERE a.file_id = f.id)
              {$dateWhere}";
        $otherTotal = (int)$conn->execute_query("SELECT COUNT(*) {$unassigned}", $filters['times'])->fetch_column();
        $otherPages = max(1, (int)ceil($otherTotal / 25));
        $otherPage = min($otherPage, $otherPages);
        $otherFiles = $conn->execute_query("SELECT f.id, f.batch, f.original_name, f.state, f.analysis,
                f.document_key, f.upload_source, f.uploaded_by_name, {$uploadTime} AS uploaded_at
            {$unassigned} ORDER BY {$uploadTime} DESC, f.id DESC LIMIT 25 OFFSET ?",
            [...$filters['times'], ($otherPage - 1) * 25])->fetch_all(MYSQLI_ASSOC);
    }
    if (preg_match('/^[a-f0-9]{32}$/D', $batch)) {
        $pending = [];
        foreach ($conn->execute_query('SELECT *, uploaded_at >= NOW() - INTERVAL 10 MINUTE AS in_progress FROM global_document_files WHERE batch = ? ORDER BY id', [$batch]) as $file) {
            $batchPending += (int)in_array($file['state'], ['ready', 'review', 'processing'], true);
            if ($file['state'] === 'split') {
                $packets[] = $file;
            } elseif (in_array($file['state'], ['attached', 'duplicate'], true)) {
                $saved[] = $file;
                if ($reapply) {
                    $pending[] = $file;
                }
            } elseif ($file['state'] === 'processing' && (int)$file['in_progress'] === 1) {
                ++$processing;
            } else {
                $pending[] = $file;
            }
        }
        $groups = pcvc_global_groups($pending);
        foreach ($conn->execute_query('SELECT a.file_id, a.application_id, a.document_key, a.created_application,
            a.attached_by_name, a.attachment_method, a.attached_at
            FROM global_document_attachments a JOIN global_document_files f ON f.id = a.file_id
            WHERE f.batch = ? ORDER BY a.application_id', [$batch]) as $destination) {
            $destinations[(int)$destination['file_id']][] = $destination;
        }
    }
}
$types = pcvc_app_document_types();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Global Document Attach</title>
    <link rel="stylesheet" href="assets/global-document-attach.css?v=<?= (int)filemtime(__DIR__ . '/assets/global-document-attach.css') ?>">
    <script src="assets/js/global-document-attach.js?v=<?= (int)filemtime(__DIR__ . '/assets/js/global-document-attach.js') ?>" defer></script>
</head>
<body>
<main>
    <header class="hero">
        <h1>Global Document Attach</h1>
        <p><?= $public ? 'Upload documents for one or more applicants. MIS files matches automatically and saves uncertain files in Other documents for staff review.' : 'Share an upload link, check automatic matches, and find unassigned files in Other documents.' ?></p>
    </header>
    <?php if ($error): ?><p class="message error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($notice && !$public): ?><p class="message" role="status"><?= $escape($notice) ?></p><?php endif; ?>
    <?php if ($public): ?>
        <section class="panel">
            <h2>Upload documents</h2>
            <p>PDF, DOCX, JPG, PNG, or WEBP, up to 8 MB per file. Gemini separates combined PDFs of up to 100 pages into individual documents. Larger packets go to staff review.</p>
            <form id="global-upload" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="batch" value="<?= $escape($batch) ?>">
                <input type="hidden" name="action" value="upload">
                <label class="drop" id="drop-zone" for="documents">
                    <strong>Drop documents here</strong>
                    <span>or choose files</span>
                    <input id="documents" type="file" multiple accept=".pdf,.docx,.jpg,.jpeg,.png,.webp">
                </label>
                <ul id="upload-queue" class="file-list" aria-label="Upload queue"></ul>
                <p id="upload-state" aria-live="polite"></p>
                <div class="report-actions">
                    <button type="submit" disabled>Upload and analyze</button>
                    <a class="batch-report-link" id="download-batch-report"
                        href="?<?= $escape(http_build_query(['token' => $token, 'batch' => $batch, 'action' => 'report'])) ?>" hidden>Download upload report (PDF)</a>
                    <a class="batch-report-link" href="?token=<?= $escape($token) ?>">Start a new upload batch</a>
                </div>
            </form>
            <?php if ($manage): ?><p><a href="?batch=<?= $escape($batch) ?>" target="_blank" rel="noopener">Review this upload batch</a></p><?php endif; ?>
        </section>
    <?php else: ?>
        <section class="panel">
            <h2>Permanent upload link</h2>
            <p>Share the same link with multiple people. It stays active until revoked and has no total file limit. Each uploader has a private batch and report.</p>
            <?php if ($shareUrl): ?>
                <label for="share-link">Upload link</label>
                <div class="inline"><input id="share-link" readonly value="<?= $escape($shareUrl) ?>"><button type="button" id="copy-link">Copy link</button></div>
                <a href="<?= $escape($shareUrl) ?>" target="_blank" rel="noopener">Open upload page</a>
                <p id="copy-status" aria-live="polite"></p>
            <?php endif; ?>
            <?php if (!$shareUrl && $manageLinks): ?><form method="post">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <button name="action" value="issue">Create permanent upload link</button>
            </form><?php endif; ?>
            <?php if (!$shareUrl && !$manageLinks): ?><p>Ask a superadmin to create the permanent upload link.</p><?php endif; ?>
            <?php if ($links): ?><details>
                <summary>Active links (<?= count($links) ?>)</summary>
                <?php foreach ($links as $active): ?>
                    <form class="link-row" method="post">
                        <span>Link #<?= (int)$active['id'] ?> · <?= $active['expires_at'] === null ? 'Permanent' : 'expires ' . $escape($active['expires_at']) ?></span>
                        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                        <input type="hidden" name="link_id" value="<?= (int)$active['id'] ?>">
                        <button class="secondary" name="action" value="revoke">Revoke</button>
                    </form>
                <?php endforeach; ?>
            </details><?php endif; ?>
        </section>
        <section class="panel">
            <div class="link-row upload-report-heading">
                <h2>Upload batches</h2>
                <div class="report-actions">
                    <a class="batch-report-link" href="<?= $escape($otherUrl()) ?>">Other documents</a>
                    <a href="<?= $escape($batchUrl(['batch' => $batch, 'batch_page' => $batchPage, 'student_page' => $studentPage])) ?>">Refresh</a>
                    <?php if ($filters['times'] && $filterError === ''): ?>
                        <a class="batch-report-link range-report-link" href="<?= $escape($batchUrl(['action' => 'range_report'])) ?>">Download detailed PDF</a>
                    <?php endif; ?>
                </div>
            </div>
            <form method="get" class="batch-filter" aria-label="Filter upload batches">
                <label>From date (UTC)<input name="from" type="date" value="<?= $escape($filters['query']['from'] ?? '') ?>"></label>
                <label>Through date (UTC)<input name="to" type="date" value="<?= $escape($filters['query']['to'] ?? '') ?>"></label>
                <label>Student<input name="student" type="search" maxlength="150" placeholder="Name, email, phone, or reference" value="<?= $escape($filters['student']) ?>"></label>
                <button>Apply filters</button>
                <?php if ($showStudents || $filterError !== ''): ?><a href="global-document-attach.php">Clear filters</a><?php endif; ?>
            </form>
            <p class="action-meta">Select one day or an inclusive date range, then apply the filters to download the detailed PDF.</p>
            <?php if ($filterError !== ''): ?><p class="message error" role="alert"><?= $escape($filterError) ?></p>
            <?php elseif (!$batches): ?><p>No upload batches match these filters.</p><?php endif; ?>
            <?php if ($showStudents): ?>
            <section class="batch-students" aria-labelledby="batch-students-title">
                <h3 id="batch-students-title">Student upload results</h3>
                <dl class="upload-totals">
                    <div><dt>Student entries</dt><dd><?= count($studentView['students']) ?></dd></div>
                    <div><dt>Documents</dt><dd><?= count($studentView['documents']) ?></dd></div>
                    <div><dt>Batches</dt><dd><?= count($studentView['batches']) ?></dd></div>
                    <div><dt>Pending review or filing</dt><dd><?= $studentView['pending'] ?></dd></div>
                </dl>
                <?php if (!$studentView['students']): ?><p>No identified students match these filters.</p><?php endif; ?>
                <?php if ($studentView['unidentified']): ?>
                    <p class="action-meta"><?= count($studentView['unidentified']) ?> document(s) still need an applicant identified.</p>
                <?php endif; ?>
                <?php if ($studentView['documents']): ?>
                    <div class="student-upload-scroll" tabindex="0" role="region" aria-label="Student upload table">
                        <table class="student-upload-table">
                            <thead><tr><th scope="col">Student name</th><th scope="col">Email</th><th scope="col">Phone</th><th scope="col">Uploaded document</th><th scope="col">Uploaded by</th></tr></thead>
                            <tbody>
                            <?php foreach (pcvc_global_upload_rows(
                                $studentView, array_slice($studentView['students'], ($studentPage - 1) * 30, 30), $studentPage === $studentPages
                            ) as [$student, $doc]): ?>
                                <tr>
                                    <th scope="row">
                                        <?= $escape($student['name'] ?? 'Unidentified student') ?>
                                        <?php foreach ($student['applications'] ?? [] as $appId => $record): ?>
                                            <small><a href="application-list.php?application=<?= (int)$appId ?>"><?= $escape($record['reference']) ?></a></small>
                                        <?php endforeach; ?>
                                    </th>
                                    <td><?= $escape(implode(', ', array_keys($student['emails'] ?? [])) ?: 'Unavailable') ?></td>
                                    <td><?= $escape(implode(', ', $student['phones'] ?? []) ?: 'Unavailable') ?></td>
                                    <td>
                                        <a href="?file=<?= (int)$doc['id'] ?>"><?= $escape($doc['name']) ?></a>
                                        <small><?= $escape($doc['type'] ?? 'Pending classification') ?> · <?= $escape(pcvc_global_upload_status_label($doc)) ?></small>
                                        <small><a href="<?= $escape($batchUrl(['batch' => $doc['batch'], 'batch_page' => $batchPage, 'student_page' => $studentPage])) ?>#batch-details">View batch</a></small>
                                    </td>
                                    <td><?= $escape($doc['uploaded_by']) ?><small><?= $escape($doc['uploaded_at']) ?> UTC</small></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <?php if ($studentPages > 1): ?>
                    <nav class="report-actions" aria-label="Student upload pages">
                        <?php if ($studentPage > 1): ?><a href="<?= $escape($batchUrl(['student_page' => $studentPage - 1, 'batch_page' => $batchPage])) ?>#batch-students-title">Previous students</a><?php endif; ?>
                        <span>Page <?= $studentPage ?> of <?= $studentPages ?></span>
                        <?php if ($studentPage < $studentPages): ?><a href="<?= $escape($batchUrl(['student_page' => $studentPage + 1, 'batch_page' => $batchPage])) ?>#batch-students-title">Next students</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
            <?php endif; ?>
            <?php if ($batches && $showStudents): ?><h3 class="filtered-batch-heading">Matching batches</h3><?php endif; ?>
            <div class="batch-list">
            <?php foreach ($batches as $item): ?>
                <a class="batch<?= $batch === $item['batch'] ? ' selected' : '' ?>" href="<?= $escape($batchUrl(['batch' => $item['batch'], 'batch_page' => $batchPage, 'student_page' => $studentPage])) ?>#batch-details">
                    <strong><?= $escape($item['latest']) ?></strong><span><?= (int)$item['total'] ?> files · <?= (int)$item['pending'] ?> pending</span>
                    <small><?= $escape($item['uploaders']) ?></small>
                </a>
            <?php endforeach; ?>
            </div>
            <?php if ($batchPage > 1 || $hasMoreBatches): ?>
            <nav class="report-actions" aria-label="Upload batch pages">
                <?php if ($batchPage > 1): ?><a href="<?= $escape($batchUrl(['batch_page' => $batchPage - 1, 'student_page' => $studentPage])) ?>">Newer batches</a><?php endif; ?>
                <?php if ($hasMoreBatches): ?><a href="<?= $escape($batchUrl(['batch_page' => $batchPage + 1, 'student_page' => $studentPage])) ?>">Older batches</a><?php endif; ?>
            </nav>
            <?php endif; ?>
        </section>
        <?php if ($showOther): ?>
            <section class="panel" id="other-documents" aria-labelledby="other-documents-heading">
                <div class="link-row upload-report-heading">
                    <h2 id="other-documents-heading">Other documents (<?= $otherTotal ?>)</h2>
                    <a href="<?= $escape($batchUrl()) ?>">Back to batches</a>
                </div>
                <p>These files are saved in MIS and are waiting to be filed or reviewed.</p>
                <?php if (!$otherFiles): ?><p>No unassigned documents match these dates.</p><?php endif; ?>
                <ul class="file-list">
                    <?php foreach ($otherFiles as $other):
                        $analysis = json_decode((string)$other['analysis'], true) ?: [];
                        $ownerName = ($analysis['owner'] ?? '') === 'single'
                            ? pcvc_global_full_name(pcvc_global_profile((array)($analysis['profile'] ?? []))) : '';
                        $status = pcvc_global_document_status($other + ['in_progress' => false]);
                    ?>
                        <li>
                            <div>
                                <a href="?file=<?= (int)$other['id'] ?>"><?= $escape($other['original_name']) ?></a>
                                <p class="action-meta"><?= $escape($status['type'] ?? 'Other') ?> · <?= $escape($ownerName ?: 'Applicant unknown') ?></p>
                                <p class="action-meta"><?= $escape($other['uploaded_at']) ?> UTC · <?= $escape(pcvc_global_uploaded_by($other)) ?></p>
                            </div>
                            <a href="<?= $escape($batchUrl(['batch' => $other['batch']])) ?>#batch-details">Review batch</a>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($otherPages > 1): ?>
                    <nav class="report-actions" aria-label="Unassigned document pages">
                        <?php if ($otherPage > 1): ?><a href="<?= $escape($otherUrl(['other_page' => $otherPage - 1])) ?>">Previous</a><?php endif; ?>
                        <span>Page <?= $otherPage ?> of <?= $otherPages ?></span>
                        <?php if ($otherPage < $otherPages): ?><a href="<?= $escape($otherUrl(['other_page' => $otherPage + 1])) ?>">Next</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($groups || $saved || $packets || $processing): ?>
            <div class="report-actions batch-report-actions" id="batch-details">
                <a class="batch-report-link" href="?<?= $escape(http_build_query(['batch' => $batch, 'action' => 'report'])) ?>">Download upload report (PDF)</a>
                <?php if ($batchPending): ?>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                        <button type="submit" name="action" value="retry_batch">Retry auto-filing (<?= $batchPending ?> pending)</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($packets): ?>
            <section class="panel"><h2>Original PDF packets</h2>
                <ul class="file-list"><?php foreach ($packets as $packet): $packetStatus = pcvc_global_document_status($packet); ?>
                    <li><a href="?file=<?= (int)$packet['id'] ?>"><?= $escape($packet['original_name']) ?></a> · Split into <?= $packetStatus['split_count'] ?> documents
                        <span class="action-meta">Uploaded by <?= $escape(pcvc_global_uploaded_by($packet)) ?></span>
                    </li>
                <?php endforeach; ?></ul>
            </section>
        <?php endif; ?>
        <?php if ($processing): ?><p class="message"><?= $processing ?> still processing. Refresh to check for updates.</p><?php endif; ?>
        <?php foreach ($groups as $group):
            $profile = $group['profile'];
            $name = pcvc_global_full_name($profile);
            $candidates = pcvc_global_candidates($conn, $profile);
            $validCandidates = array_values(array_filter($candidates, static fn($row) => !pcvc_global_identity_conflicts($row, $profile)));
            $prefillNew = !$candidates && !empty($profile['first_name']) && !empty($profile['last_name']) && !$group['conflict'];
        ?>
            <section class="panel">
                <h2><?= $escape($name ?: 'Applicant needs identification') ?></h2>
                <?php if ($group['conflict']): ?><p class="message error">Documents for this name have conflicting identity details. Review this file individually.</p><?php endif; ?>
                <?php if ($profile): ?><details><summary>Gemini extracted details</summary>
                    <dl><?php foreach ($profile as $field => $value): ?>
                        <dt><?= $escape(ucfirst(str_replace('_', ' ', $field))) ?></dt><dd><?= $escape($value) ?></dd>
                    <?php endforeach; ?></dl>
                </details><?php endif; ?>
                <form method="post" class="review">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <?php foreach ($group['files'] as $file): ?>
                        <div class="doc-row">
                            <label><input type="checkbox" name="ids[]" value="<?= (int)$file['id'] ?>" checked>
                                <a href="?file=<?= (int)$file['id'] ?>"><?= $escape($file['original_name']) ?></a>
                            </label>
                            <select name="keys[<?= (int)$file['id'] ?>]" aria-label="Document type for <?= $escape($file['original_name']) ?>">
                                <option value="other" <?= $file['key'] === 'other' ? 'selected' : '' ?>>Other</option>
                                <?php foreach ($types as $key => $type): ?>
                                    <option value="<?= $escape($key) ?>" <?= $file['key'] === $key ? 'selected' : '' ?>><?= $escape($type['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <p class="action-meta">Uploaded by <?= $escape(pcvc_global_uploaded_by($file)) ?> · <?= $escape($file['uploaded_at']) ?></p>
                        <?php if ($file['split_review']): ?><p class="file-warning">The original PDF needs review. Check its page boundaries and upload any individual documents that need to be filed separately.</p>
                        <?php elseif ($file['owner'] !== 'single'): ?><p class="file-warning">Gemini could not identify a single applicant. Open the file and verify who it belongs to.</p><?php endif; ?>
                    <?php endforeach; ?>
                    <label>Application
                        <select name="target" required>
                            <option value="">Choose an application</option>
                            <?php if ($validCandidates): ?><option value="existing" selected>Attach to matching applications</option><?php endif; ?>
                            <option value="manual">Use another application reference or record ID</option>
                            <option value="new" <?= $prefillNew ? 'selected' : '' ?>>Create an application and add study choices later</option>
                        </select>
                    </label>
                    <?php if ($validCandidates): ?>
                    <fieldset class="destinations" data-matches>
                        <legend>Matching applications</legend>
                        <?php foreach ($validCandidates as $candidate):
                            $verified = pcvc_global_verified_match($candidate, $profile); ?>
                            <label>
                                <input type="checkbox" name="application_ids[]" value="<?= (int)$candidate['id'] ?>"
                                    <?= !$group['conflict'] && ($verified || count($validCandidates) === 1) ? 'checked' : '' ?>>
                                <?= $escape(pcvc_global_full_name($candidate) . ' · ' . ($candidate['application_id'] ?: '#' . $candidate['id'])
                                    . ($candidate['email'] ? ' · ' . $candidate['email'] : '')
                                    . ($verified ? ' · Verified match' : ' · Confirm match')) ?>
                            </label>
                        <?php endforeach; ?>
                        <small>Verified duplicates of the selected applications also receive the files.</small>
                    </fieldset>
                    <?php endif; ?>
                    <label data-manual>Application reference or MIS record ID<input name="application_ref" maxlength="100"></label>
                    <label data-identity-override hidden><input type="checkbox" name="ignore_extracted_identity" value="1"> I checked the original document and confirmed that the entered MIS record is correct. Ignore conflicting AI-extracted details.</label>
                    <div class="name-fields" data-new>
                        <?php foreach (['first_name' => 'Given name', 'middle_name' => 'Middle name', 'last_name' => 'Family name'] as $key => $label): ?>
                            <label><?= $escape($label) ?><input name="names[<?= $key ?>]" value="<?= $escape($profile[$key] ?? '') ?>" maxlength="100"></label>
                        <?php endforeach; ?>
                    </div>
                    <label data-existing><input type="checkbox" name="fill" value="1" checked> Fill empty applicant fields from these documents</label>
                    <label><input type="checkbox" name="confirmed" value="1" required> I verified that the selected documents belong to this applicant.</label>
                    <button name="action" value="save">Save documents to MIS</button>
                    <div class="attach-progress" data-attach-progress hidden><progress aria-label="Saving documents"></progress><span role="status">Attaching documents to MIS…</span></div>
                </form>
            </section>
        <?php endforeach; ?>
        <?php if ($saved): ?>
            <section class="panel"><h2>Processed documents</h2>
                <?php if (!$reapply): ?><p><a href="<?= $escape($batchUrl(['batch' => $batch, 'reapply' => 1])) ?>#batch-details">Check processed files for more matching applications</a></p><?php endif; ?>
                <ul class="file-list"><?php foreach ($saved as $file):
                    $placements = $destinations[(int)$file['id']] ?? [];
                    $file['created_application'] = in_array(1, array_map('intval', array_column($placements, 'created_application')), true);
                    $status = pcvc_global_document_status($file); ?>
                    <li><a href="?file=<?= (int)$file['id'] ?>"><?= $escape($file['original_name']) ?></a>
                        <span><?= $escape($status['type']) ?> · <?= $status['created'] ? 'Application created' : ($status['state'] === 'duplicate' ? 'Already on file' : 'Attached') ?></span>
                        <span class="action-meta">Uploaded by <?= $escape(pcvc_global_uploaded_by($file)) ?> · <?= $escape($file['uploaded_at']) ?></span>
                        <?php foreach ($placements as $destination): ?>
                            <a href="application-list.php?application=<?= (int)$destination['application_id'] ?>">MIS #<?= (int)$destination['application_id'] ?></a>
                            <span class="action-meta">Filed by <?= $escape(pcvc_global_filed_by($destination)) ?> · <?= $escape($destination['attached_at']) ?></span>
                        <?php endforeach; ?>
                    </li>
                <?php endforeach; ?></ul>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>

<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/company_view_as.php';
require_once __DIR__ . '/helpers/global_document_attach.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$adminId = (int)($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
$manage = $adminId > 0 && pcvc_current_user_is_superadmin($conn) && !pcvc_is_viewing_as_company();
$csrf = $_SESSION['global_document_csrf'] ??= bin2hex(random_bytes(24));
$token = (string)($_GET['token'] ?? '');
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (isset($_GET['file'])) {
    $row = $adminId > 0 ? $conn->execute_query('SELECT * FROM global_document_files WHERE id = ?', [(int)$_GET['file']])->fetch_assoc() : null;
    $allowed = $row && ($manage || ($row['state'] === 'attached' && pcvc_viewer_can_see_application(
        $conn, (int)$row['application_id'], pcvc_application_report_viewer($conn)
    )));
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
    'SELECT id FROM global_document_links WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > NOW()',
    [hash('sha256', $token)]
)->fetch_assoc() : null;
$public = $token !== '';
$batch = (string)($_GET['batch'] ?? '');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'upload') {
        header('Content-Type: application/json; charset=utf-8');
        $batch = (string)($_POST['batch'] ?? '');
        if (!$link || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))
            || ($_SESSION['global_upload_batches'][$batch] ?? null) !== (int)$link['id']) {
            http_response_code(403);
            exit(json_encode(['error' => 'The upload session expired. Reload the link.']));
        }
        session_write_close();
        try {
            set_time_limit(150);
            $id = pcvc_global_store_upload($conn, (int)$link['id'], $batch, $_FILES['document'] ?? []);
            echo json_encode(['ok' => true, 'duplicate' => $id === 0]);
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
    if (!$manage || $public || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Access denied.');
    }
    try {
        if ($action === 'issue') {
            $newToken = bin2hex(random_bytes(32));
            $conn->execute_query('INSERT INTO global_document_links (token_hash, created_by, expires_at) VALUES (?, ?, NOW() + INTERVAL 7 DAY)',
                [hash('sha256', $newToken), $adminId]);
            $_SESSION['global_document_token'] = $newToken;
        } elseif ($action === 'revoke') {
            $conn->execute_query('UPDATE global_document_links SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL', [(int)($_POST['link_id'] ?? 0)]);
            unset($_SESSION['global_document_token']);
        } elseif ($action === 'save') {
            if (($_POST['confirmed'] ?? '') !== '1') {
                throw new DomainException('Confirm that the selected files belong to this applicant.');
            }
            $target = (string)($_POST['target'] ?? '');
            if ($target === 'manual') {
                $ref = trim((string)($_POST['application_ref'] ?? ''));
                $apps = $ref === '' ? [] : $conn->execute_query('SELECT id FROM student_applications WHERE application_id = ? OR id = ? LIMIT 2',
                    [$ref, ctype_digit($ref) ? (int)$ref : 0])->fetch_all(MYSQLI_ASSOC);
                if (count($apps) !== 1) {
                    throw new DomainException('Enter a unique application reference or MIS record ID.');
                }
                $target = (string)$apps[0]['id'];
            }
            [$appId, $count, $duplicates] = pcvc_global_attach($conn, (array)($_POST['ids'] ?? []), $batch,
                $adminId, array_intersect_key((array)($_POST['names'] ?? []), array_flip(['first_name','middle_name','last_name'])),
                $target, (array)($_POST['keys'] ?? []), isset($_POST['fill']));
            $_SESSION['global_document_notice'] = "$count attached to MIS record #$appId. $duplicates already on file.";
        } else {
            throw new DomainException('Choose a valid action.');
        }
        header('Location: global-document-attach.php' . (preg_match('/^[a-f0-9]{32}$/D', $batch) ? '?batch=' . $batch : ''), true, 303);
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
    exit('Superadmin access required.');
}
if ($public) {
    $batch = bin2hex(random_bytes(16));
    $batches = $_SESSION['global_upload_batches'] ?? [];
    $_SESSION['global_upload_batches'] = array_slice($batches, -7, null, true) + [$batch => (int)$link['id']];
}

$notice = $_SESSION['global_document_notice'] ?? '';
unset($_SESSION['global_document_notice']);
$shareToken = !$public ? (string)($_SESSION['global_document_token'] ?? '') : '';
$base = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://')
    . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$shareUrl = $shareToken ? $base . '/global-document-attach.php?token=' . $shareToken : '';

$links = $batches = $groups = $saved = [];
$processing = 0;
if (!$public) {
    $links = $conn->query('SELECT id, expires_at FROM global_document_links WHERE revoked_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 30')->fetch_all(MYSQLI_ASSOC);
    $batches = $conn->query("SELECT batch, COUNT(*) AS total, MAX(uploaded_at) AS latest,
        SUM(state IN ('ready','review','processing')) AS pending FROM global_document_files
        GROUP BY batch ORDER BY latest DESC, MAX(id) DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);
    if (preg_match('/^[a-f0-9]{32}$/D', $batch)) {
        $pending = [];
        foreach ($conn->execute_query('SELECT *, uploaded_at >= NOW() - INTERVAL 10 MINUTE AS in_progress FROM global_document_files WHERE batch = ? ORDER BY id', [$batch]) as $file) {
            if (in_array($file['state'], ['attached', 'duplicate'], true)) {
                $saved[] = $file;
            } elseif ($file['state'] === 'processing' && (int)$file['in_progress'] === 1) {
                ++$processing;
            } else {
                $pending[] = $file;
            }
        }
        $groups = pcvc_global_groups($pending);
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
    <link rel="stylesheet" href="assets/global-document-attach.css">
    <script src="assets/js/global-document-attach.js" defer></script>
</head>
<body>
<main>
    <header class="hero">
        <h1>Global Document Attach</h1>
        <p><?= $public ? 'Upload documents for one or more applicants. The admissions team will review and attach them.' : 'Share one upload link, review applicant groups, and save documents to MIS.' ?></p>
    </header>
    <?php if ($error): ?><p class="message error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($notice && !$public): ?><p class="message" role="status"><?= $escape($notice) ?></p><?php endif; ?>
    <?php if ($public): ?>
        <section class="panel">
            <h2>Upload documents</h2>
            <p>PDF, DOCX, JPG, PNG, or WEBP. Up to 8 MB per file. Gemini reads applicant details and document types.</p>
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
                <button type="submit" disabled>Upload and analyze</button>
            </form>
        </section>
    <?php else: ?>
        <section class="panel">
            <h2>Share an upload link</h2>
            <p>Each link stays active for seven days and accepts up to 120 files.</p>
            <?php if ($shareUrl): ?>
                <label for="share-link">Upload link</label>
                <div class="inline"><input id="share-link" readonly value="<?= $escape($shareUrl) ?>"><button type="button" id="copy-link">Copy link</button></div>
                <p id="copy-status" aria-live="polite"></p>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <button name="action" value="issue">Create upload link</button>
            </form>
            <?php if ($links): ?><details>
                <summary>Active links (<?= count($links) ?>)</summary>
                <?php foreach ($links as $active): ?>
                    <form class="link-row" method="post">
                        <span>Link #<?= (int)$active['id'] ?> · expires <?= $escape($active['expires_at']) ?></span>
                        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                        <input type="hidden" name="link_id" value="<?= (int)$active['id'] ?>">
                        <button class="secondary" name="action" value="revoke">Revoke</button>
                    </form>
                <?php endforeach; ?>
            </details><?php endif; ?>
        </section>
        <section class="panel">
            <div class="link-row"><h2>Upload batches</h2><a href="<?= $escape($batch ? '?batch=' . rawurlencode($batch) : 'global-document-attach.php') ?>">Refresh</a></div>
            <?php if (!$batches): ?><p>No documents uploaded yet.</p><?php endif; ?>
            <div class="batch-list">
            <?php foreach ($batches as $item): ?>
                <a class="batch<?= $batch === $item['batch'] ? ' selected' : '' ?>" href="?batch=<?= $escape($item['batch']) ?>">
                    <strong><?= $escape($item['latest']) ?></strong><span><?= (int)$item['total'] ?> files · <?= (int)$item['pending'] ?> pending</span>
                </a>
            <?php endforeach; ?>
            </div>
        </section>
        <?php if ($processing): ?><p class="message"><?= $processing ?> still processing. Refresh to check for updates.</p><?php endif; ?>
        <?php foreach ($groups as $group):
            $profile = $group['profile'];
            $name = pcvc_global_full_name($profile);
            $candidates = pcvc_global_candidates($conn, $profile);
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
                                <option value="other">Supporting document</option>
                                <?php foreach ($types as $key => $type): ?>
                                    <option value="<?= $escape($key) ?>" <?= $file['key'] === $key ? 'selected' : '' ?>><?= $escape($type['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($file['owner'] !== 'single'): ?><p class="file-warning">Gemini could not identify a single applicant. Open the file and verify who it belongs to.</p><?php endif; ?>
                    <?php endforeach; ?>
                    <label>Application
                        <select name="target" required>
                            <option value="">Choose an application</option>
                            <?php foreach ($candidates as $candidate):
                                $conflict = pcvc_global_identity_conflicts($candidate, $profile); ?>
                                <option value="<?= (int)$candidate['id'] ?>" <?= $conflict ? 'disabled' : (count($candidates) === 1 && !$group['conflict'] ? 'selected' : '') ?>>
                                    <?= $escape(pcvc_global_full_name($candidate) . ' · ' . ($candidate['application_id'] ?: '#' . $candidate['id'])
                                        . ($candidate['email'] ? ' · ' . $candidate['email'] : '') . ($conflict ? ' · identity conflict' : '')) ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="manual">Use another application reference or record ID</option>
                            <option value="new" <?= $prefillNew ? 'selected' : '' ?>>Create an application and add study choices later</option>
                        </select>
                    </label>
                    <label data-manual>Application reference or MIS record ID<input name="application_ref" maxlength="100"></label>
                    <div class="name-fields" data-new>
                        <?php foreach (['first_name' => 'Given name', 'middle_name' => 'Middle name', 'last_name' => 'Family name'] as $key => $label): ?>
                            <label><?= $escape($label) ?><input name="names[<?= $key ?>]" value="<?= $escape($profile[$key] ?? '') ?>" maxlength="100"></label>
                        <?php endforeach; ?>
                    </div>
                    <label data-existing><input type="checkbox" name="fill" value="1" checked> Fill empty applicant fields from these documents</label>
                    <label><input type="checkbox" name="confirmed" value="1" required> I verified that the selected documents belong to this applicant.</label>
                    <button name="action" value="save">Save documents to MIS</button>
                </form>
            </section>
        <?php endforeach; ?>
        <?php if ($saved): ?>
            <section class="panel"><h2>Processed documents</h2>
                <ul class="file-list"><?php foreach ($saved as $file): ?>
                    <li><span><?= $escape($file['original_name']) ?></span><span><?= $file['state'] === 'duplicate' ? 'Already on file' : 'Attached' ?> · MIS #<?= (int)$file['application_id'] ?></span></li>
                <?php endforeach; ?></ul>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>

<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/edu_mandate_review.php';
$viewer = pcvc_application_report_viewer($conn);
if (!edu_mandate_can_review($viewer)) {
    http_response_code(403);
    exit('Admissions staff access required.');
}
$canApprove = pcvc_is_superadmin_role($viewer['role']) || pcvc_is_admission_manager_role($viewer['role']);
$_SESSION['edu_mandate_review_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['edu_mandate_review_token'];
$notice = $_SESSION['edu_mandate_review_notice'] ?? '';
unset($_SESSION['edu_mandate_review_notice']);

$statuses = ['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];
$status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : 'all';
$search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 180) : '';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$pageUrl = static fn(string $filter, int $number = 1): string => 'edu-mandate-applications.php?' . http_build_query([
    'status' => $filter, 'q' => $search, 'page' => $number,
]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['token'] ?? null;
    if (!$canApprove || !is_string($postedToken) || !hash_equals($token, $postedToken)) {
        http_response_code(403);
        exit('Refresh the page and sign in as an admissions reviewer.');
    }
    $action = $_POST['action'] ?? '';
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $entered = $_POST['recipients'] ?? '';
    session_write_close();
    try {
        if ($action === 'save_recipients') {
            if (is_array($entered) && count(array_filter($entered, 'is_string')) === count($entered)) {
                $entered = implode(',', $entered);
            }
            if (!is_string($entered)) {
                throw new InvalidArgumentException('Enter valid approval recipient addresses.');
            }
            $recipients = edu_mandate_recipients($entered, true);
            $stmt = $conn->prepare(
                'INSERT INTO edu_mandate_settings (id, approval_recipients) VALUES (1, ?)
                 ON DUPLICATE KEY UPDATE approval_recipients = VALUES(approval_recipients)'
            );
            $stmt->execute([json_encode($recipients, JSON_THROW_ON_ERROR)]);
            $notice = 'Approval email defaults saved.';
        } elseif ($id && in_array($action, ['approve', 'reject', 'retry'], true)) {
            $entered = is_string($entered) ? trim($entered) : '';
            $recipients = $action === 'approve'
                ? ($entered === '' ? edu_mandate_approval_defaults($conn) : edu_mandate_recipients($entered)) : [];
            $notice = edu_mandate_review($conn, $id, $viewer['id'], $action, $recipients);
        } else {
            $notice = 'Choose a valid application action.';
        }
    } catch (InvalidArgumentException $error) {
        $notice = $error->getMessage();
    } catch (Throwable $error) {
        error_log('EDU Mandate review failed (' . $error->getCode() . ')');
        $notice = 'The action could not be completed. Refresh the list and try again.';
    }
    session_start();
    $_SESSION['edu_mandate_review_notice'] = $notice;
    header('Location: ' . $pageUrl($status, $page), true, 303);
    exit;
}
session_write_close();

if (isset($_GET['attachment']) || isset($_GET['document'])) {
    $filename = '';
    $kind = '';
    if (isset($_GET['attachment'])) {
        $id = filter_var($_GET['attachment'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id) {
            $stmt = $conn->prepare('SELECT kind, filename FROM edu_mandate_documents WHERE id = ?');
            $stmt->execute([$id]);
            $document = $stmt->get_result()->fetch_assoc();
            $filename = $document['filename'] ?? '';
            $kind = $document['kind'] ?? '';
        }
    } else {
        $id = filter_var($_GET['document'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $kind = $_GET['kind'] ?? '';
        if ($id && in_array($kind, ['identity_file', 'academic_file'], true)) {
            $stmt = $conn->prepare('SELECT identity_file, academic_file FROM edu_mandate_applications WHERE id = ?');
            $stmt->execute([$id]);
            $filename = $stmt->get_result()->fetch_assoc()[$kind] ?? '';
        }
    }
    $path = edu_mandate_document_path($filename);
    if ($path === null || !is_string($kind) || !isset(EDU_MANDATE_DOCUMENTS[$kind])) {
        http_response_code(404);
        exit('Document not found.');
    }
    $extension = pathinfo($filename, PATHINFO_EXTENSION);
    $downloadName = str_replace('_', '-', $kind) . '.' . $extension;
    header('Content-Type: ' . EDU_MANDATE_FILE_TYPES[$extension]);
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (isset($_GET['pdf'])) {
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $application = $id ? edu_mandate_application($conn, $id) : null;
    if (!$application) {
        http_response_code(404);
        exit('Application not found.');
    }
    $documents = edu_mandate_document_groups($conn, [$application])[$id] ?? [];
    $pdf = edu_mandate_application_pdf($application, $documents);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $application['reference_id'] . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
}

$defaultRecipients = edu_mandate_approval_defaults($conn);
$like = '%' . $search . '%';
$offset = ($page - 1) * 50;
$stmt = $conn->prepare(
    "SELECT a.*, p.title, p.study_level, p.campus, i.name AS institution, i.country
     FROM edu_mandate_applications a
     INNER JOIN edu_mandate_programs p ON p.id = a.program_id
     INNER JOIN edu_mandate_institutions i ON i.id = p.institution_id
     WHERE (? = 'all' OR a.status = ?) AND (a.full_name LIKE ? OR a.email LIKE ? OR a.reference_id LIKE ?)
     ORDER BY a.id DESC LIMIT 51 OFFSET {$offset}"
);
$stmt->execute([$status, $status, $like, $like, $like]);
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$hasNext = count($rows) > 50;
if ($hasNext) {
    array_pop($rows);
}
$documentGroups = edu_mandate_document_groups($conn, $rows);
$publicLink = 'https://mis.visaconsultantcanada.com/edu-mandate.php';
$h = 'edu_mandate_html';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EDU Mandate Applications</title>
<link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
<link rel="stylesheet" href="assets/edu-mandate/review.css?v=2">
</head>
<body>
<main class="mandate-shell review-shell">
    <header class="review-header">
        <h1>EDU Mandate Applications</h1>
        <a href="edu-mandate.php" target="_blank" rel="noopener" class="button secondary">Open student form</a>
    </header>
    <section class="panel review-settings" aria-labelledby="share-label">
        <h2 id="share-label">Share the application</h2>
        <div class="inline-controls">
            <input id="public-link" aria-labelledby="share-label" value="<?= $h($publicLink) ?>" readonly>
            <button type="button" id="copy-link" class="button secondary">Copy link</button>
        </div>
        <p class="hint" id="copy-status" role="status"></p>
    </section>
    <?php if ($canApprove): ?>
    <section class="panel review-settings" aria-labelledby="approval-label">
        <h2 id="approval-label">Approval email defaults</h2>
        <form id="recipient-defaults" method="post" action="<?= $h($pageUrl($status, $page)) ?>">
            <input type="hidden" name="token" value="<?= $h($token) ?>">
            <input type="hidden" name="action" value="save_recipients">
            <p class="hint" id="recipient-description">Recipients of the approved PDF and documents. <?= $h(EDU_MANDATE_APPROVAL_CC) ?> receives a copy.</p>
            <div id="recipient-list" class="recipient-list" aria-describedby="recipient-description">
                <?php foreach ($defaultRecipients as $email): ?>
                    <div class="recipient-row">
                        <input type="email" name="recipients[]" maxlength="254" aria-label="Default approval recipient" value="<?= $h($email) ?>" required>
                        <button type="button" class="button secondary" data-remove-email>Remove</button>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="hint" id="no-default-recipients" role="status" <?= $defaultRecipients !== [] ? 'hidden' : '' ?>>Enter a recipient when you approve an application.</p>
            <div class="recipient-actions">
                <button type="button" id="add-recipient" class="button secondary">Add email</button>
                <button class="button" type="submit">Save defaults</button>
            </div>
        </form>
        <template id="recipient-template">
            <div class="recipient-row">
                <input type="email" name="recipients[]" maxlength="254" aria-label="Default approval recipient" placeholder="name@example.com" required>
                <button type="button" class="button secondary" data-remove-email>Remove</button>
            </div>
        </template>
    </section>
    <?php endif; ?>
    <?php if ($notice !== ''): ?><p class="panel review-notice" role="status"><?= $h($notice) ?></p><?php endif; ?>
    <div class="review-tools">
        <nav aria-label="Filter by application status">
            <?php foreach ($statuses as $value => $label): ?>
                <a class="filter<?= $status === $value ? ' active' : '' ?>" <?= $status === $value ? 'aria-current="page"' : '' ?> href="<?= $h($pageUrl($value)) ?>"><?= $h($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <form method="get" class="inline-controls" role="search">
            <input type="hidden" name="status" value="<?= $h($status) ?>">
            <input type="search" aria-label="Search applications" name="q" placeholder="Name, email, or reference" value="<?= $h($search) ?>">
            <button class="button secondary">Search</button>
        </form>
    </div>
    <div class="review-table">
    <table>
        <thead><tr><th scope="col">Student</th><th scope="col">Study choice</th><th scope="col">Documents</th><th scope="col">Status</th><?php if ($canApprove): ?><th scope="col">Actions</th><?php endif; ?></tr></thead>
        <tbody>
        <?php if ($rows === []): ?><tr><td colspan="<?= $canApprove ? 5 : 4 ?>">No applications found.</td></tr><?php endif; ?>
        <?php foreach ($rows as $row): $id = (int) $row['id']; $documents = $documentGroups[$id] ?? []; ?>
            <tr>
                <td data-label="Student"><strong><?= $h($row['full_name']) ?></strong><br>
                    <?= $h($row['email']) ?><br><?= $h($row['phone']) ?><br>
                    <small><?= $h($row['reference_id']) ?><br><?= $h($row['created_at']) ?> UTC</small>
                </td>
                <td data-label="Study choice"><strong><?= $h($row['title']) ?></strong><br>
                    <?= $h(implode(' · ', array_filter([$row['institution'], $row['country'], $row['campus']]))) ?>
                    <?php if ($row['specialization'] !== ''): ?><br><?= $h($row['specialization']) ?><?php endif; ?>
                </td>
                <td data-label="Documents">
                    <a class="document-link" href="?pdf=<?= $id ?>" target="_blank" rel="noopener">View application PDF</a>
                    <?php $documentCounts = []; foreach ($documents as $document):
                        $kind = $document['kind'];
                        $documentCounts[$kind] = ($documentCounts[$kind] ?? 0) + 1;
                        $url = $document['id'] === null ? '?document=' . $id . '&kind=' . $kind : '?attachment=' . (int) $document['id'];
                    ?>
                        <a class="document-link" href="<?= $h($url) ?>"><?= $h(EDU_MANDATE_DOCUMENTS[$kind][0]) ?><?= $documentCounts[$kind] > 1 ? ' ' . $documentCounts[$kind] : '' ?></a>
                    <?php endforeach; ?>
                </td>
                <td data-label="Status"><span class="review-status <?= $h($row['status']) ?>"><?= $h($statuses[$row['status']]) ?></span>
                    <?php if ($row['status'] === 'approved'): ?>
                        <small class="delivery"><?= $row['emailed_at'] ? 'Email sent' : 'Delivery pending' ?></small>
                        <?php if ($canApprove): ?><small class="delivery-address"><?= $h(implode(', ', json_decode($row['approval_recipients'], true, 512, JSON_THROW_ON_ERROR))) ?></small><?php endif; ?>
                    <?php endif; ?>
                </td>
                <?php if ($canApprove): ?>
                <td data-label="Actions">
                    <?php if ($row['status'] === 'pending' || ($row['status'] === 'approved' && !$row['emailed_at'])): ?>
                        <form method="post" action="<?= $h($pageUrl($status, $page)) ?>" class="review-actions">
                            <input type="hidden" name="token" value="<?= $h($token) ?>">
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <?php if ($row['status'] === 'pending'): ?>
                                <details>
                                    <summary>Choose recipients</summary>
                                    <label for="recipients-<?= $id ?>" class="hint">Approval email for this application</label>
                                    <input id="recipients-<?= $id ?>" name="recipients" maxlength="1280" placeholder="<?= $h(implode(', ', $defaultRecipients)) ?>">
                                </details>
                                <button class="button small" name="action" value="approve">Approve &amp; email</button>
                                <button class="button secondary small" name="action" value="reject">Reject</button>
                            <?php else: ?>
                                <button class="button secondary small" name="action" value="retry">Retry email</button>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <nav class="paging" aria-label="Pages">
        <?php if ($page > 1): ?><a class="button secondary small" href="<?= $h($pageUrl($status, $page - 1)) ?>">Previous page</a><?php endif; ?>
        <?php if ($hasNext): ?><a class="button secondary small" href="<?= $h($pageUrl($status, $page + 1)) ?>">Next page</a><?php endif; ?>
    </nav>
</main>
<script>
const link = document.getElementById('public-link');
const copyStatus = document.getElementById('copy-status');
document.getElementById('copy-link').addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(link.value);
        copyStatus.textContent = 'Link copied.';
    } catch {
        link.focus();
        link.select();
        copyStatus.textContent = 'Select and copy the link.';
    }
});
const recipients = document.getElementById('recipient-list');
if (recipients) {
    const add = document.getElementById('add-recipient');
    const empty = document.getElementById('no-default-recipients');
    function updateRecipientControls() {
        add.disabled = recipients.children.length >= 5;
        empty.hidden = recipients.children.length > 0;
    }
    add.addEventListener('click', () => {
        const row = document.getElementById('recipient-template').content.firstElementChild.cloneNode(true);
        recipients.append(row);
        row.querySelector('input').focus();
        updateRecipientControls();
    });
    recipients.addEventListener('click', event => {
        const button = event.target.closest('[data-remove-email]');
        if (!button) return;
        const row = button.closest('.recipient-row');
        const next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        updateRecipientControls();
        (next?.querySelector('input') || add).focus();
    });
    updateRecipientControls();
}
</script>
</body>
</html>

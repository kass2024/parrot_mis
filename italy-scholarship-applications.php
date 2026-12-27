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
require_once __DIR__ . '/helpers/italy_scholarship_review.php';

$viewer = italy_scholarship_staff($conn);
$canApprove = pcvc_is_superadmin_role($viewer['role']) || pcvc_is_admission_manager_role($viewer['role']);
$_SESSION['italy_scholarship_review_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['italy_scholarship_review_csrf'];
$flash = $_SESSION['italy_scholarship_review_flash'] ?? [];
unset($_SESSION['italy_scholarship_review_flash']);
$lastInvite = $_SESSION['italy_scholarship_last_invite'] ?? '';

$statuses = ['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];
$filter = italy_scholarship_text($_GET, 'status');
$status = isset($statuses[$filter]) ? $filter : 'all';
$search = mb_substr(italy_scholarship_text($_GET, 'q'), 0, 180);
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$url = static fn(string $filter, int $number = 1): string => 'italy-scholarship-applications.php?' . http_build_query([
    'status' => $filter, 'q' => $search, 'page' => $number,
]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, italy_scholarship_text($_POST, 'csrf'))) {
        http_response_code(403);
        exit('Your session expired. Refresh the page and try again.');
    }
    $action = italy_scholarship_text($_POST, 'action');
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    session_write_close();
    $flash = [];
    $newInvite = '';
    try {
        if ($action === 'invite') {
            $label = italy_scholarship_text($_POST, 'label');
            if (!mb_check_encoding($label, 'UTF-8') || mb_strlen($label) > 160) {
                throw new InvalidArgumentException('Enter a label of up to 160 characters.');
            }
            $token = bin2hex(random_bytes(32));
            $conn->execute_query(
                'INSERT INTO italy_scholarship_invites (token_hash, label, created_by, expires_at)
                 VALUES (?, ?, ?, NOW() + INTERVAL 30 DAY)',
                [hash('sha256', $token), $label, $viewer['id']]
            );
            $newInvite = $token;
            $flash['message'] = 'Private link created. Copy it and send it to one applicant.';
        } elseif ($id && $action === 'revoke') {
            $conn->execute_query(
                'UPDATE italy_scholarship_invites i LEFT JOIN italy_scholarship_applications a ON a.invite_id = i.id
                 SET i.revoked_at = NOW() WHERE i.id = ? AND i.revoked_at IS NULL AND a.id IS NULL
                 AND (i.created_by = ? OR ? = 1)',
                [$id, $viewer['id'], (int) $canApprove]
            );
            $flash['message'] = $conn->affected_rows ? 'Private link revoked.' : 'This private link is unavailable.';
        } elseif ($canApprove && in_array($action, ['save_default', 'remove_default'], true)) {
            $phone = $action === 'save_default' ? italy_scholarship_approval_phone(italy_scholarship_text($_POST, 'phone')) : null;
            $conn->execute_query(
                'INSERT INTO italy_scholarship_settings (id, approval_phone) VALUES (1, ?)
                 ON DUPLICATE KEY UPDATE approval_phone = VALUES(approval_phone)',
                [$phone]
            );
            $flash['message'] = $phone === null ? 'Approval WhatsApp default removed.' : 'Approval WhatsApp default saved.';
        } elseif ($canApprove && $id && in_array($action, ['approve', 'reject', 'retry'], true)) {
            $flash['message'] = italy_scholarship_review($conn, $id, $viewer['id'], $action, italy_scholarship_text($_POST, 'phone'));
        } else {
            http_response_code(403);
            exit('Admissions reviewer access required.');
        }
    } catch (InvalidArgumentException $exception) {
        $flash['message'] = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Italy Scholarship review failed (' . $exception->getCode() . ')');
        $flash['message'] = 'The action could not be completed. Refresh the page and try again.';
    }
    session_start();
    $_SESSION['italy_scholarship_review_flash'] = $flash;
    if ($newInvite !== '') {
        $_SESSION['italy_scholarship_last_invite'] = $newInvite;
    }
    header('Location: ' . $url($status, $page), true, 303);
    exit;
}
session_write_close();

if (isset($_GET['pdf'])) {
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $row = $id ? italy_scholarship_application($conn, $id) : null;
    if (!$row) {
        http_response_code(404);
        exit('Application not found.');
    }
    $file = italy_scholarship_temp();
    try {
        italy_scholarship_write_pdf($conn, $row, $file);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $row['reference_id'] . '.pdf"');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
    } catch (Throwable $exception) {
        error_log('Italy Scholarship PDF failed for application ' . $id . ' (' . $exception->getCode() . ')');
        http_response_code(500);
        echo 'The application PDF could not be prepared.';
    } finally {
        unlink($file);
    }
    exit;
}

$like = '%' . $search . '%';
$offset = ($page - 1) * 50;
$rows = $conn->execute_query(
    "SELECT * FROM italy_scholarship_applications
     WHERE (? = 'all' OR status = ?) AND (full_name LIKE ? OR email LIKE ? OR reference_id LIKE ?)
     ORDER BY id DESC LIMIT 51 OFFSET {$offset}",
    [$status, $status, $like, $like, $like]
)->fetch_all(MYSQLI_ASSOC);
$hasNext = count($rows) > 50;
if ($hasNext) {
    array_pop($rows);
}
$invites = $conn->execute_query(
    'SELECT i.id, i.label, i.expires_at, a.reference_id
     FROM italy_scholarship_invites i LEFT JOIN italy_scholarship_applications a ON a.invite_id = i.id
     WHERE i.revoked_at IS NULL AND (i.expires_at > NOW() OR a.id IS NOT NULL) AND (i.created_by = ? OR ? = 1)
     ORDER BY i.id DESC LIMIT 25',
    [$viewer['id'], (int) $canApprove]
)->fetch_all(MYSQLI_ASSOC);
$shareInvite = italy_scholarship_invite($conn, $lastInvite);
$shareUrl = $shareInvite && $shareInvite['active'] && $shareInvite['reference_id'] === null
    ? 'italy-scholarship-application.php?t=' . $lastInvite : '';
$defaultPhone = $canApprove
    ? ($conn->query('SELECT approval_phone FROM italy_scholarship_settings WHERE id = 1')->fetch_row()[0] ?? null)
    : null;
$h = 'edu_mandate_html';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= ITALY_SCHOLARSHIP_TITLE ?></title>
<link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
<link rel="stylesheet" href="assets/edu-mandate/review.css?v=2">
</head>
<body>
<main class="mandate-shell review-shell">
    <header class="review-header">
        <h1>Italy Scholarship Applications</h1>
        <a href="italy-scholarship-application.php?staff=1" target="_blank" rel="noopener" class="button secondary">Open student form</a>
    </header>
    <?php if (isset($flash['message'])): ?><p class="panel review-notice" role="status"><?= $h($flash['message']) ?></p><?php endif; ?>
    <section class="panel review-settings" aria-labelledby="invite-title">
        <h2 id="invite-title">Share the application</h2>
        <p class="hint">Each link accepts one application and expires after 30 days.</p>
        <?php if ($shareUrl !== ''): ?>
            <label for="private-link">Private application link</label>
            <div class="inline-controls">
                <input id="private-link" value="<?= $h($shareUrl) ?>" readonly>
                <button type="button" id="copy-link" class="button secondary">Copy link</button>
            </div>
            <p id="copy-status" class="hint" role="status"></p>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
            <label for="invite-label">Applicant label <span class="optional">Optional</span></label>
            <div class="inline-controls">
                <input id="invite-label" name="label" maxlength="160" placeholder="Name or reference">
                <button class="button" name="action" value="invite">Create private link</button>
            </div>
        </form>
        <?php if ($invites): ?>
            <details>
                <summary>Recent links</summary>
                <ul>
                <?php foreach ($invites as $invite): ?>
                    <li>
                        <?= $h($invite['label'] ?: 'Private link') ?> · <?= $invite['reference_id'] ? 'Used · ' . $h($invite['reference_id']) : 'Expires ' . $h(substr($invite['expires_at'], 0, 10)) ?>
                        <?php if (!$invite['reference_id']): ?>
                        <form method="post" style="display:inline">
                            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="id" value="<?= (int) $invite['id'] ?>">
                            <button class="button secondary small" name="action" value="revoke">Revoke</button>
                        </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </section>

    <?php if ($canApprove): ?>
    <section class="panel review-settings" aria-labelledby="approval-default-title">
        <h2 id="approval-default-title">Approval WhatsApp default</h2>
        <p class="hint">This number is prefilled when you approve an application. You can change it for that application.</p>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
            <div class="recipient-list">
                <div class="recipient-row">
                    <input type="tel" name="phone" aria-label="Default approval WhatsApp number" placeholder="+ country code and number"
                        maxlength="27" value="<?= $h($defaultPhone === null ? '' : '+' . $defaultPhone) ?>" required>
                    <?php if ($defaultPhone !== null): ?>
                        <button class="button secondary" name="action" value="remove_default" formnovalidate>Remove</button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="recipient-actions">
                <button class="button" name="action" value="save_default">Save default</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="panel" aria-labelledby="applications-title">
        <h2 id="applications-title">Applications</h2>
        <div class="review-tools">
            <nav aria-label="Filter by application status">
                <?php foreach ($statuses as $value => $label): ?>
                    <a class="filter<?= $status === $value ? ' active' : '' ?>" <?= $status === $value ? 'aria-current="page"' : '' ?> href="<?= $h($url($value)) ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
            <form method="get" class="inline-controls">
                <input type="hidden" name="status" value="<?= $h($status) ?>">
                <input type="search" name="q" aria-label="Search applications" placeholder="Name, email, or reference" value="<?= $h($search) ?>">
                <button class="button secondary">Search</button>
            </form>
        </div>
        <?php if (!$rows): ?>
            <p class="hint">No applications found.</p>
        <?php else: ?>
        <div class="review-table"><table>
            <thead><tr><th scope="col">Applicant</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col">Application</th><?php if ($canApprove): ?><th scope="col">Actions</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): $id = (int) $row['id']; ?>
                <tr>
                    <td data-label="Applicant"><strong><?= $h($row['full_name']) ?></strong><br><?= $h($row['email']) ?><br><small><?= $h($row['reference_id']) ?></small></td>
                    <td data-label="Submitted"><?= $h($row['created_at']) ?></td>
                    <td data-label="Status">
                        <span class="review-status <?= $h($row['status']) ?>"><?= $statuses[$row['status']] ?></span>
                        <?php if ($row['status'] === 'approved'): ?>
                            <small class="delivery"><?= $row['whatsapp_sent_at'] ? 'WhatsApp sent' : 'WhatsApp delivery pending' ?></small>
                            <?php if ($canApprove): ?><small class="delivery-address">+<?= $h((string) $row['approval_phone']) ?></small><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td data-label="Application"><a href="?pdf=<?= $id ?>" target="_blank" rel="noopener">View PDF and documents</a></td>
                    <?php if ($canApprove): ?>
                    <td data-label="Actions">
                        <?php if ($row['status'] === 'pending' || ($row['status'] === 'approved' && !$row['whatsapp_sent_at'])): ?>
                        <form method="post" class="review-actions">
                            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <?php if ($row['status'] === 'pending'): ?>
                                <label for="approval-<?= $id ?>">Approval WhatsApp number</label>
                                <input id="approval-<?= $id ?>" name="phone" type="tel" placeholder="+ country code and number" maxlength="27"
                                    value="<?= $h($defaultPhone === null ? '' : '+' . $defaultPhone) ?>" required>
                                <button class="button small" name="action" value="approve">Approve &amp; send</button>
                                <button class="button secondary small" name="action" value="reject" formnovalidate>Reject</button>
                            <?php else: ?>
                                <button class="button secondary small" name="action" value="retry">Retry WhatsApp</button>
                            <?php endif; ?>
                        </form>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
        <nav class="paging" aria-label="Application pages">
            <?php if ($page > 1): ?><a class="button secondary small" href="<?= $h($url($status, $page - 1)) ?>">Previous page</a><?php endif; ?>
            <?php if ($hasNext): ?><a class="button secondary small" href="<?= $h($url($status, $page + 1)) ?>">Next page</a><?php endif; ?>
        </nav>
    </section>
</main>
<script>
    const field = document.getElementById('private-link');
    if (field) {
        field.value = new URL(field.value, window.location.href).href;
    }
    document.getElementById('copy-link')?.addEventListener('click', async () => {
        const status = document.getElementById('copy-status');
        try {
            await navigator.clipboard.writeText(field.value);
            status.textContent = 'Link copied.';
        } catch (error) {
            field.select();
            status.textContent = 'Copy the selected link.';
        }
    });
</script>
</body>
</html>

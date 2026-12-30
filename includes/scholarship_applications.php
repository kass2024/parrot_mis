<?php
declare(strict_types=1);

if (!defined('PCVC_SCHOLARSHIP_COUNTRY')) {
    http_response_code(404);
    exit;
}
session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/helpers/scholarship_review.php';

$program = scholarship_program(PCVC_SCHOLARSHIP_COUNTRY);
$prefix = $program['tables'];
$viewer = scholarship_staff($conn);
$canApprove = pcvc_is_superadmin_role($viewer['role']) || pcvc_is_admission_manager_role($viewer['role']);
$_SESSION[$prefix . '_review_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION[$prefix . '_review_csrf'];
$flash = $_SESSION[$prefix . '_review_flash'] ?? [];
unset($_SESSION[$prefix . '_review_flash']);
$lastInvite = $_SESSION[$prefix . '_last_invite'] ?? '';

$statuses = ['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'];
$filter = scholarship_text($_GET, 'status');
$status = isset($statuses[$filter]) ? $filter : 'all';
$search = mb_substr(scholarship_text($_GET, 'q'), 0, 180);
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$url = static fn(string $filter, int $number = 1): string => $program['route'] . '-applications.php?' . http_build_query([
    'status' => $filter, 'q' => $search, 'page' => $number,
]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, scholarship_text($_POST, 'csrf'))) {
        http_response_code(403);
        exit('Your session expired. Refresh the page and try again.');
    }
    $action = scholarship_text($_POST, 'action');
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    session_write_close();
    $flash = [];
    $newInvite = '';
    try {
        if ($action === 'invite') {
            $label = scholarship_text($_POST, 'label');
            if (!mb_check_encoding($label, 'UTF-8') || mb_strlen($label) > 160) {
                throw new InvalidArgumentException('Enter a label of up to 160 characters.');
            }
            $token = bin2hex(random_bytes(32));
            $conn->execute_query(
                "INSERT INTO {$prefix}_invites (token_hash, label, created_by, expires_at)
                 VALUES (?, ?, ?, NOW() + INTERVAL 30 DAY)",
                [hash('sha256', $token), $label, $viewer['id']]
            );
            $newInvite = $token;
            $flash['message'] = 'Private link created. Copy it and send it to one applicant.';
        } elseif ($id && $action === 'revoke') {
            $conn->execute_query(
                "UPDATE {$prefix}_invites i LEFT JOIN {$prefix}_applications a ON a.invite_id = i.id
                 SET i.revoked_at = NOW() WHERE i.id = ? AND i.revoked_at IS NULL AND a.id IS NULL
                 AND (i.created_by = ? OR ? = 1)",
                [$id, $viewer['id'], (int) $canApprove]
            );
            $flash['message'] = $conn->affected_rows ? 'Private link revoked.' : 'This private link is unavailable.';
        } elseif ($canApprove && $action === 'save_defaults') {
            $entered = $_POST['recipients'] ?? [];
            if (!is_array($entered) || count($entered) !== count(array_filter($entered, 'is_string'))) {
                throw new InvalidArgumentException('Enter valid approval recipient addresses.');
            }
            $recipients = edu_mandate_recipients(implode(',', $entered), true, false);
            $conn->execute_query(
                "INSERT INTO {$prefix}_settings (id, approval_recipients) VALUES (1, ?)
                 ON DUPLICATE KEY UPDATE approval_recipients = VALUES(approval_recipients)",
                [json_encode($recipients, JSON_THROW_ON_ERROR)]
            );
            $flash['message'] = 'Approval email defaults saved.';
        } elseif ($canApprove && $id && in_array($action, ['approve', 'reject', 'retry'], true)) {
            $recipients = [];
            if ($action === 'approve') {
                $entered = scholarship_text($_POST, 'recipients');
                $recipients = $entered === '' ? scholarship_default_recipients($program, $conn)
                    : edu_mandate_recipients($entered, false, false);
            }
            $flash['message'] = scholarship_review($program, $conn, $id, $viewer['id'], $action, $recipients);
        } else {
            http_response_code(403);
            exit('Admissions reviewer access required.');
        }
    } catch (InvalidArgumentException $exception) {
        $flash['message'] = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log($program['name'] . ' review failed (' . $exception->getCode() . ')');
        $flash['message'] = 'The action could not be completed. Refresh the page and try again.';
    }
    session_start();
    $_SESSION[$prefix . '_review_flash'] = $flash;
    if ($newInvite !== '') {
        $_SESSION[$prefix . '_last_invite'] = $newInvite;
    }
    header('Location: ' . $url($status, $page), true, 303);
    exit;
}
session_write_close();

if (isset($_GET['pdf'])) {
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $row = $id ? scholarship_application($program, $conn, $id) : null;
    if (!$row) {
        http_response_code(404);
        exit('Application not found.');
    }
    $file = scholarship_temp($program);
    try {
        scholarship_write_pdf($program, $conn, $row, $file);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $row['reference_id'] . '.pdf"');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
    } catch (Throwable $exception) {
        error_log($program['name'] . ' PDF failed for application ' . $id . ' (' . $exception->getCode() . ')');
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
    "SELECT * FROM {$prefix}_applications
     WHERE (? = 'all' OR status = ?) AND (full_name LIKE ? OR email LIKE ? OR reference_id LIKE ?)
     ORDER BY id DESC LIMIT 51 OFFSET {$offset}",
    [$status, $status, $like, $like, $like]
)->fetch_all(MYSQLI_ASSOC);
$hasNext = count($rows) > 50;
if ($hasNext) {
    array_pop($rows);
}
$invites = $conn->execute_query(
    "SELECT i.id, i.label, i.expires_at, a.reference_id
     FROM {$prefix}_invites i LEFT JOIN {$prefix}_applications a ON a.invite_id = i.id
     WHERE i.revoked_at IS NULL AND (i.expires_at > NOW() OR a.id IS NOT NULL) AND (i.created_by = ? OR ? = 1)
     ORDER BY i.id DESC LIMIT 25",
    [$viewer['id'], (int) $canApprove]
)->fetch_all(MYSQLI_ASSOC);
$shareInvite = scholarship_invite($program, $conn, $lastInvite);
$privateUrl = $shareInvite && $shareInvite['active'] && $shareInvite['reference_id'] === null
    ? $program['route'] . '-application.php?t=' . $lastInvite : '';
$applicationUrl = $program['route'] . '-application.php';
$publicForm = $program['country'] === 'italy';
$shareUrl = $publicForm ? $applicationUrl : $applicationUrl . '?share=' . scholarship_shared_token($program, $conn, true);
$defaultRecipients = $canApprove ? scholarship_default_recipients($program, $conn) : [];
$h = 'edu_mandate_html';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($program['title']) ?></title>
<link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
<link rel="stylesheet" href="assets/edu-mandate/review.css?v=2">
</head>
<body>
<main class="mandate-shell review-shell">
    <header class="review-header">
        <h1><?= $h($program['name']) ?> Applications</h1>
        <a href="<?= $h($publicForm ? $applicationUrl : $applicationUrl . '?staff=1') ?>"
            target="_blank" rel="noopener" class="button secondary">Open student form</a>
    </header>
    <?php if (isset($flash['message'])): ?><p class="panel review-notice" role="status"><?= $h($flash['message']) ?></p><?php endif; ?>
    <section class="panel review-settings" aria-labelledby="invite-title">
        <h2 id="invite-title">Share the application</h2>
        <div class="inline-controls">
            <input id="application-link" aria-labelledby="invite-title" value="<?= $h($shareUrl) ?>" readonly>
            <button type="button" class="button secondary" data-copy-link="application-link">Copy link</button>
        </div>
        <p id="copy-status" class="hint" role="status"></p>
        <p class="hint"><?= $publicForm ? 'Applicants can use this form without signing in.' : 'Use the shared application link for multiple applicants.' ?>
            A private one-time link expires after 30 days.</p>
        <?php if ($privateUrl !== ''): ?>
            <label for="private-link">Private application link</label>
            <div class="inline-controls">
                <input id="private-link" value="<?= $h($privateUrl) ?>" readonly>
                <button type="button" class="button secondary" data-copy-link="private-link">Copy private link</button>
            </div>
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
        <h2 id="approval-default-title">Approval email defaults</h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
            <input type="hidden" name="action" value="save_defaults">
            <p class="hint" id="recipient-description">Recipients of the approved PDF and supporting documents.</p>
            <div id="recipient-list" class="recipient-list" aria-describedby="recipient-description">
                <?php foreach ($defaultRecipients as $email): ?>
                <div class="recipient-row">
                    <input type="email" name="recipients[]" aria-label="Default approval recipient" maxlength="254" value="<?= $h($email) ?>" required>
                    <button type="button" class="button secondary" data-remove-email>Remove</button>
                </div>
                <?php endforeach; ?>
            </div>
            <p class="hint" id="no-default-recipients" role="status" <?= $defaultRecipients !== [] ? 'hidden' : '' ?>>Enter a recipient when you approve an application.</p>
            <div class="recipient-actions">
                <button type="button" id="add-recipient" class="button secondary">Add email</button>
                <button type="submit" class="button">Save defaults</button>
            </div>
        </form>
        <template id="recipient-template">
            <div class="recipient-row">
                <input type="email" name="recipients[]" aria-label="Default approval recipient" maxlength="254" placeholder="name@example.com" required>
                <button type="button" class="button secondary" data-remove-email>Remove</button>
            </div>
        </template>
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
            <?php foreach ($rows as $row):
                $id = (int) $row['id'];
                $savedRecipients = $row['approval_recipients'] === null ? [] : json_decode($row['approval_recipients'], true, 512, JSON_THROW_ON_ERROR);
            ?>
                <tr>
                    <td data-label="Applicant"><strong><?= $h($row['full_name']) ?></strong><br><?= $h($row['email']) ?><br><small><?= $h($row['reference_id']) ?></small></td>
                    <td data-label="Submitted"><?= $h($row['created_at']) ?></td>
                    <td data-label="Status">
                        <span class="review-status <?= $h($row['status']) ?>"><?= $statuses[$row['status']] ?></span>
                        <?php if ($row['status'] === 'approved'): ?>
                            <small class="delivery"><?= $row['emailed_at'] ? 'Email sent' : ($savedRecipients ? 'Email delivery pending' : 'Awaiting email recipients') ?></small>
                            <?php if ($canApprove && $savedRecipients): ?><small class="delivery-address"><?= $h(implode(', ', $savedRecipients)) ?></small><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td data-label="Application"><a href="?pdf=<?= $id ?>" target="_blank" rel="noopener">View PDF and documents</a></td>
                    <?php if ($canApprove): ?>
                    <td data-label="Actions">
                        <?php if ($row['status'] === 'pending' || ($row['status'] === 'approved' && !$row['emailed_at'])): ?>
                        <form method="post" class="review-actions">
                            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <?php if (!$savedRecipients): ?>
                                <label for="approval-<?= $id ?>">Approval email recipients</label>
                                <input id="approval-<?= $id ?>" name="recipients" type="text" inputmode="email" maxlength="1280"
                                    value="<?= $h(implode(', ', $defaultRecipients)) ?>" placeholder="Email addresses, separated by commas">
                                <button class="button small" name="action" value="approve"><?= $row['status'] === 'pending' ? 'Approve &amp; email' : 'Email approved application' ?></button>
                                <?php if ($row['status'] === 'pending'): ?>
                                <button class="button secondary small" name="action" value="reject" formnovalidate>Reject</button>
                                <?php endif; ?>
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
        </table></div>
        <?php endif; ?>
        <nav class="paging" aria-label="Application pages">
            <?php if ($page > 1): ?><a class="button secondary small" href="<?= $h($url($status, $page - 1)) ?>">Previous page</a><?php endif; ?>
            <?php if ($hasNext): ?><a class="button secondary small" href="<?= $h($url($status, $page + 1)) ?>">Next page</a><?php endif; ?>
        </nav>
    </section>
</main>
<script>
    for (const button of document.querySelectorAll('[data-copy-link]')) {
        const field = document.getElementById(button.dataset.copyLink);
        const status = document.getElementById('copy-status');
        field.value = new URL(field.value, window.location.href).href;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(field.value);
                status.textContent = 'Link copied.';
            } catch (error) {
                field.focus();
                field.select();
                status.textContent = 'Copy the selected link.';
            }
        });
    }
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

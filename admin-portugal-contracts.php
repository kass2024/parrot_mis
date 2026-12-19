<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/portugal_work_contract.php';
$viewer = portugal_contract_staff($conn);
portugal_contract_ensure_schema($conn);
$_SESSION['portugal_contract_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['portugal_contract_csrf'];
$notice = $_SESSION['portugal_contract_notice'] ?? '';
unset($_SESSION['portugal_contract_notice']);
$issue = isset($_GET['issue']);
$representative = PORTUGAL_CONTRACT_REPRESENTATIVE;
$position = PORTUGAL_CONTRACT_REPRESENTATIVE_TITLE;
$companySignature = false;
$error = '';

if (isset($_GET['pdf'])) {
    $id = filter_var($_GET['pdf'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $stmt = $conn->prepare("SELECT reference_number, signed_pdf FROM portugal_work_contracts WHERE id = ? AND status = 'signed'");
    $stmt->execute([$id]);
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        http_response_code(404);
        exit('Signed agreement not found.');
    }
    portugal_contract_download($row['reference_number'], $row['signed_pdf']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
        http_response_code(403);
        exit('Refresh the page and try again.');
    }
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'issue') {
            $issue = true;
            $representative = is_string($_POST['representative_name'] ?? null) ? trim($_POST['representative_name']) : '';
            $position = is_string($_POST['representative_title'] ?? null) ? trim($_POST['representative_title']) : '';
            $companySignature = ($_POST['include_company_signature'] ?? '') === '1';
            if ($representative === '' || mb_strlen($representative) > 180 || $position === '' || mb_strlen($position) > 120
                || !mb_check_encoding($representative . $position, 'UTF-8')) {
                throw new InvalidArgumentException('Enter the company representative’s name and position.');
            }
            if ($companySignature && $representative !== PORTUGAL_CONTRACT_REPRESENTATIVE) {
                throw new InvalidArgumentException('The stored signature is available for ' . PORTUGAL_CONTRACT_REPRESENTATIVE . '.');
            }
            $token = bin2hex(random_bytes(32));
            $date = portugal_contract_today();
            $reference = 'PT-' . str_replace('-', '', $date) . '-' . strtoupper(substr($token, 0, 8));
            $stmt = $conn->prepare(
                'INSERT INTO portugal_work_contracts
                    (contract_token, reference_number, agreement_date, representative_name, representative_title, include_company_signature, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$token, $reference, $date, $representative, $position, (int) $companySignature, $viewer['id']]);
            $_SESSION['portugal_contract_notice'] = ['link' => 'portugal-work-contract.php?token=' . $token];
            header('Location: admin-portugal-contracts.php?issue=1', true, 303);
            exit;
        }
        if ($action !== 'send') {
            throw new InvalidArgumentException('Choose a contract action.');
        }
        $id = filter_var($_POST['contract_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $stmt = $conn->prepare(
            "SELECT reference_number, client_name, email, signed_pdf FROM portugal_work_contracts WHERE id = ? AND status = 'signed'"
        );
        $stmt->execute([$id]);
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row || !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('The signed agreement or client email could not be found.');
        }
        if (!portugal_contract_send_copy($row)) {
            throw new RuntimeException('The email could not be sent.');
        }
        $stmt = $conn->prepare('UPDATE portugal_work_contracts SET sent_at = NOW() WHERE id = ?');
        $stmt->execute([$id]);
        $_SESSION['portugal_contract_notice'] = ['message' => 'The signed agreement was emailed to the client.'];
        header('Location: admin-portugal-contracts.php', true, 303);
        exit;
    } catch (InvalidArgumentException $failure) {
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        error_log('Portugal work contract action failed (' . $failure->getCode() . ')');
        $error = 'The action could not be completed. Please try again.';
    }
}
$rows = [];
if (!$issue) {
    $rows = $conn->query(
        "SELECT id, contract_token, reference_number, client_name, email, signed_at, sent_at
         FROM portugal_work_contracts WHERE status = 'signed' ORDER BY signed_at DESC, id DESC LIMIT 100"
    )->fetch_all(MYSQLI_ASSOC);
}
$h = 'portugal_contract_h';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Portugal Warehouse Recruitment Agreements</title>
<link rel="stylesheet" href="assets/work-contract/portugal.css">
</head>
<body>
<main class="pt-shell pt-admin">
    <section class="pt-card">
        <h1><?= $issue ? 'Issue Portugal agreement' : 'Signed Portugal agreements' ?></h1>
        <p>Portugal Warehouse Worker Recruitment Service Agreement · GBP 2,400 with the 50% discount.</p>
        <nav aria-label="Portugal work contract">
            <a class="pt-button pt-secondary" href="admin-work-contracts-hub.php">Work Contracts</a>
            <?php if ($issue): ?>
                <a class="pt-button pt-secondary" href="admin-portugal-contracts.php">View signed agreements</a>
            <?php else: ?>
                <a class="pt-button" href="admin-portugal-contracts.php?issue=1">Issue contract link</a>
            <?php endif; ?>
        </nav>
        <?php if ($error !== ''): ?><p class="pt-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
        <?php if (isset($notice['message'])): ?><p role="status"><?= $h($notice['message']) ?></p><?php endif; ?>
    </section>
    <?php if ($issue): ?>
        <?php if (isset($notice['link'])): ?>
        <section class="pt-card">
            <label for="portugal-share-link">Signing link</label>
            <input id="portugal-share-link" readonly value="<?= $h($notice['link']) ?>">
            <button type="button" class="pt-button" id="portugal-copy">Copy link</button>
            <a class="pt-button pt-secondary" href="<?= $h($notice['link']) ?>" target="_blank" rel="noopener noreferrer">Open signing page</a>
            <p id="portugal-copy-status" role="status"></p>
        </section>
        <?php endif; ?>
        <section class="pt-card">
            <form method="post" action="admin-portugal-contracts.php?issue=1">
                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                <input type="hidden" name="action" value="issue">
                <label for="portugal-representative">Representative name</label>
                <input id="portugal-representative" name="representative_name" required maxlength="180" value="<?= $h($representative) ?>">
                <label for="portugal-position">Position or title</label>
                <input id="portugal-position" name="representative_title" required maxlength="120" value="<?= $h($position) ?>">
                <label class="pt-check"><input type="checkbox" name="include_company_signature" value="1" <?= $companySignature ? 'checked' : '' ?>>
                    Include the authorized company signature and stamp for <?= $h(PORTUGAL_CONTRACT_REPRESENTATIVE) ?>
                </label>
                <button class="pt-button" type="submit">Create signing link</button>
            </form>
        </section>
    <?php else: ?>
        <section class="pt-card pt-list-wrap">
            <?php if ($rows === []): ?><p>No signed Portugal agreements yet.</p><?php else: ?>
            <table class="pt-list">
                <thead><tr><th>Reference</th><th>Client</th><th>Signed</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= $h($row['reference_number']) ?></td>
                        <td><?= $h($row['client_name']) ?><br><?= $h($row['email']) ?></td>
                        <td><?= $h($row['signed_at']) ?> UTC<?php if ($row['sent_at']): ?><br>Email sent<?php endif; ?></td>
                        <td>
                            <a class="pt-button pt-secondary" href="?pdf=<?= (int) $row['id'] ?>">Download PDF</a>
                            <a class="pt-button pt-secondary" href="work-contract-record-invoice.php?country=portugal&amp;contract_id=<?= (int) $row['id'] ?>">Record invoice</a>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                <input type="hidden" name="contract_id" value="<?= (int) $row['id'] ?>">
                                <button class="pt-button" name="action" value="send"><?= $row['sent_at'] ? 'Resend email' : 'Email signed copy' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php if ($issue && isset($notice['link'])): ?>
<script>
const field = document.getElementById('portugal-share-link');
field.value = new URL(field.value, window.location.href).href;
document.getElementById('portugal-copy').addEventListener('click', async () => {
    const status = document.getElementById('portugal-copy-status');
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = 'Signing link copied.';
    } catch {
        field.focus();
        field.select();
        status.textContent = 'Select and copy the signing link.';
    }
});
</script>
<?php endif; ?>
</body>
</html>

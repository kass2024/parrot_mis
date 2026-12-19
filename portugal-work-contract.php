<?php
declare(strict_types=1);

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/helpers/portugal_work_contract.php';

$token = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['token'] ?? null) : ($_GET['token'] ?? null);
if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
    http_response_code(404);
    exit('This contract link is invalid.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db.php';
portugal_contract_ensure_schema($conn);
$find = $conn->prepare(
    'SELECT id, reference_number, agreement_date, representative_name, representative_title, include_company_signature, status
     FROM portugal_work_contracts WHERE contract_token = ?'
);
$find->execute([$token]);
$contract = $find->get_result()->fetch_assoc();
if (!$contract) {
    http_response_code(404);
    exit('This contract link is invalid.');
}
$link = 'portugal-work-contract.php?token=' . $token;
$signed = $contract['status'] === 'signed';
if (isset($_GET['download']) && $signed) {
    $stmt = $conn->prepare("SELECT signed_pdf FROM portugal_work_contracts WHERE id = ? AND status = 'signed'");
    $stmt->execute([$contract['id']]);
    portugal_contract_download($contract['reference_number'], $stmt->get_result()->fetch_row()[0]);
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $inTransaction = false;
    try {
        if (!$signed) {
            $input = portugal_contract_collect($_POST);
            $conn->begin_transaction();
            $inTransaction = true;
            $lock = $conn->prepare('SELECT status FROM portugal_work_contracts WHERE id = ? FOR UPDATE');
            $lock->execute([$contract['id']]);
            if ($lock->get_result()->fetch_row()[0] === 'pending') {
                $completed = array_replace($contract, $input, ['signing_date' => portugal_contract_today()]);
                $pdf = portugal_contract_pdf($completed);
                if (!str_starts_with($pdf, '%PDF-')) {
                    throw new RuntimeException('Could not render the signed PDF.');
                }
                $stmt = $conn->prepare(
                    "UPDATE portugal_work_contracts SET client_name=?, passport_number=?, nationality=?, date_of_birth=?,
                        address=?, phone=?, email=?, application_reference=?, signing_place=?, signature_image=?,
                        signed_pdf=?, status='signed', signed_at=NOW() WHERE id=?"
                );
                $stmt->execute([...array_values($input), $pdf, $contract['id']]);
            }
            $conn->commit();
            $inTransaction = false;
        }
        header('Location: ' . $link, true, 303);
        exit;
    } catch (Throwable $failure) {
        if ($inTransaction) {
            $conn->rollback();
        }
        if ($failure instanceof InvalidArgumentException) {
            http_response_code(422);
            $error = $failure->getMessage();
        } else {
            http_response_code(503);
            error_log('Portugal contract signing failed (' . $failure->getCode() . ')');
            $error = 'The agreement could not be saved. Please try again.';
        }
        foreach (portugal_contract_fields() as $key => [, , $limit]) {
            $contract[$key] = is_string($_POST[$key] ?? null) ? mb_substr($_POST[$key], 0, $limit) : '';
        }
    }
}
$h = 'portugal_contract_h';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h(PORTUGAL_CONTRACT_TITLE) ?></title>
<link rel="stylesheet" href="assets/work-contract/portugal.css">
</head>
<body>
<main class="pt-shell">
    <?php if ($signed): ?>
        <section class="pt-card">
            <h1>Portugal agreement signed</h1>
            <p>Agreement reference <?= $h($contract['reference_number']) ?></p>
            <a class="pt-button" href="<?= $h($link . '&download=1') ?>">Download signed agreement</a>
        </section>
    <?php else: ?>
        <?php if ($error !== ''): ?><p class="pt-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
        <form id="portugal-contract-form" method="post" action="portugal-work-contract.php">
            <input type="hidden" name="token" value="<?= $h($token) ?>">
            <?php $editable = true; require __DIR__ . '/templates/portugal-work-document.php'; ?>
            <div class="pt-controls pt-card">
                <label><input type="checkbox" name="confirm_signing" value="1" required> I have read the agreement and agree to sign electronically.</label>
                <button type="submit" class="pt-button">Sign agreement</button>
                <p id="portugal-sign-message" role="status"></p>
            </div>
        </form>
        <script src="assets/work-contract/portugal-sign.js" defer></script>
    <?php endif; ?>
</main>
</body>
</html>

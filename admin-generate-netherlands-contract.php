<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/netherlands_work_contract.php';

netherlands_work_contract_ensure_schema($conn);
$link = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = bin2hex(random_bytes(16));
    $reference = 'NL-' . date('Ymd') . '-' . strtoupper(substr($token, 0, 4));
    $variant = 'standard';
    $stmt = $conn->prepare("INSERT INTO netherlands_work_contracts (contract_token, contract_variant, reference_number, status, agreement_date, created_at) VALUES (?, ?, ?, 'pending', CURDATE(), NOW())");
    if (!$stmt) {
        $error = 'Could not create the contract link.';
    } else {
        $stmt->bind_param('sss', $token, $variant, $reference);
        if ($stmt->execute()) {
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            $link = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'mis.visaconsultantcanada.com')
                . rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/\\')
                . '/netherlands-work-contract.php?token=' . rawurlencode($token);
        } else {
            $error = 'Could not create the contract link.';
        }
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Issue Netherlands work contract</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { font-family: "Segoe UI", sans-serif; background: #eef5ec; margin: 0; padding: 28px 16px; color: #1c1917; }
.card { max-width: 760px; margin: 0 auto; background: #fff; border-radius: 14px; padding: 28px; box-shadow: 0 12px 32px rgba(28,25,23,.08); border-top: 4px solid #2f5d28; }
h1 { margin: 0 0 8px; font-size: 24px; color: #2f5d28; }
p { color: #57534e; }
button, .copy { background: #2f5d28; color: #fff; border: 0; border-radius: 8px; padding: 10px 16px; font-weight: 700; cursor: pointer; }
input { width: 100%; box-sizing: border-box; margin: 8px 0 12px; padding: 10px; font-family: Consolas, monospace; }
.err { background: #fee2e2; color: #991b1b; padding: 10px 12px; border-radius: 8px; }
</style>
</head>
<body>
<div class="card">
  <h1>Netherlands work contract</h1>
  <p>Each click creates a new signing link for the Work in the Netherlands Recruitment Service Agreement (EUR 3,500 package: EUR 500 + EUR 1,000 for Parrot, EUR 2,000 for the Netherlands company after arrival). The client fills identity details, draws a signature, and submits.</p>
  <?php if ($error !== ''): ?><p class="err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
  <?php if ($link !== ''): ?>
    <p>Share this link:</p>
    <input id="link" readonly value="<?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?>">
    <button type="button" class="copy" onclick="navigator.clipboard.writeText(document.getElementById('link').value)">Copy link</button>
  <?php endif; ?>
  <form method="post" style="margin-top:16px;">
    <button type="submit">Create a sign link</button>
  </form>
</div>
</body>
</html>

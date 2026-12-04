<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/qatar_work_contract.php';

// Public: anyone can create a Qatar French signing link (no login required).

qatar_work_contract_ensure_schema($conn);
$link = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = bin2hex(random_bytes(16));
    $reference = 'QAT-FR-' . date('Ymd') . '-' . strtoupper(substr($token, 0, 4));
    $stmt = $conn->prepare("INSERT INTO qatar_work_contracts (contract_token, reference_number, language, status, agreement_date, created_at) VALUES (?, ?, 'french', 'pending', CURDATE(), NOW())");
    if (!$stmt) {
        $error = 'Impossible de créer le lien du contrat.';
    } else {
        $stmt->bind_param('ss', $token, $reference);
        if ($stmt->execute()) {
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            $link = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'mis.visaconsultantcanada.com')
                . rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/\\')
                . '/qatar-work-contract-french.php?token=' . rawurlencode($token);
        } else {
            $error = 'Impossible de créer le lien du contrat.';
        }
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Émettre contrat de travail Qatar (français)</title>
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
  <h1>Contrat de travail Qatar (français)</h1>
  <p>Chaque clic crée un nouveau lien de signature en français pour l’accord de service Travail au Qatar (forfait 3 000 USD). Le client saisit ses informations, dessine sa signature et soumet.</p>
  <?php if ($error !== ''): ?><p class="err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
  <?php if ($link !== ''): ?>
    <p>Partagez ce lien :</p>
    <input id="link" readonly value="<?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?>">
    <button type="button" class="copy" onclick="navigator.clipboard.writeText(document.getElementById('link').value)">Copier le lien</button>
  <?php endif; ?>
  <form method="post" style="margin-top:16px;">
    <button type="submit">Créer un lien de signature</button>
  </form>
</div>
</body>
</html>

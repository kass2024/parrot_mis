<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/netherlands_work_contract.php';

if (!isset($conn) || $conn->connect_error) {
    http_response_code(500);
    exit('Database connection error.');
}

$token = trim((string) ($_GET['token'] ?? ''));
if ($token === '') {
    http_response_code(400);
    exit('Invalid contract link.');
}

netherlands_work_contract_ensure_schema($conn);
$stmt = $conn->prepare('SELECT * FROM netherlands_work_contracts WHERE contract_token = ? LIMIT 1');
$stmt->bind_param('s', $token);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!is_array($row)) {
    http_response_code(404);
    exit('This contract link is invalid.');
}
$signed = ($row['status'] ?? '') === 'signed';
$isSponsored = netherlands_work_contract_variant($row) === 'sponsored';
$pageTitle = $isSponsored ? 'Sponsored Netherlands Work Contract' : 'Netherlands Work Recruitment Service Agreement';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body { margin: 0; padding: 22px 12px 80px; background: linear-gradient(180deg, #eef5ec, #e5e7eb); }
.sheet { max-width: 860px; margin: 0 auto; background: #fff; box-shadow: 0 16px 40px rgba(28,25,23,.12); overflow: hidden; padding: 22px 28px 28px; border-radius: 10px; }
<?= netherlands_work_contract_css() ?>
.savebar { position: sticky; bottom: 12px; max-width: 860px; margin: 14px auto 0; background: #fff; border: 1px solid #c9dbc4; border-radius: 12px; padding: 12px 14px; display: flex; gap: 12px; align-items: center; box-shadow: 0 10px 24px rgba(28,25,23,.12); }
.savebar button { background: #2f5d28; color: #fff; border: 0; border-radius: 8px; padding: 12px 18px; font-weight: 700; cursor: pointer; }
.savebar button:disabled { background: #a8a29e; }
#msg { margin: 0; font-family: "Segoe UI", sans-serif; }
.done { max-width: 860px; margin: 0 auto 12px; background: #ecfdf3; color: #166534; border: 1px solid #86efac; border-radius: 10px; padding: 10px 12px; font-family: "Segoe UI", sans-serif; }
@media (max-width:640px){
  .sheet { padding: 16px 14px 20px; }
  .nl-grid td { display:block; width:100%; padding-right:0; }
}
</style>
</head>
<body>
<?php if ($signed): ?><p class="done">This agreement is signed.</p><?php endif; ?>
<div class="sheet">
<?= netherlands_work_contract_html($row, !$signed) ?>
</div>
<?php if (!$signed): ?>
<div class="savebar">
  <button type="button" id="save">Sign agreement</button>
  <p id="msg"></p>
</div>
<script>
const token = <?= json_encode($token) ?>;
const pad = document.getElementById('clientPad');
const ctx = pad.getContext('2d');
let drawing = false;
function sizePad() {
  if (pad.dataset.dirty === '1') return;
  const rect = pad.getBoundingClientRect();
  const ratio = window.devicePixelRatio || 1;
  pad.width = Math.max(1, rect.width * ratio);
  pad.height = Math.max(1, rect.height * ratio);
  ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
  ctx.lineWidth = 2.2;
  ctx.lineCap = 'round';
  ctx.strokeStyle = '#111';
}
function pos(e) {
  const r = pad.getBoundingClientRect();
  const p = e.touches ? e.touches[0] : e;
  return { x: p.clientX - r.left, y: p.clientY - r.top };
}
pad.addEventListener('pointerdown', (e) => { drawing = true; pad.dataset.dirty = '1'; const p = pos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); });
pad.addEventListener('pointermove', (e) => { if (!drawing) return; const p = pos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); });
window.addEventListener('pointerup', () => { drawing = false; });
sizePad();
window.addEventListener('load', sizePad);
document.getElementById('save').addEventListener('click', async () => {
  const msg = document.getElementById('msg');
  const body = { token };
  let firstBlank = null;
  document.querySelectorAll('.nl-field').forEach((el) => {
    body[el.id] = el.value.trim();
    const required = ['client_name','passport_number','nationality','phone','email','agreement_date'].includes(el.id);
    const empty = required && body[el.id] === '';
    el.style.borderColor = empty ? '#b91c1c' : '';
    if (empty && !firstBlank) firstBlank = el;
  });
  if (firstBlank) {
    msg.textContent = 'Fill the required blanks before you sign.';
    firstBlank.focus();
    return;
  }
  if (pad.dataset.dirty !== '1') {
    msg.textContent = 'Draw your signature, then press Sign agreement.';
    return;
  }
  body.signature = pad.toDataURL('image/png');
  const btn = document.getElementById('save');
  btn.disabled = true;
  msg.textContent = 'Saving...';
  try {
    const res = await fetch('submit-netherlands-contract.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    });
    const data = await res.json();
    if (data.success) {
      window.location.reload();
    } else {
      msg.textContent = data.error || 'Could not save the agreement.';
      btn.disabled = false;
    }
  } catch (err) {
    msg.textContent = 'Connection error. Please try again.';
    btn.disabled = false;
  }
});
</script>
<?php endif; ?>
</body>
</html>

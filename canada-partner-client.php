<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/canada_partner_monitor.php';

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

canada_partner_ensure_schema($conn);
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
$today = (new DateTime('now', new DateTimeZone('America/Toronto')))->format('Y-m-d');
$error = '';
$notice = (string) ($_SESSION['canada_partner_notice'] ?? '');
unset($_SESSION['canada_partner_notice']);
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$partnerId = (int) ($_GET['partner'] ?? $_POST['partner_id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $token)) {
        $error = 'The form expired. Refresh the page and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? 'save');
        try {
            if ($action === 'delete_client') {
                $deleted = canada_partner_delete_client($conn, $id);
                $_SESSION['canada_partner_notice'] = 'Deleted client '
                    . (string) ($deleted['code'] ?? '') . ' — '
                    . (string) ($deleted['name'] ?? '') . '.';
                $backPartner = (int) ($_POST['partner_id'] ?? $partnerId);
                header('Location: canada-partners.php' . ($backPartner > 0 ? ('?partner=' . $backPartner . '#clients') : '#clients'));
                exit;
            }
            if ($action === 'payment' || $action === 'commission') {
                $receipt = '';
                if ($action === 'payment') {
                    $receipt = canada_partner_store_file($_FILES['receipt'] ?? [], 'receipts');
                }
                canada_partner_add_money(
                    $conn,
                    $action === 'payment' ? 'canada_partner_payments' : 'canada_partner_commission_receipts',
                    $id,
                    (string) ($_POST['paid_on'] ?? ''),
                    (float) ($_POST['amount'] ?? 0),
                    (string) ($_POST['method'] ?? ''),
                    (string) ($_POST['note'] ?? ''),
                    $receipt,
                    $adminId
                );
                $_SESSION['canada_partner_notice'] = $action === 'payment'
                    ? 'Payment recorded. Commission updated automatically.'
                    : 'Commission received is recorded.';
            } elseif ($action === 'remove_payment' || $action === 'remove_commission') {
                canada_partner_remove_money(
                    $conn,
                    $action === 'remove_payment' ? 'canada_partner_payments' : 'canada_partner_commission_receipts',
                    (int) ($_POST['row_id'] ?? 0),
                    $id
                );
                $_SESSION['canada_partner_notice'] = 'The entry is removed.';
            } else {
                $existing = $id > 0 ? canada_partner_client($conn, $id) : null;
                $document = $existing ? (string) ($existing['decision_document'] ?? '') : '';
                $uploaded = canada_partner_store_file($_FILES['decision_document'] ?? [], 'decisions');
                if ($uploaded !== '') {
                    $document = $uploaded;
                }
                $id = canada_partner_save_client($conn, $_POST, $id, $document);
                $_SESSION['canada_partner_notice'] = 'The client file is saved.';
            }
            header('Location: canada-partner-client.php?id=' . $id . ($action === 'payment' ? '#pay' : ''));
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$client = $id > 0 ? canada_partner_client($conn, $id) : null;
if ($id > 0 && $client === null) {
    http_response_code(404);
    exit('This client was not found.');
}
$partners = canada_partner_partners($conn);
$staff = canada_partner_staff($conn);
$payments = $client ? canada_partner_money_rows($conn, 'canada_partner_payments', $id) : [];
$commissions = $client ? canada_partner_money_rows($conn, 'canada_partner_commission_receipts', $id) : [];
$selectedPartner = (int) ($client['partner_id'] ?? $partnerId);
$value = static function (string $key, string $fallback = '') use ($client): string {
    if ($client && array_key_exists($key, $client)) {
        return $client[$key] === null ? '' : (string) $client[$key];
    }

    return (string) ($_POST[$key] ?? $fallback);
};
$statusValue = $value('progress_status', 'discussion');
$payRate = $client && (string) ($client['commission_type'] ?? 'percent') === 'percent'
    ? (float) ($client['commission_value'] ?? 25)
    : 25.0;
$amountPaid = $client ? (float) $client['amount_paid'] : 0.0;
$serviceFee = $client ? (float) $client['service_fee'] : 0.0;
$balance = $client ? (float) $client['balance'] : 0.0;
$earned = $client ? (float) $client['commission_earned'] : 0.0;
$commissionReceived = $client ? (float) $client['commission_received'] : 0.0;
$outstanding = $client ? (float) $client['commission_outstanding'] : 0.0;
$copy = '';
if ($client) {
    $copy = $client['client_code'] . "\n"
        . 'Partner service: ' . $client['service_name'] . "\n"
        . 'Client: ' . $client['full_name'] . "\n"
        . 'Progress: ' . $client['status_number'] . '. ' . $client['status_label'] . "\n"
        . 'Payment: ' . $client['payment_state'] . ' — ' . canada_partner_cad($amountPaid) . ' of ' . canada_partner_cad($serviceFee) . "\n"
        . 'Commission outstanding: ' . canada_partner_cad($outstanding);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $client ? canada_partner_h((string) $client['client_code']) : 'New Canada client' ?></title>
<style><?= canada_partner_css() ?></style>
</head>
<body>
<div class="wrap">
  <p class="row-actions">
    <a class="btn ghost" href="canada-partners.php<?= $selectedPartner ? '?partner=' . $selectedPartner : '' ?>">Back to partners</a>
    <?php if ($client): ?>
      <a class="btn" href="#pay">Record payment</a>
      <button type="button" class="ghost" id="copy-status">Copy status</button>
      <form method="post" style="display:inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode('Delete client ' . (string) $client['client_code'] . ' — ' . (string) $client['full_name'] . '? This cannot be undone.'), ENT_QUOTES, 'UTF-8') ?>);">
        <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="delete_client">
        <input type="hidden" name="id" value="<?= (int) $id ?>">
        <input type="hidden" name="partner_id" value="<?= (int) $selectedPartner ?>">
        <button class="warn" type="submit">Delete client</button>
      </form>
    <?php endif; ?>
  </p>
  <h1><?= $client ? canada_partner_h((string) $client['client_code']) : 'New client' ?></h1>
  <?php if ($client): ?><p class="muted"><?= canada_partner_h((string) $client['full_name']) ?> · <?= canada_partner_h((string) $client['service_name']) ?></p><?php endif; ?>
  <?php if ($error !== ''): ?><p class="err"><?= canada_partner_h($error) ?></p><?php endif; ?>
  <?php if ($notice !== ''): ?><p class="ok"><?= canada_partner_h($notice) ?></p><?php endif; ?>

  <?php if ($client): ?>
  <div class="card pay-panel" id="pay">
    <strong class="section-title">Payment (simple)</strong>
    <p class="muted" style="margin-top:-4px">Enter any amount in RWF. Commission is calculated automatically at <?= canada_partner_h(rtrim(rtrim(number_format($payRate, 2, '.', ''), '0'), '.')) ?>%.</p>

    <div class="pay-summary">
      <article><span>Service fee</span><b><?= canada_partner_h(canada_partner_cad($serviceFee)) ?></b></article>
      <article class="ok"><span>Paid</span><b id="summary-paid"><?= canada_partner_h(canada_partner_cad($amountPaid)) ?></b></article>
      <article class="warn"><span>Balance</span><b id="summary-balance"><?= canada_partner_h(canada_partner_cad($balance)) ?></b></article>
      <article class="ok"><span>Commission earned</span><b id="summary-earned"><?= canada_partner_h(canada_partner_cad($earned)) ?></b></article>
    </div>

    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="payment">
      <input type="hidden" name="id" value="<?= (int) $id ?>">
      <div class="pay-form">
        <div class="amount-wrap">
          <label>Amount paid now (RWF)</label>
          <input id="payment-amount" type="number" name="amount" min="1" step="1" required placeholder="e.g. 180000" autofocus>
        </div>
        <div>
          <label>Method</label>
          <select name="method">
            <option>Mobile Money</option>
            <option>Bank Transfer</option>
            <option>Cash</option>
            <option>Card</option>
            <option>Other</option>
          </select>
        </div>
        <div>
          <label>Date</label>
          <input type="date" name="paid_on" value="<?= canada_partner_h($today) ?>" required>
        </div>
        <div>
          <label>&nbsp;</label>
          <button type="submit">Save payment</button>
        </div>
      </div>
      <div class="pay-quick">
        <?php if ($balance > 0): ?>
          <button type="button" id="pay-full" data-amount="<?= (int) round($balance) ?>">Pay full balance (<?= canada_partner_h(canada_partner_cad($balance)) ?>)</button>
        <?php endif; ?>
        <button type="button" class="pay-preset" data-amount="100000">RWF 100,000</button>
        <button type="button" class="pay-preset" data-amount="180000">RWF 180,000</button>
        <button type="button" class="pay-preset" data-amount="200000">RWF 200,000</button>
      </div>
      <div class="pay-preview" id="payment-preview">
        Type an amount to see commission instantly.
      </div>
      <div class="grid" style="margin-top:12px">
        <div>
          <label>Receipt (optional)</label>
          <input type="file" name="receipt" accept=".pdf,.jpg,.jpeg,.png,.webp">
        </div>
        <div>
          <label>Note (optional)</label>
          <input name="note" placeholder="Reference / MoMo ID">
        </div>
      </div>
    </form>

    <div class="pay-history">
      <strong style="display:block;margin-bottom:8px">Payment history</strong>
      <?php if ($payments === []): ?>
        <p class="muted">No payments yet. Record the first payment above.</p>
      <?php else: ?>
        <table>
          <thead><tr><th>Date</th><th>Paid</th><th>Commission (<?= canada_partner_h(rtrim(rtrim(number_format($payRate, 2, '.', ''), '0'), '.')) ?>%)</th><th>Method</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($payments as $row): ?>
            <?php
              $payAmt = (float) $row['amount'];
              $payCommission = round($payAmt * $payRate / 100, 2);
            ?>
            <tr>
              <td><?= canada_partner_h((string) $row['paid_on']) ?><?php if ((string) $row['note'] !== ''): ?><br><span class="muted"><?= canada_partner_h((string) $row['note']) ?></span><?php endif; ?></td>
              <td><strong><?= canada_partner_h(canada_partner_cad($payAmt)) ?></strong></td>
              <td><?= canada_partner_h(canada_partner_cad($payCommission)) ?></td>
              <td><?= canada_partner_h((string) $row['method']) ?><?php if ((string) $row['receipt_path'] !== ''): ?><br><a href="<?= canada_partner_h((string) $row['receipt_path']) ?>" target="_blank">Receipt</a><?php endif; ?></td>
              <td>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
                  <input type="hidden" name="action" value="remove_payment">
                  <input type="hidden" name="id" value="<?= (int) $id ?>">
                  <input type="hidden" name="row_id" value="<?= (int) $row['id'] ?>">
                  <button class="warn" type="submit">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <?php if ($outstanding > 0.009): ?>
    <div style="margin-top:18px;padding-top:14px;border-top:1px solid #dcfce7">
      <strong style="display:block;margin-bottom:8px">Mark commission collected (optional)</strong>
      <p class="muted">Outstanding commission: <strong><?= canada_partner_h(canada_partner_cad($outstanding)) ?></strong></p>
      <form method="post" class="pay-form">
        <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="commission">
        <input type="hidden" name="id" value="<?= (int) $id ?>">
        <div class="amount-wrap">
          <label>Amount received (RWF)</label>
          <input type="number" name="amount" min="1" step="1" required value="<?= (int) round($outstanding) ?>">
        </div>
        <div>
          <label>Method</label>
          <select name="method"><option>Mobile Money</option><option>Bank Transfer</option><option>Cash</option><option>Other</option></select>
        </div>
        <div>
          <label>Date</label>
          <input type="date" name="paid_on" value="<?= canada_partner_h($today) ?>" required>
        </div>
        <div>
          <label>&nbsp;</label>
          <button type="submit">Mark received</button>
        </div>
        <input type="hidden" name="note" value="">
      </form>
      <?php if ($commissions !== []): ?>
        <table style="margin-top:12px">
          <thead><tr><th>Date</th><th>Received</th><th>Method</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($commissions as $row): ?>
            <tr>
              <td><?= canada_partner_h((string) $row['paid_on']) ?></td>
              <td><?= canada_partner_h(canada_partner_cad((float) $row['amount'])) ?></td>
              <td><?= canada_partner_h((string) $row['method']) ?></td>
              <td>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
                  <input type="hidden" name="action" value="remove_commission">
                  <input type="hidden" name="id" value="<?= (int) $id ?>">
                  <input type="hidden" name="row_id" value="<?= (int) $row['id'] ?>">
                  <button class="warn" type="submit">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= canada_partner_h((string) $_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <div class="card">
      <strong class="section-title">Client progress</strong>
      <div class="steps">
        <?php foreach (canada_partner_statuses() as $key => $meta): ?>
          <label class="step <?= $statusValue === $key ? 'current' : '' ?>">
            <input type="radio" name="progress_status" value="<?= canada_partner_h($key) ?>" <?= $statusValue === $key ? 'checked' : '' ?>>
            <strong><?= (int) $meta['n'] ?>. <?= canada_partner_h($meta['label']) ?></strong>
          </label>
        <?php endforeach; ?>
      </div>
      <div class="grid">
        <div>
          <label>Partner</label>
          <select name="partner_id" id="partner_id" required>
            <option value="">Choose</option>
            <?php foreach ($partners as $partner): ?>
              <option value="<?= (int) $partner['id'] ?>"
                data-type="<?= canada_partner_h((string) $partner['commission_type']) ?>"
                data-value="<?= canada_partner_h((string) $partner['commission_value']) ?>"
                data-label="<?= canada_partner_h(canada_partner_rule_label((string) $partner['commission_type'], (float) $partner['commission_value'])) ?>"
                <?= $selectedPartner === (int) $partner['id'] ? 'selected' : '' ?>>
                <?= canada_partner_h((string) $partner['name']) ?> — <?= canada_partner_h((string) $partner['service_name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div><label>Client full name</label><input name="full_name" required value="<?= canada_partner_h($value('full_name')) ?>"></div>
        <div><label>Phone</label><input name="phone" value="<?= canada_partner_h($value('phone')) ?>"></div>
        <div><label>Email</label><input name="email" value="<?= canada_partner_h($value('email')) ?>"></div>
        <div><label>Nationality</label><input name="nationality" value="<?= canada_partner_h($value('nationality')) ?>"></div>
        <div><label>Passport number</label><input name="passport_number" value="<?= canada_partner_h($value('passport_number')) ?>"></div>
        <div><label>Date of referral</label><input type="date" name="referral_date" value="<?= canada_partner_h($value('referral_date', $today)) ?>"></div>
        <div><label>Date discussion started</label><input type="date" name="discussion_date" value="<?= canada_partner_h($value('discussion_date', $today)) ?>"></div>
        <div><label>Date client accepted</label><input type="date" name="accepted_date" value="<?= canada_partner_h($value('accepted_date')) ?>"></div>
        <div><label>Service starting date</label><input type="date" name="service_start_date" value="<?= canada_partner_h($value('service_start_date')) ?>"></div>
        <div><label>Next follow-up</label><input type="date" name="next_followup" value="<?= canada_partner_h($value('next_followup')) ?>"></div>
        <div>
          <label>Responsible staff</label>
          <select name="responsible_admin_id">
            <option value="0">Not assigned</option>
            <?php $staffId = (int) $value('responsible_admin_id', (string) $adminId); ?>
            <?php foreach ($staff as $person): ?>
              <option value="<?= (int) $person['id'] ?>" <?= $staffId === (int) $person['id'] ? 'selected' : '' ?>><?= canada_partner_h($person['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label>Total service fee (RWF)</label>
          <input name="service_fee" id="service_fee" type="number" min="0" step="1" value="<?= canada_partner_h($value('service_fee', '0')) ?>">
        </div>
      </div>
      <label>Partner remarks</label>
      <textarea name="partner_remarks"><?= canada_partner_h($value('partner_remarks')) ?></textarea>
    </div>

    <div class="card">
      <strong>Decision or certificate</strong>
      <div class="grid">
        <div><label>Date</label><input type="date" name="decision_date" value="<?= canada_partner_h($value('decision_date')) ?>"></div>
        <div><label>Outcome</label><input name="decision_outcome" value="<?= canada_partner_h($value('decision_outcome')) ?>"></div>
      </div>
      <label>Supporting document</label>
      <input type="file" name="decision_document" accept=".pdf,.jpg,.jpeg,.png,.webp">
      <?php if ($client && (string) $client['decision_document'] !== ''): ?>
        <p><a href="<?= canada_partner_h((string) $client['decision_document']) ?>" target="_blank">Open the current document</a></p>
      <?php endif; ?>
      <p class="row-actions"><button type="submit">Save client details</button></p>
    </div>
  </form>
</div>
<?php if ($copy !== ''): ?>
<script>
document.getElementById('copy-status')?.addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(<?= json_encode($copy) ?>);
    document.getElementById('copy-status').textContent = 'Copied';
  } catch (e) {
    document.getElementById('copy-status').textContent = 'Could not copy';
  }
});
</script>
<?php endif; ?>
<script>
const amountPaid = <?= json_encode($amountPaid) ?>;
const serviceFee = <?= json_encode($serviceFee) ?>;
const commissionReceived = <?= json_encode($commissionReceived) ?>;
const payRate = <?= json_encode($payRate) ?>;
function rwf(amount) {
  return 'RWF ' + Math.round(Number(amount) || 0).toLocaleString('en-US');
}
function refreshPaymentPreview() {
  const input = document.getElementById('payment-amount');
  const preview = document.getElementById('payment-preview');
  if (!input || !preview) return;
  const typed = parseFloat(input.value) || 0;
  const commission = Math.round(typed * payRate / 100);
  const totalPaid = amountPaid + typed;
  const totalEarned = Math.round(totalPaid * payRate / 100);
  const balance = Math.max(0, Math.round(serviceFee - totalPaid));
  if (typed <= 0) {
    preview.innerHTML = 'Type any amount. Example: <strong>180000</strong> → commission <strong>' + rwf(180000 * payRate / 100) + '</strong> (' + payRate + '%).';
    return;
  }
  preview.innerHTML = 'This payment <strong>' + rwf(typed) + '</strong> → automatic commission <strong>' + rwf(commission) + '</strong> ('
    + payRate + '%).<br>After save: paid <strong>' + rwf(totalPaid) + '</strong> · earned <strong>'
    + rwf(totalEarned) + '</strong> · balance <strong>' + rwf(balance) + '</strong>.';
}
const paymentAmount = document.getElementById('payment-amount');
if (paymentAmount) {
  paymentAmount.addEventListener('input', refreshPaymentPreview);
  document.querySelectorAll('.pay-preset, #pay-full').forEach((btn) => {
    btn.addEventListener('click', () => {
      paymentAmount.value = btn.getAttribute('data-amount') || '';
      paymentAmount.dispatchEvent(new Event('input'));
      paymentAmount.focus();
    });
  });
  refreshPaymentPreview();
}
</script>
</body>
</html>

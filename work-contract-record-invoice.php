<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/work_contract_invoice.php';

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}

$countryKey = trim((string) ($_GET['country'] ?? $_POST['country'] ?? ''));
$cfg = wc_invoice_country($countryKey);
if (!$cfg) {
    http_response_code(400);
    exit('Invalid work contract country.');
}
if ($countryKey === 'portugal') {
    require_once __DIR__ . '/helpers/portugal_work_contract.php';
    portugal_contract_staff($conn);
}

wc_invoice_ensure_schema($conn);
wc_invoice_ensure_contract_table($conn, $cfg);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$flashKey = 'wc_invoice_flash_' . $countryKey;
$flash = $_SESSION[$flashKey] ?? null;
unset($_SESSION[$flashKey]);

$error = '';
$contractId = (int) ($_GET['contract_id'] ?? $_POST['contract_id'] ?? 0);
$search = trim((string) ($_GET['q'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $token)) {
        $error = 'The form expired. Refresh the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'resend_email') {
        $invoiceNo = trim((string) ($_POST['invoice_no'] ?? ''));
        $res = wc_invoice_resend_email($conn, $invoiceNo);
        $_SESSION[$flashKey] = [
            'resend_ok' => $res['ok'],
            'resend_message' => $res['message'],
        ];
        header('Location: work-contract-record-invoice.php?country=' . urlencode($countryKey) . '&contract_id=' . $contractId);
        exit;
    } else {
        $amounts = [];
        $posted = $_POST['amount'] ?? [];
        if (is_array($posted)) {
            foreach ($posted as $code => $value) {
                $amounts[(string) $code] = (float) $value;
            }
        }
        try {
            $result = wc_invoice_record(
                $conn,
                $cfg,
                $contractId,
                $amounts,
                trim((string) ($_POST['payment_method'] ?? '')),
                trim((string) ($_POST['comment'] ?? '')),
                !empty($_POST['email_client'])
            );
            $_SESSION[$flashKey] = $result;
            header('Location: work-contract-record-invoice.php?country=' . urlencode($countryKey) . '&contract_id=' . $contractId);
            exit;
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('work contract invoice record: ' . $e->getMessage());
            $error = 'The invoice could not be saved. Try again.';
        }
    }
}

$contract = null;
$summary = null;
$history = [];
if ($contractId > 0) {
    $contract = wc_invoice_fetch_contract($conn, $cfg, $contractId);
    if ($contract) {
        $summary = wc_invoice_summary($conn, $cfg, $contractId);
        $history = wc_invoice_history($conn, $countryKey, $contractId);
    }
}

$list = [];
if (!$contract) {
    $table = (string) $cfg['table'];
    $whereParts = ['1=1'];
    $params = [];
    $types = '';
    if ($cfg['variant'] !== null) {
        $whereParts[] = 'contract_variant = ?';
        $params[] = (string) $cfg['variant'];
        $types .= 's';
    }
    if ($search !== '') {
        $whereParts[] = '(client_name LIKE ? OR email LIKE ? OR reference_number LIKE ? OR passport_number LIKE ?)';
        $like = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $types .= 'ssss';
    }
    $sql = "SELECT id, reference_number, client_name, email, status, created_at
            FROM `{$table}` WHERE " . implode(' AND ', $whereParts) . ' ORDER BY id DESC LIMIT 50';
    $lst = $conn->prepare($sql);
    if ($lst) {
        if ($params) {
            $lst->bind_param($types, ...$params);
        }
        $lst->execute();
        $list = $lst->get_result()->fetch_all(MYSQLI_ASSOC);
        $lst->close();
    }
}

$paidMap = wc_invoice_paid_totals_map($conn, $countryKey);
$programTotal = wc_invoice_program_total($cfg);
$currency = (string) $cfg['currency'];

function wc_inv_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function wc_inv_money(float $amount, string $currency): string
{
    return $currency . ' ' . number_format($amount, 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Record Invoice · <?= wc_inv_h((string) $cfg['label']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --wc-green:#2f5d28; --wc-bg:#eef5ec; --wc-border:#d7e4d3; }
        body { background:var(--wc-bg); color:#1c1917; font-family:"Segoe UI",-apple-system,BlinkMacSystemFont,Roboto,sans-serif; }
        .page-head { background:var(--wc-green); color:#fff; padding:1.25rem 0 1.35rem; margin-bottom:1.25rem; }
        .page-head p { max-width:46rem; color:#d7e4d3; }
        .panel { background:#fff; border:1px solid var(--wc-border); border-radius:16px; box-shadow:0 8px 24px rgba(28,25,23,.05); }
        .candidate-strip { display:flex; justify-content:space-between; gap:1rem; flex-wrap:wrap; padding:1rem 1.15rem; border-bottom:1px solid #e9f0e7; }
        .total-banner { margin:1rem 1.15rem 0; border-radius:12px; background:#f4faf2; border:1px solid #cde0c7; color:var(--wc-green); text-align:center; padding:.85rem 1rem; font-weight:700; }
        .balance-row { display:grid; grid-template-columns:repeat(3,1fr); gap:.75rem; padding:1rem 1.15rem 0; }
        .balance-box { background:#f8fbf7; border:1px solid #e6efe3; border-radius:12px; padding:.75rem .9rem; }
        .balance-box span { display:block; font-size:.75rem; color:#57534e; }
        .balance-box strong { font-size:1.05rem; }
        .progress-wrap { padding:.75rem 1.15rem 0; }
        .progress { height:8px; background:#e6efe3; }
        .fee-grid { display:grid; grid-template-columns:repeat(<?= min(3, count($cfg['items'])) ?>,minmax(0,1fr)); gap:.85rem; padding:1rem 1.15rem 1.15rem; }
        .fee-card { border:1px solid var(--wc-border); border-radius:14px; padding:.9rem .95rem 1rem; background:#fff; display:flex; flex-direction:column; min-width:0; }
        .fee-card.partial { border-color:#f5c16c; background:#fffaf2; }
        .fee-card.paid { border-color:#8dcea6; background:#f3fbf6; }
        .fee-card .label { font-size:.78rem; font-weight:700; letter-spacing:.04em; text-transform:uppercase; color:#57534e; }
        .fee-card .amount { font-size:1.4rem; font-weight:800; color:var(--wc-green); line-height:1.2; margin:.2rem 0 .45rem; }
        .fee-card .when { font-size:.82rem; color:#44403c; margin-bottom:.55rem; }
        .mini-stats { display:flex; justify-content:space-between; font-size:.78rem; margin-bottom:.45rem; }
        .pay-row { display:flex; gap:.4rem; margin-top:auto; }
        .pay-row input { font-weight:700; }
        .action-bar { display:flex; flex-wrap:wrap; gap:.75rem; align-items:end; padding:0 1.15rem 1.15rem; }
        .this-entry { min-width:11rem; background:var(--wc-green); color:#eef5ec; border-radius:12px; padding:.65rem .9rem; }
        .this-entry span { display:block; font-size:.72rem; opacity:.85; }
        .this-entry strong { font-size:1.2rem; color:#fff; }
        .btn-green { background:var(--wc-green); color:#fff; border:none; }
        .btn-green:hover { background:#23471e; color:#fff; }
        @media (max-width: 991.98px) { .fee-grid, .balance-row { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<div class="page-head">
    <div class="container-fluid px-3 px-md-4">
        <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
            <div>
                <h1 class="h4 mb-1"><i class="fas fa-file-invoice-dollar me-2"></i>Record Invoice · <?= wc_inv_h((string) $cfg['label']) ?></h1>
                <p class="mb-0 small"><?= wc_inv_h((string) $cfg['program_title']) ?> — <?= count($cfg['items']) ?> installments, <?= wc_inv_money($programTotal, $currency) ?> in total.</p>
            </div>
            <div class="d-flex gap-2">
                <a class="btn btn-outline-light btn-sm" href="admin-work-contracts-hub.php"><i class="fas fa-globe me-1"></i>All Countries</a>
                <a class="btn btn-light btn-sm" href="<?= wc_inv_h((string) $cfg['contracts_url']) ?>"><i class="fas fa-arrow-left me-1"></i>Contracts</a>
            </div>
        </div>
    </div>
</div>

<div class="container-fluid px-3 px-md-4 pb-5">
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= wc_inv_h($error) ?></div>
    <?php endif; ?>

    <?php if (is_array($flash) && isset($flash['resend_message'])): ?>
        <div class="alert alert-<?= !empty($flash['resend_ok']) ? 'success' : 'warning' ?>">
            <?= wc_inv_h((string) $flash['resend_message']) ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($flash) && !empty($flash['invoice_no'])): ?>
        <div class="alert alert-success d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                Invoice <strong><?= wc_inv_h((string) $flash['invoice_no']) ?></strong> recorded
                for <?= wc_inv_money((float) ($flash['total'] ?? 0), $currency) ?>.
                <?php if (!empty($flash['emailed'])): ?>
                    <strong>Official PDF receipt emailed to the client.</strong>
                <?php elseif (!empty($flash['email_error'])): ?>
                    <span class="text-danger"><?= wc_inv_h((string) $flash['email_error']) ?></span>
                <?php endif; ?>
            </div>
            <a class="btn btn-dark btn-sm" target="_blank" href="work-contract-invoice-print.php?no=<?= urlencode((string) $flash['invoice_no']) ?>">
                <i class="fas fa-print me-1"></i>Print receipt
            </a>
        </div>
    <?php endif; ?>

    <?php if ($contractId > 0 && !$contract): ?>
        <div class="alert alert-warning">That contract was not found.</div>
    <?php endif; ?>

    <?php if (!$contract): ?>
        <form class="row g-2 mb-3" method="get">
            <input type="hidden" name="country" value="<?= wc_inv_h($countryKey) ?>">
            <div class="col-12 col-md-8">
                <input type="search" name="q" class="form-control" placeholder="Search name, email, reference, or passport" value="<?= wc_inv_h($search) ?>">
            </div>
            <div class="col-12 col-md-4">
                <button class="btn btn-green w-100"><i class="fas fa-search me-1"></i>Find client</button>
            </div>
        </form>
        <div class="panel">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr><th>Client</th><th>Status</th><th>Paid</th><th>Remaining</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$list): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No contracts found for <?= wc_inv_h((string) $cfg['label']) ?>.</td></tr>
                    <?php else: foreach ($list as $row):
                        $paid = $paidMap[(int) $row['id']] ?? 0.0;
                        $left = max(0, $programTotal - $paid);
                        $name = trim((string) ($row['client_name'] ?? ''));
                    ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= wc_inv_h($name !== '' ? $name : 'Not signed yet') ?></div>
                                <div class="small text-muted"><?= wc_inv_h((string) ($row['email'] ?? '')) ?></div>
                                <code class="small"><?= wc_inv_h((string) ($row['reference_number'] ?? '')) ?></code>
                            </td>
                            <td class="small">
                                <span class="badge text-bg-<?= (($row['status'] ?? '') === 'signed') ? 'success' : 'secondary' ?>">
                                    <?= wc_inv_h((string) ($row['status'] ?? 'pending')) ?>
                                </span>
                            </td>
                            <td><?= wc_inv_money($paid, $currency) ?></td>
                            <td class="<?= $left <= 0 ? 'text-success fw-semibold' : '' ?>"><?= wc_inv_money($left, $currency) ?></td>
                            <td class="text-end">
                                <a class="btn btn-green btn-sm" href="work-contract-record-invoice.php?country=<?= urlencode($countryKey) ?>&contract_id=<?= (int) $row['id'] ?>">Record</a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php else:
        $name = trim((string) ($contract['client_name'] ?? ''));
        $pct = $programTotal > 0 ? min(100, (int) round(($summary['paid_total'] / $programTotal) * 100)) : 0;
    ?>
        <form method="post" id="invoiceForm" class="panel">
            <input type="hidden" name="csrf_token" value="<?= wc_inv_h((string) $_SESSION['csrf_token']) ?>">
            <input type="hidden" name="country" value="<?= wc_inv_h($countryKey) ?>">
            <input type="hidden" name="contract_id" value="<?= (int) $contract['id'] ?>">
            <div class="candidate-strip">
                <div>
                    <div class="fw-bold fs-5"><?= wc_inv_h($name !== '' ? $name : 'Not signed yet') ?></div>
                    <div class="small text-muted">
                        <?= wc_inv_h((string) ($contract['email'] ?? '')) ?>
                        <?php if (!empty($contract['phone'])): ?> · <?= wc_inv_h((string) $contract['phone']) ?><?php endif; ?>
                        <?php if (!empty($contract['passport_number'])): ?> · Passport <?= wc_inv_h((string) $contract['passport_number']) ?><?php endif; ?>
                    </div>
                    <code class="small"><?= wc_inv_h((string) ($contract['reference_number'] ?? '')) ?></code>
                </div>
                <div class="text-md-end">
                    <a class="small" href="work-contract-record-invoice.php?country=<?= urlencode($countryKey) ?>">Choose another client</a>
                </div>
            </div>
            <div class="total-banner"><?= wc_inv_h((string) $cfg['total_words']) ?> (<?= wc_inv_money($programTotal, $currency) ?>)</div>
            <div class="balance-row">
                <div class="balance-box"><span>Expected</span><strong><?= wc_inv_money($summary['program_total'], $currency) ?></strong></div>
                <div class="balance-box"><span>Paid so far</span><strong class="text-success"><?= wc_inv_money($summary['paid_total'], $currency) ?></strong></div>
                <div class="balance-box"><span>Remaining</span><strong class="text-danger"><?= wc_inv_money($summary['remaining_total'], $currency) ?></strong></div>
            </div>
            <div class="progress-wrap">
                <div class="progress" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar" style="width:<?= $pct ?>%;background:#2f5d28;"></div>
                </div>
                <div class="small text-muted mt-1"><?= $pct ?>% of the package is recorded.</div>
            </div>
            <div class="fee-grid">
                <?php foreach ($summary['items'] as $item): ?>
                    <article class="fee-card <?= wc_inv_h($item['status']) ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="label"><?= wc_inv_h($item['name']) ?></div>
                            <?php if ($item['status'] === 'paid'): ?>
                                <span class="badge text-bg-success">Paid</span>
                            <?php elseif ($item['status'] === 'partial'): ?>
                                <span class="badge text-bg-warning">Part paid</span>
                            <?php endif; ?>
                        </div>
                        <div class="amount"><?= wc_inv_money((float) $item['amount'], $currency) ?></div>
                        <p class="when"><?= wc_inv_h($item['when']) ?></p>
                        <div class="mini-stats">
                            <span>Paid <?= wc_inv_money((float) $item['paid'], $currency) ?></span>
                            <span>Left <?= wc_inv_money((float) $item['remaining'], $currency) ?></span>
                        </div>
                        <div class="pay-row">
                            <input type="number" class="form-control amount-input" name="amount[<?= wc_inv_h($item['code']) ?>]" min="0" max="<?= wc_inv_h(number_format((float) $item['remaining'], 2, '.', '')) ?>" step="0.01" placeholder="0.00" value="" data-max="<?= wc_inv_h(number_format((float) $item['remaining'], 2, '.', '')) ?>" <?= $item['remaining'] <= 0 ? 'disabled' : '' ?>>
                            <?php if ($item['remaining'] > 0): ?>
                                <button type="button" class="btn btn-outline-success btn-sm pay-rest" data-amount="<?= wc_inv_h(number_format((float) $item['remaining'], 2, '.', '')) ?>">Pay rest</button>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="action-bar">
                <div class="this-entry"><span>This invoice</span><strong id="entryTotal"><?= wc_inv_h($currency) ?> 0.00</strong></div>
                <div style="min-width:12rem;">
                    <label class="form-label small mb-1" for="payment_method">Payment method</label>
                    <select class="form-select" id="payment_method" name="payment_method" required>
                        <option value="Cash">Cash</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Mobile Money">Mobile Money</option>
                    </select>
                </div>
                <div class="flex-grow-1" style="min-width:14rem;">
                    <label class="form-label small mb-1" for="comment">Comment / reference</label>
                    <input class="form-control" id="comment" name="comment" maxlength="500" placeholder="Optional note or transfer reference">
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="email_client" name="email_client" value="1" checked>
                    <label class="form-check-label small fw-semibold" for="email_client">Email receipt to client</label>
                </div>
                <button type="submit" class="btn btn-green px-4" <?= $summary['remaining_total'] <= 0 ? 'disabled' : '' ?>>
                    <i class="fas fa-save me-1"></i>Record &amp; Send Invoice
                </button>
            </div>
        </form>

        <div class="panel mt-3">
            <div class="p-3 pb-0"><h2 class="h6 mb-0">Invoices for this client</h2></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead class="table-light"><tr><th>Receipt</th><th>Items</th><th>Amount</th><th>Method</th><th>Recorded</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (!$history): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No invoice has been recorded yet.</td></tr>
                    <?php else: foreach ($history as $inv): ?>
                        <tr>
                            <td><code><?= wc_inv_h((string) $inv['invoice_no']) ?></code></td>
                            <td class="small">
                                <?php foreach ($inv['lines'] as $line): ?>
                                    <div><?= wc_inv_h((string) $line['item_name']) ?> · <?= wc_inv_money((float) $line['amount'], $currency) ?></div>
                                <?php endforeach; ?>
                            </td>
                            <td class="fw-semibold"><?= wc_inv_money((float) $inv['total_amount'], $currency) ?></td>
                            <td class="small">
                                <?= wc_inv_h((string) $inv['payment_method']) ?>
                                <?php if (!empty($inv['comment'])): ?><div class="text-muted"><?= wc_inv_h((string) $inv['comment']) ?></div><?php endif; ?>
                            </td>
                            <td class="small">
                                <?= date('M j, Y', strtotime((string) $inv['created_at'])) ?>
                                <?php if (!empty($inv['recorded_by_name'])): ?><div class="text-muted"><?= wc_inv_h((string) $inv['recorded_by_name']) ?></div><?php endif; ?>
                                <?php if (!empty($inv['emailed_at'])): ?><div class="text-success"><i class="fas fa-check-circle me-1"></i>Emailed</div><?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex gap-1 flex-wrap">
                                    <a class="btn btn-outline-dark btn-sm" target="_blank" href="work-contract-invoice-print.php?no=<?= urlencode((string) $inv['invoice_no']) ?>">Print</a>
                                    <form method="post" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?= wc_inv_h((string) $_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="country" value="<?= wc_inv_h($countryKey) ?>">
                                        <input type="hidden" name="contract_id" value="<?= (int) $contract['id'] ?>">
                                        <input type="hidden" name="action" value="resend_email">
                                        <input type="hidden" name="invoice_no" value="<?= wc_inv_h((string) $inv['invoice_no']) ?>">
                                        <button type="submit" class="btn btn-outline-success btn-sm">
                                            <i class="fas fa-envelope me-1"></i><?= !empty($inv['emailed_at']) ? 'Resend' : 'Send Email' ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
<script>
(function () {
    const form = document.getElementById('invoiceForm');
    if (!form) return;
    const currency = <?= json_encode($currency) ?>;
    const totalEl = document.getElementById('entryTotal');
    const inputs = Array.from(form.querySelectorAll('.amount-input'));
    let entrySum = 0;
    function refresh() {
        entrySum = 0;
        inputs.forEach(function (input) {
            if (input.disabled) return;
            const max = Number(input.dataset.max || 0);
            let value = Number(input.value || 0);
            if (value < 0) value = 0;
            if (value > max) { value = max; input.value = max.toFixed(2); }
            entrySum += value;
        });
        totalEl.textContent = currency + ' ' + entrySum.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    inputs.forEach(function (input) { input.addEventListener('input', refresh); });
    form.querySelectorAll('.pay-rest').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const input = btn.parentElement.querySelector('.amount-input');
            if (!input || input.disabled) return;
            input.value = Number(btn.dataset.amount || 0).toFixed(2);
            refresh();
        });
    });
    form.addEventListener('submit', function (event) {
        refresh();
        if (entrySum <= 0) {
            event.preventDefault();
            alert('Enter an amount on at least one installment.');
        }
    });
})();
</script>
</body>
</html>

<?php
declare(strict_types=1);

/**
 * Add CAD 500 Licensed Immigration Consultant or Lawyer Fees to all Canada visa packages
 * and bump fee_packages.total_amount / total_expected accordingly.
 *
 * CLI: php seed_canada_licensed_consultant_fee.php
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/canada_visa_consultant_notice.php';

$feeName = PCVC_CANADA_CONSULTANT_FEE_NAME;
$feeAmount = PCVC_CANADA_CONSULTANT_FEE_AMOUNT;
$currency = 'CAD';

$codes = pcvc_canada_visa_package_codes();

echo "Seeding Canada licensed consultant fee (CAD {$feeAmount})...\n";

foreach ($codes as $code) {
    $stmt = $conn->prepare('SELECT id, total_amount, title FROM fee_packages WHERE code = ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException($conn->error);
    }
    $stmt->bind_param('s', $code);
    $stmt->execute();
    $pkg = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pkg) {
        echo "  SKIP {$code}: package not found\n";
        continue;
    }

    $packageId = (int) $pkg['id'];

    $find = $conn->prepare('SELECT id, amount FROM fee_items WHERE package_id = ? AND name = ? LIMIT 1');
    if (!$find) {
        throw new RuntimeException($conn->error);
    }
    $find->bind_param('is', $packageId, $feeName);
    $find->execute();
    $existing = $find->get_result()->fetch_assoc();
    $find->close();

    if ($existing) {
        $itemId = (int) $existing['id'];
        $oldAmt = (float) $existing['amount'];
        if (abs($oldAmt - $feeAmount) > 0.001) {
            $upd = $conn->prepare('UPDATE fee_items SET amount = ?, currency = ? WHERE id = ?');
            $upd->bind_param('dsi', $feeAmount, $currency, $itemId);
            $upd->execute();
            $upd->close();
            echo "  UPDATED item {$code}: {$feeName} {$oldAmt} -> {$feeAmount}\n";
        } else {
            echo "  OK item {$code}: already present\n";
        }
    } else {
        $ins = $conn->prepare(
            'INSERT INTO fee_items (package_id, name, amount, currency) VALUES (?, ?, ?, ?)'
        );
        $ins->bind_param('isds', $packageId, $feeName, $feeAmount, $currency);
        $ins->execute();
        $ins->close();
        echo "  ADDED item {$code}: {$feeName} {$feeAmount}\n";
    }

    // Recalculate package total from fee_items sum (source of truth for invoice recording)
    $sumStmt = $conn->prepare('SELECT COALESCE(SUM(amount), 0) AS s FROM fee_items WHERE package_id = ?');
    $sumStmt->bind_param('i', $packageId);
    $sumStmt->execute();
    $sum = (float) ($sumStmt->get_result()->fetch_assoc()['s'] ?? 0);
    $sumStmt->close();

    $oldTotal = (float) $pkg['total_amount'];
    if (abs($oldTotal - $sum) > 0.001) {
        $updPkg = $conn->prepare(
            'UPDATE fee_packages SET total_amount = ?, total_expected = ? WHERE id = ?'
        );
        $updPkg->bind_param('ddi', $sum, $sum, $packageId);
        $updPkg->execute();
        $updPkg->close();
        echo "  TOTAL {$code}: {$oldTotal} -> {$sum} ({$pkg['title']})\n";
    } else {
        echo "  TOTAL {$code}: {$sum} (unchanged)\n";
    }
}

echo "Done.\n";

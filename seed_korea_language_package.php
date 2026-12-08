<?php
declare(strict_types=1);

/**
 * Seed Study Korean Language in South Korea package (p721) for invoice recording.
 *
 * CLI: php seed_korea_language_package.php
 */

require_once __DIR__ . '/db.php';

$code = 'p721';
$title = '7.22 Study Korean Language in South Korea (Self-Sponsored)';
$currency = 'USD';
$total = 2500.00;
$items = [
    ['name' => 'Registration and Application Follow-up Fees', 'amount' => 500.00],
    ['name' => 'Service Fees (After Visa Approval)', 'amount' => 2000.00],
];

echo "Seeding {$code}...\n";

$stmt = $conn->prepare('SELECT id, total_amount, title FROM fee_packages WHERE code = ? LIMIT 1');
if (!$stmt) {
    throw new RuntimeException($conn->error);
}
$stmt->bind_param('s', $code);
$stmt->execute();
$pkg = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($pkg) {
    $packageId = (int) $pkg['id'];
    $upd = $conn->prepare(
        'UPDATE fee_packages SET title = ?, currency = ?, total_amount = ?, total_expected = ? WHERE id = ?'
    );
    $upd->bind_param('ssddi', $title, $currency, $total, $total, $packageId);
    $upd->execute();
    $upd->close();
    echo "  Updated package id={$packageId}\n";
} else {
    $ins = $conn->prepare(
        'INSERT INTO fee_packages (code, title, currency, total_amount, total_expected) VALUES (?, ?, ?, ?, ?)'
    );
    $ins->bind_param('sssdd', $code, $title, $currency, $total, $total);
    if (!$ins->execute()) {
        throw new RuntimeException('Insert fee_packages failed: ' . $ins->error);
    }
    $packageId = (int) $conn->insert_id;
    $ins->close();
    echo "  Created package id={$packageId}\n";
}

foreach ($items as $item) {
    $name = $item['name'];
    $amount = $item['amount'];
    $find = $conn->prepare('SELECT id, amount FROM fee_items WHERE package_id = ? AND name = ? LIMIT 1');
    $find->bind_param('is', $packageId, $name);
    $find->execute();
    $existing = $find->get_result()->fetch_assoc();
    $find->close();

    if ($existing) {
        $itemId = (int) $existing['id'];
        if (abs((float) $existing['amount'] - $amount) > 0.001) {
            $upd = $conn->prepare('UPDATE fee_items SET amount = ?, currency = ? WHERE id = ?');
            $upd->bind_param('dsi', $amount, $currency, $itemId);
            $upd->execute();
            $upd->close();
            echo "  Updated item: {$name} -> {$amount}\n";
        } else {
            echo "  OK item: {$name}\n";
        }
    } else {
        $ins = $conn->prepare(
            'INSERT INTO fee_items (package_id, name, amount, currency) VALUES (?, ?, ?, ?)'
        );
        $ins->bind_param('isds', $packageId, $name, $amount, $currency);
        if (!$ins->execute()) {
            throw new RuntimeException('Insert fee_items failed: ' . $ins->error);
        }
        $ins->close();
        echo "  Added item: {$name} {$amount}\n";
    }
}

$sumStmt = $conn->prepare('SELECT COALESCE(SUM(amount), 0) AS s FROM fee_items WHERE package_id = ?');
$sumStmt->bind_param('i', $packageId);
$sumStmt->execute();
$sum = (float) ($sumStmt->get_result()->fetch_assoc()['s'] ?? 0);
$sumStmt->close();

$updPkg = $conn->prepare('UPDATE fee_packages SET total_amount = ?, total_expected = ? WHERE id = ?');
$updPkg->bind_param('ddi', $sum, $sum, $packageId);
$updPkg->execute();
$updPkg->close();

echo "  TOTAL {$code}: {$sum} {$currency}\n";
echo "Done.\n";

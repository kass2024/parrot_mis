<?php
require_once __DIR__ . '/db.php';
header('Content-Type: application/json');

/*
|--------------------------------------------------------------------------
| PURPOSE
|--------------------------------------------------------------------------
| 1. Load ALL fee packages (once)
| 2. Load TOTAL amount paid for an application
| 3. NO auto assignment
| 4. NO fee items here
|--------------------------------------------------------------------------
|
| JS sends: student_id
| DB uses: application_id
|--------------------------------------------------------------------------
*/

$applicationId = isset($_GET['student_id'])
  ? (int) $_GET['student_id']
  : 0;

$sourceTable = trim((string) ($_GET['table'] ?? ''));

if ($applicationId <= 0) {
  echo json_encode([
    'packages' => [],
    'paid'     => 0
  ]);
  exit;
}

/*
|--------------------------------------------------------------------------
| Preferred contract package order
|--------------------------------------------------------------------------
*/
$contractPackageOrder = [
  // Canada-first display order (matches student-contract Article 7)
  'p70' => 1,
  'p74' => 2,
  'p75' => 3,
  'p75promo' => 3.1,
  'p76' => 4,
  'p77loa' => 5,
  'p77loalawyer' => 6,
  'p714' => 7,
  'p719' => 8,
  'p720' => 9,
  'p710' => 10,
  'p710b' => 11,
  'p710promo' => 12,
  'p7tcf1' => 12.1,
  'p7tcf2' => 12.2,
  'p716' => 13,
  'p717' => 14,
  'p71' => 15,
  'p72' => 16,
  'p711' => 17,
  'p73' => 18,
  'p712' => 19,
  'p718' => 20,
  'p77' => 21,
  'p721' => 22,
  'p78' => 23,
  'p713' => 24,
  'p79' => 25,
  'p715' => 26,
];

/*
|--------------------------------------------------------------------------
| 1. LOAD ALL PACKAGES (FOR DROPDOWN)
|--------------------------------------------------------------------------
*/
$packages = [];

$sql = "
  SELECT id, code, title, total_amount, currency
  FROM fee_packages
  WHERE code NOT LIKE '%removed'
    AND title NOT LIKE '[REMOVED]%'
  ORDER BY id ASC
";

$result = $conn->query($sql);

if ($result) {
  while ($row = $result->fetch_assoc()) {
    $code = (string) ($row['code'] ?? '');
    $packages[] = [
      'id'           => (int) $row['id'],
      'code'         => $code,
      'name'         => $row['title'],     // 👈 JS uses `name`
      'total_amount' => (float) $row['total_amount'],
      'currency'     => $row['currency'],
      '_sort'        => $contractPackageOrder[$code] ?? (1000 + (int) $row['id']),
    ];
  }
}

usort($packages, static function (array $a, array $b): int {
  if ($a['_sort'] === $b['_sort']) {
    return $a['id'] <=> $b['id'];
  }
  return $a['_sort'] <=> $b['_sort'];
});

$packages = array_map(static function (array $pkg): array {
  unset($pkg['_sort'], $pkg['code']);
  return $pkg;
}, $packages);

/*
|--------------------------------------------------------------------------
| 2. LOAD TOTAL PAID (APPLICATION-WIDE)
|--------------------------------------------------------------------------
*/
$paid = 0.0;

if ($sourceTable !== '') {
  $stmt = $conn->prepare("
    SELECT COALESCE(SUM(amount_paid), 0)
    FROM application_payments
    WHERE application_id = ? AND source_table = ?
  ");
  if ($stmt) {
    $stmt->bind_param("is", $applicationId, $sourceTable);
    $stmt->execute();
    $stmt->bind_result($paid);
    $stmt->fetch();
    $stmt->close();
  }
} else {
  $stmt = $conn->prepare("
    SELECT COALESCE(SUM(amount_paid), 0)
    FROM application_payments
    WHERE application_id = ?
  ");
  if ($stmt) {
    $stmt->bind_param("i", $applicationId);
    $stmt->execute();
    $stmt->bind_result($paid);
    $stmt->fetch();
    $stmt->close();
  }
}

echo json_encode([
  'packages' => $packages,
  'paid'     => (float) $paid
]);

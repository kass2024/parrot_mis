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
  'p75promo' => 4,
  'p76' => 5,
  'p77loa' => 6,
  'p77loalawyer' => 7,
  'p714' => 8,
  'p719' => 9,
  'p720' => 10,
  'p710' => 11,
  'p710b' => 12,
  'p710promo' => 13,
  'p7tcf1' => 14,
  'p7tcf2' => 14.1,
  'p716' => 15,
  'p717' => 16,
  'p71' => 17,
  'p72' => 18,
  'p711' => 19,
  'p73' => 20,
  'p712' => 21,
  'p718' => 22,
  'p77' => 23,
  'p721' => 24,
  'p78' => 25,
  'p713' => 26,
  'p79' => 27,
  'p715' => 28,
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

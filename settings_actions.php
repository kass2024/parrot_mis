<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/company_view_as.php';
header('Content-Type: application/json');

if (!isset($_SESSION['role']) || !pcvc_is_superadmin_role($_SESSION['role'])) {
  echo json_encode(['ok' => false, 'msg' => 'Unauthorized']);
  exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$action = $data['action'] ?? '';

if ($action === 'delete_program') {
  if (!pcvc_can_manage_hq_university_catalog($conn)) {
    echo json_encode(['ok' => false, 'msg' => pcvc_hq_university_catalog_mutation_denied_message()]);
    exit;
  }
  $id = (int)($data['id'] ?? 0);
  if (!$id) {
    echo json_encode(['ok' => false, 'msg' => 'Invalid ID']);
    exit;
  }

  $stmt = mysqli_prepare($conn, "DELETE FROM programs WHERE id = ?");
  mysqli_stmt_bind_param($stmt, 'i', $id);
  mysqli_stmt_execute($stmt);

  echo json_encode(['ok' => true]);
  exit;
}

echo json_encode(['ok' => false, 'msg' => 'Invalid action']);

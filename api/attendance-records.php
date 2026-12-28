<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../helpers/attendance_checkout.php';
require_once __DIR__ . '/../helpers/daily_attendance_notify.php';
header("Content-Type: application/json");

// =============================================================
// 1. ONLY POST REQUESTS
// =============================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Invalid request method"]);
    exit;
}

// =============================================================
// 2. ALWAYS use POST admin_id (NO SESSIONS for Android compatibility)
// =============================================================
$admin_id = intval($_POST['admin_id'] ?? 0);

if ($admin_id <= 0) {
    echo json_encode(["status" => "error", "message" => "admin_id missing"]);
    exit;
}

// =============================================================
// 3. CLEAN INPUTS
// =============================================================
$action   = $_POST['action'] ?? '';
$lat      = floatval($_POST['lat'] ?? 0);
$lng      = floatval($_POST['lng'] ?? 0);
$is_mock  = intval($_POST['mock'] ?? 0);
$location = trim($_POST['location'] ?? 'Unknown');
$legacyTimezone = pcvc_attendance_legacy_timezone($_POST['timezone'] ?? null);
$nowUtc = pcvc_attendance_now();
$now = $nowUtc->format('Y-m-d H:i:s');
$isWeekend = (int) $nowUtc->format('N') >= 6;

// =============================================================
// 4. BLOCK FAKE GPS
// =============================================================
if ($is_mock == 1) {
    echo json_encode(["status" => "error", "message" => "Fake GPS detected"]);
    exit;
}

// =============================================================
// 5. LOAD OFFICE COORDINATES
// =============================================================
$q = $conn->prepare("
    SELECT o.latitude, o.longitude, o.radius_meters
    FROM admins a
    LEFT JOIN offices o ON a.office_id = o.id
    WHERE a.id = ?
");
$q->bind_param("i", $admin_id);
$q->execute();
$q->bind_result($officeLat, $officeLng, $officeRadius);
$q->fetch();
$q->close();

if (!$officeLat || !$officeLng || !$officeRadius) {
    echo json_encode(["status" => "error", "message" => "Office not configured"]);
    exit;
}

// =============================================================
// 6. CALCULATE DISTANCE
// =============================================================
function geoDistance($lat1, $lon1, $lat2, $lon2) {
    $earth = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);

    $a = sin($dLat/2)**2 +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon/2)**2;

    return $earth * (2 * atan2(sqrt($a), sqrt(1 - $a)));
}

$distance = geoDistance($lat, $lng, $officeLat, $officeLng);

// =============================================================
// 7. GEO-FENCE CHECK
// =============================================================
if ($distance > $officeRadius) {
    echo json_encode([
        "status" => "error",
        "message" => "Outside office radius",
        "distance" => round($distance),
        "radius" => $officeRadius
    ]);
    exit;
}

// =============================================================
// 8. CHECK-IN LOGIC
// =============================================================
if ($action === "checkin") {
    try {
        $saved = pcvc_attendance_record_checkin($conn, $admin_id, $nowUtc, $legacyTimezone, $location, $lat, $lng);
    } catch (Throwable $error) {
        error_log('Attendance check-in failed: ' . $error->getCode());
        echo json_encode(['status' => 'error', 'message' => 'Could not save check-in. Please try again.']);
        exit;
    }
    if (!$saved) {
        echo json_encode(["status" => "error", "message" => "Already checked in"]);
        exit;
    }

    echo json_encode([
        "status" => "success",
        "message" => $isWeekend ? "Weekend check-in (no salary)." : "Check-in successful",
        "time" => $now
    ]);
    exit;
}

// =============================================================
// 9. CHECK-OUT LOGIC
// =============================================================
if ($action === "checkout") {

    $entry = pcvc_attendance_current_entry($conn, $admin_id, $nowUtc, $legacyTimezone);
    if ($entry === null) {
        echo json_encode(["status" => "error", "message" => "No check-in found"]);
        exit;
    }

    $checkoutCheck = pcvc_validate_attendance_checkout($conn, $admin_id, $entry, $nowUtc);

    if (!$checkoutCheck['ok']) {
        echo json_encode([
            "status"  => "error",
            "message" => $checkoutCheck['message'],
        ]);
        exit;
    }

    $checkout = pcvc_attendance_save_checkout(
        $conn,
        $admin_id,
        (int) $entry['id'],
        $entry['check_in_time'],
        $nowUtc->setTimezone($entry['started_at']->getTimezone())->format('Y-m-d H:i:s'),
        $entry['date'],
        $location,
        $lat,
        $lng,
        $checkoutCheck['elapsed_minutes'],
        (bool) ($checkoutCheck['salary_eligible'] ?? true)
    );

    if ($checkout === null) {
        echo json_encode(['status' => 'error', 'message' => 'Could not save checkout. Please try again.']);
        exit;
    }

    $notify = pcvc_attendance_notify_after_checkout($conn, $admin_id, $entry['date']);

    $message = $checkout['is_weekend']
        ? 'Weekend checkout recorded.'
        : 'Checkout successful.';

    $message .= "\nTime worked: " . $checkout['work_label']
        . "\nDaily salary: " . $checkout['salary_label'];

    if ($notify['email']) {
        $message .= "\nSummary sent to your email.";
    }

    echo json_encode([
        'status'           => 'success',
        'message'          => $message,
        'worked_minutes'   => $checkout['worked_minutes'],
        'daily_salary_rwf' => $checkout['daily_salary_rwf'],
        'salary'           => $checkout['daily_salary_rwf'],
        'work_label'       => $checkout['work_label'],
        'salary_label'     => $checkout['salary_label'],
        'is_weekend'       => $checkout['is_weekend'],
        'notify'           => [
            'email'    => $notify['email'],
            'whatsapp' => $notify['whatsapp'],
            'wa_error' => $notify['wa_error'],
        ],
    ]);
    exit;
}

// =============================================================
// 10. INVALID REQUEST
// =============================================================
echo json_encode(["status" => "error", "message" => "Invalid action"]);
exit;

?>

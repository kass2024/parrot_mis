<?php
/**
 * send_francophonie_meeting_invitation.php — Create Daily meeting + email invites or shareable link.
 */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/env_load.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/francophonie_meeting_invitation_schema.php';
require_once __DIR__ . '/helpers/francophonie_meeting_invite_notify.php';
require_once __DIR__ . '/helpers/zoom_meeting_sdk.php';
require_once __DIR__ . '/helpers/daily_api.php';
require_once __DIR__ . '/includes/company_branding.php';

xander_load_env_file();
fm_meeting_ensure_schema($conn);

if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied']);
    exit;
}
if (empty($_SESSION['id']) && !empty($_SESSION['admin_id'])) {
    $_SESSION['id'] = (int) $_SESSION['admin_id'];
}
pcvc_require_staff_or_superadmin($conn, true);

if (empty($_POST['csrf_token']) || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) $_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid security token. Refresh the page and try again.']);
    exit;
}

$topic = trim((string) ($_POST['topic'] ?? ''));
$agenda = trim((string) ($_POST['agenda'] ?? ''));
$startLocal = trim((string) ($_POST['start_time'] ?? ''));
$duration = max(15, min(480, (int) ($_POST['duration'] ?? 60)));
$timezone = trim((string) ($_POST['timezone'] ?? (defined('PCVC_INDEPENDENT_COMPANY_MIS') && PCVC_INDEPENDENT_COMPANY_MIS ? 'Africa/Kigali' : 'America/Toronto')))
    ?: (defined('PCVC_INDEPENDENT_COMPANY_MIS') && PCVC_INDEPENDENT_COMPANY_MIS ? 'Africa/Kigali' : 'America/Toronto');
$customMessage = trim((string) ($_POST['custom_message'] ?? ''));
$linkOnly = isset($_POST['link_only']) && (string) $_POST['link_only'] === '1';

$rawEmails = (string) ($_POST['emails'] ?? '');
if (isset($_POST['emails']) && is_array($_POST['emails'])) {
    $rawEmails = implode(',', array_map('strval', $_POST['emails']));
}

$emailParts = preg_split('/[\s,;]+/', $rawEmails) ?: [];
$uniqueRecipients = [];
$seenEmails = [];
$manualIndex = 0;
foreach ($emailParts as $part) {
    $email = strtolower(trim((string) $part));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        continue;
    }
    if (isset($seenEmails[$email])) {
        continue;
    }
    $seenEmails[$email] = true;
    $manualIndex++;
    $local = explode('@', $email, 2)[0];
    $name = trim(str_replace(['.', '_', '-'], ' ', $local));
    $name = $name !== '' ? ucwords($name) : $email;
    $uniqueRecipients[] = [
        'source_type' => 'manual',
        'source_id' => $manualIndex,
        'name' => $name,
        'email' => $email,
        'meta' => '',
    ];
}

if ($topic === '') {
    echo json_encode(['success' => false, 'message' => 'Meeting topic is required.']);
    exit;
}

if ($startLocal === '') {
    echo json_encode(['success' => false, 'message' => 'Meeting date and time are required.']);
    exit;
}

if (!$linkOnly && $uniqueRecipients === []) {
    echo json_encode(['success' => false, 'message' => 'Add at least one valid email, or choose Create & copy link.']);
    exit;
}

try {
    $dt = new DateTime($startLocal, new DateTimeZone($timezone));
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Invalid date or timezone.']);
    exit;
}

if (!fm_meeting_public_url_configured()) {
    echo json_encode([
        'success' => false,
        'message' => 'Set app.baseURL=https://ccnparrotcanada.com/ in .env so invitation emails contain a working domain link.',
    ]);
    exit;
}

if (!daily_integration_enabled()) {
    echo json_encode([
        'success' => false,
        'message' => 'Daily.co is not configured. Add DAILY_API_KEY and DAILY_DOMAIN to .env.',
    ]);
    exit;
}

// Open immediately so hosts can start/test before the scheduled start time.
// (Daily rejects joins before room nbf — that showed up as a vague "Network error".)
$nbf = time() - 60;
$exp = max(
    time() + 3600,
    $dt->getTimestamp() + ($duration * 60) + (max(15, (int) daily_env('DAILY_ROOM_GRACE_MINUTES', '30')) * 60)
);
$roomName = daily_make_room_name('ccn-mis');
$dailyResult = daily_create_room($roomName, [
    'nbf' => $nbf,
    'exp' => $exp,
    'enable_recording' => strtolower(daily_env('DAILY_RECORDING_ENABLED', 'false')) === 'true' ? 'cloud' : false,
]);

if (empty($dailyResult['ok'])) {
    echo json_encode(['success' => false, 'message' => $dailyResult['message'] ?? 'Failed to create Daily meeting room.']);
    exit;
}

$room = $dailyResult['room'] ?? [];
$dailyRoomName = (string) ($room['name'] ?? $roomName);
$dailyRoomUrl = (string) ($room['url'] ?? daily_room_url($dailyRoomName));
$meetingProvider = 'daily';
$meetingPayload = [
    'topic' => $topic,
    'join_url' => '',
    'password' => '',
    'meeting_number' => $dailyRoomName,
    'provider' => 'daily',
    'brand' => PCVC_COMPANY_DISPLAY_NAME,
    'duration' => $duration,
    'start_time_display' => $dt->format('l, F j, Y \a\t g:i A T'),
    'google_required' => false,
    'self_id_required' => true,
];

$adminId = (int) ($_SESSION['id'] ?? 0);
$zoomMeetingUuid = '';
$zoomMeetingNumber = '';
$joinUrl = $dailyRoomUrl;
$startUrl = '';
$password = '';
$startMysql = $dt->format('Y-m-d H:i:s');
$guestJoinToken = fm_meeting_generate_join_token();

$ins = $conn->prepare(
    'INSERT INTO francophonie_mobility_meeting_invitations
    (topic, agenda, start_time, duration_minutes, timezone, meeting_provider,
     zoom_meeting_id, zoom_meeting_number, zoom_join_url, zoom_password, zoom_start_url,
     daily_room_name, daily_room_url, guest_join_token, recipient_count, created_by_admin_id)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$recipientCount = count($uniqueRecipients);
$ins->bind_param(
    'sssissssssssssii',
    $topic,
    $agenda,
    $startMysql,
    $duration,
    $timezone,
    $meetingProvider,
    $zoomMeetingUuid,
    $zoomMeetingNumber,
    $joinUrl,
    $password,
    $startUrl,
    $dailyRoomName,
    $dailyRoomUrl,
    $guestJoinToken,
    $recipientCount,
    $adminId
);
$ins->execute();
$invitationId = (int) $ins->insert_id;
$ins->close();

$sent = 0;
$failed = 0;
$errors = [];

$inviteeStmt = $conn->prepare(
    'INSERT INTO francophonie_mobility_meeting_invitees
    (invitation_id, source_type, source_id, recipient_name, recipient_email, join_token, email_sent, email_error, sent_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);

foreach ($uniqueRecipients as $recipient) {
    $joinToken = fm_meeting_generate_join_token();
    $webJoinUrl = fm_meeting_participant_join_url($invitationId, $joinToken);
    $recipientMeetingPayload = array_merge($meetingPayload, ['join_url' => $webJoinUrl]);

    $emailSent = 0;
    $errMsg = null;
    $sentAt = null;

    if (!$linkOnly) {
        $sendResult = fm_send_meeting_invitation_email(
            $recipient['email'],
            $recipient['name'],
            $recipientMeetingPayload,
            $customMessage
        );
        $ok = !empty($sendResult['ok']);
        $emailSent = $ok ? 1 : 0;
        $errMsg = $ok ? null : (string) ($sendResult['error'] ?? 'SMTP send failed');
        $sentAt = $ok ? date('Y-m-d H:i:s') : null;

        if ($ok) {
            $sent++;
        } else {
            $failed++;
            $errors[] = $recipient['email'] . ($errMsg !== '' ? ' (' . $errMsg . ')' : '');
        }
    }

    $sourceType = $recipient['source_type'];
    $sourceId = $recipient['source_id'];
    $name = $recipient['name'];
    $email = $recipient['email'];

    $inviteeStmt->bind_param(
        'isisssiss',
        $invitationId,
        $sourceType,
        $sourceId,
        $name,
        $email,
        $joinToken,
        $emailSent,
        $errMsg,
        $sentAt
    );
    $inviteeStmt->execute();
}
$inviteeStmt->close();

$upd = $conn->prepare('UPDATE francophonie_mobility_meeting_invitations SET emails_sent = ?, emails_failed = ? WHERE id = ?');
$upd->bind_param('iii', $sent, $failed, $invitationId);
$upd->execute();
$upd->close();

if ($linkOnly) {
    $message = PCVC_COMPANY_DISPLAY_NAME . ' Daily meeting created. Copy the guest link to share.';
} else {
    $message = PCVC_COMPANY_DISPLAY_NAME . " Daily meeting created. {$sent} invitation email(s) sent";
    if ($failed > 0) {
        $message .= ", {$failed} failed";
    }
    $message .= '.';
}

$historyRow = fm_meeting_invitation_history_payload($conn, [
    'id' => $invitationId,
    'topic' => $topic,
    'start_time' => $startMysql,
    'duration_minutes' => $duration,
    'recipient_count' => $recipientCount,
    'emails_sent' => $sent,
    'emails_failed' => $failed,
    'meeting_provider' => $meetingProvider,
    'daily_room_name' => $dailyRoomName,
    'daily_room_url' => $dailyRoomUrl,
    'zoom_meeting_number' => $dailyRoomName,
    'zoom_password' => $password,
    'guest_join_token' => $guestJoinToken,
]);

echo json_encode([
    'success' => true,
    'message' => $message,
    'invitation_id' => $invitationId,
    'meeting' => $historyRow,
    'host_room_url' => fm_meeting_host_room_url($invitationId),
    'participant_join_url' => fm_meeting_participant_join_url($invitationId),
    'guest_join_url' => fm_meeting_guest_join_url($invitationId, $guestJoinToken),
    'emails_ok' => $linkOnly ? true : ($failed === 0 && ($sent > 0 || $recipientCount === 0)),
    'link_only' => $linkOnly,
    'provider' => 'daily',
    'daily' => [
        'room_name' => $dailyRoomName,
        'room_url' => $dailyRoomUrl,
        'self_id_required' => true,
    ],
    'zoom' => [
        'join_url' => fm_meeting_guest_join_url($invitationId, $guestJoinToken),
        'start_url' => fm_meeting_host_room_url($invitationId),
        'meeting_number' => $dailyRoomName,
        'password' => '',
    ],
    'stats' => [
        'recipients' => $recipientCount,
        'sent' => $sent,
        'failed' => $failed,
    ],
    'failed_emails' => $errors,
]);

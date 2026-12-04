<?php
/**
 * Mint a Daily meeting token after self-identification.
 * Participants must provide name + email; hosts use MIS staff session.
 */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/env_load.php';
require_once __DIR__ . '/helpers/francophonie_meeting_invitation_schema.php';
require_once __DIR__ . '/helpers/daily_api.php';
require_once __DIR__ . '/helpers/zoom_meeting_sdk.php';
require_once __DIR__ . '/includes/company_branding.php';

xander_load_env_file();
fm_meeting_ensure_schema($conn);

$raw = file_get_contents('php://input');
$payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
if (!is_array($payload)) {
    $payload = $_POST;
}

$invitationId = (int) ($payload['invitation_id'] ?? 0);
$role = strtolower(trim((string) ($payload['role'] ?? 'participant')));
$isHost = $role === 'host';
$token = trim((string) ($payload['token'] ?? ''));
$guestToken = trim((string) ($payload['guest_token'] ?? ''));
$isGuest = !empty($payload['guest']) || $guestToken !== '';
if ($invitationId <= 0) {
    echo json_encode(['ok' => false, 'message' => 'Missing invitation_id.']);
    exit;
}

if (!daily_integration_enabled()) {
    echo json_encode(['ok' => false, 'message' => 'Daily.co is not configured on this server.']);
    exit;
}

$st = $conn->prepare(
    'SELECT id, topic, start_time, duration_minutes, timezone, meeting_provider,
            daily_room_name, daily_room_url, guest_join_token, zoom_meeting_number
     FROM francophonie_mobility_meeting_invitations WHERE id = ? LIMIT 1'
);
$st->bind_param('i', $invitationId);
$st->execute();
$row = $st->get_result()->fetch_assoc();
$st->close();

if (!$row) {
    echo json_encode(['ok' => false, 'message' => 'Meeting invitation not found.']);
    exit;
}

$provider = strtolower(trim((string) ($row['meeting_provider'] ?? 'daily')));
$roomName = trim((string) ($row['daily_room_name'] ?? ''));
$roomUrl = trim((string) ($row['daily_room_url'] ?? ''));
if ($roomName === '' && $provider === 'daily') {
    echo json_encode(['ok' => false, 'message' => 'This invitation has no Daily room. Create a new meeting.']);
    exit;
}
if ($roomUrl === '' && $roomName !== '') {
    $roomUrl = daily_room_url($roomName);
}

$displayName = '';
$userEmail = '';
$userId = '';
$inviteeId = 0;
$sourceType = '';
$sourceId = 0;
$participantType = 'guest';
$picture = '';

if ($isHost) {
    if (empty($_SESSION['id'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Host must be signed in to MIS.']);
        exit;
    }
    require_once __DIR__ . '/helpers/role.php';
    pcvc_require_staff_or_superadmin($conn, true);

    $adminId = (int) $_SESSION['id'];
    $ast = $conn->prepare('SELECT full_name, email FROM admins WHERE id = ? LIMIT 1');
    if ($ast) {
        $ast->bind_param('i', $adminId);
        $ast->execute();
        $admin = $ast->get_result()->fetch_assoc();
        $ast->close();
        $displayName = trim((string) ($admin['full_name'] ?? ''));
        $userEmail = strtolower(trim((string) ($admin['email'] ?? '')));
    }
    if ($displayName === '') {
        $displayName = trim((string) ($_SESSION['name'] ?? 'Host'));
    }
    if ($userEmail === '') {
        $userEmail = strtolower(trim((string) ($_SESSION['email'] ?? '')));
    }
    $userId = 'host-' . $adminId;
    $participantType = 'host';
} else {
    $storedGuestToken = trim((string) ($row['guest_join_token'] ?? ''));
    if ($storedGuestToken === '') {
        $storedGuestToken = fm_meeting_ensure_guest_join_token($conn, $invitationId);
    }

    $userEmail = strtolower(trim((string) ($payload['guest_email'] ?? $payload['email'] ?? '')));
    $displayName = trim((string) ($payload['guest_name'] ?? $payload['name'] ?? ''));
    if ($userEmail === '' || !filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['ok' => false, 'message' => 'A valid email is required to join.']);
        exit;
    }
    if ($displayName === '') {
        echo json_encode(['ok' => false, 'message' => 'Your name is required to join.']);
        exit;
    }
    $userId = 'email-' . substr(hash('sha256', $userEmail), 0, 24);

    if ($token !== '') {
        $ist = $conn->prepare(
            'SELECT id, source_type, source_id, recipient_name, recipient_email
             FROM francophonie_mobility_meeting_invitees
             WHERE invitation_id = ? AND join_token = ? LIMIT 1'
        );
        $ist->bind_param('is', $invitationId, $token);
        $ist->execute();
        $invitee = $ist->get_result()->fetch_assoc();
        $ist->close();
        if (!$invitee) {
            echo json_encode(['ok' => false, 'message' => 'Invalid or expired invitation link.']);
            exit;
        }
        $inviteeId = (int) $invitee['id'];
        $sourceType = (string) ($invitee['source_type'] ?? '');
        $sourceId = (int) ($invitee['source_id'] ?? 0);
        $participantType = 'invitee';
        $invitedEmail = strtolower(trim((string) ($invitee['recipient_email'] ?? '')));
        if ($invitedEmail !== '' && $invitedEmail !== $userEmail) {
            echo json_encode([
                'ok' => false,
                'message' => 'Please use the email address from your invitation (' . $invitedEmail . ').',
            ]);
            exit;
        }
        if ($invitedEmail !== '') {
            $userEmail = $invitedEmail;
        }
    } elseif ($isGuest) {
        if ($guestToken === '' || !hash_equals($storedGuestToken, $guestToken)) {
            echo json_encode(['ok' => false, 'message' => 'Invalid external guest link.']);
            exit;
        }
        $participantType = 'guest';
    } else {
        echo json_encode([
            'ok' => false,
            'message' => 'Open the personal link from your invitation email, or ask the organizer for the external guest link.',
        ]);
        exit;
    }
}

$tokenGrace = max(5, (int) daily_env('DAILY_TOKEN_GRACE_MINUTES', '15'));
$roomGrace = max(15, (int) daily_env('DAILY_ROOM_GRACE_MINUTES', '30'));
$duration = max(15, (int) ($row['duration_minutes'] ?? 60));
$startTs = strtotime((string) ($row['start_time'] ?? '')) ?: time();
$exp = max(time() + 3600, $startTs + ($duration * 60) + ($roomGrace * 60));
$nbf = time() - ($tokenGrace * 60);
$recordingOn = strtolower(daily_env('DAILY_RECORDING_ENABLED', 'false')) === 'true';

// In-meeting label: person + company (visible on tiles / People list).
$companyLabel = PCVC_COMPANY_DISPLAY_NAME;
if ($displayName !== '' && stripos($displayName, $companyLabel) === false) {
    $displayName = $displayName . ' · ' . $companyLabel;
} elseif ($displayName === '') {
    $displayName = $companyLabel;
}

// Ensure existing rooms are joinable now (nbf) and keep Parrot media/UI flags.
if ($roomName !== '') {
    daily_update_room_properties($roomName, [
        'enable_screenshare' => true,
        'enable_chat' => true,
        'enable_people_ui' => true,
        'enable_prejoin_ui' => false,
        'enable_network_ui' => false,
        'nbf' => time() - 60,
        'exp' => $exp,
    ]);
}

$permProps = daily_token_permission_props($isHost);
$tokenProps = array_merge($permProps, [
    'room_name' => $roomName,
    'user_name' => $displayName,
    'user_id' => $userId,
    'exp' => $exp,
    'nbf' => $nbf,
    'eject_at_token_exp' => true,
    'lang' => daily_env('DAILY_DEFAULT_LANGUAGE', 'en') ?: 'en',
    'enable_recording_ui' => $isHost && $recordingOn,
]);
if ($isHost && $recordingOn) {
    $tokenProps['enable_recording'] = 'cloud';
}

$dailyTok = daily_create_meeting_token($tokenProps);
if (empty($dailyTok['ok'])) {
    echo json_encode(['ok' => false, 'message' => $dailyTok['message'] ?? 'Could not create meeting token.']);
    exit;
}

echo json_encode([
    'ok' => true,
    'provider' => 'daily',
    'brand' => PCVC_COMPANY_DISPLAY_NAME,
    'brand_primary' => PCVC_BRAND_PRIMARY,
    'brand_accent' => PCVC_BRAND_ACCENT,
    'topic' => (string) ($row['topic'] ?? 'Meeting'),
    'room_name' => $roomName,
    'room_url' => $roomUrl,
    'token' => $dailyTok['token'],
    'user_name' => $displayName,
    'user_email' => $userEmail,
    'user_picture' => $picture,
    'is_owner' => $isHost,
    'participant_type' => $participantType,
    'invitee_id' => $inviteeId,
    'source_type' => $sourceType,
    'source_id' => $sourceId,
    'leave_url' => $isHost
        ? fm_meeting_absolute_url('francophonie-meeting-invitation.php')
        : fm_meeting_participant_join_url($invitationId, $token !== '' ? $token : null),
]);

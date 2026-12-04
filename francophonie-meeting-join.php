<?php
/**
 * francophonie-meeting-join.php — CCN-branded Daily join (self-identification required).
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/env_load.php';
require_once __DIR__ . '/helpers/francophonie_meeting_invitation_schema.php';
require_once __DIR__ . '/helpers/daily_api.php';
require_once __DIR__ . '/helpers/zoom_meeting_sdk.php';
require_once __DIR__ . '/includes/company_branding.php';

xander_load_env_file();
fm_meeting_ensure_schema($conn);

$invitationId = (int) ($_GET['invitation_id'] ?? $_POST['invitation_id'] ?? 0);
$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$guestToken = trim((string) ($_GET['guest_token'] ?? $_POST['guest_token'] ?? ''));
$isGuestRequest = isset($_GET['guest']) || isset($_POST['guest']) || $guestToken !== '';
$left = isset($_GET['left']);

$topic = 'Meeting';
$pageError = '';
$inviteHintEmail = '';
$inviteHintName = '';
$dailyOk = daily_integration_enabled();
$logoUrl = rtrim(fm_zoom_request_base_url(), '/') . '/logo.png';

if ($invitationId <= 0) {
    $pageError = 'Missing invitation link.';
} else {
    $st = $conn->prepare(
        'SELECT topic, meeting_provider, daily_room_name, guest_join_token
         FROM francophonie_mobility_meeting_invitations WHERE id = ? LIMIT 1'
    );
    $st->bind_param('i', $invitationId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$row) {
        $pageError = 'Meeting invitation not found.';
    } else {
        $topic = (string) ($row['topic'] ?? $topic);
        $provider = strtolower(trim((string) ($row['meeting_provider'] ?? 'daily')));
        $roomName = trim((string) ($row['daily_room_name'] ?? ''));
        $storedGuestToken = trim((string) ($row['guest_join_token'] ?? ''));
        if ($storedGuestToken === '') {
            $storedGuestToken = fm_meeting_ensure_guest_join_token($conn, $invitationId);
        }

        if ($provider !== 'daily' || $roomName === '') {
            $pageError = 'This meeting is not available on the CCN Daily room. Ask the organizer to resend the invitation.';
        } elseif (!$dailyOk) {
            $pageError = 'Daily.co is not configured on the server.';
        } elseif ($token !== '') {
            $ist = $conn->prepare(
                'SELECT recipient_name, recipient_email FROM francophonie_mobility_meeting_invitees
                 WHERE invitation_id = ? AND join_token = ? LIMIT 1'
            );
            $ist->bind_param('is', $invitationId, $token);
            $ist->execute();
            $invitee = $ist->get_result()->fetch_assoc();
            $ist->close();
            if (!$invitee) {
                $pageError = 'Invalid or expired invitation link.';
            } else {
                $inviteHintEmail = strtolower(trim((string) ($invitee['recipient_email'] ?? '')));
                $inviteHintName = trim((string) ($invitee['recipient_name'] ?? ''));
            }
        } elseif ($isGuestRequest) {
            if ($guestToken === '' || !hash_equals($storedGuestToken, $guestToken)) {
                $pageError = 'Invalid external guest link.';
            }
        } else {
            $pageError = 'Open the personal link from your invitation email, or ask the organizer for the external guest link.';
        }
    }
}

$brand = PCVC_COMPANY_DISPLAY_NAME;
$primary = PCVC_BRAND_PRIMARY;
$accent = PCVC_BRAND_ACCENT;
$rejoinPath = fm_meeting_participant_join_path(
    $invitationId,
    $token !== '' ? $token : null
);
if ($isGuestRequest && $token === '') {
    $rejoinPath = fm_meeting_guest_join_path($invitationId, $guestToken);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Join meeting — <?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <style>
        :root {
            --ccn-blue: <?= htmlspecialchars($primary, ENT_QUOTES, 'UTF-8') ?>;
            --ccn-blue-deep: <?= htmlspecialchars(PCVC_BRAND_PRIMARY_DEEP, ENT_QUOTES, 'UTF-8') ?>;
            --ccn-orange: <?= htmlspecialchars($accent, ENT_QUOTES, 'UTF-8') ?>;
        }
        * { box-sizing: border-box; }
        html, body { margin:0; padding:0; min-height:100%; font-family:"DM Sans", system-ui, sans-serif; color:#0f172a; }
        body {
            background:
                radial-gradient(1200px 600px at 10% -10%, rgba(248,160,0,.22), transparent 55%),
                radial-gradient(900px 500px at 100% 0%, rgba(46,111,209,.28), transparent 50%),
                linear-gradient(165deg, #001a3a 0%, var(--ccn-blue-deep) 42%, #0b2f66 100%);
        }
        #dailyFrame { position:fixed; inset:0; z-index:2; display:none; background:#0b1220; }
        .gate {
            min-height:100vh; display:flex; align-items:center; justify-content:center;
            padding:1.5rem; position:relative; z-index:3;
        }
        .card {
            width:min(440px, 100%);
            background:rgba(255,255,255,.96);
            border-radius:20px;
            padding:1.75rem 1.6rem 1.5rem;
            box-shadow:0 28px 60px rgba(0,26,58,.35);
            border:1px solid rgba(255,255,255,.55);
            text-align:center;
        }
        .brand-row {
            display:flex; align-items:center; justify-content:center; gap:.75rem; margin-bottom:1rem;
        }
        .brand-row img { width:52px; height:52px; object-fit:contain; border-radius:12px; background:#fff; border:1px solid #e2e8f0; }
        .brand-name {
            font-family:"Fraunces", Georgia, serif; font-size:1.35rem; font-weight:700;
            color:var(--ccn-blue-deep); line-height:1.15; text-align:left;
        }
        .accent-bar {
            height:4px; width:72px; margin:0 auto 1.1rem; border-radius:999px;
            background:linear-gradient(90deg, var(--ccn-orange), var(--ccn-blue));
        }
        h1 { margin:0 0 .4rem; font-size:1.2rem; font-weight:700; color:#0f172a; }
        .topic { color:#475569; font-size:.95rem; margin:0 0 1.15rem; line-height:1.45; }
        .hint { color:#64748b; font-size:.86rem; margin:1rem 0 0; line-height:1.45; }
        .err {
            background:#fef2f2; color:#991b1b; border:1px solid #fecaca;
            border-radius:12px; padding:.85rem 1rem; font-size:.92rem; text-align:left;
        }
        .field { text-align:left; margin-bottom:.75rem; }
        .field label { display:block; font-size:.82rem; font-weight:600; margin-bottom:.35rem; }
        .field input {
            width:100%; padding:.7rem .8rem; border:1px solid #cbd5e1; border-radius:10px; font:inherit;
        }
        .join-btn {
            width:100%; background:var(--ccn-blue); color:#fff; border:0; border-radius:10px;
            padding:.85rem 1rem; font-weight:700; cursor:pointer; font-size:1rem;
        }
        .status { margin-top:1rem; color:#334155; font-size:.9rem; display:none; }
        .spinner {
            width:28px; height:28px; border:3px solid #cbd5e1; border-top-color:var(--ccn-blue);
            border-radius:50%; animation:spin .8s linear infinite; margin:0 auto .65rem;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        a.rejoin {
            display:inline-block; margin-top:1rem; background:var(--ccn-blue); color:#fff;
            text-decoration:none; padding:.7rem 1.2rem; border-radius:10px; font-weight:600;
        }
        .badge {
            display:inline-flex; align-items:center; gap:.35rem; font-size:.75rem; font-weight:600;
            color:var(--ccn-blue-deep); background:#e8f1ff; border-radius:999px; padding:.25rem .65rem; margin-bottom:.85rem;
        }
    </style>
</head>
<body>
<div id="dailyFrame" aria-live="polite"></div>

<?php if ($left): ?>
<div class="gate">
    <div class="card">
        <div class="brand-row">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>">
            <div class="brand-name"><?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="accent-bar"></div>
        <h1>You left the meeting</h1>
        <p class="topic"><?= htmlspecialchars($topic, ENT_QUOTES, 'UTF-8') ?></p>
        <a class="rejoin" href="<?= htmlspecialchars($rejoinPath, ENT_QUOTES, 'UTF-8') ?>">Rejoin meeting</a>
    </div>
</div>
<?php elseif ($pageError !== ''): ?>
<div class="gate">
    <div class="card">
        <div class="brand-row">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>">
            <div class="brand-name"><?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="accent-bar"></div>
        <h1>Cannot join meeting</h1>
        <div class="err"><?= htmlspecialchars($pageError, ENT_QUOTES, 'UTF-8') ?></div>
    </div>
</div>
<?php else: ?>
<div class="gate" id="joinGate">
    <div class="card">
        <div class="brand-row">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>">
            <div class="brand-name"><?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="accent-bar"></div>
        <div class="badge">Self-identification required</div>
        <h1>Join meeting</h1>
        <p class="topic"><?= htmlspecialchars($topic, ENT_QUOTES, 'UTF-8') ?></p>
        <form id="guestJoinForm">
            <div class="field">
                <label for="guestName">Your name</label>
                <input id="guestName" name="guest_name" required autocomplete="name" placeholder="Full name" value="<?= htmlspecialchars($inviteHintName, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="field">
                <label for="guestEmail">Email</label>
                <input id="guestEmail" name="guest_email" type="email" required autocomplete="email" placeholder="you@example.com" value="<?= htmlspecialchars($inviteHintEmail, ENT_QUOTES, 'UTF-8') ?>" <?= $inviteHintEmail !== '' ? 'readonly' : '' ?>>
            </div>
            <button type="submit" class="join-btn">Join meeting</button>
        </form>
        <p class="hint">Enter your name and email so we can identify you in the room.</p>
        <div class="status" id="joinStatus">
            <div class="spinner"></div>
            <div id="joinStatusText">Connecting…</div>
        </div>
        <div class="err" id="joinErr" style="display:none;margin-top:1rem"></div>
    </div>
</div>

<script src="https://unpkg.com/@daily-co/daily-js@0.79.0"></script>
<script src="assets/js/ccn-daily-meeting.js?v=7"></script>
<script>
(function () {
    var invitationId = <?= (int) $invitationId ?>;
    var joinToken = <?= json_encode($token, JSON_UNESCAPED_UNICODE) ?>;
    var guestToken = <?= json_encode($guestToken, JSON_UNESCAPED_UNICODE) ?>;
    var isGuest = <?= $isGuestRequest && $token === '' ? 'true' : 'false' ?>;
    var brandPrimary = <?= json_encode($primary, JSON_UNESCAPED_UNICODE) ?>;
    var leaveRedirect = <?= json_encode($rejoinPath . (strpos($rejoinPath, '?') !== false ? '&' : '?') . 'left=1', JSON_UNESCAPED_UNICODE) ?>;
    var attendanceId = 0;
    var attendanceMeta = {
        invitation_id: invitationId,
        invitee_id: 0,
        join_token: joinToken,
        participant_type: isGuest ? 'guest' : 'invitee',
        participant_name: '',
        participant_email: '',
        source_type: '',
        source_id: 0
    };

    var gate = document.getElementById('joinGate');
    var statusEl = document.getElementById('joinStatus');
    var statusText = document.getElementById('joinStatusText');
    var errEl = document.getElementById('joinErr');
    var frame = document.getElementById('dailyFrame');

    function showError(msg) {
        statusEl.style.display = 'none';
        errEl.style.display = 'block';
        errEl.textContent = msg || 'Could not join meeting.';
        gate.style.display = 'flex';
        frame.style.display = 'none';
    }

    function recordAttendance(action) {
        var body = Object.assign({ action: action }, attendanceMeta);
        if (action === 'leave' && attendanceId > 0) body.attendance_id = attendanceId;
        var payload = JSON.stringify(body);
        if (action === 'leave' && navigator.sendBeacon) {
            navigator.sendBeacon('record_fm_meeting_attendance.php', new Blob([payload], { type: 'application/json' }));
            return;
        }
        fetch('record_fm_meeting_attendance.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: payload,
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (d && d.ok && d.attendance_id) attendanceId = d.attendance_id;
        }).catch(function () {});
    }

    window.addEventListener('beforeunload', function () {
        if (attendanceId > 0) recordAttendance('leave');
    });

    function requestToken(name, email) {
        statusEl.style.display = 'block';
        errEl.style.display = 'none';
        statusText.textContent = 'Connecting…';

        fetch('francophonie_meeting_daily_token.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                invitation_id: invitationId,
                role: 'participant',
                token: joinToken,
                guest: isGuest ? 1 : 0,
                guest_token: guestToken,
                guest_name: name,
                guest_email: email
            })
        }).then(function (r) { return r.json(); }).then(function (data) {
            if (!data || !data.ok) {
                showError((data && data.message) || 'Could not authorize meeting access.');
                return;
            }
            attendanceMeta.participant_name = data.user_name || '';
            attendanceMeta.participant_email = data.user_email || '';
            attendanceMeta.participant_type = data.participant_type || attendanceMeta.participant_type;
            attendanceMeta.invitee_id = data.invitee_id || 0;
            attendanceMeta.source_type = data.source_type || '';
            attendanceMeta.source_id = data.source_id || 0;
            statusText.textContent = 'Opening CCN meeting room…';

            return window.CcnDailyMeeting.startCall({
                frameEl: frame,
                gateEl: gate,
                roomUrl: data.room_url,
                token: data.token,
                userName: data.user_name,
                brandName: <?= json_encode($brand, JSON_UNESCAPED_UNICODE) ?>,
                brandLogo: <?= json_encode($logoUrl, JSON_UNESCAPED_UNICODE) ?>,
                topic: <?= json_encode($topic, JSON_UNESCAPED_UNICODE) ?>,
                brandPrimary: brandPrimary,
                isHost: false,
                startVideoOff: true,
                startAudioOff: true,
                leaveRedirect: leaveRedirect,
                onJoined: function () { recordAttendance('join'); },
                onLeft: function () { recordAttendance('leave'); },
                onError: showError
            });
        }).catch(function (err) {
            showError((err && err.message) || 'Network error while authorizing join.');
        });
    }

    document.getElementById('guestJoinForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        var name = (document.getElementById('guestName')?.value || '').trim();
        var email = (document.getElementById('guestEmail')?.value || '').trim();
        if (!name || !email) {
            showError('Name and email are required.');
            return;
        }
        requestToken(name, email);
    });
})();
</script>
<?php endif; ?>
</body>
</html>

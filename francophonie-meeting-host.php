<?php
/**
 * francophonie-meeting-host.php — Host CCN Daily room (MIS staff session).
 * Full Prebuilt controls (mic, camera, screen share) matching Parrot Daily permissions.
 */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/env_load.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/francophonie_meeting_invitation_schema.php';
require_once __DIR__ . '/helpers/daily_api.php';
require_once __DIR__ . '/helpers/zoom_meeting_sdk.php';
require_once __DIR__ . '/includes/company_branding.php';

xander_load_env_file();
fm_meeting_ensure_schema($conn);

if (empty($_SESSION['id'])) {
    header('Location: admin-login.php');
    exit;
}
pcvc_require_staff_or_superadmin($conn);

$invitationId = (int) ($_GET['invitation_id'] ?? 0);
$topic = 'Meeting';
$pageError = '';
$dailyOk = daily_integration_enabled();
$logoUrl = rtrim(fm_zoom_request_base_url(), '/') . '/logo.png';
$brand = PCVC_COMPANY_DISPLAY_NAME;
$primary = PCVC_BRAND_PRIMARY;
$accent = PCVC_BRAND_ACCENT;

$adminName = trim((string) ($_SESSION['name'] ?? 'Host'));
$adminEmail = strtolower(trim((string) ($_SESSION['email'] ?? '')));
$adminId = (int) ($_SESSION['id'] ?? 0);
$ast = $conn->prepare('SELECT full_name, email FROM admins WHERE id = ? LIMIT 1');
if ($ast && $adminId > 0) {
    $ast->bind_param('i', $adminId);
    $ast->execute();
    $admin = $ast->get_result()->fetch_assoc();
    $ast->close();
    if ($admin) {
        $adminName = trim((string) ($admin['full_name'] ?? $adminName)) ?: $adminName;
        $adminEmail = strtolower(trim((string) ($admin['email'] ?? $adminEmail)));
    }
}

if ($invitationId <= 0) {
    $pageError = 'Missing invitation_id.';
} elseif (!$dailyOk) {
    $pageError = 'Daily.co is not configured. Set DAILY_API_KEY and DAILY_DOMAIN in .env.';
} else {
    $st = $conn->prepare(
        'SELECT topic, meeting_provider, daily_room_name, daily_room_url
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
        if ($provider !== 'daily' || $roomName === '') {
            $pageError = 'This invitation has no Daily room. Create a new meeting invitation.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Host meeting — <?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <style>
        :root {
            --ccn-blue: <?= htmlspecialchars($primary, ENT_QUOTES, 'UTF-8') ?>;
            --ccn-blue-deep: <?= htmlspecialchars(PCVC_BRAND_PRIMARY_DEEP, ENT_QUOTES, 'UTF-8') ?>;
            --ccn-orange: <?= htmlspecialchars($accent, ENT_QUOTES, 'UTF-8') ?>;
        }
        * { box-sizing:border-box; }
        html, body { margin:0; padding:0; min-height:100%; font-family:"DM Sans", system-ui, sans-serif; }
        body {
            background:
                radial-gradient(1000px 500px at 0% 0%, rgba(248,160,0,.2), transparent 55%),
                linear-gradient(165deg, #001a3a, var(--ccn-blue-deep) 55%, #0b2f66);
            color:#e2e8f0;
        }
        #dailyFrame { position:fixed; inset:0; z-index:2; display:none; background:#0b1220; }
        .back-link {
            position:fixed; top:12px; left:12px; z-index:5;
            background:rgba(15,23,42,.85); color:#fff; text-decoration:none;
            padding:.45rem .8rem; border-radius:8px; font-size:.85rem; border:1px solid #334155;
        }
        body.in-call .back-link { display:none; }
        .gate {
            min-height:100vh; display:flex; align-items:center; justify-content:center; padding:1.5rem;
        }
        .card {
            width:min(460px,100%); background:rgba(255,255,255,.96); color:#0f172a;
            border-radius:20px; padding:1.75rem 1.5rem; text-align:center;
            box-shadow:0 28px 60px rgba(0,26,58,.35);
        }
        .brand-row { display:flex; align-items:center; justify-content:center; gap:.75rem; margin-bottom:1rem; }
        .brand-row img { width:52px; height:52px; object-fit:contain; border-radius:12px; background:#fff; border:1px solid #e2e8f0; }
        .brand-name { font-family:"Fraunces", Georgia, serif; font-size:1.3rem; font-weight:700; color:var(--ccn-blue-deep); text-align:left; }
        .accent-bar { height:4px; width:72px; margin:0 auto 1rem; border-radius:999px; background:linear-gradient(90deg, var(--ccn-orange), var(--ccn-blue)); }
        h1 { margin:0 0 .4rem; font-size:1.2rem; }
        .topic { color:#475569; margin:0 0 1rem; }
        .err { background:#fef2f2; color:#991b1b; border:1px solid #fecaca; border-radius:12px; padding:.85rem 1rem; text-align:left; font-size:.92rem; }
        .btn {
            display:inline-block; border:0; cursor:pointer; margin-top:.5rem;
            background:linear-gradient(135deg, var(--ccn-blue), #2E6FD1); color:#fff;
            padding:.8rem 1.35rem; border-radius:10px; font-weight:700; font-size:1rem;
        }
        .hint { color:#64748b; font-size:.85rem; margin-top:.9rem; }
        .spinner {
            width:28px; height:28px; border:3px solid #cbd5e1; border-top-color:var(--ccn-blue);
            border-radius:50%; animation:spin .8s linear infinite; margin:1rem auto .5rem;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        #hostStatus { display:none; }
        .tools {
            display:flex; flex-wrap:wrap; gap:.4rem; justify-content:center; margin-top:.85rem;
        }
        .tools span {
            font-size:.72rem; font-weight:600; color:var(--ccn-blue-deep);
            background:#e8f1ff; border-radius:999px; padding:.22rem .55rem;
        }
    </style>
</head>
<body>
<a class="back-link" href="francophonie-meeting-invitation.php">&larr; Invitations</a>
<div id="dailyFrame"></div>

<div class="gate" id="hostGate">
    <div class="card">
        <div class="brand-row">
            <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?>">
            <div class="brand-name"><?= htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="accent-bar"></div>
        <?php if ($pageError !== ''): ?>
            <h1>Cannot host meeting</h1>
            <div class="err"><?= htmlspecialchars($pageError, ENT_QUOTES, 'UTF-8') ?></div>
        <?php else: ?>
            <h1>Start as host</h1>
            <p class="topic"><?= htmlspecialchars($topic, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="topic" style="margin-top:-.5rem;font-size:.9rem">
                <?= htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8') ?>
                <?php if ($adminEmail !== ''): ?>
                    &lt;<?= htmlspecialchars($adminEmail, ENT_QUOTES, 'UTF-8') ?>&gt;
                <?php endif; ?>
            </p>
            <button type="button" class="btn" id="startHostBtn">Start CCN meeting room</button>
            <div class="tools">
                <span>Microphone</span>
                <span>Camera</span>
                <span>Screen share</span>
                <span>Participants</span>
                <span>Chat</span>
            </div>
            <p class="hint">Full host controls (same Daily permissions as Parrot Learning). Allow camera/mic when prompted.</p>
            <div id="hostStatus"><div class="spinner"></div><div id="hostStatusText">Preparing room…</div></div>
            <div class="err" id="hostErr" style="display:none;margin-top:1rem"></div>
        <?php endif; ?>
    </div>
</div>

<?php if ($pageError === ''): ?>
<script src="https://unpkg.com/@daily-co/daily-js@0.79.0"></script>
<script src="assets/js/ccn-daily-meeting.js?v=7"></script>
<script>
(function () {
    var invitationId = <?= (int) $invitationId ?>;
    var brandPrimary = <?= json_encode($primary, JSON_UNESCAPED_UNICODE) ?>;
    var callObject = null;
    var attendanceId = 0;
    var attendanceMeta = {
        invitation_id: invitationId,
        participant_type: 'host',
        participant_name: <?= json_encode($adminName, JSON_UNESCAPED_UNICODE) ?>,
        participant_email: <?= json_encode($adminEmail, JSON_UNESCAPED_UNICODE) ?>
    };

    var gate = document.getElementById('hostGate');
    var statusEl = document.getElementById('hostStatus');
    var statusText = document.getElementById('hostStatusText');
    var errEl = document.getElementById('hostErr');
    var frame = document.getElementById('dailyFrame');
    var btn = document.getElementById('startHostBtn');

    function showError(msg) {
        document.body.classList.remove('in-call');
        statusEl.style.display = 'none';
        btn.disabled = false;
        errEl.style.display = 'block';
        errEl.textContent = msg || 'Could not start meeting.';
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

    btn.addEventListener('click', function () {
        btn.disabled = true;
        statusEl.style.display = 'block';
        errEl.style.display = 'none';
        statusText.textContent = 'Creating host token…';

        fetch('francophonie_meeting_daily_token.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ invitation_id: invitationId, role: 'host' })
        }).then(function (r) {
            return r.text().then(function (text) {
                var data = null;
                try { data = text ? JSON.parse(text) : null; } catch (parseErr) {
                    throw new Error('Host token response was not JSON (HTTP ' + r.status + '). ' + text.slice(0, 160));
                }
                if (!r.ok) {
                    throw new Error((data && data.message) || ('Host token HTTP ' + r.status));
                }
                return data;
            });
        }).then(function (data) {
            if (!data || !data.ok) {
                showError((data && data.message) || 'Could not authorize host session.');
                return;
            }
            if (!window.CcnDailyMeeting || typeof window.CcnDailyMeeting.startPrebuilt !== 'function') {
                showError('Meeting script failed to load. Hard-refresh the page and try again.');
                return;
            }
            attendanceMeta.participant_name = data.user_name || attendanceMeta.participant_name;
            attendanceMeta.participant_email = data.user_email || attendanceMeta.participant_email;
            statusText.textContent = 'Opening CCN host room…';

            return window.CcnDailyMeeting.startCall({
                frameEl: frame,
                gateEl: gate,
                roomUrl: data.room_url,
                token: data.token,
                userName: data.user_name || <?= json_encode($adminName, JSON_UNESCAPED_UNICODE) ?>,
                brandName: <?= json_encode($brand, JSON_UNESCAPED_UNICODE) ?>,
                brandLogo: <?= json_encode($logoUrl, JSON_UNESCAPED_UNICODE) ?>,
                topic: <?= json_encode($topic, JSON_UNESCAPED_UNICODE) ?>,
                brandPrimary: brandPrimary,
                isHost: true,
                startVideoOff: false,
                startAudioOff: false,
                leaveRedirect: 'francophonie-meeting-invitation.php',
                onJoined: function () {
                    document.body.classList.add('in-call');
                    recordAttendance('join');
                },
                onLeft: function () {
                    document.body.classList.remove('in-call');
                    recordAttendance('leave');
                },
                onError: showError
            }).then(function (call) {
                callObject = call;
            });
        }).catch(function (err) {
            var msg = (err && err.message) || (typeof err === 'string' ? err : '') || 'Network error while starting host room.';
            showError(msg);
        });
    });
})();
</script>
<?php endif; ?>
</body>
</html>

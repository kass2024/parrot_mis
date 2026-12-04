<?php
/**
 * francophonie-meeting-invitation.php — Schedule CCN Daily meetings; invite by email or share link.
 */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/env_load.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/francophonie_meeting_invitation_schema.php';
require_once __DIR__ . '/helpers/zoom_meeting_sdk.php';
require_once __DIR__ . '/helpers/francophonie_meeting_attendance.php';
require_once __DIR__ . '/helpers/daily_api.php';
require_once __DIR__ . '/includes/company_branding.php';

xander_load_env_file();
fm_meeting_ensure_schema($conn);

if (empty($_SESSION['id'])) {
    header('Location: admin-login.php');
    exit;
}
pcvc_require_staff_or_superadmin($conn);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$dailyOk = daily_integration_enabled();
$meetingReady = $dailyOk;

$history = [];
$histRes = $conn->query(
    'SELECT id, topic, start_time, duration_minutes, recipient_count, emails_sent, emails_failed,
            meeting_provider, daily_room_name, daily_room_url,
            zoom_meeting_number, zoom_password, guest_join_token, created_at
     FROM francophonie_mobility_meeting_invitations ORDER BY created_at DESC LIMIT 50'
);
if ($histRes) {
    $history = $histRes->fetch_all(MYSQLI_ASSOC);
}

$defaultTopic = 'CCN Information Session';
$defaultStart = (new DateTime('now', new DateTimeZone('America/Toronto')))
    ->modify('+1 day')->setTime(10, 0)->format('Y-m-d\TH:i');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Meeting Invitation — <?= htmlspecialchars(PCVC_COMPANY_DISPLAY_NAME, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --fm-green:#0050B8; --fm-blue:#2E6FD1; --fm-bg:#f4f6f3; }
        body { background:var(--fm-bg); font-size:.95rem; }
        .hero {
            background:linear-gradient(135deg,var(--fm-green),var(--fm-blue));
            color:#fff; padding:1.25rem 0 1rem; margin-bottom:1rem;
        }
        .panel {
            background:#fff; border:1px solid #e2e8f0; border-radius:14px;
            box-shadow:0 2px 12px rgba(0,0,0,.04); height:100%;
        }
        .panel-head {
            padding:.85rem 1rem; border-bottom:1px solid #e2e8f0;
            font-weight:600; display:flex; align-items:center; gap:.5rem;
        }
        .panel-body { padding:1rem; }
        .sticky-actions {
            position:sticky; bottom:0; background:#fff; border-top:1px solid #e2e8f0;
            padding:.85rem 1rem; border-radius:0 0 14px 14px; z-index:5;
        }
        .history-table-wrap { background:#fff; border:1px solid #e2e8f0; border-radius:12px; overflow:hidden; }
        .history-table { margin:0; font-size:.88rem; }
        .history-table th { background:#f8fafc; font-weight:600; white-space:nowrap; }
        .history-table td { vertical-align:middle; }
        #sendResult { display:none; }
        .zoom-badge { font-size:.75rem; }
        .email-chip-list {
            display:flex; flex-wrap:wrap; gap:.4rem; min-height:2.5rem;
            padding:.5rem; border:1px solid #e2e8f0; border-radius:10px; background:#fafbfc;
        }
        .email-chip {
            display:inline-flex; align-items:center; gap:.35rem;
            background:#ecfdf5; color:#065f46; border-radius:999px;
            padding:.25rem .65rem; font-size:.82rem; font-weight:600;
        }
        .email-chip button {
            border:0; background:transparent; color:#047857; padding:0; line-height:1; cursor:pointer;
        }
        .link-box {
            display:flex; gap:.5rem; align-items:center; flex-wrap:wrap;
            background:#f8fafc; border:1px dashed #cbd5e1; border-radius:10px; padding:.75rem;
        }
        .link-box code { font-size:.8rem; word-break:break-all; }
    </style>
</head>
<body>

<div class="hero">
    <div class="container-fluid px-3 px-lg-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
            <div>
                <h1 class="h4 mb-1"><i class="fas fa-video me-2"></i>Meeting Invitation</h1>
                <p class="mb-0 opacity-75 small">Create a <?= htmlspecialchars(PCVC_COMPANY_DISPLAY_NAME, ENT_QUOTES, 'UTF-8') ?> Daily meeting, email invites, or copy a shareable join link</p>
            </div>
            <div class="text-end">
                <?php if ($dailyOk): ?>
                <span class="badge bg-success zoom-badge"><i class="fas fa-check-circle me-1"></i>Daily API connected</span>
                <?php else: ?>
                <span class="badge bg-danger zoom-badge"><i class="fas fa-exclamation-triangle me-1"></i>Daily API not ready</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="container-fluid px-3 px-lg-4 pb-5">
    <?php if (!$dailyOk): ?>
    <div class="alert alert-danger py-2 small mb-3">
        <i class="fas fa-plug me-1"></i>
        Configure <code>DAILY_INTEGRATION_ENABLED=true</code>, <code>DAILY_API_KEY</code>, and <code>DAILY_DOMAIN</code> in .env.
    </div>
    <?php endif; ?>

    <div id="sendResult" class="alert mb-3" role="alert"></div>

    <form id="inviteForm">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="emails" id="emailsHidden" value="">

        <div class="row g-3">
            <div class="col-lg-5">
                <div class="panel">
                    <div class="panel-head"><i class="fas fa-calendar-alt text-success"></i> Meeting details</div>
                    <div class="panel-body">
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="topic">Topic</label>
                            <input type="text" class="form-control" id="topic" name="topic" required value="<?= htmlspecialchars($defaultTopic, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="start_time">Date &amp; time</label>
                            <input type="datetime-local" class="form-control" id="start_time" name="start_time" required value="<?= htmlspecialchars($defaultStart, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label fw-semibold" for="duration">Duration (min)</label>
                                <select class="form-select" id="duration" name="duration">
                                    <?php foreach ([30, 45, 60, 90, 120] as $d): ?>
                                    <option value="<?= $d ?>" <?= $d === 60 ? 'selected' : '' ?>><?= $d ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-semibold" for="timezone">Timezone</label>
                                <select class="form-select" id="timezone" name="timezone">
                                    <option value="America/Toronto" selected>America/Toronto</option>
                                    <option value="America/Montreal">America/Montreal</option>
                                    <option value="America/Vancouver">America/Vancouver</option>
                                    <option value="Africa/Kigali">Africa/Kigali</option>
                                    <option value="UTC">UTC</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="agenda">Agenda <span class="text-muted fw-normal">(optional)</span></label>
                            <textarea class="form-control" id="agenda" name="agenda" rows="2" placeholder="Brief agenda for the meeting…"></textarea>
                        </div>
                        <div class="mb-0">
                            <label class="form-label fw-semibold" for="custom_message">Personal note in email <span class="text-muted fw-normal">(optional)</span></label>
                            <textarea class="form-control" id="custom_message" name="custom_message" rows="3" placeholder="Add a short message for recipients…"></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="panel">
                    <div class="panel-head d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span><i class="fas fa-envelope text-primary"></i> Invite by email or link</span>
                        <span class="badge text-bg-light"><span id="emailCount">0</span> email(s)</span>
                    </div>
                    <div class="panel-body pb-0">
                        <label class="form-label fw-semibold" for="emailInput">Add recipient emails</label>
                        <div class="input-group mb-2">
                            <input type="text" class="form-control" id="emailInput" placeholder="name@example.com" autocomplete="email">
                            <button type="button" class="btn btn-outline-primary" id="addEmailBtn">
                                <i class="fas fa-plus me-1"></i> Add
                            </button>
                        </div>
                        <div class="form-text mb-2">Press Enter or paste several emails separated by commas, spaces, or new lines.</div>
                        <div class="email-chip-list mb-3" id="emailChips" aria-live="polite"></div>
                        <textarea class="form-control mb-3" id="emailBulk" rows="3" placeholder="Or paste a list of emails here…"></textarea>
                        <button type="button" class="btn btn-sm btn-outline-secondary mb-3" id="importBulkBtn">
                            <i class="fas fa-file-import me-1"></i> Add emails from list
                        </button>

                        <div class="alert alert-light border small mb-0">
                            <strong>No emails?</strong> You can still create the meeting and copy the guest join link to share yourself.
                        </div>
                    </div>

                    <div class="sticky-actions d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="small text-muted" id="sendHint">
                            Recipients get a CCN-branded email and identify themselves with name + email to join.
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-primary" id="createLinkBtn" <?= $meetingReady ? '' : 'disabled' ?>>
                                <i class="fas fa-link me-1"></i> Create &amp; copy link
                            </button>
                            <button type="submit" class="btn btn-success px-4" id="sendBtn" <?= $meetingReady ? '' : 'disabled' ?>>
                                <i class="fas fa-paper-plane me-1"></i> Create &amp; send invites
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <div class="mt-4" id="historySection">
        <h2 class="h6 text-muted mb-2" id="historyTitle"><i class="fas fa-history me-1"></i> Previous meetings (<?= count($history) ?>)</h2>
        <div class="history-table-wrap table-responsive <?= $history === [] ? 'd-none' : '' ?>" id="historyTableWrap">
            <table class="table history-table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Topic</th>
                        <th>Scheduled</th>
                        <th>Daily room</th>
                        <th>Emails</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody id="historyTableBody">
                    <?php foreach ($history as $h):
                        $hid = (int) $h['id'];
                        $guestTok = trim((string) ($h['guest_join_token'] ?? ''));
                        if ($guestTok === '') {
                            $guestTok = fm_meeting_ensure_guest_join_token($conn, $hid);
                        }
                    ?>
                    <tr id="meeting-row-<?= $hid ?>">
                        <td>
                            <div class="fw-semibold"><?= htmlspecialchars((string) $h['topic'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="text-muted small"><?= (int) $h['duration_minutes'] ?> min · <?= (int) $h['recipient_count'] ?> invited</div>
                        </td>
                        <td class="small text-nowrap">
                            <?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $h['start_time'])), ENT_QUOTES, 'UTF-8') ?>
                        </td>
                        <td class="small font-monospace">
                            <?php
                            $roomLabel = trim((string) ($h['daily_room_name'] ?? ''));
                            if ($roomLabel === '') {
                                $roomLabel = trim((string) ($h['zoom_meeting_number'] ?? ''));
                            }
                            echo htmlspecialchars($roomLabel !== '' ? $roomLabel : '—', ENT_QUOTES, 'UTF-8');
                            ?>
                        </td>
                        <td class="small">
                            <span class="text-success"><?= (int) $h['emails_sent'] ?> sent</span>
                            <?php if ((int) $h['emails_failed'] > 0): ?>
                            <span class="text-danger"> · <?= (int) $h['emails_failed'] ?> failed</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <a href="francophonie-meeting-host.php?invitation_id=<?= $hid ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success" title="Start as CCN host">
                                <i class="fas fa-play"></i>
                            </a>
                            <button type="button" class="btn btn-sm btn-outline-primary btn-copy-guest-link" data-url="<?= htmlspecialchars(fm_meeting_guest_join_url($hid, $guestTok), ENT_QUOTES, 'UTF-8') ?>" title="Copy guest link">
                                <i class="fas fa-link"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-attendance-report" data-id="<?= $hid ?>" title="Attendance report">
                                <i class="fas fa-clipboard-list"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger btn-delete-meeting" data-id="<?= $hid ?>" data-topic="<?= htmlspecialchars((string) $h['topic'], ENT_QUOTES, 'UTF-8') ?>" title="Delete">
                                <i class="fas fa-trash"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="text-muted small <?= $history === [] ? '' : 'd-none' ?>" id="historyEmpty">
            <i class="fas fa-info-circle me-1"></i>No previous meetings yet.
        </div>
    </div>
</div>

<div class="modal fade" id="attendanceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Attendance report</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="attendanceModalBody">
                <div class="text-muted small">Loading…</div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    const form = document.getElementById('inviteForm');
    const sendBtn = document.getElementById('sendBtn');
    const createLinkBtn = document.getElementById('createLinkBtn');
    const sendResult = document.getElementById('sendResult');
    const emailCount = document.getElementById('emailCount');
    const emailChips = document.getElementById('emailChips');
    const emailInput = document.getElementById('emailInput');
    const emailsHidden = document.getElementById('emailsHidden');
    const csrfToken = <?= json_encode($_SESSION['csrf_token'] ?? '', JSON_THROW_ON_ERROR) ?>;
    const emails = [];

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function normalizeEmail(raw) {
        return String(raw || '').trim().toLowerCase();
    }

    function isValidEmail(email) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
    }

    function parseEmails(raw) {
        return String(raw || '')
            .split(/[\s,;]+/)
            .map(normalizeEmail)
            .filter(Boolean);
    }

    function syncEmails() {
        emailsHidden.value = emails.join(',');
        emailCount.textContent = String(emails.length);
        if (emails.length === 0) {
            emailChips.innerHTML = '<span class="text-muted small">No emails added yet.</span>';
            return;
        }
        emailChips.innerHTML = emails.map(function (email, idx) {
            return '<span class="email-chip">' + escapeHtml(email)
                + ' <button type="button" data-idx="' + idx + '" aria-label="Remove">&times;</button></span>';
        }).join('');
    }

    function addEmails(list) {
        let added = 0;
        list.forEach(function (email) {
            if (!isValidEmail(email) || emails.includes(email)) return;
            emails.push(email);
            added += 1;
        });
        syncEmails();
        return added;
    }

    function updateHistoryCount() {
        const title = document.getElementById('historyTitle');
        const body = document.getElementById('historyTableBody');
        if (!title || !body) return;
        title.innerHTML = '<i class="fas fa-history me-1"></i> Previous meetings (' + body.querySelectorAll('tr').length + ')';
    }

    function buildMeetingRowHtml(meeting) {
        const id = meeting.id;
        const topic = escapeHtml(meeting.topic || '');
        const topicAttr = escapeHtml(meeting.topic || '');
        const duration = Number(meeting.duration_minutes || 0);
        const recipients = Number(meeting.recipient_count || 0);
        const startDisplay = escapeHtml(meeting.start_time_display || meeting.start_time || '');
        const meetingNumber = escapeHtml(meeting.daily_room_name || meeting.zoom_meeting_number || '—');
        const sent = Number(meeting.emails_sent || 0);
        const failed = Number(meeting.emails_failed || 0);
        const guestUrl = escapeHtml(meeting.guest_join_url || '');
        const hostUrl = 'francophonie-meeting-host.php?invitation_id=' + encodeURIComponent(id);

        let html = '<tr id="meeting-row-' + id + '">';
        html += '<td><div class="fw-semibold">' + topic + '</div>';
        html += '<div class="text-muted small">' + duration + ' min · ' + recipients + ' invited</div></td>';
        html += '<td class="small text-nowrap">' + startDisplay + '</td>';
        html += '<td class="small font-monospace">' + meetingNumber + '</td>';
        html += '<td class="small"><span class="text-success">' + sent + ' sent</span>';
        if (failed > 0) {
            html += '<span class="text-danger"> · ' + failed + ' failed</span>';
        }
        html += '</td><td class="text-end text-nowrap">';
        html += '<a href="' + hostUrl + '" target="_blank" rel="noopener" class="btn btn-sm btn-success" title="Start as CCN host"><i class="fas fa-play"></i></a> ';
        html += '<button type="button" class="btn btn-sm btn-outline-primary btn-copy-guest-link" data-url="' + guestUrl + '" title="Copy guest link"><i class="fas fa-link"></i></button> ';
        html += '<button type="button" class="btn btn-sm btn-outline-secondary btn-attendance-report" data-id="' + id + '" title="Attendance report"><i class="fas fa-clipboard-list"></i></button> ';
        html += '<button type="button" class="btn btn-sm btn-outline-danger btn-delete-meeting" data-id="' + id + '" data-topic="' + topicAttr + '" title="Delete"><i class="fas fa-trash"></i></button>';
        html += '</td></tr>';
        return html;
    }

    function prependMeetingRow(meeting) {
        if (!meeting || !meeting.id) return;
        const body = document.getElementById('historyTableBody');
        const wrap = document.getElementById('historyTableWrap');
        const empty = document.getElementById('historyEmpty');
        if (!body) return;
        if (document.getElementById('meeting-row-' + meeting.id)) return;
        body.insertAdjacentHTML('afterbegin', buildMeetingRowHtml(meeting));
        wrap?.classList.remove('d-none');
        empty?.classList.add('d-none');
        updateHistoryCount();
    }

    async function copyText(url) {
        try {
            await navigator.clipboard.writeText(url);
            return true;
        } catch (err) {
            prompt('Copy this guest link:', url);
            return false;
        }
    }

    function showResult(data, copied) {
        sendResult.style.display = 'block';
        const alertType = data.emails_ok === false && Number(data.stats?.failed || 0) > 0
            ? 'alert-warning'
            : 'alert-success';
        sendResult.className = 'alert mb-3 ' + alertType;
        let html = '<strong>' + escapeHtml(data.message || 'Done') + '</strong>';
        if (data.host_room_url) {
            html += '<div class="mt-3 d-flex flex-wrap gap-2 align-items-center">';
            html += '<a href="' + escapeHtml(data.host_room_url) + '" target="_blank" rel="noopener" class="btn btn-success btn-sm">';
            html += '<i class="fas fa-video me-1"></i> Start CCN meeting as host</a>';
            html += '</div>';
        }
        if (data.guest_join_url) {
            html += '<div class="link-box mt-3">';
            html += '<div class="flex-grow-1"><div class="fw-semibold small mb-1">Guest join link</div>';
            html += '<code>' + escapeHtml(data.guest_join_url) + '</code></div>';
            html += '<button type="button" class="btn btn-outline-primary btn-sm btn-copy-result-link" data-url="' + escapeHtml(data.guest_join_url) + '">';
            html += '<i class="fas fa-copy me-1"></i>' + (copied ? 'Copied' : 'Copy link') + '</button></div>';
        }
        if (data.daily && data.daily.room_name) {
            html += '<div class="small mt-2">Daily room: <code>' + escapeHtml(data.daily.room_name) + '</code></div>';
        }
        if (data.failed_emails && data.failed_emails.length) {
            html += '<div class="small mt-1">Failed: ' + escapeHtml(data.failed_emails.join(', ')) + '</div>';
        }
        sendResult.innerHTML = html;
        sendResult.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    async function createMeeting(linkOnly) {
        syncEmails();
        if (!linkOnly && emails.length === 0) {
            alert('Add at least one email, or use “Create & copy link”.');
            return;
        }
        if (!linkOnly) {
            if (!confirm('Create the CCN Daily meeting and send ' + emails.length + ' invitation email(s)?')) {
                return;
            }
        }

        sendBtn.disabled = true;
        createLinkBtn.disabled = true;
        const busyLabel = linkOnly
            ? '<span class="spinner-border spinner-border-sm me-1"></span> Creating…'
            : '<span class="spinner-border spinner-border-sm me-1"></span> Sending…';
        sendBtn.innerHTML = busyLabel;
        createLinkBtn.innerHTML = busyLabel;

        try {
            const fd = new FormData(form);
            if (linkOnly) {
                fd.set('link_only', '1');
            }
            const res = await fetch('send_francophonie_meeting_invitation.php', {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            });
            const data = await res.json();
            let copied = false;
            if (data.success && data.guest_join_url && linkOnly) {
                copied = await copyText(data.guest_join_url);
                if (copied) {
                    data.message = (data.message || 'Meeting created.') + ' Guest link copied to clipboard.';
                }
            }
            if (data.success) {
                showResult(data, copied);
                if (data.meeting) prependMeetingRow(data.meeting);
                if (!linkOnly) {
                    emails.length = 0;
                    syncEmails();
                }
            } else {
                sendResult.style.display = 'block';
                sendResult.className = 'alert alert-danger mb-3';
                sendResult.textContent = data.message || 'Request failed.';
            }
        } catch (err) {
            sendResult.style.display = 'block';
            sendResult.className = 'alert alert-danger mb-3';
            sendResult.textContent = 'Request failed. Check your connection and try again.';
        } finally {
            sendBtn.disabled = false;
            createLinkBtn.disabled = false;
            sendBtn.innerHTML = '<i class="fas fa-paper-plane me-1"></i> Create &amp; send invites';
            createLinkBtn.innerHTML = '<i class="fas fa-link me-1"></i> Create &amp; copy link';
        }
    }

    document.getElementById('addEmailBtn')?.addEventListener('click', function () {
        addEmails(parseEmails(emailInput.value));
        emailInput.value = '';
        emailInput.focus();
    });

    emailInput?.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            addEmails(parseEmails(emailInput.value));
            emailInput.value = '';
        }
    });

    document.getElementById('importBulkBtn')?.addEventListener('click', function () {
        const bulk = document.getElementById('emailBulk');
        const added = addEmails(parseEmails(bulk.value));
        if (added === 0) {
            alert('No new valid emails found in the list.');
            return;
        }
        bulk.value = '';
    });

    emailChips?.addEventListener('click', function (e) {
        const btn = e.target.closest('button[data-idx]');
        if (!btn) return;
        const idx = Number(btn.getAttribute('data-idx'));
        if (!Number.isInteger(idx) || idx < 0) return;
        emails.splice(idx, 1);
        syncEmails();
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        createMeeting(false);
    });

    createLinkBtn?.addEventListener('click', function () {
        createMeeting(true);
    });

    sendResult.addEventListener('click', async function (e) {
        const btn = e.target.closest('.btn-copy-result-link');
        if (!btn) return;
        const url = btn.getAttribute('data-url') || '';
        if (!url) return;
        const ok = await copyText(url);
        if (ok) btn.innerHTML = '<i class="fas fa-copy me-1"></i>Copied';
    });

    syncEmails();

    const attendanceModal = document.getElementById('attendanceModal');
    const attendanceBody = document.getElementById('attendanceModalBody');

    document.getElementById('historySection')?.addEventListener('click', async function (e) {
        const copyBtn = e.target.closest('.btn-copy-guest-link');
        if (copyBtn) {
            const url = copyBtn.getAttribute('data-url') || '';
            if (!url) return;
            const ok = await copyText(url);
            if (ok) alert('Guest link copied. Share it with anyone who should join.');
            return;
        }

        const attendanceBtn = e.target.closest('.btn-attendance-report');
        if (attendanceBtn) {
            const id = attendanceBtn.getAttribute('data-id');
            if (!id || !attendanceModal || !attendanceBody) return;
            attendanceBody.innerHTML = '<div class="text-muted small">Loading…</div>';
            bootstrap.Modal.getOrCreateInstance(attendanceModal).show();
            try {
                const res = await fetch('fm_meeting_attendance_report.php?invitation_id=' + encodeURIComponent(id), { credentials: 'same-origin' });
                const data = await res.json();
                if (!data.ok) {
                    attendanceBody.innerHTML = '<div class="text-danger">' + escapeHtml(data.message || 'Failed to load') + '</div>';
                    return;
                }
                let html = '<p class="small text-muted mb-3">' + escapeHtml(data.meeting.topic || '') + ' · Guest link: <a href="' + escapeHtml(data.meeting.guest_join_url) + '" target="_blank" rel="noopener">open</a></p>';
                html += '<h6 class="mb-2">Invited recipients</h6>';
                html += '<div class="table-responsive mb-3"><table class="table table-sm table-bordered"><thead><tr><th>Name</th><th>Email</th><th>Email sent</th><th>Joined</th><th>Join count</th></tr></thead><tbody>';
                (data.invitees || []).forEach(function (row) {
                    html += '<tr><td>' + escapeHtml(row.recipient_name || '') + '</td><td>' + escapeHtml(row.recipient_email || '') + '</td>';
                    html += '<td>' + (row.email_sent == 1 ? 'Yes' : 'No') + '</td>';
                    html += '<td>' + escapeHtml(row.joined_at || '—') + '</td><td>' + Number(row.join_count || 0) + '</td></tr>';
                });
                html += '</tbody></table></div>';
                html += '<h6 class="mb-2">Join log</h6>';
                html += '<div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>Name</th><th>Email</th><th>Type</th><th>Joined</th><th>Left</th></tr></thead><tbody>';
                (data.attendance_log || []).forEach(function (row) {
                    html += '<tr><td>' + escapeHtml(row.participant_name || '') + '</td><td>' + escapeHtml(row.participant_email || '—') + '</td>';
                    html += '<td>' + escapeHtml(row.participant_type || '') + '</td><td>' + escapeHtml(row.joined_at || '') + '</td><td>' + escapeHtml(row.left_at || '—') + '</td></tr>';
                });
                html += '</tbody></table></div>';
                attendanceBody.innerHTML = html;
            } catch (err) {
                attendanceBody.innerHTML = '<div class="text-danger">Could not load attendance report.</div>';
            }
            return;
        }

        const deleteBtn = e.target.closest('.btn-delete-meeting');
        if (deleteBtn) {
            const id = deleteBtn.getAttribute('data-id');
            const topic = deleteBtn.getAttribute('data-topic') || 'this meeting';
            if (!id) return;
            if (!confirm('Delete "' + topic + '" from the list and remove the Daily room?')) {
                return;
            }
            deleteBtn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('invitation_id', id);
                fd.append('delete_zoom', '1');
                const res = await fetch('delete_francophonie_meeting_invitation.php', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                });
                const data = await res.json();
                if (!data.success) {
                    alert(data.message || 'Delete failed');
                    deleteBtn.disabled = false;
                    return;
                }
                document.getElementById('meeting-row-' + id)?.remove();
                updateHistoryCount();
                const body = document.getElementById('historyTableBody');
                const empty = document.getElementById('historyEmpty');
                const wrap = document.getElementById('historyTableWrap');
                if (body && body.querySelectorAll('tr').length === 0) {
                    wrap?.classList.add('d-none');
                    empty?.classList.remove('d-none');
                }
            } catch (err) {
                alert('Delete request failed.');
                deleteBtn.disabled = false;
            }
        }
    });
})();
</script>
</body>
</html>

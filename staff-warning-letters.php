<?php
// staff-warning-letters.php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/includes/company_branding.php';

$sessionRole = isset($_SESSION['role']) ? trim((string) $_SESSION['role']) : '';
$dbRole = '';
$adminPk = !empty($_SESSION['id']) ? (int) $_SESSION['id'] : (!empty($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : 0);
if ($adminPk > 0) {
    if ($st = $conn->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1')) {
        $st->bind_param('i', $adminPk);
        $st->execute();
        if ($r = $st->get_result()->fetch_assoc()) {
            $dbRole = trim((string) ($r['role'] ?? ''));
        }
        $st->close();
    }
}
$isSuperadmin = xander_is_superadmin_role($dbRole) || xander_is_superadmin_role($sessionRole);
if (!$isSuperadmin) {
    http_response_code(403);
    exit('Access denied — superadmin only.');
}

$appRoot = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Staff Letters | <?= htmlspecialchars(PCVC_COMPANY_DISPLAY_NAME, ENT_QUOTES, 'UTF-8') ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">

<!-- Tailwind -->
<script src="https://cdn.tailwindcss.com"></script>

<!-- TinyMCE (community CDN, no key required for basic use) -->
<script src="https://cdn.jsdelivr.net/npm/tinymce@7/tinymce.min.js"></script>

<style>
    body { background:#f1f5f9; font-family: 'Segoe UI', system-ui, sans-serif; }
    .card { background:#fff; border:1px solid #e2e8f0; border-radius:16px; box-shadow:0 1px 3px rgba(15,23,42,.05); }
    .label { font-size: 12px; font-weight: 600; color:#475569; margin-bottom: 4px; display:block; text-transform: uppercase; letter-spacing: .04em; }
    .mini-label { font-size: 11px; font-weight: 600; color:#64748b; text-transform: uppercase; letter-spacing: .04em; }
    .hint { font-size: 12px; color:#64748b; margin-top:6px; }
    .input { width: 100%; border: 1px solid #cbd5e1; border-radius: 10px; padding: 9px 12px; font-size: 14px; background:#fff; }
    .input:focus { outline:none; border-color:#16a34a; box-shadow: 0 0 0 3px rgba(22,163,74,.15); }
    .btn { display:inline-flex; align-items:center; justify-content:center; gap:.4rem; border-radius:10px; padding:9px 16px; font-weight:600; font-size:14px; cursor:pointer; transition:.15s; }
    .btn-primary { background:linear-gradient(135deg,#16a34a,#15803d); color:#fff; border:1px solid #15803d; box-shadow:0 4px 12px rgba(22,163,74,.25); }
    .btn-primary:hover { filter:brightness(1.05); }
    .btn-primary:disabled { opacity:.6; cursor:not-allowed; box-shadow:none; }
    .btn-secondary { background:#fff; color:#0f172a; border:1px solid #cbd5e1; }
    .btn-secondary:hover { background:#f8fafc; }
    .btn-danger { background:#dc2626; color:#fff; border:1px solid #b91c1c; }
    .pill { font-size: 11px; font-weight: 600; padding: 3px 9px; border-radius: 9999px; display:inline-block; }
    .pill-ok { background:#dcfce7; color:#166534; }
    .pill-fail { background:#fee2e2; color:#991b1b; }
    .pill-warn { background:#fef3c7; color:#92400e; }
    .pill-muted { background:#f1f5f9; color:#475569; }
    .step { display:flex; align-items:center; gap:10px; }
    .step-no { width:28px; height:28px; border-radius:9999px; background:#dcfce7; color:#166534; font-weight:800; font-size:13px; display:inline-flex; align-items:center; justify-content:center; }
    .step h2 { font-size:15px; font-weight:700; margin:0; }
    .count-badge { font-size:12px; font-weight:700; background:#eef2ff; color:#4338ca; padding:4px 10px; border-radius:9999px; }
    .r-card { border:1px solid #e2e8f0; border-radius:14px; padding:14px; background:#fff; transition:.15s; }
    .r-card:hover { border-color:#bbf7d0; box-shadow:0 6px 16px rgba(22,163,74,.08); }
    .r-avatar { width:40px; height:40px; border-radius:12px; background:linear-gradient(135deg,#22c55e,#15803d); color:#fff; font-weight:800; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
    .r-remove { width:28px; height:28px; border-radius:8px; border:1px solid #fecaca; background:#fff5f5; color:#b91c1c; font-size:18px; line-height:1; cursor:pointer; flex-shrink:0; }
    .r-remove:hover { background:#fee2e2; }
    .empty { border:2px dashed #cbd5e1; border-radius:14px; padding:22px; text-align:center; color:#64748b; font-size:14px; }
    .tpl-btn { text-align:left; font-size:12px; padding:8px 10px; }
    .channel { display:flex; align-items:flex-start; gap:10px; border:1px solid #e2e8f0; border-radius:12px; padding:12px; cursor:pointer; }
    .channel:has(input:checked) { border-color:#86efac; background:#f0fdf4; }
    .channel input { margin-top:3px; }
    .summary-box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:12px; font-size:13px; color:#334155; }
    .result-row { border:1px solid #e2e8f0; border-radius:12px; padding:10px 12px; display:flex; flex-direction:column; gap:6px; }
    .select2-container--default .select2-selection--multiple { min-height:44px; border:1px solid #cbd5e1; border-radius:10px; padding:4px 6px; }
    .select2-container--default.select2-container--focus .select2-selection--multiple { border-color:#16a34a; box-shadow:0 0 0 3px rgba(22,163,74,.15); }
    .select2-container--default .select2-selection--multiple .select2-selection__choice { background:#dcfce7; border:1px solid #bbf7d0; color:#166534; border-radius:8px; font-weight:600; }
    .select2-container--default .select2-selection--multiple .select2-selection__choice__remove { color:#166534; }
    .select2-container { width: 100% !important; }
    .staff-toolbar { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
    .staff-toolbar .input { flex:1 1 220px; }
    .staff-checklist { max-height:280px; overflow:auto; border:1px solid #e2e8f0; border-radius:12px; background:#fff; }
    .staff-check { display:flex; align-items:flex-start; gap:10px; padding:9px 12px; border-bottom:1px solid #f1f5f9; cursor:pointer; }
    .staff-check:last-child { border-bottom:0; }
    .staff-check:hover { background:#f8fafc; }
    .staff-check input { margin-top:3px; }
    .staff-check .meta { font-size:12px; color:#64748b; }
</style>
</head>
<body class="text-slate-900">

<div class="max-w-7xl mx-auto p-6">

    <!-- Header -->
    <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-rose-700">Staff Letters</h1>
            <p class="text-sm text-slate-600">Choose a letter type, select the staff, and write your message. Each selected staff member receives one message per delivery channel.</p>
        </div>
        <button id="btnRefreshHistory" type="button" class="btn btn-secondary">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M4 4v5h.582m15.418 7v-5h-.581M5.59 9.001A7.5 7.5 0 0 1 17.5 11M14.41 14.999A7.5 7.5 0 0 1 2.5 13" stroke="currentColor" stroke-width="1.6" fill="none"/></svg>
            Refresh history
        </button>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">

        <div class="xl:col-span-2 space-y-6">

            <!-- Step 1: Recipients -->
            <section class="card p-6">
                <div class="flex items-center justify-between mb-4">
                    <div class="step"><span class="step-no">1</span><h2>Recipients</h2></div>
                    <span id="recipientCount" class="count-badge">0 selected</span>
                </div>
                <div class="staff-toolbar">
                    <input id="staffSearch" type="search" class="input" placeholder="Search staff by name, email, or position">
                    <button type="button" id="btnSelectShown" class="btn btn-secondary">Select all shown</button>
                    <button type="button" id="btnClearStaff" class="btn btn-secondary">Clear selection</button>
                </div>
                <div id="staffChecklist" class="staff-checklist"></div>
                <p class="hint">Tick as many staff as you need. The same message is sent to every selected person. You can correct each person's email or WhatsApp number below before sending.</p>

                <div id="recipientList" class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-4"></div>
                <div id="recipientEmpty" class="empty mt-4">No staff selected yet. Tick one or more staff above.</div>
            </section>

            <!-- Step 2: Letter -->
            <section class="card p-6">
                <div class="step mb-4"><span class="step-no">2</span><h2>Letter</h2></div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                    <div>
                        <label class="label" for="letterObject">Object</label>
                        <select id="letterObject" class="input">
                            <option value="Warning letter">Warning letter</option>
                            <option value="Reminder">Reminder</option>
                            <option value="Notice">Notice</option>
                            <option value="Advisory">Advisory</option>
                            <option value="Request">Request</option>
                            <option value="__custom__">Custom object…</option>
                        </select>
                    </div>
                    <div class="md:col-span-2" id="customObjectWrap" hidden>
                        <label class="label" for="customLetterObject">Custom object</label>
                        <input id="customLetterObject" type="text" class="input" maxlength="120" placeholder="e.g. Final reminder">
                    </div>
                    <div class="md:col-span-2">
                        <label class="label" for="warningSubject">Subject</label>
                        <input id="warningSubject" type="text" class="input" placeholder="e.g. Repeated lateness">
                    </div>
                </div>

                <div class="mb-4">
                    <span class="label">Quick templates</span>
                    <p class="hint mb-2">Select a template to fill the object, subject, and letter. You can edit all of them before sending.</p>
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-2" id="templateButtons"></div>
                </div>

                <div>
                    <label class="label">Letter body</label>
                    <textarea id="warningEditor"></textarea>
                </div>
            </section>
        </div>

        <!-- Step 3: Delivery (sticky side panel) -->
        <aside class="space-y-6">
            <section class="card p-6 xl:sticky xl:top-6">
                <div class="step mb-4"><span class="step-no">3</span><h2>Delivery &amp; send</h2></div>

                <div class="space-y-2 mb-4">
                    <label class="channel">
                        <input type="checkbox" id="sendEmail" checked>
                        <span><span class="block text-sm font-semibold">Email</span><span class="block text-xs text-slate-500">Letter PDF attached to the email</span></span>
                    </label>
                    <label class="channel">
                        <input type="checkbox" id="sendWhatsapp" checked>
                        <span><span class="block text-sm font-semibold">WhatsApp</span><span class="block text-xs text-slate-500">Short letters appear in the chat. Longer letters and warnings include the full PDF in one message.</span></span>
                    </label>
                </div>

                <div id="sendSummary" class="summary-box mb-4">Select staff to get started.</div>

                <div class="space-y-2">
                    <button id="btnSend" type="button" class="btn btn-primary w-full" disabled>
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M2.94 2.06a1 1 0 0 1 1.06-.23l13 6a1 1 0 0 1 0 1.81l-13 6A1 1 0 0 1 2.6 14.4l1.8-3.9L10 9 4.4 7.5 2.6 3.6a1 1 0 0 1 .34-1.54Z"/></svg>
                        <span id="btnSendLabel">Send notification</span>
                    </button>
                    <div id="sendStatus" class="text-sm"></div>
                </div>

                <div id="sendResults" class="hidden mt-4 space-y-2"></div>
            </section>
        </aside>
    </div>

    <!-- History Card -->
    <section class="card p-6 mt-6">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <h2 class="text-base font-bold">Recent staff letters</h2>
            <input id="historySearch" type="search" class="input" style="max-width:300px;" placeholder="Search by staff, object, or subject…">
        </div>
        <div id="historyList" class="grid grid-cols-1 lg:grid-cols-2 gap-3"></div>
        <p id="historyEmpty" class="text-sm text-slate-500 hidden">No staff letters yet.</p>
    </section>

</div>

<!-- Sending overlay -->
<div id="sendingOverlay" class="hidden fixed inset-0 bg-slate-900/55 z-[200] flex items-center justify-center">
    <div class="bg-white rounded-xl shadow-xl p-8 w-full max-w-md text-center">
        <svg class="animate-spin h-10 w-10 mx-auto text-emerald-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" stroke-opacity="0.25"></circle>
            <path d="M22 12a10 10 0 0 1-10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round" fill="none"></path>
        </svg>
        <div id="sendingTitle" class="mt-3 text-base font-bold text-slate-900">Working…</div>
        <div id="sendingHint" class="mt-1 text-xs text-slate-600">This usually takes a few seconds.</div>
        <div class="flex gap-1.5 justify-center mt-3">
            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-bounce" style="animation-delay:0ms"></span>
            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-bounce" style="animation-delay:150ms"></span>
            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-bounce" style="animation-delay:300ms"></span>
        </div>
    </div>
</div>

<script>
window.APP_ROOT = <?= json_encode($appRoot, JSON_UNESCAPED_SLASHES) ?>;

function projectApiPath(rel) {
    const base = (window.APP_ROOT || "").replace(/\/$/, "");
    return base ? `${base}/${rel.replace(/^\//, "")}` : rel;
}

/* ============ Helpers ============ */
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const isEmail = s => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(s || '').trim());
const initials = name => (String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(p => p[0].toUpperCase()).join('') || '?');
const personalize = (html, name) => html.replace(/\{\{\s*name\s*\}\}/gi, esc(name || 'Colleague'));

/* ============ TinyMCE ============ */
tinymce.init({
    selector: '#warningEditor',
    height: 380,
    menubar: false,
    plugins: 'lists link table paste',
    toolbar: 'undo redo | styles bold italic underline forecolor | bullist numlist | alignleft aligncenter alignright | link table | removeformat',
    branding: false,
    statusbar: false,
    paste_as_text: false,
    content_style: 'body{font-family:Segoe UI,Arial,sans-serif;font-size:14px;line-height:1.6;color:#1e293b;}'
});

/* ============ Spinner ============ */
const overlay = document.getElementById('sendingOverlay');
const oTitle  = document.getElementById('sendingTitle');
const oHint   = document.getElementById('sendingHint');
let stageTimer = null;
function showSpinner(stages){
    overlay.classList.remove('hidden');
    let i = 0;
    if (stages && stages.length){
        oTitle.textContent = stages[0].title;
        oHint.textContent  = stages[0].hint;
        clearInterval(stageTimer);
        stageTimer = setInterval(()=>{ i = (i+1)%stages.length; oTitle.textContent = stages[i].title; oHint.textContent = stages[i].hint; }, 1300);
    }
}
function showSpinnerText(title, hint){
    overlay.classList.remove('hidden');
    clearInterval(stageTimer); stageTimer = null;
    oTitle.textContent = title;
    oHint.textContent = hint || '';
}
function hideSpinner(){
    overlay.classList.add('hidden');
    clearInterval(stageTimer); stageTimer = null;
}

/* ============ Recipients (multi-select) ============ */
const recipients = new Map(); // id -> { id, name, position, email, phone }
let staffDirectory = [];

function addRecipient(raw){
    const id = String(raw.id);
    if (recipients.has(id)) return;
    recipients.set(id, {
        id,
        name: raw.name || 'Staff',
        position: raw.position || '',
        email: raw.email || '',
        phone: raw.phone || ''
    });
}

function removeRecipient(id){
    recipients.delete(String(id));
    renderChecklist();
    renderRecipients();
}

function staffMatches(staff, query){
    if (!query) return true;
    const hay = [staff.name, staff.email, staff.phone, staff.position, staff.role].join(' ').toLowerCase();
    return hay.includes(query);
}

function shownStaff(){
    const query = document.getElementById('staffSearch').value.trim().toLowerCase();
    return staffDirectory.filter(staff => staffMatches(staff, query));
}

function renderChecklist(){
    const box = document.getElementById('staffChecklist');
    const shown = shownStaff();
    if (!staffDirectory.length) {
        box.innerHTML = '<div class="p-3 text-sm text-slate-500">Loading staff…</div>';
        return;
    }
    if (!shown.length) {
        box.innerHTML = '<div class="p-3 text-sm text-slate-500">No staff match that search.</div>';
        return;
    }
    box.innerHTML = shown.map(staff => {
        const id = String(staff.id);
        const checked = recipients.has(id) ? 'checked' : '';
        return `<label class="staff-check">
            <input type="checkbox" data-staff-id="${esc(id)}" ${checked}>
            <span>
                <span class="block text-sm font-semibold text-slate-900">${esc(staff.name)}</span>
                <span class="meta">${esc(staff.position || 'Staff')} · ${esc(staff.email || 'No email')} · ${esc(staff.phone || 'No WhatsApp')}</span>
            </span>
        </label>`;
    }).join('');
}

async function loadStaffDirectory(){
    const box = document.getElementById('staffChecklist');
    try {
        const res = await fetch(projectApiPath('api/staff-warning-letter.php?action=staff_list'), { credentials:'same-origin' });
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.message || 'Could not load staff');
        staffDirectory = data?.data?.items || [];
        renderChecklist();
    } catch (e) {
        box.innerHTML = `<div class="p-3 text-sm text-red-600">${esc(e.message || 'Could not load staff')}</div>`;
    }
}

document.getElementById('staffChecklist').addEventListener('change', e => {
    const input = e.target.closest('input[data-staff-id]');
    if (!input) return;
    const staff = staffDirectory.find(item => String(item.id) === String(input.dataset.staffId));
    if (!staff) return;
    if (input.checked) addRecipient(staff);
    else recipients.delete(String(staff.id));
    renderRecipients();
});
document.getElementById('staffSearch').addEventListener('input', renderChecklist);
document.getElementById('btnSelectShown').addEventListener('click', () => {
    shownStaff().forEach(addRecipient);
    renderChecklist();
    renderRecipients();
});
document.getElementById('btnClearStaff').addEventListener('click', () => {
    recipients.clear();
    renderChecklist();
    renderRecipients();
});

function renderRecipients(){
    const list = document.getElementById('recipientList');
    list.innerHTML = '';
    document.getElementById('recipientEmpty').classList.toggle('hidden', recipients.size > 0);
    document.getElementById('recipientCount').textContent = recipients.size + ' selected';

    recipients.forEach(r => {
        const card = document.createElement('div');
        card.className = 'r-card';
        card.innerHTML = `
            <div class="flex items-start gap-3">
                <div class="r-avatar">${esc(initials(r.name))}</div>
                <div class="min-w-0 flex-1">
                    <div class="font-semibold text-slate-900 truncate">${esc(r.name)}</div>
                    <div class="text-xs text-slate-500 truncate">${esc(r.position || 'Staff')}</div>
                </div>
                <button type="button" class="r-remove" data-remove="${esc(r.id)}" title="Remove recipient">&times;</button>
            </div>
            <div class="grid grid-cols-1 gap-2 mt-3">
                <div>
                    <div class="mini-label mb-1">Email</div>
                    <input class="input text-sm" type="email" data-field="email" data-id="${esc(r.id)}" value="${esc(r.email)}" placeholder="staff@example.com">
                </div>
                <div>
                    <div class="mini-label mb-1">WhatsApp</div>
                    <input class="input text-sm" type="tel" data-field="phone" data-id="${esc(r.id)}" value="${esc(r.phone)}" placeholder="+254…">
                </div>
            </div>
            <div class="flex justify-end mt-3">
                <button type="button" class="btn btn-secondary text-xs" data-preview="${esc(r.id)}">Preview PDF</button>
            </div>`;
        list.appendChild(card);
    });
    updateSummary();
}

document.getElementById('recipientList').addEventListener('input', e => {
    const t = e.target;
    if (!t.dataset || !t.dataset.field) return;
    const r = recipients.get(String(t.dataset.id));
    if (!r) return;
    if (t.dataset.field === 'email') r.email = t.value.trim();
    if (t.dataset.field === 'phone') r.phone = t.value.trim();
    updateSummary();
});

document.getElementById('recipientList').addEventListener('click', e => {
    const rm = e.target.closest('[data-remove]');
    if (rm) { removeRecipient(rm.dataset.remove); return; }
    const pv = e.target.closest('[data-preview]');
    if (pv) { previewFor(pv.dataset.preview); }
});

function channelsLabel(sendEm, sendWa){
    const parts = [];
    if (sendEm) parts.push('Email');
    if (sendWa) parts.push('WhatsApp');
    return parts.join(' + ') || 'no channel';
}

function updateSummary(){
    const n = recipients.size;
    const sendEm = document.getElementById('sendEmail').checked;
    const sendWa = document.getElementById('sendWhatsapp').checked;
    const summary = document.getElementById('sendSummary');
    const btn = document.getElementById('btnSend');
    const label = document.getElementById('btnSendLabel');

    if (n === 0) {
        summary.textContent = 'Select staff to get started.';
        label.textContent = 'Send notification';
        btn.disabled = true;
        return;
    }
    const missing = [...recipients.values()].filter(r => (sendEm && !isEmail(r.email)) || (sendWa && !r.phone));
    summary.innerHTML = `The same message will be sent to <strong>${n}</strong> staff member${n === 1 ? '' : 's'} via <strong>${esc(channelsLabel(sendEm, sendWa))}</strong>.`
        + (missing.length ? `<div class="mt-2 text-red-600">Fix missing ${sendEm ? 'email' : ''}${sendEm && sendWa ? ' / ' : ''}${sendWa ? 'WhatsApp' : ''} for: ${esc(missing.map(m => m.name).join(', '))}</div>` : '');
    label.textContent = `Send this message to ${n} staff`;
    btn.disabled = false;
}

document.getElementById('sendEmail').addEventListener('change', updateSummary);
document.getElementById('sendWhatsapp').addEventListener('change', updateSummary);

/* ============ Object + templates ============ */
const PRESET_OBJECTS = ['Warning letter', 'Reminder', 'Notice', 'Advisory', 'Request'];
const TEMPLATES = [
    { id: 'lateness', label: 'Lateness / Absenteeism', object: 'Warning letter', subject: 'Repeated lateness', body: (n) => `<p>Dear ${n},</p><p>This letter serves as an <strong>official warning</strong> regarding your repeated lateness/absenteeism, which is in breach of our attendance policy.</p><p>You are expected to report to work on time as per the agreed schedule, and to notify your supervisor in advance whenever you are unable to do so. Continued violation of attendance rules may lead to further disciplinary action, including suspension or termination of employment.</p><p>Kindly take this notice seriously and improve immediately.</p>` },
    { id: 'performance', label: 'Poor performance', object: 'Warning letter', subject: 'Performance concern', body: (n) => `<p>Dear ${n},</p><p>This is an <strong>official warning</strong> regarding the consistent under-performance observed in your assigned duties over recent weeks.</p><p>You are required to meet the agreed performance standards. We will schedule a follow-up review in 30 days to evaluate progress. Failure to improve may result in further disciplinary measures.</p><p>We trust you will take immediate corrective action.</p>` },
    { id: 'conduct', label: 'Misconduct', object: 'Warning letter', subject: 'Workplace misconduct', body: (n) => `<p>Dear ${n},</p><p>This letter is to formally <strong>warn you</strong> about the recent incident of misconduct in the workplace, which is contrary to our company code of conduct.</p><p>All staff are expected to maintain professional behaviour, respect colleagues, clients, and visitors at all times. Any further misconduct will lead to stronger disciplinary action.</p><p>You are kindly requested to acknowledge this letter and adjust your behaviour accordingly.</p>` },
    { id: 'policy', label: 'Policy violation', object: 'Warning letter', subject: 'Policy violation', body: (n) => `<p>Dear ${n},</p><p>This is an <strong>official warning</strong> regarding a violation of company policy as observed by management.</p><p>You are expected to adhere strictly to all internal policies and procedures. A repeat of the same offence may result in suspension or termination of employment as per the staff handbook.</p><p>Kindly take this notice seriously.</p>` },
    { id: 'attendance-reminder', label: 'Attendance reminder', object: 'Reminder', subject: 'Attendance reminder', body: (n) => `<p>Dear ${n},</p><p>This is a <strong>reminder</strong> to keep to the agreed reporting time and to inform your supervisor in advance if you will be late or absent.</p><p>Please treat this reminder as a prompt to correct the attendance record. If you need support with the schedule, contact your supervisor.</p>` },
    { id: 'documents-reminder', label: 'Pending documents', object: 'Reminder', subject: 'Pending documents', body: (n) => `<p>Dear ${n},</p><p>This is a <strong>reminder</strong> that some required documents or updates are still pending on your file.</p><p>Kindly submit the outstanding items as soon as possible so the office can complete the next step.</p>` },
    { id: 'meeting-reminder', label: 'Meeting reminder', object: 'Reminder', subject: 'Meeting reminder', body: (n) => `<p>Dear ${n},</p><p>This is a <strong>reminder</strong> about the upcoming meeting or follow-up discussed with the office.</p><p>Please confirm your availability and attend on time.</p>` },
    { id: 'deadline-reminder', label: 'Deadline reminder', object: 'Reminder', subject: 'Deadline reminder', body: (n) => `<p>Dear ${n},</p><p>This is a <strong>reminder</strong> that an assigned task or report is due.</p><p>Kindly complete the outstanding work before the deadline and update your supervisor if anything will delay it.</p>` },
    { id: 'general-notice', label: 'General notice', object: 'Notice', subject: 'Staff notice', body: (n) => `<p>Dear ${n},</p><p>Please read this <strong>notice</strong> carefully and follow the instructions below.</p><p></p>` },
];

function currentLetterObject(){
    const selected = document.getElementById('letterObject').value;
    if (selected === '__custom__') return document.getElementById('customLetterObject').value.trim();
    return selected.trim();
}

function setLetterObject(value){
    const select = document.getElementById('letterObject');
    const custom = document.getElementById('customLetterObject');
    const wrap = document.getElementById('customObjectWrap');
    if (PRESET_OBJECTS.includes(value)) {
        select.value = value;
        wrap.hidden = true;
    } else {
        select.value = '__custom__';
        custom.value = value;
        wrap.hidden = false;
    }
    updateTopicPreview();
}

function updateTopicPreview(){
    return;
}

function renderTemplateButtons(){
    const box = document.getElementById('templateButtons');
    box.innerHTML = TEMPLATES.map(t => `<button type="button" data-tpl="${esc(t.id)}" class="btn btn-secondary tpl-btn">${esc(t.label)}</button>`).join('');
    box.querySelectorAll('[data-tpl]').forEach(btn => {
        btn.addEventListener('click', () => {
            const tpl = TEMPLATES.find(t => t.id === btn.dataset.tpl);
            if (!tpl) return;
            setLetterObject(tpl.object);
            document.getElementById('warningSubject').value = tpl.subject;
            const only = recipients.size === 1 ? [...recipients.values()][0].name : '';
            tinymce.get('warningEditor').setContent(tpl.body(only ? esc(only) : '{{name}}'));
            updateTopicPreview();
        });
    });
}

document.getElementById('letterObject').addEventListener('change', () => {
    const custom = document.getElementById('letterObject').value === '__custom__';
    document.getElementById('customObjectWrap').hidden = !custom;
    if (custom) document.getElementById('customLetterObject').focus();
    updateTopicPreview();
});
document.getElementById('customLetterObject').addEventListener('input', updateTopicPreview);
document.getElementById('warningSubject').addEventListener('input', updateTopicPreview);
renderTemplateButtons();
updateTopicPreview();


/* ============ Form read ============ */
function readForm(){
    return {
        object: currentLetterObject(),
        subj: document.getElementById('warningSubject').value.trim(),
        content: tinymce.get('warningEditor').getContent({format:'html'}).trim(),
        sendEm: document.getElementById('sendEmail').checked,
        sendWa: document.getElementById('sendWhatsapp').checked,
        list: [...recipients.values()],
    };
}

function validateLetter(f){
    if (!f.object){ alert('Select or enter the object, for example Reminder.'); return false; }
    if (!f.subj){ alert('Enter a subject.'); return false; }
    if (!f.content || f.content.replace(/<[^>]+>/g,'').trim()===''){ alert('Write the letter body.'); return false; }
    return true;
}

/* ============ Preview (one PDF per recipient) ============ */
async function previewFor(id){
    const r = recipients.get(String(id));
    if (!r) return;
    const f = readForm();
    if (!validateLetter(f)) return;
    showSpinnerText('Building letter…', 'For ' + r.name);
    try {
        const fd = new FormData();
        fd.append('staff_id', String(r.id));
        fd.append('letter_type', f.object);
        fd.append('subject', f.subj);
        fd.append('content_html', personalize(f.content, r.name));
        const res = await fetch(projectApiPath('api/staff-warning-letter.php?action=preview'), { method:'POST', credentials:'same-origin', body: fd });
        const data = await res.json();
        if (!res.ok || !data.success){ throw new Error(data.message || 'Preview failed'); }
        window.open(data.data.pdf_url, '_blank');
    } catch (e) { alert(e.message || 'Preview failed.'); }
    finally { hideSpinner(); }
}

/* ============ Send (sequential, one letter per recipient) ============ */
document.getElementById('btnSend').addEventListener('click', async () => {
    const f = readForm();
    const btn = document.getElementById('btnSend');
    const statusEl = document.getElementById('sendStatus');
    const resultsEl = document.getElementById('sendResults');
    statusEl.textContent = '';
    resultsEl.classList.add('hidden');
    resultsEl.innerHTML = '';

    if (!f.list.length){ alert('Select at least one staff member.'); return; }
    if (!validateLetter(f)) return;
    if (!f.sendEm && !f.sendWa){ alert('Select Email and/or WhatsApp.'); return; }
    for (const r of f.list) {
        if (f.sendEm && !isEmail(r.email)) { alert(`Enter a valid email for ${r.name}.`); return; }
        if (f.sendWa && !r.phone) { alert(`Enter a WhatsApp number for ${r.name}.`); return; }
    }

    const channels = channelsLabel(f.sendEm, f.sendWa);
    btn.disabled = true;
    const results = [];
    for (let i = 0; i < f.list.length; i++) {
        const r = f.list[i];
        showSpinnerText(`Sending ${i + 1} of ${f.list.length}`, `${r.name} · ${channels}`);
        try {
            const fd = new FormData();
            fd.append('staff_id', String(r.id));
            fd.append('letter_type', f.object);
            fd.append('subject', f.subj);
            fd.append('content_html', personalize(f.content, r.name));
            fd.append('override_email', r.email || '');
            fd.append('override_phone', r.phone || '');
            fd.append('send_email', f.sendEm ? '1' : '0');
            fd.append('send_whatsapp', f.sendWa ? '1' : '0');
            const res = await fetch(projectApiPath('api/staff-warning-letter.php?action=send'), { method:'POST', credentials:'same-origin', body: fd });
            const data = await res.json();
            if (!res.ok || !data.success){ throw new Error(data.message || 'Send failed'); }
            results.push({ r, em: data.data.email || {}, wa: data.data.whatsapp || {}, error: '' });
        } catch (e) {
            results.push({ r, em: {}, wa: {}, error: e.message || 'Send failed' });
        }
    }
    hideSpinner();
    btn.disabled = false;
    renderResults(results, f);
    loadHistory();
});

function resultOk(x, f){
    if (x.error) return false;
    if (f.sendEm && !x.em.sent) return false;
    if (f.sendWa && !x.wa.sent) return false;
    return true;
}

function renderResults(results, f){
    const resultsEl = document.getElementById('sendResults');
    const statusEl = document.getElementById('sendStatus');
    const okCount = results.filter(x => resultOk(x, f)).length;
    const allOk = okCount === results.length;

    statusEl.className = 'text-sm ' + (allOk ? 'text-emerald-700' : 'text-amber-700');
    statusEl.textContent = `Sent to ${okCount} of ${results.length} recipient${results.length === 1 ? '' : 's'}.`;

    const rows = results.map(x => {
        const pills = [];
        const errs = [];
        if (x.error) {
            pills.push('<span class="pill pill-fail">Failed</span>');
            errs.push(x.error);
        }
        if (f.sendEm && !x.error) {
            if (x.em.sent) pills.push('<span class="pill pill-ok">Email sent</span>');
            else { pills.push('<span class="pill pill-fail">Email failed</span>'); if (x.em.error) errs.push('Email: ' + x.em.error); }
        }
        if (f.sendWa && !x.error) {
            if (x.wa.sent) {
                if (x.wa.pdf_attached) pills.push('<span class="pill pill-ok">WhatsApp + PDF</span>');
                else if (String(x.wa.method || '').indexOf('letter_text') === 0) pills.push('<span class="pill pill-ok">WhatsApp text</span>');
                else pills.push('<span class="pill pill-warn">WhatsApp text only</span>');
                if (!x.wa.pdf_attached && x.wa.error) errs.push('WhatsApp: ' + x.wa.error);
            } else {
                pills.push(x.wa.not_on_whatsapp ? '<span class="pill pill-muted">Not on WhatsApp</span>' : '<span class="pill pill-fail">WhatsApp failed</span>');
                if (x.wa.error) errs.push('WhatsApp: ' + x.wa.error);
            }
        }
        const ok = resultOk(x, f);
        return `
            <div class="result-row">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-semibold text-sm truncate">${esc(x.r.name)}</span>
                    <span class="pill ${ok ? 'pill-ok' : 'pill-fail'}">${ok ? 'Sent' : 'Needs attention'}</span>
                </div>
                <div class="flex flex-wrap gap-1">${pills.join(' ')}</div>
                ${errs.length ? `<div class="text-xs text-red-600">${errs.map(esc).join(' · ')}</div>` : ''}
            </div>`;
    }).join('');

    resultsEl.innerHTML = `<div class="text-sm font-bold ${allOk ? 'text-emerald-700' : 'text-amber-700'}">Send report</div>${rows}`;
    resultsEl.classList.remove('hidden');
}

/* ============ History ============ */
async function loadHistory(){
    const q = document.getElementById('historySearch').value.trim();
    const list = document.getElementById('historyList');
    const empty = document.getElementById('historyEmpty');
    list.innerHTML = '';
    try {
        const res = await fetch(projectApiPath('api/staff-warning-letter.php?action=list&q=' + encodeURIComponent(q)), { credentials:'same-origin' });
        const data = await res.json();
        const items = data?.data?.items || [];
        if (!items.length){ empty.classList.remove('hidden'); return; }
        empty.classList.add('hidden');
        items.forEach(it => {
            const div = document.createElement('div');
            div.className = 'rounded-xl border border-slate-200 p-4 bg-white';
            const emPill = it.email_sent==1 ? '<span class="pill pill-ok">Email sent</span>' : '<span class="pill pill-fail">Email not sent</span>';
            const waPill = it.whatsapp_sent==1 ? `<span class="pill pill-ok">WhatsApp (${esc(it.whatsapp_method||'sent')})</span>` : '<span class="pill pill-fail">WhatsApp not sent</span>';
            const created = new Date((it.created_at||'').replace(' ', 'T')).toLocaleString();
            div.innerHTML = `
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="font-semibold text-slate-900 truncate">${esc(it.staff_name||'—')}</div>
                        <div class="text-xs text-slate-500 truncate">${esc(it.staff_email||'')} ${it.staff_phone ? '· ' + esc(it.staff_phone) : ''}</div>
                        <div class="text-sm text-slate-700 mt-1 truncate">${esc(it.letter_type || 'Warning letter')}${it.subject ? ' — ' + esc(it.subject) : ''}</div>
                        <div class="text-[11px] text-slate-400 mt-1">${esc(created)}</div>
                    </div>
                    <button type="button" data-del="${esc(it.id)}" class="btn btn-danger text-xs shrink-0">Delete</button>
                </div>
                <div class="flex flex-wrap items-center gap-2 mt-3">
                    ${emPill} ${waPill}
                    ${it.pdf_url ? `<a href="${esc(it.pdf_url)}" target="_blank" rel="noopener" class="btn btn-secondary text-xs ml-auto">View PDF</a>` : ''}
                </div>`;
            list.appendChild(div);
        });
        list.querySelectorAll('[data-del]').forEach(b => b.addEventListener('click', async (e)=>{
            const id = e.currentTarget.dataset.del;
            if (!confirm('Delete this letter record?')) return;
            const fd = new FormData(); fd.append('id', id);
            await fetch(projectApiPath('api/staff-warning-letter.php?action=delete'), {method:'POST', credentials:'same-origin', body: fd});
            loadHistory();
        }));
    } catch (e) { console.error(e); }
}
document.getElementById('btnRefreshHistory').addEventListener('click', loadHistory);
let histTimer; document.getElementById('historySearch').addEventListener('input', () => { clearTimeout(histTimer); histTimer = setTimeout(loadHistory, 250); });
renderRecipients();
loadStaffDirectory();
loadHistory();
</script>
</body>
</html>

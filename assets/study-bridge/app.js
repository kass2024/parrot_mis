'use strict';
(() => {
  const $ = (s, root = document) => root.querySelector(s);
  const view = $('#view'), dialog = $('#dialog'), body = $('#dialog-body');
  const canApprove = document.body.dataset.approve === '1';
  const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const num = (v, digits = 0) => Number(v).toLocaleString('en', { maximumFractionDigits: digits });
  const date = v => { if (!v) return '—'; const d = new Date(/T|^\d{4}-\d\d-\d\d$/.test(v) ? v : v.replace(' ', 'T') + 'Z'); return isNaN(d) ? esc(v) : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }); };
  const when = v => { if (!v) return 'never'; const d = new Date(/T/.test(v) ? v : v.replace(' ', 'T') + 'Z'); return d.toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); };
  const label = s => { const t = String(s || '').replace(/_/g, ' ').toLowerCase(); return esc(t.charAt(0).toUpperCase() + t.slice(1)); };
  const tone = { APPROVED: 'good', REJECTED: 'bad', PRE_ADMISSION: 'wait', paid: 'good', failed: 'bad', unknown: 'bad', awaiting: 'wait', processing: 'wait', REGISTERED: 'good', CANCELLED: 'bad', PENDING: 'wait' };
  const payLabel = { awaiting: 'Waiting for approval', unknown: 'Not confirmed', failed: 'Not paid' };
  const badge = s => `<span class="badge ${tone[s] || ''}">${payLabel[s] || label(s)}</span>`;
  const money = o => o.tuition === null ? '—' : Number(o.tuition) === 0 ? 'Free' : `${num(o.tuition)} ${esc(o.currency)}`;
  const empty = text => `<p class="empty">${text}</p>`;
  const fileUrl = f => `study-bridge-china.php?${new URLSearchParams({ file: f.url, name: f.name })}`;

  async function call(action, params = {}, post = false) {
    const url = new URL('study-bridge-china.php', location.href);
    url.searchParams.set('api', action);
    const options = { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } };
    if (post) {
      const form = params instanceof FormData ? params : new FormData();
      if (form !== params) Object.entries(params).forEach(([k, v]) => form.append(k, v));
      form.set('csrf_token', document.body.dataset.csrf);
      Object.assign(options, { method: 'POST', body: form });
    } else Object.entries(params).forEach(([k, v]) => v !== '' && v != null && url.searchParams.set(k, v));
    let json;
    try { json = await (await fetch(url, options)).json(); } catch { throw new Error('The MIS did not answer. Check your connection, or sign in again.'); }
    if (!json.ok) throw new Error(json.error || 'Something went wrong.');
    return json.data;
  }
  let toastTimer;
  function toast(text, bad = false) {
    const t = $('#toast'); t.textContent = text; t.className = bad ? 'bad' : ''; t.hidden = false;
    clearTimeout(toastTimer); toastTimer = setTimeout(() => { t.hidden = true; }, bad ? 9000 : 5000);
  }
  /** Run a button's work once, showing progress and any error. */
  async function busy(button, text, work) {
    const old = button.textContent; button.disabled = true; button.textContent = text;
    try { return await work(); } catch (e) { toast(e.message, true); } finally { button.disabled = false; button.textContent = old; }
  }
  let dialogRun = 0;
  function openDialog(title, html) {
    $('#dialog-title').textContent = title; body.innerHTML = html; body.onclick = body.onchange = null;
    if (!dialog.open) dialog.showModal();
    dialog.scrollTop = 0;
    return ++dialogRun;
  }
  $('#dialog-close').onclick = () => dialog.close();
  dialog.addEventListener('close', () => { dialogRun++; });
  const pages = d => d.pages > 1 ? `<div class="pages"><button class="btn plain small" data-page="${d.page - 1}" ${d.page < 2 ? 'disabled' : ''}>Previous</button><span>Page ${d.page} of ${d.pages}</span><button class="btn plain small" data-page="${d.page + 1}" ${d.page >= d.pages ? 'disabled' : ''}>Next</button></div>` : '';
  const options = (list, chosen = '', first = 'All') => `<option value="">${first}</option>` + list.map(v => `<option ${v === chosen ? 'selected' : ''}>${esc(v)}</option>`).join('');

  /* ---- Tabs ---- */
  const views = {};
  let tab = '', run = 0, overview = null;
  const live = id => id === run;
  async function show(name, args = {}) {
    tab = name; const id = ++run;
    document.querySelectorAll('[data-tab]').forEach(b => b.setAttribute('aria-selected', b.dataset.tab === name));
    view.setAttribute('aria-labelledby', 'tab-' + name);
    view.onclick = view.onchange = view.onsubmit = null;
    view.innerHTML = empty('Loading…');
    history.replaceState(null, '', '#' + name);
    try { await views[name](id, args); } catch (e) { if (live(id)) view.innerHTML = `<div class="note">${esc(e.message)}</div>`; }
  }
  document.querySelector('.tabs').onclick = e => { const b = e.target.closest('[data-tab]'); if (b) show(b.dataset.tab); };
  function count(name, n) { const c = $(`[data-tab=${name}] .count`); c.textContent = n; c.hidden = !n; }

  async function loadOverview() {
    const d = overview = await call('overview');
    const errors = Object.values(d.tracking?.errors || {});
    $('#banner').hidden = !errors.length;
    $('#banner').textContent = errors.length ? 'StudyBridge connection: ' + errors.join(' ') : '';
    $('#freshness').textContent = `Applications checked ${when(d.tracking?.at)}. Offers updated ${when(d.catalog.scholarship.at)}.`;
    count('payments', d.awaiting); count('alerts', d.alerts);
    return d;
  }
  const feeText = fees => fees.map(f => `${esc(f.label)}${f.amount !== null ? ` ${num(f.amount, 2)} CNY` : ''}`).join(', ');

  views.overview = async id => {
    const d = await loadOverview(); if (!live(id)) return;
    const tile = (name, value, hint = '') => `<div class="tile">${name}<b>${value}</b><small>${hint}</small></div>`;
    const cny = v => v === null ? '—' : num(v, 2) + ' CNY';
    const max = Math.max(1, ...Object.values(d.status)), total = Object.values(d.status).reduce((a, b) => a + b, 0);
    view.innerHTML = `<div class="tiles">
      ${tile('Students', num(d.students), `${d.sentStudents} sent in the last 24 h${d.queued ? ` · ${num(d.queued)} waiting to send` : ''}`)}
      ${tile('Applications', num(total), `${num(d.status.APPROVED)} approved`)}
      ${tile('Waiting for approval', num(d.awaiting), 'Nothing is charged before approval')}
      ${tile('Application Fee wallet', cny(d.wallet.appFee), 'Pays for applications')}
      ${tile('Other Fees wallet', cny(d.wallet.otherFee), 'Pays for everything else')}
      ${tile('Open scholarships', num(d.catalog.scholarship.count), `${num(d.catalog.program.count)} programs, ${num(d.catalog.university.count)} universities`)}
    </div>
    <div class="two">
      <section class="panel"><h2>Applications by stage</h2><div class="bars">${Object.entries(d.status).map(([s, n]) =>
        `<button class="bar" data-status="${esc(s)}" title="${label(s)}: ${n} of ${total}. Open the list"><span>${label(s)}</span><span><i style="width:${n ? n / max * 100 : 0}%"></i></span><b>${n}</b></button>`).join('')}</div></section>
      <section class="panel"><h2>Needs action</h2>${d.attention.length ? d.attention.map(a =>
        `<div class="item"><div><button class="link" data-app="${esc(a.id)}">${esc(a.student || 'Student')}</button><small>${esc(a.offer)}</small></div><div>${a.fees.length ? `<span class="badge wait">Fee due</span> ${feeText(a.fees)}` : '<span class="badge good">Admission documents ready</span>'}</div></div>`).join('') + (d.attentionTotal > d.attention.length ? `<p class="muted">And ${d.attentionTotal - d.attention.length} more in Applications.</p>` : '') : empty('No fees due and no new admission documents.')}</section>
    </div>
    ${d.alertsReady ? '' : `<div class="note">Automatic alerts are off. Give StudyBridge this address, then add the alert secret they return to the server settings:<br><b>${esc(new URL('study-bridge-webhook.php', location.href).href)}</b></div>`}`;
    view.onclick = e => {
      const s = e.target.closest('[data-status]'), a = e.target.closest('[data-app]');
      if (s) show('applications', { status: s.dataset.status }); else if (a) openApplication(a.dataset.app);
    };
  };

  /* ---- Offers ---- */
  views.offers = async (id, args) => {
    const state = { kind: 'scholarship', q: '', page: 1, ...args };
    view.innerHTML = `<div class="panel"><form class="filters" id="f"></form><div id="list"></div></div>`;
    const form = $('#f'), list = $('#list'); let filters = {}, seq = 0;
    const drawForm = () => {
      const uni = state.kind === 'university';
      const pick = (key, name) => filters[key]?.length ? `<label>${name}<select name="${key}">${options(filters[key], state[key])}</select></label>` : '';
      form.innerHTML = `<label>Show<select name="kind">${[['scholarship', 'Scholarships'], ['program', 'Programs'], ['university', 'Universities']].map(([v, t]) => `<option value="${v}" ${v === state.kind ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
        <label class="grow">Search<input type="search" name="q" value="${esc(state.q)}" placeholder="Program, city, field or code"></label>
        ${uni ? pick('city', 'City') : pick('degree', 'Degree') + pick('language', 'Language') + pick('field', 'Field') + pick('intake', 'Intake') + (state.kind === 'scholarship' ? pick('coverage_type', 'Scholarship type') : '') + `<label class="check"><input type="checkbox" name="free" value="1" ${state.free ? 'checked' : ''}> Free tuition</label>`}
        <button class="btn">Search</button>${uni ? '' : '<button type="button" class="btn plain" id="match">Find for a profile</button>'}`;
    };
    const load = async () => {
      const mine = ++seq; list.innerHTML = empty('Loading…');
      const d = await call('offers', state); if (!live(id) || mine !== seq) return;
      if (state.page === 1) { filters = d.filters; drawForm(); }
      list.innerHTML = d.rows.length ? `<p class="muted">${num(d.total)} found</p>${offerTable(d.rows, state.kind)}${pages(d)}`
        : empty(overview?.catalog[state.kind]?.at ? 'No offers match these filters.' : 'No offers saved yet. Use “Refresh from StudyBridge” to load them.');
    };
    const safe = () => load().catch(e => { if (live(id)) list.innerHTML = `<div class="note">${esc(e.message)}</div>`; });
    const read = () => { const kind = state.kind; Object.keys(state).forEach(k => delete state[k]); Object.assign(state, Object.fromEntries(new FormData(form)), { page: 1 }); if (state.kind !== kind) ['degree', 'language', 'field', 'intake', 'coverage_type', 'city', 'free'].forEach(k => delete state[k]); safe(); };
    view.onsubmit = e => { e.preventDefault(); read(); };
    view.onchange = e => { if (e.target.matches('select, [type=checkbox]')) read(); };
    view.onclick = e => {
      const p = e.target.closest('[data-page]'), o = e.target.closest('[data-offer]');
      if (p) { state.page = +p.dataset.page; safe(); } else if (o) openOffer(o.dataset.kind, o.dataset.offer); else if (e.target.id === 'match') openMatcher();
    };
    drawForm(); await load();
  };
  const offerTable = (rows, kind) => kind === 'university'
    ? `<div class="scroll"><table><thead><tr><th>University</th><th>City</th><th>Province</th></tr></thead><tbody>${rows.map(o => `<tr><td><button class="link" data-kind="university" data-offer="${esc(o.id)}">${esc(o.title)}</button></td><td>${esc(o.city)}</td><td>${esc(o.province)}</td></tr>`).join('')}</tbody></table></div>`
    : `<div class="scroll"><table><thead><tr><th>Program</th><th>Place</th><th>Level</th><th>Intake</th><th>Tuition</th><th>Deadline</th></tr></thead><tbody>${rows.map(o => `<tr><td><button class="link" data-kind="${kind}" data-offer="${esc(o.id)}">${esc(o.title)}</button>${+o.hot ? ' <span class="badge wait">Hot</span>' : ''}<small>${esc([o.code, o.field].filter(Boolean).join(' · '))}</small></td><td>${esc(o.university || 'University shown after payment')}<small>${esc([o.city, o.province].filter(Boolean).join(', '))}</small></td><td>${esc(o.degree)}<small>${esc(o.language)}</small></td><td>${esc(o.intake)}${o.coverage ? `<small>Type ${esc(o.coverage)}</small>` : ''}</td><td>${money(o)}${o.original !== null && +o.original !== +o.tuition ? `<small>Normally ${num(o.original)} ${esc(o.currency)}</small>` : ''}</td><td>${date(o.deadline)}</td></tr>`).join('')}</tbody></table></div>`;

  async function openOffer(kind, id, lang = 'en') {
    const mine = openDialog('Offer', empty('Loading…'));
    let d; try { d = await call('offer', { kind, id, lang }); } catch (e) { if (mine === dialogRun) body.innerHTML = `<div class="note">${esc(e.message)}</div>`; return; }
    if (mine !== dialogRun) return;
    const o = d.offer, det = o.details || {}, name = o.programName || o.name || 'Offer';
    $('#dialog-title').textContent = name;
    const prices = (det.prices || []).filter(p => !['applicationFee', 'serviceFee'].includes(p.key));
    const pairs = (det.facts?.length ? det.facts.map(f => [f.label, f.text]) : [['City', o.city], ['Province', o.province], ['Degree', o.degree], ['Duration', o.duration], ['Language', o.language], ['Intake', o.intake], ['Field', o.field], ['Minimum age', o.ageMin], ['Maximum age', o.ageMax], ['Requirement', o.scoreRequirement], ['Success rate', o.successRate]]).filter(p => p[1] != null && p[1] !== '');
    const names = list => (list || []).map(x => esc(typeof x === 'string' ? x : x.label || x.name)).join(', ');
    body.innerHTML = `${d.note ? `<div class="note">${esc(d.note)}</div>` : ''}
      <div class="row"><div>${esc(o.code || '')} ${det.deadline || o.applicationDeadline ? `Deadline ${date((det.deadline || o.applicationDeadline).slice(0, 10))}` : ''}</div><div class="row">
        <button class="btn plain small" id="lang">${lang === 'fr' ? 'English' : 'Français'}</button>${det.fullText ? '<button class="btn plain small" id="copy">Copy for student</button>' : ''}${kind !== 'university' ? '<button class="btn small" id="apply">Apply for a student</button>' : ''}</div></div>
      ${det.coverage ? `<p><b>${esc(det.coverage.title)}</b> ${esc(det.coverage.description)}</p>` : ''}
      <dl>${pairs.concat(prices.map(p => [p.label, p.text])).map(([k, v]) => `<dt>${esc(k)}</dt><dd>${esc(v)}</dd>`).join('')}</dl>
      ${Object.keys(d.agency).length ? `<div class="agency"><b>Agency cost. Do not show to students.</b><br>${d.agency.applicationFee ? `Application fee: ${esc(d.agency.applicationFee)}<br>` : ''}${d.agency.serviceFee ? `Service fee after approval: ${esc(d.agency.serviceFee)}` : ''}</div>` : ''}
      ${det.documents?.length ? `<h3>Documents</h3><p>${names(det.documents)}</p>` : ''}${det.universityForms?.length ? `<h3>University forms</h3><p>${names(det.universityForms)}</p>` : ''}
      ${o.description ? `<h3>Description</h3><div class="pre">${esc(o.description).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>')}</div>` : ''}<div id="apply-box"></div>`;
    body.onclick = async e => {
      if (e.target.id === 'lang') openOffer(kind, id, lang === 'fr' ? 'en' : 'fr');
      if (e.target.id === 'copy') { try { await navigator.clipboard.writeText(det.fullText); toast('Copied, without agency fees.'); } catch { toast('The browser blocked copying.', true); } }
      if (e.target.id === 'apply') {
        $('#apply-box').innerHTML = `<h3>Apply for a student</h3><div class="filters"><label class="grow">Student already on StudyBridge<input type="search" id="who" placeholder="Name, email or passport"></label><button class="btn" id="find">Find</button></div><div id="found"></div>`;
        $('#who').focus(); findStudents();
      }
      if (e.target.id === 'find') findStudents();
      const s = e.target.closest('[data-choose]');
      if (s) busy(s, 'Saving…', async () => { await call('request_apply', { kind, offerId: id, studentId: s.dataset.choose }, true); dialog.close(); toast('Sent for approval. Nothing is charged until it is approved.'); show('payments'); });
    };
    body.onkeydown = e => { if (e.key === 'Enter' && e.target.id === 'who') { e.preventDefault(); findStudents(); } };
    async function findStudents() {
      const box = $('#found');
      try { const r = await call('students', { q: $('#who').value }); box.innerHTML = r.rows.length ? r.rows.slice(0, 10).map(s => `<div class="item"><div><b>${esc(s.name)}</b><small>${esc([s.nationality, s.email].filter(Boolean).join(' · '))} · ${s.files} file(s) sent from MIS</small></div><button class="btn small" data-choose="${esc(s.id)}">Request approval</button></div>`).join('') : empty('No StudyBridge student found. Send the student first from the Students tab.'); } catch (x) { box.innerHTML = `<div class="note">${esc(x.message)}</div>`; }
    }
  }
  function openMatcher() {
    openDialog('Find scholarships for a profile', `<form id="m"><div class="grid"><label>Nationality<input name="country" required placeholder="Rwanda"></label><label>Level<select name="level">${['Bachelor', 'Master', 'Doctoral', 'Language'].map(v => `<option>${v}</option>`).join('')}</select></label><label>Field<input name="field"></label><label>Age<input name="age" type="number" min="10" max="80"></label><label>Grade system<select name="gradeSystem">${options(['20', '100', '4', '5', '10', 'letter'], '', 'Not given')}</select></label><label>Grade<input name="grade"></label><label>Study language<select name="language">${options(['English', 'Chinese'], '', 'Any')}</select></label><label class="check"><input type="checkbox" name="fullOnly" value="1"> Full scholarships only</label></div><p><button class="btn">Find</button></p></form><div id="matches"></div>`);
    $('#m').onsubmit = e => { e.preventDefault(); busy(e.submitter, 'Searching…', async () => {
      const r = await call('match', new FormData(e.target), true);
      $('#matches').innerHTML = r.rows.length ? r.rows.map(o => `<div class="item"><div><button class="link" data-offer="${esc(o.id)}">${esc(o.programName || o.title || o.name)}</button><small>${esc([o.degree, o.language, o.city, o.intake].filter(Boolean).join(' · '))}</small></div><span>${o.tuitionAfterScholarship === 0 ? 'Free tuition' : o.tuitionAfterScholarship != null ? num(o.tuitionAfterScholarship) + ' CNY' : ''}</span></div>`).join('') : empty('No scholarship matches this profile.');
    }); };
    body.onclick = e => { const o = e.target.closest('[data-offer]'); if (o) openOffer('scholarship', o.dataset.offer); };
  }

  /* ---- Students ---- */
  views.students = async id => {
    view.innerHTML = `<section class="panel"><h2>Send a student from MIS</h2><form class="filters" id="mis"><label class="grow">Search student applications<input type="search" name="q" required minlength="2" placeholder="Name, email, phone, passport or application number"></label><button class="btn">Search</button></form><div id="mis-list"></div></section>
      <section class="panel"><h2>Students on StudyBridge</h2><form class="filters" id="sb"><label class="grow">Search<input type="search" name="q" placeholder="Name, email, passport or nationality"></label><button class="btn plain">Search</button></form><div id="sb-list"></div></section>`;
    const load = async page => {
      const d = await call('students', { q: $('#sb').q.value, page }); if (!live(id)) return;
      $('#sb-list').innerHTML = d.rows.length ? `<div class="scroll"><table><thead><tr><th>Student</th><th>Nationality</th><th>Added</th><th>Files from MIS</th><th>Applications</th></tr></thead><tbody>${d.rows.map(s => `<tr><td><button class="link" data-remote="${esc(s.id)}">${esc(s.name)}</button><small>${esc(s.email)}${s.misId ? '' : ' (not linked to MIS)'}</small></td><td>${esc(s.nationality)}</td><td>${date(s.createdAt)}</td><td>${s.files}</td><td>${s.applications}</td></tr>`).join('')}</tbody></table></div>${pages(d)}` : empty('No students yet. Search above to send the first one.');
    };
    view.onsubmit = e => { e.preventDefault(); busy(e.submitter || e.target.querySelector('button'), 'Searching…', async () => {
      if (e.target.id === 'sb') return load(1);
      const d = await call('mis_search', { q: e.target.q.value });
      $('#mis-list').innerHTML = d.rows.length ? d.rows.map(s => `<div class="item"><div><b>${esc(s.name || s.email)}</b><small>${esc([s.email, s.reference, s.dob].filter(Boolean).join(' · '))}</small></div>${s.remoteId ? '<span class="badge good">On StudyBridge</span>' : s.queued ? `<span class="badge wait" title="${esc(s.queuedMessage || '')}">Waiting to send</span>` : ''}<button class="btn small ${s.remoteId ? 'plain' : ''}" data-mis="${s.id}">${s.remoteId ? 'Open' : 'Review and send'}</button></div>`).join('') : empty('No student application matches.');
    }); };
    view.onclick = e => {
      const m = e.target.closest('[data-mis]'), r = e.target.closest('[data-remote]'), p = e.target.closest('[data-page]');
      if (m) openStudent({ misId: m.dataset.mis }); else if (r) openStudent({ remoteId: r.dataset.remote }); else if (p) load(+p.dataset.page).catch(x => toast(x.message, true));
    };
    await load(1);
  };
  async function openStudent(key) {
    const mine = openDialog('Student', empty('Loading…'));
    let d; try { d = await call('student', key); } catch (e) { if (mine === dialogRun) body.innerHTML = `<div class="note">${esc(e.message)}</div>`; return; }
    if (mine !== dialogRun) return;
    const s = d.draft, field = (k, t, type = 'text', req = false) => `<label>${t}<input name="${k}" type="${type}" value="${esc(s[k])}" ${req ? 'required' : ''}></label>`;
    $('#dialog-title').textContent = s.fullName || 'Student';
    const sections = chosen => `<select data-section aria-label="StudyBridge section"><option value="">Choose section</option>${d.sections.map(x => `<option value="${esc(x.key)}" ${x.key === chosen ? 'selected' : ''}>${esc(x.label)}${x.required ? ' (required)' : ''}</option>`).join('')}</select>`;
    body.innerHTML = `${d.notes.map(n => `<div class="note">${esc(n)}</div>`).join('')}
      ${d.queued && d.misId ? `<div class="note">Waiting to send: ${esc(d.queued.message)} The details below are saved in the MIS and will be sent automatically when StudyBridge answers.</div>` : ''}
      ${d.misId ? `<form id="sf"><p class="muted">${d.remoteId ? 'This student is on StudyBridge. Saving updates their file there.' : 'Check these details against the passport before sending.'}</p><div class="grid">${field('fullName', 'Full name', 'text', true)}${field('nationality', 'Nationality (country)', 'text', true)}${field('dateOfBirth', 'Date of birth', 'date', true)}<label>Gender<select name="gender" required>${options(['Male', 'Female'], s.gender, 'Choose')}</select></label>${field('email', 'Email', 'email')}${field('phone', 'Phone')}${field('passportNo', 'Passport number')}${field('notes', 'Notes for StudyBridge')}</div><p><button class="btn">${d.remoteId ? 'Update on StudyBridge' : d.queued ? 'Send again' : 'Send to StudyBridge'}</button></p></form>` : `<dl>${Object.entries({ Nationality: s.nationality, 'Date of birth': s.dateOfBirth, Email: s.email, Phone: s.phone, Passport: s.passportNo }).filter(x => x[1]).map(([k, v]) => `<dt>${k}</dt><dd>${esc(v)}</dd>`).join('')}</dl>`}
      ${d.remoteId ? `${d.remoteDocs.length ? `<h3>Files on StudyBridge</h3>${d.remoteDocs.map((f, i) => `<div class="item"><div><a href="${esc(fileUrl(f))}">${esc(f.name)}</a><small>${label(f.category)}${f.status ? ' · ' + label(f.status) : ''}</small>${f.comment ? `<small><b>Correction asked:</b> ${esc(f.comment)}</small>` : ''}</div>${f.id ? `<button class="btn plain small" data-remove="${i}">Remove</button>` : ''}</div>`).join('')}` : ''}
      ${d.misId ? `<div class="row"><h3>Files in MIS</h3>${d.docs.length ? '<button class="btn small" id="send-all">Send all with a section</button>' : ''}</div>${d.docs.length ? d.docs.map((f, i) => `<div class="item" data-doc="${i}"><div><a href="${esc(f.url)}" target="_blank" rel="noopener">${esc(f.label)}</a><small>${esc(f.name)}</small></div>${sections(f.section)}<button class="btn plain small" data-send>Send</button></div>`).join('') : empty('This student has no files in MIS.')}` : ''}
      <h3>Upload another file</h3><div class="item"><input type="file" id="up" accept=".pdf,.jpg,.jpeg,.png,.webp" aria-label="File">${sections('')}<button class="btn plain small" id="up-send">Send</button></div><p class="muted">PDF, JPEG, PNG or WEBP, 5 MB at most. Larger photos are compressed.</p>
      <h3>Applications</h3>${d.applications.length ? d.applications.map(a => `<div class="item"><div><button class="link" data-app="${esc(a.id)}">${esc(a.offer || 'Application')}</button><small>${date(a.appliedAt)}</small></div>${badge(a.status)}</div>`).join('') : empty('No application yet. Open an offer and choose “Apply for a student”.')}` : ''}`;
    const form = $('#sf');
    if (form) form.onsubmit = e => { e.preventDefault(); busy(e.submitter, 'Sending…', async () => {
      const data = new FormData(form); data.set('misId', d.misId);
      const r = await call('send_student', data, true);
      toast(r.queued ? 'Saved as waiting to send. ' + r.message : r.created ? 'Student sent. You can now send the files.' : 'Student updated on StudyBridge.');
      if (tab === 'students') show('students'); openStudent({ misId: d.misId });
    }); };
    const sendDoc = async row => { const f = d.docs[row.dataset.doc]; const r = await call('send_document', { studentId: d.remoteId, section: $('[data-section]', row).value, docKey: f.key, docIndex: f.index }, true); $('[data-send]', row).outerHTML = `<span class="badge good">${r.result === 'already' ? 'Already sent' : 'Sent'}</span>`; };
    body.onclick = e => {
      const app = e.target.closest('[data-app]'), send = e.target.closest('[data-send]'), remove = e.target.closest('[data-remove]');
      if (app) return openApplication(app.dataset.app);
      if (send) return busy(send, 'Sending…', () => sendDoc(send.closest('[data-doc]')));
      if (remove) { const f = d.remoteDocs[remove.dataset.remove]; if (confirm(`Remove “${f.name}” from StudyBridge? The MIS copy stays.`)) busy(remove, 'Removing…', async () => { await call('remove_document', { studentId: d.remoteId, docId: f.id, url: f.url }, true); openStudent(key); }); return; }
      if (e.target.id === 'send-all') return busy(e.target, 'Sending…', async () => {
        const failed = [];
        for (const row of body.querySelectorAll('[data-doc]')) if ($('[data-send]', row) && $('[data-section]', row).value) { try { await sendDoc(row); } catch (x) { failed.push(d.docs[row.dataset.doc].label + ': ' + x.message); } }
        toast(failed.length ? failed.join(' ') : 'Files sent.', failed.length > 0);
      });
      if (e.target.id === 'up-send') { const file = $('#up').files[0]; if (!file) return toast('Choose a file first.', true); return busy(e.target, 'Sending…', async () => { const data = new FormData(); data.set('studentId', d.remoteId); data.set('section', $('[data-section]', e.target.parentNode).value); data.set('file', file); await call('send_document', data, true); toast('File sent.'); openStudent(key); }); }
    };
  }

  /* ---- Applications ---- */
  views.applications = async (id, args) => {
    const state = { q: '', status: '', page: 1, ...args };
    view.innerHTML = `<div class="panel"><form class="filters"><label class="grow">Search<input type="search" name="q" placeholder="Student or program"></label><label>Stage<select name="status"><option value="">All</option>${['SUBMITTED', 'IN_REVIEW', 'PRE_ADMISSION', 'APPROVED', 'REJECTED'].map(s => `<option value="${s}" ${s === state.status ? 'selected' : ''}>${label(s)}</option>`).join('')}</select></label><button class="btn">Search</button></form><div id="list"></div></div>`;
    let seq = 0;
    const load = async () => { const mine = ++seq; const d = await call('applications', state); if (!live(id) || mine !== seq) return;
      $('#list').innerHTML = d.rows.length ? `<div class="scroll"><table><thead><tr><th>Student</th><th>Program</th><th>Applied</th><th>Stage</th><th>To do</th></tr></thead><tbody>${d.rows.map(a => `<tr><td><button class="link" data-app="${esc(a.id)}">${esc(a.student || 'Student')}</button></td><td>${esc(a.offer)}</td><td>${date(a.appliedAt)}</td><td>${badge(a.status)}</td><td>${a.fees.length ? 'Pay: ' + feeText(a.fees) : a.documentsReady ? 'Download admission documents' : '—'}</td></tr>`).join('')}</tbody></table></div>${pages(d)}` : empty('No applications to show.'); };
    const safe = () => load().catch(e => toast(e.message, true));
    const read = () => { Object.assign(state, Object.fromEntries(new FormData($('form', view))), { page: 1 }); safe(); };
    view.onsubmit = e => { e.preventDefault(); read(); }; view.onchange = e => { if (e.target.matches('select')) read(); };
    view.onclick = e => { const a = e.target.closest('[data-app]'), p = e.target.closest('[data-page]'); if (a) openApplication(a.dataset.app); else if (p) { state.page = +p.dataset.page; safe(); } };
    await load();
  };
  async function openApplication(id) {
    const mine = openDialog('Application', empty('Loading…'));
    let d; try { d = await call('application', { id }); } catch (e) { if (mine === dialogRun) body.innerHTML = `<div class="note">${esc(e.message)}</div>`; return; }
    if (mine !== dialogRun) return;
    const a = d.application, files = d.files.concat(d.forms);
    $('#dialog-title').textContent = a.student || 'Application';
    body.innerHTML = `${d.note ? `<div class="note">${esc(d.note)}</div>` : ''}<dl><dt>Program</dt><dd>${esc(a.offer || '—')}</dd><dt>Stage</dt><dd>${badge(a.status)}</dd><dt>Applied</dt><dd>${date(a.appliedAt)}</dd>${d.remarks ? `<dt>Remark</dt><dd>${esc(d.remarks)}</dd>` : ''}</dl>
      <h3>Fees due</h3>${a.fees.length ? a.fees.map(f => `<div class="item"><div><b>${esc(f.label)}</b><small>${f.amount !== null ? num(f.amount, 2) + ' CNY' : 'Amount shown on StudyBridge'}</small></div><button class="btn small" data-fee="${esc(f.key)}">Request approval</button></div>`).join('') : empty('No fee is due now.')}
      <h3>Files</h3>${files.length ? files.map(f => `<div class="item"><div><a href="${esc(fileUrl(f))}">${esc(f.name)}</a><small>${label(f.category)}</small></div></div>`).join('') : empty(a.documentsReady ? 'StudyBridge says the documents are ready. Refresh in a moment.' : 'No admission documents yet.')}
      ${d.history.length ? `<h3>Alerts</h3>${d.history.map(h => `<div class="item"><div>${alertText(h.event, JSON.parse(h.payload).data || {})}</div><small>${when(h.at)}</small></div>`).join('')}` : ''}`;
    body.onclick = e => { const f = e.target.closest('[data-fee]'); if (f) busy(f, 'Saving…', async () => { await call('request_fee', { applicationId: id, fee: f.dataset.fee }, true); dialog.close(); toast('Sent for approval. Nothing is charged until it is approved.'); show('payments'); }); };
  }

  /* ---- Payments ---- */
  views.payments = async id => {
    const d = await call('payments'); if (!live(id)) return;
    const w = v => v === null ? '—' : num(v, 2) + ' CNY';
    view.innerHTML = `<section class="panel"><div class="row"><h2>Approvals and payments</h2><div>Application Fee wallet <b>${w(d.wallet.appFee)}</b> &nbsp; Other Fees wallet <b>${w(d.wallet.otherFee)}</b></div></div>
      <p class="muted">${canApprove ? 'Approving pays immediately from the StudyBridge wallet. There is no test mode.' : 'A superadmin, director or secretary approves each request before it is paid.'}</p>
      ${d.rows.length ? `<div class="scroll"><table><thead><tr><th>Student</th><th>Payment</th><th>Amount</th><th>Requested</th><th>Result</th><th></th></tr></thead><tbody>${d.rows.map((p, i) => `<tr><td>${esc(p.student)}</td><td>${esc(p.label)}<small>${esc(p.title)}</small></td><td>${esc(p.amount)}</td><td>${esc(p.requestedBy)}<small>${when(p.createdAt)}</small></td><td>${badge(p.status)}${p.message ? `<small>${esc(p.message)}</small>` : ''}${p.decidedBy ? `<small>${esc(p.decidedBy)}, ${when(p.decidedAt)}</small>` : ''}</td><td><div class="row start">${canApprove && ['awaiting', 'failed', 'unknown'].includes(p.status) ? `<button class="btn small" data-pay="${i}">${p.status === 'awaiting' ? 'Approve and pay' : 'Retry'}</button>` : ''}${['awaiting', 'failed'].includes(p.status) ? `<button class="btn plain small" data-cancel="${p.id}">Cancel</button>` : ''}</div></td></tr>`).join('')}</tbody></table></div>` : empty('No payment requests yet.')}</section>
      <section class="panel"><div class="row"><h2>Wallet movements</h2><button class="btn plain small" id="moves">Load from StudyBridge</button></div><div id="move-list"></div></section>`;
    view.onclick = e => {
      const pay = e.target.closest('[data-pay]'), cancel = e.target.closest('[data-cancel]');
      if (pay) { const p = d.rows[pay.dataset.pay]; if (confirm(`Pay now from the StudyBridge wallet?\n\n${p.label}: ${p.title}\nStudent: ${p.student}\n${p.amount}\n\nThis is a real payment.`)) busy(pay, 'Paying…', async () => { const r = await call('pay', { id: p.id }, true); toast(r.message, r.status !== 'paid'); }).then(() => { loadOverview().catch(() => {}); if (tab === 'payments') show('payments'); }); }
      if (cancel && confirm('Cancel this request? Nothing was paid.')) busy(cancel, 'Cancelling…', () => call('cancel', { id: cancel.dataset.cancel }, true)).then(() => { loadOverview().catch(() => {}); show('payments'); });
      if (e.target.id === 'moves') busy(e.target, 'Loading…', async () => { const r = await call('movements'); $('#move-list').innerHTML = r.rows.length ? `<div class="scroll"><table><thead><tr><th>Date</th><th>Wallet</th><th>Movement</th><th>Amount</th></tr></thead><tbody>${r.rows.map(m => `<tr><td>${when(m.createdAt || m.date)}</td><td>${label(m.wallet || m.walletType || '')}</td><td>${esc(m.description || m.note || m.reason || m.type)}</td><td>${m.amount != null ? num(m.amount, 2) + ' ' + esc(m.currency || 'CNY') : '—'}</td></tr>`).join('')}</tbody></table></div>` : empty('No movements.'); });
    };
  };

  /* ---- Alerts ---- */
  function alertText(event, x) {
    const offer = x.offer?.programName ? ` for ${esc(x.offer.programName)}` : '';
    switch (event) {
      case 'application.status_changed': return `Application${offer} is now <b>${label(x.status)}</b>`;
      case 'application.fee_due': return `Fee due${offer}: ${esc((Array.isArray(x.fees) ? x.fees.map(f => f.label || f.key || f.type || f) : Object.keys(x.fees || {})).join(', ').replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase())}`;
      case 'application.documents_issued': return `Admission documents are ready${offer}`;
      case 'student.documents_requested': return `Document to correct: <b>${esc(x.section)}</b>. ${esc(x.comment)}`;
      case 'csca.status_changed': return `CSCA registration: <b>${label(x.status)}</b>. ${esc(x.note)}`;
      case 'test': return 'Connection test from StudyBridge';
      default: return esc(event);
    }
  }
  views.alerts = async id => {
    const d = await call('alerts'); if (!live(id)) return;
    view.innerHTML = `<section class="panel"><div class="row"><h2>Alerts from StudyBridge</h2>${d.rows.some(a => !a.readAt) ? '<button class="btn plain small" id="read">Mark all as read</button>' : ''}</div>${d.rows.length ? d.rows.map(a => `<div class="item"><div>${a.readAt ? '' : '<span class="badge wait">New</span> '}${alertText(a.event, a.data)}<small>${esc(a.student || '')} ${when(a.at)}</small></div>${a.applicationId ? `<button class="btn plain small" data-app="${esc(a.applicationId)}">Open</button>` : ''}</div>`).join('') : empty('No alerts received yet.')}</section>`;
    view.onclick = e => { const a = e.target.closest('[data-app]'); if (a) openApplication(a.dataset.app); if (e.target.id === 'read') busy(e.target, 'Saving…', async () => { await call('alerts_read', {}, true); await loadOverview(); show('alerts'); }); };
  };

  /* ---- CSCA ---- */
  views.csca = async id => {
    const [d, s] = await Promise.all([call('csca'), call('students')]); if (!live(id)) return;
    const price = d.service.priceOne != null ? `One subject ${num(d.service.priceOne)} CNY, two or more ${num(d.service.priceTwoOrMore)} CNY.` : '';
    const subject = (v, t, langs) => `<label>${t}<select name="subjects[]"><option value="">No</option>${langs.map(l => `<option value="${v}|${l}">${l}</option>`).join('')}</select></label>`;
    view.innerHTML = `<section class="panel"><h2>Register a student</h2><p class="muted">${price}</p>${d.service.enabled === false || !d.sessions.length ? empty('Registration is closed now.') : `<form><div class="grid"><label>Student<select name="studentId" required><option value="">Choose</option>${s.rows.map(x => `<option value="${esc(x.id)}" data-email="${esc(x.email)}">${esc(x.name)}</option>`).join('')}</select></label><label>Exam date<select name="sessionId" required>${d.sessions.map(x => `<option value="${esc(x.id)}">${date(x.examDate)}</option>`).join('')}</select></label><label>Student’s own email<input type="email" name="email" required></label>${subject('CHINESE_HUMANITIES', 'Chinese (humanities)', ['Chinese'])}${subject('CHINESE_STEM', 'Chinese (STEM)', ['Chinese'])}${subject('MATH', 'Math', ['English', 'Chinese'])}${subject('PHYSICS', 'Physics', ['English', 'Chinese'])}${subject('CHEMISTRY', 'Chemistry', ['English', 'Chinese'])}</div><p><button class="btn">Request approval</button></p>${s.total > s.rows.length ? `<p class="muted">The list shows the ${s.rows.length} newest students.</p>` : ''}</form>`}</section>
      <section class="panel"><h2>Registrations</h2>${d.registrations.length ? d.registrations.map(r => `<div class="item"><div><b>${esc(r.student?.fullName || r.studentName || r.candidateEmail || 'Student')}</b><small>${esc((r.subjects || []).map?.(x => x.subject || x).join(', '))} ${r.note ? '· ' + esc(r.note) : ''}</small></div>${badge(r.status)}${r.confirmationUrl ? `<a href="${esc(fileUrl({ url: r.confirmationUrl, name: 'CSCA confirmation' }))}">Confirmation</a>` : ''}${canApprove && r.status === 'PENDING' ? `<button class="btn plain small" data-cancel="${esc(r.id)}">Cancel</button>` : ''}</div>`).join('') : empty('No registrations.')}</section>`;
    view.onchange = e => { if (e.target.name === 'studentId') $('[name=email]', view).value = e.target.selectedOptions[0].dataset.email || ''; };
    view.onsubmit = e => { e.preventDefault(); const data = new FormData(e.target), chosen = data.getAll('subjects[]').filter(Boolean); data.delete('subjects[]'); chosen.forEach(v => data.append('subjects[]', v)); busy(e.submitter, 'Saving…', async () => { await call('request_csca', data, true); toast('Sent for approval. Nothing is charged until it is approved.'); show('payments'); }); };
    view.onclick = e => { const c = e.target.closest('[data-cancel]'); if (c && confirm('Cancel this exam registration? The money returns to the StudyBridge wallet.')) busy(c, 'Cancelling…', async () => { await call('cancel_csca', { id: c.dataset.cancel }, true); show('csca'); }); };
  };

  views.news = async id => {
    const d = await call('news'); if (!live(id)) return;
    const text = v => esc(String(v || '').replace(/<[^>]*>/g, ' ').slice(0, 260));
    view.innerHTML = `<div class="two"><section class="panel"><h2>Upcoming events</h2>${d.events.length ? d.events.map(x => `<div class="item"><div><b>${esc(x.title || x.name)}</b><small>${date(x.startsAt || x.startDate || x.date || x.startAt)} ${esc(x.location || x.city || '')}</small></div></div>`).join('') : empty('No upcoming events.')}</section><section class="panel"><h2>News</h2>${d.news.length ? d.news.map(x => `<div class="item"><div><b>${esc(x.title)}</b><small>${date(x.publishedAt || x.createdAt)}</small>${text(x.excerpt || x.summary)}</div></div>`).join('') : empty('No news.')}</section></div>`;
  };

  /* ---- Refresh ---- */
  let refreshing = false;
  async function refresh(catalog) {
    if (refreshing) return; refreshing = true;
    const b = $('#refresh'); b.disabled = true; b.textContent = 'Updating…';
    try {
      const r = await call('sync_tracking', {}, true);
      if (r.queue?.sent > 0) toast(`${r.queue.sent} waiting student(s) sent to StudyBridge.`);
      if (catalog && !Object.keys(r.errors).length) for (const kind of ['scholarship', 'program', 'university']) {
        for (let page = 1, id = ''; ; page++) {
          const s = await call('sync_catalog', { kind, page, run: id }, true); id = s.run;
          b.textContent = `Updating ${kind === 'university' ? 'universities' : kind + 's'}: ${num(s.saved)}${s.total ? ' of ' + num(s.total) : ''}`;
          if (s.done) break;
          await new Promise(r => setTimeout(r, 600)); // stay under 120 calls per minute
        }
      }
    } catch (e) { toast(e.message, true); } finally { refreshing = false; b.disabled = false; b.textContent = 'Refresh from StudyBridge'; }
    await loadOverview().catch(e => toast(e.message, true));
    if (['overview', 'applications'].includes(tab) || (tab === 'offers' && catalog)) show(tab);
  }
  $('#refresh').onclick = () => refresh(true);

  (async () => {
    const start = location.hash.slice(1);
    await show(views[start] ? start : 'overview');
    if (!overview) await loadOverview().catch(() => {});
    const age = t => t ? (Date.now() - new Date(t)) / 60000 : Infinity;
    // Offers refresh twice a day, applications every ten minutes, while someone uses the page.
    if (overview && age(overview.tracking?.at) > 10) refresh(age(overview.catalog.scholarship.at) > 720 || age(overview.catalog.program.at) > 720 || age(overview.catalog.university.at) > 720);
  })();
})();

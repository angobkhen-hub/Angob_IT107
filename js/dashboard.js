/* MediQueue dashboard: slot booking + same-day queue. Uses php/dashboard.php, slots.php, book.php, cancel.php, logout.php */
(() => {
const AVG_MIN = 10, REFRESH_MS = 15000;
const labels = { booked: 'Booked', checked_in: 'Checked in', waiting: 'Waiting', in_progress: 'In progress', done: 'Done', cancelled: 'Cancelled', no_show: 'No-show' };
// Early warning only. The server runs the real check and is what blocks the booking.
const EMERGENCY = /chest\s*pain|difficulty\s*breathing|trouble\s*breathing|hard\s*to\s*breathe|can.?t\s*breathe|shortness\s*of\s*breath|heavy\s*bleeding|severe\s*bleeding|unconscious|passed\s*out|seizure|convulsion|stroke|overdose|poison|suicid|hirap\s*huminga|sakit\s*sa\s*dibdib|matinding\s*pagdurugo|dumudugo|nawalan\s*ng\s*malay|nahimatay/i;
const EMERGENCY_MSG = 'Your symptoms may be an emergency. Please do not wait for a booking. Call 911 or go to the nearest hospital now.';

const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fmtDate = d => new Date(d + 'T00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
const fmtTime = t => { const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`; };
const addDays = (ymd, n) => { const d = new Date(ymd + 'T00:00'); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };

// Uses the shared api() helper from common.js (adds the CSRF token); plain fetch only as a fallback.
const call = typeof api === 'function' ? api : async (url, body) => {
  const r = await fetch(url, { method: body ? 'POST' : 'GET', credentials: 'same-origin',
    headers: body ? { 'Content-Type': 'application/json' } : {}, body: body ? JSON.stringify(body) : undefined });
  const j = await r.json().catch(() => ({})); j.status = r.status; return j;
};

const st = { station: null, service: null, mode: 'slot', date: '', slot: '', blocked: false };
let drawn = false, lastKey = '', seen = false, slotReq = 0, busy = false, lastCounts = null;

function toast(m, ms = 2400){ const t = $('toast'); t.textContent = m; t.classList.add('show'); setTimeout(() => t.classList.remove('show'), ms); }
function hint(m, warn){ $('hint').textContent = m || ''; $('hint').classList.toggle('warn', !!warn); }

// Stations are now a dropdown instead of one card per station.
function drawStations(list){
  $('stations').innerHTML = `
    <select id="stSelect" aria-labelledby="stLbl">
      <option value="">Choose a health station</option>
      ${list.map(s => `<option value="${+s.id}" data-n="${esc(s.name)}">${esc(s.name)}</option>`).join('')}
    </select>
    <div class="st-info" id="stInfo" aria-live="polite"></div>`;
}

// Shows the waiting count under the dropdown for the chosen station.
function showInfo(){
  const info = $('stInfo'), sel = $('stSelect');
  if (!info || !sel) return;
  const opt = sel.selectedOptions[0];
  if (!opt || !opt.value || !lastCounts){ info.innerHTML = ''; return; }
  const n = +lastCounts[opt.dataset.n] || 0;
  const cls = n >= 5 ? 'full' : n >= 3 ? 'busy' : '';
  info.innerHTML = `<span>${n === 0 ? 'No one waiting' : n + ' waiting now'}</span><span class="meter"><i class="${cls}" style="width:${Math.min(Math.max(n * 16, 8), 100)}%"></i></span>`;
}

// Also puts the waiting count inside each option, e.g. "Barangay Buhang · No one waiting".
function updateCounts(counts){
  lastCounts = counts;
  document.querySelectorAll('#stSelect option').forEach(o => {
    if (!o.value) return;
    const n = counts ? (+counts[o.dataset.n] || 0) : null;
    o.textContent = o.dataset.n + (n === null ? '' : n === 0 ? ' · No one waiting' : ` · ${n} waiting`);
  });
  showInfo();
}

function buildPanel(services, today, maxDays){
  const p = document.createElement('div'); p.className = 'bk'; p.id = 'bk';
  p.innerHTML = `
    <div class="bk-mode" role="tablist" aria-label="How do you want to visit?">
      <button type="button" data-m="slot" class="on">Book a time slot</button>
      <button type="button" data-m="queue">Join today's queue</button>
    </div>
    <label class="bk-f">Service
      <select id="bkService"><option value="">Choose a service</option>${services.map(s => `<option value="${+s.id}">${esc(s.name)}</option>`).join('')}</select>
    </label>
    <label class="bk-f" id="bkDateWrap">Date
      <input type="date" id="bkDate" value="${today}" min="${today}" max="${addDays(today, maxDays)}">
    </label>
    <div id="bkSlots" class="bk-slots" role="radiogroup" aria-label="Available times"></div>
    <p id="bkNote" class="bk-note"></p>`;
  $('stations').after(p);
  st.date = today;

  p.querySelector('.bk-mode').addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return;
    st.mode = b.dataset.m;
    p.querySelectorAll('.bk-mode button').forEach(x => x.classList.toggle('on', x === b));
    $('bkDateWrap').style.display = st.mode === 'slot' ? '' : 'none';
    syncJoin(); refreshSlots();
  });
  $('bkService').addEventListener('change', e => { st.service = +e.target.value || null; refreshSlots(); });
  $('bkDate').addEventListener('change', e => { st.date = e.target.value; refreshSlots(); });
  $('bkSlots').addEventListener('click', e => {
    const b = e.target.closest('.slot'); if (!b || b.disabled) return;
    st.slot = b.dataset.t; hint('');
    document.querySelectorAll('.slot').forEach(x => x.setAttribute('aria-checked', x === b));
    document.querySelectorAll('.slot').forEach(x => x.classList.toggle('on', x === b));
  });
}

async function refreshSlots(){
  const box = $('bkSlots'), note = $('bkNote'); st.slot = '';
  if (st.mode === 'queue'){
    box.innerHTML = '';
    note.textContent = st.station && st.service ? "You'll join today's walk-in queue. Staff serve booked patients first at their time, then walk-ins." : 'Choose a station and a service.';
    return;
  }
  if (!st.station || !st.service || !st.date){ box.innerHTML = ''; note.textContent = 'Choose a station, service and date to see open times.'; return; }
  const req = ++slotReq;
  note.textContent = 'Checking open times...';
  const d = await call(`php/slots.php?station_id=${st.station}&service_id=${st.service}&date=${encodeURIComponent(st.date)}`);
  if (req !== slotReq) return;
  if (!d.success){ box.innerHTML = ''; note.textContent = d.error || 'Could not load times.'; return; }
  if (!d.open || !d.slots.length){ box.innerHTML = ''; note.textContent = d.reason || 'No times available.'; return; }
  const any = d.slots.some(s => s.status === 'open');
  note.textContent = any ? 'Pick a time. Please arrive up to 15 minutes early to check in.' : 'All times on this day are full or past. Try another date.';
  box.innerHTML = d.slots.map(s => `
    <button type="button" class="slot" role="radio" aria-checked="false" data-t="${esc(s.time)}" ${s.status !== 'open' ? 'disabled' : ''}>
      ${esc(s.label)}<small>${s.status === 'full' ? 'Full' : s.status === 'past' ? 'Closed' : (s.capacity - s.taken) + ' left'}</small>
    </button>`).join('');
}

function renderLive(a, ahead, fresh, today){
  const el = $('live');
  if (!a){
    el.className = 'live empty';
    el.innerHTML = "<small>Your place in line</small><div class=\"num\">--</div><div class=\"perf\"></div><div class=\"meta\"><span>No active visit yet. Book a time slot or join today's queue.</span></div>";
    return;
  }
  const booked = a.status === 'booked', serving = a.status === 'in_progress';
  const big = booked ? fmtTime(a.slot_time) : '#' + +a.queue_number;
  const top = booked ? 'Your appointment' : 'Your queue number';
  let right;
  if (booked) right = `<div><small>Date</small><strong>${esc(fmtDate(a.visit_date))}</strong><small>Check in 15 min before</small></div>`;
  else {
    const state = serving ? 'Your turn now' : ahead === 0 ? "You're next" : ahead;
    const eta = serving || !ahead ? '' : `<small>About ${ahead * AVG_MIN} min wait</small>`;
    right = `<div><small>People ahead</small><strong>${esc(state)}</strong>${eta}</div>`;
  }
  el.className = 'live' + (fresh ? ' fresh' : '');
  el.innerHTML = `<small>${top}</small><div class="num${booked ? ' time' : ''}">${esc(big)}</div><div class="perf"></div>
    <div class="meta"><div><small>${esc(a.service || 'Visit')}</small><strong>${esc(a.barangay)}</strong><small>Code ${esc(a.booking_code || '-')}</small></div>${right}</div>`;
}

function renderVisits(list){
  $('visits').innerHTML = list.length ? list.map(v => `
    <article class="tk ${v.status === 'cancelled' || v.status === 'no_show' ? 'off' : ''}">
      <div class="stub">${v.slot_time ? esc(fmtTime(v.slot_time)) : '#' + +v.queue_number}</div>
      <div class="body">
        <div class="row"><span class="where">${esc(v.barangay)}</span><span class="pill ${esc(v.status)}">${esc(labels[v.status] || v.status)}</span></div>
        <div class="why">${esc(v.service ? v.service + ': ' : '')}${esc(v.reason)}</div>
        <div class="meta-line">${esc(v.booking_code || '')}</div>
        <div class="row"><span class="date">${esc(fmtDate(v.visit_date))}</span>
          ${v.can_cancel ? `<button class="cancel" data-id="${+v.id}">Cancel visit</button>` : ''}</div>
      </div>
    </article>`).join('') : '<div class="empty-msg">No visits yet. Pick a station and book your first visit.</div>';
}

function syncJoin(){
  $('join').disabled = busy || st.blocked;
  if (!$('join').children.length) $('join').textContent = st.mode === 'slot' ? 'Book this slot' : "Join today's queue";
}

// bg = true for the automatic refresh. The server then does NOT count the
// request as user activity, so the 15-minute idle timeout can really expire.
async function load(fresh, bg){
  const d = await call('php/dashboard.php' + (bg ? '?bg=1' : ''));
  if (d.status === 401) return location.replace('login.html');
  if (!d.success) return;

  const name = d.fullName || 'there';
  $('fullName').textContent = name;
  $('firstName').textContent = name.trim().split(' ')[0] || 'there';
  $('avatar').textContent = name.trim()[0] || '?';

  if (!drawn){ drawStations(d.stations || []); buildPanel(d.services || [], d.today, d.maxDays || 14); drawn = true; refreshSlots(); }
  updateCounts(d.counts);

  st.blocked = !!d.blockedUntil;
  if (st.blocked) hint('Booking is paused until ' + fmtDate(d.blockedUntil) + ' because of missed appointments. You can still walk in to the station.');

  const a = d.active, ahead = d.ahead;
  renderLive(a, ahead, fresh, d.today);
  renderVisits(d.visits || []);
  syncJoin();

  const live = a && a.visit_date === d.today;
  const key = !live ? '' : a.status === 'in_progress' ? 'serving' : (ahead === 0 && a.status !== 'booked') ? 'next' : 'wait';
  if (seen && key !== lastKey && key === 'next') toast("You're next. Please head to the station.", 5000);
  if (seen && key !== lastKey && key === 'serving') toast("It's your turn. Please go to the station.", 5000);
  lastKey = key; seen = true;
}

// Station chosen from the dropdown
$('stations').addEventListener('change', e => {
  if (e.target.id !== 'stSelect') return;
  st.station = +e.target.value || null; hint('');
  showInfo();
  refreshSlots();
});

['Fever and cough', 'Prenatal check-up', 'Vaccination', 'Blood pressure check'].forEach(t => {
  const c = document.createElement('button'); c.type = 'button'; c.className = 'chip'; c.textContent = t;
  c.onclick = () => { $('reason').value = t; hint(''); document.querySelectorAll('.chip').forEach(x => x.classList.toggle('on', x === c)); };
  $('chips').appendChild(c);
});
$('reason').addEventListener('input', () => {
  document.querySelectorAll('.chip').forEach(x => x.classList.remove('on'));
  if (EMERGENCY.test($('reason').value)) hint(EMERGENCY_MSG, true);
  else if ($('hint').classList.contains('warn')) hint('');
});

$('join').addEventListener('click', async () => {
  const reason = $('reason').value.trim();
  if (!st.station) return hint('Choose a health station first.');
  if (!st.service) return hint('Choose a service.');
  if (st.mode === 'slot' && !st.slot) return hint('Pick a time slot.');
  if (!reason) return hint('Tell us why you are coming, or tap a quick option.');
  if (EMERGENCY.test(reason)) return hint(EMERGENCY_MSG, true);
  busy = true; syncJoin();
  try {
    const d = await call('php/book.php', { mode: st.mode, station_id: st.station, service_id: st.service, date: st.date, slot_time: st.slot, reason });
    if (d.success){
      $('reason').value = ''; hint('');
      document.querySelectorAll('.chip').forEach(x => x.classList.remove('on'));
      toast(d.message || 'Booked', 6000);
      await load(true);
    } else {
      const e = d.errors || {};
      hint(d.message || e.general || e.barangay || e.reason || 'Could not complete the booking. Try again.', d.emergency);
    }
    refreshSlots();   // a slot may have just filled up
  } catch {
    hint('Could not complete the booking. Check your connection and try again.');
  }
  busy = false; syncJoin();
});

$('visits').addEventListener('click', async e => {
  const b = e.target.closest('.cancel'); if (!b) return;
  if (!confirm('Cancel this visit and give up your place?')) return;
  const d = await call('php/cancel.php', { id: +b.dataset.id });
  toast(d.message || (d.success ? 'Visit cancelled' : 'Could not cancel.'), 3500);
  load(); refreshSlots();
});

$('logout').addEventListener('click', async () => { await call('php/logout.php', {}); location.href = 'login.html'; });

load();
// Auto-refresh is a background request (bg = true): it must not reset the idle timer.
setInterval(() => { if (!document.hidden) load(false, true); }, REFRESH_MS);
})();
//haha
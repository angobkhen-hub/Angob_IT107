const SEED = { userMin: 6, userMax: 20, passMin: 8, passMax: 64, nameMax: 50 };
const $ = id => document.getElementById(id);
const BLOOD = ['', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', "Don't know"];
// Security-question bank (handout section 5). Same numbers and wording as php/questions.php.
const QUESTIONS = [
  [1, 'What was the name of your first pet?'],
  [2, 'Who was your best friend in elementary school?'],
  [3, 'Who was your favorite teacher in high school?'],
  [4, "What is your mother's maiden first name?"],
  [5, 'What street did you live on in Grade 1?'],
  [6, 'What was the first song you learned by heart?'],
  [7, 'What was the name of your elementary school?'],
  [8, 'What dish did you cook for the first time?'],
];
const Q_OPTS = [['', 'Select a question…'], ...QUESTIONS];
const SECTIONS = [
  { title: 'Personal information', sub: 'Use your name exactly as it appears on your ID.', cols: 2, fields: [
    ['firstName', 'First Name', 'text', 1],
    ['middleName', 'Middle Name', 'text', 0],
    ['familyName', 'Family Name', 'text', 1],
    ['nameExt', 'Name Extension', 'select', 0, '', ['None', 'Jr.', 'Sr.', 'Other']],
    ['nameExtOther', 'Extension (if Other)', 'text', 0, 'e.g. III'],
  ]},
  { title: 'ID and birth details', sub: 'We use this to verify your identity.', cols: 2, fields: [
    ['idNumber', 'ID Number', 'text', 1, 'xxxx-xxxx'],
    ['dob', 'Birthdate', 'date', 1],
    ['age', 'Age', 'text', 2],
  ]},
  { title: 'Home address', sub: 'We use this to match you with your barangay health station.', cols: 2, fields: [
    ['purok', 'Purok / Street', 'text', 1],
    ['barangay', 'Barangay', 'text', 1],
    ['city', 'Municipality / City', 'text', 1],
    ['province', 'Province', 'text', 1],
    ['country', 'Country', 'text', 1],
    ['zip', 'ZIP Code', 'text', 1],
  ]},
  { title: 'Account', cols: 1, fields: [
    ['email', 'Email', 'text', 1, 'juan@email.com'],
    ['username', 'Username', 'text', 1],
    ['regPassword', 'Password', 'password', 1],
    ['confirmPassword', 'Re-enter Password', 'password', 1],
  ]},
  { title: 'Security Questions', sub: 'Pick three different questions and answer each one. You will use them if you forget your password.', cols: 1, fields: [
    ['q1', 'Question 1', 'select', 1, '', Q_OPTS],
    ['a1', 'Answer to question 1', 'text', 1],
    ['q2', 'Question 2', 'select', 1, '', Q_OPTS],
    ['a2', 'Answer to question 2', 'text', 1],
    ['q3', 'Question 3', 'select', 1, '', Q_OPTS],
    ['a3', 'Answer to question 3', 'text', 1],
  ]},
  { title: 'Health Information', cols: 2, fields: [
    ['philhealth', 'PhilHealth Number', 'text', 1, 'xx-xxxxxxxxx-x'],
    ['bloodType', 'Blood Type', 'select', 1, '', BLOOD],
    ['emergency', 'Emergency Contact Number', 'text', 1, '09xxxxxxxxx'],
    ['allergies', 'Known Allergies', 'text', 0, 'Letters, commas and spaces only'],
  ]},
];

function fieldHTML([id, label, type, req, ph, opts]) {
  const mark = req === 1 ? '<span class="req">*</span>' : req === 0 ? '<span class="opt">optional</span>' : '';
  let input = type === 'select'
    ? `<select id="${id}" name="${id}">${opts.map(o => Array.isArray(o) ? `<option value="${o[0]}">${esc(o[1])}</option>` : `<option value="${o}">${o || 'Select…'}</option>`).join('')}</select>`
    : `<input type="${type}" id="${id}" name="${id}" placeholder="${ph || ''}" autocomplete="off" ${id === 'age' ? 'readonly' : ''}>`;
  if (type === 'password') input = `<div class="password-box">${input}<button type="button" class="toggle-pw" aria-controls="${id}">Show</button></div>`;
  // Password field: strength text plus a live checklist of the rules (uppercase, number, special character).
  const extra = id === 'regPassword' ? '<p class="hint" id="strength"></p><ul class="pw-rules" id="pwRules"><li data-r="len">' + SEED.passMin + ' or more characters</li><li data-r="up">An uppercase letter</li><li data-r="num">A number</li><li data-r="sp">A special character, such as - or _</li></ul>' : '';
  return `<div class="field" id="w-${id}" ${id === 'nameExtOther' ? 'hidden' : ''}><label for="${id}">${label} ${mark}</label>${input}<p class="field-error" id="e-${id}"></p>${extra}</div>`;
}

// FIX: $('fields') can be null if the HTML container is missing or the script
// runs before the DOM. Guard it instead of throwing on line 54.
const fieldsEl = $('fields');
if (fieldsEl) {
  fieldsEl.innerHTML = SECTIONS.map((s, i) => `
  <fieldset class="form-section${s.title === 'Health Information' ? ' form-section--health' : ''}" style="--cols:${s.cols}">
    <legend class="form-section__legend"><span class="form-section__n">${i + 1}</span>${s.title}</legend>
    ${s.sub ? `<span class="form-section__sub">${s.sub}</span>` : ''}
    <div class="form-section__grid">${s.fields.map(fieldHTML).join('')}</div>
  </fieldset>`).join('');
}

// Names: letters, with single spaces, hyphens or apostrophes between words.
// Removed: all-caps, three-identical-letters and Title Case checks.
// Extra spaces are cleaned up automatically (see CLEAN below), not reported as errors.
const nameErr = (v, l, req, min = 2) => {
  if (!v) return req ? `${l} is required.` : '';
  if (!/^[A-Za-z]+(?:[ '-][A-Za-z]+)*$/.test(v)) return `${l} may contain letters, spaces, hyphens and apostrophes only.`;
  if (v.length < min) return `${l} must be at least ${min} character${min > 1 ? 's' : ''}.`;
  if (v.length > SEED.nameMax) return `${l} must be at most ${SEED.nameMax} characters.`;
  return '';
};
// Barangay, city, province, country. Removed: Title Case check.
const textErr = (v, l, min, max) => {
  if (!v) return `${l} is required.`;
  if (!/^[A-Za-z][A-Za-z .'-]*$/.test(v)) return `${l} may contain letters, spaces, periods, hyphens and apostrophes only.`;
  return v.length < min || v.length > max ? `${l} must be ${min} to ${max} characters.` : '';
};
const ageOf = v => {
  const d = new Date(v + 'T00:00'), n = new Date();
  let a = n.getFullYear() - d.getFullYear();
  if (n.getMonth() < d.getMonth() || (n.getMonth() === d.getMonth() && n.getDate() < d.getDate())) a--;
  return a;
};
const strength = p => {
  const c = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter(r => r.test(p)).length;
  return c === 4 && p.length >= 12 ? 'Strong' : c >= 3 ? 'Medium' : 'Weak';
};
// Security answers: letters, numbers and single spaces, 2 to 50 characters.
const ansErr = v => !v ? 'This answer is required.'
  : /^[A-Za-z0-9]+( [A-Za-z0-9]+)*$/.test(v) && v.length >= 2 && v.length <= 50 ? '' : 'Answer must be 2 to 50 letters, numbers and spaces, with no double spaces.';
// The three questions must be different.
const qErr = id => {
  const v = $(id).value;
  if (!v) return 'Please choose a question.';
  return ['q1', 'q2', 'q3'].some(o => o !== id && $(o).value === v) ? 'Each question must be different.' : '';
};
let userTaken = false;

const rules = {
  idNumber: v => /^\d{4}-\d{4}$/.test(v) ? '' : 'ID Number must follow the format xxxx-xxxx.',
  firstName: v => nameErr(v, 'First Name', true),
  middleName: v => nameErr(v, 'Middle Name', false, 1),   // optional: empty is fine
  familyName: v => nameErr(v, 'Family Name', true),
  nameExtOther: v => $('nameExt').value !== 'Other' || /^(I{1,3}|IV|VI{0,3}|IX|X)$/.test(v) ? '' : 'Name Extension must be a Roman numeral such as I, II, III, IV, IX or X.',
  dob: v => !v ? 'Please enter your birthdate.' : new Date(v + 'T00:00') > new Date() ? 'Birthdate cannot be in the future.'
    : ageOf(v) < 18 ? 'You must be at least 18 years old to register.' : '',
  purok: v => /^[A-Za-z][A-Za-z0-9 ,.'\-]*$/.test(v) && v.length >= 2 && v.length <= 50 ? '' : 'Purok / Street must be 2 to 50 letters, numbers, spaces, commas, periods, hyphens or apostrophes.',
  barangay: v => textErr(v, 'Barangay', 2, 50),
  city: v => textErr(v, 'Municipality / City', 2, 50),
  province: v => textErr(v, 'Province', 2, 50),
  country: v => textErr(v, 'Country', 2, 50),
  zip: v => /^\d{4}$/.test(v) ? '' : 'ZIP Code must be exactly 4 digits.',
  email: v => v.length <= 100 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v) ? '' : 'Please enter a valid email address.',
  username: v => !/^[A-Za-z][A-Za-z0-9]*$/.test(v) ? 'Username must start with a letter and contain letters and digits only.'
    : v.length < SEED.userMin || v.length > SEED.userMax ? `Username must be ${SEED.userMin} to ${SEED.userMax} characters.`
    : userTaken ? 'This username is already taken.' : '',
  regPassword: v => v.length < SEED.passMin ? `Password must be at least ${SEED.passMin} characters.`
    : v.length > SEED.passMax ? 'Password must be at most 64 characters.'
    : !/[A-Z]/.test(v) ? 'Password must include an uppercase letter.'
    : !/\d/.test(v) ? 'Password must include a number.'
    : !/[^A-Za-z0-9\s]/.test(v) ? 'Password must include a special character, such as - or _.' : '',
  confirmPassword: v => v === $('regPassword').value ? '' : 'Passwords do not match.',
  q1: () => qErr('q1'), q2: () => qErr('q2'), q3: () => qErr('q3'),
  a1: ansErr, a2: ansErr, a3: ansErr,
  philhealth: v => /^\d{2}-\d{9}-\d$/.test(v) ? '' : 'PhilHealth Number must follow the format xx-xxxxxxxxx-x.',
  bloodType: v => BLOOD.slice(1).includes(v) ? '' : 'Please select a valid blood type.',
  emergency: v => /^09\d{9}$/.test(v) ? '' : 'Contact number must be 11 digits and start with 09.',
  allergies: v => /^[A-Za-z, ]*$/.test(v) && v.length <= 100 ? '' : 'Allergies may contain letters, commas and spaces only (up to 100 characters).',
};
const setErr = (id, msg, ok) => {
  const el = $('e-' + id); if (el) { el.textContent = msg || ''; el.classList.toggle('ok', !!ok); }
  $(id)?.classList.toggle('bad', !!msg && !ok);
};
// These fields are trimmed and have repeated spaces collapsed automatically before they are checked.
const CLEAN = ['firstName', 'middleName', 'familyName', 'purok', 'a1', 'a2', 'a3', 'barangay', 'city', 'province', 'country'];
function validate(id) {
  if (id === 'consent') { const m = $('consent').checked ? '' : 'You must agree to the Privacy Notice to register.'; setErr(id, m); return m; }
  if (!rules[id] || (id === 'nameExtOther' && $('nameExt').value !== 'Other')) return '';
  if (CLEAN.includes(id)) $(id).value = $(id).value.trim().replace(/\s+/g, ' ');
  const m = rules[id]($(id).value); setErr(id, m); return m;
}
SECTIONS.forEach(s => s.fields.forEach(([id]) => { if (rules[id]) $(id).addEventListener('blur', () => validate(id)); }));

// Progress bar: lights up each section header once every field in it is filled.
const PROGRESS_STEPS = SECTIONS.map(s => s.title);
const REQUIRED = SECTIONS.flatMap(s => s.fields.filter(f => f[3] === 1).map(f => f[0]));
function updateProgress() {
  let done = 0, filledReq = 0;
  SECTIONS.forEach((s, i) => {
    const filled = s.fields.every(([id, , , req]) => {
      const el = $(id); if (!el) return true;
      if (el.closest('.field')?.hidden) return true;   // skip hidden fields
      if (req !== 1 && !el.value) return true;         // optional and left empty: does not block the section
      if (!rules[id]) return !!el.value;             // no validation rule: just needs a value
      return !!el.value && !rules[id](el.value);
    });
    const sec = $('fields')?.children[i];
    if (sec) sec.classList.toggle('done', filled);
    if (filled) done++;
    s.fields.forEach(f => {
      if (f[3] === 1) {
        const el = $(f[0]); if (el && !el.closest('.field')?.hidden && el.value && (!rules[f[0]] || !rules[f[0]](el.value))) filledReq++;
      }
    });
  });
  const pct = Math.round((done / SECTIONS.length) * 100);
  const bar = $('progressBar'); if (bar) bar.style.width = pct + '%';
  const steps = $('progressSteps');
  if (steps) steps.innerHTML = PROGRESS_STEPS.map((t, i) =>
    `<span class="${i < done ? 'done' : ''}">${i + 1}</span>`).join('');
  const t = $('progressText'); if (t) t.textContent = `${filledReq} of ${REQUIRED.length} required fields done`;
}
$('fields')?.addEventListener('input', updateProgress);
$('fields')?.addEventListener('change', updateProgress);
$('fields')?.addEventListener('blur', updateProgress, true);
if ($('fields')) updateProgress();

// ---- Step-by-step wizard: one section at a time with Back / Next ----
const formEl = $('registerForm');
const stepEls = fieldsEl ? [...fieldsEl.querySelectorAll(':scope > .form-section')] : [];
let currentStep = 0;

// Everything after #fields (privacy consent, CAPTCHA, submit button) belongs to the last step.
const tailEls = [];
(() => {
  let n = fieldsEl;
  while (n && n !== formEl) {
    for (let s = n.nextElementSibling; s; s = s.nextElementSibling) tailEls.push(s);
    n = n.parentElement;
  }
})();

const wizardStyle = document.createElement('style');
wizardStyle.textContent = `
  .step-hidden { display: none !important; }
  .step-nav { display: flex; justify-content: space-between; gap: 12px; margin-top: 24px; }
  .step-nav button { padding: 12px 28px; border-radius: 12px; border: 1.5px solid #1565c0;
    font: inherit; font-weight: 600; cursor: pointer; background: #fff; color: #1565c0; }
  .step-nav .step-next { background: #1565c0; color: #fff; margin-left: auto; }
  .step-nav button:hover { filter: brightness(.95); }`;
document.head.appendChild(wizardStyle);

stepEls.forEach((el, i) => {
  const nav = document.createElement('div');
  nav.className = 'step-nav';
  nav.innerHTML = (i > 0 ? '<button type="button" class="step-back">Back</button>' : '')
    + (i < stepEls.length - 1 ? '<button type="button" class="step-next">Next</button>' : '');
  el.appendChild(nav);
});

function showStep(i) {
  currentStep = Math.max(0, Math.min(i, stepEls.length - 1));
  stepEls.forEach((el, idx) => el.classList.toggle('step-hidden', idx !== currentStep));
  const isLast = currentStep === stepEls.length - 1;
  tailEls.forEach(el => el.classList.toggle('step-hidden', !isLast));
  formEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function validateStep(i) {
  let first = null;
  SECTIONS[i].fields.forEach(([id]) => { if (validate(id) && !first) first = id; });
  if (first) { $(first).focus(); return false; }
  return true;
}

fieldsEl?.addEventListener('click', e => {
  if (e.target.closest('.step-next') && validateStep(currentStep)) showStep(currentStep + 1);
  if (e.target.closest('.step-back')) showStep(currentStep - 1);
});

// Pressing Enter moves to the next section instead of submitting early.
fieldsEl?.addEventListener('keydown', e => {
  if (e.key === 'Enter' && currentStep < stepEls.length - 1 && e.target.tagName !== 'BUTTON') {
    e.preventDefault();
    if (validateStep(currentStep)) showStep(currentStep + 1);
  }
});

if (stepEls.length) showStep(0);

// Keep the three question dropdowns different: a question already picked is greyed out in the others.
function syncQuestions() {
  const ids = ['q1', 'q2', 'q3'];
  ids.forEach(id => {
    const taken = ids.filter(o => o !== id).map(o => $(o).value).filter(Boolean);
    [...$(id).options].forEach(opt => { opt.disabled = !!opt.value && taken.includes(opt.value); });
  });
}
$('fields')?.addEventListener('change', e => {
  if (!['q1', 'q2', 'q3'].includes(e.target.id)) return;
  syncQuestions();
  ['q1', 'q2', 'q3'].filter(id => $(id).value).forEach(validate);
});

$('nameExt')?.addEventListener('change', () => { $('w-nameExtOther').hidden = $('nameExt').value !== 'Other'; });
$('dob')?.addEventListener('input', () => { if ($('dob') && $('age')) $('age').value = $('dob').value ? Math.max(0, ageOf($('dob').value)) : ''; });
$('dob').max = new Date().toISOString().split('T')[0];
// Strength text and the live checklist (8+ characters, uppercase, number, special character).
$('regPassword').addEventListener('input', e => {
  const v = e.target.value, s = strength(v);
  $('strength').textContent = v ? 'Strength: ' + s : '';
  const ok = { len: v.length >= SEED.passMin, up: /[A-Z]/.test(v), num: /\d/.test(v), sp: /[^A-Za-z0-9\s]/.test(v) };
  document.querySelectorAll('#pwRules li').forEach(li => li.classList.toggle('ok', !!ok[li.dataset.r]));
});
$('fields').addEventListener('click', e => {
  const b = e.target.closest('.toggle-pw'); if (!b) return;
  const i = $(b.getAttribute('aria-controls')), s = i.type === 'password';
  i.type = s ? 'text' : 'password'; b.textContent = s ? 'Hide' : 'Show';
});

let timer;
$('username').addEventListener('input', () => {
  clearTimeout(timer); userTaken = false;
  const v = $('username').value;
  if (rules.username(v)) return setErr('username', '');
  timer = setTimeout(async () => {
    const d = await api('php/check_username.php?u=' + encodeURIComponent(v));
    userTaken = d.available === false;
    userTaken ? setErr('username', 'This username is already taken.') : setErr('username', 'Username is available.', true);
  }, 400);
});

$('registerForm').addEventListener('submit', async e => {
  e.preventDefault();
  let first = null;
  [...SECTIONS.flatMap(s => s.fields.map(f => f[0])), 'consent'].forEach(id => { if (validate(id) && !first) first = id; });
  if (first) {
    // Jump back to the section that has the error (consent and CAPTCHA live on the last step).
    const el = $(first);
    const si = stepEls.findIndex(s => s.contains(el));
    showStep(si >= 0 ? si : stepEls.length - 1);
    return el.focus();
  }
  // CAPTCHA: checked on the server (section 7 RULE).
  const cap = await api('php/captcha_check.php', { captcha: $('captchaInput').value });
  if (!cap.success) { $('e-captcha').textContent = cap.error; return; }
  const body = Object.fromEntries(new FormData($('registerForm')));
  body.consent = $('consent').checked;
  body.captcha = $('captchaInput').value;
  const d = await api('php/register.php', body);
  const errs = d.errors || {};
  $('error').textContent = errs.general || d.error || ''; $('error').hidden = !($('error').textContent);
  Object.keys(errs).filter(k => k !== 'general').forEach(k => setErr(k, errs[k]));
  if (d.success) return showVerify(d.verify_id, $('email').value, d.mail !== false);
});

// Refresh CAPTCHA image.
const refreshCaptcha = $('refreshCaptcha');
if (refreshCaptcha) {
  refreshCaptcha.addEventListener('click', () => {
    $('captchaImg').src = 'php/captcha.php?r=' + Date.now();
    $('e-captcha').textContent = '';
  });
}

// ---- Email verification step (shown after a successful registration) ----
function showVerify(verifyId, email, mailSent) {
  let vid = verifyId;
  $('registerForm').hidden = true;
  document.querySelectorAll('.top, .progress').forEach(el => { el.hidden = true; });
  const box = document.createElement('div');
  box.id = 'verifyBox';
  box.innerHTML = `
    <h2>Verify your email</h2>
    <p class="vsub">We sent a 6-digit code to ${esc(email)}. It expires in 5 minutes.</p>
    <p id="vOk" role="status" hidden></p>
    <form id="verifyForm" novalidate>
      <div class="field">
        <label for="vCode">Verification code</label>
        <input id="vCode" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="123456">
        <p class="field-error" id="e-vCode"></p>
      </div>
      <button type="submit" class="submit">Verify account</button>
    </form>
    <p class="vresend"><button type="button" id="vResend" disabled>Resend code</button><span id="vTimer"></span></p>`;
  $('registerForm').after(box);
  window.scrollTo({ top: 0, behavior: 'smooth' });
  $('vCode').focus();
  if (!mailSent) $('e-vCode').textContent = 'We could not send the email. Wait a minute, then press Resend code.';

  let left = 0, tick = null;
  const cooldown = secs => {
    left = secs;
    $('vResend').disabled = true;
    $('vTimer').textContent = 'Resend in ' + left + 's';
    clearInterval(tick);
    tick = setInterval(() => {
      left--;
      if (left <= 0) { clearInterval(tick); $('vResend').disabled = false; $('vTimer').textContent = ''; return; }
      $('vTimer').textContent = 'Resend in ' + left + 's';
    }, 1000);
  };
  cooldown(60);

  $('verifyForm').addEventListener('submit', async e => {
    e.preventDefault();
    const code = $('vCode').value.trim();
    if (!/^\d{6}$/.test(code)) { $('e-vCode').textContent = 'Enter the 6-digit code.'; return; }
    $('e-vCode').textContent = '';
    const r = await api('php/verify.php', { verify_id: vid, code });
    if (r.success) {
      $('verifyForm').hidden = true;
      $('vResend').hidden = true; $('vTimer').hidden = true;
      $('vOk').textContent = 'Your account is verified. Taking you to log in…';
      $('vOk').hidden = false;
      setTimeout(() => location.href = 'login.html', 2000);
    } else {
      $('e-vCode').textContent = r.error || 'Could not verify the code.';
    }
  });

  $('vResend').addEventListener('click', async () => {
    $('vResend').disabled = true;
    const r = await api('php/resend_otp.php', { verify_id: vid, purpose: 'register' });
    if (r.success) {
      vid = r.verify_id || vid;
      $('e-vCode').textContent = '';
      $('vOk').textContent = 'A new code was sent.'; $('vOk').hidden = false;
      cooldown(60);
    } else {
      $('e-vCode').textContent = r.error || 'Could not resend the code.';
      $('vResend').disabled = false;
    }
  });
}
//hama
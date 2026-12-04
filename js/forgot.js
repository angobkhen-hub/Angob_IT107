const $ = id => document.getElementById(id);
const showError = msg => { const el = $('error'); el.textContent = msg || ''; el.hidden = !msg; };
// Same cleanup as registration: collapse extra spaces and ignore capital letters.
const normAnswer = s => s.trim().replace(/\s+/g, ' ').toLowerCase();

function newCaptcha() {
  if ($('captchaImg')) $('captchaImg').src = 'php/captcha.php?r=' + Date.now();
  if ($('captchaInput')) $('captchaInput').value = '';
  if ($('e-captcha')) $('e-captcha').textContent = '';
}
const refreshCaptcha = $('refreshCaptcha');
if (refreshCaptcha) refreshCaptcha.addEventListener('click', newCaptcha);

// Live lock countdown (step 2). The server decides the lock; this only shows the time left.
let lockTimer = null;
function startLock(total) {
  clearInterval(lockTimer);
  const btn = $('s2Btn');
  let left = Math.max(1, +total || 1);
  btn.disabled = true;
  const paint = () => {
    $('e-ans').textContent = 'Too many wrong answers. Try again in ' + left + ' second' + (left === 1 ? '' : 's') + '.';
    btn.textContent = 'Locked: ' + left + 's';
  };
  paint();
  lockTimer = setInterval(() => {
    left--;
    if (left <= 0) {
      clearInterval(lockTimer);
      btn.disabled = false;
      btn.textContent = 'Verify answer';
      $('e-ans').textContent = 'You can try again now.';
      return;
    }
    paint();
  }, 1000);
}

// Step 1: username + CAPTCHA (checked on the server in the same request) -> the user's questions
$('step1Form').addEventListener('submit', async e => {
  e.preventDefault();
  showError('');
  const d = await api('php/forgot_step1.php', { username: $('username').value.trim(), captcha: $('captchaInput').value });
  if (d.success && d.questions && d.questions.length) {
    // esc(): question text is inserted as HTML, so it is escaped first.
    $('qSelect').innerHTML = d.questions.map(q => `<option value="${+q.no}">${esc(q.text)}</option>`).join('');
    $('step1Form').hidden = true;
    $('step2Form').hidden = false;
    $('ans1').focus();
  } else {
    showError(d.error || 'Something went wrong. Please try again.');
    newCaptcha();   // the captcha is single-use
  }
});

// Step 2: one answer -> the reset code is emailed
$('step2Form').addEventListener('submit', async e => {
  e.preventDefault();
  const a1 = normAnswer($('ans1').value), a2 = normAnswer($('ans2').value);
  if (a1 !== a2) { $('e-ans').textContent = 'Answers do not match.'; return; }
  $('e-ans').textContent = '';
  const d = await api('php/forgot_step2.php', { qno: $('qSelect').value, answer: a1 });
  if (d.success) {
    clearInterval(lockTimer);
    $('step2Form').hidden = true;
    $('step3Form').hidden = false;
    $('resetOtp').focus();
  } else if (d.locked && d.seconds) {
    startLock(d.seconds);
  } else {
    $('e-ans').textContent = d.error || 'Something went wrong. Please try again.';
  }
});

// Step 3: the emailed code (the server remembers which code it sent) -> change-password page
$('step3Form').addEventListener('submit', async e => {
  e.preventDefault();
  const code = $('resetOtp').value.trim();
  if (!/^\d{6}$/.test(code)) { $('e-otp').textContent = 'Enter the 6-digit code.'; return; }
  $('e-otp').textContent = '';
  const d = await api('php/forgot_step3.php', { code });
  if (d.success) {
    location.href = 'change_password.html?token=' + encodeURIComponent(d.token);
  } else {
    $('e-otp').textContent = d.error || 'Something went wrong. Please try again.';
  }
});
//kakak
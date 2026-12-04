const $ = id => document.getElementById(id);
const showError = msg => { const el = $('error'); el.textContent = msg || ''; el.hidden = !msg; };
const showOk = msg => { const el = $('ok'); if (el) { el.textContent = msg || ''; el.hidden = !msg; } };

api('php/session.php').then(d => { if (d.loggedIn) location.replace(d.role === 'admin' ? 'admin.html' : 'dashboard.html'); });

// ---- CAPTCHA ----
function refreshCaptcha() {
  const img = $('captchaImg'), inp = $('captchaInput'), err = $('e-captcha');
  if (img) img.src = 'php/captcha.php?r=' + Date.now();
  if (inp) inp.value = '';
  if (err) err.textContent = '';
}
const refreshBtn = $('refreshCaptcha');
if (refreshBtn) refreshBtn.addEventListener('click', () => { refreshCaptcha(); $('captchaInput').focus(); });

// ---- Step 1: email + password ----
let verifyId = null;
let lockTimer = null;
let otpMode = 'login';   // 'login' = log-in code, 'register' = finishing email verification

const loginForm = $('loginForm');

function showOtpStep(message) {
  loginForm.hidden = true;
  $('otpStep').hidden = false;
  $('otpSub').textContent = message;
  $('otpCode').value = '';
  $('e-otpCode').textContent = '';
  $('otpCode').focus();
  startResendCooldown(60);
}

if (loginForm) {
  loginForm.addEventListener('submit', async e => {
    e.preventDefault();
    showError(''); showOk('');
    const btn = $('loginBtn');
    btn.disabled = true;
    const d = await api('php/login.php', { email: $('email').value, password: $('password').value, captcha: $('captchaInput').value });
    btn.disabled = false;
    refreshCaptcha(); // CAPTCHA is single-use, so get a new one after every attempt

    if (d.success && d.step === 'otp') {
      otpMode = 'login';
      verifyId = d.verify_id;
      showOtpStep('We sent a 6-digit code to ' + $('email').value + '.');
      return;
    }
    // Correct password but the email was never verified: the server sent a registration code.
    if (d.needsVerify && d.verify_id) {
      otpMode = 'register';
      verifyId = d.verify_id;
      showOtpStep('Your account is not verified yet. Enter the 6-digit code we sent to ' + $('email').value + '.');
      return;
    }
    if (d.showForgot || d.locked) showForgotLink(); // lockout means 3 failures, so it applies too
    if (d.needsVerify) { showError(d.error); return; }
    if (d.locked) return startLockCountdown(d.seconds);
    showError(d.error || 'Something went wrong. Please try again.');
  });
}

function showForgotLink() {
  const sw = document.querySelector('.switch');
  if (sw && !sw.querySelector('.forgot-link')) {
    const a = document.createElement('a');
    a.href = 'forgot.html'; a.className = 'forgot-link'; a.textContent = 'Forgot Password? Reset Here';
    sw.append(document.createTextNode(' · '), a);
  }
}

function startLockCountdown(total) {
  showError('Too many failed attempts. Try again in ' + total + 's.');
  $('loginBtn').disabled = true;
  const link = document.querySelector('.switch a');
  if (link) link.style.pointerEvents = 'none';
  clearInterval(lockTimer);
  let left = total;
  lockTimer = setInterval(() => {
    left--;
    if (left <= 0) { clearInterval(lockTimer); showError(''); $('loginBtn').disabled = false; if (link) link.style.pointerEvents = ''; return; }
    showError('Too many failed attempts. Try again in ' + left + 's.');
  }, 1000);
}

// ---- Step 2: OTP (log-in code, or the code that verifies a new account) ----
const otpForm = $('otpForm');
if (otpForm) {
  otpForm.addEventListener('submit', async e => {
    e.preventDefault();
    const code = $('otpCode').value.trim();
    if (!/^\d{6}$/.test(code)) { $('e-otpCode').textContent = 'Enter the 6-digit code.'; return; }
    $('e-otpCode').textContent = '';
    const url = otpMode === 'register' ? 'php/verify.php' : 'php/verify_login.php';
    const d = await api(url, { verify_id: verifyId, code });
    if (d.success && otpMode === 'register') {
      // Email is verified. Back to the log-in form so the user can sign in normally.
      otpMode = 'login';
      clearInterval(resendTimer);
      $('otpStep').hidden = true;
      loginForm.hidden = false;
      showOk('Your email is verified. Please log in.');
      refreshCaptcha();
      $('captchaInput').focus();
    } else if (d.success) {
      location.href = d.role === 'admin' ? 'admin.html' : 'dashboard.html';
    } else {
      $('e-otpCode').textContent = d.error || 'Something went wrong. Please try again.';
    }
  });
}

// ---- Resend ----
let resendLeft = 0, resendTimer = null;
function startResendCooldown(secs) {
  resendLeft = secs;
  $('resendBtn').disabled = true;
  const txt = () => 'Resend in ' + resendLeft + 's';
  $('resendTimer').textContent = txt();
  clearInterval(resendTimer);
  resendTimer = setInterval(() => {
    resendLeft--;
    if (resendLeft <= 0) { clearInterval(resendTimer); $('resendBtn').disabled = false; $('resendTimer').textContent = ''; return; }
    $('resendTimer').textContent = txt();
  }, 1000);
}

const resendBtn = $('resendBtn');
if (resendBtn) {
  resendBtn.addEventListener('click', async () => {
    resendBtn.disabled = true;
    const d = await api('php/resend_otp.php', { verify_id: verifyId, purpose: otpMode });
    if (d.success) { verifyId = d.verify_id; showOk('A new code was sent.'); startResendCooldown(60); }
    else { showOk(''); $('e-otpCode').textContent = d.error || 'Could not resend.'; resendBtn.disabled = false; }
  });
}
//haha
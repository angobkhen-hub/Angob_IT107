<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lockout.php';
require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/captcha_check.php';

$in = input();
$captcha = (string) ($in['captcha'] ?? '');
$cap = checkCaptcha($captcha);
if (!$cap[0]) jsonOut(['success' => false, 'error' => $cap[1]]);
$email = strtolower(trim($in['email'] ?? ''));
$pw = (string) ($in['password'] ?? '');
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

// IP blocking applies before anything else (protection 5).
if (ipBlocked($ip)) {
    jsonOut(['success' => false, 'error' => 'Too many failed attempts from your network. Try again in a few minutes.'], 429);
}

// Account lockout check (section 8.3). The countdown lives on the server.
$lock = lockState($email);
if ($lock['locked']) {
    jsonOut(['success' => false, 'locked' => true, 'error' => 'locked', 'seconds' => $lock['seconds'], 'tier' => $lock['tier']], 423);
}

$stmt = getDb()->prepare('SELECT id, full_name, password_hash, verified FROM users WHERE email = ? LIMIT 1');
$stmt->execute([$email]);
$user = $stmt->fetch();

// Do the same hashing work whether or not the account exists, so the
// response time doesn't reveal which emails are registered.
if ($user) {
    $passwordOk = password_verify($pw, $user['password_hash']);
} else {
    password_hash($pw, PASSWORD_ARGON2ID); // dummy work, result is thrown away
    $passwordOk = false;
}

// Same message whether the username exists or not (protection 4).
if (!$passwordOk) {
    $tier = recordFailure($email ?: 'unknown', $ip);
    $failures = recentFailures($email ?: 'unknown');
    $extra = ['success' => false, 'error' => 'Invalid email or password.', 'failures' => $failures,
              'showForgot' => $failures >= FAILED_BEFORE_FORGOT];
    logEvent('LOGIN_FAILED', $email);
    if ($tier > 0) {
        $extra['locked'] = true;
        $extra['seconds'] = match ($tier) { 1 => LOCKOUT_TIER_1, 2 => LOCKOUT_TIER_2, default => LOCKOUT_TIER_3 };
        $extra['error'] = 'Too many failed attempts. Please wait before trying again.';
        logEvent('LOCKOUT_TIER_' . $tier, $email);
        // Only email real account owners, so the form can't be used to send mail to any address.
        if ($user) sendFailedAlert($email, $failures);
    }
    jsonOut($extra, 401);
}

if ((int) $user['verified'] !== 1) {
    // The password was right but the email was never verified: send a fresh REGISTRATION code
    // so the user can finish verifying from this page (auth.js shows the code box).
    clearFailures($email);
    $_SESSION['pending_register_user'] = $user['id'];   // lets verify.php / resend_otp.php accept this browser

    $c = getDb()->prepare('SELECT COUNT(*) AS n, MIN(TIMESTAMPDIFF(SECOND, created_at, NOW())) AS since, MAX(id) AS last_id
                           FROM otps WHERE user_id = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $c->execute([$user['id'], 'register']);
    $st = $c->fetch();

    if ($st['since'] !== null && (int) $st['since'] < OTP_RESEND_COOLDOWN) {
        // A code went out a moment ago: reuse it instead of emailing another one.
        jsonOut(['success' => false, 'needsVerify' => true, 'verify_id' => (int) $st['last_id'],
                 'error' => 'Your account is not verified yet. Enter the code we just sent to your email.'], 403);
    }
    if ((int) $st['n'] >= OTP_RESEND_LIMIT + 1) {
        jsonOut(['success' => false, 'error' => 'Too many codes were requested. Please try again later.'], 429);
    }

    $otp = createOtp($user['id'], 'register');
    if (!sendOtp($email, 'register', 'Verify your account', $otp['code'])) {
        logEvent('OTP_SEND_FAILED', $email, $user['id'], 'register (from log-in)');
        jsonOut(['success' => false, 'error' => 'We could not send the code. Please try again.'], 500);
    }
    logEvent('OTP_SENT', $email, $user['id'], 'register (from log-in)');
    jsonOut(['success' => false, 'needsVerify' => true, 'verify_id' => $otp['id'],
             'error' => 'Your account is not verified yet. We sent a new code to your email.'], 403);
}

// Password is correct: clear the failure counter, send the log-in OTP.
// No session exists until the OTP is verified (section 8.1).
clearFailures($email);

// Upgrade old hashes (bcrypt) to Argon2id now that we have the plain password.
if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
    getDb()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($pw, PASSWORD_ARGON2ID), $user['id']]);
}

// (The admin OTP bypass was removed on purpose: every account must pass the OTP step.)

$otp = createOtp($user['id'], 'login');
// Pending-login marker is set before sending, and cleared by verify_login.php.
$_SESSION['pending_login_user'] = $user['id'];
$_SESSION['pending_login_email'] = $email;

$sent = sendOtp($email, 'login', 'Your log-in code', $otp['code']);
if (!$sent) {
    logEvent('OTP_SEND_FAILED', $email, $user['id'], 'login');
    jsonOut(['success' => false, 'error' => 'We could not send the code. Please try again.'], 500);
}
logEvent('OTP_SENT', $email, $user['id'], 'login');
jsonOut(['success' => true, 'step' => 'otp', 'verify_id' => $otp['id']]);
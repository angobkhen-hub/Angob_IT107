<?php
// Password recovery, step 3: the emailed code -> permission to set a new password.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp.php';

$in = input();
$code = (string) ($in['code'] ?? '');

// The code id comes from the SERVER session (set in step 2), never from the browser.
$userId = $_SESSION['reset_user_id'] ?? null;
$otpId = (int) ($_SESSION['reset_otp_id'] ?? 0);
if (!$userId || $otpId <= 0) {
    jsonOut(['success' => false, 'error' => 'Session expired. Please start again.'], 401);
}

// It must be a password-reset code that belongs to this user.
$o = getDb()->prepare('SELECT user_id FROM otps WHERE id = ? AND purpose = ? LIMIT 1');
$o->execute([$otpId, 'reset']);
$owner = $o->fetchColumn();
if ($owner === false || (string) $owner !== (string) $userId) {
    jsonOut(['success' => false, 'error' => 'Invalid or expired code. Please start again.']);
}

$res = verifyOtp($otpId, $code);
if (!$res['ok']) jsonOut(['success' => false, 'error' => $res['msg']]);

// Authorized: new session id, then a one-time token for the change-password page.
session_regenerate_id(true);
$token = bin2hex(random_bytes(32));
$_SESSION['change_pw_token'] = $token;
$_SESSION['change_pw_user'] = $userId;
unset($_SESSION['reset_user_id'], $_SESSION['reset_otp_id'], $_SESSION['reset_ident']);
logEvent('RESET_OTP_VERIFIED', null, (string) $userId);
jsonOut(['success' => true, 'token' => $token]);//kakka
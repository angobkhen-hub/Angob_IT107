<?php
// Finishes registration: checks the 6-digit code and marks the account verified.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(['success' => false, 'error' => 'method'], 405);
}
$in = input();
$id = (int) ($in['verify_id'] ?? 0);
$code = (string) ($in['code'] ?? '');
if ($id <= 0 || $code === '') {
    jsonOut(['success' => false, 'error' => 'missing']);
}

// Only the browser that just registered may verify, so nobody can guess other
// people's code ids and burn their codes. register.php sets this marker.
$pending = $_SESSION['pending_register_user'] ?? null;
if (!$pending) {
    jsonOut(['success' => false, 'error' => 'Session expired. Please start again.'], 401);
}

// The code must be a REGISTRATION code and must belong to that user
// (a log-in or password-reset code can never be used here).
$o = getDb()->prepare('SELECT user_id FROM otps WHERE id = ? AND purpose = ? LIMIT 1');
$o->execute([$id, 'register']);
$owner = $o->fetchColumn();
if ($owner === false || (string) $owner !== (string) $pending) {
    jsonOut(['success' => false, 'error' => 'Invalid or expired code. Request a new one.']);
}

$res = verifyOtp($id, $code);
if (!$res['ok']) {
    jsonOut(['success' => false, 'error' => $res['msg']]);
}

getDb()->prepare('UPDATE users SET verified = 1 WHERE id = ?')->execute([$pending]);
unset($_SESSION['pending_register_user']);
logEvent('ACCOUNT_VERIFIED', null, (string) $pending);
jsonOut(['success' => true]);
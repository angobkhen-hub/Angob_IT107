<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp.php';

$in = input();
$id = (int) ($in['verify_id'] ?? $in['id'] ?? 0);
$code = (string) ($in['code'] ?? '');

if ($id <= 0 || $code === '') {
    jsonOut(['success' => false, 'error' => 'missing']);
}

// A pending log-in must exist before any code is checked, so a code is never
// used up by a request that couldn't have finished the log-in anyway.
$userId = $_SESSION['pending_login_user'] ?? null;
if (!$userId) {
    jsonOut(['success' => false, 'error' => 'Session expired. Please log in again.'], 401);
}

// The code must belong to the user who passed the password step.
$o = getDb()->prepare('SELECT user_id FROM otps WHERE id = ? AND purpose = ? LIMIT 1');
$o->execute([$id, 'login']);
$owner = $o->fetchColumn();
if ($owner === false || (string) $owner !== (string) $userId) {
    jsonOut(['success' => false, 'error' => 'Invalid or expired code. Request a new one.']);
}

$res = verifyOtp($id, $code);
if (!$res['ok']) {
    jsonOut(['success' => false, 'error' => $res['msg']]);
}

$s = getDb()->prepare('SELECT id, full_name, role FROM users WHERE id = ? LIMIT 1');
$s->execute([$userId]);
$user = $s->fetch();
if (!$user) {
    unset($_SESSION['pending_login_user'], $_SESSION['pending_login_email']);
    jsonOut(['success' => false, 'error' => 'Session expired. Please log in again.'], 401);
}

// Create the session only now (section 8.1). Regenerate the ID to defeat fixation.
session_regenerate_id(true);
$_SESSION['user_id'] = $user['id'];
$_SESSION['full_name'] = $user['full_name'];
$_SESSION['role'] = $user['role'];
$_SESSION['login_at'] = time();
unset($_SESSION['pending_login_user'], $_SESSION['pending_login_email']);
logEvent('LOGIN_SUCCESS', $user['full_name'], $user['id']);
jsonOut(['success' => true, 'role' => $user['role']]);
<?php
// Sends a fresh code for a log-in or a registration in progress.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/email.php';

$in = input();
$id = (int) ($in['verify_id'] ?? 0);
$purpose = (string) ($in['purpose'] ?? '');
if ($id <= 0 || !in_array($purpose, ['login', 'register'], true)) {
    jsonOut(['success' => false, 'error' => 'missing']);
}

$db = getDb();
$s = $db->prepare('SELECT user_id FROM otps WHERE id = ? AND purpose = ? LIMIT 1');
$s->execute([$id, $purpose]);
$row = $s->fetch();
if (!$row || !$row['user_id']) jsonOut(['success' => false, 'error' => 'No active code to resend.']);
$userId = (string) $row['user_id'];

// Only the browser that started this log-in / registration may ask for another code.
// (Without this, anyone could trigger emails to other people or cancel their codes.)
$pending = $purpose === 'login' ? ($_SESSION['pending_login_user'] ?? null) : ($_SESSION['pending_register_user'] ?? null);
if (!$pending || (string) $pending !== $userId) {
    jsonOut(['success' => false, 'error' => 'Session expired. Please start again.'], 401);
}

$u = $db->prepare('SELECT email, verified FROM users WHERE id = ? LIMIT 1');
$u->execute([$userId]);
$user = $u->fetch();
if (!$user) jsonOut(['success' => false, 'error' => 'No active code to resend.']);
if ($purpose === 'register' && (int) $user['verified'] === 1) {
    jsonOut(['success' => false, 'error' => 'This account is already verified. Please log in.']);
}

// 60-second cooldown + at most 3 resends in 15 minutes (the first send plus 3 resends = 4 codes).
$c = $db->prepare('SELECT COUNT(*) AS n, MIN(TIMESTAMPDIFF(SECOND, created_at, NOW())) AS since
                   FROM otps WHERE user_id = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
$c->execute([$userId, $purpose]);
$stat = $c->fetch();
if ((int) $stat['n'] >= OTP_RESEND_LIMIT + 1) {
    jsonOut(['success' => false, 'error' => 'You have reached the resend limit. Try again later.'], 429);
}
if ($stat['since'] !== null && (int) $stat['since'] < OTP_RESEND_COOLDOWN) {
    $wait = OTP_RESEND_COOLDOWN - (int) $stat['since'];
    jsonOut(['success' => false, 'error' => "Please wait $wait seconds before requesting another code."], 429);
}

$new = createOtp($userId, $purpose);
$sent = sendOtp($user['email'], $purpose,
    $purpose === 'register' ? 'Verify your account' : 'Your log-in code', $new['code']);
if (!$sent) {
    logEvent('OTP_SEND_FAILED', null, $userId, $purpose . ' resend');
    jsonOut(['success' => false, 'error' => 'We could not send the code. Please try again.'], 500);
}
logEvent('OTP_SENT', null, $userId, $purpose . ' resend');
jsonOut(['success' => true, 'verify_id' => $new['id']]);
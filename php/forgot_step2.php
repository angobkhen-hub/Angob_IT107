<?php
// Password recovery, step 2: one security answer -> send the reset code by email.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/lockout.php';
require_once __DIR__ . '/email.php';

$in = input();
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$qno = (int) ($in['qno'] ?? 0);
// Same cleanup as at registration: collapse extra spaces and ignore capital letters.
$ans = strtolower(trim(preg_replace('/\s+/', ' ', (string) ($in['answer'] ?? ''))));
$userId = $_SESSION['reset_user_id'] ?? null;     // null for a made-up username
$ident = $_SESSION['reset_ident'] ?? null;

if (!$ident) jsonOut(['success' => false, 'error' => 'Session expired. Please start again.'], 401);

if (ipBlocked($ip)) {
    jsonOut(['success' => false, 'error' => 'Too many failed attempts from your network. Try again in a few minutes.'], 429);
}

// Wrong answers lock this recovery for 15 / 30 / 60 seconds, the same tiers as log-in.
$lock = lockState($ident);
if ($lock['locked']) {
    jsonOut(['success' => false, 'locked' => true, 'seconds' => $lock['seconds'],
             'error' => 'Too many wrong answers. Try again in ' . $lock['seconds'] . ' seconds.'], 423);
}

$ok = false;
if ($userId) {
    $s = getDb()->prepare('SELECT answer_hash FROM security_answers WHERE user_id = ? AND q_no = ?');
    $s->execute([$userId, $qno]);
    $row = $s->fetch();
    $ok = $row && password_verify($ans, $row['answer_hash']);
} else {
    password_hash($ans, PASSWORD_ARGON2ID);   // dummy work so a made-up username takes as long as a real one
}

if (!$ok) {
    $tier = recordFailure($ident, $ip);
    logEvent('RESET_ANSWER_FAILED', null, $userId ? (string) $userId : null, 'q' . $qno);
    if ($tier > 0) {
        $secs = match ($tier) { 1 => LOCKOUT_TIER_1, 2 => LOCKOUT_TIER_2, default => LOCKOUT_TIER_3 };
        jsonOut(['success' => false, 'locked' => true, 'seconds' => $secs,
                 'error' => 'Too many wrong answers. Try again in ' . $secs . ' seconds.'], 423);
    }
    jsonOut(['success' => false, 'error' => 'Incorrect answer.'], 401);
}

clearFailures($ident);

// Correct answer: send the reset code.
$otp = createOtp((string) $userId, 'reset');
$es = getDb()->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
$es->execute([$userId]);
$to = $es->fetchColumn();
if (!$to || !sendOtp($to, 'reset', 'Password reset code', $otp['code'])) {
    logEvent('OTP_SEND_FAILED', null, (string) $userId, 'reset');
    jsonOut(['success' => false, 'error' => 'We could not send the code. Please try again.'], 500);
}
$_SESSION['reset_otp_id'] = (int) $otp['id'];
logEvent('OTP_SENT', null, (string) $userId, 'reset');
jsonOut(['success' => true]);//lallaa
<?php
// Password recovery, step 1: username + CAPTCHA -> the user's security questions.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lockout.php';
require_once __DIR__ . '/captcha_check.php';
require_once __DIR__ . '/questions.php';

$in = input();
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$user = trim((string) ($in['username'] ?? ''));
if ($user === '') jsonOut(['success' => false, 'error' => 'Username is required.']);

if (ipBlocked($ip)) {
    jsonOut(['success' => false, 'error' => 'Too many failed attempts from your network. Try again in a few minutes.'], 429);
}

// The CAPTCHA is checked here, on the server, as part of this request.
$cap = checkCaptcha((string) ($in['captcha'] ?? ''));
if (!$cap[0]) jsonOut(['success' => false, 'error' => $cap[1]]);

$s = getDb()->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
$s->execute([$user]);
$u = $s->fetch();

// Always start recovery from a clean state.
unset($_SESSION['reset_user_id'], $_SESSION['reset_otp_id'], $_SESSION['reset_ident'],
      $_SESSION['change_pw_token'], $_SESSION['change_pw_user']);

$key = defined('ENC_KEY') ? ENC_KEY : 'mediqueue';
if ($u) {
    $_SESSION['reset_user_id'] = $u['id'];
    $_SESSION['reset_ident'] = 'reset:' . $u['id'];
    $qs = getDb()->prepare('SELECT q_no FROM security_answers WHERE user_id = ? ORDER BY q_no');
    $qs->execute([$u['id']]);
    $nos = array_map('intval', array_column($qs->fetchAll(), 'q_no'));
} else {
    // Username enumeration protection (section 10): a made-up username gets 3 believable
    // questions, and always the SAME 3 for the same name, so it looks like a real account.
    $_SESSION['reset_ident'] = 'reset:ghost:' . substr(hash_hmac('sha256', strtolower($user), $key), 0, 16);
    $raw = hash_hmac('sha256', strtolower($user), $key, true);
    $weights = [];
    foreach (array_keys(QUESTION_BANK) as $n) $weights[$n] = ord($raw[$n - 1]);
    asort($weights);
    $nos = array_slice(array_keys($weights), 0, 3);
    sort($nos);
}

$questions = [];
foreach ($nos as $n) $questions[] = ['no' => $n, 'text' => QUESTION_BANK[$n] ?? 'Unknown question'];

logEvent('RESET_REQUESTED', $user, $u ? (string) $u['id'] : null);
jsonOut(['success' => true, 'questions' => $questions]);//kakak

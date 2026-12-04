<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email.php';

$in  = input();
$pw  = (string) ($in['password'] ?? '');
$pw2 = (string) ($in['confirmPassword'] ?? '');
$tok = (string) ($in['token'] ?? '');

$token  = $_SESSION['change_pw_token'] ?? '';
$userId = $_SESSION['change_pw_user'] ?? '';
if ($token === '' || $userId === '' || !hash_equals($token, $tok)) {
    jsonOut(['success' => false, 'error' => 'You must verify your identity first.'], 403);
}

// Password rules: 8 to 64 characters, with an uppercase letter, a number and a special character (such as - or _).
if (strlen($pw) < 8)  jsonOut(['success' => false, 'error' => 'Password must be at least 8 characters.']);
if (strlen($pw) > 64) jsonOut(['success' => false, 'error' => 'Password must be at most 64 characters.']);
if (!preg_match('/[A-Z]/', $pw)) jsonOut(['success' => false, 'error' => 'Password must include an uppercase letter.']);
if (!preg_match('/\d/', $pw)) jsonOut(['success' => false, 'error' => 'Password must include a number.']);
if (!preg_match('/[^A-Za-z0-9\s]/', $pw)) jsonOut(['success' => false, 'error' => 'Password must include a special character, such as - or _.']);
if ($pw !== $pw2) jsonOut(['success' => false, 'error' => 'Mismatch Password.']);

$db = getDb();

// Current password + last 3 old ones
$cur = $db->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
$cur->execute([$userId]);
$current = $cur->fetchColumn();

$h = $db->prepare('SELECT password_hash FROM password_history WHERE user_id = ? ORDER BY id DESC LIMIT 3');
$h->execute([$userId]);
$hashes = array_column($h->fetchAll(), 'password_hash');
if ($current) $hashes[] = $current;

foreach ($hashes as $old) {
    if (password_verify($pw, $old)) {
        jsonOut(['success' => false, 'error' => 'You cannot reuse a recent password.']);
    }
}

$newHash = password_hash($pw, PASSWORD_ARGON2ID);

$db->beginTransaction();
try {
    // Save the OLD password into history, then set the new one
    if ($current) {
        $db->prepare('INSERT INTO password_history (user_id, password_hash) VALUES (?,?)')->execute([$userId, $current]);
    }
    $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$newHash, $userId]);
    // Keep only the last 3 history rows
    $db->prepare('DELETE FROM password_history WHERE user_id = ? AND id NOT IN (
        SELECT id FROM (SELECT id FROM password_history WHERE user_id = ? ORDER BY id DESC LIMIT 3) x)')
       ->execute([$userId, $userId]);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    jsonOut(['success' => false, 'error' => 'Could not change password.'], 500);
}

logEvent('PASSWORD_CHANGED', null, $userId);

$em = $db->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
$em->execute([$userId]);
$to = $em->fetchColumn();
if ($to) {
    sendMail($to, 'Your password was changed',
        '<h2>Your MediQueue password was changed</h2><p>Time: ' . date('Y-m-d H:i:s') .
        '<br>IP: ' . htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? 'unknown') .
        '</p><p>If this was not you, reset your password immediately.</p>');
    logEvent('ALERT_EMAIL_SENT', null, $userId, 'password change');
}

unset($_SESSION['change_pw_token'], $_SESSION['change_pw_user']);
jsonOut(['success' => true]);//lala
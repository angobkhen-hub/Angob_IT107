<?php
// OTP helpers: create, verify, resend. Loaded by register / login / forgot-password.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email.php';

if (!defined('OTP_EXPIRE_MIN')) define('OTP_EXPIRE_MIN', 5);
if (!defined('OTP_MAX_ATTEMPTS')) define('OTP_MAX_ATTEMPTS', 3);
if (!defined('OTP_RESEND_COOLDOWN')) define('OTP_RESEND_COOLDOWN', 60);
if (!defined('OTP_RESEND_LIMIT')) define('OTP_RESEND_LIMIT', 3);

const OTP_CANCELLED_MSG = 'Too many wrong attempts. This code is now cancelled; request a new one.';

function otpRow(int $userId, string $purpose): ?array {
    $s = getDb()->prepare('SELECT * FROM otps WHERE user_id = ? AND purpose = ? AND used = 0 AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1');
    $s->execute([$userId, $purpose]);
    return $s->fetch() ?: null;
}
function otpRemaining(int $rowId): int {
    $s = getDb()->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS r FROM otps WHERE id = ?');
    $s->execute([$rowId]);
    $r = $s->fetch();
    return $r ? max(0, (int) $r['r']) : 0;
}
function createOtp(?string $userId, string $purpose): array {
    $db = getDb();
    $db->prepare('UPDATE otps SET used = 1 WHERE user_id = ? AND purpose = ? AND used = 0')->execute([$userId, $purpose]);
    $code = (string) random_int(100000, 999999);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $min = (int) OTP_EXPIRE_MIN;
    $s = $db->prepare('INSERT INTO otps (user_id, otp_hash, purpose, expires_at) VALUES (?,?,?,DATE_ADD(NOW(), INTERVAL ? MINUTE))');
    $s->execute([$userId, $hash, $purpose, $min]);
    return ['id' => $db->lastInsertId(), 'code' => $code, 'expires_in' => $min * 60, 'hash' => $hash];
}
function verifyOtp(int $rowId, string $entered): array {
    $db = getDb();
    // Expiry is decided by MySQL (same clock that set expires_at), not by PHP.
    $s = $db->prepare('SELECT *, (expires_at <= NOW()) AS is_expired FROM otps WHERE id = ?');
    $s->execute([$rowId]);
    $row = $s->fetch();
    if (!$row) return ['ok' => false, 'msg' => 'Invalid or expired code. Request a new one.'];
    $uid = $row['user_id'];
    $purpose = (string) $row['purpose'];

    if ((int) $row['used'] === 1) return ['ok' => false, 'msg' => 'This code has already been used.'];

    if ((int) $row['is_expired'] === 1) {
        $db->prepare('UPDATE otps SET used = 1 WHERE id = ?')->execute([$rowId]);
        logEvent('OTP_EXPIRED', null, $uid, $purpose);
        return ['ok' => false, 'msg' => 'This code has expired. Request a new one.'];
    }

    // Safety net: a code that somehow reached the limit is dead.
    if ((int) $row['attempts'] >= OTP_MAX_ATTEMPTS) {
        $db->prepare('UPDATE otps SET used = 1 WHERE id = ?')->execute([$rowId]);
        return ['ok' => false, 'msg' => OTP_CANCELLED_MSG];
    }

    $db->prepare('UPDATE otps SET attempts = attempts + 1 WHERE id = ?')->execute([$rowId]);

    if (!password_verify($entered, $row['otp_hash'])) {
        $attempts = (int) $row['attempts'] + 1;
        // The 3rd wrong entry cancels the code right away.
        if ($attempts >= OTP_MAX_ATTEMPTS) {
            $db->prepare('UPDATE otps SET used = 1 WHERE id = ?')->execute([$rowId]);
            logEvent('OTP_CANCELLED', null, $uid, $purpose);
            return ['ok' => false, 'msg' => OTP_CANCELLED_MSG];
        }
        logEvent('OTP_FAILED', null, $uid, $purpose . ' attempt ' . $attempts);
        $left = OTP_MAX_ATTEMPTS - $attempts;
        return ['ok' => false, 'msg' => "Incorrect code. $left attempt" . ($left > 1 ? 's' : '') . ' left.'];
    }

    $db->prepare('UPDATE otps SET used = 1 WHERE id = ?')->execute([$rowId]);
    return ['ok' => true];
}
<?php
// Security alert emails (section 9). The owner is warned when their account is
// attacked or changed. The log-in page never reveals that an alert was sent.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email.php';

if (!function_exists('emailFooter')) {
    function emailFooter(): string {
        return '<hr><p style="color:#888;font-size:12px;">MediQueue Barangay Health Station System. '
             . 'If you did not request this, please secure your account.</p>';
    }
}

function alertOwner(?string $userId, string $subject, string $body): void {
    if (!$userId) return;
    $s = getDb()->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
    $s->execute([$userId]);
    $to = $s->fetchColumn();
    if (!$to) return;
    $ok = sendMail($to, $subject, $body);
    logEvent('ALERT_EMAIL_SENT', null, $userId, $subject);
    if (!$ok) error_log("alert email failed for user $userId");
}

function sendFailedAlert(string $email, int $attempts): void {
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $ip        = htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? 'unknown', ENT_QUOTES, 'UTF-8');
    $browser   = htmlspecialchars($_SERVER['HTTP_USER_AGENT'] ?? 'unknown', ENT_QUOTES, 'UTF-8');
    $body = "
<h2>Failed sign-in attempts on your account</h2>
<p>Someone tried to log in to your MediQueue account <strong>{$safeEmail}</strong> {$attempts} times in a short period.</p>
<p>If this was not you, reset your password now.</p>
<p>Date and time: " . date('F j, Y g:i A T') . "</p>
<p>IP address: {$ip}</p>
<p>Browser: {$browser}</p>
" . emailFooter();
    $s = getDb()->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $s->execute([$email]);
    $r = $s->fetch();
    if ($r) alertOwner($r['id'], 'Failed sign-in attempts', $body);
}
//oakka
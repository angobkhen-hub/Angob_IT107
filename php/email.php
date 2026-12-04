<?php
// Zero-dependency pure-PHP SMTP client. Works with Mailpit/MailHog (local, no TLS)
// or Gmail (port 587 STARTTLS / 465 SSL). Secrets come from C:\xampp\private\config.php.

require_once __DIR__ . '/db.php';

// Reads one full SMTP reply. Multi-line replies look like "250-..." and end with "250 ...".
function smtpRead($fp): string {
    $out = '';
    while (($line = fgets($fp, 512)) !== false) {
        $out .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    return $out;
}
function smtpCmd($fp, string $c): string {
    fputs($fp, $c . "\r\n");
    return smtpRead($fp);
}

function smtpSend(string $host, int $port, string $user, string $pass, string $to, string $subject, string $html, bool $tls): bool {
    $fp = @fsockopen(($port === 465 ? 'ssl://' : '') . $host, $port, $errno, $errstr, 10);
    if (!$fp) { error_log("SMTP connect failed: $errstr"); return false; }
    stream_set_timeout($fp, 10);

    smtpRead($fp);                       // server greeting
    smtpCmd($fp, 'EHLO localhost');

    if ($tls && $port === 587) {
        if (strncmp(smtpCmd($fp, 'STARTTLS'), '220', 3) !== 0
            || !stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            error_log('SMTP STARTTLS failed');
            fclose($fp);
            return false;
        }
        smtpCmd($fp, 'EHLO localhost');  // must greet again after STARTTLS
    }

    if ($user !== '' && $pass !== '') {
        smtpCmd($fp, 'AUTH LOGIN');
        smtpCmd($fp, base64_encode($user));
        $res = smtpCmd($fp, base64_encode($pass));
        if (strncmp($res, '235', 3) !== 0) {
            error_log("SMTP auth failed: $res");
            fclose($fp);
            return false;
        }
    }

    smtpCmd($fp, "MAIL FROM:<$user>");
    smtpCmd($fp, "RCPT TO:<$to>");
    smtpCmd($fp, 'DATA');
    fputs($fp, "From: MediQueue <{$user}>\r\nTo: <{$to}>\r\nSubject: {$subject}\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n.\r\n");
    $res = smtpRead($fp);
    smtpCmd($fp, 'QUIT');
    fclose($fp);

    if (strncmp($res, '250', 3) !== 0) { error_log("SMTP send failed: $res"); return false; }
    return true;
}

function sendMail(string $to, string $subject, string $htmlBody, string $textBody = ''): bool {
    $host = defined('SMTP_HOST') ? SMTP_HOST : 'localhost';
    $port = defined('SMTP_PORT') ? (int) SMTP_PORT : 25;
    $user = defined('SMTP_USER') ? SMTP_USER : '';
    $pass = defined('SMTP_PASS') ? SMTP_PASS : '';
    $isLocal = in_array($host, ['localhost', '127.0.0.1'], true);
    return smtpSend($host, $port, $user, $pass, $to, $subject, $htmlBody, !$isLocal);
}

// sendOtp() creates a dark-themed card with green accents matching the user's template.
function sendOtp(string $to, string $purpose, string $purposeLabel, string $code): bool {
    $minutes = defined('OTP_EXPIRE_MIN') ? (int) OTP_EXPIRE_MIN : 5;

    // Fetch full name if registered user
    $name = 'User';
    try {
        $pdo = getDb();
        $s = $pdo->prepare('SELECT full_name FROM users WHERE email = ? LIMIT 1');
        $s->execute([$to]);
        $fetched = $s->fetchColumn();
        if ($fetched) $name = htmlspecialchars((string) $fetched, ENT_QUOTES, 'UTF-8');
    } catch (Throwable $e) {}

    $title = match ($purpose) {
        'register' => 'MediQueue Account Verification',
        'login'    => 'MediQueue Login Verification',
        'reset'    => 'MediQueue Password Reset Verification',
        default    => 'MediQueue Verification',
    };

    $subject = match ($purpose) {
        'register' => 'Verify your MediQueue account',
        'login'    => 'MediQueue Login Code',
        'reset'    => 'MediQueue Password Reset Code',
        default    => 'MediQueue Code',
    };

    $actionText = match ($purpose) {
        'register' => 'registration request for your MediQueue Health Station account',
        'login'    => 'login request for your MediQueue Health Station account',
        'reset'    => 'password reset request for your MediQueue Health Station account',
        default    => 'verification request for your MediQueue Health Station account',
    };

    // Format code with spaces: "1 2 3 4 5 6"
    $displayCode = implode(' ', str_split($code));

    $htmlBody = "
<!DOCTYPE html>
<html>
<head><meta charset=\"utf-8\"></head>
<body style=\"margin:0;padding:40px 20px;background-color:#121212;font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif;color:#e0e0e0;\">
  <div style=\"max-width:460px;margin:0 auto;background-color:#1c1c1c;border-radius:16px;padding:36px;border:1px solid #2d2d2d;\">

    <h1 style=\"color:#4caf50;font-size:24px;font-weight:800;margin-top:0;margin-bottom:28px;\">{$title}</h1>

    <p style=\"font-size:16px;color:#ffffff;margin-bottom:16px;font-weight:700;\">Hello {$name},</p>

    <p style=\"font-size:15px;color:#cccccc;line-height:1.6;margin-bottom:20px;\">
      We received a {$actionText}.
    </p>

    <p style=\"font-size:15px;color:#cccccc;margin-bottom:28px;\">
      Enter this verification code to complete your request:
    </p>

    <div style=\"font-size:42px;font-weight:800;color:#4caf50;letter-spacing:10px;margin-bottom:32px;font-family:monospace;background:#242424;padding:20px;border-radius:10px;text-align:center;\">
      {$displayCode}
    </div>

    <div style=\"border-top:1px solid #333;padding-top:24px;\">
      <p style=\"font-size:14px;color:#999;margin:0 0 10px 0;\">This code expires in <strong>{$minutes} minutes</strong>.</p>
      <p style=\"font-size:14px;color:#999;margin:0 0 10px 0;\">Do not share this code with anyone.</p>
      <p style=\"font-size:14px;color:#999;margin:0 0 28px 0;\">If you did not attempt this action, please secure your account.</p>
    </div>

    <p style=\"font-size:15px;font-weight:700;color:#ffffff;margin:0;letter-spacing:0.02em;\">
      MediQueue Barangay Health Station System
    </p>
  </div>
</body>
</html>
";

    return sendMail($to, $subject, $htmlBody, "Your code is: $code");
}//lalla
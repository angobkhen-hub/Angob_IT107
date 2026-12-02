<?php
// Secrets. Lives OUTSIDE the web root (C:\xampp\private\config.php). Never commit the real one.
define('DB_HOST', 'localhost');
define('DB_NAME', 'angob');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// Local testing with Mailpit (catches all emails, sends nothing for real).
// Run mailpit.exe, then open http://localhost:8025 to read the OTP emails.
define('SMTP_HOST', '127.0.0.1');
define('SMTP_PORT', 1025);
define('SMTP_USER', 'noreply@mediqueue.local');
define('SMTP_PASS', '');

// For Gmail instead: host smtp.gmail.com, port 587, your Gmail address,
// and a 16-character App Password (no spaces).

define('CAPTCHA_SECRET', 'YOUR_CAPTCHA_SECRET');
define('ENC_KEY', '0000000000000000000000000000000000000000000000000000000000000000');   // 64 hex chars = 32-byte AES-256 key

// ---- Class security settings (same for everyone) ----
define('USERNAME_MIN', 6);
define('USERNAME_MAX', 20);
define('PASSWORD_MIN', 8);
define('NAME_MAX', 50);
define('FAILED_BEFORE_FORGOT', 2);
define('LOCKOUT_TIER_1', 15);   // seconds, after 3 failures
define('LOCKOUT_TIER_2', 30);   // seconds, after 6 failures
define('LOCKOUT_TIER_3', 60);   // seconds, after 9 failures
define('OTP_EXPIRE_MIN', 5);
define('IDLE_TIMEOUT_SEC', 900); // 15 minutes
define('IP_BLOCK_THRESHOLD', 10);
define('IP_BLOCK_MINUTES', 10);
<?php
// Server-side CAPTCHA check (section 7 RULE: "Checked on the server or it scores zero").
// Deleting the CAPTCHA with browser tools and submitting must be refused.
//
// This file only DEFINES checkCaptcha(); the actual check runs when the endpoint
// is hit directly. login.php and register.php require it for the function, and
// calling it mid-request would otherwise run the check before the caller is ready.
require_once __DIR__ . '/db.php';

function checkCaptcha(string $entered): array {
    if ($entered === '') {
        logEvent('CAPTCHA_FAILED');
        return [false, 'Please enter the characters shown.'];
    }
    $stored = $_SESSION['captcha'] ?? null;
    if ($stored === null) {
        logEvent('CAPTCHA_FAILED');
        return [false, 'Please refresh the image and try again.'];
    }
    if (time() - ($_SESSION['captcha_ts'] ?? 0) > 300) {
        unset($_SESSION['captcha']);
        logEvent('CAPTCHA_FAILED');
        return [false, 'The code has expired. Please refresh.'];
    }
    $_SESSION['captcha_attempts'] = ($_SESSION['captcha_attempts'] ?? 0) + 1;
    if (strtolower($entered) !== strtolower($stored)) {
        if ($_SESSION['captcha_attempts'] >= 3) unset($_SESSION['captcha']);
        logEvent('CAPTCHA_FAILED');
        return [false, 'The characters do not match. Please try again.'];
    }
    unset($_SESSION['captcha'], $_SESSION['captcha_attempts'], $_SESSION['captcha_ts']);
    return [true, ''];
}

// Only run the check when this file is hit as an endpoint.
if (basename($_SERVER['PHP_SELF']) === 'captcha_check.php') {
    $in = input();
    $r = checkCaptcha((string) ($in['captcha'] ?? ''));
    jsonOut($r[0] ? ['success' => true] : ['success' => false, 'error' => $r[1]]);
}//jajaj
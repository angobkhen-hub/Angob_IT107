<?php
// Security settings. The professor replaced the student-number formulas with one
// fixed table for everyone (handout section 2.3). These values come from that table.
const SEED = [
  'userMin'       => 6,    // min username length
  'userMax'       => 20,   // max username length
  'passMin'       => 8,    // min password length
  'passMax'       => 64,   // max password length
  'nameMax'       => 50,   // max length of each name field
  'failAfter'     => 2,    // failed log-ins before "Forgot Password?" appears
  'lockoutFails'  => [3, 3, 3],   // consecutive failures that unlock each tier
  'lockoutSecs'   => [15, 30, 60], // seconds locked per tier
  'otpExpire'     => 5,    // OTP expiry, minutes
  'otpMaxTry'     => 3,    // wrong OTP entries before the code is cancelled
  'otpResendLimit'=> 3,    // resends allowed per 15 minutes
  'otpResendCooldown' => 60, // seconds between resends
  'idleTimeout'   => 15,   // idle session timeout, minutes
  'ipThreshold'   => 10,   // failures in 10 minutes from one IP, any account
  'ipBlockMins'   => 10,   // how long an IP is blocked
  'pwHistory'     => 3,    // last N passwords that may not be reused
  'questions'     => [1, 2, 3, 4, 5, 6, 7, 8], // question bank, section 5
];

// Names: letters, with single spaces, hyphens or apostrophes between words.
// (Removed: all-caps check, three-identical-letters check, Title Case check.
// Extra spaces are cleaned up in register.php instead of being an error.)
function nameErr(string $v, string $l, bool $req, int $min = 2): string {
    if ($v === '') return $req ? "$l is required." : '';
    if (!preg_match("/^[A-Za-z]+(?:[ '-][A-Za-z]+)*$/", $v)) return "$l may contain letters, spaces, hyphens and apostrophes only.";
    if (strlen($v) < $min) return "$l must be at least $min character" . ($min > 1 ? 's' : '') . '.';
    if (strlen($v) > SEED['nameMax']) return "$l must be at most " . SEED['nameMax'] . ' characters.';
    return '';
}
// Barangay, city, province, country. (Removed: Title Case check.)
function textErr(string $v, string $l, int $min, int $max): string {
    if ($v === '') return "$l is required.";
    if (!preg_match("/^[A-Za-z][A-Za-z .'-]*$/", $v)) return "$l may contain letters, spaces, periods, hyphens and apostrophes only.";
    if (strlen($v) < $min || strlen($v) > $max) return "$l must be $min to $max characters.";
    return '';
}
function dobErr(string $d): string {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) return 'Please enter a valid birthdate.';
    $today = new DateTime('today');
    if ($dt > $today) return 'Birthdate cannot be in the future.';
    return $dt->diff($today)->y < 18 ? 'You must be at least 18 years old to register.' : '';
}
function strengthOf(string $p): string {
    $c = 0;
    foreach (['/[a-z]/', '/[A-Z]/', '/\d/', '/[^A-Za-z0-9]/'] as $r) $c += preg_match($r, $p);
    return ($c === 4 && strlen($p) >= 12) ? 'Strong' : ($c >= 3 ? 'Medium' : 'Weak');
}
// Security answers: letters, numbers and single spaces, 2 to 50 characters.
function answerErr(string $v): string {
    if ($v === '') return 'This answer is required.';
    return preg_match('/^[A-Za-z0-9]+( [A-Za-z0-9]+)*$/', $v) && strlen($v) >= 2 && strlen($v) <= 50
        ? '' : 'Answer must be 2 to 50 letters, numbers and spaces, with no double spaces.';
}
function encField(string $plain): string {
    $iv = random_bytes(16);
    return base64_encode($iv . openssl_encrypt($plain, 'aes-256-cbc', hex2bin(ENC_KEY), OPENSSL_RAW_DATA, $iv));
}
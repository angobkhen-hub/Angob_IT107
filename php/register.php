<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/questions.php';
require_once __DIR__ . '/otp.php';
$in = input();
if (!empty($in['website'])) jsonOut(['success' => true]);

$g = fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
$e = [];
$set = function (string $k, string $m) use (&$e) { if ($m !== '' && !isset($e[$k])) $e[$k] = $m; };

$idNo = $g('idNumber'); $first = $g('firstName'); $mid = $g('middleName'); $fam = $g('familyName');
$dob = $g('dob'); $purok = $g('purok'); $brgy = $g('barangay'); $city = $g('city'); $prov = $g('province');
$country = $g('country'); $zip = $g('zip'); $email = strtolower($g('email')); $user = $g('username');
$pw = $g('regPassword'); $phn = $g('philhealth'); $blood = $g('bloodType'); $emg = $g('emergency'); $alg = $g('allergies');

// Clean up extra spaces in names and places (same cleanup the browser does)
$clean = fn(string $s): string => trim(preg_replace('/\s+/', ' ', $s));
$first = $clean($first); $mid = $clean($mid); $fam = $clean($fam);
$purok = $clean($purok);
$brgy = $clean($brgy); $city = $clean($city); $prov = $clean($prov); $country = $clean($country);

$set('idNumber', preg_match('/^\d{4}-\d{4}$/', $idNo) ? '' : 'ID Number must follow the format xxxx-xxxx.');
$set('firstName', nameErr($first, 'First Name', true));
$set('middleName', nameErr($mid, 'Middle Name', false, 1));   // optional: empty is fine
$set('familyName', nameErr($fam, 'Family Name', true));

$ext = $g('nameExt'); $extSave = null;
if ($ext === 'Jr.' || $ext === 'Sr.') $extSave = $ext;
elseif ($ext === 'Other') {
    $other = $g('nameExtOther');
    if ($other === '') $set('nameExtOther', 'Please type the extension (e.g. III).');
    elseif (preg_match('/^(I{1,3}|IV|VI{0,3}|IX|X)$/', $other)) $extSave = $other;
    else $set('nameExtOther', 'Name Extension must be a Roman numeral such as I, II, III, IV, IX or X.');
} elseif ($ext !== 'None') $set('nameExt', 'Please select a valid name extension.');

$set('dob', dobErr($dob));
$set('purok', preg_match("/^[A-Za-z][A-Za-z0-9 ,.'-]*$/", $purok) && strlen($purok) >= 2 && strlen($purok) <= 50
    ? '' : 'Purok / Street must be 2 to 50 letters, numbers, spaces, commas, periods, hyphens or apostrophes.');
$set('barangay', textErr($brgy, 'Barangay', 2, 50));
$set('city', textErr($city, 'Municipality / City', 2, 50));
$set('province', textErr($prov, 'Province', 2, 50));
$set('country', textErr($country, 'Country', 2, 50));
$set('zip', preg_match('/^\d{4}$/', $zip) ? '' : 'ZIP Code must be exactly 4 digits.');
$set('email', (strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL)) ? '' : 'Please enter a valid email address.');

if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $user)) $set('username', 'Username must start with a letter and contain letters and digits only.');
elseif (strlen($user) < SEED['userMin'] || strlen($user) > SEED['userMax']) $set('username', 'Username must be ' . SEED['userMin'] . ' to ' . SEED['userMax'] . ' characters.');

// Password: 8 to 64 characters, with an uppercase letter, a number and a special character (such as - or _).
if (strlen($pw) < SEED['passMin']) $set('regPassword', 'Password must be at least ' . SEED['passMin'] . ' characters.');
elseif (strlen($pw) > SEED['passMax']) $set('regPassword', 'Password must be at most 64 characters.');
elseif (!preg_match('/[A-Z]/', $pw)) $set('regPassword', 'Password must include an uppercase letter.');
elseif (!preg_match('/\d/', $pw)) $set('regPassword', 'Password must include a number.');
elseif (!preg_match('/[^A-Za-z0-9\s]/', $pw)) $set('regPassword', 'Password must include a special character, such as - or _.');
$set('confirmPassword', $pw === $g('confirmPassword') ? '' : 'Passwords do not match.');

foreach (['a1', 'a2', 'a3'] as $k) $set($k, answerErr($clean($g($k))));

// Three DIFFERENT questions from the bank (handout section 5), checked on the server.
$qNos = [(int) $g('q1'), (int) $g('q2'), (int) $g('q3')];
foreach ($qNos as $i => $n) {
    $key = 'q' . ($i + 1);
    if (!isset(QUESTION_BANK[$n])) $set($key, 'Please choose a question.');
    elseif (in_array($n, array_slice($qNos, 0, $i), true)) $set($key, 'Each question must be different.');
}
$set('philhealth', preg_match('/^\d{2}-\d{9}-\d$/', $phn) ? '' : 'PhilHealth Number must follow the format xx-xxxxxxxxx-x.');
$set('bloodType', in_array($blood, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', "Don't know"], true) ? '' : 'Please select a valid blood type.');
$set('emergency', preg_match('/^09\d{9}$/', $emg) ? '' : 'Contact number must be 11 digits and start with 09.');
$set('allergies', preg_match('/^[A-Za-z, ]*$/', $alg) && strlen($alg) <= 100 ? '' : 'Allergies may contain letters, commas and spaces only (up to 100 characters).');
$set('consent', ($in['consent'] ?? false) === true ? '' : 'You must agree to the Privacy Notice to register.');
if ($e) jsonOut(['success' => false, 'errors' => $e], 422);

$pdo = getDb();
$dupes = ['idNumber' => ['id', $idNo, 'This ID Number is already registered.'],
          'email' => ['email', $email, 'This email is already registered.'],
          'username' => ['username', $user, 'This username is already taken.']];
foreach ($dupes as $field => [$col, $val, $msg]) {
    $s = $pdo->prepare("SELECT 1 FROM users WHERE $col = ?");
    $s->execute([$val]);
    if ($s->fetch()) $e[$field] = $msg;
}
if ($e) jsonOut(['success' => false, 'errors' => $e], 409);

$mailSent = false;
try {
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO users (id, full_name, dob, email, barangay, password_hash, first_name, middle_name, family_name, name_ext,
                   username, purok, city, province, country, zip, philhealth_enc, blood_type, emergency_contact, allergies, consent_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
        ->execute([$idNo, trim(implode(' ', array_filter([$first, $mid, $fam, $extSave]))), $dob, $email, $brgy,
                   password_hash($pw, PASSWORD_ARGON2ID), $first, $mid ?: null, $fam, $extSave, $user, $purok, $city, $prov, $country,
                   $zip, encField($phn), $blood, $emg, $alg ?: null]);
    $qs = $pdo->prepare('INSERT INTO security_answers (user_id, q_no, answer_hash) VALUES (?,?,?)');
    foreach ([['a1', $qNos[0]], ['a2', $qNos[1]], ['a3', $qNos[2]]] as [$k, $qn]) {
        // Same cleanup as validation, so what is checked is exactly what is stored.
        $qs->execute([$idNo, $qn, password_hash(strtolower($clean($g($k))), PASSWORD_ARGON2ID)]);
    }
    $otp = createOtp($idNo, 'register');
    $pdo->commit();
    // Only this browser may finish the verification (checked by verify.php and resend_otp.php).
    $_SESSION['pending_register_user'] = $idNo;
    $mailSent = sendOtp($email, 'register', 'Verify your account', $otp['code']);
} catch (PDOException $ex) {
    $pdo->rollBack();
    error_log('Register failed: ' . $ex->getMessage());
    $msg = 'We could not create your account. Please try again.';
    if (preg_match('/Data too long for column \'([a-z_]+)\'/i', $ex->getMessage(), $m)) {
        $col = $m[1];
        if ($col === 'blood_type') $msg = 'Blood type is not valid. Please pick one of the options, or "Don\'t know".';
    }
    jsonOut(['success' => false, 'errors' => ['general' => $msg]], 500);
}
logEvent('REGISTERED', $user, $idNo);
jsonOut(['success' => true, 'verify_id' => $otp['id'], 'mail' => $mailSent]);
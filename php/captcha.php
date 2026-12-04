<?php
// Own image CAPTCHA (PHP GD), section 7.1 option 2.
// GET this file to render a new image. The answer lives in the session;
// compared case-insensitively on the server (php/captcha_check.php).
require_once __DIR__ . '/db.php';

$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
$len = 5;
$code = '';
for ($i = 0; $i < $len; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];

$_SESSION['captcha'] = $code;
$_SESSION['captcha_attempts'] = 0;
$_SESSION['captcha_ts'] = time();

$w = 220; $h = 70;
$font = __DIR__ . '/../fonts/captcha.ttf';
$im = imagecreatetruecolor($w, $h);
$bg = imagecolorallocate($im, 245, 248, 246);
$fg = imagecolorallocate($im, 18, 70, 63);
imagefilledrectangle($im, 0, 0, $w, $h, $bg);

// Noise lines + dots.
for ($i = 0; $i < 4; $i++) {
    imageline($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $fg);
}
for ($i = 0; $i < 120; $i++) {
    imagesetpixel($im, random_int(0, $w), random_int(0, $h), $fg);
}

$x = 18;
for ($i = 0; $i < $len; $i++) {
    $angle = random_int(-18, 18);
    $size = random_int(24, 30);
    $y = random_int(22, 42);
    if ($font && is_file($font)) {
        imagefttext($im, $size, $angle, $x, $y, $fg, $font, $code[$i]);
    } else {
        imagestring($im, 5, $x, $y - 12, $code[$i], $fg);
    }
    $x += 36;
}

header('Content-Type: image/png');
header('Cache-Control: no-store');
imagepng($im);
imagedestroy($im);//jall
<?php
/**
 * Captcha for applyform.handloan.ai — self-hosted, no third-party service.
 *   GET  → a new 5-digit picture (the code is kept only in the visitor's session)
 *   POST code=12345 → checks it. One guess per picture: any wrong answer needs a new picture.
 *   A correct answer marks the session as "passed" for 15 minutes; submit.php requires that.
 */
require __DIR__ . '/_common.php';

const CAPTCHA_TTL = 600; // a picture is valid for 10 minutes

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireOwnOrigin();
    $entry = $_SESSION['captcha'] ?? null;
    unset($_SESSION['captcha']); // one guess per picture
    $input = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
    if (!$entry || time() - (int)$entry['at'] > CAPTCHA_TTL) {
        respond(200, ['ok' => false, 'error' => 'That picture expired. Please type the digits from the new one.']);
    }
    if (strlen($input) === 5 && hash_equals((string)$entry['code'], $input)) {
        $_SESSION['captcha_ok'] = time();
        respond(200, ['ok' => true]);
    }
    respond(200, ['ok' => false, 'error' => "That didn't match. Please type the digits from the new picture."]);
}

// ---- GET: new picture ----
$pool = '23456789'; // no 0/1, which look like O/l
$code = '';
for ($i = 0; $i < 5; $i++) $code .= $pool[random_int(0, strlen($pool) - 1)];
$_SESSION['captcha'] = ['code' => $code, 'at' => time()];
unset($_SESSION['captcha_ok']);

header('Content-Type: image/png');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex');

$w = 220; $h = 70;
$img = imagecreatetruecolor($w, $h);
$bg = imagecolorallocate($img, 244, 249, 253);
imagefilledrectangle($img, 0, 0, $w, $h, $bg);

// Digits: drawn with GD's built-in font on a small tile, rotated a little, then scaled up.
for ($i = 0; $i < 5; $i++) {
    $tile = imagecreatetruecolor(12, 16);
    $tileBg = imagecolorallocate($tile, 244, 249, 253);
    imagefilledrectangle($tile, 0, 0, 12, 16, $tileBg);
    $ink = imagecolorallocate($tile, random_int(10, 40), random_int(30, 70), random_int(70, 120));
    imagestring($tile, 5, 2, 0, $code[$i], $ink);
    $rot = imagerotate($tile, random_int(-18, 18), $tileBg);
    $tw = imagesx($rot); $th = imagesy($rot);
    $dw = (int)round($tw * 2.9); $dh = (int)round($th * 2.9);
    imagecopyresampled($img, $rot, 14 + $i * 40 + random_int(-3, 3), (int)(($h - $dh) / 2) + random_int(-5, 5), 0, 0, $dw, $dh, $tw, $th);
    imagedestroy($tile); imagedestroy($rot);
}
// Noise on top: a few lines and dots
for ($i = 0; $i < 7; $i++) {
    $c = imagecolorallocate($img, random_int(120, 190), random_int(150, 200), random_int(180, 220));
    imagesetthickness($img, random_int(1, 2));
    imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
}
for ($i = 0; $i < 220; $i++) {
    $c = imagecolorallocate($img, random_int(110, 200), random_int(130, 210), random_int(160, 230));
    imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $c);
}
imagepng($img);
imagedestroy($img);

<?php
/**
 * applyform.handloan.ai — receives the 4-step loan enquiry form.
 *   1. Google Sheet: one row on the "Apply Form Leads" tab (needs api/sheet-config.php on the server).
 *   2. iamkratu: lead added to the CRM + approved WhatsApp follow-up sent (needs api/whatsapp-config.php).
 *   3. Email to help@handloan.ai as a backup, with the consent record and the status of 1 and 2.
 * The visitor sees "success" if at least one of the two worked, so no lead is lost.
 * Stores nothing on disk.
 */
require __DIR__ . '/_common.php';

const SUPPORT_EMAIL = 'help@handloan.ai';
const FROM_EMAIL    = 'no-reply@handloan.ai';
const SHEET_TAB     = 'Apply Form Leads';

requireOwnOrigin();

// Spam traps: hidden field must be empty, and people take longer than 4 seconds for 4 steps
if (!empty($_POST['website']) || (int)($_POST['elapsed'] ?? 0) < 4000) {
    respond(200, ['ok' => true]); // pretend success to bots
}

// Per-visitor limit: 5 submissions an hour
$now = time();
$_SESSION['hits'] = array_filter($_SESSION['hits'] ?? [], fn($t) => $t > $now - 3600);
if (count($_SESSION['hits']) >= 5) {
    respond(429, ['ok' => false, 'error' => 'Too many attempts. Please try again later.']);
}

// The captcha must have been passed in the last 15 minutes (and is used up by this submission)
$passed = (int)($_SESSION['captcha_ok'] ?? 0);
if (!$passed || $now - $passed > 900) {
    respond(200, ['ok' => false, 'step' => 'captcha', 'error' => 'Please complete the security check again.']);
}

function field(string $key, int $max): string {
    $v = is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    $v = trim(preg_replace('/\s+/', ' ', str_replace("\0", '', $v)));
    return mb_substr($v, 0, $max);
}
function fail(string $msg, string $step = ''): void {
    respond(422, ['ok' => false, 'step' => $step, 'error' => $msg]);
}

$employment = field('employment', 20);
$first      = field('first_name', 40);
$last       = field('last_name', 40);
$email      = field('email', 120);
$digits     = preg_replace('/\D/', '', field('mobile', 16));
if (strlen($digits) === 12 && str_starts_with($digits, '91')) $digits = substr($digits, 2);

if (!in_array($employment, ['Salaried', 'Self-Employed'], true)) fail('Please choose your employment type.');
$nameOk = fn(string $n): bool => (bool)preg_match("/^[\\p{L}\\p{M} .'-]{1,40}$/u", $n);
if (!$nameOk($first) || !$nameOk($last)) fail('Please enter your first and last name using letters only.', 'details');
if (!preg_match('/^[6-9]\d{9}$/', $digits)) fail('Please enter a valid 10-digit Indian mobile number.', 'details');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.', 'details');
if (($_POST['consent'] ?? '') !== 'yes') fail('Please tick the first box to agree before submitting.');
$marketing = ($_POST['marketing'] ?? '') === 'yes';

// Which ad or link brought them here (utm_* in the page address), letters/numbers only
$utm = [];
foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $k) {
    $v = preg_replace('/[^A-Za-z0-9 _.\-]/', '', field($k, 60));
    if ($v !== '') $utm[] = $v;
}
$campaign = $utm ? implode(' / ', $utm) : '';

$fullName = "$first $last";
$phone    = '+91 ' . substr($digits, 0, 5) . ' ' . substr($digits, 5);
$time     = date('d M Y, H:i') . ' IST';

$consentText  = 'I agree to the Privacy Policy and Terms & Conditions, and to HandLoan.ai contacting me about this enquiry by call, SMS, WhatsApp and email. HandLoan.ai will share my details only with a lending partner listed on its website, and only after telling me which lender and taking my consent.';
$marketingText = 'Optional: Send me information about other loan products by SMS, WhatsApp or email. I can withdraw this at any time.';

// 1. Google Sheet
$sheetOk = false;
if (($sheet = sheetUrl()) !== '') {
    $sheetOk = pushToSheet($sheet, SHEET_TAB, $digits, 'Apply form', [
        'Employment type'                        => $employment,
        'First name'                             => $first,
        'Last name'                              => $last,
        'Email'                                  => $email,
        'Consent: Privacy, Terms & contact'      => 'YES',
        'Consent: Marketing messages (optional)' => $marketing ? 'YES' : 'NO',
        'Campaign (utm)'                         => $campaign,
    ]);
    if (!$sheetOk) error_log('applyform submit.php: Google Sheet push failed');
}

// 2. iamkratu: add to the CRM + send the WhatsApp follow-up (they consented to WhatsApp contact about
//    this enquiry). Tagged so campaigns can target them; "promo-ok" only if they ticked marketing.
$waStatus = 'not set up';
if (($wa = whatsappConfig()) !== []) {
    $waStatus = sendToIamkratu($wa, [
        'name'   => $fullName,
        'phone'  => $digits,
        'email'  => $email,
        'source' => 'applyform',
        'tag'    => $marketing ? 'applyform-promo-ok' : 'applyform',
        'note'   => "Employment: {$employment} · Marketing messages: " . ($marketing ? 'YES' : 'NO')
                    . ($campaign !== '' ? " · Campaign: {$campaign}" : ''),
    ]);
}

// 3. Email backup
$lines = [
    'New LOAN ENQUIRY from applyform.handloan.ai',
    'Share only with a listed lending partner, and only after telling the customer which lender and getting consent.',
    '',
    "Name:        {$fullName}",
    "Mobile:      {$phone}",
    "Email:       {$email}",
    "Employment:  {$employment}",
    'Campaign:    ' . ($campaign !== '' ? $campaign : '—'),
    'Google Sheet: ' . ($sheetOk ? 'row added' : 'NOT saved — add this lead by hand'),
    "iamkratu/WhatsApp: {$waStatus}",
    "Received:    {$time}",
    '',
    '--- Consent record ---',
    '[YES] ' . $consentText,
    ($marketing ? '[YES] ' : '[NO]  ') . $marketingText,
    'Age 21–58, Indian resident, income ₹15,000+/month: stated on the form',
    "Recorded: {$time}",
];
$subject = "[Apply form] {$employment} — {$fullName}";
$headers = [
    'From: HandLoan.ai Apply Form <' . FROM_EMAIL . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
];
$mailOk = mail(SUPPORT_EMAIL, '=?UTF-8?B?' . base64_encode($subject) . '?=', implode("\n", $lines) . "\n", implode("\r\n", $headers), '-f' . FROM_EMAIL);

if (!$sheetOk && !$mailOk) {
    respond(500, ['ok' => false, 'error' => 'We could not save your details right now. Please try again in a few minutes.']);
}

unset($_SESSION['captcha_ok']); // the security check is used up
$_SESSION['hits'][] = $now;
respond(200, ['ok' => true]);

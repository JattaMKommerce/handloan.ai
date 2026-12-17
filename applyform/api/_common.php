<?php
/**
 * Shared helpers for applyform.handloan.ai (captcha.php and submit.php).
 * Blocked from direct web access by .htaccess (files starting with "_").
 */

ini_set('display_errors', '0'); // never print PHP warnings into responses
ini_set('log_errors', '1');
date_default_timezone_set('Asia/Kolkata');

// One session per visitor: holds the captcha code and the "captcha passed" flag.
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('HLAPPLY');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

function respond(int $code, array $body): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($body);
    exit;
}

/** Only accept POSTs from the form itself (local test server: HANDLOAN_DEV_ORIGIN). */
function requireOwnOrigin(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $dev = (string)getenv('HANDLOAN_DEV_ORIGIN');
    if ($origin !== '' && $origin !== $dev && !preg_match('#^https://applyform\.handloan\.ai$#', $origin)) {
        respond(403, ['ok' => false, 'error' => 'Forbidden.']);
    }
}

/**
 * Google Sheet link (Apps Script Web App URL ending in /exec). Kept ONLY on the server because the
 * GitHub repo is public. Looks for api/sheet-config.php here first, then the main website's copy
 * (works when this subdomain's folder sits inside handloan.ai's public_html).
 */
function sheetUrl(): string {
    foreach ([__DIR__ . '/sheet-config.php', dirname(__DIR__, 2) . '/api/sheet-config.php'] as $file) {
        if (!is_file($file)) continue;
        $url = trim((string)(include $file));
        if (preg_match('#^https://script\.google\.com/macros/s/[A-Za-z0-9_-]+/exec$#', $url)) return $url;
    }
    return '';
}

/**
 * iamkratu lead intake (adds the lead to the iamkratu CRM and sends the approved WhatsApp
 * follow-up template). Server-only file api/whatsapp-config.php (this folder, or the main site's api/):
 *   <?php return ['url' => 'https://iamkratu.ai/api/lead-intake.php', 'key' => '<secret>'];
 * Returns [] when not set up.
 */
function whatsappConfig(): array {
    foreach ([__DIR__ . '/whatsapp-config.php', dirname(__DIR__, 2) . '/api/whatsapp-config.php'] as $file) {
        if (!is_file($file)) continue;
        $c = include $file;
        if (is_array($c) && preg_match('#^https://iamkratu\.ai/api/lead-intake\.php$#', (string)($c['url'] ?? ''))
            && strlen((string)($c['key'] ?? '')) >= 32) return $c;
    }
    return [];
}

/** Sends the lead to iamkratu. Returns a short status for the email ("sent", "skipped …", "failed …"). */
function sendToIamkratu(array $cfg, array $lead): string {
    $ch = curl_init($cfg['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($lead, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Intake-Key: ' . $cfg['key']],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $data = json_decode((string)$resp, true);
    if ($code == 200 && !empty($data['ok'])) return 'lead ' . ($data['lead'] ?? 'saved') . '; WhatsApp ' . ($data['whatsapp'] ?? '?');
    return 'NOT reached (' . ($err ?: ($data['error'] ?? "HTTP $code")) . ')';
}

/** Adds one row to the given tab. Returns true when Google confirms. */
function pushToSheet(string $url, string $tab, string $mobileDigits, string $source, array $fields): bool {
    $list = [];
    foreach ($fields as $q => $a) $list[] = ['question' => $q, 'answer' => (string)$a];
    $payload = json_encode([
        'type'        => 'website_form',
        'sheetName'   => $tab,
        'received_at' => date('d-m-Y H:i:s'),
        'phone'       => '91' . $mobileDigits,
        'source'      => $source,
        'fields'      => $list,
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_FOLLOWLOCATION => true, // Apps Script answers through a redirect
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 8,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode((string)$resp, true);
    return $code == 200 && !empty($data['success']);
}

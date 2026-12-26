<?php
// Google / Microsoft send the browser here after the customer clicks Allow.
// We only park the one-time code (useless without the server's PKCE verifier and our client secret),
// then redirect so the code does not stay in the address bar or browser history.
declare(strict_types=1);

define('GCB_RELAY', 1);
require __DIR__ . '/common.php';

relay_headers('text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");

// The Gryphon Backup mark (branding/gryphon-mark.svg), inline so the strict CSP needs no image source.
const RELAY_LOGO = '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="64" role="img" aria-label="Gryphon Backup" style="display:block;margin:0 auto 14px" viewBox="-6 26 148 98"><defs>
<linearGradient id="fr" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#F26450"/><stop offset="1" stop-color="#B0261A"/></linearGradient>
<linearGradient id="fr2" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#F58A76"/><stop offset="1" stop-color="#D2402C"/></linearGradient>
<linearGradient id="fr3" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#F8AE9F"/><stop offset="1" stop-color="#E25F4A"/></linearGradient>
<linearGradient id="gc" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3B4049"/><stop offset="1" stop-color="#16191E"/></linearGradient>
<linearGradient id="bg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#E5482F"/><stop offset="1" stop-color="#A3231A"/></linearGradient>
<linearGradient id="dk" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#363B44"/><stop offset="1" stop-color="#15181C"/></linearGradient>
</defs><mask id="gm18" maskUnits="userSpaceOnUse" x="-60" y="-60" width="300" height="300"><rect x="-60" y="-60" width="300" height="300" fill="#fff"/><path d="M116.42 44.88 A36.5 36.5 0 1 0 128.50 72.00 L95.00 72.00" fill="none" stroke="#000" stroke-width="22.0" stroke-linejoin="miter"/></mask><g mask="url(#gm18)"><path d="M58.22 61.28 Q25.25 49.17 -1.01 38.21 Q33.62 29.00 69.40 44.70 Z" fill="url(#fr)"/><path d="M56.83 72.51 Q28.54 72.31 5.90 70.11 Q29.74 53.02 61.19 55.04 Z" fill="url(#fr2)"/><path d="M59.02 83.51 Q39.84 90.45 23.85 93.24 Q35.60 74.21 57.35 67.60 Z" fill="url(#fr3)"/></g><path d="M116.42 44.88 A36.5 36.5 0 1 0 128.50 72.00 L95.00 72.00" fill="none" stroke="url(#gc)" stroke-width="15.0" stroke-linejoin="miter"/><path d="M126.79 33.36 L129.06 56.25 L106.05 56.39 Z" fill="url(#gc)"/></svg>';

function relay_page(bool $ok, string $text): void
{
    $brand = htmlspecialchars((string) (relay_config()['brand'] ?? 'Gryphon Backup'), ENT_QUOTES, 'UTF-8');
    $title = $ok ? 'Connected' : 'Sign-in not completed';
    $color = $ok ? '#146c2e' : '#a11a1a';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . "<meta name=\"robots\" content=\"noindex\"><title>$title - $brand</title></head>"
        . '<body style="font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f4f6fa;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center">'
        . '<div style="background:#fff;padding:32px 36px;border-radius:12px;max-width:440px;box-shadow:0 10px 30px rgba(0,0,0,.08);text-align:center">'
        . RELAY_LOGO
        . "<h1 style=\"color:$color;font-size:22px;margin:0 0 12px\">$title</h1>"
        . '<p style="color:#333;line-height:1.5;margin:0 0 8px">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>'
        . "<p style=\"color:#777;font-size:13px;margin:16px 0 0\">$brand</p></div>"
        . ($ok ? '<script>setTimeout(function(){window.close();},1500);</script>' : '')
        . '</body></html>';
    exit;
}

if (isset($_GET['done'])) {
    if ($_GET['done'] === 'ok') {
        relay_page(true, 'You can close this tab and go back to cPanel. The connection will finish there in a few seconds.');
    }
    relay_page(false, 'Access was not allowed, or the sign-in was cancelled. Close this tab and try again from cPanel.');
}

$state = $_GET['state'] ?? null;
if (relay_state_server($state) === null) {
    http_response_code(400);
    relay_page(false, 'This sign-in link is not valid. Please start again from cPanel.');
}

if (mt_rand(1, 20) === 1) {
    relay_cleanup();
}

$code = $_GET['code'] ?? null;
if (is_string($code) && $code !== '' && strlen($code) <= 4096 && preg_match('/^[\x21-\x7e]+$/D', $code)) {
    $data = ['code' => $code, 't' => time()];
} else {
    $err = is_string($_GET['error'] ?? null) ? substr((string) preg_replace('/[^a-z_]/', '', $_GET['error']), 0, 64) : 'unknown';
    $data = ['error' => $err === '' ? 'unknown' : $err, 't' => time()];
}

$file = relay_file($state);
// 'x' = create only: a state can be used once, a second callback cannot overwrite the first.
$fh = @fopen($file, 'xb');
if ($fh) {
    @chmod($file, 0600);
    fwrite($fh, json_encode($data));
    fclose($fh);
}
header('Location: callback.php?done=' . (isset($data['code']) ? 'ok' : 'error'), true, 303);
exit;

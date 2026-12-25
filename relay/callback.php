<?php
// Google / Microsoft send the browser here after the customer clicks Allow.
// We only park the one-time code (useless without the server-side PKCE verifier and client secret),
// then redirect so the code does not stay in the address bar or browser history.
declare(strict_types=1);

define('GCB_RELAY', 1);
require __DIR__ . '/common.php';

relay_headers('text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");

function relay_page(bool $ok, string $text): void
{
    $brand = htmlspecialchars((string) (relay_config()['brand'] ?? 'Cloud Backups'), ENT_QUOTES, 'UTF-8');
    $title = $ok ? 'Connected' : 'Sign-in not completed';
    $color = $ok ? '#146c2e' : '#a11a1a';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . "<meta name=\"robots\" content=\"noindex\"><title>$title - $brand</title></head>"
        . '<body style="font-family:system-ui,Segoe UI,Arial,sans-serif;background:#f4f6fa;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center">'
        . '<div style="background:#fff;padding:32px 36px;border-radius:12px;max-width:440px;box-shadow:0 10px 30px rgba(0,0,0,.08);text-align:center">'
        . "<h1 style=\"color:$color;font-size:22px;margin:0 0 12px\">$title</h1>"
        . '<p style="color:#333;line-height:1.5;margin:0 0 8px">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>'
        . "<p style=\"color:#777;font-size:13px;margin:16px 0 0\">$brand Cloud Backups</p></div>"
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
if (!relay_state_ok($state)) {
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

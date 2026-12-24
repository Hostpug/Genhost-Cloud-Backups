<?php
// GenHost Cloud Backups sign-in relay: shared code. Not served directly (see .htaccess).
declare(strict_types=1);

if (!defined('GCB_RELAY')) {
    http_response_code(404);
    exit;
}

function relay_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = getenv('GCB_RELAY_CONFIG') ?: __DIR__ . '/config.php';
        $cfg = is_file($file) ? require $file : [];
        if (!is_array($cfg) || strlen((string) ($cfg['secret'] ?? '')) < 32 || empty($cfg['storage'])) {
            http_response_code(500);
            exit('Relay is not configured.');
        }
    }
    return $cfg;
}

/** The state must have been minted (HMAC-signed) by one of our servers. */
function relay_state_ok($state): bool
{
    if (!is_string($state) || !preg_match('/^([A-Za-z0-9_-]{43})\.([A-Za-z0-9_-]{22})$/D', $state, $m)) {
        return false;
    }
    $mac = rtrim(strtr(base64_encode(substr(hash_hmac('sha256', 'gcb-state|' . $m[1], (string) relay_config()['secret'], true), 0, 16)), '+/', '-_'), '=');
    return hash_equals($mac, $m[2]);
}

function relay_file(string $state): string
{
    $dir = rtrim((string) relay_config()['storage'], '/\\');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir . '/' . hash('sha256', $state) . '.json';
}

function relay_cleanup(): void
{
    $dir = rtrim((string) relay_config()['storage'], '/\\');
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - 900) {
            @unlink($f);
        }
    }
}

function relay_headers(string $type): void
{
    header('Content-Type: ' . $type);
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
}

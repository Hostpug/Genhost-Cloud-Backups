<?php
// A cPanel server activates its license here (engine.php license, run by the installer).
// POST JSON {"license_key": "...", "hostname": "...", "version": "..."}.
// The license is checked with WHMCS for the caller's IP. When it is active, the server gets its own id and
// secret for all later requests. A license works on one server at a time: activating it again (a reinstall,
// or a move after "Reissue" in WHMCS) retires the server that used it before.
declare(strict_types=1);

define('GCB_RELAY', 1);
require __DIR__ . '/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    relay_json(405, ['error' => 'method']);
}
relay_rate_limit('register', 10);

$in = json_decode(relay_body(), true);
$key = is_array($in) ? trim((string) ($in['license_key'] ?? '')) : '';
$host = is_array($in) ? strtolower(trim((string) ($in['hostname'] ?? ''))) : '';
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{5,63}$/D', $key)) {
    relay_json(400, ['error' => 'license', 'status' => 'Invalid', 'message' => 'That does not look like a license key.']);
}
if (!preg_match('/^[a-z0-9.-]{1,253}$/D', $host)) {
    $host = 'unknown';
}
$ip = relay_ip();

$w = relay_whmcs($key, $ip, $host);
if ($w === null) {
    relay_json(503, ['error' => 'unreachable', 'message' => 'The license server could not be reached. Please try again in a few minutes.']);
}
if ($w['status'] !== 'Active') {
    relay_json(403, ['error' => 'license', 'status' => $w['status'], 'message' => $w['message']]);
}

$index = relay_license_index($key);
$old = is_file($index) ? json_decode((string) file_get_contents($index), true) : null;
if (is_array($old) && preg_match('/^[a-f0-9]{32}$/D', (string) ($old['sid'] ?? ''))) {
    @unlink(relay_storage('servers') . '/' . $old['sid'] . '.json');
}

$now = time();
$rec = [
    'sid' => bin2hex(random_bytes(16)),
    'secret' => bin2hex(random_bytes(32)),
    'key' => $key,
    'ip' => $ip,
    'hostname' => $host,
    'version' => substr((string) preg_replace('/[^0-9A-Za-z.-]/', '', (string) ($in['version'] ?? '')), 0, 20),
    'created' => $now,
    'status' => 'Active',
    'message' => '',
    'checked' => $now,
    'verified' => $now,
];
relay_save_server($rec);
relay_write($index, ['sid' => $rec['sid']]);

relay_json(200, ['ok' => true, 'server_id' => $rec['sid'], 'server_secret' => $rec['secret'], 'status' => 'Active']);

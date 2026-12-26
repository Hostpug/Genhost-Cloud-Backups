<?php
// The WHMCS hook (whmcs/gryphon_license_hook.php) calls this when a license is suspended, unsuspended,
// terminated or reissued, so the change counts at once instead of at the next hourly check.
// POST JSON {"key_hash": sha256(license key), "event": "...", "time": unix time},
// header X-GCB-Signature = HMAC-SHA256(whmcs_secret, "gcb-notify|" . body).
// It only makes the service ask WHMCS again: the status itself always comes from WHMCS.
declare(strict_types=1);

define('GCB_RELAY', 1);
require __DIR__ . '/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    relay_json(405, ['error' => 'method']);
}
relay_rate_limit('notify', 600);
$body = relay_body();
$sig = strtolower((string) ($_SERVER['HTTP_X_GCB_SIGNATURE'] ?? ''));
if (!preg_match('/^[a-f0-9]{64}$/D', $sig) || !hash_equals(hash_hmac('sha256', 'gcb-notify|' . $body, (string) relay_config()['whmcs_secret']), $sig)) {
    relay_json(403, ['error' => 'auth']);
}
$in = json_decode($body, true);
if (!is_array($in) || abs(time() - (int) ($in['time'] ?? 0)) > RELAY_SKEW) {
    relay_json(401, ['error' => 'time']);
}
$hash = (string) ($in['key_hash'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
    relay_json(400, ['error' => 'bad_request']);
}
$idx = relay_storage('licenses') . "/$hash.json";
$cur = is_file($idx) ? json_decode((string) file_get_contents($idx), true) : null;
$rec = is_array($cur) ? relay_server((string) ($cur['sid'] ?? '')) : null;
if ($rec === null) {
    // Not activated on any server (or another product's license): nothing to do.
    relay_json(200, ['ok' => true, 'known' => false]);
}
if (($in['event'] ?? '') === 'reissue') {
    // Reissued in WHMCS: the license is free for a new server. Asking WHMCS now (with the old server's IP)
    // would lock it to the old server again, so the old server is retired instead.
    @unlink(relay_storage('servers') . '/' . $rec['sid'] . '.json');
    @unlink($idx);
    relay_json(200, ['ok' => true, 'known' => true, 'status' => 'Retired']);
}
$rec = relay_recheck($rec, true);
relay_json(200, ['ok' => true, 'known' => true, 'status' => (string) $rec['status']]);

<?php
// Signed requests from registered cPanel servers (see relay_auth in common.php). POST JSON {"action": ...}:
//   status    the license status, plus the public client ids and redirect URL the server needs for sign-in links
//   exchange  {state, verifier, provider}: take the parked sign-in code and swap it for tokens
//   refresh   {provider, refresh_token}: a new access token
// exchange and refresh work only while the license is active. Tokens pass through and are never stored here.
declare(strict_types=1);

define('GCB_RELAY', 1);
require __DIR__ . '/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    relay_json(405, ['error' => 'method']);
}
$body = relay_body();
$rec = relay_auth($body);
$in = json_decode($body, true);
if (!is_array($in)) {
    relay_json(400, ['error' => 'bad_request']);
}
$action = (string) ($in['action'] ?? '');
$rec = relay_recheck($rec, $action === 'status' && !empty($in['force']));
$active = ($rec['status'] ?? '') === 'Active';

if (mt_rand(1, 20) === 1) {
    relay_cleanup();
}

function relay_redirect_uri(): string
{
    $url = (string) (relay_config()['public_url'] ?? '');
    if ($url === '') {
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/api.php'))), '/');
        $url = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
    }
    return rtrim($url, '/') . '/callback.php';
}

function relay_provider(string $p): array
{
    $c = relay_config();
    $ep = !empty($c['allow_http']) && is_array($c['endpoints'] ?? null) ? $c['endpoints'] : []; // test suite only
    if ($p === 'gdrive') {
        return ['token' => $ep['google_token'] ?? 'https://oauth2.googleapis.com/token', 'id' => (string) ($c['google_client_id'] ?? ''), 'secret' => (string) ($c['google_client_secret'] ?? ''), 'scope' => null];
    }
    if ($p === 'onedrive') {
        return ['token' => $ep['ms_token'] ?? 'https://login.microsoftonline.com/common/oauth2/v2.0/token', 'id' => (string) ($c['microsoft_client_id'] ?? ''), 'secret' => (string) ($c['microsoft_client_secret'] ?? ''), 'scope' => 'openid email offline_access Files.ReadWrite.AppFolder'];
    }
    relay_json(400, ['error' => 'bad_request']);
}

function relay_token(array $prov, array $params): void
{
    if ($prov['id'] === '' || $prov['secret'] === '') {
        relay_json(503, ['error' => 'not_configured']);
    }
    $r = relay_post($prov['token'], $params + ['client_id' => $prov['id'], 'client_secret' => $prov['secret']], ['Accept: application/json']);
    if ($r === null || $r['status'] >= 500 || $r['status'] === 429) {
        relay_json(502, ['error' => 'busy']);
    }
    $j = json_decode($r['body'], true);
    if ($r['status'] !== 200 || !is_array($j) || !is_string($j['access_token'] ?? null)) {
        $e = is_array($j) ? substr((string) preg_replace('/[^a-z_]/', '', (string) ($j['error'] ?? '')), 0, 64) : '';
        relay_json(400, ['error' => $e !== '' ? $e : 'refused']);
    }
    $t = ['access_token' => $j['access_token'], 'expires_in' => (int) ($j['expires_in'] ?? 3600)];
    foreach (['refresh_token', 'id_token'] as $k) {
        if (is_string($j[$k] ?? null) && $j[$k] !== '') {
            $t[$k] = $j[$k];
        }
    }
    relay_json(200, ['status' => 'ok', 'token' => $t]);
}

if ($action === 'status') {
    $c = relay_config();
    relay_json(200, [
        'status' => (string) $rec['status'],
        'active' => $active,
        'message' => (string) ($rec['message'] ?? ''),
        'checked' => (int) ($rec['verified'] ?? 0),
        'google_client_id' => (string) ($c['google_client_id'] ?? ''),
        'microsoft_client_id' => (string) ($c['microsoft_client_id'] ?? ''),
        'redirect_uri' => relay_redirect_uri(),
    ]);
}

if ($action !== 'exchange' && $action !== 'refresh') {
    relay_json(400, ['error' => 'bad_request']);
}
if (!$active) {
    relay_json(403, ['error' => 'license', 'status' => (string) $rec['status'], 'message' => (string) ($rec['message'] ?? '')]);
}
$prov = relay_provider((string) ($in['provider'] ?? ''));

if ($action === 'exchange') {
    $state = $in['state'] ?? null;
    $verifier = $in['verifier'] ?? null;
    // Only the server that started a sign-in can collect its code.
    if (relay_state_server($state) !== $rec['sid'] || !is_string($verifier) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
        relay_json(400, ['error' => 'invalid_state']);
    }
    $data = relay_claim($state);
    if ($data === null) {
        relay_json(200, ['status' => 'pending']);
    }
    if (!isset($data['code'])) {
        relay_json(200, ['status' => 'error', 'error' => (string) ($data['error'] ?? 'unknown')]);
    }
    relay_token($prov, [
        'grant_type' => 'authorization_code',
        'code' => (string) $data['code'],
        'redirect_uri' => relay_redirect_uri(),
        'code_verifier' => $verifier,
    ]);
}

$rt = $in['refresh_token'] ?? null;
if (!is_string($rt) || $rt === '' || strlen($rt) > 4096 || !preg_match('/^[\x21-\x7e]+$/D', $rt)) {
    relay_json(400, ['error' => 'bad_request']);
}
$params = ['grant_type' => 'refresh_token', 'refresh_token' => $rt];
if ($prov['scope'] !== null) {
    $params['scope'] = $prov['scope'];
}
relay_token($prov, $params);

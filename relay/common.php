<?php
// Gryphon Backup license and sign-in service: shared code. Not served directly (see .htaccess).
//
// Every cPanel server registers here once with its license key (register.php). The license is checked
// with the WHMCS Licensing Addon, and the server gets its own id and secret. After that the server signs
// every request (api.php). Only this service knows the Google and Microsoft client secrets: it swaps
// sign-in codes and refresh tokens for access tokens while the license is active, and it never stores a token.
declare(strict_types=1);

if (!defined('GCB_RELAY')) {
    http_response_code(404);
    exit;
}

const RELAY_RECHECK = 3600;      // ask WHMCS again after 1 hour (the WHMCS hook makes changes count at once)
const RELAY_GRACE = 7 * 86400;   // WHMCS unreachable this long -> the license counts as not verified
const RELAY_CODE_TTL = 900;      // a parked sign-in code lives 15 minutes
const RELAY_SKEW = 300;          // signed requests must be at most 5 minutes old
const RELAY_DIR = '/usr/local/gryphon-backup';

function relay_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = getenv('GCB_RELAY_CONFIG') ?: __DIR__ . '/config.php';
        $cfg = is_file($file) ? require $file : [];
        $url = is_array($cfg) ? (string) ($cfg['whmcs_verify_url'] ?? '') : '';
        $ok = is_array($cfg)
            && !empty($cfg['storage'])
            && strlen((string) ($cfg['whmcs_secret'] ?? '')) >= 8
            && (strncmp($url, 'https://', 8) === 0 || (!empty($cfg['allow_http']) && strncmp($url, 'http://', 7) === 0))
            && (!isset($cfg['secret']) || $cfg['secret'] === '' || strlen((string) $cfg['secret']) >= 32);
        if (!$ok) {
            http_response_code(500);
            exit('Relay is not configured.');
        }
    }
    return $cfg;
}

function relay_storage(string $sub = ''): string
{
    $dir = rtrim((string) relay_config()['storage'], '/\\') . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir;
}

function b64u(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

// ------------------------------------------------------------------ servers

/** A registered server, or null. $sid is checked before it touches the file system. */
function relay_server(string $sid): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $sid)) {
        return null;
    }
    $f = relay_storage('servers') . "/$sid.json";
    $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($d) && ($d['sid'] ?? '') === $sid ? $d : null;
}

function relay_write(string $file, $data): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        throw new RuntimeException('Could not save.');
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Could not save.');
    }
}

function relay_save_server(array $rec): void
{
    relay_write(relay_storage('servers') . '/' . $rec['sid'] . '.json', $rec);
}

function relay_license_index(string $key): string
{
    return relay_storage('licenses') . '/' . hash('sha256', $key) . '.json';
}

// ------------------------------------------------------------------ WHMCS Licensing Addon

/**
 * Ask WHMCS about a license. Returns ['status' => Active|Suspended|Expired|Invalid|..., 'message' => ...],
 * or null when WHMCS could not be reached (the caller keeps the last answer for a while).
 */
function relay_whmcs(string $key, string $ip, string $host): ?array
{
    $cfg = relay_config();
    $token = time() . bin2hex(random_bytes(16));
    $r = relay_post((string) $cfg['whmcs_verify_url'], [
        'licensekey' => $key,
        'domain' => $host,
        'ip' => $ip,
        'dir' => RELAY_DIR,
        'check_token' => $token,
    ], ['Accept: text/xml, */*']);
    if ($r === null || $r['status'] !== 200) {
        return null;
    }
    $res = [];
    if (preg_match_all('#<([a-z0-9_]{1,40})>([^<]*)</\1>#i', $r['body'], $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $res[strtolower($x[1])] = trim(html_entity_decode($x[2], ENT_QUOTES | ENT_XML1, 'UTF-8'));
        }
    }
    $status = (string) preg_replace('/[^A-Za-z]/', '', (string) ($res['status'] ?? ''));
    if ($status === '') {
        return null;
    }
    // An "Active" answer must be signed with the licensing secret, so nobody in between can fake one.
    if ($status === 'Active' && !hash_equals(md5((string) $cfg['whmcs_secret'] . $token), (string) ($res['md5hash'] ?? ''))) {
        return ['status' => 'Invalid', 'message' => 'The license server answer could not be verified.'];
    }
    return ['status' => $status, 'message' => substr((string) preg_replace('/[^\w .,:()\/-]/u', '', (string) ($res['message'] ?? '')), 0, 200)];
}

/** Ask WHMCS again when the last answer is old. Saves the record. */
function relay_recheck(array $rec, bool $force = false): array
{
    $now = time();
    if (!$force && $now - (int) ($rec['checked'] ?? 0) < RELAY_RECHECK) {
        return $rec;
    }
    $w = relay_whmcs((string) $rec['key'], (string) $rec['ip'], (string) $rec['hostname']);
    if ($w === null) {
        // Unreachable: keep the last answer, try again in 10 minutes, give up after the grace time.
        $rec['checked'] = $now - RELAY_RECHECK + 600;
        if ($now - (int) ($rec['verified'] ?? 0) > RELAY_GRACE) {
            $rec['status'] = 'Unverified';
            $rec['message'] = 'The license could not be checked for 7 days.';
        }
    } else {
        $rec['status'] = $w['status'];
        $rec['message'] = $w['message'];
        $rec['checked'] = $now;
        $rec['verified'] = $now;
    }
    relay_save_server($rec);
    return $rec;
}

// ------------------------------------------------------------------ requests

/** The caller's IP. Licenses are locked to it, so it is never taken from a request header. */
function relay_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/** Read a request body (at most 64 KB). */
function relay_body(): string
{
    $body = (string) file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($body) > 65536) {
        relay_json(413, ['error' => 'too_large']);
    }
    return $body;
}

/**
 * Check a signed request: X-GCB-Server (server id), X-GCB-Time (unix time) and
 * X-GCB-Signature = HMAC-SHA256(server secret, "gcb-api|<id>|<time>|<body>"). Returns the server record.
 */
function relay_auth(string $body): array
{
    $sid = (string) ($_SERVER['HTTP_X_GCB_SERVER'] ?? '');
    $ts = (string) ($_SERVER['HTTP_X_GCB_TIME'] ?? '');
    $sig = strtolower((string) ($_SERVER['HTTP_X_GCB_SIGNATURE'] ?? ''));
    if (!preg_match('/^\d{9,12}$/D', $ts) || abs(time() - (int) $ts) > RELAY_SKEW || !preg_match('/^[a-f0-9]{64}$/D', $sig)) {
        relay_json(401, ['error' => 'auth', 'message' => 'The request is not signed, or the server clock is wrong.']);
    }
    $rec = relay_server($sid);
    if ($rec === null || !hash_equals(hash_hmac('sha256', "gcb-api|$sid|$ts|" . $body, (string) $rec['secret']), $sig)) {
        relay_json(403, ['error' => 'unknown_server', 'message' => 'This server is not registered (the license was activated on another server, or reissued). Activate it again here.']);
    }
    // Only the server that activated the license last counts (a retired one stays retired even if a
    // request of it was running while the license was activated again).
    $idx = relay_license_index((string) $rec['key']);
    $cur = is_file($idx) ? json_decode((string) file_get_contents($idx), true) : null;
    if (!is_array($cur) || ($cur['sid'] ?? '') !== $sid) {
        @unlink(relay_storage('servers') . "/$sid.json");
        relay_json(403, ['error' => 'unknown_server', 'message' => 'This server is not registered (the license was activated on another server, or reissued). Activate it again here.']);
    }
    // The license is locked to the IP it was activated from, so a copied server secret is useless elsewhere.
    if ((relay_config()['lock_ip'] ?? true) && relay_ip() !== (string) $rec['ip']) {
        relay_json(403, ['error' => 'ip', 'message' => 'This license is registered to another IP address. Activate it again on this server.']);
    }
    return $rec;
}

/** At most $max requests an hour from one IP (against license key guessing). */
function relay_rate_limit(string $what, int $max): void
{
    $f = relay_storage('rate') . '/' . hash('sha256', $what . '|' . relay_ip()) . '.json';
    $now = time();
    $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    $hits = array_values(array_filter(is_array($d) ? $d : [], static fn ($t) => is_int($t) && $t > $now - 3600));
    if (count($hits) >= $max) {
        relay_json(429, ['error' => 'rate', 'message' => 'Too many attempts. Please wait an hour and try again.']);
    }
    $hits[] = $now;
    relay_write($f, $hits);
}

function relay_json(int $status, array $data): void
{
    http_response_code($status);
    relay_headers('application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

/** POST a form and return ['status' => int, 'body' => string], or null on a connection failure. */
function relay_post(string $url, array $fields, array $headers = []): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields, '', '&'),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/x-www-form-urlencoded', 'Expect:'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => !empty(relay_config()['allow_http']) ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($body) || strlen($body) > 1048576) {
        return null;
    }
    return ['status' => $status, 'body' => $body];
}

// ------------------------------------------------------------------ sign-in state and codes

/**
 * Sign-in state, minted by a registered server: <server id>.<nonce>.<mac>, where
 * mac = first 16 bytes of HMAC-SHA256(server secret, "gcb-state|<id>|<nonce>"). Returns the server id or null.
 * Servers older than 1.8.0 send <nonce>.<mac> signed with the shared "secret" (only while it is configured):
 * for those the result is ''.
 */
function relay_state_server($state): ?string
{
    if (!is_string($state)) {
        return null;
    }
    if (preg_match('/^([a-f0-9]{32})\.([A-Za-z0-9_-]{43})\.([A-Za-z0-9_-]{22})$/D', $state, $m)) {
        $rec = relay_server($m[1]);
        if ($rec === null) {
            return null;
        }
        $mac = b64u(substr(hash_hmac('sha256', 'gcb-state|' . $m[1] . '|' . $m[2], (string) $rec['secret'], true), 0, 16));
        return hash_equals($mac, $m[3]) ? $m[1] : null;
    }
    return relay_legacy_state_ok($state) ? '' : null;
}

function relay_legacy_state_ok($state): bool
{
    $secret = (string) (relay_config()['secret'] ?? '');
    if ($secret === '' || !is_string($state) || !preg_match('/^([A-Za-z0-9_-]{43})\.([A-Za-z0-9_-]{22})$/D', $state, $m)) {
        return false;
    }
    return hash_equals(b64u(substr(hash_hmac('sha256', 'gcb-state|' . $m[1], $secret, true), 0, 16)), $m[2]);
}

function relay_file(string $state): string
{
    return relay_storage() . '/' . hash('sha256', $state) . '.json';
}

/** Take the parked code of a state (once). Returns null while the customer has not signed in yet. */
function relay_claim(string $state): ?array
{
    $file = relay_file($state);
    // Rename first: if two requests race, only one gets the file.
    $claimed = $file . '.' . bin2hex(random_bytes(6)) . '.claimed';
    if (!is_file($file) || !@rename($file, $claimed)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($claimed), true);
    @unlink($claimed);
    if (!is_array($data) || (int) ($data['t'] ?? 0) < time() - RELAY_CODE_TTL) {
        return ['error' => 'expired'];
    }
    return $data;
}

function relay_cleanup(): void
{
    foreach (glob(relay_storage() . '/*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - RELAY_CODE_TTL) {
            @unlink($f);
        }
    }
    foreach (glob(relay_storage('rate') . '/*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - 3600) {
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

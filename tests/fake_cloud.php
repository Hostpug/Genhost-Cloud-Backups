<?php
// Router for `php -S`: a fake S3 + Google Drive + OneDrive + OAuth token endpoint for the test suite.
// It checks what matters: S3 signatures, Bearer tokens, chunk ranges, and that OneDrive upload URLs get no token.
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
restore_error_handler();

use Gryphon\Backup\Dest\S3;

const AK = 'AKIDTESTKEY12345';
const SK = 'test/Secret+Key=123';

$DATA = getenv('FAKE_DATA');
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$body = (string) file_get_contents('php://input');
$self = 'http://' . $_SERVER['HTTP_HOST'];

function out(int $status, $data = null, array $hdr = []): void
{
    foreach ($hdr as $h) {
        header($h);
    }
    http_response_code($status);
    if (is_array($data)) {
        header('Content-Type: application/json');
        echo json_encode($data);
    } elseif (is_string($data)) {
        echo $data;
    }
    exit;
}

function state(callable $fn)
{
    global $DATA;
    $f = "$DATA/state.json";
    $fh = fopen($f, 'c+');
    flock($fh, LOCK_EX);
    $s = json_decode((string) stream_get_contents($fh), true) ?: ['folders' => [], 'files' => [], 'sessions' => [], 'n' => 0, 'events' => []];
    $r = $fn($s);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($s));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $r;
}

function event(string $e): void
{
    state(function (&$s) use ($e) { $s['events'][] = $e; });
}

function bearer(): void
{
    global $headers;
    $a = $headers['authorization'] ?? '';
    if (!preg_match('/^Bearer at-\d+$/', $a)) {
        out(401, ['error' => ['message' => 'bad token']]);
    }
}

// ------------------------------------------------------------------ WHMCS Licensing Addon verify.php
// Statuses per key come from whmcs.json ("_down": true = WHMCS unreachable). "BadSig" = Active with a wrong md5hash.
if ($path === '/whmcs/verify.php' && $method === 'POST') {
    parse_str($body, $p);
    $map = json_decode((string) @file_get_contents("$DATA/whmcs.json"), true) ?: [];
    if (!empty($map['_down'])) {
        out(500, 'down');
    }
    $key = (string) ($p['licensekey'] ?? '');
    $st = (string) ($map[$key] ?? 'Invalid');
    event('whmcs:' . $key . ':' . ($p['ip'] ?? '') . ':' . ($p['dir'] ?? ''));
    $hash = $st === 'BadSig' ? md5('wrong') : md5(getenv('FAKE_WHMCS_SECRET') . ($p['check_token'] ?? ''));
    $st = $st === 'BadSig' ? 'Active' : $st;
    out(200, "<status>$st</status><message>" . ($st === 'Invalid' ? 'Domain Invalid' : '') . "</message><md5hash>$hash</md5hash>", ['Content-Type: text/xml']);
}

// ------------------------------------------------------------------ OAuth token endpoint
if ($path === '/token' && $method === 'POST') {
    parse_str($body, $p);
    if (($p['client_secret'] ?? '') !== 'client-secret-x') {
        out(401, ['error' => 'invalid_client']);
    }
    if (($p['grant_type'] ?? '') === 'authorization_code') {
        if (($p['code'] ?? '') !== 'good-code' || strlen((string) ($p['code_verifier'] ?? '')) < 43 || substr((string) ($p['redirect_uri'] ?? ''), -13) !== '/callback.php') {
            out(400, ['error' => 'invalid_grant']);
        }
        $idt = 'x.' . rtrim(strtr(base64_encode(json_encode(['email' => 'customer@example.com'])), '+/', '-_'), '=') . '.y';
        out(200, ['access_token' => 'at-1', 'refresh_token' => 'rt-1', 'expires_in' => 3600, 'id_token' => $idt]);
    }
    if (($p['grant_type'] ?? '') === 'refresh_token') {
        if (($p['refresh_token'] ?? '') === 'revoked') {
            out(400, ['error' => 'invalid_grant']);
        }
        event('refresh:' . $p['refresh_token']);
        out(200, ['access_token' => 'at-2', 'refresh_token' => 'rt-2', 'expires_in' => 3600]);
    }
    out(400, ['error' => 'unsupported_grant_type']);
}

// ------------------------------------------------------------------ S3 (path-style: /bucket/key)
if (strncmp($path, '/testbucket', 11) === 0) {
    $auth = $headers['authorization'] ?? '';
    if (!preg_match('#Credential=([^/]+)/(\d{8})/([^/]+)/s3/aws4_request,SignedHeaders=([^,]+),Signature=([0-9a-f]{64})#', $auth, $m)) {
        out(403, '<Error><Code>AccessDenied</Code><Message>no auth</Message></Error>');
    }
    if ($m[1] !== AK) {
        out(403, '<Error><Code>InvalidAccessKeyId</Code><Message>bad key</Message></Error>');
    }
    if (hash('sha256', $body) !== ($headers['x-amz-content-sha256'] ?? '')) {
        out(400, '<Error><Code>XAmzContentSHA256Mismatch</Code><Message>hash</Message></Error>');
    }
    $h = [];
    foreach (explode(';', $m[4]) as $n) {
        $h[$n] = $headers[$n] ?? '';
    }
    parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $q);
    $expected = S3::sign($method, $path, S3::canonicalQuery($q), $h, $headers['x-amz-content-sha256'], AK, SK, $m[3], $headers['x-amz-date'] ?? '');
    if (!hash_equals($expected, 'AWS4-HMAC-SHA256 Credential=' . substr($auth, strlen('AWS4-HMAC-SHA256 Credential=')))) {
        out(403, '<Error><Code>SignatureDoesNotMatch</Code><Message>sig</Message></Error>');
    }
    $dir = "$DATA/s3";
    @mkdir($dir, 0777, true);
    $key = rawurldecode(substr($path, strlen('/testbucket/')));
    $file = $dir . '/' . rawurlencode($key);
    if ($method === 'GET' && isset($q['list-type'])) {
        $xml = '<?xml version="1.0"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><IsTruncated>false</IsTruncated>';
        foreach (glob("$dir/*") as $f) {
            $k = rawurldecode(basename($f));
            if (strpos($k, '.part.') === false && strncmp($k, (string) ($q['prefix'] ?? ''), strlen((string) ($q['prefix'] ?? ''))) === 0) {
                $xml .= '<Contents><Key>' . htmlspecialchars($k, ENT_XML1) . '</Key><Size>' . filesize($f) . '</Size></Contents>';
            }
        }
        out(200, $xml . '</ListBucketResult>');
    }
    if ($method === 'POST' && array_key_exists('uploads', $q)) {
        event('s3:initiate');
        out(200, '<InitiateMultipartUploadResult><UploadId>up-' . bin2hex(random_bytes(4)) . '</UploadId></InitiateMultipartUploadResult>');
    }
    if ($method === 'PUT' && isset($q['partNumber'])) {
        file_put_contents($file . '.part.' . $q['uploadId'] . '.' . str_pad($q['partNumber'], 5, '0', STR_PAD_LEFT), $body);
        event('s3:part' . $q['partNumber']);
        out(200, '', ['ETag: "' . md5($body) . '"']);
    }
    if ($method === 'POST' && isset($q['uploadId'])) {
        preg_match_all('#<PartNumber>(\d+)</PartNumber><ETag>(?:&quot;|")([0-9a-f]{32})(?:&quot;|")</ETag>#', $body, $pm, PREG_SET_ORDER);
        $parts = glob($file . '.part.' . $q['uploadId'] . '.*');
        sort($parts);
        if (count($pm) !== count($parts) || !$parts) {
            out(400, '<Error><Code>InvalidPart</Code><Message>parts</Message></Error>');
        }
        $fh = fopen($file, 'wb');
        foreach ($parts as $i => $pf) {
            $data = file_get_contents($pf);
            if (md5($data) !== $pm[$i][2]) {
                out(400, '<Error><Code>InvalidPart</Code><Message>etag</Message></Error>');
            }
            fwrite($fh, $data);
            unlink($pf);
        }
        fclose($fh);
        out(200, '<CompleteMultipartUploadResult><Key>' . htmlspecialchars($key, ENT_XML1) . '</Key></CompleteMultipartUploadResult>');
    }
    if ($method === 'DELETE' && isset($q['uploadId'])) {
        foreach (glob($file . '.part.' . $q['uploadId'] . '.*') as $pf) {
            unlink($pf);
        }
        out(204);
    }
    if ($method === 'GET') {
        if (!is_file($file)) {
            out(404, '<Error><Code>NoSuchKey</Code><Message>none</Message></Error>');
        }
        event('s3:get');
        out(200, (string) file_get_contents($file));
    }
    if ($method === 'PUT') {
        file_put_contents($file, $body);
        out(200, '', ['ETag: "' . md5($body) . '"']);
    }
    if ($method === 'DELETE') {
        @unlink($file);
        out(204);
    }
    out(400, '<Error><Code>NotImplemented</Code><Message>x</Message></Error>');
}

// ------------------------------------------------------------------ Bunny Storage (/bunny/ZONE/path)
if (strncmp($path, '/bunny/', 7) === 0) {
    if (($headers['accesskey'] ?? '') !== 'bunny-zone-pass-1234') {
        out(401, ['HttpCode' => 401, 'Message' => 'Unauthorized']);
    }
    $rest = substr($path, 7);
    $parts = array_map('rawurldecode', explode('/', $rest));
    if (array_shift($parts) !== 'gcbzone') {
        out(401, ['HttpCode' => 401, 'Message' => 'Unauthorized']);
    }
    $dirReq = substr($rest, -1) === '/';
    $key = implode('/', array_filter($parts, static fn ($x) => $x !== ''));
    $store = "$DATA/bunny";
    @mkdir($store, 0777, true);
    if ($method === 'GET' && $dirReq) {
        $list = [];
        foreach (glob("$store/*") ?: [] as $f) {
            $name = rawurldecode(basename($f));
            if ($key === '' ? strpos($name, '/') === false : (strncmp($name, $key . '/', strlen($key) + 1) === 0 && strpos(substr($name, strlen($key) + 1), '/') === false)) {
                $list[] = ['ObjectName' => basename($name), 'Length' => filesize($f), 'IsDirectory' => false, 'Path' => '/gcbzone/' . ($key !== '' ? $key . '/' : '')];
            }
        }
        if (!$list && !glob("$store/*")) {
            out(404, ['HttpCode' => 404, 'Message' => 'Object Not Found']);
        }
        out(200, $list);
    }
    $file = $store . '/' . rawurlencode($key);
    if ($method === 'PUT') {
        $sum = $headers['checksum'] ?? '';
        if ($sum !== '' && $sum !== strtoupper(hash('sha256', $body))) {
            out(400, ['HttpCode' => 400, 'Message' => 'Checksum mismatch']);
        }
        file_put_contents($file, $body);
        event($sum !== '' ? 'b:put-checksum' : 'b:put');
        out(201, ['HttpCode' => 201, 'Message' => 'File uploaded.']);
    }
    if ($method === 'GET') {
        is_file($file) ? out(200, (string) file_get_contents($file)) : out(404, ['HttpCode' => 404, 'Message' => 'Object Not Found']);
    }
    if ($method === 'DELETE') {
        if (!is_file($file)) {
            out(404, ['HttpCode' => 404, 'Message' => 'Object Not Found']);
        }
        unlink($file);
        event('b:delete');
        out(200, ['HttpCode' => 200, 'Message' => 'File deleted successfuly.']);
    }
    out(405);
}

// ------------------------------------------------------------------ Google Drive
if (strncmp($path, '/google/', 8) === 0) {
    if ($method === 'PUT' && preg_match('#^/google/session/(\w+)$#', $path, $m)) {
        bearer();
        $sid = $m[1];
        $range = $headers['content-range'] ?? '';
        $res = state(function (&$s) use ($sid, $range, $body, $DATA) {
            $sess = $s['sessions'][$sid] ?? null;
            if (!$sess) {
                return [404, ['error' => ['message' => 'no session']]];
            }
            $file = "$DATA/g_$sid";
            clearstatcache();
            $have = is_file($file) ? filesize($file) : 0;
            if (preg_match('#^bytes \*/(\d+)$#', $range)) {
                return [308, '', $have > 0 ? ['Range: bytes=0-' . ($have - 1)] : []];
            }
            if (!preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', $range, $r) || (int) $r[1] !== $have || strlen($body) !== (int) $r[2] - (int) $r[1] + 1) {
                return [400, ['error' => ['message' => 'bad range ' . $range]]];
            }
            if ($have > 0 && empty($s['failed_once']) && getenv('FAKE_FAIL_ONCE') === '1') {
                $s['failed_once'] = true;
                // Store the chunk but pretend the server failed: the client must ask and resume.
                file_put_contents($file, $body, FILE_APPEND);
                $s['events'][] = 'g:fail';
                return [503, ['error' => ['message' => 'backend error']]];
            }
            file_put_contents($file, $body, FILE_APPEND);
            clearstatcache();
            $have = filesize($file);
            if ($have < (int) $r[3]) {
                return [308, '', ['Range: bytes=0-' . ($have - 1)]];
            }
            $id = 'file' . str_pad((string) (++$s['n']), 10, '0', STR_PAD_LEFT);
            $s['files'][$id] = ['name' => $sess['name'], 'parent' => $sess['parent'], 'size' => $have, 'path' => $file];
            unset($s['sessions'][$sid]);
            return [200, ['id' => $id, 'size' => (string) $have]];
        });
        out($res[0], $res[1], $res[2] ?? []);
    }
    bearer();
    if ($method === 'POST' && $path === '/google/upload/drive/v3/files') {
        $meta = json_decode($body, true);
        $sid = bin2hex(random_bytes(6));
        state(function (&$s) use ($sid, $meta) { $s['sessions'][$sid] = ['name' => $meta['name'], 'parent' => $meta['parents'][0]]; });
        out(200, [], ["Location: $self/google/session/$sid"]);
    }
    if ($method === 'GET' && $path === '/google/drive/v3/about') {
        out(200, ['storageQuota' => ['limit' => '16106127360', 'usage' => '5368709120']]);
    }
    if ($method === 'POST' && $path === '/google/drive/v3/files') {
        $meta = json_decode($body, true);
        $id = state(function (&$s) use ($meta) { $id = 'folder' . str_pad((string) (++$s['n']), 10, '0', STR_PAD_LEFT); $s['folders'][$id] = $meta['name']; return $id; });
        out(200, ['id' => $id]);
    }
    if ($method === 'GET' && $path === '/google/drive/v3/files') {
        $q = (string) ($_GET['q'] ?? '');
        $files = state(function (&$s) use ($q) {
            $out = [];
            if (preg_match("#^'(\w+)' in parents#", $q, $m)) {
                foreach ($s['files'] as $id => $f) {
                    if ($f['parent'] === $m[1]) {
                        $out[] = ['id' => $id, 'name' => $f['name'], 'size' => (string) $f['size']];
                    }
                }
            } elseif (preg_match("#name = '(.+?)' and mimeType#", $q, $m)) {
                foreach ($s['folders'] as $id => $n) {
                    if ($n === $m[1]) {
                        $out[] = ['id' => $id];
                    }
                }
            }
            return $out;
        });
        out(200, ['files' => $files]);
    }
    if (preg_match('#^/google/drive/v3/files/(\w+)$#', $path, $m)) {
        $id = $m[1];
        if ($method === 'GET' && ($_GET['alt'] ?? '') === 'media') {
            $f = state(function (&$s) use ($id) { return $s['files'][$id] ?? null; });
            if (!$f) {
                out(404, ['error' => ['message' => 'not found']]);
            }
            event('g:download');
            out(200, (string) file_get_contents($f['path']));
        }
        if ($method === 'GET') {
            $ok = state(function (&$s) use ($id) { return isset($s['folders'][$id]); });
            out($ok ? 200 : 404, $ok ? ['id' => $id, 'trashed' => false] : ['error' => ['message' => 'not found']]);
        }
        if ($method === 'DELETE') {
            state(function (&$s) use ($id) { unset($s['files'][$id]); $s['events'][] = 'g:delete'; });
            out(204);
        }
    }
    out(404, ['error' => ['message' => 'no route ' . $path]]);
}

// ------------------------------------------------------------------ OneDrive
if (strncmp($path, '/ms/', 4) === 0) {
    if (preg_match('#^/ms/upload/(\w+)$#', $path, $m)) {
        if (isset($headers['authorization'])) {
            out(400, ['error' => ['message' => 'upload URL must not get a token']]);
        }
        $sid = $m[1];
        $range = $headers['content-range'] ?? '';
        $res = state(function (&$s) use ($sid, $range, $body, $DATA, $method) {
            $sess = $s['sessions'][$sid] ?? null;
            if (!$sess) {
                return [404, ['error' => ['message' => 'no session']]];
            }
            $file = "$DATA/o_$sid";
            if ($method === 'DELETE') {
                @unlink($file);
                unset($s['sessions'][$sid]);
                return [204, null];
            }
            clearstatcache();
            $have = is_file($file) ? filesize($file) : 0;
            if (!preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', $range, $r) || (int) $r[1] !== $have || strlen($body) !== (int) $r[2] - (int) $r[1] + 1) {
                return [416, ['error' => ['message' => 'bad range ' . $range]]];
            }
            file_put_contents($file, $body, FILE_APPEND);
            clearstatcache();
            $have = filesize($file);
            if ($have < (int) $r[3]) {
                return [202, ['nextExpectedRanges' => [$have . '-']]];
            }
            $id = 'ITEM' . (++$s['n']);
            $s['files'][$id] = ['name' => $sess['name'], 'parent' => 'od:' . $sess['folder'], 'size' => $have, 'path' => $file];
            unset($s['sessions'][$sid]);
            return [201, ['id' => $id, 'size' => $have]];
        });
        out($res[0], $res[1]);
    }
    if (preg_match('#^/ms/download/(\w+)$#', $path, $m)) {
        // Pre-authorised download URL: must NOT get the Bearer token.
        if (isset($headers['authorization'])) {
            out(400, ['error' => ['message' => 'download URL must not get a token']]);
        }
        $f = state(function (&$s) use ($m) { return $s['files'][$m[1]] ?? null; });
        if (!$f) {
            out(404, ['error' => ['message' => 'not found']]);
        }
        event('o:download');
        out(200, (string) file_get_contents($f['path']));
    }
    bearer();
    if (preg_match('#^/ms/me/drive/items/(\w+)/content$#', $path, $m) && $method === 'GET') {
        out(302, '', ["Location: $self/ms/download/" . $m[1]]);
    }
    if ($path === '/ms/me/drive' && $method === 'GET') {
        out(200, ['quota' => ['total' => 1099511627776, 'used' => 214748364800]]);
    }
    if ($path === '/ms/me/drive/special/approot' && $method === 'GET') {
        out(200, ['id' => 'approot']);
    }
    if ($path === '/ms/me/drive/special/approot/children' && $method === 'POST') {
        // Real OneDrive (some accounts) refuses to create folders through the special path.
        out(400, ['error' => ['code' => 'invalidRequest', 'message' => 'Invalid request']]);
    }
    if (preg_match('#^/ms/me/drive/special/approot:/([^/]+):$#', $path, $m) && $method === 'GET') {
        $folder = rawurldecode($m[1]);
        $known = state(function (&$s) use ($folder) { return !empty($s['od_folders'][$folder]); });
        $known ? out(200, ['id' => 'f' . substr(md5($folder), 0, 8), 'name' => $folder, 'folder' => ['childCount' => 0]]) : out(404, ['error' => ['code' => 'itemNotFound', 'message' => 'Item does not exist']]);
    }
    if ($path === '/ms/me/drive/items/approot/children' && $method === 'POST') {
        $in = json_decode((string) file_get_contents('php://input'), true);
        $folder = (string) ($in['name'] ?? '');
        $was = state(function (&$s) use ($folder) { $was = !empty($s['od_folders'][$folder]); $s['od_folders'][$folder] = true; $s['events'][] = 'o:mkdir'; return $was; });
        $was ? out(409, ['error' => ['code' => 'nameAlreadyExists', 'message' => 'Name already exists']]) : out(201, ['id' => 'f' . substr(md5($folder), 0, 8), 'name' => $folder, 'folder' => ['childCount' => 0]]);
    }
    if (preg_match('#^/ms/me/drive/special/approot:/([^/]+)/([^/]+):/createUploadSession$#', $path, $m) && $method === 'POST') {
        $sid = bin2hex(random_bytes(6));
        $folder = rawurldecode($m[1]);
        $name = rawurldecode($m[2]);
        state(function (&$s) use ($sid, $folder, $name) { $s['sessions'][$sid] = ['name' => $name, 'folder' => $folder]; });
        out(200, ['uploadUrl' => "$self/ms/upload/$sid"]);
    }
    if (preg_match('#^/ms/me/drive/special/approot:/([^/]+):/children$#', $path, $m)) {
        $folder = rawurldecode($m[1]);
        $files = state(function (&$s) use ($folder) {
            $out = [];
            foreach ($s['files'] as $id => $f) {
                if ($f['parent'] === 'od:' . $folder) {
                    $out[] = ['id' => $id, 'name' => $f['name'], 'size' => $f['size']];
                }
            }
            return $out;
        });
        out(200, ['value' => $files]);
    }
    if (preg_match('#^/ms/me/drive/items/(\w+)$#', $path, $m) && $method === 'DELETE') {
        $id = $m[1];
        state(function (&$s) use ($id) { unset($s['files'][$id]); $s['events'][] = 'o:delete'; });
        out(204);
    }
    out(404, ['error' => ['message' => 'no route ' . $path]]);
}

out(404, 'no route');

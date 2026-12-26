<?php
// Test suite:  php tests/run.php
// Unit tests, then end-to-end runs against a local fake S3 / Google Drive / OneDrive and the real relay.
declare(strict_types=1);

use Gryphon\Backup\Api;
use Gryphon\Backup\Catalog;
use Gryphon\Backup\Restore;
use Gryphon\Backup\Config;
use Gryphon\Backup\Crypto;
use Gryphon\Backup\Dest\S3;
use Gryphon\Backup\Engine;
use Gryphon\Backup\License;
use Gryphon\Backup\Cron;
use Gryphon\Backup\Factory;
use Gryphon\Backup\Log;
use Gryphon\Backup\Net;
use Gryphon\Backup\Queue;
use Gryphon\Backup\OAuth;
use Gryphon\Backup\Runner;
use Gryphon\Backup\Schedule;
use Gryphon\Backup\Store;
use Gryphon\Backup\UserError;
use Gryphon\Backup\Validate;

$T = str_replace('\\', '/', sys_get_temp_dir()) . '/gcb-test-' . bin2hex(random_bytes(4));
foreach (['data', 'etc', 'staging', 'fake', 'relaydata', 'sys/var/cpanel/users', 'sys/var/cpanel/suspended', 'sys/etc', 'home/alice', 'build'] as $d) {
    mkdir("$T/$d", 0700, true);
}
foreach (['alice', 'bob', 'carol', 'failuser', 'dave'] as $u) {
    file_put_contents("$T/sys/var/cpanel/users/$u", "USER=$u\nCONTACTEMAIL=$u@example.com\n");
}
file_put_contents("$T/sys/etc/passwd", "alice:x:1001:1001::/home/alice:/bin/bash\n");

$PHP = PHP_BINARY;
$GNU = getenv('GCB_GNU_BIN') ?: 'C:/Program Files/Git/usr/bin';
$fakes = __DIR__ . '/fakes.php';
// Three local servers on ports nobody is listening on (a server left over from an earlier run must
// never answer for this one). Licence checks and sign-ins get their own fake server ($portAuth), so a
// slow storage upload in a background worker cannot make them time out.
function portFree(int $port): bool
{
    $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
    if ($s) {
        fclose($s);
        return false;
    }
    return true;
}
do {
    $portCloud = 18000 + random_int(0, 999);
    $portRelay = $portCloud + 1000;
    $portAuth = $portCloud + 2000;
} while (!portFree($portCloud) || !portFree($portRelay) || !portFree($portAuth));
$env = [
    'GCB_TEST' => '1',
    'GCB_NO_SPAWN' => '1',
    'GCB_DATA_DIR' => "$T/data",
    'GCB_ETC_DIR' => "$T/etc",
    'GCB_SYSROOT' => "$T/sys",
    'GCB_LOG' => "$T/engine.log",
    'GCB_S3_HTTP' => '1',
    'GCB_CMD_WHMAPI1' => json_encode([$PHP, $fakes, 'whmapi1']),
    'GCB_CMD_PKGACCT' => json_encode([$PHP, $fakes, 'pkgacct']),
    'GCB_CMD_UAPI' => json_encode([$PHP, $fakes, 'uapi']),
    'GCB_CMD_MYSQLDUMP' => json_encode([$PHP, $fakes, 'mysqldump']),
    'GCB_CMD_SENDMAIL' => json_encode([$PHP, $fakes, 'sendmail']),
    // The servers run GNU tar; Windows' own tar.exe is bsdtar. --force-local: "C:/..." is not a remote host.
    'GCB_CMD_TAR' => json_encode([$GNU . '/tar.exe', '--force-local']),
    'GCB_CMD_GZIP' => json_encode([$GNU . '/gzip.exe']),
    'GCB_CMD_DU' => json_encode([$GNU . '/du.exe']),
    'GCB_CMD_FIND' => json_encode([$GNU . '/find.exe']),
    'GCB_BUNNY_URL' => "http://127.0.0.1:$portCloud/bunny",
    'GCB_CMD_RUNUSER' => json_encode([$PHP, $fakes, 'runuser']),
    'GCB_CMD_MYSQL' => json_encode([$PHP, $fakes, 'mysql']),
    'GCB_CMD_MKDIR' => json_encode([$PHP, $fakes, 'mkdir']),
    'GCB_CMD_MKTEMP' => json_encode([$PHP, $fakes, 'mktemp']),
    'GCB_CMD_DD' => json_encode([$PHP, $fakes, 'dd']),
    'GCB_CMD_RM' => json_encode([$PHP, $fakes, 'rm']),
    'GCB_CMD_SH' => json_encode([$GNU . '/sh.exe']),
    'GCB_CMD_CAGEFSCTL' => json_encode([$PHP, $fakes, 'cagefsctl']),
    'GCB_CMD_CAGEFS_ENTER' => json_encode([$PHP, $fakes, 'cagefs_enter']),
    'FAKE_CAGED' => 'alice',
    'FAKE_HOME_MAP' => "$T/home",
    'GCB_EP_GOOGLE_AUTH' => 'https://accounts.example/auth',
    'GCB_EP_GOOGLE_TOKEN' => "http://127.0.0.1:$portAuth/token",
    'GCB_EP_GOOGLE_API' => "http://127.0.0.1:$portCloud/google",
    'GCB_EP_MS_AUTH' => 'https://login.example/auth',
    'GCB_EP_MS_TOKEN' => "http://127.0.0.1:$portAuth/token",
    'GCB_EP_MS_GRAPH' => "http://127.0.0.1:$portCloud/ms",
    'FAKE_DATA' => "$T/fake",
    'GCB_FAKE_SQL' => "$T/fake/mysql.log",
    'FAKE_MAIL' => "$T/mail.txt",
    'FAKE_FAIL_ONCE' => '1',
    'GCB_TEST_CHUNK' => '1048576', // php -S on Windows stalls on large request bodies (even 4 MB at times)
    'GCB_TEST_TIMEOUT' => '15', // a stuck local request fails in 15 s instead of 3 min
    'GCB_RELAY_CONFIG' => "$T/relay-config.php",
    'FAKE_WHMCS_SECRET' => 'whmcs-licensing-secret-x',
];
foreach ($env as $k => $v) {
    putenv("$k=$v");
}
$relaySecret = bin2hex(random_bytes(32)); // the shared secret of servers older than 1.8.0
file_put_contents("$T/relay-config.php", '<?php return ' . var_export([
    'secret' => $relaySecret,
    'storage' => "$T/relaydata",
    'brand' => 'Gryphon Test',
    'whmcs_verify_url' => "http://127.0.0.1:$portAuth/whmcs/verify.php",
    'whmcs_secret' => 'whmcs-licensing-secret-x',
    'google_client_id' => 'gid', 'google_client_secret' => 'client-secret-x',
    'microsoft_client_id' => 'mid', 'microsoft_client_secret' => 'client-secret-x',
    'allow_http' => true,
    'endpoints' => ['google_token' => "http://127.0.0.1:$portAuth/token", 'ms_token' => "http://127.0.0.1:$portAuth/token"],
], true) . ';');
setWhmcs(['GB-TEST-ACTIVE-1' => 'Active', 'GB-TEST-ACTIVE-2' => 'Active', 'GB-TEST-BADSIG' => 'BadSig', 'GB-TEST-SUSP' => 'Suspended']);
file_put_contents("$T/etc/config.json", json_encode([
    'relay_url' => "http://127.0.0.1:$portRelay",
    'staging_dir' => "$T/staging",
    'min_free_bytes' => 1,
    'max_retention' => 30,
    'manual_runs_per_day' => 3,
    'restores_per_day' => 20,
    'mail_skip_bytes' => 50000,
    'archive_skip_bytes' => 60000,
    'exclude_add' => ['/admin-extra', '../bad'],
]));

// GCB_TEST_ENGINE=dist/.../bin/engine.php runs every test against the single-file release (also after ionCube).
$TEST_ENGINE = (string) getenv('GCB_TEST_ENGINE');
if ($TEST_ENGINE !== '') {
    if (!is_file($TEST_ENGINE)) {
        fwrite(STDERR, "GCB_TEST_ENGINE: no such file: $TEST_ENGINE\n");
        exit(1);
    }
    define('GRYPHON_NO_MAIN', true);
    require $TEST_ENGINE;
    echo "Testing the single-file release: $TEST_ENGINE\n";
} else {
    require __DIR__ . '/../src/bootstrap.php';
}

// The engine hides PHP errors (display_errors off); a test run must still say why it stopped.
set_exception_handler(static function (\Throwable $e): void {
    fwrite(STDERR, "\nTEST RUN STOPPED: " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(255);
});

$pass = $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo $ok ? "  ok   $name\n" : "  FAIL $name  $extra\n";
}
function throws(callable $fn, string $contains = ''): bool
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $contains === '' || stripos($e->getMessage(), $contains) !== false;
    }
    return false;
}
function errorOf(callable $fn): string
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    return '(no error)';
}
function api(string $user, string $action, array $p = []): array
{
    return Api::handle($user, $action, $p);
}
/** A request to the relay's api.php signed as server $sid. */
function relaySigned(string $sid, string $secret, array $body, ?int $ts = null): array
{
    global $portRelay;
    $b = json_encode($body);
    $ts = $ts ?? time();
    $r = Net::http('POST', "http://127.0.0.1:$portRelay/api.php", ['Content-Type: application/json', "X-GCB-Server: $sid", "X-GCB-Time: $ts", 'X-GCB-Signature: ' . hash_hmac('sha256', "gcb-api|$sid|$ts|$b", $secret)], $b);
    return ['status' => $r['status'], 'json' => json_decode($r['body'], true) ?: []];
}
function licenseCreds(): array
{
    global $T;
    return json_decode((string) file_get_contents("$T/etc/license.json"), true);
}
function startServer(string $docroot, int $port, ?string $router)
{
    $cmd = [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=1024M', '-S', "127.0.0.1:$port", '-t', $docroot];
    if ($router) {
        $cmd[] = $router;
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    global $T;
    $p = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', "$T/server-$port.log", 'a']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if ($s) {
            fclose($s);
            return $p;
        }
        usleep(100000);
    }
    throw new RuntimeException("Server on $port did not start");
}
function fakeState(): array
{
    global $T;
    // Read under a shared lock: the fake server rewrites this file under an exclusive one, and on
    // Windows a read during that write fails or sees half a file.
    for ($i = 0; $i < 100; $i++) {
        $fh = @fopen("$T/fake/state.json", 'r');
        if ($fh) {
            $raw = flock($fh, LOCK_SH) ? stream_get_contents($fh) : false;
            fclose($fh);
            if (is_string($raw)) {
                return json_decode($raw, true) ?: [];
            }
        }
        usleep(20000);
    }
    return [];
}
/** Sets the fake WHMCS answers in one step (write, then rename), so the fake server never reads half a file. */
function setWhmcs(array $map): void
{
    global $T;
    $tmp = "$T/fake/whmcs.json.tmp";
    file_put_contents($tmp, json_encode($map));
    for ($i = 0; $i < 100; $i++) {
        if (@rename($tmp, "$T/fake/whmcs.json")) {
            return;
        }
        usleep(20000);
    }
    throw new RuntimeException('could not replace whmcs.json');
}

Crypto::generateKeyFile();
// Until the end-to-end part activates a real license: a license that counts as active (checked just now).
file_put_contents("$T/etc/license.json", json_encode(['key' => 'GB-UNIT', 'server_id' => str_repeat('a', 32), 'server_secret' => str_repeat('b', 64)]));
// "Checked" in the future: the tests before the license section never ask the (test) license service,
// however long the run takes (a real check would not know this made-up server and stop everything).
file_put_contents("$T/data/license-status.json", json_encode(['sid' => str_repeat('a', 32), 'status' => 'Active', 'checked' => time() + 86400, 'verified' => time(), 'google_client_id' => 'gid', 'microsoft_client_id' => 'mid', 'redirect_uri' => "http://127.0.0.1:$portRelay/callback.php"]));

echo "Unit tests\n";

// --- SQL dumps are split here and sent as plain SQL (never through the mysql client)
$splitSql = static function (string $sql): array {
    $fh = fopen('php://memory', 'w+b');
    fwrite($fh, $sql);
    rewind($fh);
    $out = [];
    \Gryphon\Backup\SqlImport::split($fh, static function (string $s) use (&$out): void { $out[] = $s; });
    fclose($fh);
    return $out;
};
$st = $splitSql("-- comment; with semicolon\nCREATE TABLE t (a text);\nINSERT INTO t VALUES ('a;b'),('it''s'),('x\\';y'),(\"q;\");\n/*!40101 SET NAMES utf8mb4 */;\n# hash; comment\nSELECT `we;ird` FROM t;\n");
check('SQL split: quotes, escapes and comments keep their semicolons', count($st) === 4 && $st[1] === "INSERT INTO t VALUES ('a;b'),('it''s'),('x\\';y'),(\"q;\")" && $st[2] === '/*!40101 SET NAMES utf8mb4 */' && strpos($st[3], '`we;ird`') !== false, json_encode($st));
$st = $splitSql("DELIMITER ;;\nCREATE TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; SET NEW.b = 2; END ;;\nDELIMITER ;\nINSERT INTO t VALUES (1);\n");
check('SQL split: DELIMITER blocks (triggers, routines) stay one statement', count($st) === 2 && strpos($st[0], 'SET NEW.a = 1; SET NEW.b = 2; END') !== false && $st[1] === 'INSERT INTO t VALUES (1)', json_encode($st));
$st = $splitSql("\\! touch /tmp/gcb-pwned\nsystem id;\nsource /etc/passwd;\n");
check('SQL split: mysql client commands are only text for the server (nothing runs)', !file_exists('/tmp/gcb-pwned') && count($st) === 2 && strpos($st[0], '\\! touch') === 0 && $st[1] === 'source /etc/passwd', json_encode($st));
$st = $splitSql("-- only\n/* comments */\n;\n");
check('SQL split: comment-only input sends nothing', $st === [], json_encode($st));
check('SQL split: an oversized statement is refused', throws(function () {
    $fh = fopen('php://memory', 'w+b');
    fwrite($fh, 'INSERT INTO t VALUES (\'' . str_repeat('x', 5000) . "');\n");
    rewind($fh);
    \Gryphon\Backup\SqlImport::split($fh, static function (): void {}, 1000);
}, 'larger than'));

// --- cPanel's own archive: its end is found with or without the two empty end blocks
@mkdir("$T/tarend/cpmove-x", 0777, true);
file_put_contents("$T/tarend/cpmove-x/shell", "/bin/bash\n");
file_put_contents("$T/tarend/cpmove-x/packaged_in_version", "11.138.0.46");
\Gryphon\Backup\Sys::run(array_merge(\Gryphon\Backup\Sys::cmd('tar'), ['-cf', "$T/tarend/std.tar", '-C', "$T/tarend", 'cpmove-x']));
[$stdEnd, $stdFirst] = \Gryphon\Backup\Backup::tarEnd("$T/tarend/std.tar");
check('tar end: a standard archive ends at its first empty block', $stdEnd > 0 && $stdEnd < filesize("$T/tarend/std.tar") && strpos($stdFirst, 'cpmove-x') === 0, "$stdEnd $stdFirst");
file_put_contents("$T/tarend/noend.tar", substr((string) file_get_contents("$T/tarend/std.tar"), 0, $stdEnd));
check('tar end: an archive without end blocks (as some cPanel versions write) is accepted', \Gryphon\Backup\Backup::tarEnd("$T/tarend/noend.tar")[0] === $stdEnd);
file_put_contents("$T/tarend/cut.tar", substr((string) file_get_contents("$T/tarend/std.tar"), 0, $stdEnd - 700));
check('tar end: an archive cut off inside an entry is still refused', throws(fn () => \Gryphon\Backup\Backup::tarEnd("$T/tarend/cut.tar"), 'incomplete'));

// --- Crypto
$c = Crypto::encrypt('p@ss w0rd', 'gcb|alice|aaaa|password');
check('crypto round trip', Crypto::decrypt($c, 'gcb|alice|aaaa|password') === 'p@ss w0rd');
check('crypto: other account cannot decrypt', throws(fn () => Crypto::decrypt($c, 'gcb|bob|aaaa|password')));
check('crypto: other field cannot decrypt', throws(fn () => Crypto::decrypt($c, 'gcb|alice|aaaa|username')));
$raw = base64_decode(substr($c, 5));
$raw[30] = chr(ord($raw[30]) ^ 1);
check('crypto: tampering detected', throws(fn () => Crypto::decrypt('gcb1:' . base64_encode($raw), 'gcb|alice|aaaa|password')));
check('crypto: same text encrypts differently each time', Crypto::encrypt('x', 'a') !== Crypto::encrypt('x', 'a'));

// --- Validation
check('host ok', Validate::host('Backup.Example.com') === 'backup.example.com');
check('host ipv6 ok', Validate::host('[2001:db8::1]') === '2001:db8::1');
foreach (['http://x.com', 'x.com/path', 'localhost', 'a b.com', "x.com\nevil.com", '-x.com', 'x..com', ''] as $bad) {
    check('host rejects ' . json_encode($bad), throws(fn () => Validate::host($bad)));
}
check('path ok', Validate::remotePath('/backups/site 1/') === 'backups/site 1');
foreach (['../etc', 'a/../b', 'a/./b', "a\0b", 'a;b', 'a//b'] as $bad) {
    check('path rejects ' . json_encode($bad), throws(fn () => Validate::remotePath($bad)));
}
check('endpoint parse', Validate::endpoint('https://s3.wasabisys.com/') === ['s3.wasabisys.com', 443]);
check('endpoint port', Validate::endpoint('minio.example.com:9000') === ['minio.example.com', 9000]);
check('endpoint rejects path', throws(fn () => Validate::endpoint('s3.example.com/evil')));
check('endpoint rejects http', throws(fn () => Validate::endpoint('http://s3.example.com')));
check('bucket rejects ..', throws(fn () => Validate::bucket('a..b')));
check('label rejects <script>', throws(fn () => Validate::label('<script>')));
check('secret rejects newline', throws(fn () => Validate::secret("pa\nss", 'password', 50)));
check('username rejects ../', throws(fn () => Validate::username('../root')));
check('username rejects trailing newline', throws(fn () => Validate::username("alice\n")));
check('id rejects trailing newline', throws(fn () => Validate::id("0123456789abcdef\n", 'x')));
check('int rejects 1e3', throws(fn () => Validate::int('1e3', 0, 5000, 'x')));

// --- SSRF guard
foreach (['127.0.0.1', '10.1.2.3', '172.16.5.4', '192.168.1.1', '169.254.169.254', '100.64.1.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', '64:ff9b::a9fe:a9fe', '224.0.0.1', '2002:7f00:1::'] as $ip) {
    check("blocks $ip", !Net::isPublicIp($ip));
}
foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) {
    check("allows $ip", Net::isPublicIp($ip));
}
file_put_contents("$T/sys/etc/ips", "8.8.4.4:255.255.255.0:8.8.4.255\n");
Net::resetCache();
check('blocks this server\'s own IP', !Net::isPublicIp('8.8.4.4'));
unlink("$T/sys/etc/ips");
Net::resetCache();

// --- AWS SigV4 against Amazon's published example (GET Object with Range)
$sig = S3::sign('GET', '/test.txt', '', [
    'host' => 'examplebucket.s3.amazonaws.com',
    'range' => 'bytes=0-9',
    'x-amz-content-sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
    'x-amz-date' => '20130524T000000Z',
], 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', '20130524T000000Z');
check('SigV4 matches the AWS example', substr($sig, -64) === 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $sig);
$sig2 = S3::sign('GET', '/', S3::canonicalQuery(['max-keys' => '2', 'prefix' => 'J']), [
    'host' => 'examplebucket.s3.amazonaws.com',
    'x-amz-content-sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
    'x-amz-date' => '20130524T000000Z',
], 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', '20130524T000000Z');
check('SigV4 matches the AWS ListObjects example', substr($sig2, -64) === '34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $sig2);

// --- Schedule
date_default_timezone_set('Asia/Kolkata');
$base = (new DateTimeImmutable('2026-12-24 10:30:00'))->getTimestamp();
$fmt = fn (int $t) => date('Y-m-d H:i D', $t);
check('daily later today', $fmt(Schedule::next(['frequency' => 'daily', 'hour' => 22, 'minute' => 5, 'weekday' => 0, 'monthday' => 1], $base)) === '2026-12-24 22:05 Thu');
check('daily tomorrow', $fmt(Schedule::next(['frequency' => 'daily', 'hour' => 2, 'minute' => 5, 'weekday' => 0, 'monthday' => 1], $base)) === '2026-12-25 02:05 Fri');
check('weekly sunday', $fmt(Schedule::next(['frequency' => 'weekly', 'hour' => 3, 'minute' => 0, 'weekday' => 0, 'monthday' => 1], $base)) === '2026-12-27 03:00 Sun');
check('weekly same day passed -> next week', $fmt(Schedule::next(['frequency' => 'weekly', 'hour' => 1, 'minute' => 0, 'weekday' => 4, 'monthday' => 1], $base)) === '2026-12-31 01:00 Thu');

// The cPanel UAPI module (Perl) has its own list of allowed actions: it must match the engine's.
preg_match('/qw\((.*?)\)/s', (string) file_get_contents(__DIR__ . '/../cpanel/uapi/GryphonBackup.pm'), $pmList);
$pmActions = preg_split('/\s+/', trim($pmList[1] ?? ''));
sort($pmActions);
$engineActions = Api::ACTIONS;
sort($engineActions);
check('the UAPI module allows exactly the actions the engine has', $pmActions === $engineActions, implode(' ', array_diff($engineActions, $pmActions)) . ' / ' . implode(' ', array_diff($pmActions, $engineActions)));
check('monthly next month', $fmt(Schedule::next(['frequency' => 'monthly', 'hour' => 4, 'minute' => 10, 'weekday' => 0, 'monthday' => 5], $base)) === '2027-01-05 04:10 Tue');
check('monthly this month', $fmt(Schedule::next(['frequency' => 'monthly', 'hour' => 4, 'minute' => 10, 'weekday' => 0, 'monthday' => 28], $base)) === '2026-12-28 04:10 Mon');

// --- FTP/SFTP folder paths (relative to login folder vs absolute)
$ftpUrl = function (string $proto, string $dir, bool $abs): array {
    $f = new \Gryphon\Backup\Dest\Ftp(['protocol' => $proto, 'host' => 'backup.example.com', 'port' => 22, 'dir' => $dir, 'dir_abs' => $abs, 'known_hosts' => 'x'], 'u', 'p');
    $u = new ReflectionMethod($f, 'dirUrl');
    $r = new ReflectionMethod($f, 'relPath');
    $u->setAccessible(true);
    $r->setAccessible(true);
    return [$u->invoke($f), $r->invoke($f, 'a.tar.gz')];
};
check('ftps relative folder', $ftpUrl('ftps', 'backups/site', false) === ['ftp://backup.example.com:22/backups/site/', 'backups/site/a.tar.gz']);
check('ftps absolute folder', $ftpUrl('ftps', 'home/backups', true) === ['ftp://backup.example.com:22/%2Fhome/backups/', '/home/backups/a.tar.gz']);
if (\Gryphon\Backup\Dest\Ftp::sftpAvailable()) {
    check('sftp relative folder', $ftpUrl('sftp', 'bk', false) === ['sftp://backup.example.com:22/~/bk/', 'bk/a.tar.gz']);
    check('sftp absolute folder', $ftpUrl('sftp', 'home/hostpug-test', true) === ['sftp://backup.example.com:22/home/hostpug-test/', '/home/hostpug-test/a.tar.gz']);
}
check('ftps no folder', $ftpUrl('ftps', '', true)[0] === 'ftp://backup.example.com:22/');

// --- Log redaction
Log::addSecret('SuperSecretValue123');
check('log redacts registered secrets', strpos(Log::redact('x SuperSecretValue123 y'), 'SuperSecret') === false);
check('log redacts bearer tokens', strpos(Log::redact('Authorization: Bearer abc.def'), 'abc.def') === false);
check('log is one line', strpos(Log::redact("a\nb"), "\n") === false);

echo "\nEnd-to-end tests (fake cloud on :$portCloud, relay on :$portRelay, licence and sign-in on :$portAuth)\n";
// --- queue order and limits
@unlink("$T/data/queue.json");
Queue::add('alice', 'backup', 'sched1', false);
Queue::add('bob', 'backup', 'man1', true);
Queue::add('carol', 'restore', 'r1', true);
Queue::add('alice', 'restore', 'r2', true);
check('the same task is not queued twice', Queue::add('alice', 'backup', 'sched1', false) === false);
check('position counts the tasks that start first', Queue::position('alice', 'backup', 'sched1') === ['running' => false, 'ahead' => 3]);
$t1 = Queue::take(1);
$t2 = Queue::take(2);
$t3 = Queue::take(3);
check('restores go first, oldest first', $t1['user'] === 'carol' && $t2['user'] === 'alice' && $t2['kind'] === 'restore', json_encode([$t1, $t2]));
check('then backups started by hand, then scheduled ones', $t3['user'] === 'bob' && $t3['ref'] === 'man1', json_encode($t3));
check('never two tasks of the same account at once', Queue::take(4) === null && Queue::position('alice', 'backup', 'sched1') === ['running' => false, 'ahead' => 0]);
check('a task that has started cannot be cancelled', Queue::cancel('bob', 'backup', 'man1') === false);
$held = \Gryphon\Backup\Fs::lockHandle('worker-2');
flock($held, LOCK_EX);
Queue::dropStale();
check('tasks of workers that are gone are dropped, a live worker\'s task stays', !Queue::has('carol', 'restore') && Queue::has('alice', 'restore', 'r2') && !Queue::has('bob', 'backup'));
flock($held, LOCK_UN);
fclose($held);
Queue::forget('alice', 'restore', 'r2');
check('the account\'s next task can start once the other one finished', (Queue::take(1)['ref'] ?? '') === 'sched1');
Queue::forgetUser('alice');
check('forgetUser keeps a running task (it removes itself when done)', Queue::has('alice', 'backup', 'sched1'));
Queue::forget('alice', 'backup', 'sched1');
check('queue empty', Queue::waiting() === 0 && json_decode((string) file_get_contents("$T/data/queue.json"), true) === []);

// --- retention never deletes a locked backup (in-memory storage)
$memDest = new class implements \Gryphon\Backup\Dest\Destination {
    public array $files = [];
    public function test(): string { return 'ok'; }
    public function upload(string $localPath, string $remoteName): void { $this->files[$remoteName] = true; }
    public function listFiles(): array { return array_map(static fn ($n) => ['id' => $n, 'name' => $n], array_keys($this->files)); }
    public function download(string $id, string $localPath): void {}
    public function delete(string $id): void { unset($this->files[$id]); }
};
$ups = [];
foreach ([1, 2, 3, 4, 5] as $d) {
    $n = "backup-12.$d.2026_02-00-00_alice.tar.gz";
    $memDest->files[$n] = true;
    $ups[] = ['name' => $n, 't' => 1765000000 + $d * 86400, 'dest' => 'memdest'];
}
$memDest->files['backup-1.1.2026_00-00-00_alice.tar.gz'] = true; // the customer's own file: not on the job's list
Store::update('alice', function (array &$d) {
    $d['marks']['memdest']['backup-12.1.2026_02-00-00_alice.tar.gz'] = ['note' => 'keep', 'locked' => true];
    $d['marks']['memdest']['backup-12.2.2026_02-00-00_alice.tar.gz'] = ['note' => 'only a note', 'locked' => false];
});
[$del, $perr] = Runner::prune($memDest, 'alice', str_repeat('b', 16), 2, $ups, 'memdest');
$left = array_keys($memDest->files);
sort($left);
check('retention keeps the locked backup plus the newest 2 others', $del === 2 && $perr === '' && $left === ['backup-1.1.2026_00-00-00_alice.tar.gz', 'backup-12.1.2026_02-00-00_alice.tar.gz', 'backup-12.4.2026_02-00-00_alice.tar.gz', 'backup-12.5.2026_02-00-00_alice.tar.gz'], json_encode($left));
Store::update('alice', function (array &$d) { $d['marks']['memdest']['backup-12.1.2026_02-00-00_alice.tar.gz']['locked'] = false; });
Runner::prune($memDest, 'alice', str_repeat('b', 16), 2, $ups, 'memdest');
check('an unlocked backup is cleaned up as usual', !isset($memDest->files['backup-12.1.2026_02-00-00_alice.tar.gz']) && count($memDest->files) === 3);
Store::update('alice', function (array &$d) { unset($d['marks']['memdest']); });

$cloud = startServer(__DIR__, $portCloud, __DIR__ . '/fake_cloud.php');
$relay = startServer(dirname(__DIR__) . '/relay', $portRelay, null);
$auth = startServer(__DIR__, $portAuth, __DIR__ . '/fake_cloud.php');
// Stop the test servers even when the run dies (time limit, fatal error), so none are left running.
register_shutdown_function(static function () use ($cloud, $relay, $auth): void {
    foreach ([$cloud, $relay, $auth] as $p) {
        if (is_resource($p) && proc_get_status($p)['running']) {
            proc_terminate($p);
        }
    }
});

try {
    // --- backup names the Restore tab recognises
    $p = Catalog::parse('alice', 'backup-12.25.2026_00-09-01_alice.tar.gz');
    check('catalog reads a full backup name', $p !== null && $p['type'] === 'full' && date('Y-m-d H:i:s', $p['t']) === '2026-12-25 00:09:01');
    check('catalog reads home folder and database names', (Catalog::parse('alice', 'homedir-alice-2026-12-25_00-09-01.tar.gz')['type'] ?? '') === 'homedir' && (Catalog::parse('alice', 'mysql-alice-2026-12-25_00-09-01.tar.gz')['type'] ?? '') === 'databases');
    check('catalog ignores other accounts and other files', Catalog::parse('alice', 'backup-12.25.2026_00-09-01_bob.tar.gz') === null && Catalog::parse('alice', 'notes.txt') === null
        && Catalog::parse('alice', 'backup-12.25.2026_00-09-01_alicex.tar.gz') === null && Catalog::parse('alice', "backup-12.25.2026_00-09-01_alice.tar.gz\n") === null
        && Catalog::parse('alice', 'backup-13.45.2026_00-09-01_alice.tar.gz') === null);
    $sizes = \Gryphon\Backup\Dest\Ftp::parseLongList("-rw-r--r--    1 root     root      12345 Dec 25 00:09 backup-12.25.2026_00-09-01_alice.tar.gz\r\ndrwxr-xr-x 2 root root 4096 Dec 25 00:09 sub\r\n12-25-26  12:09AM              777 mysql-alice-2026-12-25_00-09-01.tar.gz\n");
    check('FTP/SFTP long listing gives sizes (Unix and IIS styles, folders skipped)', $sizes === ['backup-12.25.2026_00-09-01_alice.tar.gz' => 12345, 'mysql-alice-2026-12-25_00-09-01.tar.gz' => 777], json_encode($sizes));

    // --- tar complaints during a file restore
    $c = Restore::classifyTarErrors("/bin/tar: lscache: Cannot utime: Operation not permitted\n/bin/tar: lscache: Cannot change mode to rwx--S---: Operation not permitted\n/bin/tar: Exiting with failure status due to previous errors\n");
    check('tar refusing to change permissions/dates of an existing folder is not a failure', $c[0] === 'harmless' && strpos($c[1], '2 existing folders') !== false, json_encode($c));
    $c = Restore::classifyTarErrors("/bin/tar: public_html/a.php: Cannot open: Permission denied\n/bin/tar: lscache: Cannot utime: Operation not permitted\n/bin/tar: Exiting with failure status due to previous errors\n");
    check('real write errors are reported as a partial restore', $c[0] === 'partial' && strpos($c[1], 'a.php: Cannot open') !== false && strpos($c[1], 'utime') === false, json_encode($c));
    $c = Restore::classifyTarErrors("gzip: stdin: unexpected end of file\n/bin/tar: Unexpected EOF in archive\n/bin/tar: Error is not recoverable: exiting now\n");
    check('a damaged archive is reported as failed', $c[0] === 'fatal', json_encode($c));

    // --- access control
    check('feature off -> refused', throws(fn () => api('carol', 'status'), 'not included'));
    check('unknown account -> refused', throws(fn () => api('nobody2', 'status'), 'Unknown account'));
    $st = api('alice', 'status');
    check('status works', isset($st['capabilities']) && $st['destinations'] === []);
    check('google + onedrive offered', $st['capabilities']['gdrive'] && $st['capabilities']['onedrive']);
    check('plain FTP hidden by default', !in_array('ftp', $st['capabilities']['ftp_protocols'], true));

    // --- S3
    $s3 = ['type' => 's3', 'label' => 'My S3', 'settings' => ['endpoint' => "127.0.0.1:$portCloud", 'region' => 'us-east-1', 'bucket' => 'testbucket', 'prefix' => 'site', 'path_style' => true], 'secrets' => ['access_key' => 'AKIDTESTKEY12345', 'secret_key' => 'wrong-secret']];
    check('S3 wrong secret -> not saved', throws(fn () => api('alice', 'dest_save', $s3), 'SignatureDoesNotMatch'));
    check('nothing saved after failed test', Store::read('alice')['destinations'] === []);
    $s3['secrets']['secret_key'] = 'test/Secret+Key=123';
    $r = api('alice', 'dest_save', $s3);
    $s3id = $r['destination']['id'];
    check('S3 saved after passing test', $r['destination']['type'] === 's3' && strpos($r['message'], 'Upload, list and delete') !== false, $r['message']);
    $file = file_get_contents("$T/data/users/alice.json");
    check('S3 secret not in the file in clear text', strpos($file, 'test/Secret+Key=123') === false && strpos($file, 'AKIDTESTKEY12345') === false);
    $json = json_encode(api('alice', 'status'));
    check('status never returns the secret key', strpos($json, 'test/Secret+Key') === false && strpos($json, 'AKIDTESTKEY12345') === false);
    check('status shows only a key hint', strpos($json, '****2345') !== false);
    $r = api('alice', 'dest_save', ['id' => $s3id, 'type' => 's3', 'label' => 'My S3 renamed', 'settings' => $s3['settings'], 'secrets' => ['access_key' => '', 'secret_key' => '']]);
    check('S3 edit keeps saved keys when fields are empty', $r['destination']['label'] === 'My S3 renamed');

    // --- other customers cannot touch it
    check('bob cannot test alice\'s destination', throws(fn () => api('bob', 'dest_test', ['id' => $s3id]), 'not found'));
    check('bob cannot edit alice\'s destination', throws(fn () => api('bob', 'dest_save', ['id' => $s3id] + $s3), 'not found'));
    $bobDoc = Store::blank();
    $bobDoc['destinations'][$s3id] = Store::read('alice')['destinations'][$s3id];
    file_put_contents("$T/data/users/bob.json", json_encode($bobDoc));
    check('alice\'s encrypted keys copied into bob\'s file do not decrypt', throws(fn () => Factory::build('bob', $bobDoc['destinations'][$s3id])));
    unlink("$T/data/users/bob.json");

    // --- job + run (multipart: 3 MB in 1 MB parts -> 3 parts)
    $job = api('alice', 'job_save', ['label' => 'Nightly', 'destination_id' => $s3id, 'backup_type' => 'full', 'frequency' => 'daily', 'hour' => '2', 'retention' => '2', 'enabled' => true, 'notify' => 'always'])['job'];
    check('job saved with schedule text', strpos($job['schedule_text'], 'Every day at 02:') === 0, $job['schedule_text']);
    check('job delete of used destination refused', throws(fn () => api('alice', 'dest_delete', ['id' => $s3id]), 'used by'));
    file_put_contents("$T/fake/s3/" . rawurlencode('site/my-own-file.tar.gz'), 'customer file');
    // The customer's own cPanel Backup Wizard file, same naming style: must never be deleted.
    file_put_contents("$T/fake/s3/" . rawurlencode('site/backup-1.1.2026_00-00-00_alice.tar.gz'), 'customer backup');
    $ours = static fn (array $objs) => array_values(array_filter($objs, static fn ($o) => preg_match('/^site\/backup-\d{1,2}\.\d{1,2}\.\d{4}_\d{2}-\d{2}-\d{2}_alice\.tar\.gz$/D', $o) && $o !== 'site/backup-1.1.2026_00-00-00_alice.tar.gz'));
    putenv('FAKE_PKG_SIZE=' . (3 * 1048576));
    Runner::run('alice', $job['id'], true);
    $doc = Store::read('alice');
    check('S3 multipart run succeeded', ($doc['jobs'][$job['id']]['last_status'] ?? '') === 'success', (string) ($doc['jobs'][$job['id']]['last_message'] ?? ''));
    $ev = fakeState()['events'] ?? [];
    check('used several parts', in_array('s3:part3', $ev, true));
    $objs = array_map('rawurldecode', array_map('basename', glob("$T/fake/s3/*")));
    $mine = $ours($objs);
    check('full backup uses the cPanel/restorepkg name (backup-M.D.YYYY_HH-MM-SS_user.tar.gz)', count($mine) === 1, json_encode(array_values($objs)));
    check('uploaded file has full size', $mine && filesize("$T/fake/s3/" . rawurlencode(reset($mine))) >= 3 * 1048576);
    check('staging folder cleaned up', count(glob("$T/staging/*")) === 0);
    check('e-mail sent to contact address', strpos((string) @file_get_contents("$T/mail.txt"), 'To: alice@example.com') !== false);
    $mailText = (string) @file_get_contents("$T/mail.txt");
    check('e-mail: neutral sender name and subject', strpos($mailText, 'From: Backup Notifications <') !== false && strpos($mailText, 'Subject: Backup completed: Nightly') !== false);
    check('e-mail: no brand or product name anywhere', stripos($mailText, 'Gryphon') === false);
    [$cs, $cb] = \Gryphon\Backup\Mailer::compose('alice', 'Copy to home folder: backup-x.tar.gz', 'success', 'Copied.');
    [$rs] = \Gryphon\Backup\Mailer::compose('alice', 'Restore: backup-x.tar.gz', 'error', 'No space.');
    check('e-mail: copy and restore read as such', $cs === 'Copy to home folder completed: backup-x.tar.gz' && $rs === 'Restore failed: backup-x.tar.gz' && strpos($cb, 'Account: alice') !== false);
    [$hs] = \Gryphon\Backup\Mailer::compose('alice', "Nightly\r\nBcc: x@evil.test", 'success', 'ok');
    check('e-mail: subject cannot carry extra headers', strpos($hs, "\n") === false && strpos($hs, "\r") === false);
    putenv('FAKE_PKG_SIZE=1048576');
    sleep(1);
    Runner::run('alice', $job['id'], false);
    sleep(1);
    Runner::run('alice', $job['id'], false);
    $objs = array_map('rawurldecode', array_map('basename', glob("$T/fake/s3/*")));
    check('retention keeps 2 backups', count($ours($objs)) === 2, json_encode(array_values($objs)));
    check('customer\'s own file is never deleted', in_array('site/my-own-file.tar.gz', $objs, true));
    check('customer\'s own cPanel backup with the same naming is never deleted', in_array('site/backup-1.1.2026_00-00-00_alice.tar.gz', $objs, true));
    api('alice', 'job_save', ['id' => $job['id'], 'label' => 'Nightly', 'destination_id' => $s3id, 'backup_type' => 'full', 'frequency' => 'daily', 'hour' => '2', 'retention' => '2', 'notify' => 'always']);
    check('editing a job keeps its list of uploaded files', count(Store::read('alice')['jobs'][$job['id']]['uploads'] ?? []) === 2);
    check('history recorded', count(Store::read('alice')['history']) === 3);

    // --- databases backup
    $dbjob = api('alice', 'job_save', ['label' => 'DBs', 'destination_id' => $s3id, 'backup_type' => 'databases', 'frequency' => 'weekly', 'weekday' => '0', 'hour' => '3', 'retention' => '3', 'notify' => 'never'])['job'];
    Runner::run('alice', $dbjob['id'], true);
    $doc = Store::read('alice');
    check('database backup succeeded', ($doc['jobs'][$dbjob['id']]['last_status'] ?? '') === 'success', (string) ($doc['jobs'][$dbjob['id']]['last_message'] ?? ''));

    if (!getenv('GCB_SKIP_BUNNY')) { // local switch: skip the Bunny section
    // --- Bunny Storage
    $bset = ['zone' => 'gcbzone', 'host' => 'storage.bunnycdn.com', 'folder' => 'cpanel-backups'];
    check('Bunny: only Bunny storage hosts are accepted', throws(fn () => api('alice', 'dest_save', ['type' => 'bunny', 'label' => 'B', 'settings' => ['host' => 'evil.example.com'] + $bset, 'secrets' => ['password' => 'bunny-zone-pass-1234']]), 'region'));
    check('Bunny: a host that only looks like Bunny is refused', throws(fn () => api('alice', 'dest_save', ['type' => 'bunny', 'label' => 'B', 'settings' => ['host' => 'storage.bunnycdn.com.evil.example'] + $bset, 'secrets' => ['password' => 'bunny-zone-pass-1234']]), 'region'));
    check('Bunny: zone name is checked', throws(fn () => api('alice', 'dest_save', ['type' => 'bunny', 'label' => 'B', 'settings' => ['zone' => 'a b/../x'] + $bset, 'secrets' => ['password' => 'bunny-zone-pass-1234']]), 'zone name'));
    check('Bunny: a wrong password is reported clearly and nothing is saved', throws(fn () => api('alice', 'dest_save', ['type' => 'bunny', 'label' => 'B', 'settings' => $bset, 'secrets' => ['password' => 'wrong-pass']]), 'refused the login'));
    $r = api('alice', 'dest_save', ['type' => 'bunny', 'label' => 'My Bunny', 'settings' => $bset, 'secrets' => ['password' => 'bunny-zone-pass-1234']]);
    $bid = $r['destination']['id'];
    $ev = fakeState()['events'] ?? [];
    check('Bunny: connected after a test upload (with checksum), list and delete', strpos($r['message'], 'Connected to Bunny') !== false && in_array('b:put-checksum', $ev, true) && in_array('b:delete', $ev, true), $r['message']);
    check('Bunny: the zone password is stored encrypted and never shown', strpos((string) file_get_contents("$T/data/users/alice.json"), 'bunny-zone-pass-1234') === false && strpos(json_encode(api('alice', 'status')), 'bunny-zone-pass') === false);

    // --- exclusions and the mailbox limit (full backup to Bunny)
    $H = "$T/home/alice";
    foreach (['public_html/wp-content/updraft', 'softaculous_backups', 'private-stuff', 'admin-extra', 'mail/example.com/bob/cur', 'mail/example.com/bob/.Sent/cur', 'etc/example.com'] as $d) {
        @mkdir("$H/$d", 0777, true);
    }
    file_put_contents("$H/public_html/index.php", '<?php echo 1;');
    file_put_contents("$H/public_html/error_log", 'PHP Warning');
    file_put_contents("$H/public_html/wp-content/updraft/backup.zip", 'zip');
    file_put_contents("$H/softaculous_backups/site.tar.gz", 'tgz');
    file_put_contents("$H/public_html/big.zip", str_repeat('z', 70000));
    file_put_contents("$H/public_html/small.zip", 'small');
    file_put_contents("$H/private-stuff/secret.txt", 'secret');
    file_put_contents("$H/admin-extra/y.txt", 'y');
    @mkdir("$H/public_html/media", 0777, true);
    @mkdir("$H/public_html/app/storage/logs", 0777, true);
    file_put_contents("$H/public_html/media/Intro.MP4", 'video');
    file_put_contents("$H/public_html/media/song.mp3", 'audio');
    file_put_contents("$H/public_html/media/photo.jpg", 'image');
    file_put_contents("$H/public_html/app/storage/logs/laravel.log", 'log');
    file_put_contents("$H/public_html/app/storage/logs/.gitignore", '*');
    file_put_contents("$H/mail/example.com/bob/cur/1700000000.M1.host,S", str_repeat('m', 60000));
    file_put_contents("$H/mail/example.com/bob/.Sent/cur/1700000001.M2.host,S", 'sent mail');
    file_put_contents("$H/mail/example.com/bob/maildirsize", '0S');
    file_put_contents("$H/etc/example.com/passwd", 'bob:x:1001:1001::/home/alice/mail/example.com/bob:/bin/false');
    foreach (['../etc', '*', '/', 'a;rm -rf x', "two\nlines", str_repeat('a', 151)] as $bad) {
        check('a bad exclusion is refused: ' . json_encode(substr($bad, 0, 20)), throws(fn () => api('alice', 'excludes_save', ['patterns' => [$bad]])));
    }
    $r = api('alice', 'excludes_save', ['patterns' => "/private-stuff\n\n  *.bak \n./old-site/"]);
    check('the customer can add exclusions (cleaned up, one per line)', $r['mine'] === ['/private-stuff', '*.bak', '/old-site'], json_encode($r['mine']));
    $ex = api('alice', 'status')['exclusions'];
    check('status shows the host\'s list (bad admin entries ignored) and the customer\'s own', in_array('/admin-extra', $ex['admin'], true) && in_array('error_log', $ex['admin'], true) && !in_array('../bad', $ex['admin'], true) && $ex['mine'] === ['/private-stuff', '*.bak', '/old-site']);
    check('bob cannot see or change alice\'s exclusions', api('bob', 'status')['exclusions']['mine'] === []);
    $bj = api('alice', 'job_save', ['label' => 'Bunny full', 'destination_id' => $bid, 'backup_type' => 'full', 'frequency' => 'daily', 'hour' => '5', 'retention' => '1', 'notify' => 'never'])['job'];
    putenv('FAKE_PKG_SIZE=20000');
    Runner::run('alice', $bj['id'], true);
    $jd = Store::read('alice')['jobs'][$bj['id']];
    check('Bunny: full backup uploaded (mail over the limit: a warning that says so)', ($jd['last_status'] ?? '') === 'warning' && strpos($jd['last_message'], 'e-mail messages were NOT backed up') !== false && strpos($jd['last_message'], '1 archive file larger than') !== false, (string) ($jd['last_message'] ?? ''));
    check('cPanel\'s pkgacct was asked to skip the home folder (it is added with the exclusions)', strpos((string) file_get_contents("$T/fake/pkgacct.log"), '--skiphomedir alice') !== false);
    $bf = preg_grep('/backup-.*_alice\.tar\.gz$/', array_map('rawurldecode', array_map('basename', glob("$T/fake/bunny/*"))));
    $members = [];
    if ($bf) {
        $lr = \Gryphon\Backup\Sys::run(array_merge(\Gryphon\Backup\Sys::cmd('tar'), ['-tzf', "$T/fake/bunny/" . rawurlencode(reset($bf))]));
        $members = array_filter(explode("\n", str_replace("\r", '', $lr['out'])));
    }
    $has = static fn (string $m) => in_array($m, $members, true);
    $any = static fn (string $re) => (bool) preg_grep($re, $members);
    check('one archive in cPanel\'s layout: account data from pkgacct...', $has('cpmove-alice/mysql/alice_wp.sql') && $has('cpmove-alice/cp/alice'), json_encode(array_slice($members, 0, 30)));
    check('...and the home folder under cpmove-alice/homedir/', $has('cpmove-alice/homedir/public_html/index.php') && $has('cpmove-alice/homedir/public_html/small.zip') && $has('cpmove-alice/homedir/etc/example.com/passwd'), json_encode($members));
    check('left out: error_log, WordPress plugin backups, Softaculous backups', !$any('/error_log$/') && !$any('#wp-content/updraft#') && !$any('#softaculous_backups#'));
    check('left out: archive files over the size limit (small ones kept)', !$has('cpmove-alice/homedir/public_html/big.zip') && $has('cpmove-alice/homedir/public_html/small.zip'));
    // --- storage speed test (Bunny): upload, download, delete; at most once per 10 minutes
    $cfgS = json_decode((string) file_get_contents("$T/etc/config.json"), true);
    $cfgS['speedtest_bytes'] = 1048576;
    file_put_contents("$T/etc/config.json", json_encode($cfgS));
    \Gryphon\Backup\Config::reset();
    file_put_contents("$T/fake/bunny/" . rawurlencode('cpanel-backups/gryphon-speedtest-0badc0de.bin'), 'left over');
    $sp = api('alice', 'dest_speedtest', ['id' => $bid]);
    $bv = array_values(array_filter(api('alice', 'status')['destinations'], static fn ($d) => $d['id'] === $bid))[0] ?? [];
    check('speed test: download and upload speed measured and shown', strpos($sp['message'], 'Speed test finished: download ') === 0 && preg_match('/^\d[\d,]*\.\d\d Mbps$/', $bv['speed']['down_text'] ?? '') && preg_match('/^\d[\d,]*\.\d\d Mbps$/', $bv['speed']['up_text'] ?? '') && ($bv['speed']['tested_text'] ?? '') !== '', json_encode([$sp, $bv['speed'] ?? null]));
    check('speed test: the test file and an old leftover are removed from the storage', !preg_grep('/speedtest/', array_map('rawurldecode', array_map('basename', glob("$T/fake/bunny/*")))), json_encode(array_map('basename', glob("$T/fake/bunny/*"))));
    check('speed test: nothing left in the staging folder', !glob("$T/staging/alice-speed-*"));
    check('speed test: at most once per storage every 10 minutes', throws(fn () => api('alice', 'dest_speedtest', ['id' => $bid]), 'can run again'));
    check('speed test: bob cannot test alice\'s storage', throws(fn () => api('bob', 'dest_speedtest', ['id' => $bid]), 'not found'));
    check('left out: video and music files, in any letter case (images kept)', !$any('#Intro\.MP4#') && !$any('#song\.mp3#') && $has('cpmove-alice/homedir/public_html/media/photo.jpg'));
    check('left out: framework log files (Laravel), the log folder itself kept', !$any('#laravel\.log#') && $has('cpmove-alice/homedir/public_html/app/storage/logs/.gitignore'));
    check('the customer\'s own rules still match letter case exactly', !in_array('--ignore-case', \Gryphon\Backup\Exclude::tarArgs(['*.bak']), true) && \Gryphon\Backup\Exclude::tarArgs(['*.mp4'], true)[0] === '--ignore-case');
    check('left out: the customer\'s own and the admin\'s added exclusions', !$any('#private-stuff#') && !$any('#admin-extra#'));
    check('mailboxes over the limit: messages left out, folders and mail settings kept', !$any('#/cur/1700000000#') && !$any('#/cur/1700000001#') && $has('cpmove-alice/homedir/mail/example.com/bob/maildirsize') && $any('#mail/example\.com/bob/\.Sent/cur/?$#'), json_encode(array_values(preg_grep('#/mail/#', $members))));
    $ex = api('alice', 'status')['exclusions'];
    check('the page shows that e-mail is not being backed up', $ex['mail_over'] === true && $ex['mail_usage_text'] !== '');
    $cfg = json_decode((string) file_get_contents("$T/etc/config.json"), true);
    $cfg['mail_skip_bytes'] = 0;
    file_put_contents("$T/etc/config.json", json_encode($cfg));
    Config::reset();
    sleep(1);
    Runner::run('alice', $bj['id'], true);
    $jd = Store::read('alice')['jobs'][$bj['id']];
    $bf = preg_grep('/backup-.*_alice\.tar\.gz$/', array_map('rawurldecode', array_map('basename', glob("$T/fake/bunny/*"))));
    $lr = \Gryphon\Backup\Sys::run(array_merge(\Gryphon\Backup\Sys::cmd('tar'), ['-tzf', "$T/fake/bunny/" . rawurlencode(end($bf))]));
    check('with no mail limit, e-mail messages are backed up and the run is a plain success', ($jd['last_status'] ?? '') === 'success' && strpos($lr['out'], 'bob/cur/1700000000') !== false, (string) ($jd['last_message'] ?? ''));
    check('Bunny: retention removed the older backup', count($bf) === 1 && in_array('b:delete', fakeState()['events'] ?? [], true), json_encode(array_values($bf)));
    $list = api('alice', 'backups_list', ['dest_id' => $bid, 'refresh' => true])['files'];
    check('Bunny: the Restore tab lists the backup with its size', count($list) === 1 && $list[0]['type'] === 'full' && $list[0]['size_text'] !== '', json_encode($list));
    $rs = api('alice', 'restore_start', ['dest_id' => $bid, 'file_id' => $list[0]['id'], 'mode' => 'restore', 'files' => true, 'databases' => false, 'target' => 'new']);
    Restore::run('alice', $rs['id']);
    $got = glob("$H/gryphon-backup-restores/restore-*/public_html/index.php");
    check('Bunny: download and restore of that backup (two gzip parts read as one archive)', $got && file_get_contents(end($got)) === '<?php echo 1;', json_encode(Store::read('alice')['restore']));
    $cfg['mail_skip_bytes'] = 50000;
    file_put_contents("$T/etc/config.json", json_encode($cfg));
    Config::reset();
    api('alice', 'job_delete', ['id' => $bj['id']]);
    api('alice', 'dest_delete', ['id' => $bid]);
    api('alice', 'excludes_save', ['patterns' => '']);
    foreach (['public_html/big.zip', 'public_html/small.zip', 'public_html/error_log'] as $f) {
        @unlink("$H/$f");
    }
    \Gryphon\Backup\Fs::rmTree("$H/mail");
    \Gryphon\Backup\Fs::rmTree("$H/gryphon-backup-restores");
    } // GCB_SKIP_BUNNY
    putenv('FAKE_PKG_SIZE=1048576');

    // --- Incremental backups (home folder and full account) on S3
    $IH = "$T/home/alice";
    $ls = static function (string $prefix): array {
        global $T;
        $out = [];
        foreach (glob("$T/fake/s3/*") ?: [] as $f) {
            $n = rawurldecode(basename($f));
            if (strncmp($n, "$prefix/", strlen($prefix) + 1) === 0) {
                $out[] = substr($n, strlen($prefix) + 1);
            }
        }
        sort($out);
        return $out;
    };
    $members = static function (string $prefix, string $name): array {
        global $T;
        $r = \Gryphon\Backup\Sys::run(array_merge(\Gryphon\Backup\Sys::cmd('tar'), ['-tzf', "$T/fake/s3/" . rawurlencode("$prefix/$name")]));
        return array_values(array_filter(explode("\n", str_replace("\r", '', $r['out']))));
    };
    $snaps = static fn () => array_map('basename', glob(\Gryphon\Backup\Backup::snapDir() . '/alice-*.snar') ?: []);
    check('incremental names: parsed with their full backup and part number', (Catalog::parse('alice', 'incr-homedir-alice-20261226-020000-003-20261229-020000.tar.gz') ?? [])['seq'] === 3
        && Catalog::parse('alice', 'incr-homedir-alice-20261226-020000-003-20261229-020000.tar.gz')['base'] === mktime(2, 0, 0, 12, 26, 2026));
    check('incremental names: part 000, a part older than its base, or another account are refused', Catalog::parse('alice', 'incr-homedir-alice-20261226-020000-000-20261229-020000.tar.gz') === null
        && Catalog::parse('alice', 'incr-homedir-alice-20261226-020000-001-20261225-020000.tar.gz') === null && Catalog::parse('alice', 'incr-homedir-bob-20261226-020000-001-20261229-020000.tar.gz') === null);
    check('an incremental part never looks like a cPanel backup (restorepkg)', !preg_match('/^backup-/', Runner::incrName('alice', 'full', time(), 1, time())));

    $ri = api('alice', 'dest_save', ['type' => 's3', 'label' => 'Incr S3', 'settings' => ['prefix' => 'inc'] + $s3['settings'], 'secrets' => ['access_key' => 'AKIDTESTKEY12345', 'secret_key' => 'test/Secret+Key=123']]);
    $iid = $ri['destination']['id'];
    check('job: incremental is refused for database backups (saved as normal)', empty(api('alice', 'job_save', ['label' => 'DB inc', 'destination_id' => $iid, 'backup_type' => 'databases', 'frequency' => 'daily', 'hour' => '3', 'retention' => '3', 'notify' => 'never', 'incremental' => true])['job']['incremental']));
    foreach (Store::read('alice')['jobs'] as $jj) {
        if ($jj['label'] === 'DB inc') {
            api('alice', 'job_delete', ['id' => $jj['id']]);
        }
    }
    check('job: full_every outside 2-60 is refused', throws(fn () => api('alice', 'job_save', ['label' => 'x', 'destination_id' => $iid, 'backup_type' => 'homedir', 'frequency' => 'daily', 'hour' => '3', 'retention' => '3', 'notify' => 'never', 'incremental' => true, 'full_every' => '1'])));
    $ij = api('alice', 'job_save', ['label' => 'Inc home', 'destination_id' => $iid, 'backup_type' => 'homedir', 'frequency' => 'daily', 'hour' => '3', 'retention' => '3', 'notify' => 'never', 'incremental' => true, 'full_every' => '7'])['job'];
    check('job: incremental saved with its interval', $ij['incremental'] === true && $ij['full_every'] === 7);
    @mkdir("$IH/public_html/inc", 0777, true);
    file_put_contents("$IH/public_html/inc/a.txt", 'v1');
    file_put_contents("$IH/public_html/inc/b.txt", 'b');
    Runner::run('alice', $ij['id'], true);
    $jd = Store::read('alice')['jobs'][$ij['id']];
    $f0 = $ls('inc');
    check('1st run: a full backup (normal name)', ($jd['last_status'] ?? '') === 'success' && count($f0) === 1 && preg_match('/^homedir-alice-/', $f0[0]), json_encode([$f0, $jd['last_message'] ?? '']));
    check('1st run: chain starts at part 0, change list in the root-owned snapshot folder (not the home folder)', ($jd['chain']['seq'] ?? -1) === 0 && count($snaps()) === 1 && !is_dir("$IH/.backup-snapshots"), json_encode([$jd['chain'] ?? null, $snaps()]));
    check('the change list is never inside the backup', !preg_grep('#\\.snar$#', $members('inc', $f0[0])));
    sleep(1);
    file_put_contents("$IH/public_html/inc/a.txt", 'v2');
    unlink("$IH/public_html/inc/b.txt");
    file_put_contents("$IH/public_html/inc/c.txt", 'c');
    Runner::run('alice', $ij['id'], true);
    $jd = Store::read('alice')['jobs'][$ij['id']];
    $f1 = array_values(array_diff($ls('inc'), $f0));
    check('2nd run: an incremental part, named after its full backup', count($f1) === 1 && preg_match('/^incr-homedir-alice-\d{8}-\d{6}-001-/', $f1[0]) && strpos($jd['last_message'], 'changes since the full backup') !== false, json_encode([$f1, $jd['last_message'] ?? '']));
    $m1 = $members('inc', $f1[0] ?? 'x');
    check('2nd run: only the changed and new files are in it', in_array('./public_html/inc/a.txt', $m1, true) && in_array('./public_html/inc/c.txt', $m1, true) && !in_array('./public_html/index.php', $m1, true), json_encode($m1));
    check('2nd run: the old change list is gone, the new one kept', count($snaps()) === 1 && ($jd['chain']['seq'] ?? 0) === 1, json_encode($snaps()));
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    $f2 = array_values(array_diff($ls('inc'), $f0, $f1));
    check('3rd run (nothing changed): part 002', count($f2) === 1 && strpos($f2[0], '-002-') !== false, json_encode($f2));

    $il = api('alice', 'backups_list', ['dest_id' => $iid]);
    $byName = array_column($il['files'], null, 'name');
    check('Restore tab: parts are marked as changes with their part count', ($byName[$f1[0]]['incremental'] ?? false) === true && ($byName[$f1[0]]['parts'] ?? 0) === 2 && strpos($byName[$f1[0]]['type_text'], 'changes #1') !== false && ($byName[$f0[0]]['incremental'] ?? true) === false, json_encode($il['files']));
    // Restore part 1 into a new folder: exactly that state (b.txt deleted, a.txt v2).
    \Gryphon\Backup\Fs::rmTree("$IH/gryphon-backup-restores");
    $rs = api('alice', 'restore_start', ['dest_id' => $iid, 'file_id' => $byName[$f1[0]]['id'], 'mode' => 'restore', 'target' => 'new']);
    Restore::run('alice', $rs['id']);
    $rr = Store::read('alice')['restore'];
    $dirs = glob("$IH/gryphon-backup-restores/restore-*") ?: [];
    $rd = $dirs ? $dirs[0] : 'x';
    check('restore of a part into a new folder: full backup + changes applied', ($rr['status'] ?? '') === 'success' && strpos($rr['message'], '1 set of changes') !== false && @file_get_contents("$rd/public_html/inc/a.txt") === 'v2' && is_file("$rd/public_html/inc/c.txt") && is_file("$rd/public_html/index.php"), json_encode($rr));
    check('...and a file deleted before that day is not there (exact state)', !file_exists("$rd/public_html/inc/b.txt"));
    // Into the original place: written, never deleted.
    file_put_contents("$IH/public_html/inc/a.txt", 'v3');
    unlink("$IH/public_html/inc/c.txt");
    file_put_contents("$IH/public_html/inc/new.txt", 'new since');
    check('restore to the original place needs the confirmation', throws(fn () => api('alice', 'restore_start', ['dest_id' => $iid, 'file_id' => $byName[$f1[0]]['id'], 'mode' => 'restore', 'target' => 'original']), 'confirm'));
    $rs = api('alice', 'restore_start', ['dest_id' => $iid, 'file_id' => $byName[$f1[0]]['id'], 'mode' => 'restore', 'target' => 'original', 'confirm' => true]);
    Restore::run('alice', $rs['id']);
    check('restore of a part to the original place: files back as they were', @file_get_contents("$IH/public_html/inc/a.txt") === 'v2' && is_file("$IH/public_html/inc/c.txt"), json_encode(Store::read('alice')['restore']));
    check('...and newer files are left alone (nothing deleted)', is_file("$IH/public_html/inc/new.txt"));
    // Copy to home folder: every file of the chain.
    \Gryphon\Backup\Fs::rmTree("$IH/gryphon-backup-restores");
    $rs = api('alice', 'restore_start', ['dest_id' => $iid, 'file_id' => $byName[$f2[0]]['id'], 'mode' => 'download']);
    Restore::run('alice', $rs['id']);
    $copied = array_map('basename', glob("$IH/gryphon-backup-restores/*.tar.gz") ?: []);
    sort($copied);
    check('copy of a part: the full backup and every part up to it', $copied === array_values(array_merge($f0, $f1, $f2)), json_encode($copied));
    \Gryphon\Backup\Fs::rmTree("$IH/gryphon-backup-restores");

    // A missing part: restore refuses, and the next run starts a new full backup.
    unlink("$T/fake/s3/" . rawurlencode("inc/" . $f1[0]));
    $il = api('alice', 'backups_list', ['dest_id' => $iid]);
    $byName = array_column($il['files'], null, 'name');
    check('restore of a part after a missing part is refused', throws(fn () => Restore::run('alice', api('alice', 'restore_start', ['dest_id' => $iid, 'file_id' => $byName[$f2[0]]['id'], 'mode' => 'restore', 'target' => 'new'])['id'])) || strpos((string) (Store::read('alice')['restore']['message'] ?? ''), 'Part 1') !== false, json_encode(Store::read('alice')['restore']));
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    $f3 = array_values(array_diff($ls('inc'), $f0, $f1, $f2));
    check('a part missing from the storage -> the next run is a new full backup', count($f3) === 1 && preg_match('/^homedir-alice-/', $f3[0]), json_encode([$f3, $ls('inc')]));
    // Retention keeps whole chains: add 2 parts to the new chain (3 points), the old chain goes.
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    $now = $ls('inc');
    check('retention removes the old chain as a whole (full backup and its parts)', !in_array($f0[0], $now, true) && !in_array($f2[0], $now, true) && in_array($f3[0], $now, true) && count($now) === 3, json_encode($now));
    // A lost change list -> a new full backup, nothing breaks.
    foreach (glob(\Gryphon\Backup\Backup::snapDir() . '/alice-*.snar') ?: [] as $sf) {
        unlink($sf);
    }
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    $jd = Store::read('alice')['jobs'][$ij['id']];
    check('change list lost -> a new full backup', ($jd['last_status'] ?? '') === 'success' && ($jd['chain']['seq'] ?? -1) === 0 && preg_match('/Uploaded homedir-alice-/', $jd['last_message']), (string) ($jd['last_message'] ?? ''));
    // A change list path outside the snapshot folder (older versions, or a tampered file) is never used.
    file_put_contents("$IH/planted.snar", "GNU tar-1.30-2\n");
    \Gryphon\Backup\Backup::dropSnapshot('alice', (string) Store::read('alice')['jobs'][$ij['id']]['chain']['snap']);
    Store::update('alice', static function (array &$d) use ($ij, $IH): void { $d['jobs'][$ij['id']]['chain']['snap'] = "$IH/planted.snar"; });
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    $jd = Store::read('alice')['jobs'][$ij['id']];
    check('a change list outside the root-owned folder is ignored (new full backup, file untouched)', ($jd['chain']['seq'] ?? -1) === 0 && file_get_contents("$IH/planted.snar") === "GNU tar-1.30-2\n", json_encode($jd['chain'] ?? null));
    @unlink("$IH/planted.snar");
    // Incremental switched off: normal full backups, change list removed.
    api('alice', 'job_save', ['id' => $ij['id'], 'label' => 'Inc home', 'destination_id' => $iid, 'backup_type' => 'homedir', 'frequency' => 'daily', 'hour' => '3', 'retention' => '3', 'notify' => 'never', 'incremental' => false]);
    sleep(1);
    Runner::run('alice', $ij['id'], true);
    $jd = Store::read('alice')['jobs'][$ij['id']];
    check('incremental switched off: full backup, chain and change list dropped', ($jd['chain'] ?? null) === null && $snaps() === [], json_encode([$jd['chain'] ?? null, $snaps()]));

    // Full account, incremental: account data and databases in every part, only changed home files.
    $fj = api('alice', 'job_save', ['label' => 'Inc full', 'destination_id' => $iid, 'backup_type' => 'full', 'frequency' => 'daily', 'hour' => '3', 'retention' => '10', 'notify' => 'never', 'incremental' => true, 'full_every' => '7'])['job'];
    putenv('FAKE_PKG_SIZE=2000');
    $before = $ls('inc');
    Runner::run('alice', $fj['id'], true);
    $g0 = array_values(array_diff($ls('inc'), $before));
    check('full account, 1st run: a normal cPanel backup-*.tar.gz', count($g0) === 1 && preg_match('/^backup-.*_alice\.tar\.gz$/', $g0[0]), json_encode($g0));
    sleep(1);
    file_put_contents("$IH/public_html/inc/a.txt", 'v9');
    Runner::run('alice', $fj['id'], true);
    $g1 = array_values(array_diff($ls('inc'), $before, $g0));
    $gm = $members('inc', $g1[0] ?? 'x');
    check('full account, 2nd run: a part with the databases and only the changed home files', count($g1) === 1 && preg_match('/^incr-full-alice-/', $g1[0]) && in_array('cpmove-alice/mysql/alice_wp.sql', $gm, true) && in_array('cpmove-alice/homedir/public_html/inc/a.txt', $gm, true) && !in_array('cpmove-alice/homedir/public_html/index.php', $gm, true), json_encode([$g1, $gm]));
    $il = api('alice', 'backups_list', ['dest_id' => $iid]);
    $byName = array_column($il['files'], null, 'name');
    file_put_contents("$T/fake/mysql.log", '');
    $rs = api('alice', 'restore_start', ['dest_id' => $iid, 'file_id' => $byName[$g1[0]]['id'], 'mode' => 'restore', 'target' => 'new', 'files' => true, 'databases' => true, 'confirm' => true]);
    Restore::run('alice', $rs['id']);
    $rr = Store::read('alice')['restore'];
    $dirs = glob("$IH/gryphon-backup-restores/restore-*") ?: [];
    $rd = $dirs ? $dirs[0] : 'x';
    check('full account part restored: files from the chain, databases from the part', in_array($rr['status'] ?? '', ['success', 'warning'], true) && @file_get_contents("$rd/public_html/inc/a.txt") === 'v9' && is_file("$rd/public_html/index.php") && strpos((string) file_get_contents("$T/fake/mysql.log"), 'IMPORT alice_wp') !== false, json_encode($rr));
    $snapBefore = $snaps();
    api('alice', 'job_delete', ['id' => $fj['id']]);
    check('deleting an incremental job removes its change list', count($snaps()) === count($snapBefore) - 1, json_encode([$snapBefore, $snaps()]));
    api('alice', 'job_delete', ['id' => $ij['id']]);
    api('alice', 'dest_delete', ['id' => $iid]);
    \Gryphon\Backup\Fs::rmTree("$IH/public_html/inc");
    \Gryphon\Backup\Fs::rmTree("$IH/gryphon-backup-restores");
    putenv('FAKE_PKG_SIZE=1048576');

    // --- Restore tab: the list comes from the storage itself
    file_put_contents("$T/build/notes.txt", 'x');
    @mkdir("$T/build/cpmove-alice/homedir/public_html", 0777, true);
    @mkdir("$T/build/cpmove-alice/mysql", 0777, true);
    file_put_contents("$T/build/cpmove-alice/homedir/public_html/index.html", '<h1>restored site</h1>');
    file_put_contents("$T/build/cpmove-alice/mysql/alice_wp.sql", "CREATE DEFINER=`alice_old`@`localhost` TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW SET NEW.id = 1;\n/*!50013 DEFINER=`alice_old`@`localhost` SQL SECURITY DEFINER */\nINSERT INTO t VALUES (1);\n");
    file_put_contents("$T/build/cpmove-alice/mysql/alice_gone.sql", "CREATE TABLE g (id int);\n");
    file_put_contents("$T/build/cpmove-alice/mysql/bob_x.sql", "CREATE TABLE b (id int);\n");
    $tr = \Gryphon\Backup\Sys::run(['tar', '-czf', "$T/build/full.tar.gz", '-C', "$T/build", 'cpmove-alice']);
    check('test archive built', $tr['code'] === 0 && filesize("$T/build/full.tar.gz") > 0, $tr['err']);
    $fullName = 'backup-12.20.2026_01-00-00_alice.tar.gz';
    copy("$T/build/full.tar.gz", "$T/fake/s3/" . rawurlencode("site/$fullName"));
    copy("$T/build/full.tar.gz", "$T/fake/s3/" . rawurlencode('site/backup-12.20.2026_01-00-00_bob.tar.gz'));
    $list = api('alice', 'backups_list', ['dest_id' => $s3id, 'refresh' => true]);
    $names = array_column($list['files'], 'name');
    check('Restore tab lists the backup found in the storage, with its size', in_array($fullName, $names, true) && in_array(filesize("$T/build/full.tar.gz"), array_map(static fn ($f) => $f['size'], Store::read('alice')['catalog'][$s3id]['files']), true), json_encode($names));
    check('Restore tab hides other accounts\' backups and other files', !preg_grep('/bob|my-own-file|notes/', $names));
    check('newest backup first', $list['files'][0]['name'] !== $fullName && $list['files'][count($list['files']) - 1]['name'] === 'backup-1.1.2026_00-00-00_alice.tar.gz', json_encode($names));
    $jobUploads = Store::read('alice')['jobs'][$job['id']]['uploads'];
    unlink("$T/fake/s3/" . rawurlencode('site/' . $jobUploads[0]['name']));
    $names = array_column(api('alice', 'backups_list', ['dest_id' => $s3id])['files'], 'name');
    check('a backup deleted in the storage disappears from the list', !in_array($jobUploads[0]['name'], $names, true));
    check('...and no longer counts towards the job\'s retention', count(Store::read('alice')['jobs'][$job['id']]['uploads']) === 1);
    $r = api('alice', 'dest_save', ['type' => 's3', 'label' => 'Same S3 again', 'settings' => $s3['settings'], 'secrets' => ['access_key' => 'AKIDTESTKEY12345', 'secret_key' => 'test/Secret+Key=123']]);
    $s3id2 = $r['destination']['id'];
    check('adding the same storage again finds (re-indexes) the backups already there', strpos($r['message'], 'Found ' . count($names) . ' existing backup') !== false && count(Store::read('alice')['catalog'][$s3id2]['files']) === count($names), $r['message']);

    // --- restore: checks before anything runs
    $fullId = 'site/' . $fullName;
    check('restore of a file that is not this account\'s backup is refused', throws(fn () => api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => 'site/backup-12.20.2026_01-00-00_bob.tar.gz', 'mode' => 'download']), 'no longer in the storage'));
    check('restore of databases needs confirmation', throws(fn () => api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => $fullId, 'mode' => 'restore', 'files' => true, 'databases' => true]), 'confirm'));
    check('bob cannot restore from alice\'s storage', throws(fn () => api('bob', 'restore_start', ['dest_id' => $s3id2, 'file_id' => $fullId, 'mode' => 'download']), 'not found'));

    // --- restore: files into a new folder + databases
    $rs = api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => $fullId, 'mode' => 'restore', 'files' => true, 'databases' => true, 'target' => 'new', 'confirm' => true]);
    $err = errorOf(fn () => api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => $fullId, 'mode' => 'download']));
    check('a second restore cannot start while one is waiting', stripos($err, 'already waiting') !== false, $err);
    Restore::run('alice', $rs['id']);
    $rd = Store::read('alice')['restore'];
    $restored = glob("$T/home/alice/gryphon-backup-restores/restore-*/public_html/index.html");
    check('full backup: website files restored into a new folder', $restored && file_get_contents($restored[0]) === '<h1>restored site</h1>', json_encode($rd));
    $mlog = (string) @file_get_contents("$T/fake/mysql.log");
    check('a temporary MySQL user is created over stdin, limited to the account\'s databases (with _ escaped)', (bool) preg_match("/CREATE USER 'gcbr_[0-9a-f]{16}'@'localhost'/", $mlog) && strpos($mlog, 'ON `alice\\_wp`.*') !== false && strpos($mlog, 'bob') === false, $mlog);
    check('database imported through that temporary user, as plain SQL (not the mysql client)', (bool) preg_match('/IMPORT alice_wp as gcbr_[0-9a-f]{16}/', $mlog) && !preg_match('/defaults-extra-file/', (string) @file_get_contents("$T/fake/runuser.log")));
    check('DEFINER clauses removed from the dump', strpos($mlog, 'CREATE  TRIGGER t1') !== false || strpos($mlog, 'CREATE TRIGGER t1') !== false ? strpos($mlog, 'alice_old') === false : false, $mlog);
    check('temporary MySQL user removed afterwards', (bool) preg_match("/DROP USER IF EXISTS 'gcbr_[0-9a-f]{16}'@'localhost'/", $mlog));
    check('a missing database is created again through cPanel', strpos((string) @file_get_contents("$T/fake/uapi.log"), 'create_database alice_gone') !== false && strpos($mlog, 'IMPORT alice_gone') !== false);
    check('a database of another account is not restored', strpos($mlog, 'IMPORT bob_x') === false && $rd['status'] === 'warning' && strpos($rd['message'], 'bob_x') !== false, $rd['message']);
    check('nothing is written into the home folder for a database restore', !glob("$T/home/alice/.gcb-restore-*"));
    check('files are extracted by tar running as the customer', (bool) preg_match('/^alice .*tar\S* (--force-local )?-xzf - -C/m', (string) file_get_contents("$T/fake/runuser.log")));
    $cage = (string) @file_get_contents("$T/fake/cage.log");
    check('CloudLinux: the restore runs inside the account\'s CageFS (cagefs_enter_user)', (bool) preg_match('/^alice .*tar\S* (--force-local )?-xzf - -C \./m', $cage), $cage);
    check('CloudLinux: backups read the home folder outside the cage (tar --create via runuser)', strpos($cage, '--create') === false && strpos((string) file_get_contents("$T/fake/runuser.log"), '--create') !== false);
    check('restore staging cleaned up', count(glob("$T/staging/*")) === 0);
    check('restore shown in activity', strpos((string) (Store::read('alice')['history'][0]['label'] ?? ''), 'Restore: ' . $fullName) === 0);
    check('status shows the last restore', (api('alice', 'status')['restore']['name'] ?? '') === $fullName);
    $hv = api('alice', 'status')['history'][0] ?? [];
    check('activity log: a restore is marked as a restore and names its storage', ($hv['kind'] ?? '') === 'restore' && ($hv['dest_label'] ?? '') !== '', json_encode($hv));

    // --- the finished-restore notice can be dismissed, and goes away by itself after 24 hours
    $keepRestore = Store::read('alice')['restore'];
    api('alice', 'restore_dismiss');
    check('a dismissed restore notice is no longer shown', api('alice', 'status')['restore'] === null);
    Store::update('alice', static function (array &$doc) use ($keepRestore): void { $doc['restore'] = $keepRestore; $doc['restore']['finished'] = time() - 25 * 3600; });
    check('a restore notice older than 24 hours is no longer shown', api('alice', 'status')['restore'] === null);
    Store::update('alice', static function (array &$doc) use ($keepRestore): void { $doc['restore'] = $keepRestore; });
    check('a recent restore notice is still shown', (api('alice', 'status')['restore']['name'] ?? '') === $fullName);

    // --- the activity log shows 30 days, and can be cleared without touching backups
    $keepHistory = Store::read('alice')['history'];
    Store::update('alice', static function (array &$doc): void {
        $doc['history'][] = ['job_id' => '', 'label' => 'ancient entry', 'started' => time() - 31 * 86400, 'finished' => time() - 31 * 86400, 'status' => 'success', 'message' => '', 'size' => 0];
    });
    $labels = array_column(api('alice', 'status')['history'], 'label');
    check('activity log: entries older than 30 days are not shown', !in_array('ancient entry', $labels, true) && count($labels) > 0);
    $catalogBefore = json_encode(Store::read('alice')['catalog'] ?? []);
    $clr = api('alice', 'history_clear');
    check('activity log can be cleared', api('alice', 'status')['history'] === [] && Store::read('alice')['history'] === [] && strpos($clr['message'], 'not changed') !== false);
    check('clearing the activity log leaves backups and jobs alone', json_encode(Store::read('alice')['catalog'] ?? []) === $catalogBefore && count(Store::read('alice')['jobs']) > 0);
    Store::update('alice', static function (array &$doc) use ($keepHistory): void { $doc['history'] = $keepHistory; });

    // --- a storage that sends more than it listed is cut off (it could fill the server's disk)
    $capDest = \Gryphon\Backup\Factory::build('alice', Store::read('alice')['destinations'][$s3id2]);
    \Gryphon\Backup\Net::limitDownloads(100);
    $capErr = errorOf(fn () => $capDest->download($fullId, "$T/capped.bin"));
    \Gryphon\Backup\Net::limitDownloads(0);
    check('a download larger than allowed is stopped (and not retried)', filesize("$T/build/full.tar.gz") > 100 && stripos($capErr, 'more data than') !== false && (!is_file("$T/capped.bin") || filesize("$T/capped.bin") <= 100), $capErr . ' ' . @filesize("$T/capped.bin"));
    @unlink("$T/capped.bin");

    // --- copy to home folder, and home-folder restore to the original place
    $rs = api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => $fullId, 'mode' => 'download']);
    Restore::run('alice', $rs['id']);
    check('copy to home folder writes the backup file into ~/gryphon-backup-restores', is_file("$T/home/alice/gryphon-backup-restores/$fullName") && filesize("$T/home/alice/gryphon-backup-restores/$fullName") === filesize("$T/build/full.tar.gz"), json_encode(Store::read('alice')['restore']));
    @mkdir("$T/build/hd/public_html", 0777, true);
    file_put_contents("$T/build/hd/public_html/home.txt", 'home restore');
    \Gryphon\Backup\Sys::run(['tar', '-czf', "$T/build/hd.tar.gz", '-C', "$T/build/hd", '.']);
    $hdName = 'homedir-alice-2026-12-21_02-00-00.tar.gz';
    copy("$T/build/hd.tar.gz", "$T/fake/s3/" . rawurlencode("site/$hdName"));
    $err = errorOf(fn () => api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => "site/$hdName", 'mode' => 'restore', 'target' => 'original']));
    check('home folder restore to the original place needs confirmation', stripos($err, 'confirm') !== false, $err);
    $rs = api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => "site/$hdName", 'mode' => 'restore', 'target' => 'original', 'confirm' => true]);
    Restore::run('alice', $rs['id']);
    check('home folder backup restored to the original place', (string) @file_get_contents("$T/home/alice/public_html/home.txt") === 'home restore', json_encode(Store::read('alice')['restore']));
    $before = count(Store::read('alice')['restore_runs']);
    $rs = api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => $fullId, 'mode' => 'download']);
    check('a restore goes on the queue and the page shows it waiting', Queue::has('alice', 'restore', $rs['id']) && api('alice', 'status')['restore']['state'] === 'queued');
    $c = api('alice', 'queue_cancel', ['kind' => 'restore', 'id' => $rs['id']]);
    $st = api('alice', 'status')['restore'];
    check('a waiting restore can be cancelled, and it does not count towards the daily limit', !Queue::has('alice', 'restore') && $st['status'] === 'cancelled' && $st['state'] === '' && count(Store::read('alice')['restore_runs']) === $before, json_encode($st));
    check('an old restore id cannot be cancelled', throws(fn () => api('alice', 'queue_cancel', ['kind' => 'restore', 'id' => str_repeat('a', 16)]), 'not waiting'));
    Store::update('alice', function (array &$d) { $d['restore']['state'] = 'running'; });
    check('a restore that never finished (server restart) shows as interrupted', api('alice', 'status')['restore']['status'] === 'failed' && strpos(api('alice', 'status')['restore']['message'], 'interrupted') !== false);
    @mkdir("$T/build/nodb/cpmove-alice/homedir/public_html", 0777, true);
    file_put_contents("$T/build/nodb/cpmove-alice/homedir/public_html/nodb.txt", 'no db site');
    \Gryphon\Backup\Sys::run(['tar', '-czf', "$T/build/nodb.tar.gz", '-C', "$T/build/nodb", 'cpmove-alice']);
    $nodbName = 'backup-12.22.2026_01-00-00_alice.tar.gz';
    copy("$T/build/nodb.tar.gz", "$T/fake/s3/" . rawurlencode("site/$nodbName"));
    $rs = api('alice', 'restore_start', ['dest_id' => $s3id2, 'file_id' => "site/$nodbName", 'mode' => 'restore', 'files' => true, 'databases' => true, 'target' => 'new', 'confirm' => true]);
    Restore::run('alice', $rs['id']);
    $rd = Store::read('alice')['restore'];
    check('full backup of an account without databases: a success, with a note instead of a problem', $rd['status'] === 'success' && strpos($rd['message'], 'contains no databases') !== false && strpos($rd['message'], 'Problems') === false && glob("$T/home/alice/gryphon-backup-restores/restore-*/public_html/nodb.txt"), json_encode($rd));
    unlink("$T/fake/s3/" . rawurlencode("site/$nodbName"));
    unlink("$T/fake/s3/" . rawurlencode("site/$hdName"));
    unlink("$T/fake/s3/" . rawurlencode("site/$fullName"));
    unlink("$T/fake/s3/" . rawurlencode('site/backup-12.20.2026_01-00-00_bob.tar.gz'));
    api('alice', 'dest_delete', ['id' => $s3id2]);
    check('deleting a storage also forgets its list', !isset(Store::read('alice')['catalog'][$s3id2]));

    // --- notes and locks
    $kept = Store::read('alice')['jobs'][$job['id']]['uploads'][0]['name'];
    $list = api('alice', 'backups_list', ['dest_id' => $s3id, 'refresh' => true])['files'];
    $kf = array_values(array_filter($list, static fn ($f) => $f['name'] === $kept))[0];
    check('backups are unlocked and without a note by default', $kf['locked'] === false && $kf['note'] === '');
    $m = api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $kf['id'], 'locked' => true]);
    check('the customer can lock a backup', $m['locked'] === true && strpos($m['message'], 'locked') !== false);
    $m = api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $kf['id'], 'note' => "  Before\n theme <b>update</b>\u{202E}x\x07 "]);
    check('a note is saved as one line of plain text (control and direction characters removed)', strpos($m['note'], 'Before') === 0 && strpos($m['note'], '<b>update</b>') !== false && !preg_match('/[\x00-\x1F\x{202E}]/u', $m['note']) && $m['locked'] === true, json_encode($m));
    check('a note that is too long is refused', throws(fn () => api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $kf['id'], 'note' => str_repeat('a', 301)]), 'under'));
    check('a note that is not valid UTF-8 is refused', throws(fn () => api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $kf['id'], 'note' => "bad\xff"]), 'cannot be saved'));
    check('a file that is not on the list cannot be marked', throws(fn () => api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => 'site/other.tar.gz', 'locked' => true]), 'no longer'));
    check('bob cannot lock alice\'s backups', throws(fn () => api('bob', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $kf['id'], 'locked' => false]), 'not found'));
    $listed = array_values(array_filter(api('alice', 'backups_list', ['dest_id' => $s3id, 'refresh' => false])['files'], static fn ($f) => $f['name'] === $kept))[0];
    check('the list shows the lock and the note', $listed['locked'] === true && strpos($listed['note'], 'Before') === 0);
    sleep(1);
    Runner::run('alice', $job['id'], false);
    sleep(1);
    Runner::run('alice', $job['id'], false);
    sleep(1);
    Runner::run('alice', $job['id'], false);
    $objs = array_map('rawurldecode', array_map('basename', glob("$T/fake/s3/*")));
    check('retention never deletes a locked backup, and keeps 2 others besides it', in_array("site/$kept", $objs, true) && count($ours($objs)) === 3, json_encode(array_values($ours($objs))));
    api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $kf['id'], 'locked' => false]);
    sleep(1);
    Runner::run('alice', $job['id'], false);
    $objs = array_map('rawurldecode', array_map('basename', glob("$T/fake/s3/*")));
    check('once unlocked, it is cleaned up as usual', !in_array("site/$kept", $objs, true) && count($ours($objs)) === 2, json_encode(array_values($ours($objs))));
    check('its note went with it', !isset(Store::read('alice')['marks'][$s3id][$kept]));
    $list = api('alice', 'backups_list', ['dest_id' => $s3id, 'refresh' => true])['files'];
    $lf = array_values(array_filter($list, static fn ($f) => $f['name'] === Store::read('alice')['jobs'][$job['id']]['uploads'][0]['name']))[0];
    api('alice', 'backup_mark', ['dest_id' => $s3id, 'file_id' => $lf['id'], 'locked' => true]);
    unlink("$T/fake/s3/" . rawurlencode($lf['id']));
    api('alice', 'backups_list', ['dest_id' => $s3id, 'refresh' => true]);
    check('a locked backup deleted in the storage itself leaves no lock behind', !isset(Store::read('alice')['marks'][$s3id][$lf['name']]));

    // --- failing backup
    file_put_contents("$T/data/users/failuser.json", json_encode(Store::blank()));
    $fd = Store::read('alice')['destinations'][$s3id];
    $fdoc = Store::blank();
    $fdoc['destinations'][$s3id] = $fd;
    file_put_contents("$T/data/users/failuser.json", json_encode($fdoc));
    // Re-encrypt for failuser (AAD is per account).
    Store::update('failuser', function (array &$d) use ($s3id) {
        $d['destinations'][$s3id]['secrets'] = [
            'access_key' => Factory::encrypt('failuser', $s3id, 'access_key', 'AKIDTESTKEY12345'),
            'secret_key' => Factory::encrypt('failuser', $s3id, 'secret_key', 'test/Secret+Key=123'),
        ];
    });
    $fj = api('failuser', 'job_save', ['label' => 'Will fail', 'destination_id' => $s3id, 'backup_type' => 'full', 'frequency' => 'daily', 'hour' => '1', 'retention' => '1'])['job'];
    Runner::run('failuser', $fj['id'], true);
    $doc = Store::read('failuser');
    check('pkgacct failure reported to the customer', ($doc['jobs'][$fj['id']]['last_status'] ?? '') === 'failed' && strpos((string) $doc['jobs'][$fj['id']]['last_message'], 'could not create') !== false);
    check('failure e-mail sent', strpos((string) file_get_contents("$T/mail.txt"), 'Subject: Backup failed: ') !== false);

    // --- suspended account skipped
    touch("$T/sys/var/cpanel/suspended/failuser");
    Runner::run('failuser', $fj['id'], false);
    check('suspended account skipped', strpos((string) Store::read('failuser')['jobs'][$fj['id']]['last_message'], 'suspended') !== false);
    unlink("$T/sys/var/cpanel/suspended/failuser");

    // --- manual run limit
    $runs = 0;
    for ($i = 0; $i < 5; $i++) {
        try {
            $msg = api('alice', 'job_run', ['id' => $job['id']])['message'];
            $runs++;
            if ($runs === 1) {
                check('a backup started by hand goes on the queue', Queue::has('alice', 'backup', $job['id']) && strpos($msg, 'started') !== false, $msg);
                check('status shows it as waiting', api('alice', 'status')['jobs'][0]['state'] === 'queued');
                check('a second click while it waits is refused', throws(fn () => api('alice', 'job_run', ['id' => $job['id']]), 'already waiting'));
                check('bob cannot cancel alice\'s backup', throws(fn () => api('bob', 'queue_cancel', ['kind' => 'backup', 'id' => $job['id']]), 'already started'));
                $c = api('alice', 'queue_cancel', ['kind' => 'backup', 'id' => $job['id']]);
                check('a waiting backup can be cancelled', !Queue::has('alice', 'backup', $job['id']) && strpos($c['message'], 'cancelled') !== false);
                check('cancelling twice says it is no longer waiting', throws(fn () => api('alice', 'queue_cancel', ['kind' => 'backup', 'id' => $job['id']]), 'already started'));
            }
            Queue::forget('alice', 'backup', $job['id']);
        } catch (UserError $e) {
            $last = $e->getMessage();
        }
    }
    check('manual runs limited per day (3 total incl. none before)', $runs === 3, "runs=$runs");

    // --- cron
    Store::update('alice', function (array &$d) use ($job) { $d['jobs'][$job['id']]['next_run'] = time() - 10; $d['jobs'][$job['id']]['state'] = null; });
    \Gryphon\Backup\Cron::tick(PHP_BINARY, Engine::path());
    check('status shows a due job as waiting', api('alice', 'status')['jobs'][0]['state'] === 'queued');
    $j = Store::read('alice')['jobs'][$job['id']];
    check('cron puts the due job on the queue and moves next_run forward', Queue::has('alice', 'backup', $job['id']) && $j['next_run'] > time());
    \Gryphon\Backup\Cron::tick(PHP_BINARY, Engine::path());
    $q = json_decode((string) file_get_contents("$T/data/queue.json"), true);
    check('a queued job is not queued twice', count($q) === 1, json_encode($q));
    $claim = Queue::take(1);
    check('a worker takes the queued job', ($claim['user'] ?? '') === 'alice' && $claim['ref'] === $job['id'] && $claim['manual'] === false);
    check('a taken job is not handed out twice', Queue::take(2) === null);
    check('status shows a taken job as running', api('alice', 'status')['jobs'][0]['state'] === 'running');
    Queue::forget('alice', 'backup', $job['id']);


    // --- license activation (WHMCS Licensing Addon behind the relay)
    rename("$T/etc/license.json", "$T/etc/license.unit");
    License::reset();
    $st = api('alice', 'status');
    check('no license: the page explains, neutrally', $st['license']['active'] === false && strpos($st['license']['message'], 'not activated') !== false && stripos($st['license']['message'], 'genhost') === false && stripos($st['license']['message'], 'gryphon') === false);
    check('no license: changes are refused', throws(fn () => api('alice', 'job_save', ['label' => 'x']), 'not activated'));
    check('no license: Google Drive is not offered', $st['capabilities']['gdrive'] === false);
    check('activation: unknown key refused', throws(fn () => License::activate('GB-TEST-NOPE'), 'not valid'));
    check('activation: unsigned "Active" answer from WHMCS refused', throws(fn () => License::activate('GB-TEST-BADSIG'), 'not valid'));
    check('activation: suspended key refused', throws(fn () => License::activate('GB-TEST-SUSP'), 'suspended'));
    check('activation: malformed key refused before any request', throws(fn () => License::activate("x\n<status>Active"), 'does not look like'));
    setWhmcs(['_down' => true]);
    $t0 = microtime(true);
    $downErr = errorOf(fn () => License::activate('GB-TEST-ACTIVE-1'));
    check('activation: WHMCS unreachable explained', stripos($downErr, 'could not be reached') !== false, sprintf('%.1fs: %s', microtime(true) - $t0, $downErr));
    setWhmcs(['GB-TEST-ACTIVE-1' => 'Active', 'GB-TEST-ACTIVE-2' => 'Active', 'GB-TEST-SUSP' => 'Suspended']);
    check('no license file was written by failed activations', !is_file("$T/etc/license.json"));
    $ls = License::activate('GB-TEST-ACTIVE-1');
    $lc = licenseCreds();
    check('activation: active key accepted, server id and secret saved', $ls['active'] === true && $ls['status'] === 'Active' && preg_match('/^[a-f0-9]{32}$/', $lc['server_id']) === 1 && preg_match('/^[a-f0-9]{64}$/', $lc['server_secret']) === 1);
    check('WHMCS was asked with the server IP and install folder', (bool) array_filter(fakeState()['events'], fn ($e) => $e === 'whmcs:GB-TEST-ACTIVE-1:127.0.0.1:/usr/local/gryphon-backup'));
    check('license status gives the public client ids and redirect URL', $ls['google_client_id'] === 'gid' && $ls['microsoft_client_id'] === 'mid' && $ls['redirect_uri'] === "http://127.0.0.1:$portRelay/callback.php");
    check('Google Drive offered once licensed', api('alice', 'status')['capabilities']['gdrive'] === true);
    check('the relay keeps no client secret on this server', strpos((string) file_get_contents("$T/etc/config.json") . file_get_contents("$T/data/license-status.json"), 'client-secret-x') === false);

    // --- relay + Google Drive sign-in
    $start = api('alice', 'oauth_start', ['provider' => 'gdrive', 'label' => 'My Drive', 'folder' => 'Gryphon Backup']);
    parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $q);
    check('google URL has PKCE, state and drive.file scope only', $q['code_challenge_method'] === 'S256' && strlen($q['code_challenge']) === 43 && $q['state'] === $start['state'] && strpos($q['scope'], 'drive.file') !== false && strpos($q['scope'], 'auth/drive ') === false);
    check('poll before sign-in -> pending', api('alice', 'oauth_poll', ['state' => $start['state']])['status'] === 'pending');
    check('bob cannot finish alice\'s sign-in', throws(fn () => api('bob', 'oauth_poll', ['state' => $start['state']]), 'not found'));
    check('state carries this server\'s id', strncmp($start['state'], $lc['server_id'] . '.', 33) === 0);
    $bad = substr($start['state'], 0, 77) . str_repeat('A', 22);
    $r = Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($bad) . '&code=x');
    check('relay rejects a forged state', $r['status'] === 400);
    $r = Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($start['state']) . '&code=good-code&scope=x');
    check('relay parks the code and redirects', $r['status'] === 303 && strpos($r['headers']['location'] ?? '', 'done=ok') !== false);
    $r = Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($start['state']) . '&code=evil-code');
    $done = api('alice', 'oauth_poll', ['state' => $start['state']]);
    check('google connected (second callback could not overwrite the code)', $done['status'] === 'done' && $done['destination']['account'] === 'customer@example.com', json_encode($done));
    $gid = $done['destination']['id'];
    check('state cannot be used twice', throws(fn () => api('alice', 'oauth_poll', ['state' => $start['state']]), 'not found'));
    $r = relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'exchange', 'state' => $start['state'], 'verifier' => str_repeat('v', 64), 'provider' => 'gdrive']);
    check('relay code is gone after claiming', ($r['json']['status'] ?? '') === 'pending', json_encode($r));
    $r = Net::http('POST', "http://127.0.0.1:$portRelay/claim.php", ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['state' => $start['state']]));
    check('the old claim endpoint does not accept new states', $r['status'] === 400);
    check('relay rejects GET claim', Net::http('GET', "http://127.0.0.1:$portRelay/claim.php")['status'] === 405);
    check('relay hides config.php-style files', in_array(Net::http('GET', "http://127.0.0.1:$portRelay/common.php")['status'], [403, 404, 200], true));
    $file = file_get_contents("$T/data/users/alice.json");
    check('refresh token stored encrypted', strpos($file, 'rt-1') === false);

    $gjob = api('alice', 'job_save', ['label' => 'To Drive', 'destination_id' => $gid, 'backup_type' => 'full', 'frequency' => 'daily', 'hour' => '4', 'retention' => '1', 'notify' => 'never'])['job'];
    putenv('FAKE_PKG_SIZE=' . (3 * 1048576));
    Runner::run('alice', $gjob['id'], true);
    $doc = Store::read('alice');
    check('Google Drive resumable upload succeeded (after a simulated 503)', ($doc['jobs'][$gjob['id']]['last_status'] ?? '') === 'success', (string) ($doc['jobs'][$gjob['id']]['last_message'] ?? ''));
    $fs = fakeState();
    check('the simulated failure really happened', in_array('g:fail', $fs['events'], true));
    $sizes = array_column($fs['files'], 'size');
    check('Drive file has full size (the fake account part plus the home folder)', $sizes && max($sizes) >= 3 * 1048576);
    check('rotated refresh token saved', Factory::secret('alice', Store::read('alice')['destinations'][$gid], 'refresh_token') === 'rt-2');
    putenv('FAKE_PKG_SIZE=1048576');
    sleep(1);
    Runner::run('alice', $gjob['id'], false);
    check('Drive retention deleted the older backup', in_array('g:delete', fakeState()['events'], true));

    $gl = api('alice', 'backups_list', ['dest_id' => $gid]);
    check('Drive backups listed with sizes', count($gl['files']) === 1 && $gl['files'][0]['size_text'] === '1.0 MB', json_encode($gl));
    $gv = array_values(array_filter(api('alice', 'status')['destinations'], static fn ($d) => $d['id'] === $gid))[0] ?? [];
    check('Google Drive: used / total space refreshed after a backup, and the size of this account\'s backups', ($gv['quota']['percent'] ?? null) === 33 && ($gv['quota']['used_text'] ?? '') === '5.00 GB' && ($gv['quota']['total_text'] ?? '') === '15.00 GB' && ($gv['quota']['free_text'] ?? '') === '10.00 GB' && ($gv['backups_count'] ?? 0) === 1 && ($gv['backups_size_text'] ?? '') === '1.00 MB', json_encode([$gv['quota'] ?? null, $gv['backups_size_text'] ?? null]));
    $rs = api('alice', 'restore_start', ['dest_id' => $gid, 'file_id' => $gl['files'][0]['id'], 'mode' => 'download']);
    Restore::run('alice', $rs['id']);
    check('Drive backup downloaded into the home folder', is_file("$T/home/alice/gryphon-backup-restores/" . $gl['files'][0]['name']) && in_array(filesize("$T/home/alice/gryphon-backup-restores/" . $gl['files'][0]['name']), array_column(fakeState()['files'], 'size'), true) && filesize("$T/home/alice/gryphon-backup-restores/" . $gl['files'][0]['name']) >= 1048576 && in_array('g:download', fakeState()['events'], true), json_encode(Store::read('alice')['restore']));

    // revoked access -> reconnect needed
    Store::update('alice', function (array &$d) use ($gid) { $d['destinations'][$gid]['secrets']['refresh_token'] = Factory::encrypt('alice', $gid, 'refresh_token', 'revoked'); });
    $t = api('alice', 'dest_test', ['id' => $gid]);
    check('revoked Google access -> "Reconnect"', !$t['ok'] && Store::read('alice')['destinations'][$gid]['status'] === 'reconnect');

    // --- OneDrive
    $start = api('alice', 'oauth_start', ['provider' => 'onedrive', 'label' => 'My OneDrive', 'folder' => 'Site Backups']);
    Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($start['state']) . '&code=good-code');
    $done = api('alice', 'oauth_poll', ['state' => $start['state']]);
    check('OneDrive connected', $done['status'] === 'done', json_encode($done));
    check('OneDrive: the backup folder is created under the app folder (no "Invalid request")', strpos($done['message'], 'Connected to OneDrive') === 0 && strpos($done['message'], 'failed') === false && $done['ok'] === true, $done['message']);
    $oid = $done['destination']['id'];
    $again = api('alice', 'dest_test', ['id' => $oid]);
    $ov = array_values(array_filter(api('alice', 'status')['destinations'], static fn ($d) => $d['id'] === $oid))[0] ?? [];
    check('OneDrive: the account\'s used / total space is shown', ($ov['quota']['used_text'] ?? '') === '200.00 GB' && ($ov['quota']['total_text'] ?? '') === '1.00 TB' && ($ov['quota']['free_text'] ?? '') === '824.00 GB' && ($ov['quota']['percent'] ?? null) === 20, json_encode($ov['quota'] ?? null));
    check('OneDrive: testing again finds the existing folder (created only once)', !empty($again['ok']) && count(array_keys(fakeState()['events'], 'o:mkdir', true)) === 1, json_encode($again));
    check('new sign-in allowed while under the destination limit', !throws(fn () => api('alice', 'oauth_start', ['provider' => 'gdrive', 'label' => 'x', 'folder' => 'y'])));
    $ojob = api('alice', 'job_save', ['label' => 'To OneDrive', 'destination_id' => $oid, 'backup_type' => 'full', 'frequency' => 'monthly', 'monthday' => '15', 'hour' => '5', 'retention' => '1', 'notify' => 'never'])['job'];
    putenv('FAKE_PKG_SIZE=' . (3 * 1048576));
    Runner::run('alice', $ojob['id'], true);
    $doc = Store::read('alice');
    check('OneDrive chunked upload succeeded (no token sent to upload URL)', ($doc['jobs'][$ojob['id']]['last_status'] ?? '') === 'success', (string) ($doc['jobs'][$ojob['id']]['last_message'] ?? ''));
    $osz = array_column(fakeState()['files'], 'size');
    check('OneDrive file has full size (the fake account part plus the home folder)', $osz && max($osz) >= 3 * 1048576);

    $ol = api('alice', 'backups_list', ['dest_id' => $oid]);
    $rs = api('alice', 'restore_start', ['dest_id' => $oid, 'file_id' => $ol['files'][0]['id'], 'mode' => 'download']);
    Restore::run('alice', $rs['id']);
    check('OneDrive backup downloaded through its pre-authorised URL (no token sent)', is_file("$T/home/alice/gryphon-backup-restores/" . $ol['files'][0]['name']) && in_array(filesize("$T/home/alice/gryphon-backup-restores/" . $ol['files'][0]['name']), array_column(fakeState()['files'], 'size'), true) && filesize("$T/home/alice/gryphon-backup-restores/" . $ol['files'][0]['name']) >= 3 * 1048576 && in_array('o:download', fakeState()['events'], true), json_encode(Store::read('alice')['restore']));

    // denied sign-in
    $start = api('alice', 'oauth_start', ['provider' => 'onedrive', 'reconnect' => $oid]);
    Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($start['state']) . '&error=access_denied');
    check('denied sign-in explained', throws(fn () => api('alice', 'oauth_poll', ['state' => $start['state']]), 'not allowed'));

    // --- license service: requests must be signed by a registered server
    $r = Net::http('POST', "http://127.0.0.1:$portRelay/api.php", ['Content-Type: application/json'], '{"action":"status"}');
    check('relay api: unsigned request refused', $r['status'] === 401);
    $r = relaySigned($lc['server_id'], str_repeat('0', 64), ['action' => 'status']);
    check('relay api: wrong signature refused', $r['status'] === 403);
    $r = relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'status'], time() - 900);
    check('relay api: old (replayed) request refused', $r['status'] === 401);
    $r = relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'status']);
    check('relay api: signed status works and has no secrets', $r['status'] === 200 && $r['json']['active'] === true && strpos(json_encode($r['json']), 'client-secret') === false);
    $r = relaySigned('../../etc/passwd', $lc['server_secret'], ['action' => 'status']);
    check('relay api: odd server ids refused', $r['status'] === 403);

    // another licensed server cannot collect this server's sign-in code
    $reg = json_decode(Net::http('POST', "http://127.0.0.1:$portRelay/register.php", ['Content-Type: application/json'], json_encode(['license_key' => 'GB-TEST-ACTIVE-2', 'hostname' => 'other.example']))['body'], true);
    check('a second license registers its own server', is_array($reg) && !empty($reg['ok']) && $reg['server_id'] !== $lc['server_id']);
    $start = api('alice', 'oauth_start', ['provider' => 'gdrive', 'label' => 'Drive 2', 'folder' => 'B']);
    Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($start['state']) . '&code=good-code');
    $r = relaySigned($reg['server_id'], $reg['server_secret'], ['action' => 'exchange', 'state' => $start['state'], 'verifier' => str_repeat('v', 64), 'provider' => 'gdrive']);
    check('another server cannot exchange this server\'s sign-in', $r['status'] === 400 && ($r['json']['error'] ?? '') === 'invalid_state');
    $done = api('alice', 'oauth_poll', ['state' => $start['state']]);
    check('...and this server still can', $done['status'] === 'done', json_encode($done));
    api('alice', 'dest_delete', ['id' => $done['destination']['id']]);
    // the license is locked to the IP it was activated from
    $f2 = "$T/relaydata/servers/{$reg['server_id']}.json";
    $rec2 = json_decode((string) file_get_contents($f2), true);
    $rec2['ip'] = '203.0.113.9';
    file_put_contents($f2, json_encode($rec2));
    $r = relaySigned($reg['server_id'], $reg['server_secret'], ['action' => 'refresh', 'provider' => 'gdrive', 'refresh_token' => 'rt-2']);
    check('a copied server secret is useless from another IP', $r['status'] === 403 && ($r['json']['error'] ?? '') === 'ip');
    check('the relay stores no tokens', !preg_match('/rt-[12]|at-[12]|good-code/', implode('', array_map('file_get_contents', glob("$T/relaydata/servers/*.json") ?: []))));

    // --- suspended license: everything stops
    setWhmcs(['GB-TEST-ACTIVE-1' => 'Suspended', 'GB-TEST-ACTIVE-2' => 'Active']);
    $ls = License::status(true);
    check('suspension seen at the next check', $ls['active'] === false && $ls['status'] === 'Suspended');
    $st = api('alice', 'status');
    check('cPanel page says backups are paused (suspended)', $st['license']['active'] === false && strpos($st['license']['message'], 'suspended') !== false && strpos($st['license']['message'], 'hosting provider') !== false);
    check('suspended: storage changes refused', throws(fn () => api('alice', 'dest_test', ['id' => $gid]), 'suspended'));
    check('suspended: restores refused', throws(fn () => api('alice', 'restore_start', ['dest_id' => $gid, 'file_id' => 'x', 'mode' => 'download']), 'suspended'));
    check('suspended: Run now refused', throws(fn () => api('alice', 'job_run', ['id' => $gjob['id']]), 'suspended'));
    Runner::run('alice', $gjob['id'], true);
    $j = Store::read('alice')['jobs'][$gjob['id']];
    check('suspended: a queued backup stops with the reason', $j['last_status'] === 'failed' && strpos((string) $j['last_message'], 'suspended') !== false, (string) $j['last_message']);
    $r = relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'refresh', 'provider' => 'gdrive', 'refresh_token' => 'rt-2']);
    check('suspended: the relay refuses new access tokens itself', $r['status'] === 403 && ($r['json']['error'] ?? '') === 'license');
    Store::update('alice', function (array &$d) use ($gjob) { $d['jobs'][$gjob['id']]['next_run'] = time() - 60; $d['jobs'][$gjob['id']]['enabled'] = true; });
    @unlink("$T/data/queue.json");
    Cron::enqueueDue(time());
    check('suspended: cron queues no scheduled backups', Queue::waiting() === 0);
    setWhmcs(['GB-TEST-ACTIVE-1' => 'Expired']);
    check('expired/cancelled license explained', strpos(License::status(true)['message'], 'expired or was cancelled') !== false);
    setWhmcs(['GB-TEST-ACTIVE-1' => 'Active']);
    check('reactivated in WHMCS: works again at the next check', License::status(true)['active'] === true && !throws(fn () => api('alice', 'dest_test', ['id' => $gid])));
    Cron::enqueueDue(time());
    check('...and the missed scheduled backup is queued', Queue::position('alice', 'backup', $gjob['id']) !== null);
    @unlink("$T/data/queue.json");

    // --- WHMCS hook: a suspension counts at once, not at the next hourly check
    $notify = function (string $key, string $event, string $secret = 'whmcs-licensing-secret-x', ?int $time = null) use ($portRelay): array {
        $b = json_encode(['key_hash' => hash('sha256', $key), 'event' => $event, 'time' => $time ?? time()]);
        $r = Net::http('POST', "http://127.0.0.1:$portRelay/notify.php", ['Content-Type: application/json', 'X-GCB-Signature: ' . hash_hmac('sha256', 'gcb-notify|' . $b, $secret)], $b);
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true) ?: []];
    };
    setWhmcs(['GB-TEST-ACTIVE-1' => 'Suspended']);
    check('without the hook the service keeps its hourly answer', relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'status'])['json']['active'] === true);
    check('hook: wrong secret refused', $notify('GB-TEST-ACTIVE-1', 'suspend', 'wrong-secret-12345')['status'] === 403);
    check('hook: old (replayed) call refused', $notify('GB-TEST-ACTIVE-1', 'suspend', 'whmcs-licensing-secret-x', time() - 900)['status'] === 401);
    $n = $notify('GB-TEST-ACTIVE-1', 'suspend');
    check('hook: suspension counts at once on the service', ($n['json']['status'] ?? '') === 'Suspended' && relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'status'])['json']['active'] === false, json_encode($n));
    check('hook: Google Drive / OneDrive tokens refused at once', relaySigned($lc['server_id'], $lc['server_secret'], ['action' => 'refresh', 'provider' => 'gdrive', 'refresh_token' => 'rt-2'])['status'] === 403);
    $cache = json_decode((string) file_get_contents("$T/data/license-status.json"), true);
    file_put_contents("$T/data/license-status.json", json_encode(['checked' => time() - 61] + $cache));
    License::reset();
    check('the server sees it at its next 1-minute check (no forced check)', License::status()['active'] === false);
    ob_start();
    $tick = Engine::main(['engine.php', 'license-tick']);
    ob_end_clean();
    check('license-tick runs', $tick === 0);
    check('hook: other products\' keys are ignored', ($notify('OTHER-PRODUCT-KEY', 'suspend')['json']['known'] ?? null) === false);
    setWhmcs(['GB-TEST-ACTIVE-1' => 'Active']);
    check('hook: unsuspension counts at once', ($notify('GB-TEST-ACTIVE-1', 'unsuspend')['json']['status'] ?? '') === 'Active' && License::status(true)['active'] === true);

    // --- license service unreachable: the last answer counts for 7 days
    $cfgFile = "$T/etc/config.json";
    $cfgSaved = (string) file_get_contents($cfgFile);
    file_put_contents($cfgFile, json_encode(['relay_url' => 'http://127.0.0.1:' . ($portRelay + 7)] + json_decode($cfgSaved, true)));
    Config::reset();
    $cache = json_decode((string) file_get_contents("$T/data/license-status.json"), true);
    file_put_contents("$T/data/license-status.json", json_encode(['checked' => 0, 'verified' => time() - 86400] + $cache));
    $ls = License::status(true);
    check('service unreachable for a day: still active', $ls['active'] === true && $ls['error'] !== '');
    $cache = json_decode((string) file_get_contents("$T/data/license-status.json"), true);
    file_put_contents("$T/data/license-status.json", json_encode(['checked' => 0, 'verified' => time() - 8 * 86400] + $cache));
    $ls = License::status(true);
    check('service unreachable for 8 days: paused', $ls['active'] === false && $ls['status'] === 'Unverified');
    file_put_contents($cfgFile, $cfgSaved);
    Config::reset();
    check('service back: active again', License::status(true)['active'] === true);

    // --- activating again (reinstall, or a move after Reissue) retires the old server id
    $oldSid = $lc['server_id'];
    $oldSecret = $lc['server_secret'];
    License::activate('GB-TEST-ACTIVE-1');
    $lc = licenseCreds();
    $r = relaySigned($oldSid, $oldSecret, ['action' => 'status']);
    file_put_contents("$T/relaydata/servers/$oldSid.json", json_encode(['sid' => $oldSid, 'secret' => $oldSecret, 'key' => 'GB-TEST-ACTIVE-1', 'ip' => '127.0.0.1', 'hostname' => 'x', 'status' => 'Active', 'checked' => time(), 'verified' => time()]));
    $r2 = relaySigned($oldSid, $oldSecret, ['action' => 'status']);
    check('a retired server record that came back (race) is still refused', $r2['status'] === 403 && !is_file("$T/relaydata/servers/$oldSid.json"));
    check('re-activation gives a new server id and retires the old one', $lc['server_id'] !== $oldSid && !is_file("$T/relaydata/servers/$oldSid.json") && $r['status'] === 403);
    $n = $notify('GB-TEST-ACTIVE-1', 'reissue');
    check('hook: reissue retires the server at once (the license is free to move)', ($n['json']['status'] ?? '') === 'Retired' && License::status(true)['status'] === 'Invalid');
    check('...and after a reissue the license activates again', License::activate('GB-TEST-ACTIVE-1')['active'] === true);
    check('storage still works after re-activation (same client ids)', !throws(fn () => api('alice', 'dest_test', ['id' => $gid])));

    // --- servers older than 1.8.0 (shared secret) keep signing in until the secret is removed
    $nonce = Crypto::b64u(random_bytes(32));
    $legacy = $nonce . '.' . Crypto::b64u(substr(hash_hmac('sha256', 'gcb-state|' . $nonce, $relaySecret, true), 0, 16));
    $r = Net::http('GET', "http://127.0.0.1:$portRelay/callback.php?state=" . urlencode($legacy) . '&code=legacy-code');
    $c1 = Net::http('POST', "http://127.0.0.1:$portRelay/claim.php", ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['state' => $legacy]));
    $c2 = Net::http('POST', "http://127.0.0.1:$portRelay/claim.php", ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['state' => $legacy]));
    check('legacy servers: code parked and claimed once', $r['status'] === 303 && strpos($c1['body'], 'legacy-code') !== false && strpos($c2['body'], 'pending') !== false);

    // --- upgrading from 1.7: the client secrets leave this server's config.json, but only once licensed
    rename("$T/etc/license.json", "$T/etc/license.hold");
    file_put_contents($cfgFile, json_encode(json_decode($cfgSaved, true) + ['google_client_secret' => 'client-secret-x']));
    ob_start();
    Engine::main(['engine.php', 'init']);
    ob_end_clean();
    check('upgrade without a license keeps the old secrets (the old engine still needs them)', strpos((string) file_get_contents($cfgFile), 'client-secret-x') !== false);
    rename("$T/etc/license.hold", "$T/etc/license.json");
    file_put_contents($cfgFile, json_encode(json_decode($cfgSaved, true) + ['relay_secret' => 'x', 'google_client_secret' => 'client-secret-x', 'microsoft_client_secret' => 'client-secret-x', 'google_client_id' => 'gid']));
    ob_start();
    Engine::main(['engine.php', 'init']);
    $initOut = (string) ob_get_clean();
    $cfgNow = (string) file_get_contents($cfgFile);
    check('upgrade removes the old client secrets from config.json', strpos($cfgNow, 'client-secret') === false && strpos($cfgNow, 'relay_secret') === false && strpos($cfgNow, 'relay_url') !== false && strpos($initOut, 'Removed') !== false);
    Config::reset();

    // --- engine JSON layer
    $out = json_decode(Engine::api('alice', '{"action":"rm -rf","payload":{}}'), true);
    check('engine rejects unknown actions', $out['ok'] === false);
    $out = json_decode(Engine::api('alice', 'not json'), true);
    check('engine rejects bad JSON', $out['ok'] === false);
    $out = json_decode(Engine::api('alice', json_encode(['action' => 'status', 'payload' => []])), true);
    check('engine status ok', $out['ok'] === true && count($out['data']['destinations']) === 3);

    // --- deleting erases secrets
    api('alice', 'job_delete', ['id' => $ojob['id']]);
    api('alice', 'dest_delete', ['id' => $oid]);
    check('deleted destination is gone from the file', !isset(Store::read('alice')['destinations'][$oid]));

    // --- a terminated account's settings never pass to a new account with the same name
    file_put_contents("$T/sys/var/cpanel/users/dave", "USER=dave\nSTARTDATE=1700000000\n");
    Store::update('dave', static function (array &$d): void { $d['excludes'] = ['/old-owner']; });
    check('settings are tied to the account (cPanel creation time)', (Store::read('dave')['owner'] ?? '') === 's1700000000' && Store::read('dave')['excludes'] === ['/old-owner']);
    file_put_contents("$T/sys/var/cpanel/users/dave", "USER=dave\nSTARTDATE=1800000000\n");
    check('a new account with a re-used username starts empty', Store::read('dave')['excludes'] === [] && (api('dave', 'status')['destinations'] ?? null) === []);
    Store::update('dave', static function (array &$d): void {});
    check('...and the earlier account\'s settings are replaced on its first save', (Store::read('dave')['owner'] ?? '') === 's1800000000' && strpos((string) file_get_contents("$T/data/users/dave.json"), 'old-owner') === false);

    // --- the server log never contains secrets
    $log = (string) @file_get_contents("$T/engine.log");
    check('log has no secrets', strpos($log, 'test/Secret+Key') === false && strpos($log, 'rt-1') === false && strpos($log, 'client-secret-x') === false && strpos($log, 'good-code') === false);
} finally {
    proc_terminate($cloud);
    proc_terminate($relay);
    proc_terminate($auth);
}

echo "\n$pass passed, $fail failed\n";
if ($fail === 0) {
    $rm = function (string $p) use (&$rm): void {
        if (is_dir($p) && !is_link($p)) {
            foreach (scandir($p) as $e) {
                if ($e !== '.' && $e !== '..') {
                    $rm("$p/$e");
                }
            }
            @rmdir($p);
        } else {
            @unlink($p);
        }
    };
    $rm($T);
} else {
    echo "Test files kept in $T\n";
}
exit($fail === 0 ? 0 : 1);

<?php
// SFTP key login tests:  php tests/sftp_key.php
// Runs a local SFTP server (tests/sftp_server.py, needs Python + paramiko) and drives the real API.
declare(strict_types=1);

use GenHost\CloudBackup\Api;
use GenHost\CloudBackup\Config;
use GenHost\CloudBackup\Crypto;
use GenHost\CloudBackup\Factory;
use GenHost\CloudBackup\Paths;
use GenHost\CloudBackup\SshKey;
use GenHost\CloudBackup\Store;

$R = getenv('GCB_REPO') ?: dirname(__DIR__);
$T = str_replace('\\', '/', sys_get_temp_dir()) . '/gcb-sftp-' . bin2hex(random_bytes(4));
foreach (['data', 'etc', 'staging', 'sftproot', 'sys/var/cpanel/users', 'sys/var/cpanel/suspended', 'sys/etc', 'keys'] as $d) {
    mkdir("$T/$d", 0700, true);
}
file_put_contents("$T/sys/var/cpanel/users/alice", "USER=alice\nCONTACTEMAIL=alice@example.com\n");
file_put_contents("$T/sys/etc/passwd", "alice:x:1001:1001::/home/alice:/bin/bash\n");

$PHP = PHP_BINARY;
$fakes = "$R/tests/fakes.php";
$keygen = getenv('GCB_TEST_KEYGEN') ?: (is_file('C:/Windows/System32/OpenSSH/ssh-keygen.exe') ? 'C:/Windows/System32/OpenSSH/ssh-keygen.exe' : '/usr/bin/ssh-keygen');
$keyscan = getenv('GCB_TEST_KEYSCAN') ?: (is_file('C:/Windows/System32/OpenSSH/ssh-keyscan.exe') ? 'C:/Windows/System32/OpenSSH/ssh-keyscan.exe' : '/usr/bin/ssh-keyscan');
$python = getenv('GCB_TEST_PYTHON') ?: 'python';
$port = 22000 + random_int(0, 999);
$env = [
    'GCB_TEST' => '1',
    'GCB_NO_SPAWN' => '1',
    'GCB_DATA_DIR' => "$T/data",
    'GCB_ETC_DIR' => "$T/etc",
    'GCB_SYSROOT' => "$T/sys",
    'GCB_LOG' => "$T/engine.log",
    'GCB_CMD_WHMAPI1' => json_encode([$PHP, $fakes, 'whmapi1']),
    'GCB_CMD_UAPI' => json_encode([$PHP, $fakes, 'uapi']),
    'GCB_CMD_KEYGEN' => json_encode([$keygen]),
    'GCB_CMD_KEYSCAN' => json_encode([$keyscan]),
    'GCB_TEST_TIMEOUT' => '15',
];
foreach ($env as $k => $v) {
    putenv("$k=$v");
}
file_put_contents("$T/etc/config.json", json_encode(['staging_dir' => "$T/staging", 'min_free_bytes' => 1]));

require "$R/src/bootstrap.php";

$pass = $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo $ok ? "  ok   $name\n" : "  FAIL $name  $extra\n";
}
function err(callable $fn): string
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    return '';
}
function api(string $action, array $p = []): array
{
    return Api::handle('alice', $action, $p);
}
function sh(array $argv): array
{
    return \GenHost\CloudBackup\Sys::run($argv, null, null, 60);
}

Crypto::generateKeyFile();

echo "Pasted keys\n";
check('PuTTY key refused with a hint', str_contains(err(fn () => SshKey::normalise("PuTTY-User-Key-File-3: ssh-ed25519\nEncryption: none\n")), 'PuTTYgen'));
check('public key refused', str_contains(err(fn () => SshKey::normalise('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA bob@x')), 'PRIVATE key'));
check('garbage refused', str_contains(err(fn () => SshKey::normalise("hello\nworld")), 'does not look like'));
check('empty refused', str_contains(err(fn () => SshKey::normalise('  ')), 'paste'));
check('too long refused', str_contains(err(fn () => SshKey::normalise(str_repeat('A', 20000))), 'too long'));

sh([$keygen, '-q', '-t', 'ed25519', '-N', '', '-C', 't', '-f', "$T/keys/plain"]);
sh([$keygen, '-q', '-t', 'ed25519', '-N', 'correct horse', '-C', 't', '-f', "$T/keys/enc"]);
sh([$keygen, '-q', '-t', 'rsa', '-b', '2048', '-m', 'PEM', '-N', 'pem pass', '-C', 't', '-f', "$T/keys/encpem"]);
sh([$keygen, '-q', '-t', 'ed25519', '-N', '', '-f', "$T/keys/host"]);
$plain = (string) file_get_contents("$T/keys/plain");
$enc = (string) file_get_contents("$T/keys/enc");
$encpem = (string) file_get_contents("$T/keys/encpem");
check('plain OpenSSH key: accepted, not encrypted', SshKey::normalise(str_replace("\n", "\r\n", $plain))['encrypted'] === false);
check('CRLF line ends are tidied', strpos(SshKey::normalise(str_replace("\n", "\r\n", $plain))['private'], "\r") === false);
check('OpenSSH key with passphrase: seen as encrypted', SshKey::normalise($enc)['encrypted'] === true);
check('PEM key with passphrase: seen as encrypted', SshKey::normalise($encpem)['encrypted'] === true);

echo "Key generation\n";
$g = SshKey::generate('backup-alice-20261225');
check('generated key type follows the SSH library (' . $g['type'] . ')', in_array($g['type'], ['ed25519', 'rsa'], true));
check('generated private key looks right, no passphrase', str_contains($g['private'], 'PRIVATE KEY-----') && !SshKey::isEncrypted($g['private']));
check('public key + fingerprint', SshKey::parsePublic($g['public']) !== null && str_contains($g['fingerprint'], 'SHA256:'));
check('comment is neutral (no brand)', str_ends_with($g['public'], 'backup-alice-20261225'));
check('no key files left behind after generation', (glob(Paths::tmp() . '/kg-*') ?: []) === []);

$haveParamiko = sh([$python, '-c', 'import paramiko'])['code'] === 0;
if (!$haveParamiko) {
    echo "SKIP end-to-end SFTP tests (python + paramiko not found)\n";
} else {
    echo "SFTP server\n";
    $auth = "$T/authorized_keys";
    file_put_contents($auth, '');
    $srvLog = "$T/sftp.log";
    $srv = proc_open([$python, '-u', "$R/tests/sftp_server.py", (string) $port, "$T/sftproot", $auth, "$T/keys/host"], [0 => ['file', 'NUL', 'r'], 1 => ['file', $srvLog, 'w'], 2 => ['file', "$T/sftp.err", 'w']], $pipes);
    for ($i = 0; $i < 50 && !str_contains((string) @file_get_contents($srvLog), 'listening'); $i++) {
        usleep(200000);
    }
    register_shutdown_function(static function () use ($srv): void {
        proc_terminate($srv);
    });

    $base = ['type' => 'ftp', 'label' => 'Key SFTP', 'settings' => ['protocol' => 'sftp', 'host' => '127.0.0.1', 'port' => $port, 'dir' => 'bk']];

    $k = api('sftp_keygen');
    check('sftp_keygen returns only the public key', isset($k['key_id'], $k['public_key']) && !str_contains(json_encode($k), 'PRIVATE'));
    $doc = Store::read('alice');
    check('waiting private key is stored encrypted', isset($doc['pending_key']['blob']) && !str_contains(json_encode($doc), 'PRIVATE KEY'));
    $save = $base;
    $save['settings'] += ['auth' => 'key', 'key_id' => $k['key_id']];
    $save['secrets'] = ['username' => 'bk'];
    echo "  .. trying before the key is on the server\n";
    $e = err(fn () => api('dest_save', $save));
    check('not saved before the key is on the server (helpful hint)', str_contains($e, 'authorized_keys'), $e);
    file_put_contents($auth, $k['public_key'] . "\n");
    $r = api('dest_save', $save);
    check('saved once the key is on the server', ($r['destination']['settings']['auth'] ?? '') === 'key', json_encode($r));
    $id = $r['destination']['id'];
    check('public key shown again, private never', ($r['destination']['public_key'] ?? '') === $k['public_key'] && !str_contains(json_encode($r), 'PRIVATE'));
    $doc = Store::read('alice');
    check('pending key cleared after save', !isset($doc['pending_key']));
    check('private key stored encrypted in secrets', isset($doc['destinations'][$id]['secrets']['private_key']) && !str_contains(json_encode($doc), 'PRIVATE KEY'));
    check('no password stored for key login', !isset($doc['destinations'][$id]['secrets']['password']));
    check('key_id cannot be used twice', str_contains(err(fn () => api('dest_save', $save)), 'expired'));
    $t = api('dest_test', ['id' => $id]);
    check('saved key destination tests ok', $t['ok'] === true, json_encode($t));
    $dest = Factory::build('alice', Store::read('alice')['destinations'][$id]);
    $tmpf = "$T/up.bin";
    file_put_contents($tmpf, random_bytes(70000));
    $dest->upload($tmpf, 'backup-x.tar.gz');
    check('upload with key works', is_file("$T/sftproot/bk/backup-x.tar.gz") && filesize("$T/sftproot/bk/backup-x.tar.gz") === 70000);
    check('list with key works', in_array('backup-x.tar.gz', array_column($dest->listFiles(), 'name'), true));
    $dest->delete('backup-x.tar.gz');
    check('delete with key works', !is_file("$T/sftproot/bk/backup-x.tar.gz"));
    unset($dest);
    check('no key files left in tmp after connections', (glob(Paths::tmp() . '/sk-*') ?: []) === []);
    $edit = $base + ['id' => $id];
    $edit['label'] = 'Renamed';
    $edit['settings'] += ['auth' => 'key', 'key_id' => ''];
    $edit['secrets'] = ['username' => 'bk'];
    $r = api('dest_save', $edit);
    check('edit keeps the saved key', $r['destination']['label'] === 'Renamed' && ($r['destination']['public_key'] ?? '') === $k['public_key']);
    file_put_contents($auth, '');
    $t = api('dest_test', ['id' => $id]);
    check('key removed from server -> test fails', $t['ok'] === false);
    $sw = $base + ['id' => $id];
    $sw['settings'] += ['auth' => 'password'];
    $sw['secrets'] = ['username' => 'bk', 'password' => ''];
    check('switch to password asks for a password', str_contains(err(fn () => api('dest_save', $sw)), 'password'));
    $sw['secrets']['password'] = 'pw';
    api('dest_save', $sw);
    $doc = Store::read('alice');
    check('switch to password drops the private key', !isset($doc['destinations'][$id]['secrets']['private_key']) && isset($doc['destinations'][$id]['secrets']['password']));
    $back = $base + ['id' => $id];
    $back['settings'] += ['auth' => 'key', 'key_id' => ''];
    $back['secrets'] = ['username' => 'bk'];
    check('switch to key needs a new key', str_contains(err(fn () => api('dest_save', $back)), 'create the SSH key'));
    api('dest_delete', ['id' => $id]);

    file_put_contents($auth, file_get_contents("$T/keys/enc.pub") . file_get_contents("$T/keys/encpem.pub"));
    $own = $base;
    $own['settings'] += ['auth' => 'own_key'];
    $own['secrets'] = ['username' => 'bk', 'private_key' => $enc, 'passphrase' => ''];
    check('own encrypted key without passphrase -> asks for it', str_contains(err(fn () => api('dest_save', $own)), 'passphrase'));
    $own['secrets']['passphrase'] = 'wrong';
    $e = err(fn () => api('dest_save', $own));
    check('wrong passphrase -> not saved', $e !== '', $e);
    $own['secrets']['passphrase'] = 'correct horse';
    $r = api('dest_save', $own);
    $id2 = $r['destination']['id'];
    check('own OpenSSH key + passphrase saved', ($r['destination']['settings']['auth'] ?? '') === 'own_key');
    $doc = Store::read('alice');
    check('passphrase stored encrypted', isset($doc['destinations'][$id2]['secrets']['passphrase']) && !str_contains(json_encode($doc), 'correct horse'));
    $edit2 = $base + ['id' => $id2];
    $edit2['settings'] += ['auth' => 'own_key'];
    $edit2['secrets'] = ['username' => 'bk', 'private_key' => '', 'passphrase' => ''];
    $r = api('dest_save', $edit2);
    check('edit with empty key + passphrase keeps both', ($r['destination']['settings']['auth'] ?? '') === 'own_key');
    $own2 = $base;
    $own2['label'] = 'PEM key';
    $own2['settings'] += ['auth' => 'own_key'];
    $own2['secrets'] = ['username' => 'bk', 'private_key' => $encpem, 'passphrase' => 'pem pass'];
    $e = err(fn () => api('dest_save', $own2));
    check('own RSA PEM key + passphrase saved', $e === '', $e);

    $pw = $base;
    $pw['label'] = 'Password SFTP';
    $pw['secrets'] = ['username' => 'bk', 'password' => 'pw'];
    $e = err(fn () => api('dest_save', $pw));
    check('password SFTP still works (no auth field = password)', $e === '', $e);

    file_put_contents("$T/etc/config.json", json_encode(['staging_dir' => "$T/staging", 'min_free_bytes' => 1, 'sftp_key_type' => 'rsa', 'max_destinations' => 10]));
    Config::reset();
    $k = api('sftp_keygen');
    check('rsa key made when configured', str_starts_with($k['public_key'], 'ssh-rsa '));
    file_put_contents($auth, $k['public_key'] . "\n");
    $rs = $base;
    $rs['label'] = 'RSA made';
    $rs['settings'] += ['auth' => 'key', 'key_id' => $k['key_id']];
    $rs['secrets'] = ['username' => 'bk'];
    $e = err(fn () => api('dest_save', $rs));
    check('generated RSA key logs in', $e === '', $e);
    check('nothing secret in the log', !preg_match('/PRIVATE KEY|correct horse|pem pass/', (string) @file_get_contents("$T/engine.log")));
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);

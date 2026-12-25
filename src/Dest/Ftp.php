<?php
declare(strict_types=1);

namespace GenHost\CloudBackup\Dest;

use GenHost\CloudBackup\Config;
use GenHost\CloudBackup\Fs;
use GenHost\CloudBackup\Log;
use GenHost\CloudBackup\Net;
use GenHost\CloudBackup\NetError;
use GenHost\CloudBackup\Paths;
use GenHost\CloudBackup\Sys;
use GenHost\CloudBackup\UserError;

/**
 * FTPS (explicit TLS), FTPS (implicit), SFTP and, only if the admin allows it, plain FTP.
 *
 * - FTPS: TLS is required for the login and the data (CURLUSESSL_ALL); certificates are verified
 *   unless the customer explicitly turns that off for a self-signed server.
 * - SFTP: the server's host key is recorded when the destination is saved (trust on first use)
 *   and every later connection must present the same key, so a man in the middle is refused.
 *   SFTP logs in with a password or with a private key (made for the customer by SshKey, or
 *   their own). The key is written to a root-only file only for the length of one connection.
 * - The PASV address the server sends is ignored (FTP bounce / SSRF protection).
 */
final class Ftp implements Destination
{
    public const DEFAULT_PORTS = ['ftps' => 21, 'ftps_implicit' => 990, 'sftp' => 22, 'ftp' => 21];

    private string $protocol;
    private string $host;
    private int $port;
    private string $user;
    private string $dir;
    private bool $dirAbs;
    private bool $verifyTls;
    private string $knownHosts;
    private ?string $ip;
    private ?string $khFile = null;
    private string $publicKey;

    /**
     * $password is the login password, or for key login ($privateKey set) the key's passphrase
     * ('' when the key has none).
     */
    public function __construct(array $s, string $username, private string $password, private ?string $privateKey = null)
    {
        if ($password !== '') {
            Log::addSecret($password);
        }
        $this->protocol = (string) $s['protocol'];
        $this->host = (string) $s['host'];
        $this->port = (int) $s['port'];
        $this->user = $username;
        $this->dir = (string) ($s['dir'] ?? '');
        $this->dirAbs = !empty($s['dir_abs']) && $this->dir !== '';
        $this->verifyTls = (bool) ($s['verify_tls'] ?? true);
        $this->knownHosts = (string) ($s['known_hosts'] ?? '');
        $this->publicKey = (string) ($s['public_key'] ?? '');
        if (!in_array($this->protocol, self::protocols(), true)) {
            throw new UserError('This connection type is not available on this server.');
        }
        if ($privateKey !== null && $this->protocol !== 'sftp') {
            throw new UserError('Key login is only available for SFTP.');
        }
        $this->ip = Net::resolvePublic($this->host);
    }

    public function __destruct()
    {
        if ($this->khFile !== null) {
            @unlink($this->khFile);
        }
    }

    public static function sftpAvailable(): bool
    {
        $v = curl_version();
        return in_array('sftp', $v['protocols'] ?? [], true) && (Net::testMode() || @is_executable(Sys::cmd('keyscan')[0]));
    }

    /** @return list<string> */
    public static function protocols(): array
    {
        $p = ['ftps', 'ftps_implicit'];
        if (self::sftpAvailable()) {
            $p[] = 'sftp';
        }
        if (Config::bool('allow_plain_ftp')) {
            $p[] = 'ftp';
        }
        return $p;
    }

    private function urlHost(): string
    {
        return strpos($this->host, ':') !== false ? '[' . $this->host . ']' : $this->host;
    }

    private function dirUrl(): string
    {
        $scheme = $this->protocol === 'sftp' ? 'sftp' : ($this->protocol === 'ftps_implicit' ? 'ftps' : 'ftp');
        $path = $this->dir === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $this->dir))) . '/';
        // Relative folders start at the login folder (SFTP "/~/", FTP plain path).
        // Absolute folders start at the server root (SFTP "/", FTP "/%2F" = CWD /).
        if ($this->dirAbs) {
            $base = $this->protocol === 'sftp' ? '/' : '/%2F';
        } else {
            $base = $this->protocol === 'sftp' ? '/~/' : '/';
        }
        return $scheme . '://' . $this->urlHost() . ':' . $this->port . $base . $path;
    }

    private function relPath(string $name): string
    {
        return ($this->dirAbs ? '/' : '') . ($this->dir === '' ? '' : $this->dir . '/') . $name;
    }

    /** @return array{ok:bool,body:string,error:string,uploaded:float} */
    private function curl(string $url, array $opts): array
    {
        $ch = curl_init($url);
        $proto = ['sftp' => CURLPROTO_SFTP, 'ftps_implicit' => CURLPROTO_FTPS][$this->protocol] ?? CURLPROTO_FTP;
        $o = Net::baseOptions() + [
            CURLOPT_PROTOCOLS => $proto,
            CURLOPT_USERNAME => $this->user,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_FTP_SKIP_PASV_IP => true,
            CURLOPT_FTP_USE_EPSV => true,
            CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        ];
        if (!$this->verifyTls) {
            $o[CURLOPT_SSL_VERIFYPEER] = false;
            $o[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        if ($this->protocol === 'ftps') {
            $o[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
            $o[CURLOPT_FTPSSLAUTH] = CURLFTPAUTH_TLS;
        }
        $keyFiles = [];
        if ($this->privateKey !== null) {
            // Key login only: never fall back to a password.
            $keyFiles = $this->writeKeyFiles();
            $o[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PUBLICKEY;
            $o[CURLOPT_SSH_PRIVATE_KEYFILE] = $keyFiles[0];
            // '' = libssh2 works the public key out from the private key.
            $o[CURLOPT_SSH_PUBLIC_KEYFILE] = $keyFiles[1] ?? '';
            if ($this->password !== '') {
                $o[CURLOPT_KEYPASSWD] = $this->password;
            }
        } else {
            $o[CURLOPT_PASSWORD] = $this->password;
            if ($this->protocol === 'sftp') {
                $o[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD | CURLSSH_AUTH_KEYBOARD;
            }
        }
        if ($this->protocol === 'sftp') {
            $o[CURLOPT_SSH_KNOWNHOSTS] = $this->knownHostsFile();
        }
        $pin = Net::pin($this->host, $this->port, $this->ip);
        if ($pin) {
            $o[CURLOPT_RESOLVE] = $pin;
        }
        try {
            curl_setopt_array($ch, $opts + $o);
            $body = curl_exec($ch);
            $res = [
                'ok' => $body !== false,
                'body' => is_string($body) ? $body : '',
                'error' => $body === false ? Log::redact(curl_error($ch)) : '',
                'uploaded' => (float) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD),
            ];
            curl_close($ch);
        } finally {
            foreach ($keyFiles as $f) {
                @unlink($f);
            }
        }
        return $res;
    }

    /**
     * The private key (and its public half when known) in root-only files for one connection;
     * removed as soon as that connection ends. Paths::tmp() itself is root 0700.
     * @return list<string>
     */
    private function writeKeyFiles(): array
    {
        Fs::ensureDir(Paths::tmp());
        $base = Paths::tmp() . '/sk-' . bin2hex(random_bytes(8));
        Fs::writeAtomic($base, (string) $this->privateKey);
        $files = [$base];
        if ($this->publicKey !== '') {
            Fs::writeAtomic($base . '.pub', $this->publicKey . "\n");
            $files[] = $base . '.pub';
        }
        return $files;
    }

    private function knownHostsFile(): string
    {
        if ($this->knownHosts === '') {
            throw new UserError('The SFTP server key is not recorded. Please edit and save this destination again.');
        }
        if ($this->khFile === null) {
            Fs::ensureDir(Paths::tmp());
            $this->khFile = Paths::tmp() . '/kh-' . bin2hex(random_bytes(8));
            Fs::writeAtomic($this->khFile, $this->knownHosts);
        }
        return $this->khFile;
    }

    private function failText(string $what, string $err): string
    {
        $hint = '';
        if ($this->privateKey !== null && (stripos($err, 'authentication') !== false || stripos($err, 'login') !== false || stripos($err, 'public key') !== false || stripos($err, 'Access denied') !== false)) {
            $hint = ' Check the user name, and that the public key is in ~/.ssh/authorized_keys of that user on the server (and the passphrase, for your own key).';
        } elseif (stripos($err, 'login') !== false || stripos($err, 'authentication') !== false || stripos($err, 'Access denied') !== false) {
            $hint = ' Check the user name and password.';
        } elseif (stripos($err, 'known_hosts') !== false || stripos($err, 'host key') !== false || stripos($err, 'fingerprint') !== false) {
            $hint = ' The server key changed since this destination was saved. If you expected that, edit and save it again.';
        } elseif (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false) {
            $hint = ' The server TLS certificate could not be verified.';
        }
        return "$what failed: $err.$hint";
    }

    public function test(): string
    {
        $name = '.genhost-cloudbackup-test-' . bin2hex(random_bytes(4));
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, 'ok');
        rewind($fh);
        $r = $this->curl($this->dirUrl() . rawurlencode($name), [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => 2, CURLOPT_TIMEOUT => 60]);
        fclose($fh);
        if (!$r['ok']) {
            throw new NetError($this->failText('Test upload', $r['error']));
        }
        $this->listFiles();
        $this->delete($name);
        return 'Connected to ' . $this->host . '. Upload, list and delete all work.';
    }

    public function upload(string $localPath, string $remoteName): void
    {
        $size = filesize($localPath);
        if ($size === false || $size <= 0) {
            throw new UserError('The backup file is empty.');
        }
        Net::retry(function () use ($localPath, $remoteName, $size): void {
            $fh = fopen($localPath, 'rb');
            try {
                $r = $this->curl($this->dirUrl() . rawurlencode($remoteName), [
                    CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $fh,
                    CURLOPT_INFILESIZE => $size,
                    CURLOPT_TIMEOUT => 0,
                ]);
            } finally {
                fclose($fh);
            }
            if (!$r['ok']) {
                throw new NetError($this->failText('Upload', $r['error']));
            }
            if ((int) $r['uploaded'] !== $size) {
                throw new NetError('Upload was incomplete.');
            }
        }, 3);
    }

    public function listFiles(): array
    {
        $r = Net::retry(function (): array {
            $r = $this->curl($this->dirUrl(), [CURLOPT_DIRLISTONLY => true]);
            if (!$r['ok']) {
                throw new NetError($this->failText('Listing files', $r['error']));
            }
            return $r;
        }, 3);
        $out = [];
        foreach (preg_split('/\r?\n/', $r['body']) ?: [] as $line) {
            $name = basename(trim($line));
            if ($name !== '' && $name !== '.' && $name !== '..') {
                $out[] = ['id' => $name, 'name' => $name];
            }
        }
        return $out;
    }

    /**
     * File sizes from a long directory listing (Unix "ls -l" style, which SFTP and most FTP
     * servers send, or the Windows/IIS style). Files it cannot read are simply left out.
     * @return array<string,int> name => size
     */
    public function listSizes(): array
    {
        $r = $this->curl($this->dirUrl(), []);
        if (!$r['ok']) {
            return [];
        }
        return self::parseLongList($r['body']);
    }

    /** @return array<string,int> */
    public static function parseLongList(string $body): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (preg_match('/^-\S{9}\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\w{3}\s+\d{1,2}\s+[\d:]{4,5}\s+(.+)$/D', $line, $m)) {
                $out[$m[2]] = (int) $m[1];
            } elseif (preg_match('/^\d{2}-\d{2}-\d{2,4}\s+\d{1,2}:\d{2}(?:AM|PM)?\s+(\d+)\s+(.+)$/Di', $line, $m)) {
                $out[$m[2]] = (int) $m[1];
            }
        }
        return $out;
    }

    public function download(string $id, string $localPath): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $id) || $id === '.' || $id === '..') {
            throw new UserError('Invalid file name.');
        }
        Net::retry(function () use ($id, $localPath): void {
            $fh = fopen($localPath, 'wb');
            try {
                $r = $this->curl($this->dirUrl() . rawurlencode($id), [CURLOPT_RETURNTRANSFER => false, CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 0, CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_NONE]);
            } finally {
                fclose($fh);
            }
            if (!$r['ok']) {
                throw new NetError($this->failText('Download', $r['error']));
            }
        }, 3);
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $id) || $id === '.' || $id === '..') {
            throw new UserError('Invalid file name.');
        }
        // FTP: POSTQUOTE runs inside the folder after the listing. SFTP: paths are relative to the login folder.
        $cmd = $this->protocol === 'sftp' ? 'rm "' . $this->relPath($id) . '"' : 'DELE ' . $id;
        $r = $this->curl($this->dirUrl(), [CURLOPT_DIRLISTONLY => true, CURLOPT_POSTQUOTE => [$cmd]]);
        if (!$r['ok']) {
            throw new NetError($this->failText('Deleting a file', $r['error']));
        }
    }

    /**
     * Read the SFTP server's host keys (via the checked, pinned IP) for trust on first use.
     * @return array{known_hosts:string,fingerprints:list<string>}
     */
    public static function scanHostKeys(string $host, int $port): array
    {
        $target = Net::resolvePublic($host) ?? $host;
        $r = Sys::run(array_merge(Sys::cmd('keyscan'), ['-T', '10', '-p', (string) $port, '-t', 'ed25519,ecdsa,rsa', $target]), null, null, 40);
        $name = $port === 22 ? $host : "[$host]:$port";
        $lines = [];
        $fps = [];
        foreach (preg_split('/\r?\n/', $r['out']) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) < 3 || $parts[0] === '' || $parts[0][0] === '#') {
                continue;
            }
            [, $type, $key] = $parts;
            if (!preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521))$/D', $type) || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#D', $key)) {
                continue;
            }
            $lines[] = "$name $type $key";
            $fps[] = $type . ' SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode($key), true)), '=');
        }
        if (!$lines) {
            throw new UserError('Could not read the SFTP server key. Check the server name and port.');
        }
        return ['known_hosts' => implode("\n", $lines) . "\n", 'fingerprints' => $fps];
    }
}

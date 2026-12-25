<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * SSH keys for SFTP key login.
 *
 * - generate(): a new key pair made on this server with ssh-keygen. The private key never leaves
 *   the server (it is stored encrypted, see Factory) and the customer copies only the public key.
 * - normalise(): checks a private key the customer pasted (their own key).
 *
 * Passphrases are never put on a command line (other users could read it in the process list).
 */
final class SshKey
{
    public const MAX_KEY_BYTES = 16384;

    /** ed25519 where the SSH library can use it, else RSA 4096 (PEM, readable by any libssh2). */
    public static function keyType(): string
    {
        $want = Config::str('sftp_key_type');
        if ($want === 'ed25519' || $want === 'rsa') {
            return $want;
        }
        $lib = (string) (curl_version()['libssh_version'] ?? '');
        if (preg_match('#^libssh/#', $lib)) {
            return 'ed25519';
        }
        if (preg_match('#^libssh2/(\d+)\.(\d+)#', $lib, $m) && ((int) $m[1] > 1 || (int) $m[2] >= 9)) {
            return 'ed25519';
        }
        return 'rsa';
    }

    /**
     * @return array{private:string,public:string,fingerprint:string,type:string}
     */
    public static function generate(string $comment): array
    {
        if (!preg_match('/^[A-Za-z0-9@._-]{1,80}$/D', $comment)) {
            $comment = 'backup';
        }
        $type = self::keyType();
        Fs::ensureDir(Paths::tmp());
        $dir = Paths::tmp() . '/kg-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            throw new \RuntimeException('Could not make a folder for the new key.');
        }
        $file = $dir . '/id';
        try {
            $args = $type === 'rsa' ? ['-t', 'rsa', '-b', '4096', '-m', 'PEM'] : ['-t', 'ed25519'];
            // -N '' : no passphrase. The key is encrypted at rest by us instead.
            $r = Sys::run(array_merge(Sys::cmd('keygen'), ['-q'], $args, ['-N', '', '-C', $comment, '-f', $file]), null, null, 60);
            $priv = Fs::read($file);
            $pub = Fs::read($file . '.pub');
            if ($r['code'] !== 0 || $priv === null || $pub === null) {
                Log::error('ssh-keygen failed: ' . substr($r['err'], -500));
                throw new UserError('Could not create an SSH key on this server. Please try again or use a password.');
            }
        } finally {
            @unlink($file);
            @unlink($file . '.pub');
            @rmdir($dir);
        }
        $pub = trim($pub);
        $parsed = self::parsePublic($pub);
        if ($parsed === null) {
            throw new \RuntimeException('ssh-keygen made a public key that could not be read.');
        }
        return ['private' => self::normaliseNewlines($priv), 'public' => $pub, 'fingerprint' => $parsed['fingerprint'], 'type' => $type];
    }

    /** @return array{type:string,fingerprint:string}|null */
    public static function parsePublic(string $line): ?array
    {
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        if (count($parts) < 2 || !preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521))$/D', $parts[0]) || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#D', $parts[1])) {
            return null;
        }
        $bin = base64_decode($parts[1], true);
        if ($bin === false || $bin === '') {
            return null;
        }
        return ['type' => $parts[0], 'fingerprint' => $parts[0] . ' SHA256:' . rtrim(base64_encode(hash('sha256', $bin, true)), '=')];
    }

    /**
     * Check and tidy a private key the customer pasted.
     * @return array{private:string,encrypted:bool}
     */
    public static function normalise(mixed $v): array
    {
        if (!is_string($v) || trim($v) === '') {
            throw new UserError('Please paste your private key.');
        }
        if (strlen($v) > self::MAX_KEY_BYTES || !preg_match('//u', $v)) {
            throw new UserError('That private key is too long or contains characters that are not allowed.');
        }
        $key = self::normaliseNewlines(trim($v));
        if (strpos($key, 'PuTTY-User-Key-File') === 0) {
            throw new UserError('This is a PuTTY (.ppk) key. In PuTTYgen choose Conversions > Export OpenSSH key, then paste that here.');
        }
        if (preg_match('/^ssh-|^ecdsa-/', $key)) {
            throw new UserError('This is a public key. Paste the PRIVATE key here (it starts with -----BEGIN).');
        }
        if (!preg_match('/^-----BEGIN (OPENSSH|RSA|EC|ENCRYPTED)? ?PRIVATE KEY-----\n[A-Za-z0-9+\/=\n:, -]+\n-----END (OPENSSH|RSA|EC|ENCRYPTED)? ?PRIVATE KEY-----\n$/D', $key . "\n")) {
            throw new UserError('That does not look like an SSH private key. It must start with -----BEGIN and end with -----END ... PRIVATE KEY-----.');
        }
        if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $key)) {
            throw new UserError('That private key contains characters that are not allowed.');
        }
        return ['private' => $key . "\n", 'encrypted' => self::isEncrypted($key)];
    }

    /** Is the pasted key protected by a passphrase? Read from the key itself, no tools needed. */
    public static function isEncrypted(string $key): bool
    {
        if (strpos($key, '-----BEGIN ENCRYPTED PRIVATE KEY-----') === 0 || strpos($key, 'Proc-Type: 4,ENCRYPTED') !== false) {
            return true;
        }
        if (strpos($key, '-----BEGIN OPENSSH PRIVATE KEY-----') === 0) {
            $b64 = preg_replace('/-----[A-Z ]+-----|\s+/', '', $key);
            $bin = base64_decode((string) $b64, true);
            $magic = "openssh-key-v1\0";
            if (is_string($bin) && strncmp($bin, $magic, strlen($magic)) === 0 && strlen($bin) >= strlen($magic) + 4) {
                $len = unpack('N', substr($bin, strlen($magic), 4))[1];
                $cipher = substr($bin, strlen($magic) + 4, min($len, 64));
                return $cipher !== 'none';
            }
        }
        return false;
    }

    private static function normaliseNewlines(string $s): string
    {
        return str_replace(["\r\n", "\r"], "\n", $s);
    }
}

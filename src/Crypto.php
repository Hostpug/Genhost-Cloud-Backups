<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * Encryption for every saved secret (passwords, keys, tokens).
 *
 * AES-256-GCM with a random 96-bit nonce per value. The key is derived (HKDF-SHA256) from a
 * 32-byte master key in /etc/genhost-cloudbackup/master.key (root, 0600), which never sits next
 * to the data it protects. Each value is bound to its owner, destination and field through the
 * GCM associated data, so a ciphertext copied into another account or field will not decrypt.
 */
final class Crypto
{
    private const PREFIX = 'gcb1:';
    private const CIPHER = 'aes-256-gcm';

    private static ?string $key = null;

    /** Create the master key if it does not exist. Returns true when a new key was made. */
    public static function generateKeyFile(): bool
    {
        $file = Paths::keyFile();
        if (file_exists($file) || is_link($file)) {
            return false;
        }
        Fs::ensureDir(dirname($file));
        $fh = fopen($file, 'xb');
        try {
            @chmod($file, 0600);
            if (fwrite($fh, random_bytes(32)) !== 32) {
                throw new \RuntimeException('Could not write the encryption key.');
            }
        } finally {
            fclose($fh);
        }
        return true;
    }

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $file = Paths::keyFile();
        if (is_link($file) || !is_file($file)) {
            throw new \RuntimeException('The encryption key is missing. Run the installer again.');
        }
        if (Sys::isRoot()) {
            $st = stat($file);
            if ($st['uid'] !== 0 || ($st['mode'] & 0077) !== 0) {
                throw new \RuntimeException("$file must be owned by root with mode 0600.");
            }
        }
        $raw = file_get_contents($file);
        if (!is_string($raw) || strlen($raw) !== 32) {
            throw new \RuntimeException('The encryption key is damaged.');
        }
        self::$key = hash_hkdf('sha256', $raw, 32, 'genhost-cloudbackup/v1/secrets');
        return self::$key;
    }

    /** For tests: forget the cached key. */
    public static function reset(): void
    {
        self::$key = null;
    }

    public static function encrypt(string $plain, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($ct === false || strlen($tag) !== 16) {
            throw new \RuntimeException('Encryption failed.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $blob, string $aad): string
    {
        if (strncmp($blob, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            throw new \RuntimeException('Unknown secret format.');
        }
        $raw = base64_decode(substr($blob, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('A saved secret is damaged.');
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $aad);
        if ($plain === false) {
            throw new \RuntimeException('A saved secret could not be decrypted (wrong key or changed data).');
        }
        return $plain;
    }

    public static function randomId(): string
    {
        return bin2hex(random_bytes(8));
    }

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}

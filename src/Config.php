<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/** Server settings from /etc/gryphon-backup/config.json (root, 0600: it holds the OAuth client secrets). */
final class Config
{
    private static ?array $data = null;

    public static function defaults(): array
    {
        return [
            'brand' => 'Gryphon Backup',
            'relay_url' => '',
            'relay_secret' => '',
            'google_client_id' => '',
            'google_client_secret' => '',
            'microsoft_client_id' => '',
            'microsoft_client_secret' => '',
            'allow_plain_ftp' => false,
            'max_destinations' => 5,
            'max_jobs' => 5,
            'max_retention' => 30,
            'max_parallel' => 3,
            'manual_runs_per_day' => 3,
            'restores_per_day' => 5,
            // Mailboxes larger than this are left out of backups (0 = never). 5 GB.
            'mail_skip_bytes' => 5368709120,
            // CloudLinux: 'auto' runs restores inside the account's CageFS when it has one; 'off' never.
            'cagefs' => 'auto',
            // Archive files (.zip, .tar.gz, .sql...) larger than this are left out (0 = never). 100 MB.
            'archive_skip_bytes' => 104857600,
            // What every backup leaves out. Replace the whole list here, or keep it and add to exclude_add.
            'exclude' => Exclude::DEFAULTS,
            'exclude_add' => [],
            'staging_dir' => '/home/.gryphon-backup',
            'min_free_bytes' => 2147483648,
            'notify_from' => '',
            // SFTP keys the plugin makes: auto (ed25519 when the SSH library supports it, else RSA 4096), ed25519 or rsa.
            'sftp_key_type' => 'auto',
        ];
    }

    public static function all(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }
        $data = self::defaults();
        $file = Paths::configFile();
        $raw = Fs::read($file);
        if ($raw !== null) {
            if (Sys::isRoot()) {
                $st = stat($file);
                if ($st['uid'] !== 0 || ($st['mode'] & 0077) !== 0) {
                    throw new \RuntimeException("$file must be owned by root with mode 0600.");
                }
            }
            $json = json_decode($raw, true);
            if (!is_array($json)) {
                throw new \RuntimeException("$file is not valid JSON.");
            }
            foreach ($json as $k => $v) {
                if (array_key_exists($k, $data) && gettype($v) === gettype($data[$k])) {
                    $data[$k] = $v;
                }
            }
        }
        return self::$data = $data;
    }

    public static function reset(): void
    {
        self::$data = null;
    }

    public static function str(string $key): string
    {
        return (string) (self::all()[$key] ?? '');
    }

    public static function int(string $key): int
    {
        return (int) (self::all()[$key] ?? 0);
    }

    public static function bool(string $key): bool
    {
        return (bool) (self::all()[$key] ?? false);
    }

    public static function relayReady(): bool
    {
        $url = self::str('relay_url');
        $ok = strncmp($url, 'https://', 8) === 0 || (Net::testMode() && strncmp($url, 'http://', 7) === 0);
        return $ok && strlen(self::str('relay_secret')) >= 32;
    }

    public static function stagingDir(): string
    {
        $dir = rtrim(self::str('staging_dir'), '/');
        if (!preg_match('#^/[A-Za-z0-9._/-]+$#D', $dir) && !Net::testMode()) {
            throw new \RuntimeException('staging_dir in config.json is not a valid absolute path.');
        }
        return $dir;
    }
}

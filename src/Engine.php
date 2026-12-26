<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/** Command-line entry points (bin/engine.php). Always run as root. */
final class Engine
{
    public static function path(): string
    {
        return dirname(__DIR__) . '/bin/engine.php';
    }

    public static function main(array $argv): int
    {
        if (PHP_SAPI !== 'cli') {
            return 1;
        }
        if (!Sys::isRoot() && !Net::testMode()) {
            fwrite(STDERR, "This must run as root.\n");
            return 1;
        }
        $cmd = $argv[1] ?? '';
        switch ($cmd) {
            case 'api':
                echo self::api((string) ($argv[2] ?? ''), (string) stream_get_contents(STDIN, 262144));
                return 0;
            case 'run':
                try {
                    Runner::run((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''), ($argv[4] ?? '') === 'manual');
                } catch (\Throwable $e) {
                    Log::internal($e, 'run');
                    return 1;
                }
                return 0;
            case 'restore':
                try {
                    Restore::run((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
                } catch (\Throwable $e) {
                    Log::internal($e, 'restore');
                    return 1;
                }
                return 0;
            case 'worker':
                try {
                    Cron::worker(max(1, (int) ($argv[2] ?? 1)));
                } catch (\Throwable $e) {
                    Log::internal($e, 'worker');
                    return 1;
                }
                return 0;
            case 'cron':
                try {
                    Cron::tick(PHP_BINARY, self::path());
                } catch (\Throwable $e) {
                    Log::internal($e, 'cron');
                    return 1;
                }
                return 0;
            case 'init':
                return self::init();
            case 'check':
                return self::check();
            case 'license':
                return self::license();
            case 'license-status':
                return self::licenseStatus();
            case 'license-tick':
                // Every minute from cron: ask the license service when the last answer is a minute old.
                try {
                    License::status();
                } catch (\Throwable $e) {
                    Log::internal($e, 'license-tick');
                    return 1;
                }
                return 0;
        }
        fwrite(STDERR, "Usage: engine.php api USER | run USER JOB [manual] | restore USER ID | worker N | cron | init | check | license | license-status | license-tick\n");
        return 2;
    }

    /** One request from the cPanel page (via the AdminBin). Always answers JSON. */
    public static function api(string $user, string $input): string
    {
        try {
            $req = json_decode($input, true);
            if (!is_array($req) || !is_string($req['action'] ?? null) || !in_array($req['action'], Api::ACTIONS, true)) {
                throw new UserError('Invalid request.');
            }
            $payload = is_array($req['payload'] ?? null) ? $req['payload'] : [];
            $out = ['ok' => true, 'data' => Api::handle($user, $req['action'], $payload)];
        } catch (UserError $e) {
            $out = ['ok' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $out = ['ok' => false, 'error' => 'Something went wrong (reference ' . Log::internal($e, "api $user") . '). Please contact support.'];
        }
        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"ok":false,"error":"Encoding error."}';
    }

    private static function init(): int
    {
        foreach ([Paths::etc(), Paths::data(), Paths::users(), Paths::oauth(), Paths::locks(), Paths::tmp()] as $d) {
            Fs::ensureDir($d);
        }
        if (Crypto::generateKeyFile()) {
            echo "Created a new encryption key: " . Paths::keyFile() . "\n";
            echo "  Keep a copy of it somewhere safe. Without it, saved logins cannot be read and customers must enter them again.\n";
        }
        $cfg = Paths::configFile();
        if (!file_exists($cfg)) {
            Fs::writeAtomic($cfg, json_encode(Config::defaults(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            echo "Created $cfg\n";
        } elseif (is_file(License::file())) {
            // Only once licensed: until then an older engine on this server may still need them.
            self::dropOldSecrets($cfg);
        }
        @chmod($cfg, 0600);
        Fs::ensureDir(Config::stagingDir());
        Fs::ensureDir(Backup::snapDir(), 0711);
        return 0;
    }

    /**
     * Before 1.8.0 every server kept the Google / Microsoft client secrets and a shared relay secret in
     * config.json. Now only the license service has them: take them out of this server.
     */
    private static function dropOldSecrets(string $cfg): void
    {
        $raw = Fs::read($cfg);
        $j = $raw === null ? null : json_decode($raw, true);
        if (!is_array($j)) {
            return;
        }
        $old = ['relay_secret', 'google_client_id', 'google_client_secret', 'microsoft_client_id', 'microsoft_client_secret'];
        $found = array_values(array_intersect($old, array_keys($j)));
        if ($found === []) {
            return;
        }
        foreach ($found as $k) {
            unset($j[$k]);
        }
        Fs::writeAtomic($cfg, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo 'Removed from ' . $cfg . ' (now kept only by the license service): ' . implode(', ', $found) . "\n";
    }

    /** Activate the license. The key is read from standard input, so it never shows in the process list. */
    private static function license(): int
    {
        if (function_exists('posix_isatty') && @posix_isatty(STDIN)) {
            echo 'License key: ';
        }
        $key = trim((string) fgets(STDIN, 256));
        if ($key === '') {
            fwrite(STDERR, "No license key given.\n");
            return 2;
        }
        try {
            $s = License::activate($key);
        } catch (UserError $e) {
            fwrite(STDERR, 'License not activated: ' . $e->getMessage() . "\n");
            return 1;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'License not activated: ' . Log::redact($e->getMessage()) . "\n");
            return 1;
        }
        echo 'License activated. Status: ' . $s['status'] . "\n";
        return $s['active'] ? 0 : 1;
    }

    private static function licenseStatus(): int
    {
        try {
            $s = License::status(true);
        } catch (\Throwable $e) {
            fwrite(STDERR, Log::redact($e->getMessage()) . "\n");
            return 1;
        }
        echo self::licenseLine($s) . "\n";
        return $s['active'] ? 0 : 1;
    }

    private static function licenseLine(array $s): string
    {
        if ($s['status'] === 'Missing') {
            return 'License: not activated (run: engine.php license)';
        }
        $line = 'License: ' . $s['status'] . ($s['detail'] !== '' ? ' (' . $s['detail'] . ')' : '');
        if ($s['verified'] > 0) {
            $line .= ', last confirmed ' . date('Y-m-d H:i', $s['verified']);
        }
        if ($s['error'] !== '') {
            $line .= "\n  The license service could not be reached: " . $s['error'];
        }
        if ($s['active']) {
            $line .= "\n  Google Drive: " . ($s['google_client_id'] !== '' ? 'available' : 'not offered') . ', OneDrive: ' . ($s['microsoft_client_id'] !== '' ? 'available' : 'not offered');
        }
        return $line;
    }

    private static function check(): int
    {
        $ok = true;
        foreach (['curl', 'openssl', 'json', 'hash'] as $ext) {
            if (!extension_loaded($ext)) {
                echo "MISSING PHP extension: $ext\n";
                $ok = false;
            }
        }
        if (PHP_VERSION_ID < 80000) {
            echo "PHP 8.0 or newer is required.\n";
            $ok = false;
        }
        if (extension_loaded('openssl') && !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            echo "OpenSSL has no AES-256-GCM.\n";
            $ok = false;
        }
        echo 'CloudLinux CageFS: ' . (@is_executable(Sys::cmd('cagefs_enter')[0]) ? 'yes (restores run inside each caged account\'s CageFS)' : 'not installed') . "\n";
        echo 'Database restore: ' . (extension_loaded('mysqli') ? 'yes' : 'no (the PHP mysqli extension is missing)') . "\n";
        if (extension_loaded('curl') && is_dir(Paths::data())) {
            try {
                echo self::licenseLine(License::status()) . "\n";
            } catch (\Throwable $e) {
                echo 'License: ' . Log::redact($e->getMessage()) . "\n";
            }
        }
        if (extension_loaded('curl')) {
            echo 'SFTP support: ' . (\Gryphon\Backup\Dest\Ftp::sftpAvailable() ? 'yes' : 'no (curl has no SFTP, or ssh-keyscan is missing)') . "\n";
        }
        return $ok ? 0 : 1;
    }
}

<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * Server log (/var/log/genhost-cloudbackup.log, root 0600).
 * Every decrypted secret is registered here and scrubbed from anything written.
 */
final class Log
{
    /** @var array<string,bool> */
    private static array $secrets = [];

    public static function addSecret(?string $secret): void
    {
        if ($secret !== null && strlen($secret) >= 4) {
            self::$secrets[$secret] = true;
        }
    }

    public static function redact(string $msg): string
    {
        foreach (array_keys(self::$secrets) as $s) {
            $msg = str_replace((string) $s, '[redacted]', $msg);
        }
        $msg = (string) preg_replace('/(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i', '$1[redacted]', $msg);
        $msg = (string) preg_replace('/((?:access_token|refresh_token|id_token|client_secret|code_verifier|password|code|Signature)["\']?\s*[:=]\s*["\']?)[^"\'&\s,}]+/i', '$1[redacted]', $msg);
        // No control characters: one event is always one line.
        return (string) preg_replace('/[\x00-\x08\x0a-\x1f\x7f]+/', ' ', $msg);
    }

    public static function write(string $level, string $msg): void
    {
        $line = date('Y-m-d H:i:s') . " [$level] " . self::redact($msg) . "\n";
        $file = Paths::log();
        try {
            if (is_link($file)) {
                return;
            }
            $fh = @fopen($file, 'ab');
            if (!$fh) {
                return;
            }
            @chmod($file, 0600);
            flock($fh, LOCK_EX);
            fwrite($fh, $line);
            flock($fh, LOCK_UN);
            fclose($fh);
        } catch (\Throwable $e) {
            // Logging must never break a backup.
        }
    }

    public static function info(string $msg): void
    {
        self::write('info', $msg);
    }

    public static function warn(string $msg): void
    {
        self::write('warn', $msg);
    }

    public static function error(string $msg): void
    {
        self::write('error', $msg);
    }

    /** Log an unexpected error and return a short reference the customer can quote to support. */
    public static function internal(\Throwable $e, string $context): string
    {
        $ref = strtoupper(bin2hex(random_bytes(4)));
        self::error("ref=$ref $context: " . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        return $ref;
    }
}

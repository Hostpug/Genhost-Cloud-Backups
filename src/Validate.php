<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/** Strict validation of everything that arrives from the cPanel page. Whitelists only. */
final class Validate
{
    public static function username(mixed $v): string
    {
        if (!is_string($v) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $v)) {
            throw new UserError('Invalid account name.');
        }
        return $v;
    }

    public static function id(mixed $v, string $what): string
    {
        if (!is_string($v) || !preg_match('/^[a-f0-9]{16}$/D', $v)) {
            throw new UserError("Invalid $what.");
        }
        return $v;
    }

    public static function optionalId(mixed $v, string $what): ?string
    {
        return ($v === null || $v === '') ? null : self::id($v, $what);
    }

    public static function label(mixed $v): string
    {
        $v = is_string($v) ? trim((string) preg_replace('/\s+/u', ' ', $v)) : '';
        if ($v === '' || !preg_match('/^[\p{L}\p{N} _.,()&+\'-]{1,60}$/uD', $v)) {
            throw new UserError('Please enter a name of up to 60 letters, numbers, spaces or basic punctuation.');
        }
        return $v;
    }

    public static function folderName(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if ($v === '') {
            return 'GenHost Backups';
        }
        if ($v === '.' || $v === '..' || !preg_match('/^[\p{L}\p{N} _.()-]{1,80}$/uD', $v)) {
            throw new UserError('Folder name may use up to 80 letters, numbers, spaces, dots, dashes and underscores.');
        }
        return $v;
    }

    /** A password, key or user name: any printable text, no control characters. */
    public static function secret(mixed $v, string $what, int $max): string
    {
        if (!is_string($v) || $v === '') {
            throw new UserError("Please enter the $what.");
        }
        if (strlen($v) > $max || preg_match('/[\x00-\x1f\x7f]/', $v) || !preg_match('//u', $v)) {
            throw new UserError("The $what is too long or contains characters that are not allowed.");
        }
        return $v;
    }

    public static function host(mixed $v): string
    {
        $h = is_string($v) ? strtolower(trim($v)) : '';
        if (strlen($h) > 2 && $h[0] === '[' && substr($h, -1) === ']') {
            $h = substr($h, 1, -1);
        }
        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return $h;
        }
        if (strlen($h) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $h)) {
            return $h;
        }
        throw new UserError('Please enter a valid server name or IP address, without http:// or a path.');
    }

    public static function port(mixed $v, int $default): int
    {
        if ($v === null || $v === '') {
            return $default;
        }
        return self::int($v, 1, 65535, 'port');
    }

    /** A folder path on the remote side: plain segments only, no "." or "..". */
    public static function remotePath(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (!is_string($v)) {
            throw new UserError('Invalid folder path.');
        }
        $v = trim(trim($v), '/');
        if ($v === '') {
            return '';
        }
        $parts = explode('/', $v);
        if (count($parts) > 10) {
            throw new UserError('The folder path is too deep (10 levels at most).');
        }
        foreach ($parts as $p) {
            if ($p === '.' || $p === '..' || !preg_match('/^[A-Za-z0-9._ -]{1,100}$/D', $p) || trim($p) !== $p) {
                throw new UserError('Folder paths may use letters, numbers, spaces, dots, dashes and underscores, separated by /.');
            }
        }
        return implode('/', $parts);
    }

    public static function bucket(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,61}[A-Za-z0-9]$/D', $v) || strpos($v, '..') !== false) {
            throw new UserError('Please enter a valid bucket name (3 to 63 letters, numbers, dots or dashes).');
        }
        return $v;
    }

    public static function region(mixed $v): string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        if (!preg_match('/^[a-z0-9-]{2,40}$/D', $v)) {
            throw new UserError('Please enter a valid region, for example us-east-1.');
        }
        return $v;
    }

    /**
     * An S3 endpoint: empty (Amazon), "host" or "host:port". Never a URL with a path.
     * @return array{0:string,1:int}
     */
    public static function endpoint(mixed $v): array
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        if ($v === '') {
            return ['', 443];
        }
        if (preg_match('#^https://#', $v)) {
            $v = substr($v, 8);
        }
        $v = rtrim($v, '/');
        if (preg_match('/^\[([0-9a-f:.]+)\](?::(\d{1,5}))?$/D', $v, $m) || preg_match('/^([^:\/\[\]]+)(?::(\d{1,5}))?$/D', $v, $m)) {
            return [self::host($m[1]), isset($m[2]) ? self::int($m[2], 1, 65535, 'port') : 443];
        }
        throw new UserError('The endpoint must be a server name such as s3.wasabisys.com (https only, no path).');
    }

    public static function enum(mixed $v, array $allowed, string $what): string
    {
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            throw new UserError("Please choose a valid $what.");
        }
        return $v;
    }

    public static function int(mixed $v, int $min, int $max, string $what): int
    {
        if (is_string($v) && preg_match('/^\d{1,9}$/D', $v)) {
            $v = (int) $v;
        }
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new UserError("Please enter a valid $what ($min to $max).");
        }
        return $v;
    }

    public static function bool(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        return in_array($v, [1, '1', 'true', 'on', 'yes'], true);
    }
}

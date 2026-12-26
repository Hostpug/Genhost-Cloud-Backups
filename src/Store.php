<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * One JSON file per cPanel account in /var/cpanel/gryphon-backup/users (root 0700, files 0600).
 * Secrets inside are always encrypted (see Crypto). Writes are atomic and serialised by a lock.
 */
final class Store
{
    public static function file(string $user): string
    {
        return Paths::users() . '/' . Validate::username($user) . '.json';
    }

    public static function blank(): array
    {
        return ['version' => 1, 'destinations' => [], 'jobs' => [], 'history' => [], 'manual_runs' => [], 'catalog' => [], 'restore' => null, 'restore_runs' => [], 'marks' => [], 'excludes' => [], 'mail_usage' => null];
    }

    public static function read(string $user): array
    {
        $raw = Fs::read(self::file($user));
        if ($raw === null) {
            return self::blank();
        }
        $doc = json_decode($raw, true);
        if (!is_array($doc)) {
            throw new \RuntimeException("Settings file for $user is damaged.");
        }
        $doc += self::blank();
        // Settings of a terminated account must never pass to a new account with the same name.
        $stamp = Sys::accountStamp($user);
        if ($stamp !== '' && is_string($doc['owner'] ?? null) && $doc['owner'] !== $stamp) {
            Log::warn("Settings of an earlier account named $user were ignored: this is a different account.");
            return self::blank();
        }
        if (!is_array($doc['restore'])) {
            $doc['restore'] = null;
        }
        foreach (['destinations', 'jobs', 'history', 'manual_runs', 'catalog', 'restore_runs', 'marks', 'excludes'] as $k) {
            if (!is_array($doc[$k])) {
                $doc[$k] = [];
            }
        }
        return $doc;
    }

    /**
     * Read-modify-write under an exclusive lock. If $fn throws, nothing is written.
     * @param callable(array &$doc): mixed $fn
     */
    public static function update(string $user, callable $fn)
    {
        Fs::ensureDir(Paths::users());
        $lock = Fs::lockHandle('user-' . Validate::username($user));
        flock($lock, LOCK_EX);
        try {
            $doc = self::read($user);
            $ret = $fn($doc);
            $stamp = Sys::accountStamp($user);
            if ($stamp !== '') {
                $doc['owner'] = $stamp;
            }
            Fs::writeAtomic(self::file($user), json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return $ret;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<string> */
    public static function users(): array
    {
        $out = [];
        foreach (glob(Paths::users() . '/*.json') ?: [] as $f) {
            $u = basename($f, '.json');
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $u)) {
                $out[] = $u;
            }
        }
        return $out;
    }

    public static function remove(string $user): void
    {
        $f = self::file($user);
        if (is_file($f)) {
            unlink($f);
        }
    }
}

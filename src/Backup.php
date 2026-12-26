<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * Creates the archive in a root-only staging folder (not in the customer's home, so it never
 * uses their disk quota and they cannot swap the file for a symlink).
 *
 * - full:      cPanel's own pkgacct with --skiphomedir (account settings, DNS, databases, SSL,
 *              e-mail accounts...), then the home folder archived AS THE CUSTOMER with the
 *              exclusions, joined into ONE archive in cPanel's normal layout
 *              (cpmove-USER/homedir/...), so /scripts/restorepkg still restores it.
 * - homedir:   tar of the home folder, run AS THE CUSTOMER (runuser), with the same exclusions.
 * - databases: mysqldump of each database cPanel lists for the account.
 *
 * Both file archives leave out caches, logs, backups of backups and big archive files (see
 * Exclude), and the mailbox contents when they are larger than mail_skip_bytes.
 *
 * Incremental jobs (full and homedir): the home folder part uses GNU tar's change list
 * (--listed-incremental). The lists live in a ROOT-owned folder next to the staging folder
 * (mode 0711: the customer can open a file there by name but cannot list, add, rename or replace
 * anything), each file owned by its customer, because tar runs as the customer and rewrites it.
 * So the customer cannot point a list at another file with a symlink. Root only ever copies or
 * removes these files inside that folder. Each run starts from a copy of the previous list; the
 * job only moves on to the new list once the upload worked, so a failed run never makes the next
 * one skip changes. If the previous list is missing, the run quietly becomes a new full backup.
 */
final class Backup
{
    public const TYPES = ['full', 'homedir', 'databases'];
    public const LABELS = ['full' => 'Full account', 'homedir' => 'Website files (home folder)', 'databases' => 'MySQL databases'];
    public const INCREMENTAL_TYPES = ['full', 'homedir'];
    /** Largest change list that is carried over (a bigger one means a new full backup). */
    private const SNAP_MAX = 1073741824;

    /** Root-owned folder (0711) holding the change lists of incremental jobs. */
    public static function snapDir(): string
    {
        return Config::stagingDir() . '-snaps';
    }

    /** Where a job's change list for one chain step lives (account, job id, full backup time, part no.). */
    public static function snapPath(string $user, string $jobId, int $base, int $seq): string
    {
        return self::snapDir() . '/' . Validate::username($user) . '-' . Validate::id($jobId, 'job') . '-' . date('Ymd-His', $base) . '-' . $seq . '.snar';
    }

    /** Is $path one of this account's change lists in the snapshot folder? (Older versions kept them elsewhere.) */
    private static function ownSnap(string $user, string $path): bool
    {
        return dirname($path) === self::snapDir() && (bool) preg_match('/^' . preg_quote($user, '/') . '-[a-f0-9]{16}-\d{8}-\d{6}-\d{1,3}\.snar$/D', basename($path));
    }

    /**
     * @param array{next:string,prev:?string}|null $incr change list to write, and the one to start from (null = full)
     * @return array{path:string,ext:string,notes:list<string>,mail_bytes:?int,mail_skipped:bool,incremental:bool}
     */
    public static function create(string $user, string $type, string $work, array $doc = [], ?array $incr = null): array
    {
        if ($incr !== null && !in_array($type, self::INCREMENTAL_TYPES, true)) {
            $incr = null;
        }
        $snap = null;
        $incremental = false;
        if ($incr !== null) {
            $incremental = self::prepareSnapshot($user, $incr['next'], $incr['prev']);
            $snap = $incr['next'];
        }
        switch ($type) {
            case 'full':
                return self::full($user, $work, $doc, $snap) + ['incremental' => $incremental];
            case 'homedir':
                return self::homedir($user, $work, $doc, $snap) + ['incremental' => $incremental];
            case 'databases':
                return self::databases($user, $work) + ['notes' => [], 'mail_bytes' => null, 'mail_skipped' => false, 'incremental' => false];
        }
        throw new UserError('Unknown backup type.');
    }

    /**
     * Get the change list for this run ready. True when it starts from the previous list (an
     * incremental run), false when it starts empty (a full backup).
     */
    private static function prepareSnapshot(string $user, string $next, ?string $prev): bool
    {
        if (!self::ownSnap($user, $next)) {
            throw new \LogicException('Bad change list path.');
        }
        Fs::ensureDir(self::snapDir(), 0711);
        if (file_exists($next) || is_link($next)) {
            unlink($next);
        }
        $copied = false;
        // 'x': never opens an existing file or a link.
        $out = fopen($next, 'xb');
        try {
            if ($prev !== null && self::ownSnap($user, $prev) && is_file($prev) && !is_link($prev) && filesize($prev) <= self::SNAP_MAX) {
                $in = fopen($prev, 'rb');
                $copied = stream_copy_to_stream($in, $out, self::SNAP_MAX) !== false;
                fclose($in);
            }
        } finally {
            fclose($out);
        }
        if (!$copied) {
            $h = fopen($next, 'r+b');
            ftruncate($h, 0);
            fclose($h);
        }
        chmod($next, 0600);
        if (Sys::isRoot() && !chown($next, $user)) {
            throw new \RuntimeException("Could not hand the change list to $user.");
        }
        return $copied;
    }

    /** Remove a change list. */
    public static function dropSnapshot(string $user, string $path): void
    {
        if (self::ownSnap($user, $path) && (is_file($path) || is_link($path))) {
            @unlink($path);
        }
    }

    /** Remove every change list of an account (it was terminated). */
    public static function dropAllSnapshots(string $user): void
    {
        foreach (glob(self::snapDir() . '/' . Validate::username($user) . '-*.snar') ?: [] as $f) {
            self::dropSnapshot($user, $f);
        }
    }

    private static function full(string $user, string $work, array $doc, ?string $snap = null): array
    {
        $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('pkgacct'), ['--skiphomedir', $user, $work]), null, Sys::devNull(), 0, ['HOME' => '/root']);
        if ($r['code'] !== 0) {
            Log::error("pkgacct $user exited {$r['code']}: " . substr($r['err'], -2000));
            throw new UserError('cPanel could not create the account backup. Please contact support.');
        }
        $best = null;
        foreach (array_merge(glob($work . '/*.tar.gz') ?: [], glob($work . '/*.tar') ?: []) as $f) {
            if (is_file($f) && !is_link($f) && ($best === null || filesize($f) > filesize($best))) {
                $best = $f;
            }
        }
        if ($best === null) {
            throw new UserError('cPanel finished but no backup file was found. Please contact support.');
        }
        // pkgacct's own archive (root made it, from cPanel's data): unpack the gzip layer only.
        if (substr($best, -3) === '.gz') {
            $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('gzip'), ['-d', '-f', $best]), null, null, 0);
            $best = substr($best, 0, -3);
            if ($r['code'] !== 0 || !is_file($best)) {
                Log::error("gunzip pkgacct output $user: " . substr($r['err'], -500));
                throw new UserError('The account backup could not be prepared. Please contact support.');
            }
        }
        [$end, $first] = self::tarEnd($best);
        $prefix = explode('/', (string) preg_replace('#^\./#', '', $first))[0];
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,99}$/D', $prefix)) {
            throw new UserError('The account backup has an unexpected layout. Please contact support.');
        }
        // Drop the end-of-archive blocks, so the home folder entries continue the same archive.
        $fh = fopen($best, 'r+b');
        ftruncate($fh, $end);
        fclose($fh);

        $out = $work . '/account.tar.gz';
        $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('gzip'), ['-c', $best]), null, $out, 0);
        if ($r['code'] !== 0) {
            throw new UserError('The account backup could not be compressed. Please contact support.');
        }
        unlink($best);
        // A second gzip member: gzip and tar read both as one stream.
        $ex = Exclude::forAccount($user, $doc);
        self::homeTar($user, $out, $ex['args'], ['--transform=s,^\./,' . $prefix . '/homedir/,S', '--transform=s,^\.$,' . $prefix . '/homedir,S'], true, $snap);
        return ['path' => $out, 'ext' => 'tar.gz', 'notes' => $ex['notes'], 'mail_bytes' => $ex['mail_bytes'], 'mail_skipped' => $ex['mail_skipped']];
    }

    private static function homedir(string $user, string $work, array $doc, ?string $snap = null): array
    {
        $out = $work . '/homedir.tar.gz';
        $ex = Exclude::forAccount($user, $doc);
        self::homeTar($user, $out, $ex['args'], [], false, $snap);
        return ['path' => $out, 'ext' => 'tar.gz', 'notes' => $ex['notes'], 'mail_bytes' => $ex['mail_bytes'], 'mail_skipped' => $ex['mail_skipped']];
    }

    /** tar | gzip of the home folder AS THE CUSTOMER, written (or appended) to $out by root. */
    private static function homeTar(string $user, string $out, array $exclude, array $transform, bool $append, ?string $snap = null): void
    {
        $home = Sys::homedir($user);
        $inc = [];
        if ($snap !== null) {
            // --no-check-device: a remount or moved disk must not make every file look changed.
            $inc = ['--listed-incremental=' . $snap, '--no-check-device'];
        }
        $argv = array_merge(Sys::cmd('tar'), [
            '--create', '--gzip', '--file=-',
            '--ignore-failed-read', '--warning=no-file-changed', '--warning=no-file-removed', '--warning=no-file-ignored',
        ], $inc, $exclude, $transform, ['--directory=' . $home, '.']);
        $before = $append ? (int) filesize($out) : 0;
        // As the customer, but outside CageFS: tar only reads here (it never follows links) and must
        // reach the change list in the root-owned snapshot folder, which the cage does not show.
        $r = Sys::asUser($user, $argv, null, null, $out, $append, false);
        clearstatcache();
        // GNU tar: 0 = fine, 1 = some files changed while being read (still a valid archive).
        if (!in_array($r['code'], [0, 1], true) || !is_file($out) || (int) filesize($out) <= $before) {
            Log::error("homedir tar $user exited {$r['code']}: " . substr($r['err'], -2000));
            throw new UserError('The home folder could not be archived. Please contact support.');
        }
    }

    /**
     * Where a (root-made, uncompressed) tar archive's end-of-archive blocks start, and the name
     * of its first entry. Reads only the 512-byte headers.
     * @return array{0:int,1:string}
     */
    public static function tarEnd(string $file): array
    {
        $size = (int) filesize($file);
        $fh = fopen($file, 'rb');
        try {
            $pos = 0;
            $first = null;
            $long = null;
            while ($pos + 512 <= $size) {
                fseek($fh, $pos);
                $h = (string) fread($fh, 512);
                if (strlen($h) < 512) {
                    break;
                }
                if (trim($h, "\0") === '') {
                    return [$pos, (string) $first];
                }
                $type = $h[156];
                $field = substr($h, 124, 12);
                if ((ord($field[0]) & 0x80) !== 0) {
                    $len = 0;
                    for ($i = 1; $i < 12; $i++) {
                        $len = $len * 256 + ord($field[$i]);
                    }
                } else {
                    $len = (int) octdec(trim($field, "\0 "));
                }
                if ($len < 0 || $pos + 512 + $len > $size) {
                    Log::error("pkgacct archive: entry at byte $pos (type " . bin2hex($type) . ", size $len) runs past the end ($size bytes)");
                    break;
                }
                if ($type === 'L') {
                    $long = rtrim((string) fread($fh, min($len, 4096)), "\0");
                } elseif (!in_array($type, ['x', 'g', 'K'], true)) {
                    if ($first === null) {
                        $pre = rtrim(substr($h, 345, 155), "\0");
                        $name = rtrim(substr($h, 0, 100), "\0");
                        $first = $long ?? ($pre !== '' ? $pre . '/' . $name : $name);
                    }
                    $long = null;
                }
                $pos += 512 + (int) (ceil($len / 512) * 512);
                if ($pos >= $size && $first !== null) {
                    // Some cPanel versions end the archive right after the last entry, without the
                    // two empty end blocks (or with less than a full one). Every entry is complete,
                    // so the archive ends here.
                    return [min($pos, $size), (string) $first];
                }
            }
        } finally {
            fclose($fh);
        }
        Log::error("pkgacct archive could not be read to its end: stopped at byte $pos of $size");
        throw new UserError('The account backup made by cPanel is incomplete. Please contact support.');
    }

    private static function databases(string $user, string $work): array
    {
        $dbs = Sys::databases($user);
        if (!$dbs) {
            throw new UserError('This account has no MySQL databases to back up.');
        }
        $dir = $work . '/databases';
        Fs::ensureDir($dir);
        foreach ($dbs as $db) {
            $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('mysqldump'), [
                '--single-transaction', '--quick', '--routines', '--triggers', '--events', '--hex-blob',
                '--default-character-set=utf8mb4', $db,
            ]), null, "$dir/$db.sql", 0, ['HOME' => '/root']);
            if ($r['code'] !== 0) {
                Log::error("mysqldump $db exited {$r['code']}: " . substr($r['err'], -1000));
                throw new UserError("The database $db could not be exported. Please contact support.");
            }
        }
        $out = $work . '/databases.tar.gz';
        $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('tar'), ['-czf', $out, '-C', $work, 'databases']), null, null, 0);
        if ($r['code'] !== 0 || !is_file($out)) {
            throw new UserError('The database export could not be packed.');
        }
        Fs::rmTree($dir);
        return ['path' => $out, 'ext' => 'tar.gz'];
    }
}

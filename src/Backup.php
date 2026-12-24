<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * Creates the archive in a root-only staging folder (not in the customer's home, so it never
 * uses their disk quota and they cannot swap the file for a symlink).
 *
 * - full:      cPanel's own pkgacct (the same format WHM restores from).
 * - homedir:   tar of the home folder, run AS THE CUSTOMER (runuser), so it can only read what
 *              they can read; root only collects the output stream.
 * - databases: mysqldump of each database cPanel lists for the account.
 */
final class Backup
{
    public const TYPES = ['full', 'homedir', 'databases'];
    public const LABELS = ['full' => 'Full account', 'homedir' => 'Website files (home folder)', 'databases' => 'MySQL databases'];

    /** @return array{path:string,ext:string} */
    public static function create(string $user, string $type, string $work): array
    {
        switch ($type) {
            case 'full':
                return self::full($user, $work);
            case 'homedir':
                return self::homedir($user, $work);
            case 'databases':
                return self::databases($user, $work);
        }
        throw new UserError('Unknown backup type.');
    }

    private static function full(string $user, string $work): array
    {
        $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('pkgacct'), [$user, $work]), null, Sys::devNull(), 0, ['HOME' => '/root']);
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
        return ['path' => $best, 'ext' => substr($best, -7) === '.tar.gz' ? 'tar.gz' : 'tar'];
    }

    private static function homedir(string $user, string $work): array
    {
        $home = Sys::homedir($user);
        $out = $work . '/homedir.tar.gz';
        $argv = array_merge(Sys::lowPriority(), Sys::cmd('runuser'), ['-u', $user, '--'], Sys::cmd('tar'), [
            '--create', '--gzip', '--file=-',
            '--ignore-failed-read', '--warning=no-file-changed', '--warning=no-file-removed', '--warning=no-file-ignored',
            '--exclude=./.trash', '--exclude=./tmp/*', '--exclude=./.cpanel/caches',
            '--directory=' . $home, '.',
        ]);
        $r = Sys::run($argv, null, $out, 0);
        // GNU tar: 0 = fine, 1 = some files changed while being read (still a valid archive).
        if (!in_array($r['code'], [0, 1], true) || !is_file($out) || filesize($out) === 0) {
            Log::error("homedir tar $user exited {$r['code']}: " . substr($r['err'], -2000));
            throw new UserError('The home folder could not be archived. Please contact support.');
        }
        return ['path' => $out, 'ext' => 'tar.gz'];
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

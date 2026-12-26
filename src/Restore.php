<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

use GenHost\CloudBackup\Dest\Destination;

/**
 * Restores one backup from a storage into the customer's own account.
 *
 * The archive comes from storage the customer controls, so it is treated as untrusted:
 * - Root only downloads it into the root-only staging folder, lists it (tar -t) and copies single
 *   members to a file it chooses (tar -O). Root never extracts it onto the disk.
 * - Files are extracted by tar running AS THE CUSTOMER (runuser), so they can only land where
 *   the account may write, within its disk quota.
 * - SQL is imported by the mysql client running AS THE CUSTOMER, logged in as a temporary MySQL
 *   user that only has rights on the databases cPanel lists for this account. The temporary user
 *   is created and removed by root over stdin (its password never appears in a process list).
 * - "Copy to home folder" writes the file AS THE CUSTOMER too.
 */
final class Restore
{
    public const TARGETS = ['new', 'original'];
    public const RESTORE_DIR = 'gryphon-backup-restores';

    public static function isRunning(string $user): bool
    {
        $fh = Fs::lockHandle('restore-' . $user);
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    public static function run(string $user, string $id): void
    {
        Validate::username($user);
        Validate::id($id, 'restore');
        $lock = Fs::lockHandle('restore-' . $user);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return;
        }
        // Never at the same time as a backup of the same account.
        $userLock = Fs::lockHandle('run-' . $user);
        flock($userLock, LOCK_EX);
        try {
            self::runLocked($user, $id);
        } finally {
            Queue::forget($user, 'restore', $id);
            flock($userLock, LOCK_UN);
            fclose($userLock);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function runLocked(string $user, string $id): void
    {
        $slot = null;
        $work = null;
        $start = time();
        $status = 'failed';
        $message = '';
        $task = null;
        try {
            $slot = Runner::acquireSlot();
            $start = time();
            $task = Store::update($user, static function (array &$doc) use ($id, $start) {
                if (!is_array($doc['restore']) || ($doc['restore']['id'] ?? '') !== $id) {
                    return null;
                }
                $doc['restore']['state'] = 'running';
                $doc['restore']['started'] = $start;
                return $doc['restore'];
            });
            if ($task === null) {
                return;
            }
            if (!Sys::userExists($user)) {
                throw new UserError('The cPanel account no longer exists.');
            }
            if (Sys::suspended($user)) {
                throw new UserError('The account is suspended, so nothing was restored.');
            }
            if (!Sys::hasFeature($user)) {
                throw new UserError('Gryphon Backup is not included in this hosting plan any more.');
            }
            $rec = Store::read($user)['destinations'][$task['dest_id']] ?? null;
            if (!is_array($rec)) {
                throw new UserError('The storage was deleted.');
            }
            $dest = Factory::build($user, $rec);
            $file = null;
            $all = Catalog::scan($user, (string) $task['dest_id'], $dest);
            foreach ($all as $f) {
                if ($f['id'] === $task['file_id'] && $f['name'] === $task['name']) {
                    $file = $f;
                }
            }
            if ($file === null) {
                throw new UserError('This backup is no longer in the storage.');
            }
            // An incremental part needs its full backup and every earlier part.
            $chain = Catalog::chain($all, $file);

            $staging = Config::stagingDir();
            Fs::ensureDir($staging);
            // Parts are fetched one at a time, so the largest one decides the space needed.
            $need = Config::int('min_free_bytes') + 2 * max(array_map(static fn ($f) => (int) ($f['size'] ?? 0), $chain));
            $free = @disk_free_space($staging);
            if ($free !== false && $free < $need) {
                Log::error("Not enough staging space to restore for $user: need $need, free $free");
                throw new UserError('The server does not have enough free space to restore this backup right now. Our team has been notified.');
            }
            $work = $staging . '/' . $user . '-restore-' . bin2hex(random_bytes(4));
            Fs::ensureDir($work);
            if ($task['mode'] === 'download') {
                $copied = [];
                foreach ($chain as $part) {
                    $archive = self::fetch($dest, $part, $work);
                    $copied[] = self::copyToHome($user, $archive, $part['name']);
                    @unlink($archive);
                }
                $message = count($chain) === 1 ? $copied[0]
                    : 'Copied the ' . count($chain) . ' files of this incremental backup (the full backup first, then each set of changes) into gryphon-backup-restores in your home folder. Extract them in that order.';
                $status = 'success';
            } elseif (count($chain) === 1) {
                $archive = self::fetch($dest, $file, $work);
                [$status, $message] = self::restoreArchive($user, $task, $file, $archive, $work);
            } else {
                [$status, $message] = self::restoreChain($user, $task, $chain, $dest, $work);
            }
        } catch (ReauthRequired $e) {
            $message = $e->getMessage();
        } catch (UserError $e) {
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            $message = 'Internal error (reference ' . Log::internal($e, "restore $user/$id") . '). Please contact support.';
        } finally {
            if ($work !== null) {
                Fs::rmTree($work);
            }
            if ($slot !== null) {
                flock($slot, LOCK_UN);
                fclose($slot);
            }
        }

        if ($task !== null) {
            $label = ($task['mode'] === 'download' ? 'Copy to home folder: ' : 'Restore: ') . $task['name'];
            $entry = ['job_id' => '', 'label' => $label, 'started' => $start, 'finished' => time(), 'status' => $status, 'message' => $message, 'size' => 0, 'manual' => true, 'restore' => true];
            Store::update($user, static function (array &$doc) use ($id, $entry): void {
                if (is_array($doc['restore']) && ($doc['restore']['id'] ?? '') === $id) {
                    $doc['restore']['state'] = '';
                    $doc['restore']['finished'] = $entry['finished'];
                    $doc['restore']['status'] = $entry['status'];
                    $doc['restore']['message'] = $entry['message'];
                }
                array_unshift($doc['history'], $entry);
                $doc['history'] = array_slice($doc['history'], 0, 50);
            });
            Log::info("restore $user/$id $status: $message");
            Mailer::notify($user, $label, $status, $message);
        }
    }

    /** Download one backup file into the work folder. */
    private static function fetch(Destination $dest, array $file, string $work): string
    {
        $archive = $work . '/archive' . (substr($file['name'], -3) === '.gz' ? '.tar.gz' : '.tar');
        @unlink($archive);
        $dest->download($file['id'], $archive);
        clearstatcache();
        if (!is_file($archive) || filesize($archive) === 0) {
            throw new UserError('The backup file ' . $file['name'] . ' downloaded empty.');
        }
        return $archive;
    }

    /**
     * Restore an incremental backup: its full backup, then each set of changes in order, into the
     * same place. Into a new folder the result is exactly the state of that day (files deleted
     * before it are removed again, GNU tar --incremental). Into the original locations nothing is
     * ever deleted, only written. Databases come from the chosen (newest) part.
     * @param list<array> $chain
     * @return array{0:string,1:string}
     */
    private static function restoreChain(string $user, array $task, array $chain, Destination $dest, string $work): array
    {
        $last = $chain[count($chain) - 1];
        $parts = [];
        $problems = [];
        $infos = [];
        $into = null;
        $filesState = '';
        if (!empty($task['files'])) {
            $into = self::targetDir($user, (string) $task['target']);
            if ($into === null) {
                return ['failed', 'Nothing was restored: the restore folder could not be created.'];
            }
        }
        foreach ($chain as $i => $part) {
            $isLast = $i === count($chain) - 1;
            if (empty($task['files']) && !$isLast) {
                continue;
            }
            $archive = self::fetch($dest, $part, $work);
            $gz = substr($archive, -3) === '.gz';
            $layout = self::layout($part['type'], $archive, $gz, $work);
            if (!empty($task['files'])) {
                if ($layout['files'] === null) {
                    $problems[] = 'part ' . ($i + 1) . ' has no website files';
                } else {
                    [$state, $text, $problem] = self::restoreFiles($user, $archive, $gz, $layout['files'], (string) $task['target'], $work, $into, $task['target'] !== 'original' && self::gnuTar());
                    if ($state === 'failed') {
                        $problems[] = 'part ' . ($i + 1) . ': ' . $problem;
                        @unlink($archive);
                        $filesState = 'failed';
                        break;
                    }
                    if ($problem !== '') {
                        $problems[] = 'part ' . ($i + 1) . ': ' . $problem;
                    }
                    $filesState = 'ok';
                }
            }
            if ($isLast && !empty($task['databases'])) {
                if (!$layout['sql']) {
                    $infos[] = 'this backup contains no databases, so there were none to restore';
                } else {
                    [$done, $failed, $notes] = self::restoreDatabases($user, $archive, $gz, $layout['sql'], $work);
                    if ($done) {
                        $parts[] = 'databases restored: ' . implode(', ', $done);
                    }
                    foreach ($failed as $db => $why) {
                        $problems[] = "database $db: $why";
                    }
                    $parts = array_merge($parts, $notes);
                }
            }
            @unlink($archive);
        }
        if ($filesState === 'ok') {
            array_unshift($parts, 'website files restored into ' . $into['where']);
        }
        $what = 'the full backup of ' . date('j M Y, H:i', (int) $chain[0]['t']) . ' and ' . (count($chain) - 1) . ' set' . (count($chain) === 2 ? '' : 's') . ' of changes';
        if (!$parts && $problems) {
            return ['failed', 'Nothing was restored: ' . implode('; ', array_merge($problems, $infos)) . '.'];
        }
        $msg = 'Restored ' . $last['name'] . ' (' . $what . '): ' . implode('; ', array_merge($parts, $infos)) . '.';
        if ($problems) {
            return ['warning', $msg . ' Problems: ' . implode('; ', $problems) . '.'];
        }
        return ['success', $msg];
    }

    /**
     * The folder files are restored into: the home folder, or a new folder in gryphon-backup-restores.
     * @return array{dir:string,where:string}|null
     */
    private static function targetDir(string $user, string $target): ?array
    {
        $home = Sys::homedir($user);
        if ($target === 'original') {
            return ['dir' => $home, 'where' => 'your home folder (original locations)'];
        }
        $into = self::userDir($user) . '/restore-' . date('Ymd-His');
        $r = Sys::asUser($user, array_merge(Sys::cmd('mkdir'), ['-p', $into]));
        if ($r['code'] !== 0) {
            return null;
        }
        return ['dir' => $into, 'where' => substr($into, strlen($home) + 1)];
    }

    /** Copy the downloaded archive into ~/gryphon-backup-restores/ as the customer. */
    private static function copyToHome(string $user, string $archive, string $name): string
    {
        $dir = self::userDir($user);
        $target = $dir . '/' . $name;
        if (file_exists($target)) {
            $target = $dir . '/' . date('Ymd-His') . '-' . $name;
        }
        $r = Sys::asUser($user, array_merge(Sys::cmd('dd'), ['of=' . $target, 'bs=1M', 'status=none']), null, $archive);
        if ($r['code'] !== 0) {
            Log::warn("restore copy for $user failed: " . substr($r['err'], -500));
            Sys::asUser($user, array_merge(Sys::cmd('rm'), ['-f', $target]));
            throw new UserError('The file could not be copied into your home folder. Please check that your account has enough free disk space.');
        }
        return 'Copied ' . $name . ' to ' . substr($target, strlen(Sys::homedir($user)) + 1) . ' in your home folder.';
    }

    /** ~/gryphon-backup-restores, created by the customer. */
    private static function userDir(string $user): string
    {
        $dir = Sys::homedir($user) . '/' . self::RESTORE_DIR;
        $r = Sys::asUser($user, array_merge(Sys::cmd('mkdir'), ['-p', $dir]));
        if ($r['code'] !== 0) {
            throw new UserError('Could not create the folder ' . self::RESTORE_DIR . ' in your home folder.');
        }
        return $dir;
    }

    /**
     * @return array{0:string,1:string} status, message
     */
    private static function restoreArchive(string $user, array $task, array $file, string $archive, string $work): array
    {
        $gz = substr($archive, -3) === '.gz';
        $layout = self::layout($file['type'], $archive, $gz, $work);
        $parts = [];
        $problems = [];
        $infos = [];

        if (!empty($task['files'])) {
            if ($layout['files'] === null) {
                $problems[] = 'this backup has no website files';
            } else {
                [$state, $text, $problem] = self::restoreFiles($user, $archive, $gz, $layout['files'], (string) $task['target'], $work);
                if ($state !== 'failed') {
                    $parts[] = $text;
                }
                if ($problem !== '') {
                    $problems[] = $problem;
                }
            }
        }
        if (!empty($task['databases'])) {
            if (!$layout['sql'] && $file['type'] === 'full') {
                // A full backup of an account without databases is normal: say so, but it is not a problem.
                $infos[] = 'this backup contains no databases, so there were none to restore';
                Log::info("restore $user: no SQL dumps in {$file['name']}; mysql entries seen: " . implode(', ', $layout['mysql_seen']));
            } elseif (!$layout['sql']) {
                $problems[] = 'no database dumps were found in this backup';
                Log::warn("restore $user: no SQL dumps found in {$file['name']}; mysql entries seen: " . implode(', ', $layout['mysql_seen']));
            } else {
                [$done, $failed, $notes] = self::restoreDatabases($user, $archive, $gz, $layout['sql'], $work);
                if ($done) {
                    $parts[] = 'databases restored: ' . implode(', ', $done);
                }
                foreach ($failed as $db => $why) {
                    $problems[] = "database $db: $why";
                }
                $parts = array_merge($parts, $notes);
            }
        }
        if (!$parts && $problems) {
            return ['failed', 'Nothing was restored: ' . implode('; ', array_merge($problems, $infos)) . '.'];
        }
        if (!$parts && $infos) {
            return ['success', 'Nothing needed restoring from ' . $file['name'] . ': ' . implode('; ', $infos) . '.'];
        }
        $msg = 'Restored from ' . $file['name'] . ': ' . implode('; ', array_merge($parts, $infos)) . '.';
        if ($problems) {
            return ['warning', $msg . ' Problems: ' . implode('; ', $problems) . '.'];
        }
        return ['success', $msg];
    }

    /**
     * Where the files and SQL dumps are inside the archive, read from its listing (root only lists).
     * @return array{files:?array{member:?string,strip:int,nested:?string},sql:array<string,string>,mysql_seen:list<string>}
     */
    private static function layout(string $type, string $archive, bool $gz, string $work): array
    {
        $list = $work . '/list.txt';
        $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('tar'), [$gz ? '-tzf' : '-tf', $archive]), null, $list, 0);
        if ($r['code'] !== 0) {
            throw new UserError('The backup file is damaged or is not a backup archive.');
        }
        $files = null;
        $sql = [];
        $fh = fopen($list, 'rb');
        $prefix = null;
        $homedirDir = false;
        $homedirTar = null;
        $mysqlSeen = [];
        while (($line = fgets($fh)) !== false) {
            $name = rtrim($line, "\r\n");
            if (count($mysqlSeen) < 15 && stripos($name, 'mysql') !== false && strpos($name, '/homedir/') === false) {
                $mysqlSeen[] = substr((string) preg_replace('/[^\x20-\x7e]/', '?', $name), 0, 120);
            }
            if ($type === 'homedir') {
                $files = ['member' => null, 'strip' => 0, 'nested' => null];
                break;
            }
            if ($type === 'databases') {
                if (preg_match('#^(?:\./)?databases/([A-Za-z0-9_]{1,64})\.sql$#D', $name, $m)) {
                    $sql[$m[1]] = $name;
                }
                continue;
            }
            // full (pkgacct): <dir>/homedir/..., <dir>/homedir.tar, <dir>/mysql/<db>.sql
            // The folder name is passed to tar later: it must not start with "-" (it would be read as an option).
            if (!preg_match('#^((?:\./)?[A-Za-z0-9_][A-Za-z0-9._-]{0,99})/(.*)$#D', $name, $m)) {
                continue;
            }
            if ($prefix === null) {
                $prefix = $m[1];
            }
            if ($m[1] !== $prefix) {
                continue;
            }
            if (strncmp($m[2], 'homedir/', 8) === 0) {
                $homedirDir = true;
            } elseif ($m[2] === 'homedir.tar' || $m[2] === 'homedir.tar.gz') {
                $homedirTar = $name;
            } elseif (preg_match('#^mysql/([A-Za-z0-9_]{1,64})\.sql$#D', $m[2], $mm)) {
                $sql[$mm[1]] = $name;
            }
        }
        fclose($fh);
        @unlink($list);
        if ($type === 'full' && $prefix !== null) {
            if ($homedirDir) {
                // "./cpmove-x/homedir/a" has one more path part to strip than "cpmove-x/homedir/a".
                $strip = strncmp($prefix, './', 2) === 0 ? 3 : 2;
                $files = ['member' => $prefix . '/homedir', 'strip' => $strip, 'nested' => null];
            } elseif ($homedirTar !== null) {
                $files = ['member' => null, 'strip' => 0, 'nested' => $homedirTar];
            }
        }
        return ['files' => $files, 'sql' => $sql, 'mysql_seen' => $mysqlSeen];
    }

    /**
     * @return array{0:string,1:string,2:string} state (ok|partial|failed), what was done, problem text
     */
    private static function restoreFiles(string $user, string $archive, bool $gz, array $files, string $target, string $work, ?array $dir = null, bool $exact = false): array
    {
        $dir = $dir ?? self::targetDir($user, $target);
        if ($dir === null) {
            return ['failed', '', 'the restore folder could not be created'];
        }
        $into = $dir['dir'];
        $where = $dir['where'];
        $source = $archive;
        $z = $gz;
        if ($files['nested'] !== null) {
            // pkgacct kept the home folder as a tar inside the archive: copy that member out first.
            $source = $work . '/homedir.tar';
            $r = Sys::run(array_merge(Sys::lowPriority(), Sys::cmd('tar'), [$gz ? '-xzOf' : '-xOf', $archive, $files['nested']]), null, $source, 0);
            if ($r['code'] !== 0) {
                return ['failed', '', 'the home folder inside the backup could not be read'];
            }
            $z = substr($files['nested'], -3) === '.gz';
        }
        $argv = array_merge(Sys::cmd('tar'), [$z ? '-xzf' : '-xf', '-', '-C', $into, '--no-same-owner']);
        if (self::gnuTar()) {
            // Leave folders that already exist as they are (permissions, dates). Some, like LiteSpeed's
            // lscache, are managed by the web server and the account may not change them.
            $argv[] = '--no-overwrite-dir';
            $argv[] = '--warning=no-timestamp';
            if ($exact) {
                // Only ever into a new, empty restore folder: also remove what was deleted between parts.
                $argv[] = '--listed-incremental=/dev/null';
            }
        }
        if ($files['member'] !== null) {
            $argv[] = '--strip-components=' . $files['strip'];
            $argv[] = $files['member'];
        }
        $r = Sys::asUser($user, $argv, null, $source);
        if ($source !== $archive) {
            @unlink($source);
        }
        $done = 'website files restored into ' . $where;
        if ($r['code'] === 0) {
            return ['ok', $done, ''];
        }
        Log::warn("restore files for $user exited {$r['code']}: " . trim(substr(Log::redact($r['err']), -1000)));
        [$kind, $detail] = self::classifyTarErrors($r['err']);
        if ($kind === 'harmless') {
            return ['ok', $done . " ($detail)", ''];
        }
        if ($kind === 'fatal') {
            return ['failed', '', 'the files could not be restored: ' . $detail];
        }
        return ['partial', $done, 'some files could not be written: ' . $detail];
    }

    private static ?bool $gnuTar = null;

    private static function gnuTar(): bool
    {
        if (self::$gnuTar === null) {
            $r = Sys::run(array_merge(Sys::cmd('tar'), ['--version']), null, null, 30);
            self::$gnuTar = stripos($r['out'], 'GNU tar') !== false;
        }
        return self::$gnuTar;
    }

    /**
     * Sort tar's complaints: only permission/date changes refused (harmless: the files are there),
     * a broken archive (fatal), or real write errors (partial).
     * @return array{0:string,1:string} harmless|partial|fatal, short text for the customer
     */
    public static function classifyTarErrors(string $err): array
    {
        $lines = [];
        // Split first: redact() turns line breaks into spaces.
        foreach (preg_split('/\r?\n/', $err) ?: [] as $line) {
            $line = trim((string) preg_replace('#^\S*tar(\.exe)?:\s*#', '', trim(Log::redact($line))));
            if ($line === '' || preg_match('/Exiting with failure status|Error exit delayed/i', $line)) {
                continue;
            }
            $lines[] = $line;
        }
        foreach ($lines as $line) {
            if (preg_match('/Unexpected EOF|not in gzip format|Error is not recoverable|does not look like a tar archive|invalid compressed data|Damaged tar archive/i', $line)) {
                return ['fatal', 'the backup file is damaged (' . substr($line, 0, 150) . ')'];
            }
        }
        $harmless = 0;
        $other = [];
        foreach ($lines as $line) {
            if (preg_match('/Cannot (utime|change mode|change ownership|set (modification|access) time)/i', $line)) {
                $harmless++;
            } else {
                $other[] = substr($line, 0, 150);
            }
        }
        if (!$other) {
            return ['harmless', $harmless === 1
                ? '1 existing folder kept its current permissions'
                : "$harmless existing folders kept their current permissions"];
        }
        $other = array_values(array_unique($other));
        $more = count($other) > 3 ? ' and ' . (count($other) - 3) . ' more' : '';
        return ['partial', implode('; ', array_slice($other, 0, 3)) . $more];
    }

    /**
     * @param array<string,string> $sql database => archive member
     * @return array{0:list<string>,1:array<string,string>,2:list<string>} restored, failed (db => reason), notes
     */
    private static function restoreDatabases(string $user, string $archive, bool $gz, array $sql, string $work): array
    {
        $done = [];
        $failed = [];
        $notes = [];
        $existing = Sys::databases($user);
        $targets = [];
        foreach ($sql as $db => $member) {
            if (in_array($db, $existing, true)) {
                $targets[$db] = $member;
                continue;
            }
            // Gone (for example after a disaster): ask cPanel to create it for this account.
            // cPanel itself refuses names that do not belong to the account.
            try {
                Sys::uapi($user, 'Mysql', 'create_database', ['name' => $db]);
                $targets[$db] = $member;
                $notes[] = "database $db was created again (give your database user access to it in cPanel > MySQL Databases)";
            } catch (UserError $e) {
                $failed[$db] = 'it does not exist and could not be created';
            }
        }
        if (!$targets) {
            return [$done, $failed, $notes];
        }

        $home = Sys::homedir($user);
        $tmpUser = 'gcbr_' . bin2hex(random_bytes(8));
        $password = rtrim(strtr(base64_encode(random_bytes(24)), '+/', 'Aa'), '=') . '-9z';
        Log::addSecret($password);
        $priv = null;
        $grants = '';
        foreach (array_keys($targets) as $db) {
            // In GRANT, "_" and "%" are wildcards: escape them so the grant covers exactly this database.
            $grants .= 'GRANT ALL PRIVILEGES ON `' . addcslashes($db, '_%') . "`.* TO '$tmpUser'@'localhost';\n";
        }
        try {
            self::rootSql("CREATE USER '$tmpUser'@'localhost' IDENTIFIED BY '$password';\n" . $grants);
            $r = Sys::asUser($user, array_merge(Sys::cmd('mktemp'), ['-d', $home . '/.gcb-restore-XXXXXXXX']));
            $priv = trim($r['out']);
            if ($r['code'] !== 0 || !preg_match('#^' . preg_quote($home, '#') . '/\.gcb-restore-[A-Za-z0-9]{8}$#D', $priv)) {
                $priv = null;
                throw new UserError('Could not prepare a private folder for the database restore.');
            }
            $cnf = $priv . '/my.cnf';
            $r = Sys::asUser($user, array_merge(Sys::cmd('dd'), ['of=' . $cnf, 'status=none']), "[client]\nuser=$tmpUser\npassword=$password\nhost=localhost\n");
            if ($r['code'] !== 0) {
                throw new UserError('Could not prepare the database login.');
            }
            foreach ($targets as $db => $member) {
                $file = $work . '/db.sql';
                try {
                    self::extractSql($archive, $gz, $member, $file);
                    $r = Sys::asUser($user, array_merge(Sys::cmd('mysql'), ['--defaults-extra-file=' . $cnf, '--local-infile=0', '--default-character-set=utf8mb4', $db]), null, $file);
                    if ($r['code'] !== 0) {
                        $err = trim(substr(Log::redact($r['err']), -300));
                        $failed[$db] = 'MySQL reported an error' . ($err !== '' ? ': ' . $err : '');
                    } else {
                        $done[] = $db;
                    }
                } catch (UserError $e) {
                    $failed[$db] = $e->getMessage();
                } finally {
                    @unlink($file);
                }
            }
        } finally {
            if ($priv !== null) {
                Sys::asUser($user, array_merge(Sys::cmd('rm'), ['-rf', $priv]));
            }
            try {
                self::rootSql("DROP USER IF EXISTS '$tmpUser'@'localhost';\n");
            } catch (\Throwable $e) {
                Log::error("Could not remove temporary MySQL user $tmpUser: " . $e->getMessage());
            }
        }
        return [$done, $failed, $notes];
    }

    /** Fixed SQL for root's mysql client, sent over stdin. */
    private static function rootSql(string $sql): void
    {
        $r = Sys::run(Sys::cmd('mysql'), $sql, null, 120, ['HOME' => '/root']);
        if ($r['code'] !== 0) {
            Log::error('root mysql failed: ' . substr(Log::redact($r['err']), -500));
            throw new UserError('The database restore could not be prepared. Please contact support.');
        }
    }

    /**
     * Copy one SQL member out of the archive, removing DEFINER clauses (they name the original
     * MySQL user, and creating objects for another user needs rights a customer does not have).
     */
    private static function extractSql(string $archive, bool $gz, string $member, string $out): void
    {
        $proc = proc_open(array_merge(Sys::lowPriority(), Sys::cmd('tar'), [$gz ? '-xzOf' : '-xOf', $archive, $member]), [
            0 => ['file', Sys::devNull(), 'r'], 1 => ['pipe', 'w'], 2 => ['file', Sys::devNull(), 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            throw new UserError('The database dump could not be read from the backup.');
        }
        $fh = fopen($out, 'wb');
        $written = 0;
        $minFree = Config::int('min_free_bytes');
        try {
            while (($line = fgets($pipes[1])) !== false) {
                if (stripos($line, 'DEFINER') !== false) {
                    $line = (string) preg_replace('/\sDEFINER\s*=\s*(?:`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|[A-Za-z0-9_.%-]+)@(?:`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|[A-Za-z0-9_.%-]+)/i', '', $line);
                }
                fwrite($fh, $line);
                $written += strlen($line);
                if ($written > 268435456) {
                    $written = 0;
                    $free = @disk_free_space(dirname($out));
                    if ($free !== false && $free < $minFree) {
                        throw new UserError('the server ran out of space while reading the dump');
                    }
                }
            }
        } finally {
            fclose($fh);
            fclose($pipes[1]);
            $code = proc_close($proc);
        }
        if ($code !== 0) {
            throw new UserError('the dump could not be read from the backup');
        }
    }
}

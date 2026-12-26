<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

use GenHost\CloudBackup\Dest\Destination;

/** Runs one backup job: create archive, upload, delete old copies, record and notify. */
final class Runner
{
    private const HISTORY_MAX = 50;

    public static function isRunning(string $user, string $jobId): bool
    {
        $fh = Fs::lockHandle('job-' . $user . '-' . $jobId);
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    private const UPLOADS_MAX = 500;

    /**
     * Remote file names.
     * - full: cPanel's own Backup Wizard name, backup-M.D.YYYY_HH-MM-SS_USER.tar.gz, which
     *   /scripts/restorepkg and WHM > Restore a Full Backup/cpmove File recognise directly.
     * - homedir / databases: descriptive names (these are not restorepkg archives).
     */
    public static function remoteName(string $user, string $type, int $time, string $ext): string
    {
        switch ($type) {
            case 'full':
                return 'backup-' . date('n.j.Y_H-i-s', $time) . '_' . $user . '.' . $ext;
            case 'homedir':
                return 'homedir-' . $user . '-' . date('Y-m-d_H-i-s', $time) . '.' . $ext;
            default:
                return 'mysql-' . $user . '-' . date('Y-m-d_H-i-s', $time) . '.' . $ext;
        }
    }

    /**
     * Name of an incremental part: incr-TYPE-USER-<full backup time>-<part no.>-<time>.tar.gz.
     * It never matches cPanel's backup-*.tar.gz pattern, so nobody feeds a part alone to restorepkg.
     */
    public static function incrName(string $user, string $type, int $base, int $seq, int $time): string
    {
        return 'incr-' . $type . '-' . $user . '-' . date('Ymd-His', $base) . '-' . sprintf('%03d', $seq) . '-' . date('Ymd-His', $time) . '.tar.gz';
    }

    /** Names used by version 1.0.0 (job id inside the name); still cleaned up by retention. */
    public static function ownPattern(string $user, string $jobId): string
    {
        return '/^genhost_' . preg_quote($user, '/') . '_' . preg_quote($jobId, '/') . '_[a-z]+_(\d{8}-\d{6})\.tar(\.gz)?$/D';
    }

    public static function run(string $user, string $jobId, bool $manual): void
    {
        Validate::username($user);
        Validate::id($jobId, 'job');
        $jobLock = Fs::lockHandle('job-' . $user . '-' . $jobId);
        if (!flock($jobLock, LOCK_EX | LOCK_NB)) {
            fclose($jobLock);
            return;
        }
        // One job per account at a time, and at most max_parallel backups on the whole server.
        $userLock = Fs::lockHandle('run-' . $user);
        flock($userLock, LOCK_EX);
        try {
            self::runLocked($user, $jobId, $manual);
        } finally {
            Queue::forget($user, 'backup', $jobId);
            flock($userLock, LOCK_UN);
            fclose($userLock);
            flock($jobLock, LOCK_UN);
            fclose($jobLock);
        }
    }

    private static function runLocked(string $user, string $jobId, bool $manual): void
    {
        $slot = null;
        $work = null;
        $start = time();
        $status = 'failed';
        $message = '';
        $size = 0;
        $job = null;
        $snapNext = null;
        $committed = false;
        try {
            $slot = self::acquireSlot();
            $start = time();
            $job = Store::update($user, static function (array &$doc) use ($jobId, $start) {
                if (!isset($doc['jobs'][$jobId])) {
                    return null;
                }
                $doc['jobs'][$jobId]['state'] = 'running';
                $doc['jobs'][$jobId]['started_at'] = $start;
                return $doc['jobs'][$jobId];
            });
            if ($job === null) {
                return;
            }
            if (!Sys::userExists($user)) {
                throw new UserError('The cPanel account no longer exists.');
            }
            if (Sys::suspended($user)) {
                throw new UserError('The account is suspended, so the backup was skipped.');
            }
            if (!Sys::hasFeature($user)) {
                throw new UserError('Gryphon Backup is not included in this hosting plan any more.');
            }
            $doc = Store::read($user);
            $destRec = $doc['destinations'][$job['destination_id']] ?? null;
            if (!is_array($destRec)) {
                throw new UserError('The storage destination of this job was deleted.');
            }
            $dest = Factory::build($user, $destRec);

            $staging = Config::stagingDir();
            Fs::ensureDir($staging);
            $need = max(Config::int('min_free_bytes'), $job['backup_type'] === 'databases' ? 0 : (int) (Sys::diskUsedBytes($user) * 1.1));
            $free = @disk_free_space($staging);
            if ($free !== false && $free < $need) {
                Log::error("Not enough staging space for $user: need $need, free $free");
                throw new UserError('The server does not have enough free space to build this backup right now. Our team has been notified.');
            }
            $work = $staging . '/' . $user . '-' . $jobId . '-' . bin2hex(random_bytes(4));
            Fs::ensureDir($work);

            // Incremental jobs: a new full backup, or the changes since the last run of this chain.
            $type = (string) $job['backup_type'];
            $incrOn = !empty($job['incremental']) && in_array($type, Backup::INCREMENTAL_TYPES, true);
            $oldChain = is_array($job['chain'] ?? null) ? $job['chain'] : null;
            $incr = null;
            $base = $start;
            $seq = 0;
            if ($incrOn) {
                if ($oldChain !== null && self::chainUsable($oldChain, $type, (string) $destRec['id'], (int) ($job['full_every'] ?? 7), $start, $dest, $user)) {
                    $base = (int) $oldChain['base'];
                    $seq = (int) $oldChain['seq'] + 1;
                    $incr = ['next' => Backup::snapPath($user, $jobId, $base, $seq), 'prev' => (string) $oldChain['snap']];
                } else {
                    $incr = ['next' => Backup::snapPath($user, $jobId, $start, 0), 'prev' => null];
                }
                $snapNext = $incr['next'];
            }
            $archive = Backup::create($user, $type, $work, $doc, $incr);
            if (!$archive['incremental']) {
                $base = $start;
                $seq = 0;
            }
            $size = (int) filesize($archive['path']);
            $name = $seq > 0 ? self::incrName($user, $type, $base, $seq, $start) : self::remoteName($user, $type, $start, $archive['ext']);
            $dest->upload($archive['path'], $name);
            Fs::rmTree($work);
            $work = null;
            $chain = $incrOn ? ['dest' => (string) $destRec['id'], 'type' => $type, 'base' => $base, 'seq' => $seq, 'snap' => (string) $snapNext, 't' => $start] : null;
            Store::update($user, static function (array &$doc) use ($jobId, $chain): void {
                if (isset($doc['jobs'][$jobId])) {
                    $doc['jobs'][$jobId]['chain'] = $chain;
                }
            });
            $committed = true;
            // The change list this run started from is not needed any more.
            if ($oldChain !== null && ($oldChain['snap'] ?? '') !== '' && $oldChain['snap'] !== $snapNext) {
                Backup::dropSnapshot($user, (string) $oldChain['snap']);
            }

            // Remember every file this job uploaded: retention only ever deletes files on this list,
            // so a customer's own backup-*.tar.gz files in the same folder are never touched.
            $mailBytes = $archive['mail_bytes'];
            $uploads = Store::update($user, static function (array &$doc) use ($jobId, $name, $start, $destRec, $mailBytes): array {
                if ($mailBytes !== null) {
                    $doc['mail_usage'] = ['bytes' => $mailBytes, 't' => time()];
                }
                if (!isset($doc['jobs'][$jobId])) {
                    return [];
                }
                $list = is_array($doc['jobs'][$jobId]['uploads'] ?? null) ? $doc['jobs'][$jobId]['uploads'] : [];
                $list = array_values(array_filter($list, static fn ($u) => is_array($u) && ($u['name'] ?? '') !== $name));
                $list[] = ['name' => $name, 't' => $start, 'dest' => (string) $destRec['id']];
                $doc['jobs'][$jobId]['uploads'] = array_slice($list, -self::UPLOADS_MAX);
                return $doc['jobs'][$jobId]['uploads'];
            });

            [$deleted, $pruneError, $deletedNames] = self::prune($dest, $user, $jobId, (int) $job['retention'], $uploads, (string) $destRec['id']);
            if ($deletedNames) {
                Store::update($user, static function (array &$doc) use ($jobId, $deletedNames, $destRec): void {
                    if (isset($doc['jobs'][$jobId]['uploads'])) {
                        $doc['jobs'][$jobId]['uploads'] = array_values(array_filter($doc['jobs'][$jobId]['uploads'],
                            static fn ($u) => !(($u['dest'] ?? '') === (string) $destRec['id'] && in_array($u['name'] ?? '', $deletedNames, true))));
                    }
                });
            }
            // Refresh the list on the Restore tab (also drops files deleted in the storage).
            try {
                Catalog::scan($user, (string) $destRec['id'], $dest);
            } catch (\Throwable $e) {
                Log::warn("catalog after run $user/$jobId: " . $e->getMessage());
            }
            $status = 'success';
            $message = $seq > 0
                ? "Uploaded the changes since the full backup of " . date('j M Y, H:i', $base) . ": $name (" . self::human($size) . ')'
                : "Uploaded $name (" . self::human($size) . ')';
            if ($deleted > 0) {
                $message .= ", removed $deleted old backup" . ($deleted === 1 ? '' : 's');
            }
            if ($archive['notes']) {
                $message .= '. ' . ucfirst(implode('; ', $archive['notes']));
            }
            if ($archive['mail_skipped']) {
                // Shown (and e-mailed) as a warning, so the customer knows their e-mail is not covered.
                $status = 'warning';
            }
            if ($pruneError !== '') {
                $status = 'warning';
                $message .= '. Old backups could not be cleaned up: ' . $pruneError;
            }
        } catch (ReauthRequired $e) {
            $message = $e->getMessage();
            self::markDest($user, (string) ($job['destination_id'] ?? ''), 'reconnect');
        } catch (UserError $e) {
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            $message = 'Internal error (reference ' . Log::internal($e, "run $user/$jobId") . '). Please contact support.';
        } finally {
            if ($work !== null) {
                Fs::rmTree($work);
            }
            if ($snapNext !== null && !$committed) {
                // The upload did not happen: the next run starts again from the previous list.
                Backup::dropSnapshot($user, $snapNext);
            }
            if ($slot !== null) {
                flock($slot, LOCK_UN);
                fclose($slot);
            }
        }

        if ($job !== null) {
            $entry = ['job_id' => $jobId, 'label' => $job['label'], 'started' => $start, 'finished' => time(), 'status' => $status, 'message' => $message, 'size' => $size, 'manual' => $manual];
            Store::update($user, static function (array &$doc) use ($jobId, $entry): void {
                if (isset($doc['jobs'][$jobId])) {
                    $doc['jobs'][$jobId]['state'] = null;
                    $doc['jobs'][$jobId]['last_run'] = $entry['finished'];
                    $doc['jobs'][$jobId]['last_status'] = $entry['status'];
                    $doc['jobs'][$jobId]['last_message'] = $entry['message'];
                }
                array_unshift($doc['history'], $entry);
                $doc['history'] = array_slice($doc['history'], 0, self::HISTORY_MAX);
            });
            Log::info("job $user/$jobId $status: $message");
            $notify = (string) ($job['notify'] ?? 'failure');
            if ($notify === 'always' || ($notify === 'failure' && $status !== 'success')) {
                Mailer::notify($user, (string) $job['label'], $status, $message);
            }
        }
    }

    /** Highest part number in one chain; then a new full backup starts anyway. */
    public const MAX_CHAIN = 99;

    /**
     * May the next run add to this chain? Not when the storage, type or full-backup interval
     * changed, the chain is long enough, or any part (or its full backup) left the storage.
     */
    private static function chainUsable(array $chain, string $type, string $destId, int $fullEvery, int $now, Destination $dest, string $user): bool
    {
        if (($chain['dest'] ?? '') !== $destId || ($chain['type'] ?? '') !== $type || (string) ($chain['snap'] ?? '') === '') {
            return false;
        }
        $base = (int) ($chain['base'] ?? 0);
        $seq = (int) ($chain['seq'] ?? 0);
        // 30 minutes of slack, so "every 7 days" really makes the new full backup on day 7.
        if ($seq >= self::MAX_CHAIN || $now - $base >= max(1, $fullEvery) * 86400 - 1800) {
            return false;
        }
        $have = [];
        $full = false;
        foreach ($dest->listFiles() as $f) {
            $p = Catalog::parse($user, (string) $f['name']);
            if ($p === null || $p['type'] !== $type) {
                continue;
            }
            if ($p['base'] === null && $p['t'] === $base) {
                $full = true;
            } elseif ($p['base'] === $base) {
                $have[$p['seq']] = true;
            }
        }
        if (!$full) {
            return false;
        }
        for ($i = 1; $i <= $seq; $i++) {
            if (!isset($have[$i])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Keep the newest $keep backups of this job in this destination and delete the rest.
     * Only files this job uploaded (its list) or 1.0.0-style names with its job id are candidates.
     * @param list<array{name:string,t:int,dest?:string}> $uploads
     * @return array{0:int,1:string,2:list<string>} deleted count, error text, deleted names
     */
    public static function prune(Destination $dest, string $user, string $jobId, int $keep, array $uploads = [], string $destId = ''): array
    {
        $known = [];
        foreach ($uploads as $u) {
            if (is_array($u) && is_string($u['name'] ?? null) && ($destId === '' || ($u['dest'] ?? '') === $destId)) {
                $known[$u['name']] = (int) ($u['t'] ?? 0);
            }
        }
        $deletedNames = [];
        try {
            $re = self::ownPattern($user, $jobId);
            $mine = [];
            foreach ($dest->listFiles() as $f) {
                if (isset($known[$f['name']])) {
                    $mine[] = ['id' => $f['id'], 'name' => $f['name'], 't' => $known[$f['name']]];
                } elseif (preg_match($re, $f['name'], $m)) {
                    $dt = \DateTime::createFromFormat('Ymd-His', $m[1]);
                    $mine[] = ['id' => $f['id'], 'name' => $f['name'], 't' => $dt ? $dt->getTimestamp() : 0];
                }
            }
            // Backups the customer locked are never deleted and do not count towards $keep.
            // Read just before deleting, so a lock set during the backup is respected.
            $locked = [];
            if ($destId !== '') {
                foreach ((array) (Store::read($user)['marks'][$destId] ?? []) as $name => $m) {
                    if (is_array($m) && !empty($m['locked'])) {
                        $locked[(string) $name] = true;
                    }
                }
            }
            // Incremental parts belong to their full backup: a chain is kept or deleted as a whole,
            // and a lock on any part keeps the whole chain (a part cannot be restored without the rest).
            $groups = [];
            foreach ($mine as $f) {
                $p = Catalog::parse($user, $f['name']);
                $key = $p === null ? 'n:' . $f['name'] : $p['type'] . ':' . ($p['base'] ?? $p['t']);
                $f['seq'] = $p['seq'] ?? 0;
                $groups[$key][] = $f;
            }
            $list = [];
            foreach ($groups as $g) {
                $list[] = [
                    'files' => $g,
                    'newest' => max(array_column($g, 't')),
                    'locked' => (bool) array_filter($g, static fn ($f) => isset($locked[$f['name']])),
                ];
            }
            usort($list, static fn ($a, $b) => $b['newest'] <=> $a['newest']);
            // Keep whole chains, newest first, until at least $keep restore points are kept.
            $kept = 0;
            foreach ($list as $g) {
                if ($g['locked']) {
                    continue;
                }
                if ($kept < max(1, $keep)) {
                    $kept += count($g['files']);
                    continue;
                }
                // Newest part first, the full backup last: an interrupted clean-up never leaves parts without their base.
                usort($g['files'], static fn ($a, $b) => $b['seq'] <=> $a['seq']);
                foreach ($g['files'] as $old) {
                    $dest->delete($old['id']);
                    $deletedNames[] = $old['name'];
                }
            }
            return [count($deletedNames), '', $deletedNames];
        } catch (UserError $e) {
            return [count($deletedNames), $e->getMessage(), $deletedNames];
        }
    }

    /** @return resource a server-wide slot (at most max_parallel backups/restores at once) */
    public static function acquireSlot()
    {
        $max = max(1, Config::int('max_parallel'));
        $deadline = time() + 12 * 3600;
        while (true) {
            for ($i = 1; $i <= $max; $i++) {
                $fh = Fs::lockHandle('slot-' . $i);
                if (flock($fh, LOCK_EX | LOCK_NB)) {
                    return $fh;
                }
                fclose($fh);
            }
            if (time() > $deadline) {
                throw new UserError('The server was too busy to run this backup. It will run at the next scheduled time.');
            }
            sleep(15);
        }
    }

    private static function markDest(string $user, string $destId, string $status): void
    {
        if ($destId === '') {
            return;
        }
        try {
            Store::update($user, static function (array &$doc) use ($destId, $status): void {
                if (isset($doc['destinations'][$destId])) {
                    $doc['destinations'][$destId]['status'] = $status;
                }
            });
        } catch (\Throwable $e) {
            Log::internal($e, 'markDest');
        }
    }

    public static function human(int $bytes): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float) $bytes;
        while ($v >= 1024 && $i < 4) {
            $v /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) $bytes : number_format($v, 1)) . ' ' . $u[$i];
    }
}

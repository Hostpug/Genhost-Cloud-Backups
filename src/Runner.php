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

    public static function remoteName(string $user, string $jobId, string $type, int $time, string $ext): string
    {
        return sprintf('genhost_%s_%s_%s_%s.%s', $user, $jobId, $type, date('Ymd-His', $time), $ext);
    }

    /** Only files this job created match: a customer's own files in the same folder are never touched. */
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
                throw new UserError('Cloud Backups is not included in this hosting plan any more.');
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

            $archive = Backup::create($user, (string) $job['backup_type'], $work);
            $size = (int) filesize($archive['path']);
            $name = self::remoteName($user, $jobId, (string) $job['backup_type'], $start, $archive['ext']);
            $dest->upload($archive['path'], $name);
            Fs::rmTree($work);
            $work = null;

            [$deleted, $pruneError] = self::prune($dest, $user, $jobId, (int) $job['retention']);
            $status = 'success';
            $message = "Uploaded $name (" . self::human($size) . ')';
            if ($deleted > 0) {
                $message .= ", removed $deleted old backup" . ($deleted === 1 ? '' : 's');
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

    /** @return array{0:int,1:string} deleted count, error text */
    public static function prune(Destination $dest, string $user, string $jobId, int $keep): array
    {
        try {
            $re = self::ownPattern($user, $jobId);
            $mine = [];
            foreach ($dest->listFiles() as $f) {
                if (preg_match($re, $f['name'], $m)) {
                    $mine[] = ['id' => $f['id'], 'ts' => $m[1]];
                }
            }
            usort($mine, static fn ($a, $b) => strcmp($b['ts'], $a['ts']));
            $deleted = 0;
            foreach (array_slice($mine, max(1, $keep)) as $old) {
                $dest->delete($old['id']);
                $deleted++;
            }
            return [$deleted, ''];
        } catch (UserError $e) {
            return [0, $e->getMessage()];
        }
    }

    /** @return resource */
    private static function acquireSlot()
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

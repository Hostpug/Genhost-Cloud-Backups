<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * Runs every 5 minutes from /etc/cron.d. Due jobs are put on the server-wide Queue, and up to
 * max_parallel workers take tasks from it one after another (backups, restores, copies). So 500
 * jobs at 02:00 never mean 500 processes, just max_parallel.
 */
final class Cron
{
    public static function tick(string $php, string $engine): void
    {
        $lock = Fs::lockHandle('cron');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            $now = time();
            // Ask the license service every 5 minutes (here, so the cPanel page rarely has to wait for it).
            try {
                License::status();
            } catch (\Throwable $e) {
                Log::internal($e, 'license');
            }
            $missing = self::missingUsers();
            foreach (Store::users() as $user) {
                if (!Sys::userExists($user)) {
                    self::handleMissing($user, $missing, $now);
                } else {
                    unset($missing[$user]);
                }
            }
            Fs::writeAtomic(Paths::data() . '/missing.json', json_encode($missing));
            Queue::dropStale();
            self::enqueueDue($now);
            $waiting = Queue::waiting();
            for ($i = 1, $max = max(1, Config::int('max_parallel')); $i <= $max && $waiting > 0; $i++) {
                if (!self::workerBusy($i)) {
                    Sys::spawn([$php, $engine, 'worker', (string) $i]);
                    $waiting--;
                }
            }
            OAuth::cleanup();
            self::cleanStaging();
            // kh-* host keys, sk-* key files left by a crash (normally removed after each connection).
            foreach (array_merge(glob(Paths::tmp() . '/kh-*') ?: [], glob(Paths::tmp() . '/sk-*') ?: []) as $f) {
                if (@filemtime($f) < $now - 86400) {
                    @unlink($f);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function workerBusy(int $n): bool
    {
        $fh = Fs::lockHandle('worker-' . $n);
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    /**
     * A worker: takes tasks from the queue one after another until none are left (at most 23 hours).
     * Holding the worker-N lock is what makes it count as one of the max_parallel slots.
     */
    public static function worker(int $n): void
    {
        $n = max(1, min($n, max(1, Config::int('max_parallel'))));
        $end = time() + 23 * 3600;
        do {
            $lock = Fs::lockHandle('worker-' . $n);
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                return;
            }
            try {
                Queue::dropStale($n);
                while (time() < $end && ($task = Queue::take($n)) !== null) {
                    try {
                        if ($task['kind'] === 'restore') {
                            Restore::run($task['user'], $task['ref']);
                        } else {
                            Runner::run($task['user'], $task['ref'], $task['manual']);
                        }
                    } catch (\Throwable $e) {
                        Log::internal($e, "worker $n {$task['kind']} {$task['user']}/{$task['ref']}");
                    } finally {
                        Queue::forget($task['user'], $task['kind'], $task['ref']);
                    }
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            // A task added while this worker was finishing saw it as busy and did not start a new
            // one: look once more after letting go of the lock.
        } while (time() < $end && Queue::waiting() > 0);
    }

    /** Put every due job on the queue. next_run moves forward at once, so a job is queued once per run. */
    public static function enqueueDue(int $now): void
    {
        // Not licensed: nothing is queued. The jobs keep their times and run once the license is active again.
        if (!License::active()) {
            return;
        }
        foreach (Store::users() as $user) {
            if (!Sys::userExists($user)) {
                continue;
            }
            try {
                $doc = Store::read($user);
            } catch (\Throwable $e) {
                Log::internal($e, "cron read $user");
                continue;
            }
            foreach ($doc['jobs'] as $id => $job) {
                $at = (int) ($job['next_run'] ?? 0);
                if (empty($job['enabled']) || $at <= 0 || $at > $now) {
                    continue;
                }
                $id = (string) $id;
                $claimed = Store::update($user, static function (array &$doc) use ($id, $now): bool {
                    $job = $doc['jobs'][$id] ?? null;
                    if (!is_array($job) || empty($job['enabled']) || (int) ($job['next_run'] ?? 0) > $now || (int) ($job['next_run'] ?? 0) <= 0) {
                        return false;
                    }
                    $doc['jobs'][$id]['next_run'] = Schedule::next($job['schedule'], $now);
                    return true;
                });
                // Already waiting or running (a long backup)? Then this run is skipped, not doubled.
                if ($claimed && !Runner::isRunning($user, $id) && !Queue::add($user, 'backup', $id, false)) {
                    Log::info("cron: $user/$id is still waiting from its last run; not queued twice");
                }
            }
        }
    }

    private static function missingUsers(): array
    {
        $raw = Fs::read(Paths::data() . '/missing.json');
        $j = $raw === null ? null : json_decode($raw, true);
        return is_array($j) ? $j : [];
    }

    /** A terminated account's saved logins are deleted 7 days after it disappears (not at once, in case of a restore). */
    private static function handleMissing(string $user, array &$missing, int $now): void
    {
        $since = (int) ($missing[$user] ?? 0);
        if ($since === 0) {
            $missing[$user] = $now;
            return;
        }
        if ($now - $since > 7 * 86400) {
            Store::remove($user);
            Backup::dropAllSnapshots($user);
            Queue::forgetUser($user);
            unset($missing[$user]);
            Log::info("Removed the settings of $user: the cPanel account has been gone for 7 days.");
        }
    }

    /** Remove leftovers of runs that crashed (older than 2 days and not in use). */
    private static function cleanStaging(): void
    {
        $dir = Config::stagingDir();
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if (!preg_match('/^([a-z0-9][a-z0-9_-]{0,31})-([a-f0-9]{16})-[a-f0-9]{8}$/D', $e, $m)) {
                continue;
            }
            $path = "$dir/$e";
            if (@filemtime($path) < time() - 2 * 86400 && !Runner::isRunning($m[1], $m[2])) {
                Fs::rmTree($path);
            }
        }
    }
}

<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * Runs every 5 minutes from /etc/cron.d. If any job is due it makes sure up to max_parallel
 * workers are running; each worker takes the oldest due job, runs it, and repeats until none
 * are left. So 500 jobs at 02:00 never mean 500 processes, just max_parallel.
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
            $missing = self::missingUsers();
            foreach (Store::users() as $user) {
                if (!Sys::userExists($user)) {
                    self::handleMissing($user, $missing, $now);
                } else {
                    unset($missing[$user]);
                }
            }
            Fs::writeAtomic(Paths::data() . '/missing.json', json_encode($missing));
            if (self::findDue($now) !== null) {
                for ($i = 1, $max = max(1, Config::int('max_parallel')); $i <= $max; $i++) {
                    if (!self::workerBusy($i)) {
                        Sys::spawn([$php, $engine, 'worker', (string) $i]);
                    }
                }
            }
            OAuth::cleanup();
            self::cleanStaging();
            foreach (glob(Paths::tmp() . '/kh-*') ?: [] as $f) {
                if (@filemtime($f) < $now - 86400) {
                    @unlink($f);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function workerBusy(int $n): bool
    {
        $fh = Fs::lockHandle('worker-' . $n);
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    /** A worker: runs due jobs one after another until none are left (at most 23 hours). */
    public static function worker(int $n): void
    {
        $lock = Fs::lockHandle('worker-' . $n);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return;
        }
        try {
            $end = time() + 23 * 3600;
            while (time() < $end && ($next = self::claimNext()) !== null) {
                Runner::run($next[0], $next[1], false);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{0:string,1:string,2:int}|null the due job with the oldest next_run */
    private static function findDue(int $now): ?array
    {
        $best = null;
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
                if (!empty($job['enabled']) && $at > 0 && $at <= $now && ($best === null || $at < $best[2]) && !Runner::isRunning($user, (string) $id)) {
                    $best = [$user, (string) $id, $at];
                }
            }
        }
        return $best;
    }

    /**
     * Take the next due job. next_run moves forward at once, so a failing job cannot be
     * picked again until its next scheduled time, and two workers never take the same job.
     * @return array{0:string,1:string}|null
     */
    public static function claimNext(): ?array
    {
        $lock = Fs::lockHandle('claim');
        flock($lock, LOCK_EX);
        try {
            for ($tries = 0; $tries < 20; $tries++) {
                $now = time();
                $due = self::findDue($now);
                if ($due === null) {
                    return null;
                }
                [$user, $id] = $due;
                $claimed = Store::update($user, static function (array &$doc) use ($id, $now): bool {
                    $job = $doc['jobs'][$id] ?? null;
                    if (!is_array($job) || empty($job['enabled']) || (int) ($job['next_run'] ?? 0) > $now || (int) ($job['next_run'] ?? 0) <= 0) {
                        return false;
                    }
                    $doc['jobs'][$id]['next_run'] = Schedule::next($job['schedule'], $now);
                    $doc['jobs'][$id]['state'] = 'queued';
                    $doc['jobs'][$id]['queued_at'] = $now;
                    return true;
                });
                if ($claimed) {
                    return [$user, $id];
                }
            }
            return null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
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

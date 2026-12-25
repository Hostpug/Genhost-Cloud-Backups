<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/**
 * One server-wide queue for everything heavy: scheduled and manual backups, restores and
 * "copy to home folder". At most max_parallel workers run tasks, and never two tasks of the
 * same account at once, so a busy night means a waiting line, not a overloaded server.
 *
 * Order: restores and copies first (someone is waiting for their site), then backups started
 * by hand, then scheduled backups; oldest first within each group.
 *
 * Stored in a root-only JSON file and changed under the "queue" lock. Lock order is always
 * "user-*" before "queue" (or "queue" alone), never the other way round.
 */
final class Queue
{
    public const KINDS = ['backup', 'restore'];
    private const MAX = 20000;

    private static function file(): string
    {
        return Paths::data() . '/queue.json';
    }

    /** @return list<array{id:string,user:string,kind:string,ref:string,manual:bool,prio:int,seq:int,added:int,worker:int,started:int}> */
    private static function load(): array
    {
        $raw = Fs::read(self::file());
        $j = $raw === null ? null : json_decode($raw, true);
        if (!is_array($j)) {
            return [];
        }
        $out = [];
        foreach ($j as $e) {
            if (is_array($e) && is_string($e['user'] ?? null) && in_array($e['kind'] ?? null, self::KINDS, true) && is_string($e['ref'] ?? null)) {
                $out[] = [
                    'id' => (string) ($e['id'] ?? ''), 'user' => $e['user'], 'kind' => $e['kind'], 'ref' => $e['ref'],
                    'manual' => !empty($e['manual']), 'prio' => (int) ($e['prio'] ?? 2), 'seq' => (int) ($e['seq'] ?? 0),
                    'added' => (int) ($e['added'] ?? 0), 'worker' => (int) ($e['worker'] ?? 0), 'started' => (int) ($e['started'] ?? 0),
                ];
            }
        }
        return $out;
    }

    /**
     * @template T
     * @param callable(list<array> &$q): T $fn
     * @return T
     */
    private static function change(callable $fn)
    {
        Fs::ensureDir(Paths::data());
        $lock = Fs::lockHandle('queue');
        flock($lock, LOCK_EX);
        try {
            $q = self::load();
            $before = json_encode($q);
            $ret = $fn($q);
            $after = json_encode(array_values($q));
            if ($after !== $before) {
                Fs::writeAtomic(self::file(), $after);
            }
            return $ret;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function sortKey(array $a, array $b): int
    {
        return $a['prio'] <=> $b['prio'] ?: $a['seq'] <=> $b['seq'];
    }

    /** Add a task. Returns false if the same task is already waiting or running. */
    public static function add(string $user, string $kind, string $ref, bool $manual): bool
    {
        Validate::username($user);
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown queue kind.');
        }
        return self::change(static function (array &$q) use ($user, $kind, $ref, $manual): bool {
            $seq = 0;
            foreach ($q as $e) {
                if ($e['user'] === $user && $e['kind'] === $kind && $e['ref'] === $ref) {
                    return false;
                }
                $seq = max($seq, $e['seq']);
            }
            if (count($q) >= self::MAX) {
                throw new UserError('The server is very busy right now. Please try again later.');
            }
            $q[] = [
                'id' => Crypto::randomId(), 'user' => $user, 'kind' => $kind, 'ref' => $ref, 'manual' => $manual,
                'prio' => $kind === 'restore' ? 0 : ($manual ? 1 : 2), 'seq' => $seq + 1, 'added' => time(), 'worker' => 0, 'started' => 0,
            ];
            return true;
        });
    }

    public static function has(string $user, string $kind, ?string $ref = null): bool
    {
        foreach (self::load() as $e) {
            if ($e['user'] === $user && $e['kind'] === $kind && ($ref === null || $e['ref'] === $ref)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Where a task stands: null if not in the queue, else running (a worker took it) or waiting
     * with the number of tasks that will start before it. Other accounts' names are never shown.
     * @return array{running:bool,ahead:int}|null
     */
    public static function position(string $user, string $kind, string $ref): ?array
    {
        $q = self::load();
        $mine = null;
        foreach ($q as $e) {
            if ($e['user'] === $user && $e['kind'] === $kind && $e['ref'] === $ref) {
                $mine = $e;
            }
        }
        if ($mine === null) {
            return null;
        }
        if ($mine['started'] > 0) {
            return ['running' => true, 'ahead' => 0];
        }
        $ahead = 0;
        foreach ($q as $e) {
            if ($e['started'] === 0 && self::sortKey($e, $mine) < 0) {
                $ahead++;
            }
        }
        return ['running' => false, 'ahead' => $ahead];
    }

    /** Remove a task that has not started yet (the customer cancelled it). */
    public static function cancel(string $user, string $kind, string $ref): bool
    {
        return self::change(static function (array &$q) use ($user, $kind, $ref): bool {
            foreach ($q as $i => $e) {
                if ($e['user'] === $user && $e['kind'] === $kind && $e['ref'] === $ref && $e['started'] === 0) {
                    unset($q[$i]);
                    $q = array_values($q);
                    return true;
                }
            }
            return false;
        });
    }

    /** The task finished (or will never run): take it off the queue, whoever ran it. */
    public static function forget(string $user, string $kind, string $ref): void
    {
        self::change(static function (array &$q) use ($user, $kind, $ref): void {
            $q = array_values(array_filter($q, static fn ($e) => !($e['user'] === $user && $e['kind'] === $kind && $e['ref'] === $ref)));
        });
    }

    /** Remove every task of an account (its settings were deleted). */
    public static function forgetUser(string $user): void
    {
        self::change(static function (array &$q) use ($user): void {
            $q = array_values(array_filter($q, static fn ($e) => $e['user'] !== $user || $e['started'] > 0));
        });
    }

    /**
     * Give worker $worker the next task: the first in order whose account has nothing running.
     * @return array{id:string,user:string,kind:string,ref:string,manual:bool}|null
     */
    public static function take(int $worker): ?array
    {
        return self::change(static function (array &$q) use ($worker): ?array {
            $busy = [];
            foreach ($q as $e) {
                if ($e['started'] > 0) {
                    $busy[$e['user']] = true;
                }
            }
            $order = array_keys($q);
            usort($order, static fn ($a, $b) => self::sortKey($q[$a], $q[$b]));
            foreach ($order as $i) {
                $e = $q[$i];
                if ($e['started'] === 0 && !isset($busy[$e['user']])) {
                    $q[$i]['worker'] = $worker;
                    $q[$i]['started'] = time();
                    return $q[$i];
                }
            }
            return null;
        });
    }

    public static function waiting(): int
    {
        $n = 0;
        foreach (self::load() as $e) {
            if ($e['started'] === 0) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Tasks marked as taken by a worker that is no longer alive (server restart, killed process)
     * are dropped, so they do not block their account forever. $self: the calling worker's own
     * number, whose old entries are stale by definition (it has only just started).
     */
    public static function dropStale(?int $self = null): void
    {
        self::change(static function (array &$q) use ($self): void {
            foreach ($q as $i => $e) {
                if ($e['started'] > 0 && ($e['worker'] === $self || !Cron::workerBusy($e['worker']))) {
                    Log::warn("queue: dropped interrupted {$e['kind']} {$e['user']}/{$e['ref']} (worker {$e['worker']} is gone)");
                    unset($q[$i]);
                }
            }
            $q = array_values($q);
        });
    }

    /** Make sure enough workers are running for what is waiting (called after adding a task). */
    public static function kick(): void
    {
        $waiting = self::waiting();
        for ($i = 1, $max = max(1, Config::int('max_parallel')); $i <= $max && $waiting > 0; $i++) {
            if (!Cron::workerBusy($i)) {
                Sys::spawn([PHP_BINARY, Engine::path(), 'worker', (string) $i]);
                $waiting--;
            }
        }
    }
}

<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

use GenHost\CloudBackup\Dest\Destination;
use GenHost\CloudBackup\Dest\Ftp;

/**
 * The list of this account's backups in one storage, read live from the storage itself.
 * - A file deleted in the storage disappears from the list at the next scan.
 * - When a customer adds the same storage again (for example after a disaster), the scan
 *   finds the backups that are already there, by their names.
 * Only files named like this account's backups are listed, so other files in the folder
 * (or another account's backups in a shared bucket) are never offered for restore.
 */
final class Catalog
{
    private const MAX = 500;

    /**
     * The backup type and time encoded in the name. Incremental parts also carry the time of
     * their full backup ("base") and their place in the chain ("seq", 1 = first change set),
     * so a chain can be put together again from the storage alone.
     * @return array{type:string,t:int,base:?int,seq:int}|null
     */
    public static function parse(string $user, string $name): ?array
    {
        $u = preg_quote($user, '/');
        if (preg_match('/^incr-(full|homedir)-' . $u . '-(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})-(\d{3})-(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.tar\.gz$/D', $name, $m)) {
            $base = self::at($m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6], (int) $m[7]);
            $at = self::at($m[1], (int) $m[9], (int) $m[10], (int) $m[11], (int) $m[12], (int) $m[13], (int) $m[14]);
            $seq = (int) $m[8];
            if ($base === null || $at === null || $seq < 1 || $at['t'] < $base['t']) {
                return null;
            }
            return ['type' => $m[1], 't' => $at['t'], 'base' => $base['t'], 'seq' => $seq];
        }
        if (preg_match('/^backup-(\d{1,2})\.(\d{1,2})\.(\d{4})_(\d{2})-(\d{2})-(\d{2})_' . $u . '\.tar(\.gz)?$/D', $name, $m)) {
            return self::at('full', (int) $m[3], (int) $m[1], (int) $m[2], (int) $m[4], (int) $m[5], (int) $m[6]);
        }
        if (preg_match('/^(homedir|mysql)-' . $u . '-(\d{4})-(\d{2})-(\d{2})_(\d{2})-(\d{2})-(\d{2})\.tar\.gz$/D', $name, $m)) {
            return self::at($m[1] === 'mysql' ? 'databases' : 'homedir', (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6], (int) $m[7]);
        }
        // Names used by version 1.0.0.
        if (preg_match('/^genhost_' . $u . '_[A-Za-z0-9]{1,40}_(full|homedir|databases)_(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.tar(\.gz)?$/D', $name, $m)) {
            return self::at($m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6], (int) $m[7]);
        }
        return null;
    }

    private static function at(string $type, int $y, int $mo, int $d, int $h, int $mi, int $s): ?array
    {
        if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59) {
            return null;
        }
        return ['type' => $type, 't' => (int) mktime($h, $mi, $s, $mo, $d, $y), 'base' => null, 'seq' => 0];
    }

    /**
     * The files a restore of $file needs, oldest first: the full backup and every change set up
     * to $file. Throws when a part is missing (then the chain cannot be restored completely).
     * @param list<array{id:string,name:string,type:string,t:int,size:?int,base?:?int,seq?:int}> $files
     * @return list<array>
     */
    public static function chain(array $files, array $file): array
    {
        $base = $file['base'] ?? null;
        if ($base === null) {
            return [$file];
        }
        $full = null;
        $parts = [];
        foreach ($files as $f) {
            if ($f['type'] !== $file['type']) {
                continue;
            }
            if (($f['base'] ?? null) === null && $f['t'] === $base) {
                $full = $f;
            } elseif (($f['base'] ?? null) === $base && ($f['seq'] ?? 0) >= 1 && $f['seq'] <= $file['seq']) {
                $parts[$f['seq']] = $f;
            }
        }
        if ($full === null) {
            throw new UserError('The full backup this incremental backup depends on is no longer in the storage, so it cannot be restored.');
        }
        for ($i = 1; $i <= (int) $file['seq']; $i++) {
            if (!isset($parts[$i])) {
                throw new UserError("Part $i of this incremental backup chain is missing from the storage, so it cannot be restored completely.");
            }
        }
        ksort($parts);
        return array_merge([$full], array_values($parts));
    }

    /**
     * List the storage now, save the result, and forget uploads that are no longer there.
     * @return list<array{id:string,name:string,type:string,t:int,size:?int}>
     */
    public static function scan(string $user, string $destId, ?Destination $dest = null): array
    {
        $doc = Store::read($user);
        $rec = $doc['destinations'][$destId] ?? null;
        if (!is_array($rec)) {
            throw new UserError('Destination not found.');
        }
        $dest = $dest ?? Factory::build($user, $rec);
        try {
            $raw = $dest->listFiles();
        } catch (UserError $e) {
            self::save($user, $destId, null, $e->getMessage());
            throw $e;
        }
        $sizes = $dest instanceof Ftp ? $dest->listSizes() : [];
        $files = [];
        foreach ($raw as $f) {
            $p = self::parse($user, (string) $f['name']);
            if ($p === null) {
                continue;
            }
            $size = $f['size'] ?? ($sizes[$f['name']] ?? null);
            $files[] = ['id' => (string) $f['id'], 'name' => (string) $f['name'], 'type' => $p['type'], 't' => $p['t'], 'size' => is_int($size) ? $size : null, 'base' => $p['base'], 'seq' => $p['seq']];
        }
        usort($files, static fn ($a, $b) => $b['t'] <=> $a['t'] ?: strcmp($a['name'], $b['name']));
        $files = array_slice($files, 0, self::MAX);
        self::save($user, $destId, $files, '', array_column($raw, 'name'));
        return $files;
    }

    /** @param list<string> $present every name in the folder (to drop uploads deleted in the storage) */
    private static function save(string $user, string $destId, ?array $files, string $error, array $present = []): void
    {
        Store::update($user, static function (array &$doc) use ($destId, $files, $error, $present): void {
            if (!isset($doc['destinations'][$destId])) {
                return;
            }
            $old = $doc['catalog'][$destId] ?? [];
            $doc['catalog'][$destId] = [
                'scanned' => time(),
                'files' => $files ?? (is_array($old['files'] ?? null) ? $old['files'] : []),
                'error' => $error,
            ];
            if ($files === null) {
                return;
            }
            // A backup deleted in the storage no longer counts towards a job's retention,
            // and its note and lock go with it.
            $have = array_flip($present);
            if (is_array($doc['marks'][$destId] ?? null)) {
                $doc['marks'][$destId] = array_filter($doc['marks'][$destId], static fn ($m, $name) => isset($have[$name]), ARRAY_FILTER_USE_BOTH);
            }
            foreach ($doc['jobs'] as $jid => $job) {
                if (!is_array($job['uploads'] ?? null)) {
                    continue;
                }
                $doc['jobs'][$jid]['uploads'] = array_values(array_filter($job['uploads'],
                    static fn ($u) => !is_array($u) || ($u['dest'] ?? '') !== $destId || isset($have[$u['name'] ?? ''])));
            }
        });
    }

    /** @return array{id:string,name:string,type:string,t:int,size:?int}|null */
    public static function find(string $user, string $destId, string $fileId): ?array
    {
        foreach (self::scan($user, $destId) as $f) {
            if ($f['id'] === $fileId) {
                return $f;
            }
        }
        return null;
    }
}

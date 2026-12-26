<?php
declare(strict_types=1);

namespace Gryphon\Backup;

use Gryphon\Backup\Dest\Destination;

/**
 * Upload and download speed between this server and one storage: a file of random bytes is uploaded,
 * downloaded again and deleted, and both transfers are timed. Runs as root in the root-only staging
 * folder; the remote file has a name no backup can have, so retention and the Restore list never see it.
 */
final class SpeedTest
{
    /** At most one test per storage in this many seconds. */
    public const INTERVAL = 600;
    private const NAME_RE = '/^gryphon-speedtest-[0-9a-f]{8}\.bin$/D';

    /** @return array{up:float,down:float,bytes:int} speeds in Mbit/s */
    public static function run(string $user, Destination $dest): array
    {
        $bytes = max(1048576, min(64 * 1048576, Config::int('speedtest_bytes')));
        $staging = Config::stagingDir();
        Fs::ensureDir($staging);
        $work = $staging . '/' . $user . '-speed-' . bin2hex(random_bytes(4));
        Fs::ensureDir($work);
        $name = 'gryphon-speedtest-' . bin2hex(random_bytes(4)) . '.bin';
        $uploaded = false;
        try {
            // Random bytes, so no storage or network can compress them.
            $local = $work . '/upload.bin';
            $fh = fopen($local, 'wb');
            if ($fh === false) {
                throw new \RuntimeException('Cannot write the speed test file.');
            }
            for ($left = $bytes; $left > 0; $left -= 1048576) {
                fwrite($fh, random_bytes(min(1048576, $left)));
            }
            fclose($fh);

            $t = microtime(true);
            $uploaded = true;
            $dest->upload($local, $name);
            $up = microtime(true) - $t;

            $id = null;
            foreach ($dest->listFiles() as $f) {
                if ($f['name'] === $name) {
                    $id = (string) $f['id'];
                } elseif (preg_match(self::NAME_RE, (string) $f['name'])) {
                    // Left behind by an interrupted test.
                    self::quietDelete($dest, (string) $f['id']);
                }
            }
            if ($id === null) {
                throw new UserError('The test file was uploaded but the storage does not list it. Please try again.');
            }
            $t = microtime(true);
            $dest->download($id, $work . '/download.bin');
            $down = microtime(true) - $t;
            if (@filesize($work . '/download.bin') !== $bytes) {
                throw new UserError('The test file came back with a different size. Please try again.');
            }
            self::quietDelete($dest, $id);
            $uploaded = false;
            return ['up' => self::mbps($bytes, $up), 'down' => self::mbps($bytes, $down), 'bytes' => $bytes];
        } finally {
            if ($uploaded) {
                try {
                    foreach ($dest->listFiles() as $f) {
                        if ($f['name'] === $name) {
                            self::quietDelete($dest, (string) $f['id']);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warn("speed test cleanup $user: " . $e->getMessage());
                }
            }
            Fs::rmTree($work);
        }
    }

    private static function mbps(int $bytes, float $seconds): float
    {
        return round($bytes * 8 / max($seconds, 0.001) / 1000000, 2);
    }

    private static function quietDelete(Destination $dest, string $id): void
    {
        try {
            $dest->delete($id);
        } catch (\Throwable $e) {
            Log::warn('speed test: could not delete the test file: ' . $e->getMessage());
        }
    }
}

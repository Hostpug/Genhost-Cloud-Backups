<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/** File helpers that never follow a symlink and never leave a half-written file behind. */
final class Fs
{
    public static function ensureDir(string $dir, int $mode = 0700): void
    {
        if (is_link($dir)) {
            throw new \RuntimeException("Refusing to use $dir: it is a symlink.");
        }
        if (!is_dir($dir)) {
            if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create $dir.");
            }
        }
        @chmod($dir, $mode);
    }

    public static function read(string $file): ?string
    {
        if (is_link($file)) {
            throw new \RuntimeException("Refusing to read $file: it is a symlink.");
        }
        if (!is_file($file)) {
            return null;
        }
        $data = file_get_contents($file);
        if ($data === false) {
            throw new \RuntimeException("Could not read $file.");
        }
        return $data;
    }

    public static function writeAtomic(string $file, string $data, int $mode = 0600): void
    {
        $dir = dirname($file);
        self::ensureDir($dir);
        if (is_link($file)) {
            throw new \RuntimeException("Refusing to write $file: it is a symlink.");
        }
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $fh = fopen($tmp, 'xb');
        try {
            @chmod($tmp, $mode);
            $len = strlen($data);
            for ($done = 0; $done < $len;) {
                $n = fwrite($fh, substr($data, $done, 1048576));
                if ($n === false || $n === 0) {
                    throw new \RuntimeException("Could not write $tmp.");
                }
                $done += $n;
            }
            fflush($fh);
        } finally {
            fclose($fh);
        }
        try {
            rename($tmp, $file);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    /** Delete a tree. Symlinks are removed, never followed. */
    public static function rmTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::rmTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    /** Open (creating if needed) a lock file and return the handle. */
    public static function lockHandle(string $name)
    {
        self::ensureDir(Paths::locks());
        $file = Paths::locks() . '/' . $name . '.lock';
        if (is_link($file)) {
            throw new \RuntimeException("Refusing to use lock $file: it is a symlink.");
        }
        return fopen($file, 'cb');
    }
}

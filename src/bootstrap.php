<?php
// Gryphon Backup: shared bootstrap for the root engine.
declare(strict_types=1);

namespace Gryphon\Backup;

const VERSION = '1.8.13';
const FEATURE = 'gryphon_backup';

// @bundle-skip-start (the single-file release already holds every class)
require_once __DIR__ . '/Errors.php';

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
// @bundle-skip-end

// Every warning becomes an exception, so a failed fopen/rename can never be ignored by accident.
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new \ErrorException($msg, 0, $no, $file, $line);
});

umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('memory_limit', '512M');

// Use the server's own time zone, so schedules match what the customer sees.
(static function (): void {
    if ((string) ini_get('date.timezone') !== '') {
        return;
    }
    $tz = (string) getenv('TZ');
    if ($tz === '' && is_file('/etc/timezone')) {
        $tz = trim((string) @file_get_contents('/etc/timezone'));
    }
    if ($tz === '' && is_link('/etc/localtime')) {
        $target = (string) @readlink('/etc/localtime');
        if (preg_match('#zoneinfo/(.+)$#D', $target, $m)) {
            $tz = $m[1];
        }
    }
    try {
        new \DateTimeZone($tz === '' ? 'UTC' : $tz);
    } catch (\Throwable $e) {
        $tz = 'UTC';
    }
    date_default_timezone_set($tz === '' ? 'UTC' : $tz);
})();

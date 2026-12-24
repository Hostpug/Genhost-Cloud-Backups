<?php
declare(strict_types=1);

namespace GenHost\CloudBackup;

/** Where everything lives. The GCB_* overrides are for the test suite. */
final class Paths
{
    private static function env(string $name, string $default): string
    {
        $v = getenv($name);
        return ($v === false || $v === '') ? $default : rtrim(str_replace('\\', '/', $v), '/');
    }

    /** Root-only state: per-user settings (secrets encrypted), pending sign-ins, locks. */
    public static function data(): string
    {
        return self::env('GCB_DATA_DIR', '/var/cpanel/genhost-cloudbackup');
    }

    /** Root-only configuration and the encryption key, kept apart from the data. */
    public static function etc(): string
    {
        return self::env('GCB_ETC_DIR', '/etc/genhost-cloudbackup');
    }

    /** Prefix for system files such as /var/cpanel/users (tests point it at a fake tree). */
    public static function sysroot(): string
    {
        return self::env('GCB_SYSROOT', '');
    }

    public static function log(): string
    {
        return self::env('GCB_LOG', '/var/log/genhost-cloudbackup.log');
    }

    public static function users(): string
    {
        return self::data() . '/users';
    }

    public static function oauth(): string
    {
        return self::data() . '/oauth';
    }

    public static function locks(): string
    {
        return self::data() . '/locks';
    }

    public static function tmp(): string
    {
        return self::data() . '/tmp';
    }

    public static function keyFile(): string
    {
        return self::etc() . '/master.key';
    }

    public static function configFile(): string
    {
        return self::etc() . '/config.json';
    }
}

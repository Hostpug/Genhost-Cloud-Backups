<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * Everything that touches the operating system or cPanel.
 * Commands always run from an argv array (never through a shell), with a clean environment.
 */
final class Sys
{
    /** @var array<string,bool> */
    private static array $featureCache = [];

    public static function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    public static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    private static function which(array $paths): string
    {
        foreach ($paths as $p) {
            if (@is_executable($p)) {
                return $p;
            }
        }
        return $paths[0];
    }

    /** @return list<string> */
    public static function cmd(string $name): array
    {
        if (Net::testMode()) {
            $o = getenv('GCB_CMD_' . strtoupper($name));
            if (is_string($o) && $o !== '') {
                $a = json_decode($o, true);
                if (is_array($a)) {
                    return $a;
                }
            }
        }
        switch ($name) {
            case 'whmapi1':
                return ['/usr/local/cpanel/bin/whmapi1'];
            case 'uapi':
                return ['/usr/local/cpanel/bin/uapi'];
            case 'pkgacct':
                return ['/usr/local/cpanel/scripts/pkgacct'];
            case 'mysql':
                return [self::which(['/usr/bin/mysql', '/usr/bin/mariadb', '/usr/local/bin/mysql'])];
            case 'mkdir':
                return [self::which(['/bin/mkdir', '/usr/bin/mkdir'])];
            case 'mktemp':
                return [self::which(['/bin/mktemp', '/usr/bin/mktemp'])];
            case 'dd':
                return [self::which(['/bin/dd', '/usr/bin/dd'])];
            case 'rm':
                return [self::which(['/bin/rm', '/usr/bin/rm'])];
            case 'mysqldump':
                return [self::which(['/usr/bin/mysqldump', '/usr/bin/mariadb-dump', '/usr/local/bin/mysqldump'])];
            case 'tar':
                return [self::which(['/bin/tar', '/usr/bin/tar'])];
            case 'gzip':
                return [self::which(['/bin/gzip', '/usr/bin/gzip'])];
            case 'du':
                return [self::which(['/usr/bin/du', '/bin/du'])];
            case 'find':
                return [self::which(['/usr/bin/find', '/bin/find'])];
            case 'runuser':
                return [self::which(['/sbin/runuser', '/usr/sbin/runuser', '/usr/bin/runuser'])];
            case 'keyscan':
                return [self::which(['/usr/bin/ssh-keyscan', '/bin/ssh-keyscan'])];
            case 'keygen':
                return [self::which(['/usr/bin/ssh-keygen', '/bin/ssh-keygen'])];
            case 'sendmail':
                return [self::which(['/usr/sbin/sendmail', '/usr/lib/sendmail']), '-t', '-i'];
            case 'sh':
                return ['/bin/sh'];
            case 'cagefs_enter':
                return [self::which(['/usr/sbin/cagefs_enter_user', '/sbin/cagefs_enter_user'])];
            case 'cagefsctl':
                return [self::which(['/usr/sbin/cagefsctl', '/sbin/cagefsctl'])];
            case 'setsid':
                return [self::which(['/usr/bin/setsid', '/bin/setsid']), '-f'];
        }
        throw new \LogicException("Unknown command $name");
    }

    /** nice/ionice prefix, so backups never starve the websites on the server. */
    public static function lowPriority(): array
    {
        if (Net::testMode()) {
            return [];
        }
        $p = ['/usr/bin/nice', '-n', '19'];
        if (@is_executable('/usr/bin/ionice')) {
            // Best-effort class at the lowest level: still yields to websites, but unlike the
            // "idle" class (-c 3) it cannot be stalled for hours on a disk that is never idle.
            $p = array_merge($p, ['/usr/bin/ionice', '-c', '2', '-n', '7']);
        }
        return $p;
    }

    public static function devNull(): string
    {
        return self::isWindows() ? 'NUL' : '/dev/null';
    }

    /**
     * @param list<string> $argv
     * @return array{code:int,out:string,err:string}
     */
    public static function run(array $argv, ?string $stdin = null, ?string $stdoutFile = null, int $timeout = 0, array $env = [], ?string $stdinFile = null, bool $append = false): array
    {
        $desc = [
            0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ($stdin === null ? ['file', self::devNull(), 'r'] : ['pipe', 'r']),
            1 => $stdoutFile !== null ? ['file', $stdoutFile, $append ? 'a' : 'w'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $envAll = self::isWindows() ? null : $env + [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LANG' => 'C',
            'LC_ALL' => 'C',
        ];
        $proc = proc_open($argv, $desc, $pipes, null, $envAll);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Could not start ' . $argv[0]);
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
        }
        $out = '';
        $err = '';
        $readers = [];
        if ($stdoutFile === null) {
            $readers[1] = $pipes[1];
        }
        $readers[2] = $pipes[2];

        if (self::isWindows()) {
            // stream_select does not work on pipes under Windows (only the test suite runs there).
            if (isset($readers[1])) {
                $out = (string) stream_get_contents($readers[1]);
                fclose($readers[1]);
            }
            $err = (string) stream_get_contents($readers[2]);
            fclose($readers[2]);
            return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
        }

        foreach ($readers as $r) {
            stream_set_blocking($r, false);
        }
        $start = time();
        while ($readers) {
            $read = array_values($readers);
            $w = null;
            $e = null;
            $n = @stream_select($read, $w, $e, 1);
            if ($n === false) {
                break;
            }
            foreach ($read as $r) {
                $k = array_search($r, $readers, true);
                $chunk = fread($r, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($r)) {
                        fclose($r);
                        unset($readers[$k]);
                    }
                    continue;
                }
                if ($k === 1) {
                    if (strlen($out) < 32 * 1048576) {
                        $out .= $chunk;
                    }
                } elseif (strlen($err) < 65536) {
                    $err .= $chunk;
                }
            }
            if ($timeout > 0 && time() - $start > $timeout) {
                proc_terminate($proc, 9);
                foreach ($readers as $r) {
                    fclose($r);
                }
                proc_close($proc);
                throw new UserError('A system task took too long and was stopped.');
            }
        }
        return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
    }

    /** @var array<string,bool> */
    private static array $cageCache = [];

    /**
     * Is this account inside CloudLinux CageFS? Then commands that write for the customer run
     * inside its cage (cagefs_enter_user), where other accounts' folders do not exist at all.
     */
    public static function caged(string $user): bool
    {
        if (isset(self::$cageCache[$user])) {
            return self::$cageCache[$user];
        }
        $mode = Config::str('cagefs');
        $on = false;
        if ($mode !== 'off') {
            $tool = self::cmd('cagefsctl');
            $enter = self::cmd('cagefs_enter');
            $present = Net::testMode() ? getenv('GCB_CMD_CAGEFSCTL') !== false : (@is_executable($tool[0]) && @is_executable($enter[0]));
            if ($present) {
                $r = self::run(array_merge($tool, ['--user-status', $user]), null, null, 60);
                $on = trim($r['out']) === 'Enabled';
            }
        }
        return self::$cageCache[$user] = $on;
    }

    /**
     * Run a command AS the cPanel user (never as root): whatever it reads or writes is limited
     * to what that account may touch. Used for everything that handles restored data.
     * With CageFS (and $jail), it also runs inside the account's cage. cagefs_enter_user passes
     * the command and its arguments as they are (no shell), stdin/stdout and the exit code too.
     * @param list<string> $argv
     * @return array{code:int,out:string,err:string}
     */
    public static function asUser(string $user, array $argv, ?string $stdin = null, ?string $stdinFile = null, ?string $stdoutFile = null, bool $append = false, bool $jail = true): array
    {
        if (!self::userExists($user)) {
            throw new UserError('Unknown account.');
        }
        $as = $jail && self::caged($user)
            ? array_merge(self::cmd('cagefs_enter'), [$user])
            : array_merge(self::cmd('runuser'), ['-u', $user, '--']);
        return self::run(array_merge(Sys::lowPriority(), $as, $argv), $stdin, $stdoutFile, 0, ['HOME' => self::homedir($user)], $stdinFile, $append);
    }

    /**
     * Like asUser, but the command runs INSIDE $dir, and only if $dir really is that folder: the
     * customer could have replaced a folder in their home with a symlink to somewhere else.
     * "cd -P" then "pwd -P" gives the real place the shell is in; if that is not exactly $dir
     * (a real path, no symlinks) nothing runs. Once inside, swapping names cannot move the
     * command elsewhere. Commands must then use paths relative to the current folder.
     * @param list<string> $argv
     * @return array{code:int,out:string,err:string}
     */
    public static function asUserIn(string $user, string $dir, array $argv, ?string $stdin = null, ?string $stdinFile = null, ?string $stdoutFile = null): array
    {
        // $1 = the folder, the rest = the command. Nothing is put into the script text itself.
        $script = Net::testMode()
            ? 'cd -- "$1" || exit 97; shift; exec "$@"'
            : 'cd -P -- "$1" 2>/dev/null || exit 97; [ "$(pwd -P)" = "$1" ] || exit 98; shift; exec "$@"';
        $r = self::asUser($user, array_merge(self::cmd('sh'), ['-c', $script, 'gcb-in', $dir], $argv), $stdin, $stdinFile, $stdoutFile);
        if ($r['code'] === 97 || $r['code'] === 98) {
            Log::warn("refused to work in $dir for $user: " . ($r['code'] === 98 ? 'it is not a real folder (symlink)' : 'cannot enter it'));
            throw new UserError('The folder ' . basename($dir) . ' in your home folder is not a normal folder (for example a link to another place), so nothing was written there. Remove or rename it and try again.');
        }
        return $r;
    }

    /** The home folder's real path (symlinks in the path resolved by root; customers cannot change it). */
    public static function realHome(string $user): string
    {
        $home = self::homedir($user);
        if (Net::testMode()) {
            return $home;
        }
        $real = realpath($home);
        if ($real === false || !is_dir($real) || !preg_match('#^/[A-Za-z0-9._/-]+$#D', $real)) {
            throw new UserError('Could not find the home directory of this account.');
        }
        return $real;
    }

    /**
     * Call cPanel's UAPI as the account (cPanel itself checks ownership and naming rules).
     * Never pass secrets here: arguments are visible in the process list.
     */
    public static function uapi(string $user, string $module, string $function, array $args = []): array
    {
        $argv = array_merge(self::cmd('uapi'), ['--output=json', '--user=' . $user, $module, $function]);
        foreach ($args as $k => $v) {
            $argv[] = $k . '=' . $v;
        }
        $r = self::run($argv, null, null, 300);
        $j = json_decode($r['out'], true);
        if (!is_array($j) || empty($j['result']['status'])) {
            $err = is_array($j) ? implode(' ', array_map('strval', (array) ($j['result']['errors'] ?? []))) : '';
            throw new UserError("cPanel could not do $module::$function" . ($err !== '' ? ': ' . substr($err, 0, 300) : '.'));
        }
        return is_array($j['result']['data'] ?? null) ? $j['result']['data'] : [];
    }

    /** Start a detached background process (its own session, no terminal, output discarded). */
    public static function spawn(array $argv): void
    {
        if (getenv('GCB_NO_SPAWN') === '1') {
            return;
        }
        $null = self::devNull();
        $proc = proc_open(array_merge(self::cmd('setsid'), $argv), [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME' => '/root',
            'LANG' => 'C',
        ]);
        if (is_resource($proc)) {
            proc_close($proc);
        }
    }

    public static function whmapi(string $function, array $args): array
    {
        $argv = array_merge(self::cmd('whmapi1'), ['--output=json', $function]);
        foreach ($args as $k => $v) {
            $argv[] = $k . '=' . $v;
        }
        $r = self::run($argv, null, null, 120);
        $j = json_decode($r['out'], true);
        if (!is_array($j) || empty($j['metadata']['result'])) {
            throw new \RuntimeException("whmapi1 $function failed: " . substr(trim(($j['metadata']['reason'] ?? '') . ' ' . $r['err']), 0, 300));
        }
        return is_array($j['data'] ?? null) ? $j['data'] : [];
    }

    public static function userExists(string $user): bool
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $user) || in_array($user, ['root', 'nobody', 'cpanel', 'system'], true)) {
            return false;
        }
        $f = Paths::sysroot() . '/var/cpanel/users/' . $user;
        return is_file($f) && !is_link($f);
    }

    /**
     * What makes this account THIS account: cPanel's creation time (STARTDATE), which a new
     * account with a re-used username does not share. '' when the account does not exist.
     */
    public static function accountStamp(string $user): string
    {
        if (!self::userExists($user)) {
            return '';
        }
        $raw = Fs::read(Paths::sysroot() . '/var/cpanel/users/' . $user);
        if ($raw !== null && preg_match('/^STARTDATE=(\d{1,12})\s*$/mD', $raw, $m)) {
            return 's' . $m[1];
        }
        if (function_exists('posix_getpwnam') && Paths::sysroot() === '') {
            $pw = posix_getpwnam($user);
            if (is_array($pw)) {
                return 'u' . $pw['uid'];
            }
        }
        return '';
    }

    public static function suspended(string $user): bool
    {
        return file_exists(Paths::sysroot() . '/var/cpanel/suspended/' . $user);
    }

    public static function hasFeature(string $user): bool
    {
        if (isset(self::$featureCache[$user])) {
            return self::$featureCache[$user];
        }
        $d = self::whmapi('verify_user_has_feature', ['user' => $user, 'feature' => FEATURE]);
        return self::$featureCache[$user] = !empty($d['has_feature']);
    }

    public static function contactEmail(string $user): ?string
    {
        $raw = Fs::read(Paths::sysroot() . '/var/cpanel/users/' . $user);
        if ($raw === null || !preg_match('/^CONTACTEMAIL=(.+)$/mD', $raw, $m)) {
            return null;
        }
        $email = trim($m[1]);
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public static function homedir(string $user): string
    {
        $home = null;
        if (function_exists('posix_getpwnam') && Paths::sysroot() === '') {
            $pw = posix_getpwnam($user);
            $home = is_array($pw) ? (string) $pw['dir'] : null;
        } else {
            foreach (explode("\n", (string) Fs::read(Paths::sysroot() . '/etc/passwd')) as $line) {
                $f = explode(':', $line);
                if (count($f) >= 7 && $f[0] === $user) {
                    $home = $f[5];
                }
            }
        }
        if ($home === null || !preg_match('#^/[A-Za-z0-9._/-]+$#D', $home) || strpos($home, '..') !== false || $home === '/') {
            throw new UserError('Could not find the home directory of this account.');
        }
        return $home;
    }

    public static function diskUsedBytes(string $user): int
    {
        try {
            $d = self::whmapi('accountsummary', ['user' => $user]);
            $used = (string) ($d['acct'][0]['diskused'] ?? '');
        } catch (\Throwable $e) {
            return 0;
        }
        if (!preg_match('/^([\d.]+)\s*([KMGT]?)/i', $used, $m)) {
            return 0;
        }
        $mult = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, 'T' => 1099511627776][strtoupper($m[2])];
        return (int) ((float) $m[1] * $mult);
    }

    /** @return list<string> the account's MySQL databases, as cPanel itself lists them */
    public static function databases(string $user): array
    {
        $r = self::run(array_merge(self::cmd('uapi'), ['--output=json', '--user=' . $user, 'Mysql', 'list_databases']), null, null, 120);
        $j = json_decode($r['out'], true);
        if (!is_array($j) || empty($j['result']['status'])) {
            throw new UserError('Could not get the list of databases from cPanel.');
        }
        $out = [];
        foreach ((array) ($j['result']['data'] ?? []) as $row) {
            $db = is_array($row) ? ($row['database'] ?? null) : null;
            if (is_string($db) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $db)) {
                $out[] = $db;
            }
        }
        return $out;
    }

    public static function serverHostname(): string
    {
        $h = strtolower((string) gethostname());
        return preg_match('/^[a-z0-9.-]{1,253}$/D', $h) ? $h : 'localhost';
    }
}

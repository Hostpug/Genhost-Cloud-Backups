<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * What home-folder archives leave out (full and home-folder backups).
 *
 * Pattern rules, for the admin list and the customer's own list alike:
 * - starting with "/": a path from the home folder, e.g. /softaculous_backups or /tmp/*
 * - otherwise: matches at any depth, e.g. error_log, *.log, wp-content/updraft
 * - * and ? are wildcards (and * also crosses folders); a trailing / is ignored.
 *
 * Everything here becomes argv entries for GNU tar running AS THE CUSTOMER: no shell, so a
 * pattern can at most make the customer's own backup smaller.
 */
final class Exclude
{
    public const DEFAULTS = [
        // caches, trash and temporary files
        '/.trash', '/tmp/*', '/.cpanel/caches', '/.cache', '/.npm', '/.composer/cache', '/.wp-cli/cache',
        '/.cagefs/tmp', '/lscache', 'wp-content/cache',
        // logs
        'error_log', 'wp-content/debug.log',
        // backups of backups: cPanel, Softaculous, this plugin's own restores
        '/backup-*.tar.gz', '/backup-*.tar', '/cpmove-*.tar.gz', '/softaculous_backups', '/gryphon-backup-restores',
        // WordPress backup plugins
        'wp-content/updraft', 'wp-content/ai1wm-backups', 'wp-content/backups-dup-lite', 'wp-content/backups-dup-pro',
        'wp-snapshots', 'wp-content/backup-db', 'wp-content/backupwordpress-*-backups', 'wp-content/wpvividbackups',
        'wp-content/uploads/backupbuddy_backups', 'wp-content/uploads/backwpup-*-backups', 'wp-content/uploads/backup-guard',
        'wp-content/uploads/wp-clone', 'wp-content/managewp/backups', 'wp-content/uploads/ithemes-security/backups',
        // Joomla (Akeeba Backup)
        'administrator/components/com_akeeba/backup',
        // log files of common frameworks and CMSs (the folders stay, only the logs are left out)
        'php_errorlog', 'php_error.log',
        'storage/logs/*.log',            // Laravel
        'logs/*.log', 'tmp/logs/*.log',  // CakePHP (3+ and 2), PrestaShop and others
        'var/log/*.log', 'var/report',   // Symfony, Magento (logs and error reports)
        'writable/logs/*.log', 'application/logs/log-*.php', // CodeIgniter 4 and 3
        'runtime/logs',                  // Yii
        'administrator/logs/*.php',      // Joomla
        'system/storage/logs/*.log',     // OpenCart
        // video files
        '*.mp4', '*.m4v', '*.mkv', '*.avi', '*.mov', '*.wmv', '*.flv', '*.webm', '*.mpg', '*.mpeg', '*.3gp', '*.vob', '*.ogv', '*.m2ts', '*.mts',
        // music and other audio files
        '*.mp3', '*.wav', '*.flac', '*.aac', '*.m4a', '*.ogg', '*.oga', '*.wma', '*.aif', '*.aiff', '*.opus', '*.amr', '*.mka',
    ];
    /** Archive types skipped when larger than archive_skip_bytes (at any place). */
    public const ARCHIVE_TYPES = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'zst', 'wpress', 'jpa', 'daf', 'sql'];
    public const CUSTOMER_MAX = 50;
    public const PATTERN_MAX = 150;
    /** Mailbox contents (Maildir and mdbox); folders, settings and filters stay in the backup. */
    private const MAIL_CONTENT = ['./mail/cur/*', './mail/new/*', './mail/tmp/*', './mail/storage/*',
        './mail/*/cur/*', './mail/*/new/*', './mail/*/tmp/*', './mail/*/storage/*'];
    private const ARCHIVE_LIST_MAX = 5000;

    /** Normalise one pattern, or throw UserError saying what is wrong with it. */
    public static function validate(mixed $p): string
    {
        if (!is_string($p)) {
            throw new UserError('Invalid exclusion.');
        }
        $p = trim($p);
        if (strncmp($p, './', 2) === 0) {
            $p = substr($p, 1);
        }
        $p = rtrim($p, '/');
        if ($p === '') {
            throw new UserError('An exclusion is empty.');
        }
        if (strlen($p) > self::PATTERN_MAX) {
            throw new UserError('Exclusions can be at most ' . self::PATTERN_MAX . ' characters long.');
        }
        if (!preg_match('#^[A-Za-z0-9._ /*?@+=,~-]+$#D', $p)) {
            throw new UserError("\"$p\": exclusions may use letters, numbers, spaces, / * ? and . _ - @ + = , ~ only.");
        }
        foreach (explode('/', ltrim($p, '/')) as $part) {
            if ($part === '..' || $part === '.' || ($part === '' && $p !== '/')) {
                throw new UserError("\"$p\": use a plain path such as /public_html/old or *.log.");
            }
        }
        if (trim($p, '/*?') === '') {
            throw new UserError("\"$p\" would leave out the whole home folder.");
        }
        return $p;
    }

    /** @return list<string> the admin's list: config "exclude" (defaults) plus "exclude_add" */
    public static function adminPatterns(): array
    {
        $out = [];
        foreach (['exclude', 'exclude_add'] as $key) {
            foreach ((array) (Config::all()[$key] ?? []) as $p) {
                try {
                    $out[] = self::validate($p);
                } catch (UserError $e) {
                    Log::warn("config $key: ignored " . $e->getMessage());
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public static function customerPatterns(array $doc): array
    {
        $out = [];
        foreach ((array) ($doc['excludes'] ?? []) as $p) {
            try {
                $out[] = self::validate($p);
            } catch (UserError $e) {
                // stored lists were validated when saved; skip anything unexpected
            }
        }
        return $out;
    }

    /**
     * @return list<string> tar arguments for a list of patterns. With $anyCase (the host's list) the rules
     * also match other letter cases (*.mp4 leaves out Intro.MP4); tar applies this only to these rules.
     */
    public static function tarArgs(array $patterns, bool $anyCase = false): array
    {
        if ($anyCase && $patterns) {
            return array_merge(['--ignore-case'], self::tarArgs($patterns), ['--no-ignore-case']);
        }
        $anchored = $loose = [];
        foreach ($patterns as $p) {
            if ($p[0] === '/') {
                $anchored[] = '--exclude=.' . $p;
            } else {
                $loose[] = '--exclude=' . $p;
            }
        }
        return array_merge($anchored ? array_merge(['--anchored'], $anchored) : [], $loose ? array_merge(['--no-anchored'], $loose) : []);
    }

    /** @return list<string> */
    public static function mailArgs(): array
    {
        return array_merge(['--anchored'], array_map(static fn ($p) => '--exclude=' . $p, self::MAIL_CONTENT));
    }

    /** Bytes used by ~/mail, measured as the customer (0 when there is none). */
    public static function mailBytes(string $user): int
    {
        $dir = Sys::homedir($user) . '/mail';
        $r = Sys::asUser($user, array_merge(Sys::cmd('du'), ['-s', '-B1', '-x', $dir]));
        return preg_match('/^(\d+)\s/', $r['out'], $m) ? (int) $m[1] : 0;
    }

    /**
     * Archive files over $min bytes anywhere in the home folder, found AS THE CUSTOMER.
     * Their names are passed to tar literally (no wildcards), anchored at the home folder.
     * @return array{0:list<string>,1:int} tar arguments, how many files
     */
    public static function bigArchives(string $user, int $min): array
    {
        if ($min <= 0) {
            return [[], 0];
        }
        $home = Sys::homedir($user);
        $names = [];
        foreach (self::ARCHIVE_TYPES as $ext) {
            if ($names) {
                $names[] = '-o';
            }
            $names[] = '-iname';
            $names[] = '*.' . $ext;
        }
        $argv = array_merge(Sys::cmd('find'), [$home, '-xdev', '-path', $home . '/mail', '-prune', '-o', '-type', 'f', '-size', '+' . intdiv($min, 1024) . 'k', '('], $names, [')', '-printf', '%P\n']);
        $r = Sys::asUser($user, $argv);
        $args = [];
        $bytes = 0;
        foreach (explode("\n", $r['out']) as $rel) {
            // Stay far below the kernel's argument size limit (the rest are simply kept in the backup).
            if ($rel === '' || count($args) >= self::ARCHIVE_LIST_MAX || $bytes + strlen($rel) > 512 * 1024) {
                continue;
            }
            $bytes += strlen($rel) + 16;
            $args[] = '--exclude=./' . $rel;
        }
        $n = count($args);
        return [$n ? array_merge(['--anchored', '--no-wildcards'], $args, ['--wildcards']) : [], $n];
    }

    /**
     * Everything tar needs to leave out for this account, plus what the customer is told.
     * @return array{args:list<string>,notes:list<string>,mail_bytes:int,mail_skipped:bool}
     */
    public static function forAccount(string $user, array $doc): array
    {
        $notes = [];
        [$args, $big] = self::bigArchives($user, Config::int('archive_skip_bytes'));
        if ($big > 0) {
            $notes[] = "$big archive file" . ($big === 1 ? '' : 's') . ' larger than ' . Runner::human(Config::int('archive_skip_bytes')) . ' (.zip, .tar.gz, .sql and similar) left out';
        }
        $args = array_merge($args, self::tarArgs(self::adminPatterns(), true), self::tarArgs(self::customerPatterns($doc)));
        $limit = Config::int('mail_skip_bytes');
        $mail = self::mailBytes($user);
        $skip = $limit > 0 && $mail > $limit;
        if ($skip) {
            $args = array_merge($args, self::mailArgs());
            $notes[] = 'e-mail messages were NOT backed up: the mailboxes use ' . Runner::human($mail) . ', more than the ' . Runner::human($limit)
                . ' allowed for backups (e-mail accounts, folders, forwarders and filters are still included)';
        }
        return ['args' => $args, 'notes' => $notes, 'mail_bytes' => $mail, 'mail_skipped' => $skip];
    }
}

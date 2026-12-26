<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/**
 * Imports an SQL dump from a backup WITHOUT the mysql command-line client.
 *
 * A dump comes from storage the customer controls, so it is untrusted. The mysql client would
 * also run its own commands found in the file (\! or "system" start programs, "source" and "tee"
 * read and write files), so it is never used for this. Instead the dump is split into statements
 * here and each one is sent to the MySQL server as plain SQL, logged in as a temporary MySQL user
 * that only has rights on this account's databases. The server enforces those rights; nothing in
 * the file can reach the operating system. LOAD DATA LOCAL is switched off on the connection.
 */
final class SqlImport
{
    /** Largest single statement accepted (mysqldump writes about 1 MB per INSERT). */
    public const MAX_STATEMENT = 134217728;

    /**
     * Split a dump into statements, the way the mysql client does: quotes, comments and the
     * DELIMITER command (used by mysqldump around triggers and routines) are respected.
     * @param resource $fh
     * @param callable(string):void $emit called with each statement, without its delimiter
     */
    public static function split($fh, callable $emit, int $max = self::MAX_STATEMENT): void
    {
        $delim = ';';
        $buf = '';
        $code = false;      // the statement has something besides comments and spaces
        $state = 0;         // 0 normal, 1 'quote', 2 "quote", 3 `quote`, 4 /* comment */
        while (($line = fgets($fh, 4194304)) !== false) {
            if ($state === 0 && !$code && preg_match('/^\s*delimiter\s+(\S+)/i', $line, $m)) {
                $delim = $m[1];
                $buf = '';
                continue;
            }
            $len = strlen($line);
            $i = 0;
            while ($i < $len) {
                if ($state === 0) {
                    $stop = strcspn($line, "'\"`-#/" . $delim[0] . " \t\r\n", $i);
                    if ($stop > 0) {
                        $buf .= substr($line, $i, $stop);
                        $code = true;
                        $i += $stop;
                        continue;
                    }
                    $c = $line[$i];
                    if ($delim !== '' && substr_compare($line, $delim, $i, strlen($delim)) === 0) {
                        if (strlen($buf) > $max) {
                            throw new UserError('a single statement in the dump is larger than ' . Runner::human($max));
                        }
                        if ($code) {
                            $emit(trim($buf));
                        }
                        $buf = '';
                        $code = false;
                        $i += strlen($delim);
                        continue;
                    }
                    if ($c === "'" || $c === '"' || $c === '`') {
                        $state = $c === "'" ? 1 : ($c === '"' ? 2 : 3);
                        $buf .= $c;
                        $code = true;
                        $i++;
                    } elseif ($c === '#' || ($c === '-' && substr($line, $i, 2) === '--' && ($i + 2 >= $len || ctype_space($line[$i + 2])))) {
                        // Comment to the end of the line: not sent.
                        $buf .= "\n";
                        $i = $len;
                    } elseif ($c === '/' && substr($line, $i, 2) === '/*') {
                        if (substr($line, $i, 3) === '/*!' || substr($line, $i, 3) === '/*M') {
                            // Version comment: MySQL runs what is inside, so it is SQL.
                            $code = true;
                        }
                        $state = 4;
                        $buf .= '/*';
                        $i += 2;
                    } else {
                        if (!ctype_space($c)) {
                            $code = true;
                        }
                        $buf .= $c;
                        $i++;
                    }
                } elseif ($state === 4) {
                    $end = strpos($line, '*/', $i);
                    if ($end === false) {
                        $buf .= substr($line, $i);
                        $i = $len;
                    } else {
                        $buf .= substr($line, $i, $end + 2 - $i);
                        $i = $end + 2;
                        $state = 0;
                    }
                } else {
                    $q = $state === 1 ? "'" : ($state === 2 ? '"' : '`');
                    $stop = strcspn($line, $q . ($state === 3 ? '' : '\\'), $i);
                    $buf .= substr($line, $i, $stop);
                    $i += $stop;
                    if ($i >= $len) {
                        break;
                    }
                    if ($line[$i] === '\\') {
                        $buf .= substr($line, $i, 2);
                        $i += 2;
                    } else {
                        $buf .= $q;
                        $i++;
                        $state = 0;
                    }
                }
            }
            if (strlen($buf) > $max) {
                throw new UserError('a single statement in the dump is larger than ' . Runner::human($max));
            }
        }
        if ($code && trim($buf) !== '') {
            $emit(trim($buf));
        }
    }

    /**
     * Import $file into $db, logged in as the given (temporary, limited) MySQL user.
     * Stops at the first error, like the mysql client does.
     */
    public static function import(string $file, string $db, string $user, string $password): void
    {
        $fh = fopen($file, 'rb');
        try {
            if (Net::testMode() && is_string(getenv('GCB_FAKE_SQL')) && getenv('GCB_FAKE_SQL') !== '') {
                self::fakeImport($fh, $db, $user, (string) getenv('GCB_FAKE_SQL'));
                return;
            }
            if (!extension_loaded('mysqli')) {
                throw new UserError('database restore is not available on this server (the PHP mysqli extension is missing)');
            }
            mysqli_report(MYSQLI_REPORT_OFF);
            $m = mysqli_init();
            // The server may ask the client for a local file (LOAD DATA LOCAL): never allowed.
            $m->options(MYSQLI_OPT_LOCAL_INFILE, false);
            $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 20);
            if (!@$m->real_connect('localhost', $user, $password, $db, null, self::socket())) {
                throw new UserError('could not log in to MySQL: ' . Log::redact((string) mysqli_connect_error()));
            }
            try {
                $m->set_charset('utf8mb4');
                $n = 0;
                self::split($fh, static function (string $sql) use ($m, &$n): void {
                    $n++;
                    $res = @$m->query($sql);
                    if ($res === false) {
                        throw new UserError('MySQL reported an error at statement ' . $n . ': ' . substr(Log::redact($m->error), 0, 300));
                    }
                    if ($res instanceof \mysqli_result) {
                        $res->free();
                    }
                    while ($m->more_results() && $m->next_result()) {
                        // drain
                    }
                });
            } finally {
                $m->close();
            }
        } finally {
            fclose($fh);
        }
    }

    /** The MySQL server's socket (cPanel's PHP does not always know it). */
    private static function socket(): ?string
    {
        foreach (['/var/lib/mysql/mysql.sock', '/var/run/mysqld/mysqld.sock', '/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $s) {
            if (@file_exists($s)) {
                return $s;
            }
        }
        return null;
    }

    /** Test suite only (no MySQL there): write the statements that would be sent. */
    private static function fakeImport($fh, string $db, string $user, string $log): void
    {
        $out = "IMPORT $db as $user\n";
        self::split($fh, static function (string $sql) use (&$out): void {
            $out .= $sql . ";\n";
        });
        file_put_contents($log, $out, FILE_APPEND);
        if ($db === 'alice_broken') {
            throw new UserError('MySQL reported an error at statement 1: test');
        }
    }
}

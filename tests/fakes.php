<?php
// Fake system commands for the test suite: php tests/fakes.php <whmapi1|pkgacct|uapi|mysqldump|sendmail|runuser|mysql|mkdir|mktemp|dd|rm> ...
declare(strict_types=1);

$tool = $argv[1] ?? '';
$args = array_slice($argv, 2);

switch ($tool) {
    case 'whmapi1':
        $fn = $args[1] ?? '';
        $kv = [];
        foreach (array_slice($args, 2) as $a) {
            [$k, $v] = explode('=', $a, 2);
            $kv[$k] = $v;
        }
        if ($fn === 'verify_user_has_feature') {
            echo json_encode(['metadata' => ['result' => 1], 'data' => ['has_feature' => $kv['user'] === 'carol' ? 0 : 1]]);
        } elseif ($fn === 'accountsummary') {
            echo json_encode(['metadata' => ['result' => 1], 'data' => ['acct' => [['diskused' => '10M']]]]);
        } else {
            echo json_encode(['metadata' => ['result' => 0, 'reason' => 'unknown']]);
        }
        exit(0);

    case 'pkgacct':
        // Like cPanel: a real cpmove-USER.tar.gz (account files, mysql/ dumps, and homedir/
        // unless --skiphomedir). FAKE_PKG_SIZE bytes of random data make it big when needed.
        $pos = array_values(array_filter($args, static fn ($a) => strncmp($a, '--', 2) !== 0));
        $opts = array_values(array_filter($args, static fn ($a) => strncmp($a, '--', 2) === 0));
        [$user, $dir] = $pos;
        file_put_contents(getenv('FAKE_DATA') . '/pkgacct.log', implode(' ', $args) . "\n", FILE_APPEND);
        if ($user === 'failuser') {
            fwrite(STDERR, "pkgacct failed\n");
            exit(1);
        }
        $root = "$dir/cpmove-$user";
        @mkdir("$root/mysql", 0700, true);
        @mkdir("$root/cp", 0700, true);
        file_put_contents("$root/cp/$user", "USER=$user\n");
        file_put_contents("$root/mysql/{$user}_wp.sql", "CREATE TABLE t (id int);\n");
        $size = (int) (getenv('FAKE_PKG_SIZE') ?: 1048576);
        $fh = fopen("$root/padding.bin", 'wb');
        for ($done = 0; $done < $size; $done += 1048576) {
            fwrite($fh, random_bytes(min(1048576, $size - $done)));
        }
        fclose($fh);
        if (!in_array('--skiphomedir', $opts, true)) {
            @mkdir("$root/homedir", 0700, true);
            file_put_contents("$root/homedir/from-pkgacct.txt", 'x');
        }
        $tar = json_decode((string) getenv('GCB_CMD_TAR'), true) ?: ['tar'];
        $p = proc_open(array_merge($tar, ['-czf', "$dir/cpmove-$user.tar.gz", '-C', $dir, "cpmove-$user"]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($p);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($root);
        if ($code !== 0) {
            fwrite(STDERR, "fake pkgacct tar failed: $err\n");
            exit(1);
        }
        echo "pkgacct done\n";
        exit(0);

    case 'uapi':
        $fn = $args[3] ?? '';
        if ($fn === 'create_database') {
            $name = substr((string) ($args[4] ?? ''), 5);
            file_put_contents(getenv('FAKE_DATA') . '/uapi.log', "create_database $name\n", FILE_APPEND);
            // cPanel refuses names that do not carry the account's prefix.
            echo json_encode(strncmp($name, 'alice_', 6) === 0 ? ['result' => ['status' => 1, 'data' => null]] : ['result' => ['status' => 0, 'errors' => ['bad prefix']]]);
            exit(0);
        }
        echo json_encode(['result' => ['status' => 1, 'data' => [['database' => 'alice_wp'], ['database' => 'alice_shop'], ['database' => 'bad;name']]]]);
        exit(0);

    case 'cagefsctl':
        // cagefsctl --user-status USER: the accounts in FAKE_CAGED are in CageFS.
        echo in_array($args[1] ?? '', explode(',', (string) getenv('FAKE_CAGED')), true) ? "Enabled\n" : "Disabled\n";
        exit(0);

    case 'cagefs_enter':
        // cagefs_enter_user USER cmd...: logged, then run like runuser (falls through).
        file_put_contents(getenv('FAKE_DATA') . '/cage.log', implode(' ', $args) . "\n", FILE_APPEND);
        $args = array_merge(['-u', (string) ($args[0] ?? ''), '--'], array_slice($args, 1));
        // no break
    case 'runuser':
        // runuser -u USER -- cmd...   (paths under /home/ are mapped into the test folder)
        if (($args[0] ?? '') !== '-u' || ($args[2] ?? '') !== '--') {
            fwrite(STDERR, "bad runuser call\n");
            exit(2);
        }
        $map = (string) getenv('FAKE_HOME_MAP');
        file_put_contents(getenv('FAKE_DATA') . '/runuser.log', $args[1] . ' ' . implode(' ', array_slice($args, 3)) . "\n", FILE_APPEND);
        $cmd = array_map(static fn ($a) => str_replace('/home/', $map . '/', $a), array_slice($args, 3));
        $p = proc_open($cmd, [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        echo str_replace($map . '/', '/home/', (string) $out);
        fwrite(STDERR, (string) $err);
        exit($code);

    case 'mysql':
        $log = getenv('FAKE_DATA') . '/mysql.log';
        $in = stream_get_contents(STDIN);
        if (strncmp($args[0] ?? '', '--defaults-extra-file=', 22) === 0) {
            $cnf = (string) @file_get_contents(substr($args[0], 22));
            $db = end($args);
            preg_match('/^user=(.*)$/m', $cnf, $m);
            file_put_contents($log, "IMPORT $db as " . ($m[1] ?? '?') . "\n" . $in . "\n", FILE_APPEND);
            exit($db === 'alice_broken' ? 1 : 0);
        }
        file_put_contents($log, "ROOT\n" . $in, FILE_APPEND);
        exit(0);

    case 'mkdir':
        $dir = end($args);
        exit(is_dir($dir) || @mkdir($dir, 0700, true) ? 0 : 1);

    case 'mktemp':
        $tpl = end($args);
        $dir = preg_replace_callback('/X+$/', static fn ($m) => substr(bin2hex(random_bytes(8)), 0, strlen($m[0])), $tpl);
        if (!@mkdir($dir, 0700)) {
            exit(1);
        }
        echo $dir . "\n";
        exit(0);

    case 'dd':
        $in = STDIN;
        foreach ($args as $a) {
            if (strncmp($a, 'if=', 3) === 0) {
                $in = @fopen(substr($a, 3), 'rb');
                if (!$in) {
                    fwrite(STDERR, "dd: cannot open input\n");
                    exit(1);
                }
            }
        }
        foreach ($args as $a) {
            if (strncmp($a, 'of=', 3) === 0) {
                $out = @fopen(substr($a, 3), 'wb');
                if (!$out) {
                    exit(1);
                }
                stream_copy_to_stream($in, $out);
                fclose($out);
                exit(0);
            }
        }
        exit(1);

    case 'rm':
        $rm = static function (string $p) use (&$rm): void {
            if (is_dir($p)) {
                foreach (array_diff(scandir($p), ['.', '..']) as $e) {
                    $rm("$p/$e");
                }
                @rmdir($p);
            } elseif (file_exists($p)) {
                @unlink($p);
            }
        };
        $rm((string) end($args));
        exit(0);

    case 'mysqldump':
        echo '-- dump of ' . end($args) . "\nCREATE TABLE t (id int);\n";
        exit(0);

    case 'sendmail':
        file_put_contents((string) getenv('FAKE_MAIL'), stream_get_contents(STDIN) . "\n=====\n", FILE_APPEND);
        exit(0);
}
fwrite(STDERR, "unknown fake $tool\n");
exit(2);

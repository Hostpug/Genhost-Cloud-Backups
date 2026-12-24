<?php
// Fake system commands for the test suite: php tests/fakes.php <whmapi1|pkgacct|uapi|mysqldump|sendmail> ...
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
        [$user, $dir] = $args;
        if ($user === 'failuser') {
            fwrite(STDERR, "pkgacct failed\n");
            exit(1);
        }
        $size = (int) (getenv('FAKE_PKG_SIZE') ?: 1048576);
        $fh = fopen("$dir/cpmove-$user.tar.gz", 'wb');
        for ($done = 0; $done < $size; $done += 1048576) {
            fwrite($fh, random_bytes(min(1048576, $size - $done)));
        }
        fclose($fh);
        echo "pkgacct done\n";
        exit(0);

    case 'uapi':
        echo json_encode(['result' => ['status' => 1, 'data' => [['database' => 'alice_wp'], ['database' => 'alice_shop'], ['database' => 'bad;name']]]]);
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

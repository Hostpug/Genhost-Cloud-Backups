<?php
// Builds the release: every engine class in ONE file (bin/engine.php), so only that file needs encoding.
//   php tools/build-release.php            -> dist/gryphon-backup-VERSION/
// The source stays split in src/ for editing and testing; never edit the built file.
// The build stops at the first thing it does not expect, rather than writing a file that might misbehave.
declare(strict_types=1);

$root = dirname(__DIR__);

function fail(string $msg): never
{
    fwrite(STDERR, "BUILD FAILED: $msg\n");
    exit(1);
}

/** Removes the "// @bundle-skip-start ... // @bundle-skip-end" lines (both included). */
function skipRegions(string $code, string $name, int $expect): string
{
    $out = preg_replace('#^[ \t]*// @bundle-skip-start\b.*?^[ \t]*// @bundle-skip-end[^\n]*\n#ms', '', $code, -1, $n);
    if ($out === null || $n !== $expect || strpos($out, '@bundle-skip-') !== false) {
        fail("$name: expected $expect skip region(s), found $n (or an unmatched marker)");
    }
    return $out;
}

/** @return array{ns: string, body: string} the code after "<?php", "declare(strict_types=1);" and "namespace X;" */
function splitCode(string $code, string $name, bool $global): array
{
    $kinds = array_map(static fn ($t) => is_array($t) ? $t[0] : $t, token_get_all($code));
    foreach ([T_CLOSE_TAG => 'a closing ?> tag', T_INLINE_HTML => 'text outside PHP', T_HALT_COMPILER => '__halt_compiler'] as $k => $what) {
        if (in_array($k, $kinds, true)) {
            fail("$name: contains $what");
        }
    }
    if (count(array_keys($kinds, T_DECLARE, true)) !== 1 || !preg_match('/^declare\(strict_types=1\);[ \t]*\n/m', $code)) {
        fail("$name: needs exactly one declare(strict_types=1);");
    }
    if (strncmp($code, "<?php\n", 6) !== 0) {
        fail("$name: must start with <?php and a new line");
    }
    $code = substr($code, 6);
    $code = (string) preg_replace('/^declare\(strict_types=1\);[ \t]*\n/m', '', $code, 1);
    $nsCount = preg_match_all('/^namespace\s+([A-Za-z_\\\\]+)\s*;[ \t]*$/m', $code, $m, PREG_OFFSET_CAPTURE);
    if (preg_match('/^\s*namespace\b/m', $code) !== ($nsCount > 0 ? 1 : 0) || preg_match_all('/^\s*namespace\b/m', $code) !== $nsCount) {
        fail("$name: unexpected namespace statement");
    }
    if ($global) {
        if ($nsCount !== 0) {
            fail("$name: the entry file must not have a namespace");
        }
        return ['ns' => '', 'body' => $code];
    }
    if ($nsCount !== 1) {
        fail("$name: needs exactly one namespace statement");
    }
    $end = $m[0][0][1] + strlen($m[0][0][0]);
    return ['ns' => $m[1][0][0], 'body' => substr($code, $end)];
}

// --- Read the sources -------------------------------------------------------------------------
$boot = (string) file_get_contents("$root/src/bootstrap.php");
if (!preg_match("/^const VERSION = '([0-9]+\\.[0-9]+\\.[0-9]+)';$/m", $boot, $vm)) {
    fail('VERSION not found in src/bootstrap.php');
}
$version = $vm[1];

$files = array_merge(glob("$root/src/*.php") ?: [], glob("$root/src/Dest/*.php") ?: []);
sort($files);
$units = [];          // file => [ns, body, declares[], deps[]]
$declared = [];       // FQCN => file
foreach ($files as $f) {
    $rel = substr($f, strlen($root) + 1);
    $code = (string) file_get_contents($f);
    $code = str_replace("\r\n", "\n", $code);
    if (basename($f) === 'bootstrap.php') {
        $code = skipRegions($code, $rel, 1);
    } elseif (strpos($code, '@bundle-skip-') !== false) {
        fail("$rel: skip markers are only allowed in bootstrap.php and engine.php");
    }
    $u = splitCode($code, $rel, false);
    if (preg_match('/^\s*trait\s/m', $u['body'])) {
        fail("$rel: traits are not handled by this build");
    }
    preg_match_all('/^(?:(?:abstract|final|readonly)\s+)*(class|interface|enum)\s+(\w+)(?:\s+extends\s+([\\\\\w, ]+?))?(?:\s+implements\s+([\\\\\w, ]+?))?\s*(?:\{|$)/m', $u['body'], $cm, PREG_SET_ORDER);
    $u['declares'] = [];
    $u['parents'] = [];
    foreach ($cm as $c) {
        $fq = $u['ns'] . '\\' . $c[2];
        if (isset($declared[$fq])) {
            fail("$fq is declared twice");
        }
        $declared[$fq] = $rel;
        $u['declares'][] = $fq;
        foreach (array_filter(array_map('trim', explode(',', ($c[3] ?? '') . ',' . ($c[4] ?? '')))) as $p) {
            $u['parents'][] = $p[0] === '\\' ? substr($p, 1) : $u['ns'] . '\\' . $p;
        }
    }
    // Every class-like declaration in the file must have been seen by the pattern above.
    if (preg_match_all('/^(?:(?:abstract|final|readonly)\s+)*(?:class|interface|enum)\s+\w+/m', $u['body']) !== count($u['declares'])) {
        fail("$rel: a class declaration was not understood");
    }
    $units[$rel] = $u;
}
if (!isset($units['src/bootstrap.php'], $units['src/Errors.php'])) {
    fail('src/bootstrap.php or src/Errors.php is missing');
}

// --- Order: a class comes after the classes and interfaces it extends or implements ---------------
foreach ($units as $rel => &$u) {
    $u['deps'] = [];
    foreach ($u['parents'] as $p) {
        if (isset($declared[$p])) {
            if ($declared[$p] !== $rel) {
                $u['deps'][] = $declared[$p];
            }
        } elseif (!class_exists($p) && !interface_exists($p)) {
            fail("$rel: parent $p is neither in src/ nor built into PHP");
        }
    }
}
unset($u);
$order = ['src/bootstrap.php'];
$done = ['src/bootstrap.php' => true];
while (count($order) < count($units)) {
    $progress = false;
    foreach ($units as $rel => $u) {
        if (isset($done[$rel])) {
            continue;
        }
        if (array_diff($u['deps'], array_keys($done)) === []) {
            $order[] = $rel;
            $done[$rel] = true;
            $progress = true;
        }
    }
    if (!$progress) {
        fail('circular class dependency');
    }
}

// --- Entry file ---------------------------------------------------------------------------------
$entry = str_replace("\r\n", "\n", (string) file_get_contents("$root/bin/engine.php"));
$entry = skipRegions($entry, 'bin/engine.php', 1);
$e = splitCode($entry, 'bin/engine.php', true);
if (strpos($e['body'], "defined('GRYPHON_NO_MAIN')") === false || strpos($e['body'], 'Engine::main($argv)') === false) {
    fail('bin/engine.php: the entry call was not found');
}

// --- Write ----------------------------------------------------------------------------------------
$out = "<?php\n"
    . "// Gryphon Backup $version: the engine in one file, built by tools/build-release.php from "
    . (count($units) + 1) . " source files. Do not edit: change src/ and rebuild.\n"
    . "declare(strict_types=1);\n";
foreach ($order as $rel) {
    $out .= "\n// ---- $rel\nnamespace " . $units[$rel]['ns'] . " {\n" . rtrim($units[$rel]['body']) . "\n}\n";
}
$out .= "\n// ---- bin/engine.php\nnamespace {\n" . rtrim($e['body']) . "\n}\n";

$dist = "$root/dist";
$dir = "$dist/gryphon-backup-$version";
if (is_dir($dir)) {
    // Only ever deletes inside dist/.
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p) {
        if (strpos(str_replace('\\', '/', $p->getPathname()), str_replace('\\', '/', $dist) . '/') !== 0) {
            fail('refusing to delete outside dist/');
        }
        $p->isDir() && !$p->isLink() ? rmdir($p->getPathname()) : unlink($p->getPathname());
    }
    rmdir($dir);
}
mkdir("$dir/bin", 0755, true);
file_put_contents("$dir/bin/engine.php", $out);

// Everything else the installer needs, unchanged. No tests, no relay, no WHMCS hook, no README.
$copy = ['install.sh', 'uninstall.sh'];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/cpanel", FilesystemIterator::SKIP_DOTS));
foreach ($it as $p) {
    $copy[] = str_replace('\\', '/', substr($p->getPathname(), strlen($root) + 1));
}
sort($copy);
foreach ($copy as $rel) {
    if (!is_dir(dirname("$dir/$rel"))) {
        mkdir(dirname("$dir/$rel"), 0755, true);
    }
    copy("$root/$rel", "$dir/$rel") || fail("copy $rel");
}

// --- Check the result -------------------------------------------------------------------------------
$php = escapeshellarg(PHP_BINARY);
exec("$php -l " . escapeshellarg("$dir/bin/engine.php") . ' 2>&1', $lint, $rc);
if ($rc !== 0) {
    fail("syntax check of the built file failed:\n" . implode("\n", $lint));
}
// Load it in a fresh PHP, as the test suite will: every class present, the right version, nothing else loaded.
// (A probe file rather than "php -r": quoting on the command line differs between Windows and Linux.)
$probeFile = tempnam(sys_get_temp_dir(), 'gcb-probe');
file_put_contents($probeFile, '<?php
define("GRYPHON_NO_MAIN", true);
require $argv[1];
$want = json_decode((string) file_get_contents($argv[2]), true);
$missing = [];
foreach ($want["classes"] as $c) {
    if (!class_exists($c) && !interface_exists($c)) {
        $missing[] = $c;
    }
}
if ($missing) { echo "missing: ", implode(", ", $missing); exit(1); }
if (\Gryphon\Backup\VERSION !== $want["version"]) { echo "version mismatch"; exit(1); }
if (count(get_included_files()) !== 2) { echo "it loaded another file"; exit(1); }
');
$wantFile = tempnam(sys_get_temp_dir(), 'gcb-want');
file_put_contents($wantFile, json_encode(['classes' => array_keys($declared), 'version' => $version]));
exec("$php " . escapeshellarg($probeFile) . ' ' . escapeshellarg("$dir/bin/engine.php") . ' ' . escapeshellarg($wantFile) . ' 2>&1', $po, $rc);
@unlink($probeFile);
@unlink($wantFile);
if ($rc !== 0) {
    fail("loading the built file failed: " . implode("\n", $po));
}

echo "Built $dir\n";
echo '  bin/engine.php: ' . count($units) . " src files + the entry in one file, " . count($declared) . " classes, " . number_format(strlen($out)) . " bytes\n";
echo "  plus " . count($copy) . " installer and cPanel files (not encoded).\n";
echo "Next: encode bin/engine.php with ionCube (replace it in place), then run the tests on it:\n";
echo "  GCB_TEST_ENGINE=$dir/bin/engine.php php tests/run.php\n";

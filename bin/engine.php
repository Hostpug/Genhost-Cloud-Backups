<?php
// Gryphon Backup root engine. Called by the cPanel AdminBin, by cron and by itself.
declare(strict_types=1);

// @bundle-skip-start (tools/build-release.php puts every class in this one file instead)
require __DIR__ . '/../src/bootstrap.php';
// @bundle-skip-end

// The test suite defines GRYPHON_NO_MAIN to load the single-file release without running a command.
// A constant can only be set by code that includes this file, never from the command line.
if (!defined('GRYPHON_NO_MAIN')) {
    exit(\Gryphon\Backup\Engine::main($argv));
}

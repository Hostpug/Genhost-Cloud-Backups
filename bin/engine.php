<?php
// GenHost Cloud Backups root engine. Called by the cPanel AdminBin, by cron and by itself.
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

exit(\GenHost\CloudBackup\Engine::main($argv));

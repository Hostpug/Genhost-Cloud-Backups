<?php
// Copy to config.php (chmod 600). Never commit config.php.
return [
    // The same value as "relay_secret" in /etc/genhost-cloudbackup/config.json on every cPanel server.
    // Make one with:  openssl rand -hex 32
    'secret' => 'CHANGE-ME-64-HEX-CHARACTERS',

    // A private folder OUTSIDE the public web root, writable by PHP. Codes are kept here for 15 minutes at most.
    'storage' => '/home/CPANELUSER/gcb-relay-data',

    'brand' => 'Gryphon Backup',
];

<?php
// Copy to config.php (chmod 600). Never commit config.php, never paste its values in chat or e-mail.
return [
    // A private folder OUTSIDE the public web root, writable by PHP. Registered servers and
    // sign-in codes (15 minutes at most) are kept here.
    'storage' => '/home/CPANELUSER/gcb-relay-data',

    'brand' => 'Gryphon Backup',

    // WHMCS Licensing Addon: the verify URL of your WHMCS, and the product's "Licensing Secret Key"
    // (WHMCS > Products/Services > the license product > Module Settings).
    'whmcs_verify_url' => 'https://WHMCS.EXAMPLE/modules/servers/licensing/verify.php',
    'whmcs_secret' => 'CHANGE-ME',

    // Google Drive and OneDrive app credentials. Only this service holds the secrets now:
    // the cPanel servers never see them.
    'google_client_id' => '',
    'google_client_secret' => '',
    'microsoft_client_id' => '',
    'microsoft_client_secret' => '',

    // Only while servers older than 1.8.0 are still running: their shared "relay_secret".
    // Remove this line once every server runs 1.8.0 or newer.
    // 'secret' => 'THE-OLD-64-HEX-CHARACTERS',

    // Licenses are locked to the IP they were activated from. Leave this on.
    'lock_ip' => true,
];

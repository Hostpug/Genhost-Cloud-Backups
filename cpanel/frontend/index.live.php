<?php
// GenHost Gryphon Backup: cPanel page (Jupiter). Runs as the logged-in cPanel user.
// All data is loaded by app.js through UAPI (execute/GenHostCloudBackup/request).
require_once '/usr/local/cpanel/php/cpanel.php';

$cpanel = new CPANEL();
print $cpanel->header('Gryphon Backup');
?>
<link rel="stylesheet" href="app.css?v=1.2.0">
<div id="gcb-app" class="gcb">
    <p class="gcb-muted">Loading&hellip;</p>
    <noscript><p>This page needs JavaScript.</p></noscript>
</div>
<script src="app.js?v=1.2.0"></script>
<?php
print $cpanel->footer();
$cpanel->end();

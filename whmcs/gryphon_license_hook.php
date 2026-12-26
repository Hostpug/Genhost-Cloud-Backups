<?php
/**
 * Gryphon Backup: WHMCS hook for the Licensing Addon.
 *
 * When a license is suspended, unsuspended, terminated (also after a cancellation) or reissued, this tells
 * the license service at once, so the change counts within minutes instead of at the next hourly check.
 * The service then asks WHMCS itself: this hook sends only a hash of the license key, never a status.
 *
 * Install: copy this file to <whmcs>/includes/hooks/gryphon_license_hook.php and set GRYPHON_NOTIFY_SECRET
 * below to the product's Licensing Secret Key (the same value as whmcs_secret in the service's config.php).
 * Do not commit the file with the secret filled in.
 *
 * Every call leaves a line starting with "Gryphon Backup:" in the Activity Log (also when it fails: WHMCS
 * carries on, and the hourly check picks the change up anyway).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

const GRYPHON_NOTIFY_URL = 'https://auth.gryphonbackup.com/notify.php';
const GRYPHON_NOTIFY_SECRET = 'PASTE-THE-LICENSING-SECRET-KEY';
// Product ids of the Gryphon Backup license product(s), e.g. [45]. Empty = every Licensing product
// (other products' keys are ignored by the service anyway).
const GRYPHON_PRODUCT_IDS = [];

function gryphon_license_notify(int $serviceId, string $event): void
{
    try {
        if ($serviceId <= 0 || strlen(GRYPHON_NOTIFY_SECRET) < 16 || GRYPHON_NOTIFY_SECRET === 'PASTE-THE-LICENSING-SECRET-KEY') {
            return;
        }
        $svc = Capsule::table('tblhosting')->where('id', $serviceId)->first(['packageid']);
        if (!$svc) {
            return;
        }
        $pid = (int) $svc->packageid;
        if (GRYPHON_PRODUCT_IDS !== [] && !in_array($pid, GRYPHON_PRODUCT_IDS, true)) {
            return;
        }
        if ((string) Capsule::table('tblproducts')->where('id', $pid)->value('servertype') !== 'licensing') {
            return;
        }
        $key = Capsule::table('mod_licensing')->where('serviceid', $serviceId)->value('licensekey');
        if (!is_string($key) || $key === '') {
            return;
        }
        $body = json_encode(['key_hash' => hash('sha256', $key), 'event' => $event, 'time' => time()]);
        $ch = curl_init(GRYPHON_NOTIFY_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-GCB-Signature: ' . hash_hmac('sha256', 'gcb-notify|' . $body, GRYPHON_NOTIFY_SECRET),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false || $code !== 200) {
            logActivity('Gryphon Backup: could not notify the license service about service #' . $serviceId . ' (' . $event . '): ' . ($resp === false ? $err : 'HTTP ' . $code) . '. The hourly check will pick it up.');
            return;
        }
        $j = json_decode((string) $resp, true);
        $status = is_array($j) ? (string) preg_replace('/[^A-Za-z]/', '', (string) ($j['status'] ?? '')) : '';
        logActivity('Gryphon Backup: license service notified about service #' . $serviceId . ' (' . $event . ')'
            . (is_array($j) && empty($j['known']) ? ': the license is not activated on any server.' : ': license status is now ' . ($status !== '' ? $status : 'unknown') . '. Servers follow within 5 minutes.'));
    } catch (\Throwable $e) {
        logActivity('Gryphon Backup: license notify for service #' . $serviceId . ' failed: ' . $e->getMessage());
    }
}

foreach (['AfterModuleSuspend' => 'suspend', 'AfterModuleUnsuspend' => 'unsuspend', 'AfterModuleTerminate' => 'terminate', 'AfterModuleCreate' => 'create'] as $hook => $event) {
    add_hook($hook, 1, function (array $vars) use ($event): void {
        gryphon_license_notify((int) ($vars['params']['serviceid'] ?? 0), $event);
    });
}

// Reissue from the client area or the admin area.
add_hook('LicensingAddonReissue', 1, function (array $vars): void {
    $serviceId = (int) ($vars['serviceid'] ?? 0);
    if ($serviceId <= 0 && !empty($vars['licenseid'])) {
        $serviceId = (int) Capsule::table('mod_licensing')->where('id', (int) $vars['licenseid'])->value('serviceid');
    }
    gryphon_license_notify($serviceId, 'reissue');
});

#!/bin/bash
# One-time upgrade of a server that ran the plugin under its old internal name.
# Run as root BEFORE "bash install.sh" of version 1.6.0:   bash tools/migrate-old-install.sh
# It keeps every setting, saved login, job and customer backup. Safe to run twice.
# This file is removed from the repository once the existing servers are upgraded.
set -euo pipefail

O=genhost-cloudbackup          # old folder name
OF=genhost_cloudbackup         # old feature / plugin name
N=gryphon-backup
NF=gryphon_backup

die() { printf '\nERROR: %s\n\n' "$*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || die "Run this as root."

if [ ! -d /etc/$O ] && [ ! -d /var/cpanel/$O ] && [ ! -d /usr/local/$O ]; then
    echo "Nothing to migrate: the old install was not found."
    exit 0
fi
[ -e /etc/$N ] && [ -d /etc/$O ] && die "/etc/$N and /etc/$O both exist. Check them by hand."
[ -e /var/cpanel/$N ] && [ -d /var/cpanel/$O ] && die "/var/cpanel/$N and /var/cpanel/$O both exist. Check them by hand."

# 1. Stop new backups from starting, and wait for running ones.
rm -f /etc/cron.d/$O
if pgrep -f "/usr/local/$O/bin/engine.php" >/dev/null; then
    die "A backup or restore is running. Wait until it has finished, then run this again (scheduled backups are already paused)."
fi

# 2. Remove the old cPanel page, UAPI module, AdminBin and feature entry.
if [ -x /usr/local/cpanel/scripts/uninstall_plugin ] && [ -d /usr/local/cpanel/base/frontend/jupiter/$OF ]; then
    TMP="$(mktemp -d)"
    trap 'rm -rf "$TMP"' EXIT
    SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    sed "s/$NF/$OF/g" "$SRC/cpanel/plugin/install.json" > "$TMP/install.json"
    cp "$SRC/cpanel/plugin/$NF.svg" "$TMP/$OF.svg"
    tar -C "$TMP" -czf "$TMP/$OF.tar.gz" install.json "$OF.svg"
    /usr/local/cpanel/scripts/uninstall_plugin "$TMP/$OF.tar.gz" --theme jupiter >/dev/null || true
fi
rm -rf /usr/local/cpanel/base/frontend/jupiter/$OF
rm -f /usr/local/cpanel/Cpanel/API/GenHostCloudBackup.pm
rm -f /usr/local/cpanel/bin/admin/GenHost/CloudBackup /usr/local/cpanel/bin/admin/GenHost/CloudBackup.conf
rmdir /usr/local/cpanel/bin/admin/GenHost 2>/dev/null || true
rm -f /usr/local/cpanel/whostmgr/addonfeatures/$OF /etc/logrotate.d/$O
rm -rf /usr/local/$O

# 3. Plans that had the feature switched on keep it under the new name.
for f in /var/cpanel/features/*; do
    [ -f "$f" ] && [ ! -L "$f" ] || continue
    grep -q "^$OF=" "$f" && sed -i "s/^$OF=/$NF=/" "$f"
done

# 4. Move settings, key, customer data and log.
[ -d /etc/$O ] && mv /etc/$O /etc/$N
[ -d /var/cpanel/$O ] && mv /var/cpanel/$O /var/cpanel/$N
[ -f /var/log/$O.log ] && [ ! -e /var/log/$N.log ] && mv /var/log/$O.log /var/log/$N.log
rm -f /var/log/$O.log*
if [ -f /etc/$N/config.json ] && grep -q "/home/\.$O" /etc/$N/config.json; then
    sed -i "s#/home/\.$O#/home/.$N#g" /etc/$N/config.json
fi
rm -rf "/home/.$O"
rm -f /var/cpanel/$N/oauth/*.json   # sign-ins in progress: just start again

# 5. Re-encrypt saved logins with the new key name (same master key).
PHP=""
for cand in /usr/local/cpanel/3rdparty/bin/php /opt/cpanel/ea-php83/root/usr/bin/php \
            /opt/cpanel/ea-php82/root/usr/bin/php /opt/cpanel/ea-php81/root/usr/bin/php; do
    [ -x "$cand" ] && PHP="$cand" && break
done
[ -n "$PHP" ] || die "No PHP found to re-encrypt the saved logins."
"$PHP" -d display_errors=stderr -- /etc/$N/master.key /var/cpanel/$N/users "$O/v1/secrets" "$N/v1/secrets" <<'PHPEOF'
<?php
[, $keyFile, $dir, $oldInfo, $newInfo] = $argv;
$raw = file_get_contents($keyFile);
if (!is_string($raw) || strlen($raw) !== 32) { fwrite(STDERR, "master.key is damaged\n"); exit(1); }
$old = hash_hkdf('sha256', $raw, 32, $oldInfo);
$new = hash_hkdf('sha256', $raw, 32, $newInfo);
$P = 'gcb1:';
$dec = static function (string $b, string $k, string $aad) use ($P): ?string {
    if (strncmp($b, $P, 5) !== 0) { return null; }
    $r = base64_decode(substr($b, 5), true);
    if ($r === false || strlen($r) < 28) { return null; }
    $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16), $aad);
    return $p === false ? null : $p;
};
$enc = static function (string $p, string $k, string $aad) use ($P): string {
    $iv = random_bytes(12); $tag = '';
    $c = openssl_encrypt($p, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    return $P . base64_encode($iv . $tag . $c);
};
$total = 0; $bad = 0;
foreach (glob($dir . '/*.json') ?: [] as $file) {
    if (is_link($file)) { continue; }
    $user = basename($file, '.json');
    $doc = json_decode((string) file_get_contents($file), true);
    if (!is_array($doc)) { fwrite(STDERR, "skipped $user: unreadable\n"); continue; }
    unset($doc['pending_key']);
    foreach ((array) ($doc['destinations'] ?? []) as $id => $d) {
        foreach ((array) ($d['secrets'] ?? []) as $field => $blob) {
            $aad = "gcb|$user|$id|$field";
            if (!is_string($blob) || $dec($blob, $new, $aad) !== null) { continue; }   // already migrated
            $plain = $dec($blob, $old, $aad);
            if ($plain === null) { $bad++; fwrite(STDERR, "$user / " . ($d['label'] ?? $id) . ": a saved login could not be read; edit that storage and enter it again\n"); continue; }
            $doc['destinations'][$id]['secrets'][$field] = $enc($plain, $new, $aad);
            $total++;
        }
    }
    $tmp = $file . '.mig' . bin2hex(random_bytes(3));
    file_put_contents($tmp, json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    chmod($tmp, 0600);
    rename($tmp, $file);
}
echo "Re-encrypted $total saved login value(s)" . ($bad ? ", $bad could not be read" : '') . ".\n";
PHPEOF

# 6. Customers' restore folders get the new name.
for d in /home*/*/cloudbackup-restores; do
    [ -d "$d" ] && [ ! -L "$d" ] || continue
    t="$(dirname "$d")/gryphon-backup-restores"
    [ -e "$t" ] || mv -T "$d" "$t"
done

echo
echo "Migrated. Now run:  bash install.sh"

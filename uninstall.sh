#!/bin/bash
# GenHost Cloud Backups: uninstaller.
#   bash uninstall.sh          removes the plugin, keeps settings, key and customer data
#   bash uninstall.sh --purge  also erases all saved logins and the encryption key (cannot be undone)
set -euo pipefail

[ "$(id -u)" -eq 0 ] || { echo "Run this as root." >&2; exit 1; }
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

rm -f /etc/cron.d/genhost-cloudbackup /etc/logrotate.d/genhost-cloudbackup

if [ -f "$SRC/cpanel/plugin/install.json" ] && [ -x /usr/local/cpanel/scripts/uninstall_plugin ]; then
    TMP="$(mktemp -d)"
    trap 'rm -rf "$TMP"' EXIT
    cp "$SRC/cpanel/plugin/install.json" "$SRC/cpanel/plugin/genhost_cloudbackup.svg" "$TMP/"
    tar -C "$TMP" -czf "$TMP/genhost_cloudbackup.tar.gz" install.json genhost_cloudbackup.svg
    /usr/local/cpanel/scripts/uninstall_plugin "$TMP/genhost_cloudbackup.tar.gz" --theme jupiter >/dev/null || true
fi

rm -rf /usr/local/cpanel/base/frontend/jupiter/genhost_cloudbackup
rm -f /usr/local/cpanel/Cpanel/API/GenHostCloudBackup.pm
rm -f /usr/local/cpanel/bin/admin/GenHost/CloudBackup /usr/local/cpanel/bin/admin/GenHost/CloudBackup.conf
rmdir /usr/local/cpanel/bin/admin/GenHost 2>/dev/null || true
rm -f /usr/local/cpanel/whostmgr/addonfeatures/genhost_cloudbackup
rm -rf /usr/local/genhost-cloudbackup

if [ "${1:-}" = "--purge" ]; then
    STAGING=$(grep -o '"staging_dir": *"[^"]*"' /etc/genhost-cloudbackup/config.json 2>/dev/null | sed 's/.*"\([^"]*\)"$/\1/' || true)
    rm -rf /var/cpanel/genhost-cloudbackup /etc/genhost-cloudbackup
    case "$STAGING" in /home/.genhost-cloudbackup|/*genhost-cloudbackup*) rm -rf "$STAGING" ;; esac
    echo "Removed, including all saved logins and the encryption key."
else
    echo "Removed. Settings and saved logins are kept in /var/cpanel/genhost-cloudbackup and /etc/genhost-cloudbackup."
fi

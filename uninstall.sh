#!/bin/bash
# Gryphon Backup: uninstaller.
#   bash uninstall.sh          removes the plugin, keeps settings, key and customer data
#   bash uninstall.sh --purge  also erases all saved logins and the encryption key (cannot be undone)
set -euo pipefail

[ "$(id -u)" -eq 0 ] || { echo "Run this as root." >&2; exit 1; }
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

rm -f /etc/cron.d/gryphon-backup /etc/logrotate.d/gryphon-backup

if [ -f "$SRC/cpanel/plugin/install.json" ] && [ -x /usr/local/cpanel/scripts/uninstall_plugin ]; then
    TMP="$(mktemp -d)"
    trap 'rm -rf "$TMP"' EXIT
    cp "$SRC/cpanel/plugin/install.json" "$SRC/cpanel/plugin/gryphon_backup.svg" "$TMP/"
    tar -C "$TMP" -czf "$TMP/gryphon_backup.tar.gz" install.json gryphon_backup.svg
    /usr/local/cpanel/scripts/uninstall_plugin "$TMP/gryphon_backup.tar.gz" --theme jupiter >/dev/null || true
fi

rm -rf /usr/local/cpanel/base/frontend/jupiter/gryphon_backup
rm -f /usr/local/cpanel/Cpanel/API/GryphonBackup.pm
rm -f /usr/local/cpanel/bin/admin/Gryphon/Backup /usr/local/cpanel/bin/admin/Gryphon/Backup.conf
rmdir /usr/local/cpanel/bin/admin/Gryphon 2>/dev/null || true
rm -f /usr/local/cpanel/whostmgr/addonfeatures/gryphon_backup
rm -rf /usr/local/gryphon-backup

if [ "${1:-}" = "--purge" ]; then
    STAGING=$(grep -o '"staging_dir": *"[^"]*"' /etc/gryphon-backup/config.json 2>/dev/null | sed 's/.*"\([^"]*\)"$/\1/' || true)
    rm -rf /var/cpanel/gryphon-backup /etc/gryphon-backup
    case "$STAGING" in /home/.gryphon-backup|/*gryphon-backup*) rm -rf "$STAGING" "$STAGING-snaps" ;; esac
    echo "Removed, including all saved logins and the encryption key."
else
    echo "Removed. Settings and saved logins are kept in /var/cpanel/gryphon-backup and /etc/gryphon-backup."
fi

#!/bin/bash
# Gryphon Backup: installer for cPanel & WHM servers (Jupiter theme).
# Run as root from the unpacked folder:  bash install.sh
# It asks for the license key on the first install (or reads GRYPHON_LICENSE_KEY), and installs nothing
# unless the key is active for this server's IP.
# Running it again upgrades the code and keeps all settings, keys and customer data.
set -euo pipefail

APP_DIR=/usr/local/gryphon-backup
ETC_DIR=/etc/gryphon-backup
DATA_DIR=/var/cpanel/gryphon-backup
ADMINBIN_DIR=/usr/local/cpanel/bin/admin/Gryphon
UAPI_FILE=/usr/local/cpanel/Cpanel/API/GryphonBackup.pm
FRONT_DIR=/usr/local/cpanel/base/frontend/jupiter/gryphon_backup
FEATURE_FILE=/usr/local/cpanel/whostmgr/addonfeatures/gryphon_backup
CRON=/etc/cron.d/gryphon-backup
LOGROTATE=/etc/logrotate.d/gryphon-backup
CPERL=/usr/local/cpanel/3rdparty/bin/perl
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

die() { printf '\nERROR: %s\n\n' "$*" >&2; exit 1; }
warn() { printf 'WARNING: %s\n' "$*" >&2; }

[ "$(id -u)" -eq 0 ] || die "Run this as root."
[ -x /usr/local/cpanel/cpanel ] || die "cPanel & WHM is not installed on this server."
[ -d /usr/local/cpanel/base/frontend/jupiter ] || die "The Jupiter theme was not found."
[ -x /usr/local/cpanel/scripts/install_plugin ] || die "install_plugin was not found."
[ -x /usr/local/cpanel/scripts/pkgacct ] || die "pkgacct was not found."
[ -x "$CPERL" ] || die "cPanel's Perl was not found."
[ -d /etc/cron.d ] || die "/etc/cron.d was not found."

# Two layouts: the source tree (src/ + bin/engine.php), or the release from tools/build-release.php
# (no src/: every class is inside bin/engine.php, which may be ionCube-encoded).
if [ -d "$SRC/src" ]; then
    LAYOUT=source
    [ -f "$SRC/src/bootstrap.php" ] || die "Missing src/bootstrap.php. Run this script from the unpacked folder."
else
    LAYOUT=single
fi
ENCODED=0
if [ -f "$SRC/bin/engine.php" ] && head -c 8192 "$SRC/bin/engine.php" | grep -aq 'ionCube'; then
    ENCODED=1
fi

for f in bin/engine.php cpanel/adminbin/Backup cpanel/adminbin/Backup.conf \
         cpanel/uapi/GryphonBackup.pm cpanel/frontend/index.live.php cpanel/frontend/app.js \
         cpanel/frontend/app.css cpanel/plugin/install.json cpanel/plugin/gryphon_backup.svg; do
    [ -f "$SRC/$f" ] || die "Missing $f. Run this script from the unpacked folder."
done

# --- Pick a PHP 8 with what the engine needs -------------------------------------------
PHP=""
NEED='PHP_VERSION_ID >= 80000 && extension_loaded("curl") && extension_loaded("openssl") && extension_loaded("json") && in_array("aes-256-gcm", openssl_get_cipher_methods(), true)'
# An encoded engine only runs where the ionCube Loader is loaded (cPanel's own PHP usually has none).
[ "$ENCODED" -eq 0 ] || NEED="$NEED"' && extension_loaded("ionCube Loader")'
# First choice: one that also has mysqli (database restores send SQL through it, never the mysql client).
for want in ' && extension_loaded("mysqli")' ''; do
    for cand in /usr/local/cpanel/3rdparty/bin/php /opt/cpanel/ea-php83/root/usr/bin/php \
                /opt/cpanel/ea-php82/root/usr/bin/php /opt/cpanel/ea-php81/root/usr/bin/php; do
        [ -x "$cand" ] || continue
        if "$cand" -r "exit($NEED$want ? 0 : 1);" 2>/dev/null; then
            PHP="$cand"
            break 2
        fi
    done
done
if [ -z "$PHP" ] && [ "$ENCODED" -eq 1 ]; then
    die "The engine is ionCube-encoded, but no PHP 8.1-8.3 here has the ionCube Loader (with curl and openssl). Install the ionCube Loader for ea-php83, ea-php82 or ea-php81 (WHM > EasyApache 4), then run this again."
fi
[ -n "$PHP" ] || die "No PHP 8 with the curl and openssl extensions was found (tried cPanel's PHP and ea-php81..83)."
[ "$ENCODED" -eq 0 ] || echo "The engine is ionCube-encoded; this PHP has the ionCube Loader."
echo "Using PHP: $PHP ($("$PHP" -r 'echo PHP_VERSION;'))"
"$PHP" -r 'exit(extension_loaded("mysqli") ? 0 : 1);' || warn "No PHP with the mysqli extension was found: customers cannot restore databases until one is installed (e.g. ea-php83-php-mysqlnd)."

# setsid -f (util-linux 2.31+) starts "Run now" backups in the background.
setsid --help 2>&1 | grep -q -- '--fork' || die "setsid does not support --fork (util-linux too old)."
command -v runuser >/dev/null || die "runuser was not found."
command -v mysqldump >/dev/null || command -v mariadb-dump >/dev/null || warn "mysqldump not found: database-only backups will fail."
command -v ssh-keyscan >/dev/null || warn "ssh-keyscan not found: SFTP will not be offered."
[ -x /usr/sbin/sendmail ] || warn "/usr/sbin/sendmail not found: e-mail notices will not be sent."

if [ "$LAYOUT" = source ]; then
    for f in "$SRC"/src/*.php "$SRC"/src/Dest/*.php; do
        "$PHP" -l "$f" >/dev/null || die "PHP syntax error in $f"
    done
fi
"$PHP" -l "$SRC/bin/engine.php" >/dev/null || die "PHP syntax error in bin/engine.php"

# --- License ---------------------------------------------------------------------------------
# Activated with the engine from this folder, before anything is installed.
"$PHP" "$SRC/bin/engine.php" check >/dev/null || die "The engine self-check failed (run: $PHP $SRC/bin/engine.php check)."
"$PHP" "$SRC/bin/engine.php" init
if [ -f "$ETC_DIR/license.json" ]; then
    "$PHP" "$SRC/bin/engine.php" license-status || warn "The license is not active: customers see that backups are paused. Activate it again with: $PHP $APP_DIR/bin/engine.php license"
else
    KEY="${GRYPHON_LICENSE_KEY:-}"
    if [ -z "$KEY" ] && [ -t 0 ]; then
        read -r -p "License key: " KEY
    fi
    [ -n "$KEY" ] || die "A license key is needed. Run bash install.sh and enter it, or: GRYPHON_LICENSE_KEY=YOUR-KEY bash install.sh"
    printf '%s\n' "$KEY" | "$PHP" "$SRC/bin/engine.php" license || die "The license was not activated (reason above), so nothing was installed."
    unset KEY
fi

# --- Engine (root only) ------------------------------------------------------------------
echo "Installing the engine to $APP_DIR"
install -d -m 0700 -o root -g root "$APP_DIR" "$APP_DIR/bin"
if [ "$LAYOUT" = source ]; then
    install -d -m 0700 -o root -g root "$APP_DIR/src" "$APP_DIR/src/Dest"
    rm -f "$APP_DIR"/src/*.php "$APP_DIR"/src/Dest/*.php
    install -m 0600 -o root -g root "$SRC"/src/*.php "$APP_DIR/src/"
    install -m 0600 -o root -g root "$SRC"/src/Dest/*.php "$APP_DIR/src/Dest/"
fi
# The engine goes in under a temporary name and replaces the old one in one step (cron never runs half a file).
install -m 0600 -o root -g root "$SRC/bin/engine.php" "$APP_DIR/bin/engine.php.new"
mv -f "$APP_DIR/bin/engine.php.new" "$APP_DIR/bin/engine.php"
if [ "$LAYOUT" = single ]; then
    # Source files from an earlier install are no longer used (and would only expose the code).
    rm -rf "$APP_DIR/src"
fi

"$PHP" "$APP_DIR/bin/engine.php" check || die "The engine self-check failed."
"$PHP" "$APP_DIR/bin/engine.php" init
chmod 0700 "$ETC_DIR" "$DATA_DIR"
chmod 0600 "$ETC_DIR"/master.key "$ETC_DIR"/config.json
[ ! -f "$ETC_DIR/license.json" ] || chmod 0600 "$ETC_DIR/license.json"

# --- AdminBin (root side of the cPanel page) ---------------------------------------------
echo "Installing the AdminBin to $ADMINBIN_DIR"
install -d -m 0755 -o root -g root "$ADMINBIN_DIR"
sed "s#@PHP@#$PHP#" "$SRC/cpanel/adminbin/Backup" > "$ADMINBIN_DIR/Backup.new"
chown root:root "$ADMINBIN_DIR/Backup.new"
chmod 0700 "$ADMINBIN_DIR/Backup.new"
"$CPERL" -c "$ADMINBIN_DIR/Backup.new" >/dev/null 2>&1 || die "The AdminBin does not compile with cPanel's Perl."
mv -f "$ADMINBIN_DIR/Backup.new" "$ADMINBIN_DIR/Backup"
install -m 0644 -o root -g root "$SRC/cpanel/adminbin/Backup.conf" "$ADMINBIN_DIR/Backup.conf"

# --- UAPI module (user side) ---------------------------------------------------------------
echo "Installing the UAPI module"
install -m 0644 -o root -g root "$SRC/cpanel/uapi/GryphonBackup.pm" "$UAPI_FILE"
"$CPERL" -I/usr/local/cpanel -c "$UAPI_FILE" >/dev/null 2>&1 || die "The UAPI module does not compile with cPanel's Perl."

# --- Feature (WHM > Feature Manager) -------------------------------------------------------
install -d -m 0755 "$(dirname "$FEATURE_FILE")"
echo "gryphon_backup:Gryphon Backup" > "$FEATURE_FILE"
chmod 0644 "$FEATURE_FILE"

# --- cPanel page ----------------------------------------------------------------------------
echo "Installing the cPanel page to $FRONT_DIR"
install -d -m 0755 -o root -g root "$FRONT_DIR"
install -m 0644 -o root -g root "$SRC"/cpanel/frontend/index.live.php "$SRC"/cpanel/frontend/app.js "$SRC"/cpanel/frontend/app.css "$FRONT_DIR/"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
cp "$SRC/cpanel/plugin/install.json" "$SRC/cpanel/plugin/gryphon_backup.svg" "$TMP/"
chmod 0644 "$TMP/install.json" "$TMP/gryphon_backup.svg"
tar -C "$TMP" -czf "$TMP/gryphon_backup.tar.gz" install.json gryphon_backup.svg
# A strict root umask (e.g. 077) makes install_plugin write menu and icon files cPanel cannot read.
( umask 022; /usr/local/cpanel/scripts/install_plugin "$TMP/gryphon_backup.tar.gz" --theme jupiter >/dev/null )

# --- Scheduler, log rotation ---------------------------------------------------------------
cat > "$CRON.tmp" <<CRONEOF
# Gryphon Backup: start scheduled backups (every 5 minutes).
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
HOME=/root
*/5 * * * * root $PHP $APP_DIR/bin/engine.php cron >/dev/null 2>&1
# License status (one small request; a suspension or unsuspension counts within a minute).
* * * * * root $PHP $APP_DIR/bin/engine.php license-tick >/dev/null 2>&1
CRONEOF
chmod 0644 "$CRON.tmp"
mv -f "$CRON.tmp" "$CRON"

cat > "$LOGROTATE" <<'LREOF'
/var/log/gryphon-backup.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    create 0600 root root
}
LREOF

touch /var/log/gryphon-backup.log
chmod 0600 /var/log/gryphon-backup.log

echo
echo "Installed. cPanel users now see 'Gryphon Backup' under Files."
echo
echo "Next steps:"
echo "  1. Google Drive, OneDrive, S3, Bunny and FTPS/SFTP work now."
echo "  2. To make it a paid extra, switch the feature 'Gryphon Backup' off in"
echo "     WHM > Feature Manager for the plans that should not have it."
echo "  3. BACK UP $ETC_DIR/master.key somewhere safe (not on this server)."
echo "  4. License status at any time: $PHP $APP_DIR/bin/engine.php license-status"

#!/bin/bash
# GenHost Reseller Manager: installer for cPanel & WHM servers.
# Run as root from the unpacked folder:  bash install.sh
# Running it again upgrades the code and keeps all data.
set -euo pipefail

APP_DIR=/usr/local/genhost-reseller
CGI_DIR=/usr/local/cpanel/whostmgr/docroot/cgi/genhost-reseller
DATA_DIR=/var/cpanel/genhost-reseller
BACKUP_DIR=/home/genhost-reseller-backups
HOOK=/usr/local/cpanel/3rdparty/bin/genhost-reseller-hook
CRON=/etc/cron.d/genhost-reseller
PHP=/usr/local/cpanel/3rdparty/bin/php
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

say()  { printf '  %s\n' "$*"; }
die()  { printf '\nERROR: %s\n\n' "$*" >&2; exit 1; }

echo
echo "GenHost Reseller Manager installer"
echo "----------------------------------"

[ "$(id -u)" -eq 0 ] || die "Run this as root."
[ -x /usr/local/cpanel/cpanel ] || die "cPanel & WHM is not installed on this server."
[ -x "$PHP" ] || die "cPanel's PHP ($PHP) was not found."
[ -x /usr/local/cpanel/bin/whmapi1 ] || die "whmapi1 was not found."
[ -x /usr/local/cpanel/bin/register_appconfig ] || die "register_appconfig was not found."
[ -x /usr/local/cpanel/bin/manage_hooks ] || die "manage_hooks was not found."
[ -d /etc/cron.d ] || die "/etc/cron.d was not found."
"$PHP" -r 'exit(PHP_VERSION_ID >= 70400 ? 0 : 1);' || die "cPanel's PHP is older than 7.4."
for f in src/bootstrap.php whm/app.cgi whm/index.cgi whm/frame.tmpl whm/genhost_reseller.conf hooks/genhost-reseller-hook bin/collect.php bin/jobs.php; do
    [ -f "$SRC/$f" ] || die "Missing $f. Run this script from the unpacked plugin folder."
done

if [ -d /usr/local/cpanel/whostmgr/docroot/cgi/whmreseller ]; then
    echo
    echo "  WARNING: the old deasoft WHMreseller plugin is still installed."
    echo "  Its hooks and cron jobs also act on resellers. Remove it first (see README.md,"
    echo "  'Removing the old WHMreseller'), and revoke its API token in WHM."
    echo
    read -r -p "  Continue anyway? [y/N] " ans || ans=n
    [ "${ans:-n}" = "y" ] || [ "${ans:-n}" = "Y" ] || die "Stopped. Nothing was changed."
fi

echo "Checking the code"
for f in "$SRC"/src/*.php "$SRC"/bin/*.php "$SRC"/whm/app.cgi "$SRC"/hooks/genhost-reseller-hook; do
    "$PHP" -l "$f" >/dev/null || die "PHP syntax error in $f"
done
say "OK"

echo "Installing the code to $APP_DIR"
install -d -m 0700 -o root -g root "$APP_DIR" "$APP_DIR/src" "$APP_DIR/bin"
rm -f "$APP_DIR"/src/*.php "$APP_DIR"/bin/*.php
install -m 0600 -o root -g root "$SRC"/src/*.php "$APP_DIR/src/"
install -m 0600 -o root -g root "$SRC"/bin/*.php "$APP_DIR/bin/"

echo "Installing the WHM pages to $CGI_DIR"
install -d -m 0755 -o root -g root "$CGI_DIR"
install -m 0755 -o root -g root "$SRC/whm/app.cgi"   "$CGI_DIR/app.cgi"
install -m 0755 -o root -g root "$SRC/whm/index.cgi" "$CGI_DIR/index.cgi"
install -m 0644 -o root -g root "$SRC/whm/frame.tmpl" "$CGI_DIR/frame.tmpl"

echo "Preparing the data folder $DATA_DIR"
install -d -m 0700 -o root -g root "$DATA_DIR" "$DATA_DIR/backups" "$DATA_DIR/jobs" "$DATA_DIR/history" "$DATA_DIR/cache"
[ -L "$BACKUP_DIR" ] && die "$BACKUP_DIR is a symlink. Remove it and run the installer again."
install -d -m 0700 -o root -g root "$BACKUP_DIR"
if [ ! -s "$DATA_DIR/secret" ]; then
    (umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$DATA_DIR/secret")
fi
chmod 0600 "$DATA_DIR/secret"
chown -R root:root "$DATA_DIR"

echo "Registering with WHM"
/usr/local/cpanel/bin/register_appconfig "$SRC/whm/genhost_reseller.conf" >/dev/null
say "OK"

echo "Installing the WHM hooks (limit checks on account create, modify, remove, package change)"
install -m 0755 -o root -g root "$SRC/hooks/genhost-reseller-hook" "$HOOK"
/usr/local/cpanel/bin/manage_hooks delete script "$HOOK" >/dev/null 2>&1 || true
/usr/local/cpanel/bin/manage_hooks add script "$HOOK" >/dev/null || die "manage_hooks could not register $HOOK"
say "OK"

echo "Installing the background jobs ($CRON)"
cat > "$CRON.tmp" <<CRONEOF
# GenHost Reseller Manager: usage figures and charts every 15 minutes; backups, restores and transfers every minute.
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
*/15 * * * * root $PHP $APP_DIR/bin/collect.php >/dev/null 2>&1
* * * * * root $PHP $APP_DIR/bin/jobs.php >/dev/null 2>&1
CRONEOF
chmod 0644 "$CRON.tmp"
chown root:root "$CRON.tmp"
mv -f "$CRON.tmp" "$CRON"
say "OK"

echo "Collecting the first usage figures and writing the package settings"
"$PHP" "$APP_DIR/bin/collect.php" || say "The first collection failed; cron tries again in 15 minutes (see $DATA_DIR/error.log)."
say "OK"

VERSION=$(grep -o "VERSION *= *'[^']*'" "$SRC/src/Config.php" | sed "s/.*'\(.*\)'/\1/")
echo
echo "Installed GenHost Reseller Manager $VERSION."
echo "Open WHM as root and look for 'GenHost Reseller Manager' under Plugins."
echo "First steps: Settings (choose the ACL lists resellers may give), then create an Alpha or Master reseller."
echo

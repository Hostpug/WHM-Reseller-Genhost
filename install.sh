#!/bin/bash
# GenHost Reseller Manager: installer for cPanel & WHM servers.
# Run as root from the unpacked folder:  bash install.sh
# Running it again upgrades the code and keeps all data.
set -euo pipefail

APP_DIR=/usr/local/genhost-reseller
CGI_DIR=/usr/local/cpanel/whostmgr/docroot/cgi/genhost-reseller
DATA_DIR=/var/cpanel/genhost-reseller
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
"$PHP" -r 'exit(PHP_VERSION_ID >= 70400 ? 0 : 1);' || die "cPanel's PHP is older than 7.4."
for f in src/bootstrap.php whm/app.cgi whm/index.cgi whm/frame.tmpl whm/genhost_reseller.conf; do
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
for f in "$SRC"/src/*.php "$SRC"/whm/app.cgi; do
    "$PHP" -l "$f" >/dev/null || die "PHP syntax error in $f"
done
say "OK"

echo "Installing the code to $APP_DIR"
install -d -m 0700 -o root -g root "$APP_DIR" "$APP_DIR/src"
rm -f "$APP_DIR"/src/*.php
install -m 0600 -o root -g root "$SRC"/src/*.php "$APP_DIR/src/"

echo "Installing the WHM pages to $CGI_DIR"
install -d -m 0755 -o root -g root "$CGI_DIR"
install -m 0755 -o root -g root "$SRC/whm/app.cgi"   "$CGI_DIR/app.cgi"
install -m 0755 -o root -g root "$SRC/whm/index.cgi" "$CGI_DIR/index.cgi"
install -m 0644 -o root -g root "$SRC/whm/frame.tmpl" "$CGI_DIR/frame.tmpl"

echo "Preparing the data folder $DATA_DIR"
install -d -m 0700 -o root -g root "$DATA_DIR" "$DATA_DIR/backups"
if [ ! -s "$DATA_DIR/secret" ]; then
    (umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$DATA_DIR/secret")
fi
chmod 0600 "$DATA_DIR/secret"
chown -R root:root "$DATA_DIR"

echo "Registering with WHM"
/usr/local/cpanel/bin/register_appconfig "$SRC/whm/genhost_reseller.conf" >/dev/null
say "OK"

VERSION=$(grep -o "VERSION *= *'[^']*'" "$SRC/src/Config.php" | sed "s/.*'\(.*\)'/\1/")
echo
echo "Installed GenHost Reseller Manager $VERSION."
echo "Open WHM as root and look for 'GenHost Reseller Manager' under Plugins."
echo "First steps: Settings (choose the ACL lists resellers may give), then create an Alpha or Master reseller."
echo

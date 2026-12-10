#!/bin/bash
# GenHost Reseller Manager: uninstaller.
#   bash uninstall.sh          remove the plugin, keep its data
#   bash uninstall.sh --purge  also delete the data (hierarchy, settings, activity log)
#
# Resellers keep their WHM reseller rights, ACLs, limits and accounts either way.
# Only the Alpha/Master structure, which WHM itself does not know about, is lost on --purge.
set -euo pipefail

APP_DIR=/usr/local/genhost-reseller
CGI_DIR=/usr/local/cpanel/whostmgr/docroot/cgi/genhost-reseller
DATA_DIR=/var/cpanel/genhost-reseller
BACKUP_DIR=/home/genhost-reseller-backups
HOOK=/usr/local/cpanel/3rdparty/bin/genhost-reseller-hook

[ "$(id -u)" -eq 0 ] || { echo "Run this as root." >&2; exit 1; }

if [ -x /usr/local/cpanel/bin/unregister_appconfig ]; then
    /usr/local/cpanel/bin/unregister_appconfig genhost_reseller >/dev/null 2>&1 || true
fi
if [ -x /usr/local/cpanel/bin/manage_hooks ] && [ -e "$HOOK" ]; then
    /usr/local/cpanel/bin/manage_hooks delete script "$HOOK" >/dev/null 2>&1 || true
fi
rm -f "$HOOK" /etc/cron.d/genhost-reseller
rm -f /var/cpanel/packages/extensions/genhost_reseller /var/cpanel/packages/extensions/genhost_reseller.tt2
rm -rf "$CGI_DIR" "$APP_DIR"
echo "Removed the plugin, its WHM hooks, cron jobs and package settings."

if [ "${1:-}" = "--purge" ]; then
    rm -rf "$DATA_DIR" "$BACKUP_DIR"
    echo "Deleted $DATA_DIR and the account backups in $BACKUP_DIR."
else
    echo "Kept the data in $DATA_DIR and the backups in $BACKUP_DIR. Reinstalling picks them up again."
fi

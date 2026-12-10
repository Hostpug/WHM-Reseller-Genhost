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

[ "$(id -u)" -eq 0 ] || { echo "Run this as root." >&2; exit 1; }

if [ -x /usr/local/cpanel/bin/unregister_appconfig ]; then
    /usr/local/cpanel/bin/unregister_appconfig genhost_reseller >/dev/null 2>&1 || true
fi
rm -rf "$CGI_DIR" "$APP_DIR"
echo "Removed the plugin."

if [ "${1:-}" = "--purge" ]; then
    rm -rf "$DATA_DIR"
    echo "Deleted $DATA_DIR."
else
    echo "Kept the data in $DATA_DIR. Reinstalling picks it up again."
fi

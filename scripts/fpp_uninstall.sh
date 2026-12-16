#!/bin/bash
set -e
# FPP runs this as root before removing the plugin. A Reinstall (FPP_PLUGIN_REINSTALL=1) keeps the saved
# connection (address, access code, trusted names); any other uninstall removes it.
. "${FPPDIR:-/opt/fpp}/scripts/common"    # sets MEDIADIR
if [ "${FPP_PLUGIN_REINSTALL:-0}" != "1" ]; then
    rm -rf "${MEDIADIR:-/home/fpp/media}/plugindata/fpp-plugin-carolsync"
    echo "CarolSync plugin removed, with its saved connection."
else
    echo "CarolSync plugin reinstalling; its saved connection is kept."
fi

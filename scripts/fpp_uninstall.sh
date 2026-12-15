#!/bin/bash
# FPP runs this as root before removing the plugin. Removes the saved connection (address, token, trusted names) with it.
MEDIA="${MEDIADIR:-/home/fpp/media}"
rm -rf "${MEDIA}/plugindata/fpp-plugin-carolsync"
echo "CarolSync plugin removed, with its saved connection."

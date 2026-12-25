#!/bin/bash
# Runs when the plugin is removed. Leaves nothing behind outside the plugin folder: no key, no
# status file, no log, no process. Safe to run again.
# shellcheck source=common.sh
. "$(dirname "$0")/common.sh"

# Stop the poller first, so nothing is left running to recreate the files below.
/bin/bash "$PLUGIN_DIR/scripts/preStop.sh" || true
rm -rf "$DATA_DIR"
rm -f "$MEDIADIR/playlists/lighthunt-skip.json" "$MEDIADIR/playlists/lighthunt-skip.json.tmp"
# The status file lives in RAM when /dev/shm is there (see lh_status_path in lib/lighthunt.php).
rm -f "/dev/shm/$PLUGIN_NAME-status.json"
rm -f "/dev/shm/$PLUGIN_NAME-status.json.support.json" "/dev/shm/$PLUGIN_NAME-status.json.matrix-live.json" "/dev/shm/$PLUGIN_NAME-status.json.matrix-lease.json"
rm -f "$LOG_FILE"
exit 0

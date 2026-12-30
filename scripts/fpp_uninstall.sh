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
rm -f "/dev/shm/$PLUGIN_NAME-status.json.support.json" "/dev/shm/$PLUGIN_NAME-status.json.matrix-live.json" "/dev/shm/$PLUGIN_NAME-status.json.matrix-lease.json" "/dev/shm/$PLUGIN_NAME-status.json.audio-live.json" "/dev/shm/$PLUGIN_NAME-status.json.round.json" "/dev/shm/$PLUGIN_NAME-status.json.lights-live.json"
rm -f "/dev/shm/lighthunt-prepare-next.json" "/dev/shm/lighthunt-vote-next.json"
rm -f "$LOG_FILE"
# Shout-out clips, their playlists and light files (lib/shoutout.php). The owner's own LightHunt-Talk- sequences stay.
rm -f "$MEDIADIR"/music/lighthunt-say-* "$MEDIADIR"/playlists/lighthunt-say-* "$MEDIADIR"/sequences/lighthunt-say-* "$MEDIADIR"/sequences/lighthunt-glow.fseq* "$MEDIADIR"/sequences/lighthunt-dark.fseq*
exit 0

#!/bin/sh
# Leaves a note for the poller, which sends it to Light Hunt within about 5 seconds.
# Falcon Player stands still until a command's script ends, so nothing here may wait for the network.
DIR="${MEDIADIR:-/home/fpp/media}/plugindata/lighthunt-fpp-plugin"
[ -d "$DIR" ] || exit 0
# A button someone leans on, or a poller that is off, must not fill the SD card. Requests are counted apart, so they never
# crowd out a scheduled "Voting off".
KIND=order; MOST=20
[ "$1" = request ] && KIND=request && MOST=5
[ "$(ls "$DIR" | grep -c "^command-.*-$KIND\$")" -lt "$MOST" ] || exit 0
NOTE="$DIR/command-$(date +%s%N)-$$-$KIND"
printf '%s\n%s\n' "$1" "$2" > "$NOTE.tmp" && chmod 644 "$NOTE.tmp" && mv "$NOTE.tmp" "$NOTE"

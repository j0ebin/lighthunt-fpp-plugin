# Light Hunt for Falcon Player

Shows the song your Falcon Player (FPP) show is playing on your display page at [lightshunt.com](https://lightshunt.com). Visitors see the title, the artist and the time left. Unless you turn on song voting, the plugin only reads what is playing and never controls your show.

This folder is laid out as the root of an FPP plugin repository (`lighthunt-fpp-plugin`).

## Supported versions

FPP 7 and later. `pluginInfo.json` lists FPP 7.0 and up, so Plugin Manager marks FPP 6 and earlier as incompatible. It runs on the PHP and curl that FPP ships (PHP 7.4 through 8.x), with no extra packages.

Tested on FPP 7.5, 8.5, 9.5, 10.2 and the 10.x nightly. Later versions should work but are untested.

FPP 7, 8 and 9 installs follow the `fpp7`, `fpp8` and `fpp9` branches. Each gets only commits tested on that FPP version, so pressing **Update** on an older FPP never pulls in a change made for FPP 10. FPP 10 and later follow `main`.

## Install

1. In FPP, open **Content Setup > Plugin Manager**.
2. Find **Light Hunt - Now Playing** and select **Install**.
3. Open **Status/Control > Light Hunt**.

## Pair

1. Select **Get a pairing code**. The page shows 6 digits.
2. Sign in to Light Hunt as the owner of your display and open the link under the code (`https://lightshunt.com/relay/pair?code=...`). Or open your display page in edit mode and type the code under **Show what's playing**.
3. Confirm. The plugin page updates by itself and shows the display name, the song, when it last reported, and how many people looked at your page in the last 5 minutes.

A display has one sender at a time. Pairing a new FPP, or the Windows Relay for Light-O-Rama, replaces the old one.

## Song voting (off by default)

Visitors pick the next song on your display page, and FPP plays it next. It needs two switches: **Let visitors pick the next song** on the plugin page, and song voting in Show tools on lightshunt.com. Both start off.

While both are on, the poller:

1. Sends the main section of the running playlist to `POST /api/relay/vote/catalog` when the playlist changes and every 10 minutes: one row per sequence or media entry, `{ "name": "Wizards in Winter.fseq", "media": "Wizards in Winter.mp3" }`. Pauses, scripts, commands, sub-playlists and the lead-in and lead-out are left out.
2. Opens a round (`POST /api/relay/vote/round`) once a song of 60 seconds or more is playing with over 30 seconds left.
3. Claims the winner (`POST /api/relay/vote/claim`) with 20 seconds left.
4. Runs FPP's own `Insert Playlist After Current` command for that one entry (`POST /api/command`, args `[playlist, n, n, "false"]`). If the winner already plays next, it inserts nothing. The playing song is never cut off.
5. Reports `queued`, `rejected` or `missing`, then `played` or `not_played` when the next song starts (`POST /api/relay/vote/result`). No answer from FPP to the insert counts as `queued`, since FPP may have taken it; what plays next settles it.

If the owner bound a short intro to the song in Show tools, the claim reply carries it: the plugin queues the intro, then queues the song as soon as the intro starts (so it plays right after the intro), and reports `played` when the song starts. It polls every second while an intro waits to start. If the intro is not in the playlist or FPP refuses it, the song plays alone. A poller restart during an intro drops the song that should have followed it.

It skips shuffled playlists: FPP 10 says so in its status, FPP 7, 8 and 9 only in the playlist file, so the plugin reads both. These are the same endpoints the Light-O-Rama Relay uses. The plugin page shows the state: off, waiting for Light Hunt, shuffled, turn it on in Show tools, paused, or live. Turning the switch off stops it within one poll; unpairing also removes the switch file `voting.json`.

## Show doctor

The **Show doctor** tab answers "is the show ready for tonight?" with five checks, each ok, look or fix:

| id | Checks | Fails when |
|---|---|---|
| `controller_unreachable` | pings each unicast address in `config/co-universes.json` (types 0 and 2 are multicast or broadcast and are skipped) | a controller does not answer |
| `sequence_exceeds_outputs` | the channel count in each scheduled `.fseq` header against the highest channel the enabled outputs send (`co-universes`, `co-pixelStrings`, `co-bbbStrings`, `co-other`, `channeloutputs`) | warns when a sequence is bigger |
| `missing_file` | each sequence and audio or video file in the scheduled playlists and their sub-playlists, and the sub-playlists themselves | a file is not on the player |
| `nothing_tonight` | fppd's `/api/fppd/schedule` | warns when nothing runs tonight; fails when tonight's playlist has no songs |
| `pi_health` | under-voltage and throttling (`get_throttled`), disk use, CPU temperature, `timedatectl` clock sync | fails on under-voltage now or a disk 98% full; warns on the rest |

Results are saved to `doctor-results.json`. While paired, with **Send a summary to Light Hunt** on (the default), the poller posts a summary to `POST /api/relay/doctor` (pairing key as a Bearer token) once a night, 30 minutes before tonight's first scheduled start, and the page posts one after each **Run again**:

```json
{ "checkedAt": "2026-12-01T00:58:00+00:00",
  "results": [ { "id": "controller_unreachable", "status": "fail", "count": 1, "models": ["Garage F16"] } ] }
```

`models` holds up to 20 names, with any IP address removed. No IP address leaves the player. A 404 from Light Hunt is logged once and the checks keep running.

Below the five checks, **Channel layout** runs Light Hunt's web Show doctor (`src/lib/showDoctor/`) in the browser on the models xLights uploads to `config/model-overlays.json` and the same output files: two props on the same channels, props past the last channel, a universe used twice over multicast, and E1.31 and DDP sent to one address. The page reads the files through `GET doctordesign`; nothing from this part is saved or sent. The engine is bundled into `js/showdoctor.js` with `npm run build:fpp-doctor` from the website repo, and a test there fails when the committed file is out of date.

## Unpair and uninstall

- **Unpair** on the plugin page removes the key from this player. To also end the link on Light Hunt, press **Unpair** under **Show what's playing** on your display page. If you unpair there first, the plugin notices within 30 seconds and offers to pair again.
- **Uninstall** in Plugin Manager stops the poller and removes the key, the status file and the log from this player.

## What it sends

Only after you pair. Every 5 seconds the plugin reads `http://127.0.0.1/api/fppd/status` on the player. It posts to `https://lightshunt.com/api/now-playing` when the song changes, when a song starts over, and at least every 20 seconds. This is the whole payload:

```json
{
  "source": "fpp",
  "state": "playing",
  "name": "Carol of the Bells.fseq",
  "mediaFilename": "Carol of the Bells.mp3",
  "mediaTitle": "Carol of the Bells",
  "mediaArtist": "Mannheim Steamroller",
  "remaining": 134,
  "duration": 212,
  "showName": "Christmas Show",
  "upNext": [
    { "name": "Wizards in Winter.fseq", "mediaFilename": "Wizards in Winter.mp3", "mediaTitle": "Wizards in Winter", "mediaArtist": "Trans-Siberian Orchestra" }
  ],
  "relayVersion": "0.6.0"
}
```

- `state` is `playing`, `between` (paused, or running a script or pause) or `off`. When it is `off` or `between`, the song fields are left out.
- `mediaTitle` and `mediaArtist` come from the audio file's tags, read once per file through FPP's own `/api/media/<file>/meta`. They are left out when the file has none.
- `showName` is the name of the running playlist.
- `upNext` lists up to 3 songs that come next in that playlist, read from FPP's own `/api/playlist/<name>?mergeSubs=1` at most once a minute. Each has the sequence and/or audio file name and, when the audio file has them, its title and artist tags. It walks forward from FPP's current position, skips pauses, scripts and commands, loops the main section when the playlist repeats, and is left out for shuffled playlists or when the playlist on disk doesn't match what FPP is running.
- `relayVersion` is the plugin version. The pairing step sends the plugin version too, then the code check. The now-playing report does not include the FPP version.

Everything above, the playlist name included, appears on your public Light Hunt display page. Nothing else leaves the player: no sequences, audio files, network settings, location or passwords. Light Hunt sends back only `{ "ok": true, "viewers": 3 }`, plus `"voting": true` or `"votingPaused": true` when song voting is on in Show tools.

### Feedback

The **Send feedback** card on the plugin page posts to `https://lightshunt.com/api/feedback/report`, **only when you press Send**. Pairing is not needed. The body is built on the player, never by the browser:

```json
{
  "source": "fpp",
  "message": "What you typed",
  "email": "only if you typed one",
  "context": {
    "pluginVersion": "0.7.0",
    "fppVersion": "10.2",
    "fppBranch": "master",
    "phpVersion": "8.2.12",
    "lastResult": "ok",
    "lastReason": "only when a send failed",
    "lastReportAt": "2026-10-26T20:15:00+00:00",
    "paired": true,
    "log": "only if you tick Include recent log lines"
  }
}
```

- This is where the FPP version and branch are sent. The now-playing report never includes them.
- `log` is the last 20 lines of the plugin log, redacted before sending: home folder names become `<user>` (`/home/<name>`, `C:\Users\<name>`), IPv4 addresses become `<ip>`, `lhr_` keys become `<key>`. It is left out unless you tick the box, and **Show what's sent** shows it first. If the web user cannot read the log, it is left out silently.
- When paired, the pairing key goes in the `Authorization` header (not the body) so Light Hunt can tell which display wrote. When not paired, the card asks for an optional email for a reply.
- The server rejects messages under 5 or over 2000 characters, and limits reports per hour; the card shows "Too many reports, try again later."

On the player, the key lives in `plugindata/lighthunt-fpp-plugin/config.json` (mode 0600). The one log is `plugin-lighthunt-fpp-plugin.log`; it never holds the key.

## How it works

- `lighthunt-daemon.php` is a small PHP process started by `scripts/postStart.sh` and stopped by `scripts/preStop.sh`. It runs apart from `fppd`, so a slow network can never hold up your show. Until you pair it, it only waits.
- The poller always runs as the media folder's owner (`fpp`), whether `postStart.sh` or the plugin page started it. `preStop.sh`, `fpp_uninstall.sh` and an update find it by its command line, so no copy is missed. While `fppd` is stopped the plugin page does not restart it, and the poller never creates the data folder (only `fpp_install.sh` and `start.sh` run as root do), so nothing comes back after an uninstall.
- Failed sends retry after 5, 10, 20, 40, then 60 seconds, each wait spread by up to 20% so many players do not retry in step. A `429` waits for `Retry-After` (at most 10 minutes). A `401` (unpaired on Light Hunt) stops sending until you pair again.
- A send counts only when Light Hunt answers `200` with `{ "ok": true }`. A bare `200` (a proxy or a login page) shows as a problem, not as Live.
- Every interval uses a monotonic clock (`hrtime`), so a Pi that steps its clock when NTP first answers keeps its heartbeat. Wall time is used only for what the page shows.
- A song that starts over (a one-song loop, or the same song twice) is reported at once: `seconds_played` dropping by more than 5 counts as a restart.
- The plugin sends nothing, and says why on its page, in two cases. **Multisync remote:** `mode_name` is `remote` in `/api/fppd/status`, so pair the master instead. **Copied SD card:** the `uuid` in the status (FPP's hardware id; on a Pi it comes from the board) differs from the one stored at pairing. Players paired before 0.4.1 pin the first id they see.
- A timeout or 5xx from FPP's tag lookup is not remembered as "no tags"; it is tried again after a minute. Only a 200 or a 404 is cached.
- `status.json` is rewritten every few seconds, so it lives in RAM (`/dev/shm/lighthunt-fpp-plugin-status.json`) when `/dev/shm` exists, and in the data folder when it does not.
- `lib/lighthunt.php` (namespace `LightHunt`, so it cannot clash with FPP or other plugins) holds the mapping from FPP's status to the report (`lh_build_report`) and the poll loop (`lh_tick`).
- `api.php` serves the page's endpoints at `/api/plugin/lighthunt-fpp-plugin/`. The browser never sees the key or the pairing secret. If the card cannot save the key at the end of pairing, the code stays valid and the key waits in `pending.json` (Light Hunt hands it out once), so the next check saves it. `status` is a read-only GET; `ensure` (a POST the page calls when it opens) starts the poller if the player is paired and fppd is running; `pairstart` is refused while the player is already paired, so press Unpair first.
- `status.php`, `about.php` and `menu.inc` are the pages.

## Tests

No framework. With Docker:

```sh
docker run --rm -v "$PWD":/p php:7.4-cli sh -c 'cd /p && php tests/run.php'
docker run --rm -v "$PWD":/p php:8.4-cli sh -c 'cd /p && php tests/run.php'
```

`tests/fixtures/` holds `/api/fppd/status` shapes written from FPP's source (`Playlist::GetCurrentStatus`, `GetCurrentFPPDStatus`).

To try it without touching lightshunt.com, set the `LIGHTHUNT_BASE_URL` environment variable (for example `LIGHTHUNT_BASE_URL=http://192.168.1.20:3055 php lighthunt-daemon.php`) and point it at a local stand-in server. The poller and the plugin pages only read it from their own environment, so it is for development, not for a running player.

## License

MIT, see `LICENSE`.

Light Hunt is not part of the Falcon Player project and is not endorsed by it. Falcon Player and FPP belong to their authors.

# Light Hunt for Falcon Player

Shows the song your Falcon Player (FPP) show is playing on your display page at [lightshunt.com](https://lightshunt.com). Visitors see the title, the artist and the time left. Voting, the Tune To sign and announcements start off.

This folder is laid out as the root of an FPP plugin repository (`lighthunt-fpp-plugin`).

## Supported versions

FPP 7 and later. `pluginInfo.json` lists FPP 7.0 and up, so Plugin Manager marks FPP 6 and earlier as incompatible. It runs on the PHP and curl that FPP ships (PHP 7.4 through 8.x), with no extra packages.

Earlier releases ran on FPP 7.5, 8.5, 9.5, 10.2 and the 10.x nightly. We tested the 1.0.0 candidate on a Pi 4 running FPP 10.2 with virtual 64 × 16 and 128 × 32 RGB models. Earlier versions keep their existing release pins.

FPP 7, 8 and 9 installs follow the `fpp7`, `fpp8` and `fpp9` branches. Each gets only commits tested on that FPP version, so pressing **Update** on an older FPP never pulls in a change made for FPP 10. FPP 10 and later follow `main`.

## Install

1. In FPP, open **Content Setup > Plugin Manager**.
2. Find **Light Hunt - Now Playing** and select **Install**.
3. Open **Status/Control > Light Hunt**.

## Show-season freeze and opt-in beta

During the Christmas show season (November 15 to January 6), `main` receives only urgent bug or security fixes so live shows stay undisturbed. Upcoming features (such as **Vote-only playlists** in `1.3.0-beta.1` on FPP 10) ship on the opt-in `beta` branch.

To opt in on FPP 10 while your show is idle, use **Install Plugin by URL** in Plugin Manager with `https://raw.githubusercontent.com/j0ebin/lighthunt-fpp-plugin/beta/pluginInfo.json`, or switch branches in `/home/fpp/media/plugins/lighthunt-fpp-plugin` (`git fetch origin beta && git checkout beta`) and restart FPPD. Your pairing key and settings stay intact.

## Pair

1. Select **Get a pairing code**. The page shows 6 digits.
2. Sign in to Light Hunt as the owner of your display and open the link under the code (`https://lightshunt.com/relay/pair?code=...`). Or open your display page in edit mode and type the code under **Show what's playing**.
3. Confirm. The plugin page updates by itself and shows the display name, the song, when it last reported, and how many people looked at your page in the last 5 minutes.

A display has one sender at a time. Pairing a new FPP, or the Windows Relay for Light-O-Rama, replaces the old one.

## Only count my show (off by default)

For shows that use Remote Falcon or no voting: **Only count my show in Light Show Stats** on the Overview tab. It can be set before or after pairing, and unpairing keeps it.

While it is on:

- Each now-playing report carries `"statsOnly": true` and no `upNext`. Light Hunt counts it and never shows it. The first report is `"state": "off"` with no song. Songs go only while Light Hunt answers `"statsOnly": true`; otherwise the page says Waiting and the player asks again in an hour. If your Light Hunt page is linked to Remote Falcon, the song and voting from there still show.
- Once a day, and when the switch goes on, the poller posts `POST /api/relay/hardware` (pairing key as a Bearer token):

```json
{ "pixels": 4210, "outputs": 12,
  "controllers": [ { "type": "E1.31", "count": 2 }, { "type": "Pixel strings", "count": 1 } ] }
```

  `lib/stats.php` counts these from `config/co-universes.json`, `co-pixelStrings.json`, `co-bbbStrings.json`, `co-other.json` and `channeloutputs.json`. `pixels` is the pixels on string ports plus network and LED panel channels divided by 3. `outputs` is string ports with pixels on them, plus network output rows, LED panel and serial outputs. Types are `E1.31`, `ArtNet`, `DDP`, `KiNet`, `Twinkly`, `Pixel strings`, `LED panels` and `Serial`. Addresses are read only to count controllers apart and are never sent. If a file is there but unreadable, or nothing is set up, nothing is sent.
- Voting, the song names it uses, phone audio, visitor lights, Tune To, announcements, automatic thanks, schedule sync and the Show doctor summary are off. Their settings files are untouched, so turning the switch off restores them. Counting then stops until Light Hunt tells you it counts shows like yours.

## Song voting (one switch, in Show tools)

Visitors pick the next song on your display page, and FPP plays it next. It needs one switch: song voting in Show tools on lightshunt.com. Once paired, the plugin sends the song names of the running playlist, or with nothing running of tonight's first scheduled one (`lh_vote_catalog`), also while voting is off there. The switch on the Voting tab is on from pairing and is the owner's way to say no on the player: off, no names are sent and no pick is played. A player updated from an older version keeps what it had: on stays on, off stays off, and one that never pressed the switch is held (names go out, no pick is played) until Light Hunt has once answered that voting is off, or the owner presses the switch (`lh_voting_migrate`, `tests/one-switch.php`). A playlist without a single sound file (static lights before the show) leaves the show's list alone when it has fewer than three different sequences. Three or more count as a show, sound files or not. A poller that starts again in the middle of a song (an update, a crash) takes the open ballot over, so its votes stay. A song of exactly one minute, which FPP reads as 59 seconds, gets a ballot.

While voting is on in Show tools, the poller:

1. Sends the main section of the running playlist to `POST /api/relay/vote/catalog` when the playlist changes and every 10 minutes: one row per sequence or media entry, `{ "name": "Wizards in Winter.fseq", "media": "Wizards in Winter.mp3" }`. Pauses, scripts, commands, sub-playlists and the lead-in and lead-out are left out.
2. Opens a round (`POST /api/relay/vote/round`) once a song of 60 seconds or more is playing with over 30 seconds left.
3. Claims the winner (`POST /api/relay/vote/claim`) with 20 seconds left.
4. Runs FPP's own `Insert Playlist After Current` command for that one entry (`POST /api/command`, args `[playlist, n, n, "false"]`). If the winner already plays next, it inserts nothing. The playing song is never cut off.
5. Reports `queued`, `rejected` or `missing`, then `played` or `not_played` when the next song starts (`POST /api/relay/vote/result`). No answer from FPP to the insert counts as `queued`, since FPP may have taken it; what plays next settles it.

If the owner bound a short intro to the song in Show tools, the claim reply carries it: the plugin queues the intro, then queues the song as soon as the intro starts (so it plays right after the intro), and reports `played` when the song starts. It polls every second while an intro waits to start. If the intro is not in the playlist or FPP refuses it, the song plays alone. If the poller restarts, it checks the pending song against this pairing, player, boot, playlist and intro. It can resume a pending handoff for up to ten minutes on a player with a known hardware ID. When an insert may already have reached FPP, the poller watches playback instead of sending it again.

It skips shuffled playlists: FPP 10 says so in its status, FPP 7, 8 and 9 only in the playlist file, so the plugin reads both. These are the same endpoints the Light-O-Rama Relay uses. The Voting tab shows when visitors can vote or request songs. Turning off voting stops new rounds. If an intro has already been queued, the plugin finishes that pick.

**Overview** shows the title from the display page and hides the playlist prediction while a ballot can change it. A queued winner takes precedence. The plugin waits for a second reading of the song length and a matching ballot before showing **Ballot open**. An invitation lasts at most 25 seconds without a refresh. A ballot invitation also ends at the local claim cutoff. Older servers can still run voting without confirming an open ballot on this page.

### On a schedule, or from a button

Falcon Player lists two commands from this plugin after its next restart. Use them wherever FPP takes a command: the scheduler, a GPIO input, a playlist row.

- **Light Hunt - Voting**: voting on, voting off, view only on, view only off, or clear the line. On and off are the same as Resume and Pause in Show tools. They never turn on voting that the owner switched off there.
- **Light Hunt - Request Song**: asks for one song, for a button in the yard. It joins the visitors' line under the same rules. A button counts as one visitor for its song, so pressing it again while that song waits does nothing. It needs a show that takes requests, not votes.

FPP waits until a command's script ends, so the scripts (`commands/*.sh`) only leave a note in the data folder. The poller sends it to `POST /api/relay/vote/command` within about 5 seconds. While Light Hunt is out of reach, a voting command waits up to 12 hours and a request 2 minutes. The Voting tab shows the last command and what came of it.

### Vote-only playlist (optional)

Pick an unscheduled playlist under **Vote-only playlist (optional)** on the Voting tab to offer songs on Light Hunt ballots without adding them to your main rotation. The choice is saved as `voteOnlyPlaylist` in `voting.json` and cleared on unpair.

- The poller sends the main show's rows with `"source": "main"` and appends the vote-only playlist's main-section rows with `"source": "override"` and `"overridesComplete": true` to `POST /api/relay/vote/catalog`. Pauses, commands, scripts, disabled rows and sub-playlists are skipped.
- If reading the vote-only playlist fails, the poller sends `"overridesComplete": false` so existing vote-only songs on Light Hunt are not cleared by a brief read error, and retries after a minute. Clearing the setting sends `"overridesComplete": true` with no override rows so old vote-only songs come off ballots cleanly.
- When a winning song is not in the running show playlist, the poller looks it up in the vote-only playlist and queues it with FPP's `Insert Playlist After Current` command, including bound intros and shout-outs. While an inserted vote-only song plays, the poller keeps the running show's playlist as the catalog source and resume point.
- Phone audio also scans the vote-only playlist's MP3 files when configured, and receives the upcoming vote-only song's audio filename as soon as it is queued.

### Don't repeat a picked song (off by default, FPP 10.2 and 10.3 only)

A pick plays early, and then once more when the playlist reaches it. With **Don't repeat a picked song** ticked, the show skips that second time if it comes within 30 minutes, once. Near the end of the song before it, the plugin inserts a playlist of one row, FPP's own `Start Playlist At Item` for the running show. On FPP 10.2 and 10.3 the show then moves on in place: no song is cut off, the playlist file stays as it is, and the schedule still ends the show on time. A pause before the skipped song goes with it. A command or script in the way is never skipped, and then the song plays. The song's own intro goes with it too.

FPP 10.4 and later handle that command differently: they stop the whole show and start it again at the chosen row. The show then counts as started by hand, and that night's LAST SONG sign, thank-you sign and closing announcement would not run. So on 10.4 and later the option does nothing, ticked or not, and the Voting tab says so. A picked song plays again when its own turn comes, as with the option off.

The plugin leaves the show alone when the playlist is shuffled, has three rows or fewer, holds a nested playlist, a row that is switched off or a "play once" row, or plays a set number of loops. It also does nothing while the show is stopping, in the last minute before the schedule stops it, while the show plays on top of another list, or until the show has started over once after the plugin itself started. After an internet outage a pick may play twice. A Stop pressed in the last two seconds before a skip can get lost, so press it again if the show goes on. FPP holds one inserted playlist at a time, so a skip or a pick can push out one you insert yourself with Insert Playlist After Current.

## Talking shout-outs (off by default)

A singing prop says a visitor's shout-out. It only happens on a show with shout-outs switched on. Under **Talking prop** on the Voting tab:

- **Find my singing props** reads the layout copy xLights keeps in each `.fseq` (xLights 2025.12+, FPP 9.3+), or an `xlights_rgbeffects.xml` the owner picks. The browser reads it.
- A prop can talk only if it may glow: 25 or more color pixels on xLights' own list. Ticked faces are saved in `talking-faces.json`. Nothing is ticked to start.
- For each clip with a mouth track, `lib/faces.php` writes `sequences/lighthunt-say-<id>.fseq`, as wide as the song before it, with 0 on every channel that is not a ticked face or a ticked glow light.
- A `sequences/LightHunt-Talk-<phrase>.fseq` the owner rendered and uploaded plays instead. The plugin only reads it.
- If no light file can be written, the clip is skipped and the winning song plays alone.

## Tune To matrix sign

Live output requires FPP 10.2 in player mode. Other players can preview layouts. Show tools on lightshunt.com also offers a QR image as a PNG.

1. In FPP, reserve one rectangular RGB Channel overlay model for the sign. Use a simple name such as Yard Sign. The limit is 65,536 pixels and 1,024 per side. Keep its channels out of your sequences. Stop any other renderer and disable its overlay before assigning the model. FPP has no exclusive lock for a renderer.
2. Pair the player. Open **Tune To**, select the model and enter the station from 87.5 to 108.0 MHz. Choose a station, text, QR or split layout. A 64 × 16 panel fits text. Most display codes need at least 29 pixels on both axes, and long IDs need 33. The split layout also needs room for the station.
3. Preview example scenes. The preview and panel use the same RGB buffer. The QR stays in place at an integer scale with a two-module white border. Check the displayed destination before enabling the sign.
4. Confirm the model is dedicated. **Test for 15 seconds** lights the panel with the station or QR layout, then releases it. Check the colors, orientation and QR from a parked car at night. **Enable sign** saves the selected messages and starts live updates.
5. **Release sign** clears and disables the overlay. Use it before changing models, downgrading or giving the panel to another plugin. If FPP or another renderer has changed the pixels, check the overlay in FPP and disable it there before trying again.

The sign uses the display name from pairing. It can show song titles, the next song, the winner, intermission and current voting or request prompts. Long names are shortened. A show with shout-outs can also show a visitor's first name while its clip plays, off until **Shout-out name** is ticked, and never shortened. The poller starts a separate PHP renderer for the sign. It reads local status every second and writes only changed frames. An expired invitation disappears. Offline or stale reports leave the station alone. Unpairing clears the sign settings. Show doctor checks fit, assignment and report freshness locally.

Anyone who can use the FPP web interface can test, enable or release the sign. The model, station and sign assignments stay on the player. New matrix codes open `/Q/` on Light Hunt. Show tools counts those scans separately. Older `/S/` links still work and combine older matrix and printed signs.

In **Show hours**, choose **Follow playback and the local FPP schedule**. The default windows start 15 minutes before a show and end five minutes after playback stops. Choose 0 to skip a window or up to 120 minutes for each. The sign uses the next scheduled start when known, follows playback through breaks and the last song, then thanks visitors and releases the model. Manual playlists follow playback alone. The optional blackout releases the sign between two times on the player clock, even across midnight. These settings work with website schedule sync off.

## Announcements

1. On a paired main player running FPP 9 or later, configure recordings in [Announcement Assistant](https://github.com/focusedonsound/fpp-AnnouncementAssistant). Install it separately if needed. Light Hunt does not install audio software or change the mixer.
2. Open **Announcements** in Light Hunt. Refresh slots, enable announcements, assign Welcome, Reminder, Parking, Thank you or Closing, then save.
3. Choose a Play button and confirm. Test before visitors arrive. This plays through the show output. Anyone who can open FPP's web interface can enable this feature and request a recording.

The player requests a slot through FPP's local Play command. A successful request cannot confirm audible playback. Announcement Assistant can skip a busy slot or delay it. Choose its Ignore setting for messages that should never wait. Light Hunt accepts one manual request at a time, waits at least five seconds between attempts and never retries a timeout automatically. Refresh and save again after changing slot names. Unpairing clears the local assignments and pending song recovery.

### Automatic requests in 1.0.0

Download your Display Voices MP3 or WAV and put it on the player. Assign it to a normal priority slot in Announcement Assistant. Choose Ignore when busy and test the slot before enabling **Run automatic announcements**. A separate PHP worker handles requests. Select each rule you want.

- Welcome and Closing each run at most once per scheduled show. Keep deadline-sensitive messages such as “Vote now” on the sign or play them manually.
- Reminders default to every 15 minutes. Set per-show limits, a cooldown between requests and quiet hours on the player clock. Quiet hours can cross midnight. Manual buttons remain available.
- Automatic thanks requires a confirmed paid Light Hunt display tip. The player reports whether it accepts notices. Each notice expires within a minute and identifies a tip by a temporary ID. Several tips can share one thank-you. No donor name or amount reaches FPP. Use manual thanks for cash, charity gifts and other apps.

The Announcements tab counts requests by night, from local noon to noon, for the last seven nights. Counts do not prove that anyone heard audio. The player keeps settings, request counts and recent event hashes locally in its plugin data folder. Unpairing clears this history.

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
- Before a downgrade, turn off automatic requests, release the sign and verify the overlay is inactive. Restore the previous tested plugin for your FPP version. Check pairing and voting before starting a show.
- **Uninstall** in Plugin Manager stops the workers and removes the key, local history, plugin settings, status file and log. Announcement Assistant keeps its own recordings.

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
  "relayVersion": "1.2.0",
  "fppVersion": "10.2"
}
```

- `state` is `playing`, `between` (paused, or running a script or pause) or `off`. When it is `off` or `between`, the song fields are left out.
- `mediaTitle` and `mediaArtist` come from the audio file's tags, read once per file through FPP's own `/api/media/<file>/meta`. They are left out when the file has none.
- `showName` is the name of the running playlist.
- `upNext` lists up to 3 songs that come next in that playlist, read from FPP's own `/api/playlist/<name>?mergeSubs=1` at most once a minute. Each has the sequence and/or audio file name and, when the audio file has them, its title and artist tags. It walks forward from FPP's current position, skips pauses, scripts and commands, loops the main section when the playlist repeats, and is left out for shuffled playlists or when the playlist on disk doesn't match what FPP is running.
- `relayVersion` is the plugin version. The pairing step sends the plugin version too, then the code check. The now-playing report also carries `fppVersion`, the Falcon Player version, so Show tools can tell Falcon Player 7 from 8 and later (phone audio needs 8).

Public song details, timing and the playlist name appear on your display page. The report includes `supportVersion` (1 to accept tip notices, otherwise 0). It excludes sequences, audio files, network settings, location and passwords (sound files leave the player only through Phone audio, below, after the owner turns it on in Show tools on lightshunt.com). Light Hunt replies with the viewer count, the public song details when available and voting flags. When voting is enabled on this player it sends `audienceVersion: 1` to request the current visitor action, its expiry and the queued song title. No announcement choices or recordings leave FPP.

### Phone audio

Off until the owner accepts the terms and turns it on in Show tools. The player never starts it: the answer to `POST /api/relay/audio/clock` carries `send: true` while that switch is on, and anything else means send none and stop. Until then the `clock` process asks every 15 minutes, every minute once the answer carries `open: true` (phone audio is open for the show, switched on or not), and at once when the owner presses the button on the Phone audio tab. The tab shows only with `open`, or when it is on or stopped on this player. FPP 7 is told apart by a status without `version` and is never asked or sent from. After an upload, `done` is asked up to three times with the same id. A playlist FPP can't read leaves the pass open. A song answered 409 `removed` is never offered again. An upload address must be `https` and not on the player or the home network. A songs job that can't save its result (a full or read-only card) doesn't begin, and the poller waits 5 minutes, then 10, up to 6 hours. Needs FPP 8 or newer, because FPP 7 reports a song's position only in whole seconds. Two processes of their own (`audio-run.php`) do the work, never the poller:

- `songs` asks `POST /api/relay/audio/song` with `{name, sha256, bytes, durationMs, type}` for each MP3 (up to 20 MB and 10 minutes) in the scheduled, running and optional vote-only playlists, uploads the ones Light Hunt lacks to the `https` address it names (without the pairing key), then calls `/api/relay/audio/song/done`. It runs at the lowest priority and at 64 KB/s while the show plays. A show that starts during a fast upload ends that upload, and the file goes again at 64 KB/s. Two files with the same name in different folders are one song to Light Hunt, so the second is skipped with a line on the tab. When Light Hunt can't be reached the pass stays open and starts again after 5 minutes, then 10, up to 6 hours. A new press of the button never waits.
- `clock` posts `{state, name, instance, startedAt, errorMs, next}` to `POST /api/relay/audio/clock` at every start, change and stop and every 4 to 5 seconds while a song plays. A stop names the play that stopped, unless the last report about it got no clear answer, and no `next` is named during the show's last song. `errorMs` is an estimate of how far off the start may be, not a limit. With nothing playing, a show with phone audio on repeats its stop every 7 minutes, so a switch-off in Show tools is heard in daylight too. When the process ends during a song it sends one last stop. `startedAt` is in Light Hunt's time, worked out from round trips, so the player's own date and time don't matter. Shout-out clips are never named.

In 1.2.0, `clock` adds four timing improvements so phones stay tight to the lights without adding work to `fppd`:

- **Native MultiSync UDP fast-wake.** `audio-run.php` listens on FPP's MultiSync UDP port (`32320`) with `SO_REUSEADDR` and `SO_REUSEPORT` (`lib/multisync.php`). Media start, stop and sync packets wake `clock` in under 5 ms instead of waiting for the next status poll. If sockets are unavailable or the port cannot be bound, `clock` falls back automatically to polling `/api/fppd/status` over HTTP.
- **HTTP/2 keep-alive.** `lh_audio_http()` reuses persistent curl handles with `CURL_HTTP_VERSION_2TLS`, `TCP_NODELAY` and TCP keep-alive enabled. Skipping repeated TLS handshakes cuts round-trip noise on clock reports.
- **2-parameter clock-skew tracking.** Once at least 8 low-RTT samples span 60 seconds or more, `lh_audio_skew_update()` tracks both the clock offset and linear skew rate (clamped to +/- 5000 ppm) along with a bounded drift estimate. This keeps `startedAt` steady on boards whose crystal drifts, and resets if the clock jumps.
- **Instant `/dev/shm` next-song handoff bus.** When the poller queues or clears an upcoming song or shout-out clip, `lh_vote_next_write()` writes `/dev/shm/lighthunt-vote-next.json` atomically in RAM (or in the plugin data folder where `/dev/shm` is missing). `clock` prefers that file whenever it is newer than `status.json` and under 30 seconds old, so phones learn the next song in under 100 ms instead of waiting up to 5 seconds for `status.json`.

**Stop sending** on the Phone audio tab stops both, whatever Show tools says, and stopping the plugin ends both processes. Songs are looked over again once a day at noon in the show's own time zone. FPP is only read.

### Feedback

The **Send feedback** card on the plugin page posts to `https://lightshunt.com/api/feedback/report`, **only when you press Send**. Pairing is not needed. The body is built on the player, never by the browser:

```json
{
  "source": "fpp",
  "message": "What you typed",
  "email": "only if you typed one",
  "context": {
    "pluginVersion": "1.2.0",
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

- The FPP branch and the PHP version are sent only here. The now-playing report carries the FPP version too.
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
- The plugin sends nothing, and says why on its page, in two cases. **Multisync remote:** `mode_name` is `remote` in `/api/fppd/status`, so pair the master instead. **Copied SD card:** the `uuid` in the status (FPP's hardware id; on a Pi it comes from the board) differs from the one stored at pairing. Players paired before 0.4.1 pin the first id they see. FPP 10.5 gives a few boards that are not Raspberry Pis a new id. When the stored id starts with `M4-` and the new one with `M4-` or `M5-`, the plugin saves the new one, once per pairing, and goes on. A live Tune To sign on such a board says the player ID changed: release it and enable it again.
- A timeout or 5xx from FPP's tag lookup is not remembered as "no tags"; it is tried again after a minute. Only a 200 or a 404 is cached.
- `status.json` is rewritten every few seconds, so it lives in RAM (`/dev/shm/lighthunt-fpp-plugin-status.json`) when `/dev/shm` exists, and in the data folder when it does not.
- `lib/lighthunt.php` (namespace `LightHunt`, so it cannot clash with FPP or other plugins) holds the mapping from FPP's status to the report (`lh_build_report`) and the poll loop (`lh_tick`).
- `api.php` serves the page's endpoints at `/api/plugin/lighthunt-fpp-plugin/`. The browser never sees the key or the pairing secret. If the card cannot save the key at the end of pairing, the code stays valid and the key waits in `pending.json` (Light Hunt hands it out once), so the next check saves it. `status` is a read-only GET; `ensure` (a POST the page calls when it opens) starts the poller if the player is paired and fppd is running; `pairstart` is refused while the player is already paired, so press Unpair first.
- `status.php`, `about.php` and `menu.inc` are the pages.

## Tests

Run `php tests/run.php`, `php tests/announcements.php`, `php tests/voice.php`, `php tests/show.php`, `php tests/matrix-render.php` and `php tests/matrix.php`. The last suite also runs the overlay adapter tests. These tests require no physical outputs. In the website checkout, `npm run ci:local` runs every suite in `tests/`, and so does the check on each pull request. Run `npx tsx scripts/fpp-standin/rehearse.ts` to exercise the PHP poller against a loopback server. It repeats the show with Announcement Assistant missing, busy and available. Each run checks the intro and winner across a restart, a pause, an outage and repeated playback.

For a PHP version check with Docker:

```sh
docker run --rm -v "$PWD":/p php:7.4-cli sh -c 'cd /p && php tests/run.php'
docker run --rm -v "$PWD":/p php:8.4-cli sh -c 'cd /p && php tests/run.php'
```

`tests/fixtures/` holds `/api/fppd/status` shapes written from FPP's source (`Playlist::GetCurrentStatus`, `GetCurrentFPPDStatus`).

To try it without touching lightshunt.com, set the `LIGHTHUNT_BASE_URL` environment variable (for example `LIGHTHUNT_BASE_URL=http://192.168.1.20:3055 php lighthunt-daemon.php`) and point it at a local stand-in server. The poller and the plugin pages only read it from their own environment, so it is for development, not for a running player.

## License

MIT, see `LICENSE`.

Light Hunt is not part of the Falcon Player project and is not endorsed by it. Falcon Player and FPP belong to their authors.

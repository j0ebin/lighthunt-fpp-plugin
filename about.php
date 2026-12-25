<div class="container-fluid">
  <h1 class="h3 mb-3">Light Hunt: what this sends</h1>
  <p>
    This plugin tells <strong>lightshunt.com</strong> which song your show is playing, so visitors see it on your display page.
    It does nothing until you pair it. It can also send feedback, only when you press <em>Send</em> on the plugin page, and a Show doctor summary (see below).
    Voting, sign output and announcements start off. You can enable them separately.
  </p>

  <h2 class="h5">What leaves this device</h2>
  <ul>
    <li>The song now playing: the title and artist from the audio file's tags if they exist, the audio file name, and the sequence file name.</li>
    <li>Whether a song is playing, between songs, or the show is off, and how many seconds are left and how long the song is.</li>
    <li>The name of the playlist that is running, and the next songs in it (up to three, with their title and artist tags and file names).</li>
    <li>The plugin version and whether this player accepts a short-lived tip notice for automatic thanks.</li>
    <li>Your pairing key, so Light Hunt knows which display the report is for.</li>
  </ul>
  <p><strong>Visitors can see the songs, playback times and playlist name on your public Light Hunt display page</strong>, where anyone who visits can see it.</p>
  <p>Voting, schedule sync and Show doctor have their own settings. Schedule sync sends enabled playlist names, dates, days and hours only when you enable it. It sends nothing to anyone but lightshunt.com. It does not send your sequences, audio files, passwords, network settings or location.</p>

  <h2 class="h5" id="voting">Song voting (off unless you turn it on)</h2>
  <p>Song voting lets visitors pick the next song from your display page. It stays off until you turn it on twice: with the switch on the plugin page, and in Show tools on lightshunt.com. While it is on:</p>
  <ul>
    <li>The plugin also sends the sequence and audio file names in the running playlist, so Light Hunt can match them to your setlist and build a ballot.</li>
    <li>Near the end of each song it asks Light Hunt which song won. If one did, it runs Falcon Player's own <em>Insert Playlist After Current</em> command for that one song, so it plays next. The song that is playing always finishes.</li>
    <li>It then reports whether the winner played.</li>
    <li>If you schedule a <em>Light Hunt</em> command or wire one to a button, the plugin sends that command, and for a request the song's file name.</li>
  </ul>
  <p>Light Hunt can only choose a song from the playlist that is running. Voting skips shuffled playlists. Turning off voting stops new rounds. The player finishes an intro and song it already queued. It saves the pending vote, player ID, playlist details and a pairing fingerprint locally so a poller restart can resume an intro without repeating an insert.</p>

  <h2 class="h5">Tune To and announcements</h2>
  <p>On FPP 9 or later, anyone who can open this player's web interface can request a recording through Announcement Assistant. Tests use your show output. You can also enable automatic requests. For automatic thanks, Light Hunt sends a temporary ID for a confirmed tip. The player chooses the recording locally. It gets no names or amounts. Slot choices and seven nights of request counts stay here. A request does not confirm playback.</p>
  <p>On FPP 10.2, Tune To can light a dedicated panel. It uses local show times even with schedule sync off. The QR link lets Light Hunt count matrix scans separately. Unpairing clears saved choices, request history and pending vote recovery.</p>

  <h2 class="h5" id="feedback">Send feedback</h2>
  <p>The <em>Send feedback</em> card on the plugin page sends a report to Light Hunt <strong>only when you press Send</strong>. Nothing is sent as you type, and <em>Show what's sent</em> on that card shows the details before you decide. A report contains:</p>
  <ul>
    <li>Your message (5 to 2000 characters).</li>
    <li>Your email address, only if you type one in. It is used only to reply to you.</li>
    <li>The plugin version, the Falcon Player version and branch, and the PHP version.</li>
    <li>Whether this player is paired, the result of the last send to Light Hunt (for example <code>ok</code> or <code>offline</code>) with its reason code, and the time of the last report.</li>
    <li>The last 20 lines of the plugin log, only if you tick <em>Include recent log lines</em>. Before sending, home folder names become <code>&lt;user&gt;</code>, IP addresses become <code>&lt;ip&gt;</code> and pairing keys become <code>&lt;key&gt;</code>. The log never holds the key to begin with.</li>
    <li>If the player is paired, the pairing key goes along as a sign-in header (not in the message), so Light Hunt can tell which display wrote. Unpaired, the report is anonymous apart from any email you type.</li>
  </ul>
  <p>Light Hunt support reads the report. No sequences, audio files, network settings, location or passwords are included. See the <a href="https://lightshunt.com/privacy" target="_blank" rel="noopener noreferrer">privacy policy</a>.</p>

  <h2 class="h5" id="doctor">Show doctor</h2>
  <p>The <em>Show doctor</em> tab checks whether tonight's show is ready. The checks run on this player: they read Falcon Player's output, playlist and schedule settings, look for each sequence and audio file, read the start of each <code>.fseq</code> file, check disk space, CPU temperature, power warnings and the clock, and ping each controller address on your network once.</p>
  <p>When the player is paired and <em>Send a summary to Light Hunt</em> is on (it starts on), the plugin sends a short summary to lightshunt.com 30 minutes before tonight's schedule starts and each time you press <em>Run again</em>, so Light Hunt can warn you. The summary has the time of the check and, for each check, its name, whether it passed, a count, and up to 20 names of the sequences, files, playlists or controllers it is about. <strong>It never includes IP addresses</strong>: a controller is named by the description you gave it in Falcon Player, with any address removed. Turn the switch off and nothing is sent.</p>
  <p>The <em>Channel layout</em> part reads the models xLights uploaded to this player and its output settings, and checks them in your browser for props on the same channels. Nothing from it is saved or sent.</p>

  <h2 class="h5">What stays on this device</h2>
  <ul>
    <li>Your pairing key, in a file only the Falcon Player user can read (<code>plugindata/lighthunt-fpp-plugin/config.json</code>). Next to it is this player's hardware id, read from Falcon Player, which the plugin uses to notice a copy of the SD card. It is never sent.</li>
    <li>A small status file for the plugin page (kept in memory, in <code>/dev/shm</code>, when the player has it), and the log <code>plugin-lighthunt-fpp-plugin.log</code>. The log never contains the key.</li>
  </ul>

  <h2 class="h5">How often</h2>
  <p>It reads Falcon Player's own status every 5 seconds. It sends a report when the song changes, when a song starts over, and at least every 20 seconds. If Light Hunt hears nothing for 60 seconds, visitors see your setlist instead.</p>

  <h2 class="h5">Tune To</h2>
  <p>On FPP 10.2, anyone with access to this page can test or enable a dedicated RGB overlay. The sign can show your public QR code, station, song titles and voting prompts. Its settings and pixels stay on this player. Use <em>Release sign</em> before handing the model to another renderer.</p>

  <h2 class="h5">Stopping it</h2>
  <p>Select <em>Unpair</em> on the plugin page, then also press <em>Unpair</em> under <em>Show what's playing</em> on your display page. Uninstalling the plugin removes its key, status file and log from this device.</p>

  <h2 class="h5">About this plugin</h2>
  <p>
    Developed by Light Hunt (lightshunt.com).<br />
    <a href="https://github.com/j0ebin/lighthunt-fpp-plugin" target="_blank" rel="noopener noreferrer">Git Repository</a><br />
    <a href="https://github.com/j0ebin/lighthunt-fpp-plugin/issues" target="_blank" rel="noopener noreferrer">Bug Reporter</a>
  </p>

  <p class="text-body-secondary small">Light Hunt is not part of the Falcon Player project and is not endorsed by it.</p>
</div>

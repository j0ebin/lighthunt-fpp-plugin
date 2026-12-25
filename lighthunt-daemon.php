<?php
/**
 * Light Hunt background poller. Started by scripts/postStart.sh, stopped by scripts/preStop.sh.
 *
 * Every 5 seconds (every second while a winner's intro waits to start) it reads Falcon Player's local status. When the song changes, and at least every
 * 20 seconds, it posts what is playing to Light Hunt. It runs as its own process, so a slow or
 * missing network can never hold up fppd. Until you pair it, it only waits.
 *
 * If the owner turns on song voting in the plugin page, it also sends the playlist's songs to Light Hunt,
 * and near the end of each song asks for the visitors' pick and tells FPP to play it next.
 */

require_once __DIR__ . '/lib/lighthunt.php';

use function LightHunt\lh_doctor_new_state;
use function LightHunt\lh_doctor_tick;
use function LightHunt\lh_file;
use function LightHunt\lh_hardware_new_state;
use function LightHunt\lh_hardware_tick;
use function LightHunt\lh_log;
use function LightHunt\lh_new_state;
use function LightHunt\lh_orphaned;
use function LightHunt\lh_poll_seconds;
use function LightHunt\lh_safe_tick;
use function LightHunt\lh_schedule_new_state;
use function LightHunt\lh_schedule_tick;
use const LightHunt\LH_VERSION;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

// This process never creates the data folder (only fpp_install.sh and start.sh do), so after an
// uninstall it finds nothing to lock and ends.
if (lh_orphaned(__FILE__)) {
    exit(0);
}

// One poller at a time. The lock goes away with the process, so a crash never leaves a stale one.
$lockPath = lh_file('daemon.lock');
// 'c' creates the file. If an earlier poller made it as another user, a read-only handle still holds the lock.
$lock = @fopen($lockPath, 'ce') ?: @fopen($lockPath, 're');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
@ftruncate($lock, 0);
@fwrite($lock, (string) getmypid());
@fflush($lock);

lh_log('Light Hunt poller started (plugin ' . LH_VERSION . ')');

$io = array(
    'status' => 'LightHunt\\lh_fpp_status',
    'tags' => 'LightHunt\\lh_fpp_tags',
    'playlist' => 'LightHunt\\lh_fpp_playlist',
    'post' => function ($key, $json) {
        return \LightHunt\lh_post_json('/api/now-playing', $json, $key);
    },
    // Song voting: the song list once paired, a visitors' pick only with voting on in Show tools.
    'vote' => 'LightHunt\\lh_vote_post',
    'playlistRaw' => function ($name) {
        return \LightHunt\lh_fpp_playlist($name, false);
    },
    'command' => 'LightHunt\\lh_fpp_insert_next',
    'clip' => 'LightHunt\\lh_shout_fetch',
    // Tonight's schedule, for the song list while nothing plays. Asked at most once a minute, never during a song.
    'schedule' => function () {
        $r = \LightHunt\lh_http('GET', \LightHunt\lh_fpp_url() . '/api/fppd/schedule', array(), null, 3);
        return $r['code'] === 200 ? $r['json'] : null;
    },
);
\LightHunt\lh_voting_migrate();

// Show doctor: 30 minutes before tonight's first scheduled start, check the show and send the summary.
$doctorIo = array(
    'schedule' => function () {
        $r = \LightHunt\lh_http('GET', \LightHunt\lh_fpp_url() . '/api/fppd/schedule', array(), null, 3);
        return $r['code'] === 200 ? $r['json'] : null;
    },
    'check' => 'LightHunt\\lh_doctor_check',
    'post' => 'LightHunt\\lh_post_json',
);

$scheduleIo = array(
    'schedule' => 'LightHunt\\lh_fpp_schedule_read',
    'post' => 'LightHunt\\lh_post_json',
);

// Stats-only mode: pixel, output and controller counts, once a day.
$hardwareIo = array(
    'gather' => function () {
        return \LightHunt\lh_stats_hardware(\LightHunt\lh_media_dir() . '/config');
    },
    'post' => 'LightHunt\\lh_post_json',
);

$state = lh_new_state();
$hardware = lh_hardware_new_state();
$hardwareError = null;
$doctor = lh_doctor_new_state();
$schedule = lh_schedule_new_state();
$doctorError = null;
$scheduleError = null;
$voice = null;
$sign = null;
$audio = array();
$lights = null;
while (!lh_orphaned(__FILE__)) {
    // Wall time is for what the owner reads. Every interval runs on the monotonic clock, because a Pi
    // with no clock chip steps its wall clock (sometimes backwards) when NTP first answers.
    // (hrtime is a float on a 32-bit Pi, so divide rather than intdiv.)
    $mono = (int) (hrtime(true) / 1e9);
    lh_safe_tick($state, time(), $io, $mono);
    try {
        lh_hardware_tick($hardware, $state, $mono, $hardwareIo);
    } catch (\Throwable $e) {
        if ($hardwareError !== $e->getMessage()) {
            lh_log('Hardware count error: ' . $e->getMessage());
        }
        $hardwareError = $e->getMessage();
    }
    // Run the renderer separately. Model reads and writes must never delay an intro.
    if ($sign && !proc_get_status($sign)['running']) {
        proc_close($sign);
        $sign = null;
    }
    if (!$sign && function_exists('proc_open') && !file_exists(lh_file('stopped'))
        && (is_file(lh_file('matrix-lease.json')) || (!\LightHunt\lh_stats_only() && !empty(\LightHunt\lh_read_json('matrix.json')['mode'])))) {
        $sign = @proc_open(array(PHP_BINARY, __DIR__ . '/matrix-run.php', (string) getmypid()),
            array(0 => array('file', '/dev/null', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
    }
    // Keep slot discovery and audio requests out of the playlist timing path.
    if ($voice && !proc_get_status($voice)['running']) {
        proc_close($voice);
        $voice = null;
    }
    if (!$voice && function_exists('proc_open') && !is_file(lh_file('stopped')) && \LightHunt\lh_voice_enabled()) {
        $voice = @proc_open(array(PHP_BINARY, __DIR__ . '/voice-run.php', (string) getmypid()),
            array(0 => array('file', '/dev/null', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
    }
    \LightHunt\lh_audio_spawn($audio); // phone audio: its clock process runs on every paired player and asks Light Hunt whether it is on; the songs process only while Show tools says so
    // Visitor lights: off until the owner sets them up on the plugin page. Never on a copied SD card or a multisync
    // remote: two players on one WLED would each keep the one-a-second limit and break it together.
    if ($lights && (!empty($state['notice']) || !proc_get_status($lights)['running'])) {
        proc_terminate($lights); // WLED ends a color by itself
        proc_close($lights);
        $lights = null;
    }
    if (!$lights && empty($state['notice']) && function_exists('proc_open') && !is_file(lh_file('stopped')) && !\LightHunt\lh_stats_only() && !empty(\LightHunt\lh_read_json('lights.json')['on'])) {
        $lights = @proc_open(array(PHP_BINARY, __DIR__ . '/lights-run.php', (string) getmypid()),
            array(0 => array('file', '/dev/null', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
    }
    if (\LightHunt\lh_skip_waiting($state)) { // a jump waits in FPP: these can take seconds, and a stop has to be seen in time
        sleep(1);
        continue;
    }
    try {
        lh_doctor_tick($doctor, time(), $mono, $doctorIo);
    } catch (\Throwable $e) {
        // A check never stops the now-playing reports. Logged once, not every 5 seconds.
        if ($doctorError !== $e->getMessage()) {
            lh_log('Show doctor error: ' . $e->getMessage());
        }
        $doctorError = $e->getMessage();
    }
    try {
        lh_schedule_tick($schedule, time(), $mono, $scheduleIo);
    } catch (\Throwable $e) {
        if ($scheduleError !== $e->getMessage()) {
            lh_log('Schedule sync error: ' . $e->getMessage());
        }
        $scheduleError = $e->getMessage();
    }
    // 5 seconds, or 1 while a winner's intro waits to start. Reports to Light Hunt
    // run on the monotonic clock and never retry sooner than 5 seconds, so a faster poll sends no more.
    sleep(lh_poll_seconds($state, $mono));
}

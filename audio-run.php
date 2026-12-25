<?php
namespace LightHunt;

/**
 * Phone audio, in processes of its own (see lib/audio.php). The poller starts them, and only after the owner turned it on.
 * usage: audio-run.php POLLER_PID clock|songs
 */
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/lib/lighthunt.php';

$parent = $argv[1] ?? '';
$job = $argv[2] ?? '';
if (!preg_match('/^[1-9][0-9]+$/D', $parent) || !in_array($job, array('clock', 'songs'), true)) exit(1);
$lock = @fopen(lh_file("audio-$job.lock"), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
// Both end by themselves when the poller stops, Falcon Player stops, the plugin is removed or the owner switches it off.
$go = function () use ($parent, $job) {
    clearstatcache();
    return !lh_orphaned(__FILE__) && !is_file(lh_file('stopped')) && lh_daemon_running()
        && trim((string) @file_get_contents(lh_file('daemon.lock'))) === $parent && lh_audio_wants($job);
};

if ($job === 'songs') {
    // Last in line for the processor. For the card only where the kernel honours ionice (not on a stock Pi's SD card), so files are
    // read one at a time with a second between them, and by default in daylight: at noon, or when Show tools turns it on.
    if (function_exists('proc_nice')) @proc_nice(19);
    @exec('ionice -c3 -p ' . getmypid() . ' 2>/dev/null');
    try {
        $request = lh_audio_request();
        $old = lh_audio_old(lh_fpp_status() ?: array());
        if ($old !== null) throw new \RuntimeException("Falcon Player $old can't do phone audio"); // noted as stopped below, so it isn't started again today
        lh_audio_send($request, array(
            'show' => __NAMESPACE__ . '\\lh_audio_show',
            'length' => __NAMESPACE__ . '\\lh_audio_length',
            'put' => __NAMESPACE__ . '\\lh_audio_put',
            'playing' => __NAMESPACE__ . '\\lh_audio_show_plays',
            'post' => function ($path, $payload) { return lh_post_json($path, lh_encode_report($payload), lh_config()['key'] ?? null); },
            'go' => function () use ($go, $request) { return $go() && lh_audio_request() === $request; },
            // Told to stop in the middle of a wait: it ends within a second, so "off" and unpairing never find it still at work.
            'wait' => function ($seconds) use ($go) { for ($k = 0; $k < $seconds && $go(); $k++) sleep(1); },
        ));
    } catch (\Throwable $e) {
        lh_log('Sending songs stopped: ' . $e->getMessage());
        lh_write_json('audio-songs.json', array('request' => $request, 'state' => 'stopped', 'error' => 'Something went wrong on this player. Try again.') + (lh_read_json('audio-songs.json') ?: array()));
    }
    // Told to stop (a new press of the button, off in Show tools, Stop sending): the poller must not take that for a failure
    // and make the new press wait.
    exit($go() && lh_audio_request() === $request ? 0 : LH_AUDIO_TOLD);
}

$local = $remote = null;
$io = array(
    'status' => function () use (&$local) {
        list($a, $b, $r) = lh_audio_http($local, lh_fpp_url() . '/api/fppd/status', 3);
        return array($a, $b, $r['code'] === 200 ? $r['json'] : null);
    },
    // ponytail: one request at a time, so a dead connection hides a song change for up to 4 seconds. Nothing could be sent then anyway.
    'post' => function ($key, $json) use (&$remote) { return lh_audio_http($remote, lh_base_url() . '/api/relay/audio/clock', 4, $key, $json); },
    'next' => function () { return lh_read_json('status.json')['nextMedia'] ?? null; },
    'clipFirst' => function () { return !empty(lh_read_json('status.json')['nextClipFirst']); },
    'shift' => __NAMESPACE__ . '\\lh_audio_shift',
);
// Behind Falcon Player in line for the processor. A late look only makes one reading worse, and the earliest one counts.
if (function_exists('proc_nice')) @proc_nice(5);
$state = lh_audio_restore(lh_audio_ms());
$error = null;
$logged = -INF;
$looked = -INF;
while (true) {
    if (lh_audio_ms() - $looked >= 1000) {
        if (!$go()) break;
        $looked = lh_audio_ms();
    }
    $wait = 1000;
    try {
        $wait = lh_audio_tick($state, $io);
    } catch (\Throwable $e) {
        // Once per error, and never more than a line a minute: the log is on the player's card.
        if ($error !== $e->getMessage() && lh_audio_ms() - $logged >= 60000) {
            lh_log('Phone audio clock: ' . $e->getMessage());
            $logged = lh_audio_ms();
            $error = $e->getMessage();
        }
    }
    usleep((int) (1000 * $wait));
}
// Ending while phones may be playing: tell them, so they stop now and not after 15 seconds of hearing nothing.
try {
    lh_audio_bye($state, $io);
} catch (\Throwable $e) {
}

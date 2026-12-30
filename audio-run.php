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
$msSock = getenv('LIGHTHUNT_NO_MULTISYNC') === '1' ? null : lh_multisync_open();
$msStream = lh_multisync_stream($msSock);
$wsEnabled = getenv('LIGHTHUNT_NO_FPPWS') !== '1';
$ws = $wsEnabled ? lh_fppws_new() : null;
$wsSupported = false;
$msEvent = null;
$msAt = null;
$wsEvent = null;
$wsAt = null;
$lastFpp = null;
$io = array(
    'status' => function () use (&$local, &$msEvent, &$msAt, &$wsEvent, &$wsAt, &$lastFpp, $wsEnabled, &$wsSupported) {
        $ev = $msEvent;
        $evAt = $msAt;
        $msEvent = null;
        $msAt = null;
        $wEv = $wsEvent;
        $wAt = $wsAt;
        $wsEvent = null;
        $wsAt = null;
        list($a, $b, $r) = lh_audio_http($local, lh_fpp_url() . '/api/fppd/status', 3);
        $fpp = $r['code'] === 200 ? $r['json'] : null;
        if (is_array($fpp)) {
            $lastFpp = $fpp;
            if ($wsEnabled && !$wsSupported && isset($fpp['version']) && lh_fppws_version_supported($fpp['version'])) {
                $wsSupported = true;
            }
        }
        if ($wEv !== null) {
            list($a, $b, $fpp) = lh_audio_ws_merge($fpp, $wEv, $wAt, $a, $b, $lastFpp);
        }
        if ($ev !== null) {
            $merged = lh_audio_multisync_merge($fpp, $ev, $lastFpp);
            if ($merged !== null) {
                if (!is_array($fpp) && $evAt !== null) {
                    return array($evAt, $evAt, $merged);
                }
                return array($a, $b, $merged);
            }
        }
        return array($a, $b, $fpp);
    },
    // ponytail: one request at a time, so a dead connection hides a song change for up to 4 seconds. Nothing could be sent then anyway.
    'post' => function ($key, $json) use (&$remote) { return lh_audio_http($remote, lh_base_url() . '/api/relay/audio/clock', 4, $key, $json); },
    'next' => function () { return lh_audio_read_next()['nextMedia']; },
    'clipFirst' => function () { return lh_audio_read_next()['clipFirst']; },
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
    $deadline = lh_audio_ms() + $wait;
    while (true) {
        $now = lh_audio_ms();
        $left = $deadline - $now;
        if ($left <= 0) {
            break;
        }
        if ($ws !== null && $wsSupported) {
            if ($ws['state'] === 'closed') {
                lh_fppws_connect($ws, $now);
            }
            $wsMsgs = lh_fppws_step($ws, $now);
            foreach ($wsMsgs as $rawMsg) {
                $parsedWs = lh_fppws_parse_message($rawMsg);
                if ($parsedWs !== null) {
                    $wsEvent = $parsedWs;
                    $wsAt = lh_audio_ms();
                }
            }
            if ($wsEvent !== null) {
                break;
            }
        }
        if ($msSock !== null) {
            foreach (lh_multisync_drain_any($msSock) as $pkt) {
                if ($pkt['type'] === 'media' && in_array($pkt['action'], array('prepare', 'open'), true)) {
                    lh_prepare_next_write($pkt['file']);
                } elseif (in_array($pkt['action'], array('start', 'stop', 'sync'), true)) {
                    if ($pkt['type'] === 'media' && $pkt['action'] === 'start') {
                        $prep = lh_prepare_next_read();
                        if ($prep !== null && $prep['nextMedia'] === $pkt['file']) {
                            $prepPath = lh_prepare_next_path();
                            if ($prepPath !== null) @unlink($prepPath);
                        }
                    }
                    $msEvent = $pkt;
                    $msAt = lh_audio_ms();
                }
            }
            if ($msEvent !== null) {
                break;
            }
        }
        $sleepMs = $left;
        if ($ws !== null && $wsSupported) {
            $due = lh_fppws_next_due_ms($ws, $now);
            if ($due !== null) {
                $sleepMs = min($sleepMs, max(1.0, $due - $now));
            }
        }
        $read = array();
        $write = array();
        $except = array();
        $wsStream = ($ws !== null && $wsSupported) ? lh_fppws_stream($ws) : null;
        if ($wsStream !== null) {
            $read[] = $wsStream;
            if (lh_fppws_needs_write($ws)) {
                $write[] = $wsStream;
            }
        }
        if ($msStream !== null) {
            $read[] = $msStream;
        }
        if ($read || $write) {
            $us = (int) ceil($sleepMs * 1000.0);
            $ready = @stream_select($read, $write, $except, intdiv($us, 1000000), $us % 1000000);
            if ($ready === false) {
                usleep(min(5000, max(0, (int) floor(($deadline - lh_audio_ms()) * 1000.0))));
            }
        } elseif ($msSock !== null) {
            $pkt = lh_multisync_wait($msSock, $sleepMs);
            if ($pkt !== null && in_array($pkt['action'], array('start', 'stop', 'sync'), true)) {
                $msEvent = $pkt;
                $msAt = lh_audio_ms();
                break;
            }
        } else {
            usleep((int) round($sleepMs * 1000.0));
            if ($sleepMs >= $left) {
                break;
            }
        }
    }
}
if ($ws !== null) {
    lh_fppws_close($ws, true);
}
lh_multisync_close($msSock);
// Ending while phones may be playing: tell them, so they stop now and not after 15 seconds of hearing nothing.
try {
    lh_audio_bye($state, $io);
} catch (\Throwable $e) {
}

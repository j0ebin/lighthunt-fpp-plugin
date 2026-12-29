<?php
/**
 * Phone audio, the rules around the clock and the songs: who may start it, how it stops, what the page may claim.
 * Quick, no simulated evenings (those are in tests/audio.php). Run with: php tests/audio-rules.php
 */
namespace LightHunt;

$tmp = sys_get_temp_dir() . '/lh-audio-rules-' . getmypid();
@mkdir($tmp . '/logs', 0775, true);
@mkdir($tmp . '/plugindata/lighthunt-fpp-plugin', 0775, true);
putenv('FPP_MEDIA_DIR=' . $tmp);
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/no-shm');
require_once __DIR__ . '/../lib/lighthunt.php';
register_shutdown_function(function () use ($tmp) { exec('rm -r ' . escapeshellarg($tmp)); });

$count = $failed = 0;
function same($got, $want, $what)
{
    global $count, $failed;
    $count++;
    if ($got !== $want) {
        $failed++;
        echo "FAIL: $what\n  got:  " . json_encode($got) . "\n  want: " . json_encode($want) . "\n";
    }
}
const KEY = 'lhr_kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
lh_write_json('config.json', array('key' => KEY, 'displayId' => 7));
$idle = array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'idle', 'mode_name' => 'player');

/** A clock process against a Light Hunt that answers $w->reply. Time is $w->t, in ms. */
function clock($status, $reply)
{
    $w = new \stdClass();
    $w->t = 1000000.0;
    $w->status = $status;
    $w->reply = $reply;
    $w->posts = array();
    $w->A = lh_audio_new();
    $w->io = array(
        'status' => function () use ($w) { $a = $w->t; $w->t += 4; return array($a, $w->t, $w->status); },
        'post' => function ($key, $json) use ($w) { $a = $w->t; $w->t += 50; $w->posts[] = json_decode($json, true); return array($a, $w->t, $w->reply + array('retryAfter' => null)); },
        'next' => function () { return null; },
        'shift' => function () { return 0; },
    );
    return $w;
}
function run($w, $minutes) { for ($end = $w->t + 60000 * $minutes; $w->t < $end;) $w->t += lh_audio_tick($w->A, $w->io); return $w; }
function answer($more = array()) { return array('code' => 200, 'json' => array('ok' => true, 'on' => false, 'serverTime' => 5) + $more); }

/* ---------- 1. Falcon Player 7 sends no version: nothing is asked, nothing is sent ---------- */

$seven = array('fppd' => 'running', 'status_name' => 'playing', 'mode_name' => 'player', 'current_song' => 'A.mp3', 'seconds_played' => '10', 'seconds_remaining' => '100');
same(array(lh_audio_old($seven), lh_audio_old($idle), lh_audio_old(array()), lh_audio_old(array('fppd' => 'running', 'version' => '8.0'))), array('7 or older', null, null, null), 'a status from fppd without a version is 7 or older');
same(count(run(clock($seven, answer(array('send' => true, 'open' => true))), 30)->posts), 0, 'Falcon Player 7: the clock never asks Light Hunt, so nothing can start');
same(array(lh_audio_site(), lh_audio_open(), lh_audio_tab()), array(false, false, false), 'and no tab shows');

/* ---------- 3. The tab, and how often it asks ---------- */

$w = run(clock($idle, answer()), 60);
same(array(count($w->posts), lh_audio_tab(), lh_audio_wants('songs')), array(4, false, false), 'not open for this show: asked every 15 minutes, no tab, no songs');
$w = run(clock($idle, answer(array('open' => true))), 60);
same(array(count($w->posts) >= 55 && count($w->posts) <= 60, lh_audio_open(), lh_audio_tab(), lh_audio_wants('songs')), array(true, true, true, false), 'open, not switched on: asked every minute, the tab shows, still no songs');
$w->reply = answer(array('open' => true, 'send' => true));
run($w, 2);
same(array(lh_audio_site(), lh_audio_wants('songs')), array(true, true), 'switched on in Show tools: songs go within a minute');
$w->reply = answer();
run($w, 2);
same(array(lh_audio_site(), lh_audio_open(), lh_audio_tab()), array(false, false, false), 'closed again: both notes go, and the tab with them');

/* ---------- 2. Stop sending writes nothing, and holds ---------- */

$w->reply = answer(array('open' => true, 'send' => true));
run($w, 16);
lh_write_json('audio.json', array('request' => 'x'));
same(lh_audio_set(array('action' => 'off')), array('ok' => true), 'stop sending');
same(array(filesize(lh_file('audio-stopped')), is_file(lh_file('audio.json')), lh_audio_site(), lh_audio_wants('clock'), lh_audio_wants('songs'), lh_audio_tab()),
    array(0, false, false, false, false, true), 'an empty note, the others taken away, both jobs end, and the tab stays so it can be started again');
// On a card where even the empty note could not be made, the clock goes on, and must not put the yes back by itself.
@unlink(lh_file('audio-stopped'));
run($w, 3);
same(lh_audio_site(), false, 'the same process does not bring back a yes that was taken away here');
$w->reply = answer(array('open' => true));
run($w, 2);
$w->reply = answer(array('open' => true, 'send' => true));
run($w, 2);
same(lh_audio_site(), true, 'but off and on again in Show tools is a new yes');
touch(lh_file('audio-stopped'));
same(array(lh_audio_set(array('action' => 'send'))['ok'], lh_audio_stopped(), isset(lh_read_json('audio.json')['request'])), array(true, false, true), 'start sending again');

/* ---------- 6. The page says it works only while it does ---------- */

lh_write_json('audio-live.json', array('result' => 'on', 'updatedAt' => time(), 'name' => 'A.mp3'));
same(lh_audio_page()['clock']['result'], 'stale', 'the poller is not running: not "telling Light Hunt"');
lh_write_json('audio-live.json', array('result' => 'off', 'updatedAt' => time() - 600));
same(lh_audio_page()['clock']['result'], 'off', 'off stays off, however old');
@unlink(lh_file('audio-live.json'));
$w = clock($idle, array('code' => 429, 'json' => null));
$w->io['post'] = function ($key, $json) use ($w) { $a = $w->t; $w->t += 50; $w->posts[] = 1; return array($a, $w->t, array('code' => 429, 'json' => null, 'retryAfter' => 2)); };
run($w, 0.05);
same(array(count($w->posts), lh_read_json('audio-live.json')['result'] ?? null), array(2, null), 'two 429s: still nothing said');
run($w, 0.1);
same(lh_read_json('audio-live.json')['result'] ?? null, 'offline', 'the third 429 in a row is offline');

/* ---------- 5 and 7. The songs job ---------- */

@mkdir("$tmp/music");
file_put_contents("$tmp/music/One.mp3", str_repeat('a', 300));
$songs = array(array('name' => 'One.mp3', 'path' => "$tmp/music/One.mp3", 'type' => 'audio/mpeg', 'bytes' => 300));
$send = function ($show, $answer) {
    $GLOBALS['asked'] = array();
    return lh_audio_send('r', array(
        'show' => function () use ($show) { return $show; },
        'length' => function () { return 180000; },
        'post' => function ($path, $doc) use ($answer) { $GLOBALS['asked'][] = $path; return $answer($path, count($GLOBALS['asked'])) + array('json' => null, 'errno' => 0); },
        'put' => function () { return 200; },
        'go' => function () { return true; },
        'wait' => function () {},
    ));
};
$have = function () { return array('code' => 200, 'json' => array('have' => true, 'id' => 'a')); };
same($send(array('songs' => $songs, 'unread' => array('Show B')), $have), null, 'a playlist Falcon Player could not read: the pass is not done');
$doc = lh_read_json('audio-songs.json');
same(array($doc['state'], $doc['unread'], $doc['done']), array('sending', array('Show B'), 1), 'it says which, sends what it could read, and stays open for another try');
same($send(array('songs' => array(), 'unread' => array('Show B')), $have), null, 'nothing readable at all: the same, not "no songs"');
same($send(array('songs' => $songs, 'unread' => array()), $have)['state'], 'done', 'all read: done');
foreach (array(503, 429, 0) as $code) {
    $doc = $send(array('songs' => $songs), function ($path, $n) use ($code) {
        if (substr($path, -5) !== '/done') return array('code' => 200, 'json' => array('id' => 'id1', 'uploadUrl' => 'https://files.example/x'));
        return $n === 2 ? array('code' => $code) : array('code' => 200, 'json' => array('ok' => true));
    });
    same(array($doc['state'], $doc['sent'], $GLOBALS['asked']), array('done', 1, array('/api/relay/audio/song', '/api/relay/audio/song/done', '/api/relay/audio/song/done')), "done answered $code once: asked again with the same id, no new offer");
}

/* ---------- Timing: a small slip, the owner's offsets, a far server ---------- */

$song = array('status_name' => 'playing', 'current_song' => 'A.mp3', 'current_sequence' => 'A.fseq', 'seconds_played' => '1', 'seconds_remaining' => '100');
// A song that started at 10000. $slip ms of sound are lost 30 s in, so from then on it "started" that much later. Positions
// are up to $stale ms old and cut to 10 ms, as Falcon Player gives them. Returns [worst error once settled, ms until the
// start is right again after the slip, plays told].
$listen = function ($slip, $stale, $seed) use ($song) {
    mt_srand($seed);
    $A = lh_audio_new();
    $told = array();
    $worst = 0;
    $right = null;
    for ($t = 10100.0; $t < 70000;) {
        $start = $t >= 40000 ? 10000 + $slip : 10000;
        $took = mt_rand(2, 8);
        lh_audio_follow($A, array('milliseconds_elapsed' => max(0, floor(($t + mt_rand(0, $took) - mt_rand(0, $stale) - $start) / 10) * 10)) + $song, $t, $t + $took);
        if ($A['play']) {
            $told[$A['play']['instance']] = 1;
            $off = abs($A['play']['start'] - $start);
            if ($t < 40000 && $t > 12000) $worst = max($worst, $off);
            if ($t >= 40000) $right = $off <= 20 ? ($right ?? $t - 40000) : null;
        }
        $t += $took + lh_audio_pause($A, $song, $t + $took);
    }
    return array($worst, $right, count($told));
};
foreach (array(40, 55) as $slip) {
    list(, $right, $plays) = $listen($slip, 0, 3);
    same(array($right !== null && $right <= 3000, $plays), array(true, 1), "the sound falls $slip ms behind in the middle of a song: the start follows within 3 seconds (it took " . json_encode($right) . ' ms), and it is the same play');
}
foreach (array(25, 50) as $stale) {
    list($worst, , $plays) = $listen(0, $stale, 5);
    same(array($worst <= $stale + 10, $plays), array(true, 1), "no slip, positions up to $stale ms old: no good reading is thrown away (worst $worst ms)");
}

// Falcon Player's two offsets. The lights are sent for (position - mediaOffset) in 8.5, 9.5, 10.2 and 10.6 alike.
$behind = function ($settings) use ($song) {
    $A = lh_audio_new();
    for ($k = 0; $k < 9; $k++) lh_audio_follow($A, array('milliseconds_elapsed' => 1000 + 100 * $k) + $song, 5000 + 100 * $k, 5004 + 100 * $k, lh_audio_behind($settings));
    return (int) round($A['play']['start'] - 4002); // 0: the start of the sound as Falcon Player reports it, read in the middle of a 4 ms look
};
same($behind("volume = \"70\"\n"), 0, 'no offset set: the start is the position\'s');
same($behind("mediaOffset = \"250\"\n"), 250, 'mediaOffset 250: the lights run 250 ms behind, and the phones with them');
same($behind("mediaOffset = \"-250\"\n"), -250, 'mediaOffset -250: the lights run ahead, and the phones with them');
same($behind("globalMediaOffset = \"400\"\n"), 0, 'globalMediaOffset 400: Falcon Player has taken it off the position already, so it is not added back');
same($behind("globalMediaOffset = \"-400\"\n"), 0, 'globalMediaOffset -400: the position is untouched, and so is the start');
same($behind("globalMediaOffset = \"400\"\nmediaOffset = 120\n"), 120, 'both set: only mediaOffset counts');

// Light Hunt's server is 150 ms away each way. The hard limit on the clock is half the round trip, 150 ms; what is named is half of that.
$far = clock(array('fppd' => 'running', 'version' => '10.2', 'mode_name' => 'player', 'milliseconds_elapsed' => 0) + $song, null);
$far->io['status'] = function () use ($far) { $a = $far->t; $far->t += 4; return array($a, $far->t, array('milliseconds_elapsed' => (int) (floor(($far->t - 2 - 1000000) / 10) * 10)) + $far->status); };
$far->io['post'] = function ($key, $json) use ($far) {
    $a = $far->t;
    $far->t += 320;
    $far->posts[] = json_decode($json, true);
    return array($a, $far->t, array('code' => 200, 'json' => array('ok' => true, 'on' => true, 'serverTime' => (int) round(1700000000000 + $a + 160), 'tookMs' => 20), 'retryAfter' => null));
};
run($far, 1);
$said = array_values(array_filter($far->posts, function ($p) { return $p['state'] === 'playing'; }));
$last = end($said);
same(array($last !== false && $last['errorMs'] >= 75 && $last['errorMs'] <= 100, $last !== false && abs($last['startedAt'] - 1700001000000) <= 20), array(true, true),
    'a player 150 ms from Light Hunt names about a quarter of the round trip (' . json_encode($last['errorMs'] ?? null) . ' ms), and its start is right');

/* ---------- The agreed contract (ac36a31e3): pace, which play a stop names, the last song, MP3 and 10 minutes ---------- */

// A show with phone audio on: a playing song is reported at least every 5 seconds, since phones hear nothing after 15 s of silence.
$on = function ($name = 'A.mp3') use ($song) {
    $w = clock(array('fppd' => 'running', 'version' => '10.2', 'mode_name' => 'player') + $song, null);
    $w->name = $name;
    $w->from = $w->t;
    $w->at = array();
    $w->next = 'B.mp3';
    $w->io['next'] = function () use ($w) { return $w->next; };
    $w->io['status'] = function () use ($w) {
        $a = $w->t;
        $w->t += 4;
        $playing = $w->name !== null;
        return array($a, $w->t, ($playing ? array('current_song' => $w->name, 'current_sequence' => $w->name . '.fseq', 'milliseconds_elapsed' => (int) (floor(($w->t - 2 - $w->from) / 10) * 10)) : array('status_name' => 'idle', 'current_song' => '', 'current_sequence' => '')) + $w->status);
    };
    $w->io['post'] = function ($key, $json) use ($w) {
        $a = $w->t;
        $w->t += 60;
        $w->posts[] = json_decode($json, true);
        $w->at[] = $a;
        return array($a, $w->t, array('code' => 200, 'json' => array('ok' => true, 'on' => true, 'open' => true, 'serverTime' => (int) round(1700000000000 + $a + 30), 'tookMs' => 10), 'retryAfter' => null));
    };
    return $w;
};
$w = run($on(), 3);
$gaps = array();
foreach ($w->at as $k => $at) if ($k > 0 && $at - 1000000 > 30000) $gaps[] = $at - $w->at[$k - 1];
same(array(count($gaps) > 20, max($gaps) <= 5000, min($gaps) >= 3900), array(true, true, true), 'phone audio on, a song playing: a report every 4 to 5 seconds (longest gap ' . max($gaps) . ' ms)');

// A stop names the play that stopped, never the one about to start.
$w = run($on(), 0.5);
$first = end($w->posts)['instance'];
$w->name = null;
run($w, 0.2);
same(array(end($w->posts)['state'], end($w->posts)['instance'] ?? null), array('stopped', $first), 'the song ends: the stop names the play that was told');
$n = count($w->posts);
$w->name = 'B.mp3';
$w->from = $w->t;
run($w, 0.5);
$later = array_slice($w->posts, $n);
$second = end($later)['instance'];
same(array(end($later)['state'], $second !== $first), array('playing', true), 'the next song is told as a new play');
same(array_values(array_unique(array_map(function ($p) { return $p['instance'] ?? null; }, array_filter($later, function ($p) { return $p['state'] === 'stopped'; })))) === array($second), false,
    'and no stop on the way to it names the new play');
foreach (array_filter($later, function ($p) { return $p['state'] === 'stopped'; }) as $p) same($p['instance'] ?? null, $first, 'a stop before the new song: the old play\'s id');
$fresh = $on(null);
run($fresh, 0.7);
same(array(count($fresh->posts) > 0, isset(end($fresh->posts)['instance'])), array(true, false), 'after a restart nothing is known: the stop names no play, so it always counts');

// The show's last song: no next song is named.
$st = function ($more = array()) { return $more + array('status_name' => 'playing', 'current_playlist' => array('playlist' => 'Show', 'index' => '2', 'count' => '3')); };
$list = array('leadIn' => array(), 'mainPlaylist' => array(1, 2, 3), 'leadOut' => array());
$sched = function ($stop, $end) { return array('scheduler' => array('currentPlaylist' => array('playlistName' => 'Show', 'scheduledEndTime' => $end, 'stopType' => $stop))); };
$left = array('remaining' => 60);
same(lh_audio_ending($st(), $left, $list, 1000), false, 'the middle of a show: the next song is named');
same(lh_audio_ending($st(array('status_name' => 'stopping gracefully')), $left, $list, 1000), true, 'a graceful stop: this is the last song');
same(lh_audio_ending($st($sched(0, 1050)), $left, $list, 1000), true, 'the schedule ends during this song, which may finish: the last song');
same(lh_audio_ending($st($sched(1, 1050)), $left, $list, 1000), true, 'the schedule cuts this song off: the last song');
same(lh_audio_ending($st($sched(0, 1070)), $left, $list, 1000), false, 'the schedule ends after this song: one more comes');
same(lh_audio_ending($st($sched(2, 1050)), $left, $list, 1000), false, 'the schedule stops after this loop, and the loop is not over: one more comes');
same(lh_audio_ending($st(array('status_name' => 'stopping gracefully after loop')), $left, $list, 1000), false, 'stopping after this loop, on row 2 of 3: one more comes');
same(lh_audio_ending(array('status_name' => 'stopping gracefully after loop', 'current_playlist' => array('playlist' => 'Show', 'index' => '3', 'count' => '3')), $left, $list, 1000), true, 'and on the loop\'s last row: the last song');
same(lh_audio_ending($st(array('scheduler' => array('currentPlaylist' => array('playlistName' => 'Other', 'scheduledEndTime' => 1050, 'stopType' => 0)))), $left, $list, 1000), false, 'another playlist\'s schedule says nothing about this one');

// MP3 only, and 10 minutes at most.
same(LH_AUDIO_TYPES, array('mp3' => 'audio/mpeg'), 'only MP3 files are offered');
$long = function ($ms) use ($songs, $have) {
    $GLOBALS['asked'] = array();
    return lh_audio_send('r', array(
        'show' => function () use ($songs) { return array('songs' => $songs, 'unread' => array()); },
        'length' => function () use ($ms) { return $ms; },
        'post' => function ($path) use ($have) { $GLOBALS['asked'][] = $path; return $have() + array('errno' => 0); },
        'put' => function () { return 200; }, 'go' => function () { return true; }, 'wait' => function () {},
    ));
};
$doc = $long(600001);
same(array($doc['state'], $doc['done'], $doc['failed'], $GLOBALS['asked']), array('done', 0, array(array('name' => 'One.mp3', 'why' => 'Longer than 10 minutes. Phone audio can\'t take it.')), array()),
    'a song of over 10 minutes is not offered, and the page says why');
same($long(600000)['done'], 1, 'one of exactly 10 minutes goes');
$doc = $send(array('songs' => $songs, 'unread' => array()), function ($path, $n) {
    if (substr($path, -5) !== '/done') return array('code' => 200, 'json' => array('id' => 'id1', 'uploadUrl' => 'https://files.example/x'));
    return array('code' => 413, 'json' => array('error' => 'This song runs over 10 minutes.', 'code' => 'too_long'));
});
same(array($doc['failed'], count($GLOBALS['asked'])), array(array(array('name' => 'One.mp3', 'why' => 'This song runs over 10 minutes.')), 2), 'Light Hunt finds it too long after the upload: said once, never tried again');

// Light Hunt is down for an hour. A show without phone audio asks about as seldom as on a good day; one that uses it keeps trying.
foreach (array(array('code' => 503, 'json' => null), array('code' => 0, 'json' => null), array('code' => 200, 'json' => null), array('code' => 429, 'json' => null)) as $down) {
    lh_audio_forget(true);
    $w = clock($idle, $down);
    $looks = 0;
    $status = $w->io['status'];
    $w->io['status'] = function () use (&$looks, $status) { $looks++; return $status(); };
    run($w, 60);
    same(array(count($w->posts) <= 8, $looks <= 800), array(true, true), 'an hour of HTTP ' . $down['code'] . ', phone audio not open here: ' . count($w->posts) . ' calls to Light Hunt and ' . $looks . ' looks at Falcon Player');
}
lh_audio_forget(true);
touch(lh_file('audio-open.json'));
$w = run(clock($idle, array('code' => 503, 'json' => null)), 60);
same(count($w->posts) > 100, true, 'the same hour at a show that uses phone audio: it keeps trying (' . count($w->posts) . ' calls)');
lh_audio_forget(true);

/* ---------- The second review: sending and timing ---------- */

// 1. The daily pass turns over at noon where the show is, not at noon in PHP's own zone (UTC on the command line).
$zone = lh_show_zone();
date_default_timezone_set($zone === 'Asia/Tokyo' ? 'UTC' : 'Asia/Tokyo');
$noon = (new \DateTimeImmutable('today 12:00', new \DateTimeZone($zone)))->getTimestamp();
same(array(lh_audio_request($noon - 60) !== lh_audio_request($noon + 60), lh_audio_request($noon + 60) === lh_audio_request($noon + 86400 - 120)), array(true, true),
    "a new pass at noon in the show's zone ($zone), and none for the next 24 hours, whatever zone PHP counts in");
date_default_timezone_set('UTC');

// 2. A show starts during a fast upload: it ends at once, and the file goes again slowly without using up a try.
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$sink = proc_open(array(PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); $c = stream_socket_accept($s, 20); $n = 0; while ($c && !feof($c)) { $n += strlen((string) fread($c, 65536)); usleep(40000); } echo $n;'),
    array(1 => array('pipe', 'w')), $pipes);
usleep(400000);
file_put_contents("$tmp/music/Big.mp3", str_repeat('b', 12 * 1048576));
$began = lh_audio_ms();
$code = lh_audio_put("http://127.0.0.1:$port/x", array('path' => "$tmp/music/Big.mp3", 'type' => 'audio/mpeg', 'bytes' => 12 * 1048576), function () { return true; },
    function () use ($began) { return lh_audio_ms() - $began > 900; });
$took = lh_audio_ms() - $began;
$got = (int) stream_get_contents($pipes[1]);
proc_close($sink);
unlink("$tmp/music/Big.mp3");
same(array($code, $took < 4000, $got < 12 * 1048576), array(LH_AUDIO_CUT, true, true), 'a show that starts one second into a fast upload ends it (' . round($took) . ' ms, ' . round($got / 1048576, 1) . ' of 12 MB had gone)');
$cut = 0;
$GLOBALS['asked'] = array();
$doc = lh_audio_send('r', array(
    'show' => function () use ($songs) { return array('songs' => $songs); },
    'length' => function () { return 180000; },
    'post' => function ($path) { $GLOBALS['asked'][] = $path; return array('code' => 200, 'json' => substr($path, -5) === '/done' ? array('ok' => true) : array('id' => 'id1', 'uploadUrl' => 'https://files.example/x'), 'errno' => 0); },
    'put' => function () use (&$cut) { return $cut++ ? 200 : LH_AUDIO_CUT; },
    'go' => function () { return true; },
    'wait' => function () {},
));
same(array($doc['state'], $doc['sent'], $doc['failed'], $GLOBALS['asked']), array('done', 1, array(), array('/api/relay/audio/song', '/api/relay/audio/song', '/api/relay/audio/song/done')),
    'the file is offered and sent again at once, and nothing counts as failed');

// 2. A line that this player's own upload makes slow one way: the clock keeps its last good answer beside the newest twelve.
$A = lh_audio_new();
for ($k = 0; $k < 3; $k++) lh_audio_sample($A, 1000 + 4000 * $k, 1060 + 4000 * $k, 500030 + 4000 * $k, 0); // quiet: 30 ms each way, the truth is +499000
for ($k = 3; $k < 40; $k++) lh_audio_sample($A, 1000 + 4000 * $k, 1330 + 4000 * $k, 500300 + 4000 * $k, 0); // 300 ms up, 30 down
$now = 1330 + 4000 * 39;
$with = lh_audio_offset($A['samples'], $now, $A['best']);
$without = lh_audio_offset($A['samples'], $now);
same(array(abs($with['add'] - 499000) < 45, abs($without['add'] - 499000) > 100), array(true, true),
    'two and a half minutes of a slow uplink: ' . round($with['add'] - 499000) . ' ms off with the kept answer, ' . round($without['add'] - 499000) . ' ms without');
// The same through the clock process: 30 s of a quiet line, then two and a half minutes with 300 ms on the way up.
$w = $on();
$w->io['post'] = function ($key, $json) use ($w) {
    $a = $w->t;
    $up = $a - $w->from < 30000 ? 30 : 300;
    $w->t += $up + 30;
    $w->posts[] = json_decode($json, true);
    return array($a, $w->t, array('code' => 200, 'json' => array('ok' => true, 'on' => true, 'open' => true, 'serverTime' => (int) round(1700000000000 + $a + $up), 'tookMs' => 0), 'retryAfter' => null));
};
run($w, 0.4);
$quiet = end($w->posts)['startedAt'];
run($w, 2.6);
$off = end($w->posts)['startedAt'] - $quiet;
same(abs($off) < 25, true, 'the start told moves ' . $off . ' ms when the line turns slow (it was 135 without the kept answer)');
lh_audio_sample($A, 300000, 300020, 800500, 0); // Light Hunt's clock was set: the kept answer no longer fits
same($A['best']['at'], 300020, 'an answer that contradicts the kept one takes its place');

// 3. No connection: the pass stays open for the poller's next try, and two songs in a row end it early.
$three = array($songs[0], array('name' => 'Two.mp3') + $songs[0], array('name' => 'Three.mp3') + $songs[0]);
same($send(array('songs' => $three), function () { return array('code' => 0); }), null, 'Light Hunt can\'t be reached: the pass is not done');
$doc = lh_read_json('audio-songs.json');
same(array($doc['state'], $doc['offline'] ?? null, count($doc['failed']), count($GLOBALS['asked'])), array('sending', true, 2, 8), 'it stays open, says so, and stops after two songs in a row (8 calls, not 12)');
$doc = $send(array('songs' => $three), function ($path, $n) use ($have) { return $n <= 4 ? array('code' => 503) : $have(); });
same(array($doc, lh_read_json('audio-songs.json')['done']), array(null, 2), 'one song lost to a bad minute: the others still go, and the pass stays open for that one');
$doc = $send(array('songs' => $three), function ($path, $n) use ($have) { return $n === 1 ? array('code' => 413, 'json' => array('error' => 'Too large.')) : $have(); });
same(array($doc['state'], count($doc['failed'])), array('done', 1), 'a file Light Hunt refuses is not a lost connection: done, with the reason');

// 4. Two files with the same name in different folders are one song to Light Hunt: the second is skipped, with a clear line.
same(array(lh_audio_name_key('Halloween/Intro.mp3'), lh_audio_name_key('C:\\Show\\Wizards  in Winter.MP3'), lh_audio_name_key('a/b/Intro.MP3') === lh_audio_name_key('intro.mp3')),
    array('intro', 'wizards in winter', true), 'Light Hunt\'s name for a file: no folder, no extension, no capitals');
foreach (array('Halloween', 'Christmas') as $dir) {
    @mkdir("$tmp/music/$dir");
    file_put_contents("$tmp/music/$dir/Intro.mp3", $dir);
}
$rows = function ($names) { return array('code' => 200, 'json' => array('mainPlaylist' => array_map(function ($n) { return $n === null ? array('type' => 'sequence', 'sequenceName' => 'Static.fseq') : array('type' => 'both', 'sequenceName' => 'x.fseq', 'mediaName' => $n); }, $names))); };
$show = lh_audio_songs_of(array('October' => $rows(array('Halloween/Intro.mp3', 'One.mp3')), 'December' => $rows(array('Christmas/Intro.mp3', 'One.mp3'))));
same(array(array_column($show['songs'], 'name'), $show['skipped']), array(array('Halloween/Intro.mp3', 'One.mp3'),
    array(array('name' => 'Christmas/Intro.mp3', 'why' => 'Same name as Halloween/Intro.mp3. Phone audio keeps one song per name, so rename one of the two files.'))),
    'the first is sent, the second is named on the tab, and a file used in both playlists is one song');

// The owner whose sound plays on another player: the tab says why there is nothing to send.
$show = lh_audio_songs_of(array('Show' => $rows(array(null, null))));
same(array($show['songs'], $show['silent']), array(array(), 2), 'playlists with sequences and no sound files: counted, so the tab can say so');
same(substr_count((string) file_get_contents(__DIR__ . '/../js/phone-audio.js'), 'If your sound plays on another player (multisync), phone audio can\\\'t follow it.'), 1, 'and the tab does');

// 5. A "playing" report that may or may not have arrived: the next stop names no play, so Light Hunt can't drop it.
$w = run($on(), 0.5);
$post = $w->io['post'];
$w->name = 'B.mp3';
$w->from = $w->t;
$w->io['post'] = function ($key, $json) use ($w, $post) { $r = $post($key, $json); return (end($w->posts)['state'] ?? null) === 'playing' ? array($r[0], $r[0] + 4000, array('code' => 0, 'json' => null, 'retryAfter' => null)) : $r; };
run($w, 0.2);
$w->name = null;
$n = count($w->posts);
run($w, 0.2);
$stops = array_values(array_filter(array_slice($w->posts, $n), function ($p) { return $p['state'] === 'stopped'; }));
same(array(count($stops) > 0, array_key_exists('instance', $stops[0] ?? array('instance' => 1))), array(true, false), 'the song changed, the report about it timed out, the show paused: the stop carries no play id');
$w->io['post'] = $post;
$w->name = 'C.mp3';
$w->from = $w->t;
run($w, 0.3);
$told = end($w->posts)['instance'];
$w->name = null;
run($w, 0.2);
same(end($w->posts), array('state' => 'stopped', 'instance' => $told, 'next' => 'B.mp3'), 'after a report that did arrive, a stop names the play again');

// 6. The last song of the night.
$list = array('repeat' => 1, 'loopCount' => 3, 'mainPlaylist' => array(array('type' => 'both'), array('type' => 'both')));
$playing = array('status_name' => 'playing', 'current_playlist' => array('playlist' => 'Show', 'index' => '2'), 'seconds_remaining' => '30');
same(array(lh_audio_ending($playing, array(), $list, 1000), lh_audio_ending(array('current_playlist' => array('playlist' => 'Show', 'index' => '1')) + $playing, array(), $list, 1000),
    lh_audio_ending($playing, array(), array('loopCount' => 0) + $list, 1000)), array(true, false, false), 'a playlist with a number of loops: no next song on its last row, where Falcon Player may stop');
$w = run($on(), 0.5);
same(end($w->posts)['next'], 'B.mp3', 'a next song while the show goes on');
$w->status = array('status_name' => 'stopping gracefully') + $w->status;
$w->io['status'] = (function ($status) use ($w) { return function () use ($status, $w) { $r = $status(); $r[2] = array('status_name' => 'stopping gracefully') + $r[2]; return $r; }; })($w->io['status']);
run($w, 0.1);
same(end($w->posts)['next'], null, 'Stop gracefully pressed since the poller last looked: the clock\'s own look takes the next song away');
$sched = array('status_name' => 'playing', 'current_playlist' => array('playlist' => 'Show', 'index' => '1'),
    'scheduler' => array('currentPlaylist' => array('playlistName' => 'Show', 'scheduledEndTime' => 1031, 'stopType' => 0)));
same(array(lh_audio_ending($sched, array('remaining' => 30), array(), 1000), lh_audio_ending($sched, array('remaining' => 28), array(), 1000)), array(true, false),
    'a song that ends within the second the schedule ends in: no next song');

// 7. Nothing plays: a show with phone audio on asks again every 7 minutes, so a switch-off in Show tools is heard in daylight.
lh_audio_forget(true);
touch(lh_file('audio-open.json'));
$w = $on();
$w->name = null;
run($w, 60);
same(array(count($w->posts) >= 8, count($w->posts) <= 10), array(true, true), 'an hour of nothing at a show with phone audio on: ' . count($w->posts) . ' calls');
lh_audio_forget(true);
$w = $on();
$w->name = null;
$open = $w->io['post'];
$w->io['post'] = function ($key, $json) use ($open) { $r = $open($key, $json); unset($r[2]['json']['open']); return $r; };
run($w, 60);
same(count($w->posts), 1, 'the same hour where phone audio is not open: one call, as before');
lh_audio_forget(true);

// 8. A new press never waits, and a songs process that was told to stop is not a failure.
$running = array('songs' => proc_open(array(PHP_BINARY, '-r', 'exit(' . LH_AUDIO_TOLD . ');'), array(), $p), 'songs at' => 0, 'songs for' => 'old@day', 'clock wait' => INF, 'clock for' => lh_audio_request());
sleep(2); // not asked with proc_get_status here: before PHP 8.3 only the first call after the end gives the exit code
touch(lh_file('stopped')); // nothing is really started here
lh_write_json('audio-songs.json', array('request' => 'old@day', 'state' => 'sending'));
lh_audio_spawn($running);
same(array($running['songs fails'], isset($running['songs'])), array(0, false), 'told to stop in the middle of a pass: no failure counted');
$running = array('songs' => proc_open(array(PHP_BINARY, '-r', 'exit(0);'), array(), $p), 'songs at' => 0, 'songs for' => 'old@day', 'clock wait' => INF, 'clock for' => lh_audio_request());
sleep(2);
lh_audio_spawn($running);
same(array($running['songs fails'], $running['songs wait'] > hrtime(true) / 1e9 + 200), array(1, true), 'ended without a result: counted, and the same pass waits 5 minutes');
@unlink(lh_file('stopped'));
$source = (string) file_get_contents(__DIR__ . '/../lib/audio.php');
same(array(substr_count($source, '$held = $now < ($running["$job wait"] ?? 0) && $request === ($running["$job for"] ?? null);'), substr_count($source, '"$job fails"] ?? 0) > 0)')), array(1, 0),
    'but only that pass: a new press of the button starts at once');
same(substr_count((string) file_get_contents(__DIR__ . '/../audio-run.php'), 'exit($go() && lh_audio_request() === $request ? 0 : LH_AUDIO_TOLD);'), 1, 'and the songs process says when it was told to stop');

// 9. Small ones: a named song that never starts is not looked at ten times a second for long, and the last word is a stop.
$A = lh_audio_new();
$A['song'] = 'A.mp3';
$A['since'] = 0.0;
$stuck = array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => 'A.mp3');
same(array(lh_audio_pause($A, $stuck, 3000), lh_audio_pause($A, $stuck, 9000)), array(100, 1000), 'ten looks a second for the first 8 seconds of a song without a start, then one');
$w = run($on(), 0.5);
$told = end($w->posts)['instance'];
$n = count($w->posts);
same(array(lh_audio_bye($w->A, $w->io), array_slice($w->posts, $n)), array(true, array(array('state' => 'stopped', 'instance' => $told, 'next' => null))), 'the clock process ends during a song: one last stop, for that play');
$w = $on();
$w->name = null;
run($w, 0.2);
$n = count($w->posts);
same(array(lh_audio_bye($w->A, $w->io), count($w->posts) - $n), array(false, 0), 'nothing was playing: nothing more is sent');
$w = run($on(), 0.5);
$n = count($w->posts);
rename(lh_file('config.json'), lh_file('config.keep'));
same(array(lh_audio_bye($w->A, $w->io), count($w->posts) - $n), array(false, 0), 'after an unpair: nothing is sent, not even a stop');
rename(lh_file('config.keep'), lh_file('config.json'));
same(substr_count((string) file_get_contents(__DIR__ . '/../audio-run.php'), 'lh_audio_bye($state, $io);'), 1, 'and the process calls it on its way out');
lh_audio_forget(true);

// The page: the Phone audio tab is hidden in the markup, and only the status's audioTab shows it.
$page = (string) file_get_contents(__DIR__ . '/../status.php');
same(array(preg_match('/<button[^>]*class="[^"]*\bd-none\b[^"]*"[^>]*id="lh-tab-audio"/', $page), substr_count($page, "show('lh-tab-audio', !!s.audioTab)")), array(1, 1),
    'the tab starts hidden for every owner, and shows only when Light Hunt says phone audio is open');

// Transport tuning: persistent cURL handle uses HTTP/2 over TLS, TCP_NODELAY, and TCP_KEEPALIVE.
$audioLib = (string) file_get_contents(__DIR__ . '/../lib/audio.php');
same(array(
    substr_count($audioLib, 'CURL_HTTP_VERSION_2TLS') >= 2,
    substr_count($audioLib, 'CURLOPT_TCP_NODELAY => true') >= 1,
    substr_count($audioLib, 'CURLOPT_TCP_KEEPALIVE') >= 2,
), array(true, true, true), 'lh_audio_http enables HTTP/2 TLS, TCP_NODELAY, and TCP_KEEPALIVE');

// 10. Adaptive 2-parameter clock-skew hull tracker (-3,000 ppm over 120 s).
$baseSrv = 1766600000000.0;
$shortA = lh_audio_new();
for ($k = 0; $k < 10; $k++) {
    $tAsk = 10000.0 + $k * 4000.0;
    $tAns = $tAsk + 20.0;
    $tMid = ($tAsk + $tAns) / 2.0;
    $trueOff = $baseSrv - 0.003 * ($tMid - 10000.0);
    lh_audio_sample($shortA, $tAsk, $tAns, $tMid + $trueOff, 2.0);
}
same($shortA['skewPpm'], 0.0, 'skew tracker: short 36 s session keeps skewPpm=0 (inactive)');
same($shortA['skewDrift'], LH_AUDIO_DRIFT, 'skew tracker: short session keeps baseline LH_AUDIO_DRIFT');

$driftA = lh_audio_new();
$t0Sim = 100000.0;
for ($k = 0; $k <= 15; $k++) {
    $tAsk = $t0Sim + $k * 4000.0;
    $tAns = $tAsk + 20.0;
    $tMid = ($tAsk + $tAns) / 2.0;
    $trueOff = $baseSrv - 0.003 * ($tMid - $t0Sim);
    lh_audio_sample($driftA, $tAsk, $tAns, $tMid + $trueOff, 2.0);
    if ($k === 14) {
        same($driftA['skewPpm'], 0.0, 'skew tracker: inactive at 56 s (< 60 s span)');
    }
}
same(abs($driftA['skewPpm'] - (-3000.0)) <= 25.0, true, 'skew tracker: locks to -3000 ppm at 60 s span (got ' . round($driftA['skewPpm'], 1) . ')');
$anchorAt = $driftA['best']['at'];
// Phase 2 (64..120 s): asymmetric congested 200 ms RTT (+180 out / +20 back) while clock keeps drifting -3,000 ppm.
for ($k = 16; $k <= 30; $k++) {
    $tAsk = $t0Sim + $k * 4000.0;
    $tAns = $tAsk + 200.0;
    $tSrvLocal = $tAsk + 180.0;
    $trueOffSrv = $baseSrv - 0.003 * ($tSrvLocal - $t0Sim);
    lh_audio_sample($driftA, $tAsk, $tAns, $tSrvLocal + $trueOffSrv, 2.0);
}
same($driftA['best']['at'], $anchorAt, 'skew tracker: sharp low-RTT anchor is never dropped across 60 s of -3000 ppm drift + congestion');
$tCheck = $t0Sim + 120200.0;
$trueOffEnd = $baseSrv - 0.003 * ($tCheck - $t0Sim);
$offEnd = lh_audio_offset($driftA['samples'], $tCheck, $driftA['best'], $driftA['skewPpm'], $driftA['skewDrift']);
$actualErr = abs($offEnd['add'] - $trueOffEnd);
same($actualErr < 10.0, true, 'skew tracker: 120 s -3000 ppm drifting clock stays tightly locked (err ' . round($actualErr, 2) . ' ms)');
same($offEnd['error'] >= $actualErr, true, 'skew tracker: reported error bound conservatively covers actual error');

// Extreme drift clamps to [-5000, +5000] ppm; step jump resets skew cleanly.
$clampA = lh_audio_new();
for ($k = 0; $k <= 16; $k++) {
    $tAsk = $t0Sim + $k * 4000.0;
    $tAns = $tAsk + 20.0;
    $tMid = ($tAsk + $tAns) / 2.0;
    lh_audio_sample($clampA, $tAsk, $tAns, $tMid + $baseSrv - 0.008 * ($tMid - $t0Sim), 2.0);
}
same($clampA['skewPpm'] >= -5000.0 && $clampA['skewPpm'] <= 5000.0, true, 'skew tracker: extreme drift clamps to [-5000, +5000] ppm');
lh_audio_sample($driftA, $tCheck + 4000.0, $tCheck + 4020.0, $tCheck + 4010.0 + $trueOffEnd + 2000.0, 2.0);
same($driftA['skewPpm'], 0.0, 'skew tracker: +2000 ms clock step jump resets skewPpm to 0');
$offJump = lh_audio_offset($driftA['samples'], $tCheck + 4020.0, $driftA['best'], $driftA['skewPpm'], $driftA['skewDrift']);
same(abs($offJump['add'] - ($trueOffEnd + 2000.0)) < 15.0, true, 'skew tracker: clock step jump immediately tracks new offset');

// 11. Zero-delay FPP next bus (lh_vote_next_write / lh_vote_next_read / lh_audio_read_next).
$busDir = "$tmp/vote-bus";
mkdir($busDir, 0700, true);
$tBus = 1766700000.0;
lh_write_json('status.json', array('nextMedia' => 'Old.mp3', 'nextClipFirst' => false, 'statusAt' => $tBus), 0644);
same(lh_audio_read_next($busDir, $tBus + 1.0), array('nextMedia' => 'Old.mp3', 'clipFirst' => false), 'vote-next bus: falls back to status.json when absent');
same(lh_vote_next_write('Winner.mp3', true, $busDir, $tBus + 0.05), true, 'vote-next bus: atomic write succeeds');
same(glob("$busDir/*.tmp"), array(), 'vote-next bus: atomic write leaves no leftover .tmp files');
same(lh_vote_next_read($busDir, $tBus + 0.1), array('nextMedia' => 'Winner.mp3', 'clipFirst' => true, 'at' => $tBus + 0.05), 'vote-next bus: read returns fresh winner + clipFirst');
same(lh_audio_read_next($busDir, $tBus + 0.1), array('nextMedia' => 'Winner.mp3', 'clipFirst' => true), 'vote-next bus: immediate pickup beats stale status.json');
same(lh_vote_next_read($busDir, $tBus + 31.0), null, 'vote-next bus: expires after 30 s');
same(lh_audio_read_next($busDir, $tBus + 31.0), array('nextMedia' => 'Old.mp3', 'clipFirst' => false), 'vote-next bus: expired file falls back cleanly to status.json');
lh_write_json('status.json', array('nextMedia' => 'Refreshed.mp3', 'nextClipFirst' => false, 'statusAt' => $tBus + 2.0), 0644);
same(lh_audio_read_next($busDir, $tBus + 2.1), array('nextMedia' => 'Refreshed.mp3', 'clipFirst' => false), 'vote-next bus: newer status.json takes precedence');
lh_vote_next_write(null, false, $busDir, $tBus + 2.2);
same(lh_audio_read_next($busDir, $tBus + 2.25), array('nextMedia' => null, 'clipFirst' => false), 'vote-next bus: explicit clear overrides status.json immediately');
file_put_contents(lh_vote_next_path($busDir), '{not json');
same(lh_vote_next_read($busDir, $tBus + 2.3), null, 'vote-next bus: corrupt JSON degrades cleanly to null');
same(lh_vote_next_write('X.mp3', false, "$busDir/missing-dir", $tBus + 2.3), false, 'vote-next bus: missing directory returns false safely');
same(substr_count((string) file_get_contents(__DIR__ . '/../audio-run.php'), 'lh_audio_read_next()') >= 2, true, 'audio-run.php reads next/clipFirst through lh_audio_read_next()');

// Integration: lh_vote_play() publishes to vote-next bus immediately when queueing a winner.
$pairCfg = array('key' => 'lhr_bus_test_key_000000000000000000000000000000', 'displayId' => 9, 'pairedAt' => '2026-12-26T00:00:00Z');
lh_write_json('config.json', $pairCfg);
$S = lh_new_state();
$S['vote']['pair'] = lh_handoff_pair($pairCfg);
$busPlaylist = array('mainPlaylist' => array(
    array('type' => 'both', 'sequenceName' => 'Now.fseq', 'mediaName' => 'Now.mp3'),
    array('type' => 'both', 'sequenceName' => 'Picked.fseq', 'mediaName' => 'Picked.mp3'),
));
$busFpp = array('status_name' => 'playing', 'current_playlist' => array('playlist' => 'Show', 'index' => '1'), 'repeat_mode' => 1);
$busIo = array(
    'playlistRaw' => function () use ($busPlaylist) { return $busPlaylist; },
    'command' => function () { return true; },
);
@unlink(lh_vote_next_path());
lh_vote_play($S, $busFpp, 'Show', 'round-1', 'Picked.fseq', $busIo, 100);
$busPublished = lh_vote_next_read();
same(array($busPublished['nextMedia'] ?? null, $busPublished['clipFirst'] ?? null), array('Picked.mp3', false), 'lh_vote_play publishes winning song to vote-next bus immediately');

// 12. Post-shoutout fast cadence, stale elapsed rejection, and standalone shout-out next preservation.
$shoutId = '9a7e0c1d-2e3f-4a5b-8c1e-5d4a4b6f9a7e';
$shoutFpp = function ($ms, $rem) use ($shoutId) {
    return array(
        'fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing',
        'current_song' => LH_SHOUT_PREFIX . $shoutId . '.wav',
        'current_sequence' => LH_SHOUT_PREFIX . $shoutId . '.fseq',
        'milliseconds_elapsed' => $ms, 'seconds_remaining' => (string) $rem,
    );
};
$shA = lh_audio_new();
// Song A playing first.
for ($k = 0; $k < 4; $k++) {
    $t = 1000.0 + $k * 100.0;
    lh_audio_follow($shA, array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => 'A.mp3', 'milliseconds_elapsed' => 5000 + $k * 100), $t, $t + 4.0);
}
same($shA['play']['name'] ?? null, 'A.mp3', 'post-shoutout: Song A settled before shout-out');
// Shout-out starts: previous play clears immediately (no 500 ms hold) and shout-out settles in 3 reads.
for ($k = 0; $k < 3; $k++) {
    $t = 2000.0 + $k * 100.0;
    lh_audio_follow($shA, $shoutFpp(100 + $k * 100, 4), $t, $t + 4.0);
}
same($shA['play'], null, 'post-shoutout: Song A play clears immediately when shout-out begins');
same(is_array($shA['shout']) && $shA['shout']['startedAt'] !== null, true, 'post-shoutout: shout-out settles cleanly');
// Final 2 s of shout-out polls at 100 ms.
same(lh_audio_pause($shA, $shoutFpp(2500, 1.5), 4500.0), 100, 'post-shoutout: final 2 s of shout-out polls at 100 ms');
// Shout-out ends into dark tail / All Lights Off / brief idle handover: polls at 100 ms for 5 s (never 200 ms or 2000 ms).
$darkFpp = array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => '', 'current_sequence' => LH_SHOUT_DARK);
lh_audio_follow($shA, $darkFpp, 6000.0, 6004.0);
same(lh_audio_pause($shA, $darkFpp, 6100.0), 100, 'post-shoutout: dark tail right after shout-out polls at 100 ms');
$idleFpp = array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'idle', 'current_song' => '', 'current_sequence' => '');
same(lh_audio_pause($shA, $idleFpp, 6200.0), 100, 'post-shoutout: brief idle handover right after shout-out still polls at 100 ms (not 2000 ms)');
same(lh_audio_pause($shA, $idleFpp, 11500.0), 2000, 'post-shoutout: idle handover relaxes back to 2000 ms after 5 s');
// Song B starts with one stale FPP 10.2 elapsed reading (4200 ms from shout-out!), followed by real 50/150/250 ms reads:
// must NOT get trapped in a 1200 ms odd-buffer!
lh_audio_follow($shA, array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => 'B.mp3', 'milliseconds_elapsed' => 4200), 6300.0, 6304.0);
lh_audio_follow($shA, array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => 'B.mp3', 'milliseconds_elapsed' => 50), 6400.0, 6404.0);
lh_audio_follow($shA, array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => 'B.mp3', 'milliseconds_elapsed' => 150), 6500.0, 6504.0);
lh_audio_follow($shA, array('fppd' => 'running', 'version' => '10.2', 'status_name' => 'playing', 'current_song' => 'B.mp3', 'milliseconds_elapsed' => 250), 6600.0, 6604.0);
same($shA['play']['name'] ?? null, 'B.mp3', 'post-shoutout: Song B settles in ~200 ms even after a stale shout-out elapsed read');
same(abs(($shA['play']['start'] ?? 0) - 6352.0) < 10.0, true, 'post-shoutout: Song B start matches real position (not stale shout-out position)');
same($shA['shoutEndedAt'], null, 'post-shoutout: shoutEndedAt clears once Song B settles');

// Standalone shout-out preserves nextMedia across shout-out playback even when FPP inserted playlist has empty upNext.
$S2 = lh_new_state();
$S2['playlist'] = $busPlaylist;
$S2['vote']['say'] = array('id' => $shoutId, 'media' => LH_SHOUT_PREFIX . $shoutId . '.wav', 'at' => 100, 'name' => null, 'seconds' => 4, 'from' => null, 'nextMedia' => 'Picked.mp3');
$shoutReport = lh_build_report($shoutFpp(100, 4)); // empty upNext because count=4 !== playlist total
lh_vote_follow($S2, $shoutFpp(100, 4), $shoutReport, array(), 105);
same(lh_audio_next($S2['vote'], $shoutReport, $S2['playlist']), 'Picked.mp3', 'standalone shout-out: preserves nextMedia while shout-out plays');
same(lh_audio_clip_first($S2['vote']), false, 'standalone shout-out: clipFirst clears once shout-out starts');
$afterReport = lh_build_report(array('status_name' => 'playing', 'current_song' => 'Picked.mp3', 'current_sequence' => 'Picked.fseq'));
lh_vote_follow($S2, array('status_name' => 'playing', 'current_song' => 'Picked.mp3', 'current_sequence' => 'Picked.fseq'), $afterReport, array(), 110);
same($S2['vote']['shoutNext'], null, 'standalone shout-out: shoutNext clears once post-shoutout song begins');

if ($failed) {
    echo "$failed of $count phone audio rule checks failed\n";
    exit(1);
}
echo "OK: $count phone audio rule checks passed\n";

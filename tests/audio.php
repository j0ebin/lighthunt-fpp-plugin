<?php
/**
 * Phone audio against a make-believe Falcon Player and a make-believe Light Hunt, on a make-believe clock, so an evening takes a
 * moment. The player answers the way FPP 10.2 was seen to on 2026-12-24: its position trails the sound, sits at 0 until the sound
 * comes out, and for up to 0.7 seconds after a change it can name the song before or show its position. Light Hunt is slow, far
 * away and sometimes gone, and its clock has nothing to do with the player's.
 * Run: php fpp-plugin/tests/audio.php [how many evenings, 10 when left out]
 */
namespace LightHunt;

$media = sys_get_temp_dir() . '/lh-audio-' . bin2hex(random_bytes(6));
$data = $media . '/plugindata/lighthunt-fpp-plugin';
foreach (array($data, $media . '/logs', $media . '/music', $media . '/shm') as $d) mkdir($d, 0700, true);
register_shutdown_function(function () use ($media) { exec('rm -r ' . escapeshellarg($media)); });
putenv("FPP_MEDIA_DIR=$media");
putenv("LIGHTHUNT_SHM_DIR=$media/shm");
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
require __DIR__ . '/../api.php';

$count = 0;
function same($got, $want, $what)
{
    global $count;
    $count++;
    if ($got !== $want) {
        fwrite(STDERR, "FAIL: $what\n  got:  " . json_encode($got) . "\n  want: " . json_encode($want) . "\n");
        exit(1);
    }
}
function ok($yes, $what) { same((bool) $yes, true, $what); }
function between($lo, $hi) { return $lo + ($hi - $lo) * mt_rand() / mt_getrandmax(); }

const KEY = 'lhr_kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
const LH_AHEAD = 1766600000000.0; // Light Hunt's clock minus the player's: anything at all

/** One evening. $items: [name or null for silence, seconds, FPP's state in a silence, [[at second, ms the sound jumps back], ...]]. */
class Evening
{
    public $t = 5000000.0;
    public $from;
    public $end;
    public $line = array();
    public $posts = array();
    public $looks = 0;
    public $odd = true;               // the player's confusing first moments after a change
    public $gone = array();           // [from, to] ms from the start: no connection
    public $on = true;
    public $code = 200;
    public $took = null;              // ms Light Hunt works on a report. Null: anything from 20 to 400
    public $tellsTook = true;
    public $tellsTime = true;
    public $way = array(15, 70);      // ms one way
    public $quick = array(2, 9);      // ms for Falcon Player to answer

    public function __construct($items)
    {
        $this->from = $this->t;
        $t = $this->t + 3000;
        foreach ($items as $i) {
            $sound = $t + ($i[0] === null ? 0 : between(20, 400)); // the sound needs a moment
            $this->line[] = array('name' => $i[0], 'at' => $t, 'sound' => $sound, 'end' => $sound + 1000 * $i[1], 'ppm' => between(-120, 120),
                'status' => $i[2] ?? 'playing', 'confused' => $t + between(0, 700), 'how' => mt_rand(0, 2), 'moves' => $i[3] ?? array());
            $t = $sound + 1000 * $i[1] + between(0, 60);
        }
        $this->end = $t;
    }

    /** What plays at this moment, and what played before it. */
    public function item($t)
    {
        $was = null;
        foreach ($this->line as $i) {
            if ($t < $i['at']) return array(null, $was);
            if ($t < $i['end']) return array($i, $was);
            $was = $i;
        }
        return array(null, $was);
    }

    /** The start a listener has to keep to: the moment minus the true position of the sound. */
    public function start($i, $t)
    {
        $moved = 0;
        foreach ($i['moves'] as $m) if ($t >= $i['sound'] + 1000 * $m[0]) $moved += $m[1];
        return $t - ($t - $i['sound']) * (1 + $i['ppm'] / 1e6) + $moved;
    }

    public function status($t)
    {
        list($i, $was) = $this->item($t);
        $doc = array('status_name' => $t < $this->end && $t > $this->from + 3000 ? 'playing' : 'idle', 'current_song' => '', 'current_sequence' => '', 'seconds_played' => '0',
            'seconds_remaining' => '0', 'milliseconds_elapsed' => 0, 'current_playlist' => array('playlist' => 'Show', 'index' => '1', 'count' => '9'));
        if (!$i) return $doc;
        if ($i['name'] === null) return array('status_name' => $i['status']) + $doc;
        $name = $i['name'];
        // Its loop runs every 10 ms, the sound card takes 23 ms at a time, and the answer is cut to 10 ms.
        $ms = max(0, floor(floor((floor($t / 10) * 10 - $this->start($i, $t)) / 23.2) * 23.2 / 10) * 10);
        if ($this->odd && $was && $was['name'] !== null && $t < $i['confused']) {
            if ($i['how'] === 0 && strpos($was['name'], LH_SHOUT_PREFIX) === 0) {
                // After a clip it can name the song before the clip.
                foreach ($this->line as $x) if ($x['at'] < $was['at'] && $x['name'] !== null) $name = $x['name'];
            } elseif ($i['how'] === 1 && $t < $i['at'] + 150) {
                $ms = floor(($was['end'] - $was['sound']) / 10) * 10; // the new name with the old position
            } elseif ($i['how'] === 2 && $t < $i['at'] + 100) {
                $name = $was['name']; // the finished song again at 0:00
                $ms = 0;
            }
        }
        return array('current_song' => $name, 'current_sequence' => $name . '.fseq', 'milliseconds_elapsed' => (int) $ms, 'seconds_played' => (string) intdiv((int) $ms, 1000),
            'seconds_remaining' => (string) max(0, intdiv((int) ($i['end'] - $t), 1000))) + $doc;
    }

    public function io()
    {
        return array(
            'status' => function () {
                $a = $this->t;
                $this->t += mt_rand(1, 50) === 1 ? between(50, 400) : between(...$this->quick);
                $doc = $this->status($this->t);
                $this->t += mt_rand(1, 50) === 1 ? between(20, 200) : between(...$this->quick);
                $this->looks++;
                return array($a, $this->t, $doc);
            },
            'post' => function ($key, $json) {
                same($key, KEY, 'the pairing key');
                $a = $this->t;
                foreach ($this->gone as $g) {
                    if ($a >= $this->from + $g[0] && $a < $this->from + $g[1]) {
                        $this->t += between(5, 4000);
                        return array($a, $this->t, array('code' => 0, 'json' => null, 'retryAfter' => null));
                    }
                }
                $heard = $a + between(...$this->way) + (mt_rand(1, 30) === 1 ? between(300, 1500) : 0);
                $took = $this->took ?? between(20, 400);
                $this->posts[] = array('at' => $heard, 'sent' => $a, 'json' => $json) + json_decode($json, true);
                $this->t = $heard + $took + between(...$this->way);
                $reply = array('ok' => true, 'on' => $this->on, 'serverTime' => (int) round(LH_AHEAD + $heard + $took / 2)) + ($this->tellsTook ? array('tookMs' => (int) round($took)) : array());
                if (!$this->tellsTime) unset($reply['serverTime']);
                return array($a, $this->t, array('code' => $this->code, 'json' => $this->code === 200 ? $reply : array('error' => 'no'), 'retryAfter' => null));
            },
            'next' => function () { return null; },
            'shift' => function () { return 0; },
        );
    }

    public function play(&$A = null, $until = null)
    {
        $A = $A ?? lh_audio_new();
        $io = $this->io();
        while ($this->t < ($until === null ? $this->end + 15000 : $this->from + $until)) {
            $wait = lh_audio_tick($A, $io);
            ok($wait >= 50, 'it never spins');
            $this->t += $wait;
        }
        return $this;
    }

    /** What a listener would get: for each play told, how late the first word about it came, and how far off its first and last start were. */
    public function score()
    {
        $out = array();
        foreach ($this->posts as $p) {
            if ($p['state'] !== 'playing') continue;
            list($i, $was) = $this->item($p['sent']);
            if ($was && $was['name'] === $p['name'] && $p['sent'] - $was['end'] < 1000
                && abs($p['startedAt'] - LH_AHEAD - $this->start($was, $was['end'])) < 300) continue; // it ended while we said so
            same($p['name'], $i['name'] ?? null, 'never the wrong song');
            $off = $p['startedAt'] - LH_AHEAD - $this->start($i, $p['sent']);
            $k = $i['at'] . ' ' . $p['instance'];
            $out[$k] = $out[$k] ?? array('name' => $i['name'], 'late' => $p['at'] - $i['sound'], 'first' => $off);
            $out[$k]['last'] = $off;
            $out[$k]['said'] = $p['errorMs'];
        }
        return array_values($out);
    }
}

function middle($list) { sort($list); return $list[intdiv(count($list), 2)]; }
function within($list, $share) { $list = array_map('abs', $list); sort($list); return $list[max(0, (int) ceil(count($list) * $share) - 1)]; }

/* ---------- Off until Show tools turns it on ---------- */

$site = function ($on) { $A = array(); lh_audio_flag($A, 'site', $on); };
foreach (array('clock', 'songs') as $job) same(lh_audio_wants($job), false, "$job: nothing runs on a player that is not paired");
lh_write_json('audio.json', array('enabled' => true, 'request' => 'r1'));
$site(true);
same(lh_audio_wants('clock'), false, 'nor with a press and a yes from Light Hunt, while it is not paired');
$site(false);
lh_write_json('config.json', array('key' => KEY, 'displayId' => 7));
same(array(lh_audio_wants('clock'), lh_audio_wants('songs')), array(true, false), 'paired: it asks Light Hunt, and a press on the player alone sends no song');
@unlink(lh_file('audio.json'));
same(array(lh_audio_wants('clock'), lh_audio_wants('songs')), array(true, false), 'paired, nothing pressed: the same');
$site(true);
same(array(lh_audio_wants('clock'), lh_audio_wants('songs'), lh_audio_site()), array(true, true, true), 'on in Show tools: songs to send, with no press on the player');
lh_write_json('audio-songs.json', array('request' => lh_audio_request(), 'state' => 'done'));
same(lh_audio_wants('songs'), false, 'sent: not again today');
lh_write_json('audio-songs.json', array('request' => 'auto@2000-01-01', 'state' => 'done'));
same(lh_audio_wants('songs'), true, 'a new day at noon: looked over once more');
touch(lh_file('audio-stopped'));
same(array(lh_audio_wants('clock'), lh_audio_wants('songs'), lh_audio_stopped()), array(false, false, true), 'stopped on the player: nothing, whatever Show tools says');
@unlink(lh_file('audio-stopped'));
$site(false);
same(array(lh_audio_wants('songs'), is_file(lh_file('audio-site.json'))), array(false, false), 'off in Show tools: the sending stops');
@unlink(lh_file('audio-songs.json'));
// Light Hunt's word comes with the answer to a song-start report: send true, anything else is no.
$e = new Evening(array(array('A.mp3', 900)));
$A = lh_audio_new();
$io = $e->io();
$post = $io['post'];
$word = true;
$io['post'] = function ($key, $json) use ($post, &$word) { $r = $post($key, $json); if ($word !== null) $r[2]['json']['send'] = $word; return $r; };
for ($k = 0; $k < 40 && !lh_audio_site(); $k++) $e->t += lh_audio_tick($A, $io);
same(lh_audio_site(), true, 'send: true in the answer turns the sending on');
foreach (array(null, false, 'true', 1) as $word) {
    $site(true);
    $A['site'] = true;
    $A['sent'] = null;
    for ($k = 0; $k < 400 && lh_audio_site(); $k++) $e->t += lh_audio_tick($A, $io);
    same(lh_audio_site(), false, 'send ' . json_encode($word) . ' in the answer stops it');
}
// A show phone audio is not open for is asked about it every 15 minutes, one it is open for every minute, and a press asks at once.
$asks = function ($minutes, $never, $press = null) {
    foreach (array('audio-site.json', 'audio.json') as $f) @unlink(lh_file($f));
    $never ? @unlink(lh_file('audio-open.json')) : lh_write_json('audio-open.json', array('on' => true));
    $e = new Evening(array(array('A.mp3', 60 * $minutes + 60)));
    $e->on = false;
    $A = lh_audio_new();
    $io = $e->io();
    $post = $io['post'];
    $io['post'] = function ($key, $json) use ($post, $never) { $r = $post($key, $json); if (!$never) $r[2]['json']['open'] = true; return $r; };
    while ($e->t < $e->from + 60000 * $minutes) {
        if ($press !== null && $e->t > $e->from + 60000 * $press) { lh_write_json('audio.json', array('enabled' => true, 'request' => 'p')); $press = null; }
        $e->t += lh_audio_tick($A, $io);
    }
    return count($e->posts);
};
$never = $asks(60, true);
$was = $asks(60, false);
same(array($never >= 4 && $never <= 6, $was >= 50 && $was <= 62), array(true, true), "an hour of a song with phone audio off: $never questions from a show it is not open for, $was from one it is open for");
same($asks(10, true, 5), 2, 'a press on the Phone audio tab asks at once');
@unlink(lh_file('audio-open.json'));
@unlink(lh_file('audio.json'));
// An upload address is Light Hunt's storage, never this player or the home network.
$keep = getenv('LIGHTHUNT_BASE_URL');
putenv('LIGHTHUNT_BASE_URL');
same(array_map(__NAMESPACE__ . '\\lh_audio_upload_ok', array('https://db-api.lightshunt.com/storage/x', 'http://127.0.0.1/api/settings/x', 'http://localhost:80/x', 'https://127.0.0.1/x', 'https://192.168.1.24/api/settings/x',
    'https://10.0.0.5/x', 'https://fpp.local/x', 'https://fpp/x', 'https://[::1]/x', 'https://169.254.1.1/x', 'http://db-api.lightshunt.com/x', 'ftp://a.b/x', null)),
    array(true, false, false, false, false, false, false, false, false, false, false, false, false), 'upload addresses');
putenv('LIGHTHUNT_BASE_URL=' . $keep);
same(lh_audio_upload_ok('http://127.0.0.1:9/x'), true, 'the stand-in on this machine, only with the developer switch');

/* ---------- Light Hunt's clock ---------- */

// The contract: serverTime is the middle of the server's work, tookMs only narrows the error. A server that takes 200 ms shows any mix-up.
$A = lh_audio_new();
lh_audio_sample($A, 1000.0, 1260.0, 501130, 200);
$c = lh_audio_offset($A['samples'], 1260.0);
same(array($c['add'], $c['error']), array(500000.0, 30.5), 'half the round trip, and an error without the server\'s own 200 ms');
$A = lh_audio_new();
lh_audio_sample($A, 1000.0, 1260.0, 501130, null);
$c = lh_audio_offset($A['samples'], 1260.0);
same(array($c['add'], $c['error']), array(500000.0, 130.5), 'the same time without tookMs, only less sure of it');
foreach (array(-5, 'x', 9999) as $bad) {
    $B = lh_audio_new();
    lh_audio_sample($B, 1000.0, 1260.0, 501130, $bad);
    same(lh_audio_offset($B['samples'], 1260.0), $c, 'a tookMs that can\'t be right is left out');
}
lh_audio_sample($A, 61000.0, 61040.0, 561020, 0);
$c = lh_audio_offset($A['samples'], 61040.0);
ok($c['error'] <= 20.5 && abs($c['add'] - 500000) < 1, 'a quicker answer counts more');
lh_audio_sample($A, 62000.0, 62040.0, 563020, 0);
ok(abs(lh_audio_offset($A['samples'], 62040.0)['add'] - 501000) < 1, 'a clock that jumped a second: the newest answer counts');
same(lh_audio_offset(array(), 5.0), null, 'no answer yet, no time');
ok(lh_audio_offset($A['samples'], 62040.0 + 3600000)['error'] > 1000, 'an hour without an answer: it says so');

/* ---------- Evenings ---------- */

$show = function ($n, $clips = false) {
    $items = array();
    $names = array('Carol of the Bells.mp3', 'Wizards in Winter.mp3', 'Sleigh Ride.mp3', 'Let It Go.mp3', 'Intro.mp3', 'Jingle.m4a');
    $was = null;
    for ($k = 0; $k < $n; $k++) {
        do { $name = $names[mt_rand(0, 5)]; } while ($name === $was && mt_rand(1, 4) > 1); // now and then the same song twice in a row
        $items[] = array($name, $name === 'Intro.mp3' ? between(6, 15) : between(60, 240));
        if ($clips && mt_rand(1, 3) === 1) $items[] = array(LH_SHOUT_PREFIX . 'x.wav', between(2, 5));
        elseif (mt_rand(1, 5) === 1) $items[] = array(null, between(1, 8));
        $was = $name;
    }
    return $items;
};
$isSong = function ($i) { return $i['name'] !== null && strpos($i['name'], LH_SHOUT_PREFIX) !== 0; };
$first = $last = $late = $said = array();
$songs = $beyond = 0;
$evenings = max(1, (int) ($argv[1] ?? 10));
for ($seed = 1; $seed <= $evenings; $seed++) {
    mt_srand($seed);
    $e = new Evening($show(10, $seed % 2 === 0));
    foreach ($e->play()->score() as $s) {
        $first[] = $s['first'];
        $last[] = $s['last'];
        $late[] = $s['late'];
        $said[] = $s['said'];
        $beyond += abs($s['last']) > $s['said'] ? 1 : 0;
    }
    $songs += count(array_filter($e->line, $isSong));
    foreach ($e->posts as $p) {
        same(strpos($p['json'], LH_SHOUT_PREFIX), false, 'a clip has a visitor\'s name in it, and stays here');
        same(preg_match('/"state":"stopped",("instance":"fpp-[0-9a-f]{16}",)?"next"|"startedAt":\d{13}[,.]/', $p['json']), 1, 'a stop names no song, at most the play that stopped, and a start is a plain number');
    }
    same(end($e->posts)['state'], 'stopped', 'the show is over, and Light Hunt knows');
}
printf("%d songs in $evenings evenings, %d plays told. How far the start was off:\n  first word  middle %+.0f ms, half within %.0f, 95%% within %.0f, worst %.0f\n  last word   middle %+.0f ms, half within %.0f, 95%% within %.0f, worst %.0f\n"
    . "  A phone hears of a song %.1f s in (middle), worst %.1f. It says it can be off by %d ms (middle), and was off by more %d times.\n",
    $songs, count($first), middle($first), within($first, .5), within($first, .95), within($first, 1), middle($last), within($last, .5), within($last, .95), within($last, 1), middle($late) / 1000, max($late) / 1000, middle($said), $beyond);
same(count($first), $songs, 'every song once, none missed and none told twice');
ok(within($first, .95) <= 45, 'the first word is good enough for the goal, 27 of 30 between 45 ms early and 80 ms late');
ok(within($last, .95) <= 30, 'and it is better by the end of the song');
ok(middle($late) < 1500, 'a phone hears of a song within a second and a half');
ok($beyond <= 1 + $songs / 100, 'the error it names is honest');

// A server that takes 200 ms, and says so or not. Told from the wrong end of its work this would be 100 ms off.
foreach (array(true, false) as $tells) {
    $off = array();
    for ($seed = 1; $seed <= 4; $seed++) {
        mt_srand($seed);
        $e = new Evening($show(6));
        $e->took = 200;
        $e->tellsTook = $tells;
        foreach ($e->play()->score() as $s) $off[] = $s['last'];
    }
    ok(within($off, .95) <= 35, 'a server that takes 200 ms' . ($tells ? '' : ' and does not say so') . ': off by ' . within($off, .95));
}

/* ---------- A lost connection ---------- */

for ($seed = 1; $seed <= $evenings / 2; $seed++) {
    mt_srand($seed);
    $e = new Evening($show(8, true));
    for ($k = 0; $k < 5; $k++) $e->gone[] = array($g = between(0, $e->end - $e->from), $g + between(1000, 120000));
    foreach ($e->play()->score() as $s) ok(abs($s['last']) < 80, 'the connection comes and goes: off by ' . $s['last']);
    ok(count($e->posts) < ($e->end - $e->from) / 2000, 'and it does not hammer');
}

/* ---------- Pause, seek, stop, a player that is slow or silent ---------- */

mt_srand(5);
$e = new Evening(array(array('A.mp3', 60, 'playing', array(array(20, 2000)))));
$s = $e->play()->score();
same(count($s), 2, 'the sound jumped by two seconds: a new start');
ok(abs($s[1]['last']) < 45, 'and the right one');
$e = new Evening(array(array('A.mp3', 60, 'playing', array(array(20, 120)))));
$s = $e->play()->score();
same(count($s), 1, 'a hiccup of 120 ms: the same play');
ok(abs($s[0]['last']) < 45, 'with a corrected start, off by ' . $s[0]['last']);

$status = array('status_name' => 'playing', 'current_song' => 'A.mp3', 'seconds_remaining' => '50');
$look = function (&$A, $t, $ms, $more = array(), $shift = 0) use ($status) { lh_audio_follow($A, $more + $status + array('milliseconds_elapsed' => $ms), $t, $t + 4, $shift); };
$A = lh_audio_new();
for ($k = 0; $k < 5; $k++) $look($A, 5000 + 200 * $k, 1000 + 200 * $k);
$was = $A['play'];
same($was['name'], 'A.mp3', 'playing');
$pause = array('status_name' => 'paused');
$look($A, 6000, 1800, $pause);
same($A['play'], $was, 'one odd answer is not a stop');
$look($A, 6200, 1800, $pause);
$look($A, 6600, 1800, $pause);
same($A['play'], null, 'paused: the phones stop');
for ($k = 0; $k < 8; $k++) $look($A, 60000 + 200 * $k, 2000 + 200 * $k);
ok($A['play'] !== null && $A['play']['instance'] !== $was['instance'] && abs($A['play']['start'] - 58000) < 10, 'and go on from where the song is now');

$A = lh_audio_new();
for ($k = 0; $k < 9; $k++) lh_audio_follow($A, $status + array('seconds_played' => (string) $k), 1000 * $k, 1000 * $k + 4);
same(array($A['play'], $A['old']), array(null, true), 'Falcon Player 7 has no milliseconds: nothing is told, and nothing is guessed');
$A = lh_audio_new();
for ($k = 0; $k < 9; $k++) $look($A, 100 * $k, 1000 + 100 * $k, array(), 300);
ok(abs($A['play']['start'] + 700) < 5, 'lights 300 ms behind the sound: the start told is theirs, 300 ms later');
// With a large media offset a new song's first readings must not be taken for the old song's position.
$A = lh_audio_new();
for ($k = 0; $k < 5; $k++) $look($A, 5000 + 200 * $k, 60000 + 200 * $k);
for ($k = 0; $k < 6; $k++) lh_audio_follow($A, array('current_song' => 'B.mp3') + $status + array('milliseconds_elapsed' => 50 + 100 * $k), 6000 + 100 * $k, 6004 + 100 * $k, 800);
same($A['play']['name'] ?? null, 'B.mp3', 'a media offset of 800 ms: the next song is told at once');
file_put_contents("$media/settings", "volume = \"70\"\nglobalMediaOffset = \"900\"\nmediaOffset = \"300\"\n");
same(lh_audio_shift(), 300, 'read from Falcon Player\'s own settings');

// Three slow answers in a row at the start of a song: each can be late by most of its round trip. The first word waits for a quick one.
$slow = function (&$A, $a, $b, $ms) use ($status) { lh_audio_follow($A, $status + array('milliseconds_elapsed' => $ms), $a, $b); };
$A = lh_audio_new();
foreach (array(0, 300, 600) as $t) $slow($A, 10000 + $t, 10300 + $t, 100 + $t); // read at once, answered 300 ms later: the start was at 9900
same($A['play'], null, 'three slow answers: not told yet');
$slow($A, 10900, 10906, 1000 + 3);
ok($A['play'] !== null && abs($A['play']['start'] - 9900) < 10, 'one quick answer, and the start is right');
$A = lh_audio_new();
foreach (array(0, 300, 600, 900, 1200, 1500) as $t) $slow($A, 10000 + $t, 10300 + $t, 100 + $t);
ok($A['play'] !== null, 'a player that is always slow is told after a second and a half');

// A player so busy that it needs up to two seconds to answer. The earliest reading is still the best.
mt_srand(7);
$e = new Evening($show(5));
$e->quick = array(100, 900);
foreach ($e->play()->score() as $s) ok(abs($s['last']) <= $s['said'], 'a very busy player: off by ' . $s['last'] . ', and it says ' . $s['said']);
ok($e->looks * 1000 < 0.25 * ($e->end - $e->from), 'and it is left alone most of the time: ' . $e->looks . ' looks of a second each');

/* ---------- Light Hunt says off, or no ---------- */

mt_srand(8);
$e = new Evening($show(8));
$e->on = false;
$e->play();
$minutes = ($e->end - $e->from) / 60000;
ok(count($e->posts) <= $minutes + 2, 'switched off on Light Hunt: asked once a minute at most');
foreach ($e->posts as $k => $p) ok($k === 0 || $p['at'] - $e->posts[$k - 1]['at'] > 59000, 'never sooner');
foreach (array(404 => 10, 401 => 100000, 400 => 0.05, 500 => 0.15) as $code => $apart) {
    mt_srand(9);
    $e = new Evening($show(8));
    $e->code = $code;
    $e->play();
    ok(count($e->posts) >= 1 && count($e->posts) <= 3 + ($e->end - $e->from) / 60000 / $apart, "HTTP $code: " . count($e->posts) . ' tries');
}
mt_srand(9);
$e = new Evening($show(4));
$e->tellsTime = false;
$e->play();
ok(count($e->posts) <= 5 + ($e->end - $e->from) / 9000, 'an answer without the time: ' . count($e->posts) . ' tries');
same(array_unique(array_column($e->posts, 'state')), array('stopped'), 'and no start is made up');
mt_srand(10);
$e = new Evening(array());
$A = null;
$e->play($A, 7200000);
same(array(count($e->posts), $e->looks < 3700), array(1, true), 'two hours of nothing: one word, and a look every two seconds');

/* ---------- Started again in the middle of a song ---------- */

mt_srand(11);
$e = new Evening(array(array('A.mp3', 100), array('B.mp3', 100)));
$A = null;
$e->play($A, 40000);
$live = lh_read_json('audio-live.json');
same(array($live['result'], $live['name']), array('on', 'A.mp3'), 'the page can say what is told');
same(strpos(json_encode($live), KEY), false, 'the pairing key is not in it');
$live['at'] = lh_audio_ms();
lh_write_json('audio-live.json', $live);
$B = lh_audio_restore(lh_audio_ms());
same(array($B['play']['instance'], count($B['samples'])), array($A['play']['instance'], count($A['samples'])), 'it knows the song and the time from before');
$B['since'] = $e->t;
$n = count($e->posts);
$e->play($B, 60000);
same(array($e->posts[$n]['state'], $e->posts[$n]['instance']), array('playing', $e->posts[$n - 1]['instance']), 'the same play goes on, no stop in between');
lh_write_json('audio-live.json', array('at' => lh_audio_ms() - 90000) + $live);
same(lh_audio_restore(lh_audio_ms())['play'], null, 'after a minute and a half it starts from nothing');
lh_write_json('audio-live.json', array('at' => lh_audio_ms(), 'boot' => 'other') + $live);
same(lh_audio_restore(lh_audio_ms())['play'], null, 'and after a restart of the player');

/* ---------- What plays next ---------- */

$row = function ($n) { return array('type' => 'both', 'sequenceName' => "$n.fseq", 'mediaName' => "$n.mp3"); };
$list = array('mainPlaylist' => array($row('A'), $row('B'), $row('Hello'), array('type' => 'sequence', 'sequenceName' => 'Quiet.fseq')));
$up = array('upNext' => array(array('name' => 'B.fseq', 'mediaFilename' => 'B.mp3')));
$V = lh_vote_state();
same(lh_audio_next($V, $up, $list), 'B.mp3', 'the show\'s own next song');
same(lh_audio_next($V, array(), $list), null, 'a shuffled show: nobody knows');
same(lh_audio_next(array('queued' => array('name' => 'A.fseq')) + $V, $up, $list), 'A.mp3', 'a voted song');
$chain = array('intro' => 'Hello.fseq', 'song' => 'A.fseq', 'playing' => false);
same(lh_audio_next(array('chain' => $chain) + $V, $up, $list), 'Hello.mp3', 'its intro first');
same(lh_audio_next(array('chain' => array('playing' => true) + $chain) + $V, $up, $list), 'A.mp3', 'then the song');
same(lh_audio_next(array('chain' => array('intro' => LH_SHOUT_PREFIX . 'x.wav') + $chain) + $V, $up, $list), 'A.mp3', 'behind a shout-out, the song and not the clip');
same(lh_audio_next(array('queued' => array('name' => 'Quiet.fseq')) + $V, $up, $list), null, 'a sequence without sound');
$clip = array('intro' => LH_SHOUT_PREFIX . 'x.wav') + $chain;
same(array(lh_audio_clip_first($V), lh_audio_clip_first(array('chain' => $chain) + $V), lh_audio_clip_first(array('chain' => $clip) + $V), lh_audio_clip_first(array('chain' => array('playing' => true) + $clip) + $V)),
    array(false, false, true, false), 'a clip comes first only when it is a clip and has not started');
same(lh_audio_clip_first(array('say' => array('id' => 'x')) + $V), true, 'also a shout-out on its own, with no voted song behind it');
mt_srand(3);
$e = new Evening(array(array('A.mp3', 30)));
$io = $e->io();
$flag = false;
$io['next'] = function () { return 'B.mp3'; };
$io['clipFirst'] = function () use (&$flag) { return $flag; };
$A = lh_audio_new();
for ($k = 0; $e->t < $e->from + 25000; $k++) { $flag = $e->t > $e->from + 15000; $e->t += lh_audio_tick($A, $io); }
$told = array_values(array_filter($e->posts, function ($p) { return $p['state'] === 'playing'; }));
same(array(isset($told[0]['clipFirst']), end($told)['clipFirst'] ?? null, end($told)['next']), array(false, true, 'B.mp3'), 'the report says so, and leaves it out otherwise');
$at = array_values(array_filter($told, function ($p) { return isset($p['clipFirst']); }))[0]['sent'];
ok($at - ($e->from + 15000) < 1500, 'within a second and a half of the clip being queued');

/* ---------- Sending the songs ---------- */

$files = array('One.mp3', 'Two.mp3', 'Three.mp3');
$songs = array();
foreach ($files as $f) {
    file_put_contents("$media/music/$f", str_repeat($f, 50));
    $songs[] = array('name' => $f, 'path' => "$media/music/$f", 'type' => LH_AUDIO_TYPES[pathinfo($f, PATHINFO_EXTENSION)], 'bytes' => filesize("$media/music/$f"));
}
$site(true);
$send = function ($answer, $go = null) use ($songs) {
    $GLOBALS['asked'] = $GLOBALS['puts'] = $GLOBALS['waits'] = array();
    return lh_audio_send(lh_audio_request(), array(
        'show' => function () use ($songs) { return array('songs' => $songs); },
        'length' => function ($n) { return $n === 'Two.mp3' ? 61000 : 180000; },
        'post' => function ($path, $doc) use ($answer) { $GLOBALS['asked'][] = array($path, $doc); return $answer($path, $doc, count($GLOBALS['asked'])) + array('json' => null, 'errno' => 0); },
        'put' => function ($url, $song) { $GLOBALS['puts'][] = array($url, $song['name']); return 200; },
        'go' => $go ?? function () { return true; },
        'wait' => function ($s) { $GLOBALS['waits'][] = $s; },
    ));
};
$good = function ($path, $doc) {
    if (substr($path, -5) === '/done') return array('code' => 200, 'json' => array('ok' => true));
    return array('code' => 200, 'json' => $doc['name'] === 'One.mp3' ? array('have' => true, 'id' => 'a') : array('id' => 'id-' . $doc['name'], 'uploadUrl' => 'https://files.example/' . $doc['name']));
};
$doc = $send($good);
same(array($doc['state'], $doc['total'], $doc['done'], $doc['sent'], $doc['failed'], $doc['now']), array('done', 3, 3, 2, array(), null), 'one is there already, two are sent');
same($puts, array(array('https://files.example/Two.mp3', 'Two.mp3'), array('https://files.example/Three.mp3', 'Three.mp3')), 'to where Light Hunt said');
same($asked[1], array('/api/relay/audio/song', array('name' => 'Two.mp3', 'sha256' => hash_file('sha256', "$media/music/Two.mp3"), 'bytes' => 350, 'durationMs' => 61000, 'type' => 'audio/mpeg')), 'what it asks');
same($asked[2], array('/api/relay/audio/song/done', array('id' => 'id-Two.mp3')), 'and what it says after');
same(lh_audio_wants('songs'), false, 'finished: not again until the next press or the next noon');
same($send($good, function () { return count($GLOBALS['asked']) < 1; }), null, 'switched off halfway');
same(lh_audio_wants('songs'), true, 'the same press goes on when the player is back');
$doc = $send(function ($path, $doc, $n) use ($good) { return $n < 3 ? array('code' => 0) : $good($path, $doc); });
same(array($doc['done'], $waits), array(3, array(5, 20, 1, 1)), 'no connection: again after 5 and 20 seconds, and a breath before each next file');
$doc = $send(function () { return array('code' => 0); });
$open = lh_read_json('audio-songs.json');
same(array($doc, $open['state'], $open['offline'], $open['done'], count($open['failed']), count($asked)), array(null, 'sending', true, 0, 2, 8),
    'no connection at all: four tries for two songs, then the pass stays open for the poller to start again');
$doc = $send(function ($path, $doc) use ($good) { return ($doc['name'] ?? '') === 'Two.mp3' ? array('code' => 413, 'json' => array('error' => 'Too large.')) : $good($path, $doc); });
same(array($doc['done'], $doc['failed']), array(2, array(array('name' => 'Two.mp3', 'why' => 'Too large.'))), 'one refused, the rest go on');
// An upload that seems to have failed may have arrived: Light Hunt is asked either way, and its answer counts.
$late = function ($codes) use ($send, $good) {
    $n = 0;
    return $send(function ($path, $doc) use ($good, $codes, &$n) {
        if (substr($path, -5) !== '/done') return $good($path, $doc);
        $code = $codes[min($n++, count($codes) - 1)];
        return $code === 200 ? array('code' => 200, 'json' => array('ok' => true)) : array('code' => $code, 'json' => array('error' => 'Not a whole sound file.'));
    });
};
$doc = $late(array(409, 422, 200));
same(array($doc['done'], $doc['sent'], count($puts)), array(3, 2, 4), 'never arrived, then other bytes arrived: offered and sent again');
$doc = $late(array(415));
same(array($doc['done'], count($puts), $doc['failed'][0]), array(1, 2, array('name' => 'Two.mp3', 'why' => 'Not a whole sound file.')), 'not a real sound file: skipped for good, and the page says why');
foreach (array(401, 403, 404) as $code) {
    $doc = $send(function () use ($code) { return array('code' => $code); });
    same(array($doc['state'], count($asked), $doc['error'] !== null), array('stopped', 1, true), "HTTP $code: one question, then it stops and says why");
}
foreach (array('http://evil.example/x', 'file:///etc/passwd', null) as $url) {
    $doc = $send(function () use ($url) { return array('code' => 200, 'json' => array('id' => 'a', 'uploadUrl' => $url)); });
    same(array($puts, count($doc['failed'])), array(array(), 3), 'only ever to a safe address');
}

/* ---------- The plugin page and unpairing ---------- */

lh_audio_forget();
same(array(lh_audio_old(array('version' => '7.5')), lh_audio_old(array('version' => 'v6.3-2')), lh_audio_old(array('version' => '8.0')), lh_audio_old(array('version' => '10.2')), lh_audio_old(array())),
    array('7.5', '6.3', null, null, null), 'Falcon Player 7 and older are told apart');
same(array_intersect_key(lh_audio_page(), array('paired' => 1, 'old' => 1, 'enabled' => 1, 'sending' => 1, 'site' => 1, 'open' => 1, 'stopped' => 1, 'cantSave' => 1)),
    array('site' => false, 'open' => false, 'stopped' => false, 'cantSave' => null, 'paired' => true, 'old' => null, 'enabled' => true, 'sending' => false), 'the page before Show tools turns it on');
same(lh_audio_set(array('action' => 'x'))['ok'], false, 'nothing else is understood');
$site(true);
same(lh_audio_set(array('action' => 'off'))['ok'], true, 'stop sending');
same(array(lh_audio_wants('clock'), lh_audio_wants('songs'), lh_audio_page()['stopped']), array(false, false, true), 'and both processes end, with Show tools still on');
lh_audio_forget();
same(array(is_file(lh_file('audio.json')), is_file(lh_file('audio-site.json'))), array(false, false), 'unpairing: the next pairing starts from nothing');

// A card that can't be written: the pass doesn't begin, so nothing is read or offered again and again.
lh_write_json('config.json', array('key' => KEY, 'displayId' => 7));
$dir = dirname(lh_file('x'));
chmod($dir, 0555);
$GLOBALS['asked'] = array();
same(array($send($good), $GLOBALS['asked'], lh_audio_page()['cantSave'] !== null), array(null, array(), true), 'a full or read-only card: nothing is offered, and the page says so');
chmod($dir, 0775);
// The poller waits longer each time after a songs job that could not note its result.
$running = array('songs' => proc_open(array(PHP_BINARY, '-r', ''), array(), $p), 'songs at' => 0, 'songs for' => lh_audio_request());
for ($k = 0; $k < 100 && proc_get_status($running['songs'])['running']; $k++) usleep(100000);
$site(true);
@unlink(lh_file('audio-songs.json'));
touch(lh_file('stopped')); // nothing is really started here
lh_audio_spawn($running);
$first = $running['songs wait'] - hrtime(true) / 1e9;
$running['songs'] = proc_open(array(PHP_BINARY, '-r', ''), array(), $p);
for ($k = 0; $k < 100 && proc_get_status($running['songs'])['running']; $k++) usleep(100000);
lh_audio_spawn($running);
same(array($first > 290 && $first <= 300, $running['songs wait'] - hrtime(true) / 1e9 > 590, $running['songs fails']), array(true, true, 2), 'a songs job that left no result: 5 minutes, then 10');
@unlink(lh_file('stopped'));
// A song the owner deleted in Show tools is never offered again.
$GLOBALS['asked'] = array();
$doc = $send(function ($path, $doc) use ($good) { return $doc['name'] ?? null === 'One.mp3' && $path === '/api/relay/audio/song' && $doc['name'] === 'One.mp3' ? array('code' => 409, 'json' => array('error' => 'removed')) : $good($path, $doc); });
$names = function () { return array_values(array_unique(array_filter(array_map(function ($a) { return $a[1]['name'] ?? null; }, $GLOBALS['asked'])))); };
same(array($doc['state'], in_array('One.mp3', $names(), true), $doc['failed']), array('done', true, array()), 'removed by the owner: not a failure, and the rest still goes');
$GLOBALS['asked'] = array();
$send($good);
same(in_array('One.mp3', $names(), true), false, 'and never offered again');
/* ---------- Tmpfs prepare-next.json (zero SD card wear, 15 s TTL, precedence) ---------- */

$prepShm = "$media/shm";
$tPrep = 1766800000.0;
lh_write_json('status.json', array('nextMedia' => 'StatusSong.mp3', 'nextClipFirst' => true, 'statusAt' => $tPrep), 0644);
@unlink(lh_vote_next_path($prepShm));
@unlink(lh_prepare_next_path($prepShm));
same(lh_prepare_next_path($prepShm), "$prepShm/lighthunt-prepare-next.json", 'prepare-next path uses tmpfs dir');
same(lh_prepare_next_write('Prepared.mp3', $prepShm, $tPrep + 1.0), true, 'prepare-next atomic write succeeds');
same(glob("$prepShm/lighthunt-prepare-next.json*.tmp"), array(), 'prepare-next leaves no .tmp files');
same(lh_prepare_next_read($prepShm, $tPrep + 5.0), array('nextMedia' => 'Prepared.mp3', 'at' => $tPrep + 1.0), 'prepare-next read returns fresh entry');
same(lh_audio_read_next($prepShm, $tPrep + 5.0), array('nextMedia' => 'Prepared.mp3', 'clipFirst' => true), 'prepare-next beats status.json and preserves status clipFirst');
// Precedence below vote-next.json when vote-next is fresh and newer than status.json.
lh_vote_next_write('Voted.mp3', false, $prepShm, $tPrep + 2.0);
same(lh_audio_read_next($prepShm, $tPrep + 5.0), array('nextMedia' => 'Voted.mp3', 'clipFirst' => false), 'vote-next.json takes precedence over prepare-next.json');
@unlink(lh_vote_next_path($prepShm));
// 15 s TTL expiry falls back cleanly to status.json.
same(lh_prepare_next_read($prepShm, $tPrep + 16.0), null, 'prepare-next expires after 15 s TTL');
same(lh_audio_read_next($prepShm, $tPrep + 16.0), array('nextMedia' => 'StatusSong.mp3', 'clipFirst' => true), 'expired prepare-next falls back to status.json');
// Zero SD card wear: when /dev/shm is unavailable, never writes to lh_data_dir().
$savedShm = getenv('LIGHTHUNT_SHM_DIR');
putenv("LIGHTHUNT_SHM_DIR=$media/no-such-shm");
same(lh_prepare_next_path(), null, 'prepare-next returns null when tmpfs unavailable (zero SD wear)');
same(lh_prepare_next_write('NoSdWear.mp3'), false, 'prepare-next refuses write when tmpfs unavailable');
same(is_file(lh_data_dir() . '/lighthunt-prepare-next.json'), false, 'prepare-next never writes to SD card data dir');
putenv("LIGHTHUNT_SHM_DIR=$savedShm");
@unlink(lh_prepare_next_path($prepShm));

lh_audio_forget();

echo "OK: $count phone audio checks passed\n";

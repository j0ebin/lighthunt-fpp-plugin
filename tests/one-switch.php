<?php
/**
 * One switch (1.2.0): once paired, the player sends its song names by itself and follows the switch in Show tools.
 * Every mix of the old switch on the player, the switch on Light Hunt, and the update. Run with: php tests/one-switch.php
 */

$tmp = sys_get_temp_dir() . '/lh-one-switch-' . getmypid();
@mkdir($tmp . '/logs', 0775, true);
@mkdir($tmp . '/plugindata/lighthunt-fpp-plugin', 0775, true);
putenv('FPP_MEDIA_DIR=' . $tmp);
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/no-shm');
require_once __DIR__ . '/../api.php';

use function LightHunt\{lh_data_dir, lh_file, lh_new_state, lh_read_json, lh_tick, lh_voting_enabled, lh_voting_held, lh_voting_list, lh_voting_migrate, lh_write_json};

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

function json($v) { return $v; } // FPP's own helper, which api.php answers through
const KEY = 'lhr_kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
function fixture($name) { return json_decode(file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), true); }
function row($n) { return array('type' => 'both', 'enabled' => 1, 'sequenceName' => "$n.fseq", 'mediaName' => "$n.mp3"); }
function playing($played = 10, $left = 200)
{
    return array('current_playlist' => array('playlist' => 'Show', 'index' => '1', 'count' => '3'), 'current_sequence' => 'A.fseq', 'current_song' => 'A.mp3',
        'seconds_played' => (string) $played, 'seconds_remaining' => (string) $left, 'repeat_mode' => 0, 'random' => 0) + fixture('playing-sequence-and-media');
}
function reply($site)
{
    return array('code' => 200, 'retryAfter' => null, 'json' => array('ok' => true, 'viewers' => 1)
        // 'unread': Light Hunt could not read the switch just then, or is older than 1.2.0. No voting field at all.
        + ($site === 'on' ? array('voting' => true) : ($site === 'paused' ? array('votingPaused' => true) : ($site === 'off' ? array('voting' => false) : array()))));
}
/** A player as an older version left it: paired, and voting.json as given (null: the switch was never pressed). */
function old_player($voting)
{
    foreach (array('voting.json', 'status.json', 'songs.json', 'songs-sound', 'round.json') as $f) @unlink(lh_file($f));
    lh_write_json('config.json', array('key' => KEY, 'displayId' => 7, 'displayName' => 'Elm Street', 'pairedAt' => 'x'));
    if ($voting !== null) lh_write_json('voting.json', $voting);
}
/** The poller's world. $w->site is what Light Hunt answers, $w->status what Falcon Player says, $w->tonight its schedule. */
/** A start $seconds from now that still counts as tonight (noon to noon), at whatever hour this suite runs. */
function tonight($seconds)
{
    $noon = strtotime('today 12:00');
    return min(time() + $seconds, (time() < $noon ? $noon : $noon + 86400) - 60);
}

function world($site)
{
    $w = new stdClass();
    $w->site = $site;
    $w->status = playing();
    $w->tonight = array(array('playlist' => 'Tonight', 'start' => tonight(3600)));
    $w->votes = $w->commands = $w->asked = array();
    $w->S = lh_new_state();
    $w->t = 1000;
    $w->io = array(
        'status' => function () use ($w) { return $w->status; },
        'tags' => function () { return array('title' => 'A', 'artist' => 'B'); },
        'rand' => function () { return 0.5; },
        'post' => function () use ($w) { return reply($w->site); },
        'vote' => function ($path, $payload) use ($w) {
            $w->votes[] = array($path, $payload);
            return array('code' => 200, 'retryAfter' => null, 'json' => $path === '/api/relay/vote/round' ? array('ok' => true, 'roundId' => 'r1') : array('ok' => true, 'status' => 'no_votes'));
        },
        'playlistRaw' => function ($name) use ($w) { $w->asked[] = $name; return array('mainPlaylist' => $name === 'Show' ? array(row('A'), row('B'), row('C')) : array(row('X'), row('Y'))); },
        'command' => function ($playlist, $position) use ($w) { $w->commands[] = array($playlist, $position); return true; },
        'schedule' => function () use ($w) {
            $w->asked[] = 'schedule';
            return array('schedule' => array('items' => array_map(function ($e) { return array('startTime' => $e['start'], 'endTime' => $e['start'] + 7200, 'command' => 'Start Playlist', 'args' => array($e['playlist'])); }, $w->tonight)));
        },
    );
    return $w;
}
function ticks($w, $n = 4) { for ($k = 0; $k < $n; $k++) { lh_tick($w->S, $w->t, $w->io); $w->t += 5; } return $w; }
function lists($w) { return count(array_filter($w->votes, function ($v) { return $v[0] === '/api/relay/vote/catalog'; })); }
function rounds($w) { return count(array_filter($w->votes, function ($v) { return $v[0] === '/api/relay/vote/round'; })); }
function page() { return lh_read_json('status.json')['voting'] ?? null; }

/* ---------- The update, for every old player setting and every setting on Light Hunt ---------- */

$ON = array('enabled' => true, 'changedAt' => '2026-12-01T00:00:00+00:00');
$NO = array('enabled' => false, 'changedAt' => '2026-12-01T00:00:00+00:00');
$want = array(
    // old player, Light Hunt  => names sent, ballot opened, the plugin page, the switch on the page
    'on/on' => array(true, true, null, true), 'on/off' => array(true, false, 'setup', true), 'on/paused' => array(true, false, 'paused', true),
    'no/on' => array(false, false, 'off', false), 'no/off' => array(false, false, 'off', false), 'no/paused' => array(false, false, 'off', false),
    'never/on' => array(true, false, 'held', true), 'never/off' => array(true, false, 'setup', true), 'never/paused' => array(true, false, 'held', true),
);
foreach (array('on' => $ON, 'no' => $NO, 'never' => null) as $player => $file) {
    foreach (array('on', 'off', 'paused') as $site) {
        old_player($file);
        lh_voting_migrate();
        lh_voting_migrate(); // a second start of the poller changes nothing
        $w = ticks(world($site));
        $got = array(lists($w) > 0, rounds($w) > 0, rounds($w) ? null : page(), \lighthuntfpppluginStatus()['votingEnabled']);
        same($got, $want["$player/$site"], "update, player $player, Light Hunt $site");
        same($w->commands, array(), "update, player $player, Light Hunt $site: Falcon Player is told nothing");
        same($w->asked === array() || $w->asked === array('Show'), true, "update, player $player, Light Hunt $site: the schedule is never asked for during a song");
    }
}

// An owner who had it on keeps every choice in the file, and one who said no keeps the date they said it.
old_player($ON + array('skipRepeats' => true));
lh_voting_migrate();
same(lh_read_json('voting.json'), array('v' => 2) + $ON + array('skipRepeats' => true), 'on stays on, with its other choices');
old_player($NO);
lh_voting_migrate();
same(array(lh_read_json('voting.json'), lh_voting_list(), lh_voting_enabled()), array(array('v' => 2) + $NO, false, false), 'no stays no');
old_player(array('skipRepeats' => true)); // only the other box was ever saved: the switch itself was never pressed
lh_voting_migrate();
same(array(lh_voting_held(), lh_voting_list(), lh_voting_enabled()), array(true, true, false), 'a file without the switch counts as never pressed');

// Never pressed, voting already on in Show tools: held until the owner chooses, there or here.
old_player(null);
lh_voting_migrate();
$w = ticks(world('on'), 6);
same(array(rounds($w), page(), lists($w)), array(0, 'held', 1), 'held: names sent once, no ballot, however long it runs');
$w->site = 'off';
$w->status = playing(40, 170);
$w->t += 30; // the next report: Light Hunt's answer is how the player hears of the switch
ticks($w, 2);
same(array(lh_voting_held(), page()), array(false, 'setup'), 'off in Show tools once: the hold is over');
$w->site = 'on';
$w->status = playing(50, 160);
$w->t += 30;
ticks($w, 3);
same(rounds($w), 1, 'and on again there is a fresh yes: a ballot opens');

// The same player, but one answer comes without a voting field (Light Hunt could not read the switch). That is no choice.
old_player(null);
lh_voting_migrate();
$w = ticks(world('on'), 3);
foreach (array('unread', 'on', 'unread', 'on') as $k => $site) {
    $w->site = $site;
    $w->status = playing(40 + 10 * $k, 170 - 10 * $k);
    $w->t += 30;
    ticks($w, 2);
}
same(array(lh_voting_held(), rounds($w), $w->commands), array(true, 0, array()), 'an answer with no voting field does not end the wait: still held, no ballot, nothing queued');

// A voting.json that is lost, empty or can't be saved means waiting, never on.
$quiet = function ($what) {
    $w = ticks(world('on'), 3);
    $w->status = playing(60, 150);
    $w->t += 30;
    ticks($w, 3);
    same(array(lh_voting_enabled(), rounds($w), $w->commands), array(false, 0, array()), $what);
};
old_player(null);
chmod(lh_data_dir(), 0555);
lh_voting_migrate();
$quiet('the update could not save its mark (a full card, a folder it may not write): waiting, no ballot');
chmod(lh_data_dir(), 0775);
old_player(array('enabled' => false));
lh_voting_migrate();
file_put_contents(lh_file('voting.json'), '');
$quiet('the owner said no and the file was emptied: no ballot');
old_player(array('enabled' => true));
lh_voting_migrate();
@unlink(lh_file('voting.json'));
$quiet('voting was on and the file was lost: waiting, not on by itself');
// Held on 1.2.0, back to 1.1.1, switched on there (1.1.1 keeps the marks it does not know), then updated again.
old_player(null);
lh_voting_migrate();
lh_write_json('voting.json', array('enabled' => true, 'changedAt' => gmdate('c')) + lh_read_json('voting.json'));
lh_voting_migrate();
$w = ticks(world('on'), 3);
same(array(lh_voting_held(), lh_voting_enabled(), rounds($w)), array(false, true, 1), 'switched on in 1.1.1 after a step back: voting that worked goes on working');
old_player(null);
lh_voting_migrate();
same(\lighthuntfpppluginVotingSet(array('enabled' => true))['ok'], true, 'held: the switch here');
same(array(lh_voting_held(), rounds(ticks(world('on')))), array(false, 1), 'is a yes too');
old_player(null);
lh_voting_migrate();
\lighthuntfpppluginVotingSet(array('enabled' => false));
$w = ticks(world('on'));
same(array(lists($w), rounds($w), page()), array(0, 0, 'off'), 'held, then no here: nothing is sent any more');

/* ---------- A pairing made by this version ---------- */

foreach (array('config.json', 'voting.json') as $f) @unlink(lh_file($f));
same(array(lh_voting_list(), lh_voting_enabled()), array(false, false), 'not paired: nothing');
$w = ticks(world('on'));
same(array(lists($w), rounds($w)), array(0, 0), 'not paired: nothing is sent');
same(\lighthuntfpppluginSavePairing(KEY, array('id' => 7, 'name' => 'Elm Street'), function () { return playing(); }), true, 'pairing');
lh_voting_migrate();
same(array(lh_voting_list(), lh_voting_held()), array(true, false), 'new pairing: on, and not held');
$w = ticks(world('off'));
same(array(lists($w), rounds($w), page(), array_column($w->votes[0][1]['items'], 'name')), array(1, 0, 'setup', array('A.fseq', 'B.fseq', 'C.fseq')), 'new pairing, voting off in Show tools: the names go out, nothing else');
$w = ticks(world('on'));
same(array(rounds($w), page() !== 'held'), array(1, true), 'new pairing, voting on in Show tools: a ballot, with no press on the player');
\lighthuntfpppluginVotingSet(array('enabled' => false));
\lighthuntfpppluginSavePairing(KEY, array('id' => 7), function () { return playing(); });
same(lh_voting_list(), false, 'pairing again without unpairing keeps a no');
\lighthuntfpppluginUnpair();
\lighthuntfpppluginSavePairing(KEY, array('id' => 7), function () { return playing(); });
same(lh_voting_list(), true, 'unpair, then pair: a new pairing starts on');

/* ---------- No show running: tonight's scheduled playlist ---------- */

@unlink(lh_file('songs.json')); // a player that has never sent a list
$w = world('off');
$w->status = fixture('idle');
ticks($w, 30); // 150 seconds
same(array(lists($w), array_column($w->votes[0][1]['items'] ?? array(), 'name'), $w->asked), array(1, array('X.fseq', 'Y.fseq'), array('schedule', 'Tonight')), 'idle, never sent a list: tonight\'s songs, asked for once');
same(page(), 'waiting', 'idle: the page waits');
$w->t += 600;
ticks($w, 2);
same(array(lists($w), $w->asked), array(1, array('schedule', 'Tonight')), 'idle, 10 minutes on: not sent again, and Falcon Player is not asked again');
$w->status = playing();
$w->asked = array();
ticks($w, 2);
same(array(lists($w), $w->asked, array_column(end($w->votes)[1]['items'], 'name')), array(2, array('Show'), array('A.fseq', 'B.fseq', 'C.fseq')), 'the show starts: its own playlist goes out at the first look, and the schedule is not asked again');
// Static lights at 4 PM, the main show at 6 PM, on a show that votes today: the afternoon must not replace its songs.
$w->status = fixture('idle');
$w->tonight = array(array('playlist' => 'Tonight', 'start' => tonight(600)));
$w->asked = array();
$w->t += 3600;
ticks($w, 30);
same(array(lists($w), $w->asked, lh_read_json('songs.json')), array(2, array(), array('A.fseq', 'B.fseq', 'C.fseq')), 'the next afternoon, another playlist scheduled first: the show\'s song list stays, and nothing is read');
// A new poller on the same player (a restart, an update): songs.json is still there.
$w2 = world('off');
$w2->status = fixture('idle');
ticks($w2, 30);
same(array(lists($w2), $w2->asked), array(0, array()), 'and after a restart too');
// A shuffled playlist is never sent, in daylight either.
@unlink(lh_file('songs.json'));
$w = world('off');
$w->status = fixture('idle');
$raw = $w->io['playlistRaw'];
$w->io['playlistRaw'] = function ($name) use ($raw) { return array('random' => 1) + $raw($name); };
ticks($w, 30);
same(array(lists($w), is_file(lh_file('songs.json'))), array(0, false), 'idle, tonight\'s playlist is shuffled: not sent');
$w = world('off');
$w->status = fixture('idle');
$w->tonight = array();
ticks($w, 30);
same(array(lists($w), count($w->asked)), array(0, 3), 'idle, nothing scheduled: nothing sent, the schedule asked once a minute at most');
$w = world('off');
$w->status = fixture('idle');
unset($w->io['schedule']);
same(lists(ticks($w)), 0, 'idle, no schedule reader: nothing');
\lighthuntfpppluginVotingSet(array('enabled' => false));
$w = world('on');
$w->status = fixture('idle');
ticks($w, 30);
same(array(lists($w), $w->asked), array(0, array()), 'idle, no on the player: nothing is read and nothing is sent');
// A cloned card, a multisync remote and no internet never reach the list: lh_tick returns before voting (tests/run.php covers them).
\lighthuntfpppluginVotingSet(array('enabled' => true));
$w = world('on');
$w->status = array('mode_name' => 'remote') + fixture('idle');
ticks($w, 30);
same(array(lists($w), $w->asked), array(0, array()), 'a multisync remote sends no names');
lh_write_json('config.json', array('uuid' => 'M1-AAAA') + lh_read_json('config.json'));
foreach (array('playing' => playing(), 'idle' => fixture('idle')) as $state => $status) {
    $w = world('on');
    $w->status = array('uuid' => 'M1-BBBB') + $status;
    ticks($w, 30);
    same(array(lists($w), rounds($w), $w->asked, $w->commands), array(0, 0, array(), array()), "a cloned card, $state: no names, no ballot, nothing read");
}
$w = world('on');
$w->status = array('uuid' => 'M1-AAAA') + playing();
same(lists(ticks($w)), 1, 'the card it was paired on: names as usual');
$w = world('on');
$w->status = fixture('idle');
$w->io['post'] = function () { return array('code' => 0, 'json' => null, 'retryAfter' => null, 'errno' => 7, 'error' => 'x'); };
ticks($w, 30);
same(array(lists($w), $w->asked), array(0, array()), 'no internet: nothing is read and nothing is sent');

/* ---------- After a pick, Falcon Player can name the song from before it once more, at 0:00 (FPP issue 3271) ---------- */

old_player(array('enabled' => false));
$sent = array();
$w = world('off');
$w->io['post'] = function ($key, $json) use (&$sent, $w) { $sent[] = json_decode($json, true)['mediaFilename'] ?? null; return reply($w->site); };
$song = function ($n, $played) { return array('current_sequence' => "$n.fseq", 'current_song' => "$n.mp3", 'seconds_played' => (string) $played) + playing(); };
$step = function ($status) use ($w) { $w->status = $status; lh_tick($w->S, $w->t, $w->io); $wait = \LightHunt\lh_poll_seconds($w->S, $w->t); $w->t += $wait; return $wait; };
$step($song('A', 100));
$step($song('B', 90)); // the pick
same($step($song('A', 0)), 1, 'after the pick, the song before it at 0:00: that look is left out, and the next one comes a second later');
same($sent, array('A.mp3', 'B.mp3'), 'so visitors are not shown the old song again');
same($step($song('C', 1)), 5, 'the show goes on with the next song');
same($sent, array('A.mp3', 'B.mp3', 'C.mp3'), 'which is told at once');
$step($song('B', 0));
same($step($song('B', 1)), 5, 'the owner really went back a song: it shows at the second look');
same(end($sent), 'B.mp3', 'and is told a second late');
$step($song('C', 40));
same(end($sent), 'C.mp3', 'a song that is well under way is never left out');

/* ---------- From the Pi run: the open ballot over a restart, a playlist without sound, a song of exactly a minute ---------- */

$instances = function ($w) { return array_values(array_map(function ($v) { return $v[1]['instance']; }, array_filter($w->votes, function ($v) { return $v[0] === '/api/relay/vote/round'; }))); };
old_player($ON);
lh_voting_migrate();
$w = ticks(world('on'));
$first = $instances($w);
same(count($first), 1, 'a ballot opens for the song');
// The poller starts again 20 seconds on (an update, a crash): Light Hunt gets the same play id, so it answers with the same ballot and its votes.
$w = world('on');
$w->status = playing(30, 180);
$w->t = 1020;
ticks($w);
same($instances($w), $first, 'the poller starts again in the same song: it takes the open ballot over, with the id Light Hunt knows it by');
$w = world('on');
$w->status = array('current_sequence' => 'B.fseq', 'current_song' => 'B.mp3') + playing(5, 205);
$w->t = 1040;
ticks($w);
same(array(count($instances($w)), $instances($w)[0] !== $first[0]), array(1, true), 'started again in another song: that song gets a ballot of its own');
@unlink(lh_file('round.json'));
$w = ticks(world('on'));
$kept = lh_read_json('round.json')['instance'];
$w = world('on');
$w->t = 5000; // long after that play ended: the same song, a later time around
ticks($w);
same(in_array($kept, $instances($w), true), false, 'started again after that play has ended: a new ballot, never the old id');
\lighthuntfpppluginUnpair();
same(is_file(lh_file('round.json')), false, 'unpairing forgets it');

// A playlist without one sound file (static lights before the show) leaves the show's list alone.
old_player($ON);
lh_voting_migrate();
$w = ticks(world('on'));
same(array(lists($w), lh_read_json('songs.json')), array(1, array('A.fseq', 'B.fseq', 'C.fseq')), 'the show sends its list');
$static = function ($w) {
    $w->status = array('current_playlist' => array('playlist' => 'Static', 'index' => '1', 'count' => '1'), 'current_sequence' => 'Glow.fseq', 'current_song' => '') + playing();
    $w->io['playlistRaw'] = function ($name) use ($w) { $w->asked[] = $name; return array('mainPlaylist' => array(array('type' => 'sequence', 'enabled' => 1, 'sequenceName' => 'Glow.fseq'), array('type' => 'sequence', 'enabled' => 1, 'sequenceName' => 'Twinkle.fseq'))); };
    return $w;
};
$w = ticks($static(world('on')), 30);
same(array(lists($w), rounds($w), lh_read_json('songs.json')), array(0, 0, array('A.fseq', 'B.fseq', 'C.fseq')), 'static lights play for two and a half minutes: no list, no ballot, and the show\'s songs stay');
$w = ticks(world('on'));
same(array(lists($w), rounds($w)), array(1, 1), 'the show starts: its list and its first ballot, at once');
$w = world('on');
$w->io['playlistRaw'] = function () { return array('mainPlaylist' => array(array('type' => 'sequence', 'enabled' => 1, 'sequenceName' => 'A.fseq'), array('type' => 'sequence', 'enabled' => 1, 'sequenceName' => 'B.fseq'))); };
same(array(lists(ticks($w)), rounds($w)), array(1, 1), 'the show\'s own playlist loses its sound files: its list still goes out, and it still votes');
// The owner moves to another show, one without any sound files: three or more different sequences are a show, so it votes.
old_player($ON);
lh_voting_migrate();
ticks(world('on'));
$w = $static(world('on'));
$w->io['playlistRaw'] = function () { return array('mainPlaylist' => array_map(function ($n) { return array('type' => 'sequence', 'enabled' => 1, 'sequenceName' => "$n.fseq"); }, array('Glow', 'Twinkle', 'Glow', 'Chase'))); };
ticks($w);
same(array(lists($w), rounds($w), lh_read_json('songs.json')), array(1, 1, array('Glow.fseq', 'Twinkle.fseq', 'Chase.fseq')), 'another playlist with three different sequences and no sound: it is a show, its list goes out and a ballot opens');
old_player($ON);
lh_voting_migrate();
ticks(world('on'));
$w = $static(world('on'));
$w->io['playlistRaw'] = function () { return array('mainPlaylist' => array_map(function ($n) { return array('type' => 'sequence', 'enabled' => 1, 'sequenceName' => "$n.fseq"); }, array('Glow', 'Twinkle', 'Glow', 'Twinkle'))); };
same(array(lists(ticks($w)), rounds($w)), array(0, 0), 'two different sequences, however often they repeat: a static look, and the show\'s list stays');
foreach (array('songs.json', 'songs-sound') as $f) @unlink(lh_file($f));
$w = ticks($static(world('on')));
same(array(lists($w), rounds($w), lh_read_json('songs.json')), array(1, 1, array('Glow.fseq', 'Twinkle.fseq')), 'a show with no sound files at all, its sound on another player: it still sends its list and votes');
$w = ticks($static(world('on')));
same(lists($w), 1, 'and goes on doing so after a restart');

// A song of exactly one minute reads 59 seconds on Falcon Player. It gets a ballot. 58 does not.
old_player($ON);
lh_voting_migrate();
$w = world('on');
$w->status = playing(10, 49);
same(rounds(ticks($w)), 1, 'a song Falcon Player reads as 59 seconds gets a ballot');
@unlink(lh_file('round.json'));
$w = world('on');
$w->status = playing(10, 48);
same(rounds(ticks($w)), 0, 'one it reads as 58 seconds does not');

/* ---------- Another website open in the owner's browser can't press Unpair or the voting switch ---------- */

old_player(array('enabled' => false, 'v' => 2));
unset($_SERVER['HTTP_X_LIGHTHUNT_MANUAL'], $_SERVER['HTTP_SEC_FETCH_SITE']);
$r = \lighthuntfpppluginUnpairPost();
same(array($r['ok'], lh_read_json('config.json') !== null), array(false, true), 'unpair without the page\'s header: refused, the pairing stays');
same(array(\lighthuntfpppluginVoting()['error'], lh_read_json('voting.json')['enabled']), array('Reload this page, then use the Voting tab on this player.', false), 'the voting switch too: the owner\'s no stays');
$_SERVER['HTTP_X_LIGHTHUNT_MANUAL'] = '1';
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
same(array(\lighthuntfpppluginUnpairPost()['ok'], lh_read_json('config.json') !== null), array(false, true), 'the header from another site, as a browser marks it: refused');
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
same(\lighthuntfpppluginVoting()['error'], 'enabled must be true or false', 'from this player\'s own page the switch is heard (here with nothing sent)');
same(array(\lighthuntfpppluginUnpairPost()['ok'], lh_read_json('config.json')), array(true, null), 'and Unpair unpairs');
unset($_SERVER['HTTP_SEC_FETCH_SITE']);
old_player(null);
same(\lighthuntfpppluginUnpairPost()['ok'], true, 'an older browser that sends no note of the site, with the header: it works');
$page = (string) file_get_contents(__DIR__ . '/../status.php');
same(substr_count($page, "if (method !== 'GET') { opts.headers['X-LightHunt-Manual'] = '1'; }"), 1, 'the page sends the header with every button');
unset($_SERVER['HTTP_X_LIGHTHUNT_MANUAL']);

if ($failed) {
    echo "$failed of $count one-switch checks failed\n";
    exit(1);
}
echo "OK: $count one-switch checks passed\n";

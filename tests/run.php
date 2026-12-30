<?php
/**
 * Plain PHP tests, no framework. Run with: php tests/run.php
 * Works on PHP 7.4 through 8.x. Uses recorded /api/fppd/status shapes from tests/fixtures.
 */

$tmp = sys_get_temp_dir() . '/lh-test-' . uniqid(getmypid() . '-');
@mkdir($tmp . '/logs', 0775, true);
@mkdir($tmp . '/plugindata/lighthunt-fpp-plugin', 0775, true);
putenv('FPP_MEDIA_DIR=' . $tmp);
require __DIR__ . '/../lib/lighthunt.php';

use function LightHunt\{lh_backoff, lh_base_url, lh_build_feedback, lh_build_report, lh_cant_save_message, lh_feedback_result, lh_fpp_is_remote, lh_fpp_uuid, lh_http, lh_log_tail, lh_redact_log, lh_config, lh_clock_warning, lh_daemon_running, lh_encode_report, lh_file, lh_local_deadline,
    lh_log_file, lh_new_state, lh_orphaned, lh_pending_deadline, lh_read_json, lh_reason_key, lh_reason_text, lh_retry_after, lh_safe_tick, lh_signature,
    lh_start_poller, lh_status_path, lh_tick, lh_data_dir, lh_write_json, lh_next_items,
    lh_vote_catalog_items, lh_vote_position, lh_vote_next_position, lh_voting_enabled, lh_shuffled};
use const LightHunt\LH_VERSION;
use const LightHunt\LH_HEARTBEAT_SECONDS;

// Nothing here may reach lightshunt.com, even if a check goes wrong.
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
// status.json goes to /dev/shm when it exists; point that at nothing so these tests use the data folder (one test turns it on).
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/no-shm');

$failures = 0;
$checks = 0;
function check($ok, $label)
{
    global $failures, $checks;
    if (!is_string($label)) {
        throw new InvalidArgumentException('check expects the condition first and the description second');
    }
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $label\n";
    }
}
function same($actual, $expected, $label)
{
    check($actual === $expected, $label . ' (got ' . json_encode($actual) . ', want ' . json_encode($expected) . ')');
}
function fixture($name)
{
    return json_decode(file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), true);
}

/* ---------- Constants live in the namespace, never global (fpp-data#293 review, item 2) ---------- */

foreach (array('LH_REPO', 'LH_VERSION', 'LH_KEY_RE', 'LH_HEARTBEAT_SECONDS', 'LH_POLL_SECONDS', 'LH_BACKOFF', 'LH_RETRY_AFTER_MAX', 'LH_TAG_RETRY_SECONDS', 'LH_RESTART_DROP') as $name) {
    check(!defined($name), "$name is not a global constant");
    check(defined('LightHunt\\' . $name), "LightHunt\\$name is defined");
}

/* ---------- lh_build_report: the field mapping ---------- */

$r = lh_build_report(fixture('playing-sequence-and-media'));
same($r, array(
    'source' => 'fpp', 'state' => 'playing', 'name' => 'Carol of the Bells.fseq',
    'mediaFilename' => 'Carol of the Bells.mp3', 'remaining' => 134, 'duration' => 212,
    'showName' => 'Christmas Show', 'relayVersion' => LH_VERSION, 'fppVersion' => '9.1',
), 'sequence and media, with the Falcon Player version');

$r = lh_build_report(fixture('playing-sequence-and-media'), array('title' => 'Carol of the Bells', 'artist' => 'Mannheim Steamroller'));
same($r['mediaTitle'], 'Carol of the Bells', 'tag title');
same($r['mediaArtist'], 'Mannheim Steamroller', 'tag artist');
$r = lh_build_report(fixture('playing-sequence-and-media'), array('title' => '', 'artist' => 'Someone'));
check(!isset($r['mediaTitle']) && !isset($r['mediaArtist']), 'an artist without a title is not sent');

$r = lh_build_report(fixture('playing-sequence-only'));
same($r['state'], 'playing', 'sequence only is playing');
check(!isset($r['mediaFilename']), 'no media file when there is none');
same($r['name'], 'Halloween/Monster Mash - Bobby Pickett.fseq', 'sequence name kept as FPP gives it');

$r = lh_build_report(fixture('playing-media-only'));
same($r['state'], 'playing', 'media only is playing');
check(!isset($r['name']), 'no sequence name for media only');

same(lh_build_report(fixture('playing-script'))['state'], 'between', 'a script is between songs');
check(!isset(lh_build_report(fixture('playing-script'))['name']), 'a script name is never sent as a song');
same(lh_build_report(fixture('global-pause'))['state'], 'between', 'global pause is between songs');
same(lh_build_report(fixture('paused'))['state'], 'between', 'paused is between');
same(lh_build_report(fixture('stopping-gracefully'))['state'], 'playing', 'stopping gracefully still plays out');
$idle = lh_build_report(fixture('idle'));
same($idle['state'], 'off', 'idle is off');
check(!isset($idle['name']) && !isset($idle['remaining']) && !isset($idle['showName']), 'off carries no song or show');
same(lh_build_report(fixture('background-music'))['state'], 'off', 'background audio is not the show');
same(lh_build_report(fixture('testing'))['state'], 'off', 'channel test is off');

$odd = fixture('playing-sequence-and-media');
$odd['seconds_remaining'] = '-3';
$odd['seconds_played'] = 'x';
$r = lh_build_report($odd);
check(!isset($r['remaining']) && !isset($r['duration']), 'bad seconds are dropped');
same(lh_build_report(fixture('playing-sequence-and-media'))['fppVersion'] ?? null, fixture('playing-sequence-and-media')['version'], 'the Falcon Player version goes with the report, so Show tools can tell 7 from 8 and later');
same(isset(lh_build_report(array('version' => '  ') + fixture('idle'))['fppVersion']) || isset(lh_build_report(array_diff_key(fixture('idle'), array('version' => 1)))['fppVersion']), false, 'no version from Falcon Player, none sent');
same(lh_build_report(array('version' => str_repeat('9', 90)) + fixture('idle'))['fppVersion'], str_repeat('9', 40), 'and never a long one');

$long = fixture('playing-sequence-and-media');
$long['current_song'] = str_repeat('a', 500) . '.mp3';
same(strlen(lh_build_report($long)['mediaFilename']), 200, 'long names are clipped to 200');
$long['current_song'] = str_repeat("\u{1F384}", 300);
same(lh_text_length_via(lh_build_report($long)['mediaFilename']), 200, 'clipping never cuts an emoji');

$enc = lh_encode_report(lh_build_report(fixture('playing-sequence-and-media'), array('title' => 'Carol of the Bells', 'artist' => 'Mannheim Steamroller')));
same(json_decode($enc, true)['mediaTitle'], 'Carol of the Bells', 'report encodes to JSON');

same(lh_signature(lh_build_report(fixture('playing-sequence-and-media'))), 'playing|Carol of the Bells.fseq|Carol of the Bells.mp3', 'signature');
check(lh_signature(lh_build_report(fixture('playing-sequence-and-media'))) !== lh_signature(lh_build_report(fixture('playing-sequence-only'))), 'signature differs per song');

/* ---------- lh_tick: when it sends, retries and stops ---------- */

$KEY = 'lhr_' . str_repeat('k', 43);
$KEY2 = 'lhr_' . str_repeat('m', 43);
function pair($key)
{
    lh_write_json('config.json', array('key' => $key, 'displayId' => 12326, 'displayName' => 'Elm Street', 'pairedAt' => 'x'));
}
function unpair()
{
    @unlink(lh_file('config.json'));
}
function harness($fixtureName, &$posts, $reply)
{
    $cur = new stdClass();
    $cur->fixture = $fixtureName;
    $cur->reply = $reply;
    $cur->tagCalls = 0;
    $cur->tags = array('title' => 'Tagged', 'artist' => 'Artist'); // null means FPP gave no real answer
    $cur->status = null; // set to an array to use that instead of a fixture
    $io = array(
        'status' => function () use ($cur) { return $cur->status !== null ? $cur->status : ($cur->fixture === null ? null : fixture($cur->fixture)); },
        'tags' => function ($file) use ($cur) { $cur->tagCalls++; return $cur->tags; },
        'rand' => function () { return 0.5; }, // no spread in the backoff, so the waits are exact
        'post' => function ($key, $json) use ($cur, &$posts) {
            $posts[] = array('key' => $key, 'body' => json_decode($json, true));
            return $cur->reply;
        },
    );
    return array($cur, $io);
}
$ok = array('code' => 200, 'json' => array('ok' => true, 'viewers' => 3), 'retryAfter' => null);

// Not paired: reads nothing, sends nothing.
unpair();
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$S = lh_new_state();
lh_tick($S, 1000, $io);
same(count($posts), 0, 'unpaired sends nothing');
same(lh_read_json('status.json')['result'], 'unpaired', 'unpaired status written');

// First tick after pairing sends at once, with the tag data and the Bearer key.
pair($KEY);
lh_tick($S, 1005, $io);
same(count($posts), 1, 'first tick sends');
same($posts[0]['key'], $KEY, 'sends the paired key');
same($posts[0]['body']['mediaTitle'], 'Tagged', 'tags read once and sent');
same($cur->tagCalls, 1, 'one tag lookup');
same(lh_read_json('status.json')['viewers'], 3, 'viewer count kept for the page');
check(strpos(file_get_contents(lh_file('status.json')), $KEY) === false, 'status file holds no key');
$mode = substr(sprintf('%o', fileperms(lh_file('config.json'))), -4);
same($mode, '0600', 'config file is 0600');

// Same song, 5 seconds later: nothing. After 20 seconds: heartbeat. Tags are not looked up again.
lh_tick($S, 1010, $io);
same(count($posts), 1, 'no resend inside 20 seconds');
lh_tick($S, 1024, $io);
same(count($posts), 1, 'still none at 19 seconds');
lh_tick($S, 1025, $io);
same(count($posts), 2, 'heartbeat at 20 seconds');
same($cur->tagCalls, 1, 'tags cached per file');

// A new song sends immediately.
$cur->fixture = 'playing-sequence-only';
lh_tick($S, 1040, $io);
same(count($posts), 3, 'song change sends at once');
same($posts[2]['body']['name'], 'Halloween/Monster Mash - Bobby Pickett.fseq', 'new song body');

// Show off sends an off report.
$cur->fixture = 'idle';
lh_tick($S, 1045, $io);
same($posts[3]['body']['state'], 'off', 'off is reported');

// fppd down: say nothing, keep waiting.
$cur->fixture = null;
lh_tick($S, 1100, $io);
same(count($posts), 4, 'nothing sent while fppd is down');
same(lh_read_json('status.json')['result'], 'fpp_unreachable', 'status says FPP is unreachable');

// Server errors back off 5, 10, 20, 40, 60, 60 seconds and recover quietly.
$cur->fixture = 'playing-sequence-and-media';
$cur->reply = array('code' => 503, 'json' => null, 'retryAfter' => null);
$S = lh_new_state();
$posts = array();
$t = 2000;
lh_tick($S, $t, $io);              // fail 1 -> wait 5
same(count($posts), 1, 'attempt 1');
lh_tick($S, $t + 4, $io);
same(count($posts), 1, 'still waiting at 4s');
lh_tick($S, $t + 5, $io);          // fail 2 -> wait 10
same(count($posts), 2, 'attempt 2 after 5s');
lh_tick($S, $t + 14, $io);
same(count($posts), 2, 'still waiting at 9s');
lh_tick($S, $t + 15, $io);         // fail 3 -> wait 20
same(count($posts), 3, 'attempt 3 after 10s');
lh_tick($S, $t + 35, $io);         // fail 4 -> wait 40
same(count($posts), 4, 'attempt 4 after 20s');
lh_tick($S, $t + 75, $io);         // fail 5 -> wait 60
same(count($posts), 5, 'attempt 5 after 40s');
lh_tick($S, $t + 135, $io);        // fail 6 -> still 60
same(count($posts), 6, 'attempt 6 after 60s');
lh_tick($S, $t + 194, $io);
same(count($posts), 6, 'capped at 60s');
same(lh_read_json('status.json')['result'], 'offline', 'status says offline while failing');
$cur->reply = $ok;
lh_tick($S, $t + 195, $io);
same(count($posts), 7, 'recovers');
same(lh_read_json('status.json')['result'], 'ok', 'status ok again');

// Network failure (code 0) is retried the same way.
$cur->reply = array('code' => 0, 'json' => null, 'retryAfter' => null);
$S = lh_new_state();
$posts = array();
lh_tick($S, 3000, $io);
lh_tick($S, 3001, $io);
same(count($posts), 1, 'network failure backs off');

// 429 waits for Retry-After and then sends the same report.
$cur->reply = array('code' => 429, 'json' => null, 'retryAfter' => 7);
$S = lh_new_state();
$posts = array();
lh_tick($S, 4000, $io);
lh_tick($S, 4006, $io);
same(count($posts), 1, '429 waits for Retry-After');
$cur->reply = $ok;
lh_tick($S, 4007, $io);
same(count($posts), 2, 'then sends');

// 400 is not retried for the same song.
$cur->reply = array('code' => 400, 'json' => null, 'retryAfter' => null);
$S = lh_new_state();
$posts = array();
lh_tick($S, 5000, $io);
lh_tick($S, 5010, $io);
same(count($posts), 1, 'a refused report is not hammered');

// 401: stops sending until a new pairing.
$cur->reply = array('code' => 401, 'json' => array('error' => 'Invalid or revoked key'), 'retryAfter' => null);
$S = lh_new_state();
$posts = array();
lh_tick($S, 6000, $io);
lh_tick($S, 6100, $io);
lh_tick($S, 6200, $io);
same(count($posts), 1, '401 stops all sending');
same(lh_read_json('status.json')['result'], 'revoked', 'status says revoked');
$cur->reply = $ok;
pair($KEY2);
lh_tick($S, 6205, $io);
same(count($posts), 2, 'a new pairing sends at once');
same($posts[1]['key'], $KEY2, 'with the new key');
same(lh_read_json('status.json')['result'], 'ok', 'revoked clears after re-pairing');

// Unpairing stops sending.
unpair();
lh_tick($S, 6300, $io);
same(count($posts), 2, 'unpaired again sends nothing');

/* ---------- The settings page API: status freshness and unpairing ---------- */

function json($data)
{
    return $data; // FPP's json() helper writes a response; the tests just want the array
}
/* ---------- lh_next_items: what plays after the current song ---------- */

function pl_entry($type, $seq = null, $media = null)
{
    $e = array('type' => $type, 'enabled' => 1);
    if ($seq !== null) $e['sequenceName'] = $seq;
    if ($media !== null) $e['mediaName'] = $media;
    return $e;
}
function pl_status($index, $count, $repeat = 0, $random = 0)
{
    return array('current_playlist' => array('playlist' => 'Show', 'index' => (string) $index, 'count' => (string) $count),
        'repeat_mode' => $repeat, 'random' => $random);
}
$showPl = array(
    'leadIn' => array(pl_entry('both', 'Intro.fseq', 'Intro.mp3')),
    'mainPlaylist' => array(
        pl_entry('both', 'Carol of the Bells.fseq', 'Carol of the Bells.mp3'),
        pl_entry('pause'),
        pl_entry('sequence', 'Tree Twinkle.fseq'),
        pl_entry('media', null, 'Sleigh Ride.mp3'),
        pl_entry('command'),
        pl_entry('both', 'Feliz Navidad.fseq', 'Feliz Navidad.mp3'),
    ),
    'leadOut' => array(pl_entry('both', 'Goodnight.fseq', 'Goodnight.mp3')),
);
// Index 2 = first main song (1-based across lead-in, main, lead-out). Skips the pause and the command.
same(lh_next_items(pl_status(2, 8), $showPl), array(
    array('name' => 'Tree Twinkle.fseq'),
    array('mediaFilename' => 'Sleigh Ride.mp3'),
    array('name' => 'Feliz Navidad.fseq', 'mediaFilename' => 'Feliz Navidad.mp3'),
), 'next three songs, non-songs skipped');
// Last main song, no repeat: the lead-out comes next.
same(lh_next_items(pl_status(7, 8), $showPl), array(array('name' => 'Goodnight.fseq', 'mediaFilename' => 'Goodnight.mp3')), 'no repeat runs into the lead-out');
// Last main song, repeating: back to the top of the main section, never the lead-in or lead-out.
same(lh_next_items(pl_status(7, 8, 1), $showPl), array(
    array('name' => 'Carol of the Bells.fseq', 'mediaFilename' => 'Carol of the Bells.mp3'),
    array('name' => 'Tree Twinkle.fseq'),
    array('mediaFilename' => 'Sleigh Ride.mp3'),
), 'repeat loops the main section');
// Lead-in: the main section follows.
same(lh_next_items(pl_status(1, 8), $showPl)[0], array('name' => 'Carol of the Bells.fseq', 'mediaFilename' => 'Carol of the Bells.mp3'), 'lead-in leads to main');
// In the lead-out: only what is left of it; nothing after the last item.
same(lh_next_items(pl_status(8, 8, 1), $showPl), array(), 'last lead-out item has nothing next');
// Shuffled: FPP picks the next song live, so say nothing.
same(lh_next_items(pl_status(2, 8, 0, 1), $showPl), array(), 'shuffled playlist has no up next');
// FPP 7, 8 and 9 have no `random` in their status; the playlist file says it (FPP 10 says both).
$noRandom = pl_status(2, 8);
unset($noRandom['random']);
same(lh_next_items($noRandom, $showPl + array('random' => 1)), array(), 'shuffled per the playlist file has no up next');
same(lh_next_items($noRandom, $showPl + array('random' => 2)), array(), 'shuffled every loop has no up next');
same(count(lh_next_items($noRandom, $showPl + array('random' => 0))), 3, 'random 0 in the file is not shuffled');
check(lh_shuffled(array('random' => 1), null) && !lh_shuffled(array(), null) && !lh_shuffled(null, array('random' => '0')), 'shuffled: status or file, 0 or missing is off');
// The playlist on disk no longer matches what FPP is running: say nothing rather than guess.
same(lh_next_items(pl_status(2, 9), $showPl), array(), 'count mismatch has no up next');
same(lh_next_items(pl_status(0, 8), $showPl), array(), 'idle position has no up next');
same(lh_next_items(pl_status(2, 8), null), array(), 'unreadable playlist has no up next');
// A repeating playlist whose main section has no songs must not loop forever.
same(lh_next_items(pl_status(1, 2, 1), array('mainPlaylist' => array(pl_entry('pause'), pl_entry('command')))), array(), 'no songs, no loop');

// The poller adds up next with tags, and reads the playlist at most once a minute.
pair($KEY);
@unlink(lh_file('status.json'));
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$plCalls = 0;
$io['playlist'] = function ($name) use (&$plCalls) {
    $plCalls++;
    return array('mainPlaylist' => array_merge(
        array(pl_entry('both', 'Carol of the Bells.fseq', 'Carol of the Bells.mp3')),
        array_fill(0, 11, pl_entry('both', 'Next Song.fseq', 'Next Song.mp3'))
    ));
};
$S = lh_new_state();
lh_tick($S, 7000, $io);
$sent = end($posts)['body'];
same(isset($sent['upNext']) ? count($sent['upNext']) : 0, 3, 'report carries three up-next songs');
same($sent['upNext'][0]['mediaTitle'], 'Tagged', 'up-next song carries its title tag');
same($sent['upNext'][0]['mediaArtist'], 'Artist', 'up-next song carries its artist tag');
lh_tick($S, 7005, $io);
lh_tick($S, 7030, $io);
same($plCalls, 1, 'playlist read once within a minute');
lh_tick($S, 7061, $io);
same($plCalls, 2, 'playlist read again after a minute');
unpair();

/* ---------- Song voting: pure helpers ---------- */

same(lh_vote_catalog_items($showPl), array(
    array('name' => 'Carol of the Bells.fseq', 'media' => 'Carol of the Bells.mp3'),
    array('name' => 'Tree Twinkle.fseq', 'media' => null),
    array('name' => 'Sleigh Ride.mp3', 'media' => 'Sleigh Ride.mp3'),
    array('name' => 'Feliz Navidad.fseq', 'media' => 'Feliz Navidad.mp3'),
), 'vote catalog: main section songs only, media-only rows named by the audio file');
$dupPl = array('mainPlaylist' => array(pl_entry('both', 'A.fseq', 'A.mp3'), pl_entry('playlist'), pl_entry('both', 'A.fseq', 'A.mp3')));
same(count(lh_vote_catalog_items($dupPl)), 1, 'vote catalog: a song listed twice is sent once, sub-playlists skipped');
same(lh_vote_catalog_items(null), array(), 'vote catalog: unreadable playlist sends nothing');
same(lh_vote_position($showPl, 'Feliz Navidad.fseq'), 7, 'vote position counts the lead-in, pauses and commands like FPP');
same(lh_vote_position($showPl, 'Sleigh Ride.mp3'), 5, 'vote position finds a media-only row');
same(lh_vote_position($showPl, 'Intro.fseq'), null, 'vote position never picks a lead-in song');
same(lh_vote_position($showPl, 'Gone.fseq'), null, 'vote position of a missing song');
same(lh_vote_next_position(pl_status(4, 8), $showPl), 5, 'next position follows the current one');
same(lh_vote_next_position(pl_status(7, 8, 1), $showPl), 2, 'next position loops the main section on repeat');
same(lh_vote_next_position(pl_status(8, 8), $showPl), null, 'nothing after the last item');

require __DIR__ . '/audience.php';

/* ---------- Song voting: the loop ---------- */

function vote_status($seq, $media, $played, $left, $index, $random = 0)
{
    $st = fixture('playing-sequence-and-media');
    $st['current_playlist'] = array('playlist' => 'Show', 'index' => (string) $index, 'count' => '8');
    $st['current_sequence'] = $seq === null ? '' : $seq;
    $st['current_song'] = $media === null ? '' : $media;
    $st['seconds_played'] = (string) $played;
    $st['seconds_remaining'] = (string) $left;
    $st['repeat_mode'] = 0;
    $st['random'] = $random;
    return $st;
}
$votingOn = array('code' => 200, 'json' => array('ok' => true, 'viewers' => 3, 'voting' => true), 'retryAfter' => null);
pair($KEY);
lh_write_json('voting.json', array('enabled' => false));
@unlink(lh_file('status.json'));
$posts = array();
list($cur, $io) = harness(null, $posts, $votingOn);
$votes = array();
$commands = array();
$vc = new stdClass();
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Feliz Navidad.fseq'), 'retryAfter' => null);
$vc->result = array('code' => 200, 'json' => array('ok' => true, 'paused' => false), 'retryAfter' => null);
$vc->commandOk = true;
$io['vote'] = function ($path, $payload, $key) use (&$votes, $vc) {
    $votes[] = array('path' => $path, 'body' => $payload, 'key' => $key);
    if ($path === '/api/relay/vote/round') return array('code' => 200, 'json' => array('ok' => true, 'roundId' => 'r-' . count($votes)), 'retryAfter' => null);
    if ($path === '/api/relay/vote/claim') return $vc->claim;
    if ($path === '/api/relay/vote/result') return $vc->result;
    return array('code' => 200, 'json' => array('ok' => true), 'retryAfter' => null);
};
$io['playlistRaw'] = function ($name) use ($showPl) { return $name === 'Show' ? $showPl : null; };
$io['command'] = function ($playlist, $position) use (&$commands, $vc) { $commands[] = array($playlist, $position); return $vc->commandOk; };
function vote_paths($votes)
{
    return array_map(function ($v) { return $v['path']; }, $votes);
}

// Switch off on the player: Light Hunt says voting is on, but nothing goes out and FPP is never told anything.
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 10, 200, 2);
$S = lh_new_state();
lh_tick($S, 9000, $io);
same(count($votes), 0, 'voting: plugin switch off sends no list and opens no round');
same(lh_read_json('status.json')['voting'], 'off', 'voting: page says off');

// Switch on: the list goes out, then this song's round opens with its length.
lh_write_json('voting.json', array('enabled' => true));
lh_tick($S, 9005, $io);
same(vote_paths($votes), array('/api/relay/vote/catalog', '/api/relay/vote/round'), 'voting: list sent, then round opened');
same(count($votes[0]['body']['items']), 4, 'voting: list carries the four main songs');
same($votes[0]['key'], $KEY, 'voting: calls use the pairing key');
same($votes[1]['body']['durationSeconds'], 210, 'voting: round carries the song length');
check(strpos($votes[1]['body']['instance'], 'fpp-') === 0, 'voting: round carries a per-song instance');
same(lh_read_json('status.json')['voting'], 'checking', 'voting: confirm song length before announcing a ballot');

// No claim before 20 seconds are left, no second round, no second list.
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 185, 25, 2);
lh_tick($S, 9010, $io);
same(count($votes), 2, 'voting: nothing more with 25 seconds left');

// With 20 left: claim, then Insert Playlist After Current for the winner's row.
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 190, 20, 2);
lh_tick($S, 9015, $io);
same(end($votes)['path'], '/api/relay/vote/claim', 'voting: claim with 20 seconds left');
same(end($votes)['body']['roundId'], 'r-2', 'voting: claim names the open round');
same($commands, array(array('Show', 7)), 'voting: FPP told to play row 7 next');
lh_tick($S, 9016, $io);
same(end($votes)['body'], array('roundId' => 'r-2', 'result' => 'queued'), 'voting: queued reported');
$n = count($votes);
lh_tick($S, 9017, $io);
same(count($votes), $n, 'voting: one claim per song');

// The winner starts: played goes out on the next tick.
$cur->status = vote_status('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 1, 200, 7);
lh_tick($S, 9020, $io);
lh_tick($S, 9021, $io);
check(in_array(array('roundId' => 'r-2', 'result' => 'played'), array_map(function ($v) { return $v['body']; }, $votes), true), 'voting: played reported when the winner starts');
same(count(array_filter($votes, function ($v) { return $v['path'] === '/api/relay/vote/catalog'; })), 1, 'voting: the list is not resent inside 10 minutes');

// Winner already plays next on its own: no insert, still queued. Tree Twinkle is row 4, Sleigh Ride row 5.
$commands = array();
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Sleigh Ride.mp3'), 'retryAfter' => null);
$cur->status = vote_status('Tree Twinkle.fseq', null, 1, 200, 4);
lh_tick($S, 9100, $io);
$cur->status = vote_status('Tree Twinkle.fseq', null, 185, 15, 4);
lh_tick($S, 9105, $io);
lh_tick($S, 9106, $io);
same($commands, array(), 'voting: no insert when the winner is next anyway');
same(end($votes)['body']['result'], 'queued', 'voting: still reported as queued');
// The show goes elsewhere instead: not_played.
$cur->status = vote_status('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 1, 200, 7);
lh_tick($S, 9110, $io);
lh_tick($S, 9111, $io);
check(in_array('not_played', array_map(function ($v) { return isset($v['body']['result']) ? $v['body']['result'] : null; }, $votes), true), 'voting: not_played when another song starts');

// A winner no longer in the playlist: missing. FPP refusing the command: rejected.
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Gone.fseq'), 'retryAfter' => null);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 200, 2);
lh_tick($S, 9200, $io);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 185, 15, 2);
lh_tick($S, 9205, $io);
lh_tick($S, 9206, $io);
same(end($votes)['body']['result'], 'missing', 'voting: missing when the winner left the playlist');
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Feliz Navidad.fseq'), 'retryAfter' => null);
$vc->commandOk = false;
$cur->status = vote_status('Tree Twinkle.fseq', null, 1, 200, 4);
lh_tick($S, 9300, $io);
$cur->status = vote_status('Tree Twinkle.fseq', null, 185, 15, 4);
lh_tick($S, 9305, $io);
lh_tick($S, 9306, $io);
same(end($votes)['body']['result'], 'rejected', 'voting: rejected when FPP refuses the command');
$vc->commandOk = true;

// While an inserted winner plays, FPP shows it as row 1 of 1, so "next anyway" is read from where the show was
// when the first winner went in. Found on the Pi 2026-11-06: Beta won twice in a row and played twice.
function vote_status_inserted($seq, $media, $played, $left)
{
    $st = vote_status($seq, $media, $played, $left, 1);
    $st['current_playlist']['count'] = '1';
    return $st;
}
$commands = array();
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Feliz Navidad.fseq'), 'retryAfter' => null);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 30, 2);
lh_tick($S, 9315, $io);
$cur->status = vote_status('Tree Twinkle.fseq', null, 1, 200, 4);
lh_tick($S, 9320, $io);
$cur->status = vote_status('Tree Twinkle.fseq', null, 185, 15, 4);
lh_tick($S, 9325, $io);
same($commands, array(array('Show', 7)), 'voting: Feliz Navidad inserted after Tree Twinkle (row 4)');
// Feliz Navidad plays as an inserted song; visitors pick Sleigh Ride, row 5, which the show resumes with.
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Sleigh Ride.mp3'), 'retryAfter' => null);
$cur->status = vote_status_inserted('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 1, 200);
lh_tick($S, 9330, $io);
$cur->status = vote_status_inserted('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 185, 15);
lh_tick($S, 9335, $io);
lh_tick($S, 9336, $io);
same($commands, array(array('Show', 7)), 'voting: no insert when the show resumes with the winner after an inserted song');
same(end($votes)['body']['result'], 'queued', 'voting: that winner is still reported as queued');
$cur->status = vote_status('Sleigh Ride.fseq', 'Sleigh Ride.mp3', 1, 200, 5);
lh_tick($S, 9340, $io);
lh_tick($S, 9341, $io);
same(end($votes)['body']['result'], 'played', 'voting: and played when the show resumes with it');
// Stacked: a winner that is not the resume song still goes in while an inserted song plays.
$commands = array();
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Feliz Navidad.fseq'), 'retryAfter' => null);
$cur->status = vote_status('Tree Twinkle.fseq', null, 1, 200, 4);
lh_tick($S, 9350, $io);
$cur->status = vote_status('Tree Twinkle.fseq', null, 185, 15, 4);
lh_tick($S, 9355, $io);
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Carol of the Bells.fseq'), 'retryAfter' => null);
$cur->status = vote_status_inserted('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 1, 200);
lh_tick($S, 9360, $io);
$cur->status = vote_status_inserted('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 185, 15);
lh_tick($S, 9365, $io);
same($commands, array(array('Show', 7), array('Show', 2)), 'voting: a different winner is inserted while an inserted song plays');
// Carol plays inserted too; the show would still resume at row 5, so Sleigh Ride is again next anyway.
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Sleigh Ride.mp3'), 'retryAfter' => null);
$cur->status = vote_status_inserted('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 200);
lh_tick($S, 9370, $io);
$cur->status = vote_status_inserted('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 185, 15);
lh_tick($S, 9375, $io);
same($commands, array(array('Show', 7), array('Show', 2)), 'voting: after stacked inserts the show still resumes where it left off');
$cur->status = vote_status('Sleigh Ride.fseq', 'Sleigh Ride.mp3', 1, 200, 5);
lh_tick($S, 9380, $io);
lh_tick($S, 9381, $io);

// No votes: nothing is inserted.
$commands = array();
$vc->claim = array('code' => 200, 'json' => array('status' => 'no_votes'), 'retryAfter' => null);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 200, 2);
lh_tick($S, 9400, $io);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 185, 15, 2);
lh_tick($S, 9405, $io);
same($commands, array(), 'voting: no votes, no insert');

// A short song gets no round; a shuffled playlist gets none either.
$n = count($votes);
$cur->status = vote_status('Tree Twinkle.fseq', null, 1, 40, 4);
lh_tick($S, 9500, $io);
same(count($votes), $n, 'voting: no round for a song under a minute');
$cur->status = vote_status('Sleigh Ride.fseq', null, 1, 200, 5, 1);
lh_tick($S, 9510, $io);
same(count($votes), $n, 'voting: no round for a shuffled playlist');
same(lh_read_json('status.json')['voting'], 'shuffled', 'voting: page says shuffled');

// Voting off in Show tools: the list still goes out (so Show tools can match songs), no rounds open.
$cur->reply = $ok;
$cur->status = vote_status('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 1, 200, 7);
$n = count($votes);
lh_tick($S, 9600, $io);
same(count($votes), $n, 'voting: off on Light Hunt opens no round');
same(lh_read_json('status.json')['voting'], 'setup', 'voting: page says to turn it on in Show tools');
$cur->reply = array('code' => 200, 'json' => array('ok' => true, 'votingPaused' => true), 'retryAfter' => null);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 200, 2);
lh_tick($S, 9610, $io);
same(lh_read_json('status.json')['voting'], 'paused', 'voting: page says paused');

// A result whose answer says voting paused itself shows paused at once.
$cur->reply = $votingOn;
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Feliz Navidad.fseq'), 'retryAfter' => null);
$vc->result = array('code' => 200, 'json' => array('ok' => true, 'paused' => true), 'retryAfter' => null);
$cur->status = vote_status('Tree Twinkle.fseq', null, 1, 200, 4);
lh_tick($S, 9700, $io);
$cur->status = vote_status('Tree Twinkle.fseq', null, 185, 15, 4);
lh_tick($S, 9705, $io);
lh_tick($S, 9706, $io);
same($S['votingFlag'], 'paused', 'voting: a paused answer pauses at once');

// Switching off on the player stops everything at the next tick.
lh_write_json('voting.json', array('enabled' => false));
$n = count($votes);
$cur->status = vote_status('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 200, 2);
lh_tick($S, 9800, $io);
same(count($votes), $n, 'voting: switch off stops at once');
same(lh_read_json('status.json')['voting'], 'off', 'voting: page says off again');

/* ---------- Song voting on FPP 7 to 9: shuffle from the playlist file, and the insert boundary ---------- */

// These FPP versions have no `random` in their status. The tick reads the playlist (for Up next) and votes from it.
function vote_status_old($seq, $media, $played, $left, $index)
{
    $st = vote_status($seq, $media, $played, $left, $index);
    unset($st['random']);
    return $st;
}
lh_write_json('voting.json', array('enabled' => true));
$cur->reply = $votingOn;
$vc->result = array('code' => 200, 'json' => array('ok' => true, 'paused' => false), 'retryAfter' => null);
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Feliz Navidad.fseq'), 'retryAfter' => null);
$plFile = new stdClass();
$plFile->merged = $showPl;
$plFile->raw = $showPl;
$io['playlist'] = function ($name) use ($plFile) { return $name === 'Show' ? $plFile->merged : null; };
$io['playlistRaw'] = function ($name) use ($plFile) { return $name === 'Show' ? $plFile->raw : null; };
$results = function () use (&$votes) {
    return array_values(array_filter(array_map(function ($v) { return isset($v['body']['result'], $v['body']['roundId']) ? $v['body']['roundId'] . ':' . $v['body']['result'] : null; }, $votes)));
};

// Shuffle in the file only: no round, page says shuffled, no Up next sent.
$plFile->merged = $showPl + array('random' => 1);
$plFile->raw = $plFile->merged;
$S = lh_new_state();
$votes = array();
$commands = array();
$posts = array();
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 10, 200, 2);
lh_tick($S, 20000, $io);
same(array_filter(vote_paths($votes), function ($p) { return $p !== '/api/relay/vote/catalog'; }), array(), 'voting: no round when only the playlist file says shuffled');
same(lh_read_json('status.json')['voting'], 'shuffled', 'voting: page says shuffled from the playlist file');
check(!isset(end($posts)['body']['upNext']), 'up next: none when only the playlist file says shuffled');

// Shuffle switched on after the round opened (Up next's copy is up to a minute old): no insert, no result owed.
$plFile->merged = $showPl;
$plFile->raw = $showPl;
$S = lh_new_state();
$votes = array();
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 10, 200, 2);
lh_tick($S, 20100, $io);
same(end($votes)['path'], '/api/relay/vote/round', 'voting: round opens on an unshuffled playlist');
$plFile->raw = $showPl + array('random' => 1);
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 190, 20, 2);
lh_tick($S, 20105, $io);
lh_tick($S, 20106, $io);
same($commands, array(), 'voting: no insert once the playlist is shuffled');
same($results(), array(), 'voting: no result owed for a winner skipped because of shuffle');
$plFile->raw = $showPl;

// The insert boundary: FPP 7 to 9 show the finished song again at 0:00 for a fraction of a second before
// the inserted winner starts. A poll there must not settle the winner as not_played.
$S = lh_new_state();
$votes = array();
$commands = array();
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 10, 200, 2);
lh_tick($S, 20200, $io);
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 190, 20, 2);
lh_tick($S, 20205, $io);
same($commands, array(array('Show', 7)), 'boundary: winner inserted');
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 0, 210, 2); // the glitch poll
lh_tick($S, 20210, $io);
$cur->status = vote_status_old('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 5, 195, 1); // then the winner
lh_tick($S, 20215, $io);
lh_tick($S, 20216, $io);
$r = $results();
same(array_slice($r, -2), array('r-2:queued', 'r-2:played'), 'boundary: winner reported played, not not_played');
same(count(array_filter($r, function ($x) { return strpos($x, 'not_played') !== false; })), 0, 'boundary: no not_played anywhere');
same(count(array_filter(vote_paths($votes), function ($p) { return $p === '/api/relay/vote/round'; })), 2, 'boundary: no round opened for the glitch poll');

// A real restart of the same song (a song on a loop) still counts, one poll later: the queued winner that
// did not come is not_played, and the restarted song gets its own round.
$S = lh_new_state();
$votes = array();
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 10, 200, 2);
lh_tick($S, 20300, $io);
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 190, 20, 2);
lh_tick($S, 20305, $io);
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 1, 209, 2);
lh_tick($S, 20310, $io);
same($results(), array('r-2:queued'), 'restart: one poll at 0:00 sends nothing yet');
same($S['vote']['results'], array(), 'restart: one poll at 0:00 owes nothing yet');
$cur->status = vote_status_old('Carol of the Bells.fseq', 'Carol of the Bells.mp3', 6, 204, 2);
lh_tick($S, 20315, $io);
lh_tick($S, 20316, $io);
same($results(), array('r-2:queued', 'r-2:not_played'), 'restart: the second poll confirms it and settles not_played');
same(count(array_filter(vote_paths($votes), function ($p) { return $p === '/api/relay/vote/round'; })), 2, 'restart: the restarted song opens its own round');
/* ---------- Song voting: a winner with an intro ("plays first") ---------- */

// Rows: 1 Carol, 2 pause, 3 Tree Twinkle, 4 Intro - Feliz, 5 Feliz Navidad, 6 Intro - Sleigh, 7 Sleigh Ride,
// 8 Intro - Ghost, 9 Ghost, 10 Last Song.
$introPl = array('leadIn' => array(), 'leadOut' => array(), 'mainPlaylist' => array(
    pl_entry('both', 'Carol of the Bells.fseq', 'Carol of the Bells.mp3'),
    pl_entry('pause'),
    pl_entry('sequence', 'Tree Twinkle.fseq'),
    pl_entry('sequence', 'Intro - Feliz.fseq'),
    pl_entry('both', 'Feliz Navidad.fseq', 'Feliz Navidad.mp3'),
    pl_entry('sequence', 'Intro - Sleigh.fseq'),
    pl_entry('media', null, 'Sleigh Ride.mp3'),
    pl_entry('sequence', 'Intro - Ghost.fseq'),
    pl_entry('sequence', 'Ghost.fseq'),
    pl_entry('both', 'Last Song.fseq', 'Last Song.mp3'),
));
// The intro sits after its song here, so an inserted intro leaves the song as the show's next row.
$introPl2 = array('leadIn' => array(), 'leadOut' => array(), 'mainPlaylist' => array(
    pl_entry('sequence', 'Opener.fseq'), pl_entry('sequence', 'Song X.fseq'), pl_entry('sequence', 'Intro X.fseq'), pl_entry('sequence', 'Closer.fseq'),
));
function iv($seq, $media, $played, $left, $index, $count = 10)
{
    $st = vote_status($seq, $media, $played, $left, $index);
    $st['current_playlist']['count'] = (string) $count;
    return $st;
}
lh_write_json('voting.json', array('enabled' => true));
$cur->reply = $votingOn;
$plFile->merged = $introPl;
$plFile->raw = $introPl;
$vc->refuse = array();
$vc->result = array('code' => 200, 'json' => array('ok' => true, 'paused' => false), 'retryAfter' => null);
$io['command'] = function ($playlist, $position) use (&$commands, $vc) { $commands[] = array($playlist, $position); return $vc->commandOk && !in_array($position, $vc->refuse, true); };
function intro_claim(&$S, &$t, $seq, $media, $index, $winner, $intro, $count = 10)
{
    global $cur, $vc, $io;
    $reply = array('status' => 'winner', 'songId' => 's', 'lorName' => $winner);
    if ($intro !== null) {
        $reply['intro'] = array('songId' => 'i', 'lorName' => $intro);
    }
    $vc->claim = array('code' => 200, 'json' => $reply, 'retryAfter' => null);
    $cur->status = iv($seq, $media, 1, 200, $index, $count);
    lh_tick($S, $t++, $io);
    $cur->status = iv($seq, $media, 185, 20, $index, $count);
    lh_tick($S, $t++, $io);
    lh_tick($S, $t++, $io); // owed results go out at the start of the next tick
}
function intro_fresh(&$S, &$votes, &$commands, &$t)
{
    @unlink(lh_file('handoff.json'));
    @unlink(lh_file('round.json')); // each of these cases is a show of its own, not a poller started again in the song before
    $S = lh_new_state();
    $votes = array();
    $commands = array();
    $t += 1000;
}
$t = 30000;
$carol = array('Carol of the Bells.fseq', 'Carol of the Bells.mp3');

// Inserted intro, then the song inserted during the intro; the 0.1 s glitch frame after the intro was queued changes nothing.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
same($commands, array(array('Show', 8)), 'intro: the intro is inserted, not the song');
same($results(), array('r-2:queued'), 'intro: queued reported once, when the first item is queued');
check($S['vote']['chain'] !== null && $S['vote']['chain']['song'] === 'Ghost.fseq' && $S['vote']['chain']['intro'] === 'Intro - Ghost.fseq' && $S['vote']['chain']['roundId'] === 'r-2', 'intro: the chain remembers round, song and intro');
same(LightHunt\lh_poll_seconds($S, $t), 1, 'intro: the poller goes to 1 second polls');
$cur->status = iv($carol[0], $carol[1], 0, 210, 1);
lh_tick($S, $t++, $io);
check($S['vote']['chain'] !== null && $results() === array('r-2:queued'), 'intro: a glitch frame of the old song does not end the chain');
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 70);
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8), array('Show', 9)), 'intro: the song is inserted as soon as the intro starts');
same($results(), array('r-2:queued'), 'intro: still one result so far');
check($S['vote']['chain'] === null && $S['vote']['queued']['name'] === 'Ghost.fseq' && $S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, 'intro: the song is the queued item; inWinner and showPos survive both inserts');
same(LightHunt\lh_poll_seconds($S, $t), 5, 'intro: back to 5 second polls once the song is queued');
same(count(array_filter(vote_paths($votes), function ($p) { return $p === '/api/relay/vote/round'; })), 1, 'intro: no ballot opens for the intro');
$cur->status = vote_status_inserted('Ghost.fseq', null, 1, 100);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'intro: played when the song starts');

// Intro that plays next anyway, song right behind it: nothing is inserted at all.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, 'Tree Twinkle.fseq', null, 3, 'Feliz Navidad.fseq', 'Intro - Feliz.fseq');
same($commands, array(), 'intro next anyway: nothing inserted for the intro');
check($S['vote']['chain'] !== null && $results() === array('r-2:queued'), 'intro next anyway: chain pending, queued reported');
$cur->status = iv('Intro - Feliz.fseq', null, 1, 6, 4);
lh_tick($S, $t++, $io);
same($commands, array(), 'intro next anyway: the song behind it is next anyway, nothing inserted');
check($S['vote']['chain'] === null && $S['vote']['queued']['name'] === 'Feliz Navidad.fseq' && $S['vote']['inWinner'] === false, 'intro next anyway: the song is queued');
$cur->status = iv('Feliz Navidad.fseq', 'Feliz Navidad.mp3', 1, 200, 5);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'intro next anyway: played');

// Inserted intro, but the song is the show's next row after where the show was: nothing more is inserted.
$plFile->merged = $introPl2;
$plFile->raw = $introPl2;
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, 'Opener.fseq', null, 1, 'Song X.fseq', 'Intro X.fseq', 4);
same($commands, array(array('Show', 3)), 'inserted intro: only the intro goes in');
$cur->status = vote_status_inserted('Intro X.fseq', null, 1, 6);
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 3)), 'inserted intro: the song is next after the show row, nothing inserted');
$cur->status = iv('Song X.fseq', null, 1, 100, 2, 4);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'inserted intro: played when the show resumes with the song');
$plFile->merged = $introPl;
$plFile->raw = $introPl;

// Intro not in the playlist, or refused: the song plays alone, as without an intro.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Nope.fseq');
same($commands, array(array('Show', 9)), 'intro absent: the song is inserted');
check($S['vote']['chain'] === null && $S['vote']['queued']['name'] === 'Ghost.fseq', 'intro absent: no chain, the song is queued');
same($results(), array('r-2:queued'), 'intro absent: queued reported');
$cur->status = vote_status_inserted('Ghost.fseq', null, 1, 100);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'intro absent: played');
intro_fresh($S, $votes, $commands, $t);
$vc->refuse = array(8);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$vc->refuse = array();
same($commands, array(array('Show', 8), array('Show', 9)), 'intro refused: FPP is asked for the song next');
check($S['vote']['chain'] === null && $S['vote']['queued']['name'] === 'Ghost.fseq' && $results() === array('r-2:queued'), 'intro refused: the song is queued alone');
// An intro with the same name as the song is no intro.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Ghost.fseq');
check($S['vote']['chain'] === null && $commands === array(array('Show', 9)), 'intro same as song: song alone');
// Song absent: missing, nothing inserted.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Gone.fseq', 'Intro - Ghost.fseq');
same($commands, array(), 'song absent: nothing inserted, not even the intro');
same($results(), array('r-2:missing'), 'song absent: missing');
check($S['vote']['chain'] === null, 'song absent: no chain');

// Something else starts instead of the intro: not_played. The song starting without its intro counts as played.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$cur->status = iv('Last Song.fseq', 'Last Song.mp3', 1, 200, 10);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:not_played'), 'chain: not_played when something else starts');
check($S['vote']['chain'] === null && $S['vote']['queued'] === null, 'chain: over');
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$cur->status = vote_status_inserted('Ghost.fseq', null, 1, 100);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'chain: played when the song itself starts');
same(LightHunt\lh_poll_seconds($S, $t), 5, 'chain: polls slow again');

// The song is refused while the intro plays: not_played.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$vc->refuse = array(9);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 6);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
$vc->refuse = array();
same($results(), array('r-2:queued', 'r-2:not_played'), 'chain: not_played when FPP refuses the song');
check($S['vote']['chain'] === null && $S['vote']['queued'] === null, 'chain: over after a refused song');
same(count($commands), 2, 'chain: the refused song is not asked for twice');

// Shuffle went on while the intro waited: cannot insert, not_played.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$plFile->raw = $introPl + array('random' => 1);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 6);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
$plFile->raw = $introPl;
same($commands, array(array('Show', 8)), 'chain shuffled: the song is not inserted');
same($results(), array('r-2:queued', 'r-2:not_played'), 'chain shuffled: not_played');

// FPP does not give the playlist while the intro starts: tried again on the next poll while the intro plays.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$plFile->raw = null;
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 6);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
check($S['vote']['chain'] !== null && $S['vote']['chain']['playing'] === true && $commands === array(array('Show', 8)), 'chain retry: waits, nothing inserted yet');
same(LightHunt\lh_poll_seconds($S, $t), 1, 'chain retry: still polling fast');
$plFile->raw = $introPl;
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 3, 4);
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8), array('Show', 9)), 'chain retry: the song is inserted once FPP answers');
check($S['vote']['chain'] === null && $S['vote']['queued']['name'] === 'Ghost.fseq' && $S['vote']['inWinner'] === true, 'chain retry: queued with the right state');
// A restart of the intro while its song still waits keeps what the first start worked out.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$plFile->raw = null;
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 60);
lh_tick($S, $t++, $io);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 30, 30);
lh_tick($S, $t++, $io);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 2, 58);
lh_tick($S, $t++, $io);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 4, 56);
lh_tick($S, $t++, $io);
check($S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, 'chain retry: an intro that restarts keeps inWinner and showPos');
$plFile->raw = $introPl;
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8), array('Show', 9)), 'chain retry: song inserted after the intro restarted');
$plFile->raw = $introPl;

// Light Hunt is down when the intro starts: no Light Hunt calls, but the song still goes in, and the result is sent later.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$n = count($votes);
$cur->reply = array('code' => 0, 'json' => null, 'retryAfter' => null, 'errno' => 7, 'error' => 'refused');
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 6);
lh_tick($S, $t++, $io);
same($S['lastOk'], false, 'offline: Light Hunt counted as unreachable');
same($commands, array(array('Show', 8), array('Show', 9)), 'offline: the song is inserted without Light Hunt');
same(count($votes), $n, 'offline: no call to Light Hunt');
$cur->status = vote_status_inserted('Ghost.fseq', null, 1, 100);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same(count($votes), $n, 'offline: still no call to Light Hunt');
$cur->reply = $votingOn;
$t += 100;
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'offline: the owed result goes out once Light Hunt answers');

// Voting switched off on the player, and off on Light Hunt, while the intro waits: the pick is still played out.
foreach (array('player', 'light hunt') as $off) {
    intro_fresh($S, $votes, $commands, $t);
    intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
    if ($off === 'player') {
        lh_write_json('voting.json', array('enabled' => false));
    } else {
        $cur->reply = $ok;
    }
    $cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 6);
    lh_tick($S, $t++, $io);
    same($commands, array(array('Show', 8), array('Show', 9)), "switched off on $off: the song is still queued behind the intro");
    $cur->status = vote_status_inserted('Ghost.fseq', null, 1, 100);
    lh_tick($S, $t++, $io);
    lh_tick($S, $t++, $io);
    same($results(), array('r-2:queued', 'r-2:played'), "switched off on $off: played still reported");
    lh_write_json('voting.json', array('enabled' => true));
    $cur->reply = $votingOn;
}

// A chain that never starts ends after 10 minutes, and the poller does not stay fast forever.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$start = $S['vote']['chain']['at'];
$cur->status = iv($carol[0], $carol[1], 190, 15, 1);
lh_tick($S, $start + 599, $io);
check($S['vote']['chain'] !== null && $results() === array('r-2:queued'), 'expiry: still waiting at 9 minutes 59');
same(LightHunt\lh_poll_seconds($S, $start + 599), 1, 'expiry: fast until then');
same(LightHunt\lh_poll_seconds($S, $start + 600), 5, 'expiry: slow again at 10 minutes even if no tick ran');
lh_tick($S, $start + 600, $io);
lh_tick($S, $start + 601, $io);
same($results(), array('r-2:queued', 'r-2:not_played'), 'expiry: not_played after 10 minutes');
check($S['vote']['chain'] === null, 'expiry: chain dropped');

// FPP 10.2 can show a new 12 second item with the old song's 64 second length for one poll: the ballot that opens is dropped, never claimed.
intro_fresh($S, $votes, $commands, $t);
$cur->status = iv('Intro - Ghost.fseq', null, 0, 64, 1);
lh_tick($S, $t++, $io);
$opened = count($votes);
$cur->status = iv('Intro - Ghost.fseq', null, 5, 7, 1);
lh_tick($S, $t += 5, $io);
check(strpos(json_encode(array_slice($votes, $opened)), 'claim') === false, 'wrong length frame: no claim during the intro');
check($S['vote']['roundId'] !== null, 'wrong length frame: one short reading only holds the claim');
$cur->status = iv('Intro - Ghost.fseq', null, 10, 2, 1);
lh_tick($S, $t += 5, $io);
check($S['vote']['roundId'] === null, 'wrong length frame: its ballot is dropped on the second short reading');
check(strpos(json_encode(array_slice($votes, $opened)), 'claim') === false, 'wrong length frame: still no claim');
// A real song keeps its ballot. FPP rounds both clocks down, so 60.5 seconds reads 60 and then 59; and one bad poll proves nothing.
$vc->claim = array('code' => 200, 'json' => array('status' => 'no_votes'), 'retryAfter' => null);
foreach (array(
    '60.5 s song' => array(array(0, 60), array(5, 54), array(10, 49), array(41, 18)),
    '60.5 s song that opened with a 200 s length' => array(array(0, 200), array(5, 54), array(10, 49), array(41, 18)),
    'one bad short poll' => array(array(0, 200), array(5, 7), array(10, 190), array(185, 15)),
    'bad polls later on' => array(array(0, 200), array(5, 195), array(5, 25), array(5, 24), array(185, 15)),
) as $label => $polls) {
    intro_fresh($S, $votes, $commands, $t);
    foreach ($polls as $p) {
        $cur->status = iv('Last Song.fseq', null, $p[0], $p[1], 10);
        lh_tick($S, $t += 5, $io);
    }
    same(count(array_keys(vote_paths($votes), '/api/relay/vote/claim')), 1, "wrong length frame: $label is still claimed");
}
// A 0/0 reading is no length at all: claimed as before, never dropped.
intro_fresh($S, $votes, $commands, $t);
$cur->status = iv('Last Song.fseq', null, 0, 200, 10);
lh_tick($S, $t += 5, $io);
$cur->status = iv('Last Song.fseq', null, 0, 0, 10);
lh_tick($S, $t += 5, $io);
same(count(array_keys(vote_paths($votes), '/api/relay/vote/claim')), 1, 'wrong length frame: 0/0 is not a length');

// 1 second polls send Light Hunt no more than 5 second polls did: reports and results are timed, not counted.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$posts = array();
$n = count($votes);
for ($i = 0; $i < 45; $i++) {
    $cur->status = iv($carol[0], $carol[1], 186 + $i, 15, 1);
    lh_tick($S, $t++, $io);
}
check(count($posts) <= 3, '1 s polls: at most one report per heartbeat (' . count($posts) . ' in 45 s)');
same(count($votes), $n, '1 s polls: no vote calls while the chain waits');
check($S['vote']['chain'] !== null, '1 s polls: chain still waiting');

// Nor when Light Hunt answers 429 or errors: no retry sooner than a 5 second poll would make it.
foreach (array(429, 500) as $code) {
    intro_fresh($S, $votes, $commands, $t);
    intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
    $cur->reply = array('code' => $code, 'json' => null, 'retryAfter' => 0);
    $io['rand'] = function () { return 0.0; };
    $sentAt = array();
    for ($i = 0; $i < 60; $i++) {
        $n = count($posts);
        lh_tick($S, $t++, $io);
        if (count($posts) > $n) {
            $sentAt[] = $t;
        }
    }
    $io['rand'] = function () { return 0.5; };
    $gaps = array();
    for ($i = 1; $i < count($sentAt); $i++) {
        $gaps[] = $sentAt[$i] - $sentAt[$i - 1];
    }
    check($gaps && min($gaps) >= 5, "1 s polls: $code is retried no sooner than 5 s (" . json_encode($gaps) . ')');
    $cur->reply = $votingOn;
}

// The song goes in behind the intro before the tags, the report and the owed results, each of which can take seconds.
$vc->result = array('code' => 0, 'json' => null, 'retryAfter' => null);
$plFile->raw = $introPl;
$plFile->raw['mainPlaylist'][] = pl_entry('media', null, 'Intro - Media.mp3');
foreach (array('Intro - Ghost.fseq', 'Intro - Media.mp3') as $introName) {
    intro_fresh($S, $votes, $commands, $t);
    intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', $introName);
    $order = array();
    $slow = $io;
    foreach (array('tags', 'post', 'vote', 'command') as $call) {
        $slow[$call] = function () use (&$order, $io, $call) {
            $order[] = $call;
            return call_user_func_array($io[$call], func_get_args());
        };
    }
    $t += 30;
    $cur->status = $introName === 'Intro - Ghost.fseq' ? vote_status_inserted($introName, 'Voice ' . $t . '.mp3', 0, 4) : vote_status_inserted(null, $introName, 0, 4);
    lh_tick($S, $t++, $slow);
    same($order, array('command', 'tags', 'post', 'vote'), "order: $introName, the song is queued first");
    same(end($commands), array('Show', 9), "order: $introName, and it is the song");
}
$plFile->raw = $introPl;
$vc->result = array('code' => 200, 'json' => array('ok' => true, 'paused' => false), 'retryAfter' => null);

// A repeating show on its last row wraps to row 1. FPP says repeat is off while an inserted item plays, so the
// show's own setting is remembered: the song the show resumes with is not inserted as well.
$repeats = function ($st) { $st['repeat_mode'] = 1; return $st; };
intro_fresh($S, $votes, $commands, $t);
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => $carol[0], 'intro' => array('lorName' => 'Intro - Ghost.fseq')), 'retryAfter' => null);
$cur->status = $repeats(iv('Last Song.fseq', null, 1, 200, 10));
lh_tick($S, $t++, $io);
$cur->status = $repeats(iv('Last Song.fseq', null, 185, 15, 10));
lh_tick($S, $t++, $io);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 10);
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8)), 'repeat: the song on row 1 is next anyway after an inserted intro');
intro_fresh($S, $votes, $commands, $t);
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => 'Ghost.fseq'), 'retryAfter' => null);
$cur->status = $repeats(iv('Last Song.fseq', null, 1, 200, 10));
lh_tick($S, $t++, $io);
$cur->status = $repeats(iv('Last Song.fseq', null, 185, 15, 10));
lh_tick($S, $t++, $io);
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'lorName' => $carol[0]), 'retryAfter' => null);
$cur->status = vote_status_inserted('Ghost.fseq', null, 1, 200);
lh_tick($S, $t++, $io);
$cur->status = vote_status_inserted('Ghost.fseq', null, 185, 15);
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 9)), 'repeat: a stacked vote for row 1 is next anyway too');
same(array_slice($results(), -1), array('r-5:queued'), 'repeat: and reported as queued');

// Paused and resumed during the intro, after its song was queued: the same item going on is not a new song.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 100);
lh_tick($S, $t++, $io);
$n = count($votes);
$cur->status['status_name'] = 'paused';
lh_tick($S, $t += 5, $io);
$cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 6, 95);
lh_tick($S, $t += 5, $io);
lh_tick($S, $t += 5, $io);
same(count($votes), $n, 'pause: no result and no round after resuming the intro');
check($S['vote']['queued']['name'] === 'Ghost.fseq' && $S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, 'pause: the song stays queued, inWinner and showPos are kept');
$cur->status = vote_status_inserted('Ghost.fseq', null, 1, 100);
lh_tick($S, $t += 5, $io);
lh_tick($S, $t += 5, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'pause: played when the song starts');
// And while the intro still waits: the song before it going on after a pause does not end the chain.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$cur->status['status_name'] = 'paused';
lh_tick($S, $t++, $io);
$cur->status['status_name'] = 'playing';
lh_tick($S, $t++, $io);
check($S['vote']['chain'] !== null && $results() === array('r-2:queued'), 'pause: the chain outlives a pause in the song before the intro');

// No answer from FPP is not a refusal: FPP may have taken the command (0 here: it hangs up without answering). A real answer
// other than 200 is one, and so is a connection FPP refused, which never reached it. (Nothing listens on port 1.)
same(LightHunt\lh_fpp_insert_next('Show', 8), false, 'insert: a refused connection is not queued');
foreach (array(0 => true, 200 => true, 400 => false, 500 => false) as $code => $want) {
    $proc = proc_open(array(PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 10); fread($c, 8192); ' . ($code ? '' : 'exit; ') . 'fwrite($c, "HTTP/1.1 ' . $code . ' X\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"); fclose($c);'), array(1 => array('pipe', 'w')), $pipes);
    putenv('LIGHTHUNT_FPP_URL=http://' . trim(fgets($pipes[1])));
    same(LightHunt\lh_fpp_insert_next('Show', 8), $want, "insert: FPP answering $code");
    proc_close($proc);
}
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');

require __DIR__ . '/recovery.php';
require __DIR__ . '/shoutout.php';
require __DIR__ . '/faces.php';

// A refused pairing (401) ends the chain and the fast polls at once.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
$cur->reply = array('code' => 401, 'json' => null, 'retryAfter' => null);
$log = (string) @file_get_contents(lh_log_file());
lh_tick($S, $t += 30, $io);
file_put_contents(lh_log_file(), $log); // the end of this file counts how often a 401 was logged, without this one
check($S['vote']['chain'] === null && $S['vote']['results'] === array(), '401: the chain is dropped and nothing is owed');
same(lh_read_json('handoff.json'), null, '401: the pending handoff is removed');
same(LightHunt\lh_poll_seconds($S, $t), 5, '401: back to 5 second polls at once');
$cur->reply = $votingOn;

// Paired again to another display: the old pairing's chain, queued winner and owed results are dropped.
foreach (array('Intro - Ghost.fseq', null) as $introName) {
    intro_fresh($S, $votes, $commands, $t);
    $vc->result = array('code' => 0, 'json' => null, 'retryAfter' => null);
    intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', $introName);
    check(count($S['vote']['results']) === 1, 'new pairing: a result is owed on the old one');
    $vc->result = array('code' => 200, 'json' => array('ok' => true, 'paused' => false), 'retryAfter' => null);
    $votes = array();
    pair('lhr_' . str_repeat('z', 43));
    $cur->status = vote_status_inserted('Intro - Ghost.fseq', null, 1, 10);
    lh_tick($S, $t += 30, $io);
    lh_tick($S, $t += 30, $io);
    check($S['vote']['chain'] === null && $S['vote']['queued'] === null, 'new pairing: no chain and no queued winner');
    if ($introName) {
        check($S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, 'new pairing: the inserted intro is still known as inserted, so the next vote finds the show row');
    }
    same($results(), array(), 'new pairing: nothing about the old round is sent with the new key');
    same(LightHunt\lh_poll_seconds($S, $t), 5, 'new pairing: 5 second polls');
    pair($KEY);
}
$vc->claim = array('code' => 200, 'json' => array('status' => 'no_votes'), 'retryAfter' => null);

@unlink(lh_file('voting.json'));
unpair();

require_once __DIR__ . '/../api.php';

unpair();
@unlink(lh_file('status.json'));
$s = lighthuntfpppluginStatus();
same($s['paired'], false, 'api: not paired');
same($s['pollerRunning'], false, 'api: no poller');

pair($KEY);
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 12326, 'displayName' => 'Elm Street', 'pairedAt' => gmdate('c', time() + 100)));
lh_write_json('status.json', array('result' => 'revoked', 'updatedAt' => time()), 0644);
same(lighthuntfpppluginStatus()['result'], null, 'api: a status older than the pairing is ignored');
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 12326, 'displayName' => 'Elm Street', 'pairedAt' => gmdate('c', time() - 100)));
$s = lighthuntfpppluginStatus();
same($s['result'], 'revoked', 'api: a status newer than the pairing is shown');
same($s['display']['name'], 'Elm Street', 'api: display name shown');
check(strpos(json_encode($s), 'lhr_') === false, 'api: the key never reaches the browser');
lh_write_json('status.json', array('result' => 'ok', 'updatedAt' => time() - 1000), 0644);
same(lighthuntfpppluginStatus()['result'], null, 'api: an old status is ignored');

lh_write_json('pending.json', array('code' => '123456', 'deviceSecret' => 's', 'expiresAt' => gmdate('c', time() + 300), 'lastCheck' => 0));
$s = lighthuntfpppluginStatus();
same($s['pending']['code'], '123456', 'api: pending code shown');
check(strpos(json_encode($s), '"s"') === false && !isset($s['pending']['deviceSecret']), 'api: the device secret never reaches the browser');
lh_write_json('pending.json', array('code' => '123456', 'deviceSecret' => 's', 'expiresAt' => gmdate('c', time() - 5), 'lastCheck' => 0));
same(lighthuntfpppluginPairCheck(), array('status' => 'expired'), 'api: an expired code is dropped');
check(!is_file(lh_file('pending.json')), 'api: expired pending file removed');

lighthuntfpppluginUnpair();
check(!is_file(lh_file('config.json')) && !is_file(lh_file('status.json')), 'api: unpair removes the key and status');
same(lighthuntfpppluginStatus()['paired'], false, 'api: unpaired after unpair');

/* ---------- api: the song voting switch ---------- */

unpair();
same(lighthuntfpppluginVotingSet(array('enabled' => true))['ok'], false, 'api: voting cannot be turned on before pairing');
same(lighthuntfpppluginVotingSet(array('enabled' => 'yes'))['ok'], false, 'api: voting switch needs true or false');
pair($KEY);
same(lighthuntfpppluginVotingSet(array('enabled' => true)), array('ok' => true, 'enabled' => true), 'api: voting turned on');
check(lh_voting_enabled(), 'api: voting switch saved');
same(lighthuntfpppluginStatus()['votingEnabled'], true, 'api: status shows the switch');
lighthuntfpppluginVotingSet(array('enabled' => false));
check(!lh_voting_enabled(), 'api: voting turned off');
lighthuntfpppluginVotingSet(array('enabled' => true));
lighthuntfpppluginUnpair();
check(!is_file(lh_file('voting.json')), 'api: unpair turns voting off');

/* ---------- pairstart refuses while paired; ensure is a POST that never pairs ---------- */

unpair();
$r = lighthuntfpppluginPairStart();
check($r['ok'] === false && strpos($r['error'], 'already paired') === false, 'api: unpaired pairstart goes on to ask Light Hunt (and fails here, nothing listens)');
check(!is_file(lh_file('pending.json')), 'api: a failed pairstart leaves no pending file');
pair($KEY);
same(lighthuntfpppluginPairStart(), array('ok' => false, 'error' => 'This player is already paired. Press Unpair first.'), 'api: a paired player refuses to start another pairing');
check(!is_file(lh_file('pending.json')), 'api: the refusal writes nothing');
same(lh_config()['key'], $KEY, 'api: the refusal keeps the existing pairing');
touch(lh_file('stopped'));
same(lighthuntfpppluginEnsure(), array('ok' => true), 'api: ensure answers ok');
check(!lh_daemon_running(), 'api: ensure does not start the poller while stopped');
unlink(lh_file('stopped'));
unpair();
same(lh_base_url(), 'http://127.0.0.1:1', 'the base URL comes from the environment variable');
@unlink(lh_file('status.json'));
file_put_contents(lh_file('base_url'), 'http://example.invalid');
same(lh_base_url(), 'http://127.0.0.1:1', 'a base_url file is ignored');
putenv('LIGHTHUNT_BASE_URL');
same(lh_base_url(), 'https://lightshunt.com', 'production by default');
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
unlink(lh_file('base_url'));

/* ---------- The log folder is found the way FPP finds it ---------- */

$plain = lh_log_file();
same($plain, $tmp . '/logs/plugin-lighthunt-fpp-plugin.log', 'log: <media>/logs without LOGDIR or settings');
$GLOBALS['settings'] = array('logDirectory' => '/fpp/logs/');
same(lh_log_file(), '/fpp/logs/plugin-lighthunt-fpp-plugin.log', 'log: FPP settings logDirectory');
putenv('LOGDIR=/exported/logs');
same(lh_log_file(), '/exported/logs/plugin-lighthunt-fpp-plugin.log', 'log: the exported LOGDIR wins');
putenv('LOGDIR');
unset($GLOBALS['settings']);
same(lh_log_file(), $plain, 'log: back to <media>/logs');

/* ---------- Network errors: curl errno to message ---------- */

same(lh_reason_key(array('code' => 0, 'errno' => 60)), 'tls', 'errno 60 is a certificate problem');
same(lh_reason_key(array('code' => 0, 'errno' => 35)), 'tls', 'errno 35 is a TLS handshake problem');
same(lh_reason_key(array('code' => 0, 'errno' => 6)), 'network', 'errno 6 (DNS) is a network problem');
same(lh_reason_key(array('code' => 0)), 'network', 'no errno is a network problem');
same(lh_reason_key(array('code' => 503, 'errno' => 0)), 'http_503', 'an HTTP error keeps its code');
$tlsText = lh_reason_text('tls', 1760000000);
check(strpos($tlsText, 'Secure connection to Light Hunt failed. Check this player\'s date and time (it says ') === 0, 'tls message wording');
check(strpos($tlsText, date('Y', 1760000000)) !== false, 'tls message shows the local date');
same(lh_reason_text('network', 1), 'Could not reach Light Hunt. Check this device has internet access.', 'network message');
same(lh_reason_text('http_503', 1), 'Light Hunt answered with an error (HTTP 503).', 'http message');

// A failing send records the reason in status.json and logs the curl error, not "HTTP 0".
$KEY3 = 'lhr_' . str_repeat('t', 43);
pair($KEY3);
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, array('code' => 0, 'json' => null, 'retryAfter' => null, 'errno' => 60, 'error' => 'SSL certificate problem: certificate is not yet valid', 'serverTime' => null));
$S = lh_new_state();
lh_tick($S, 8000, $io);
same(lh_read_json('status.json')['reason'], 'tls', 'status.json carries the reason');
same(lh_read_json('status.json')['result'], 'offline', 'and says offline');
lh_write_json('config.json', array('key' => $KEY3, 'displayId' => 1, 'displayName' => 'x', 'pairedAt' => gmdate('c', time() - 100)));
lh_write_json('status.json', array_merge(lh_read_json('status.json'), array('updatedAt' => time())), 0644);
check(strpos((string) lighthuntfpppluginStatus()['reason'], 'Secure connection to Light Hunt failed') === 0, 'api: the status shows the reason as a sentence');
$log = (string) @file_get_contents(lh_log_file());
check(strpos($log, 'curl error 60: SSL certificate problem') !== false && strpos($log, 'HTTP 0') === false, 'the log holds the curl error, not HTTP 0');
$cur->reply = $ok;
lh_tick($S, 8030, $io);
same(lh_read_json('status.json')['reason'], null, 'the reason clears when sending works again');
unpair();

/* ---------- Clock skew: codes expire on the player's clock ---------- */

$now = 1760000000;
$exp = gmdate('c', $now + 600 + 3600); // Light Hunt's clock is an hour ahead of the player's
same(lh_local_deadline($exp, $now + 3600, $now), $now + 600, 'a code lives 10 minutes on the player\'s clock whatever its clock says');
same(lh_local_deadline(gmdate('c', $now + 600), null, $now), $now + 600, 'no Date header: fall back to the local clock');
same(lh_local_deadline('garbage', 5, $now), $now + 600, 'unreadable expiry falls back to 10 minutes');
same(lh_pending_deadline(array('expiresAt' => gmdate('c', $now), 'deadline' => $now + 42)), $now + 42, 'the stored local deadline wins');
same(lh_pending_deadline(array('expiresAt' => gmdate('c', $now))), $now, 'older pending files fall back to expiresAt');
same(lh_clock_warning($now, $now + 300), null, '5 minutes of skew is fine');
check(strpos((string) lh_clock_warning($now, $now + 301), 'ahead of') !== false, 'a clock over 5 minutes fast warns');
check(strpos((string) lh_clock_warning($now, $now - 3600), 'behind') !== false, 'a clock over 5 minutes slow warns');
same(lh_clock_warning(null, $now), null, 'no server time, no warning');

// End to end: a code past expiresAt but inside its local deadline is still live, and the reverse.
lh_write_json('pending.json', array('code' => '654321', 'deviceSecret' => 's', 'expiresAt' => gmdate('c', time() - 3000), 'deadline' => time() + 500, 'lastCheck' => 0));
same(lighthuntfpppluginStatus()['pending']['code'], '654321', 'api: a code past expiresAt but inside its local deadline is still live');
lh_write_json('pending.json', array('code' => '654321', 'deviceSecret' => 's', 'expiresAt' => gmdate('c', time() + 3000), 'deadline' => time() - 5, 'lastCheck' => 0));
same(lighthuntfpppluginPairCheck(), array('status' => 'expired'), 'api: a code past its local deadline is expired');
@unlink(lh_file('pending.json'));

// paircheck writes files, so it is a POST.
$methods = array();
foreach (getEndpointslighthuntfppplugin() as $e) {
    $methods[$e['endpoint']] = $e['method'];
}
same($methods['paircheck'], 'POST', 'paircheck is a POST');
same($methods['status'], 'GET', 'status stays a GET');
same($methods['ensure'], 'POST', 'ensure is a POST');
same($methods['pairstart'], 'POST', 'pairstart is a POST');

/* ---------- Feedback: sent only on Send, redacted, never carries the key ---------- */

same($methods['feedbackpreview'], 'GET', 'feedbackpreview is a GET');
same($methods['feedback'], 'POST', 'feedback is a POST');

same(lh_redact_log('key lhr_' . str_repeat('k', 43) . ' used'), 'key <key> used', 'redact: pairing key');
same(lh_redact_log('lhr_abc-DEF_123'), '<key>', 'redact: short lhr_ token too');
same(lh_redact_log('open /home/fpp/media/x.fseq and /home/joey/y'), 'open /home/<user>/media/x.fseq and /home/<user>/y', 'redact: Linux home folders');
same(lh_redact_log('C:\Users\Joey Smith\Docs D:/Users/ann/x'), 'C:\Users\<user> Smith\Docs D:/Users/<user>/x', 'redact: Windows home folders, any drive, either slash');
same(lh_redact_log('from 192.168.1.24 to 8.8.8.8:53'), 'from <ip> to <ip>:53', 'redact: IPv4 addresses');
same(lh_redact_log('Pair 1.2.3 version 10.2'), 'Pair 1.2.3 version 10.2', 'redact: version numbers stay');
same(lh_redact_log(lh_redact_log('/home/a 1.2.3.4 lhr_x')), '/home/<user> <ip> <key>', 'redact: running it twice changes nothing');
same(lh_redact_log("bad \xB1 byte /home/x"), "bad \xB1 byte /home/<user>", 'redact: invalid UTF-8 survives');

// lh_log_tail: last 20 lines, null for missing, empty or unreadable.
$logDir = $tmp . '/tail';
@mkdir($logDir, 0775, true);
$logPath = $logDir . '/t.log';
file_put_contents($logPath, implode("\n", array_map(function ($i) { return "line $i"; }, range(1, 30))) . "\n");
$tail = lh_log_tail($logPath);
same(substr_count($tail, "\n") + 1, 20, 'log tail: 20 lines');
check(strpos($tail, 'line 30') !== false && strpos($tail, 'line 10') === false && strpos($tail, 'line 11') !== false, 'log tail: the last 20, newest included');
same(lh_log_tail($logDir . '/missing.log'), null, 'log tail: missing file is none');
file_put_contents($logPath, "\n\n");
same(lh_log_tail($logPath), null, 'log tail: empty file is none');
file_put_contents($logPath, str_repeat("x\n", 100000) . "last\n");
$tail = lh_log_tail($logPath);
check(substr_count($tail, "\n") + 1 === 20 && substr($tail, -4) === 'last', 'log tail: a large file is read from its end');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    file_put_contents($logPath, "secret\n");
    chmod($logPath, 0000);
    same(lh_log_tail($logPath), null, 'log tail: an unreadable log is left out silently');
    chmod($logPath, 0600);
}

// lh_build_feedback: allowed keys only, clipped, log only when asked.
$ctx = array(
    'pluginVersion' => '0.3.0', 'fppVersion' => '10.2', 'fppBranch' => 'master', 'phpVersion' => '8.2.0',
    'lastResult' => 'offline', 'lastReason' => 'tls', 'lastReportAt' => '2026-10-26T20:15:00+00:00', 'paired' => true,
    'log' => "ok /home/fpp/x\nfrom 10.0.0.5 key lhr_" . str_repeat('z', 43),
    'key' => $KEY, 'deviceSecret' => 'shh', 'displayName' => 'Elm Street',
);
$fb = lh_build_feedback('  The song stops.  ', '  me@example.com ', $ctx, true);
same($fb['source'], 'fpp', 'feedback: source is fpp');
same($fb['message'], 'The song stops.', 'feedback: message is trimmed');
same($fb['email'], 'me@example.com', 'feedback: email is trimmed');
same($fb['context']['fppVersion'], '10.2', 'feedback: carries the FPP version');
same($fb['context']['paired'], true, 'feedback: paired stays a boolean');
same($fb['context']['log'], "ok /home/<user>/x\nfrom <ip> key <key>", 'feedback: the log is redacted again on the way out');
check(!isset($fb['context']['key']) && !isset($fb['context']['deviceSecret']) && !isset($fb['context']['displayName']), 'feedback: unknown context keys are dropped');
check(strpos(json_encode($fb), 'lhr_') === false && strpos(json_encode($fb), 'shh') === false, 'feedback: no key or secret anywhere in the body');
check(!isset(lh_build_feedback('hello there', '', $ctx, false)['context']['log']), 'feedback: no log unless asked');
check(!isset(lh_build_feedback('hello there', '', $ctx, false)['email']), 'feedback: no email key when none was typed');
same(array_keys($fb), array('source', 'message', 'email', 'context'), 'feedback: the body has exactly these keys');
$bigLog = implode("\n", array_fill(0, 400, 'a line that is 30 chars long...'));
$fb = lh_build_feedback('hello there', '', array('log' => $bigLog), true);
check(strlen($fb['context']['log']) <= 8000 && substr($fb['context']['log'], -3) === '...', 'feedback: the log is cut to 8000 characters from the end');
check(strpos($fb['context']['log'], 'a line that is 30 chars long...') === 0, 'feedback: a cut log starts on a whole line');
same(lh_text_length_via(lh_build_feedback(str_repeat("\u{1F384}", 3000), '', array(), false)['message']), 2000, 'feedback: a long message is clipped to 2000 characters');
// FPP's PHP image ships without mbstring, so count characters the way the plugin does.
function lh_text_length_via($s)
{
    return (int) preg_match_all('/./su', $s);
}

// Results shown to the owner.
same(lh_feedback_result(array('code' => 200, 'json' => array('ok' => true))), array('ok' => true), 'result: 200 is ok');
same(lh_feedback_result(array('code' => 429, 'json' => null)), array('ok' => false, 'reason' => 'Too many reports, try again later.'), 'result: 429 is friendly');
same(lh_feedback_result(array('code' => 0, 'json' => null, 'errno' => 6))['reason'], 'Could not reach Light Hunt. Check this device has internet access.', 'result: offline');
same(lh_feedback_result(array('code' => 503, 'json' => array('code' => 'unavailable')))['reason'], 'Light Hunt answered with an error (HTTP 503).', 'result: 503');
check(strpos(lh_feedback_result(array('code' => 400, 'json' => array('code' => 'invalid_email')))['reason'], 'email') !== false, 'result: a refused email says so');

// The endpoint: the browser sends words only; the player builds the rest.
unpair();
$sent = array();
$fake = function ($path, $body, $key) use (&$sent) {
    $sent[] = array('path' => $path, 'body' => json_decode($body, true), 'raw' => $body, 'key' => $key);
    return array('code' => 200, 'json' => array('ok' => true, 'id' => 'x'), 'retryAfter' => null);
};
same(lighthuntfpppluginFeedbackSend(array('message' => 'abcd'), $fake), array('ok' => false, 'reason' => 'Write at least 5 characters.'), 'api: under 5 characters is refused');
same(lighthuntfpppluginFeedbackSend(array('message' => '   abcd   '), $fake)['ok'], false, 'api: spaces do not count');
same(lighthuntfpppluginFeedbackSend(array('message' => str_repeat('a', 2001)), $fake)['reason'], 'Keep it under 2000 characters.', 'api: over 2000 characters is refused');
same(lighthuntfpppluginFeedbackSend(array('message' => 'hello there', 'email' => 'not an email'), $fake)['reason'], 'That email address does not look right.', 'api: a bad email is refused');
same(lighthuntfpppluginFeedbackSend(array('message' => array('x')), $fake)['ok'], false, 'api: a non-string message is refused');
same(count($sent), 0, 'api: refused feedback sends nothing');

// Unpaired: anonymous, email allowed, a browser-supplied context is ignored.
$r = lighthuntfpppluginFeedbackSend(array('message' => 'The song stops', 'email' => 'me@example.com', 'includeLog' => false,
    'context' => array('fppVersion' => 'forged'), 'source' => 'relay'), $fake);
same($r, array('ok' => true), 'api: feedback sent');
same($sent[0]['path'], '/api/feedback/report', 'api: posts to /api/feedback/report');
same($sent[0]['key'], null, 'api: unpaired sends no Authorization key');
same($sent[0]['body']['source'], 'fpp', 'api: the source is always fpp');
same($sent[0]['body']['email'], 'me@example.com', 'api: the typed email is sent');
same($sent[0]['body']['context']['pluginVersion'], LH_VERSION, 'api: plugin version added by the player');
same($sent[0]['body']['context']['paired'], false, 'api: paired flag read on the player');
check(!isset($sent[0]['body']['context']['log']), 'api: no log when includeLog is false');
check(strpos($sent[0]['raw'], 'forged') === false, 'api: a browser-supplied context is ignored');

// Paired: the key travels as the header only, and the log is redacted and optional.
$logHome = $tmp . '/fblogs';
@mkdir($logHome, 0775, true);
putenv('LOGDIR=' . $logHome);
file_put_contents(lh_log_file(), "2026 Paired with 192.168.1.50 as /home/pi/x\nkey lhr_" . str_repeat('q', 43) . "\n");
pair($KEY);
lh_write_json('status.json', array('result' => 'offline', 'reason' => 'tls', 'lastReportAt' => 1760000000, 'updatedAt' => time()), 0644);
$sent = array();
lighthuntfpppluginFeedbackSend(array('message' => 'hello there', 'includeLog' => true), $fake);
same($sent[0]['key'], $KEY, 'api: paired sends the key as the Authorization key');
check(strpos($sent[0]['raw'], $KEY) === false && strpos($sent[0]['raw'], 'lhr_') === false, 'api: the key is never in the body');
same($sent[0]['body']['context']['paired'], true, 'api: paired flag true');
same($sent[0]['body']['context']['lastResult'], 'offline', 'api: last result from status.json');
same($sent[0]['body']['context']['lastReason'], 'tls', 'api: last reason from status.json');
same($sent[0]['body']['context']['lastReportAt'], gmdate('c', 1760000000), 'api: last report time is ISO 8601');
check(strpos($sent[0]['body']['context']['log'], '192.168') === false && strpos($sent[0]['body']['context']['log'], '/home/pi') === false, 'api: the log is redacted');
check(strpos($sent[0]['body']['context']['log'], '<ip>') !== false && strpos($sent[0]['body']['context']['log'], '<key>') !== false, 'api: the log shows the replacements');
$sent = array();
lighthuntfpppluginFeedbackSend(array('message' => 'hello there', 'includeLog' => 'yes'), $fake);
check(!isset($sent[0]['body']['context']['log']), 'api: includeLog must be exactly true');

// The preview is the same context, without the words, and holds no key.
$pv = lighthuntfpppluginFeedbackPreview();
same($pv['ok'], true, 'preview: ok');
same($pv['context']['pluginVersion'], LH_VERSION, 'preview: shows the plugin version');
check(isset($pv['context']['log']) && strpos($pv['context']['log'], '<ip>') !== false, 'preview: shows the redacted log');
check(strpos(json_encode($pv), 'lhr_') === false && strpos(json_encode($pv), $KEY) === false && !isset($pv['message']), 'preview: no key and no message');
unlink(lh_log_file());
check(!isset(lighthuntfpppluginFeedbackPreview()['context']['log']), 'preview: no log key when there is no log');

// A failed send leaves the words with the owner and says why.
$down = function ($path, $body, $key) { return array('code' => 0, 'json' => null, 'retryAfter' => null, 'errno' => 6, 'error' => 'x', 'serverTime' => null); };
same(lighthuntfpppluginFeedbackSend(array('message' => 'hello there'), $down), array('ok' => false, 'reason' => 'Could not reach Light Hunt. Check this device has internet access.'), 'api: a network failure is reported');
$limited = function ($path, $body, $key) { return array('code' => 429, 'json' => array('code' => 'rate_limited'), 'retryAfter' => 60); };
same(lighthuntfpppluginFeedbackSend(array('message' => 'hello there'), $limited)['reason'], 'Too many reports, try again later.', 'api: rate limited');
$fblog = (string) @file_get_contents(lh_log_file());
check(strpos($fblog, 'hello there') === false && strpos($fblog, 'lhr_') === false, 'api: the log never holds the message or a key');
putenv('LOGDIR');
@unlink(lh_file('status.json'));
unpair();

/* ---------- 0.4.1 hardening ---------- */

// The heartbeat leaves room for two lost posts before Light Hunt calls the sender stale (60 s).
same(\LightHunt\LH_HEARTBEAT_SECONDS, 20, 'heartbeat is 20 seconds');
same(LH_VERSION, '1.2.0', 'plugin version');

// Intervals run on the monotonic clock: a wall clock that steps back (NTP on a Pi with no RTC) changes nothing.
pair($KEY);
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$S = lh_new_state();
lh_tick($S, 5000, $io, 100);
same(count($posts), 1, 'mono: first tick sends');
lh_tick($S, 100, $io, 125); // the wall clock stepped back an hour and more; 25 real seconds passed
same(count($posts), 2, 'mono: a wall clock stepping back does not stall the heartbeat');
lh_tick($S, 9999999, $io, 130); // the wall clock jumped forward; 5 real seconds passed
same(count($posts), 2, 'mono: a wall clock jumping forward does not fire early');
same(lh_read_json('status.json')['lastReportAt'], 100, 'mono: the owner sees wall-clock time');
$cur->reply = array('code' => 503, 'json' => null, 'retryAfter' => null);
$S = lh_new_state();
$posts = array();
lh_tick($S, 5000, $io, 100);   // fails, waits 5
lh_tick($S, 1, $io, 104);
same(count($posts), 1, 'mono: backoff is not shortened by a wall clock step back');
lh_tick($S, 99999, $io, 105);
same(count($posts), 2, 'mono: backoff ends on monotonic time');

// Only real answers are remembered for tags. A timeout or 5xx from FPP is asked again after a minute.
same(\LightHunt\lh_fpp_tags('a.mp3'), null, 'tags: no answer from FPP is null, not "no tags"');
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$cur->tags = null;
$S = lh_new_state();
lh_tick($S, 9000, $io, 9000);
same($cur->tagCalls, 1, 'tags: first look-up');
check(!isset($posts[0]['body']['mediaTitle']), 'tags: reported without tags while FPP has no answer');
lh_tick($S, 9020, $io, 9020);
lh_tick($S, 9040, $io, 9040);
same($cur->tagCalls, 1, 'tags: a failed look-up is not repeated inside a minute');
$cur->tags = array('title' => 'Tagged', 'artist' => 'Artist');
lh_tick($S, 9060, $io, 9060);
same($cur->tagCalls, 2, 'tags: tried again after a minute');
same($posts[count($posts) - 1]['body']['mediaTitle'], 'Tagged', 'tags: the retry reaches the report');
lh_tick($S, 9080, $io, 9080);
same($cur->tagCalls, 2, 'tags: a real answer is remembered');
$cur->tags = array('title' => '', 'artist' => ''); // a file with no tags is a real answer too
$cur->fixture = 'playing-media-only';
lh_tick($S, 9100, $io, 9100);
lh_tick($S, 9120, $io, 9120);
lh_tick($S, 9140, $io, 9140);
same($cur->tagCalls, 3, 'tags: "no tags" is remembered for a file');

// 200 must say ok:true. A proxy or login page answering 200 is not Light Hunt.
foreach (array(array('code' => 200, 'json' => null), array('code' => 200, 'json' => array('ok' => false)), array('code' => 200, 'json' => array('message' => 'ok'))) as $i => $bad) {
    $posts = array();
    list($cur, $io) = harness('playing-sequence-and-media', $posts, $bad + array('retryAfter' => null));
    $S = lh_new_state();
    lh_tick($S, 100, $io);
    same(lh_read_json('status.json')['result'], 'offline', "200 without ok:true #$i is not Live");
    same(lh_read_json('status.json')['reason'], 'bad_reply', "200 without ok:true #$i has its own reason");
    same(lh_read_json('status.json')['lastReportAt'], null, "200 without ok:true #$i is not counted as a report");
    lh_tick($S, 102, $io);
    same(count($posts), 1, "200 without ok:true #$i backs off");
}
check(strpos(lh_reason_text('bad_reply', 1), 'Something other than Light Hunt answered') === 0, 'bad_reply has a sentence');
$cur->reply = $ok;
lh_tick($S, 200, $io);
same(lh_read_json('status.json')['result'], 'ok', 'a real answer clears bad_reply');

// Retry-After is clamped to 10 minutes and the failure backoff is spread by 20%.
same(lh_retry_after(null), 2, 'retry-after: missing is 2 seconds');
same(lh_retry_after(0), 2, 'retry-after: at least 2');
same(lh_retry_after(30), 30, 'retry-after: honoured');
same(lh_retry_after(99999), 600, 'retry-after: at most 10 minutes');
same(lh_retry_after(-5), 2, 'retry-after: negative is 2');
$cur->reply = array('code' => 429, 'json' => null, 'retryAfter' => 99999);
$S = lh_new_state();
$posts = array();
lh_tick($S, 3000, $io);
lh_tick($S, 3599, $io);
same(count($posts), 1, 'retry-after: a huge value still waits');
lh_tick($S, 3600, $io);
same(count($posts), 2, 'retry-after: but no longer than 10 minutes');
same(lh_backoff(1, 0.0), 4, 'backoff: first wait spread low');
same(lh_backoff(1, 1.0), 6, 'backoff: first wait spread high');
same(lh_backoff(1, 0.5), 5, 'backoff: first wait at the middle');
same(lh_backoff(5, 0.0), 48, 'backoff: capped wait spread low');
same(lh_backoff(5, 1.0), 72, 'backoff: capped wait spread high');
same(lh_backoff(9, 0.5), 60, 'backoff: stays at the cap');
same(lh_backoff(0, 0.5), 5, 'backoff: zero failures counts as the first');
$spread = array();
for ($i = 0; $i < 200; $i++) {
    $spread[lh_backoff(3)] = true;
}
check(min(array_keys($spread)) >= 16 && max(array_keys($spread)) <= 24 && count($spread) > 2, 'backoff: random spread stays within 20% and varies');

// A song restarting (a loop of one song, or the same song twice) is sent, though its signature did not change,
// once two polls in a row show its clock back near the start.
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$st = fixture('playing-sequence-and-media');
$cur->status = $st;
$S = lh_new_state();
lh_tick($S, 7000, $io);
same(count($posts), 1, 'restart: first send');
$st['seconds_played'] = '83';
$cur->status = $st;
lh_tick($S, 7005, $io);
same(count($posts), 1, 'restart: playing on sends nothing');
$st['seconds_played'] = '2';
$cur->status = $st;
lh_tick($S, 7010, $io);
same(count($posts), 1, 'restart: one poll back at the start sends nothing yet');
$st['seconds_played'] = '7';
$cur->status = $st;
lh_tick($S, 7015, $io);
same(count($posts), 2, 'restart: the second poll confirms it and sends');
$st['seconds_played'] = '10';
$cur->status = $st;
lh_tick($S, 7020, $io);
$st['seconds_played'] = '7';
$cur->status = $st;
lh_tick($S, 7025, $io);
same(count($posts), 2, 'restart: a dip of 3 seconds is not a restart');
// A restart that arrives while sending is backing off is not forgotten.
$st['seconds_played'] = '90';
$cur->status = $st;
lh_tick($S, 7026, $io);
$st['seconds_played'] = '1';
$cur->status = $st;
lh_tick($S, 7027, $io);          // first poll of the restart: held
$cur->reply = array('code' => 503, 'json' => null, 'retryAfter' => null);
$st['seconds_played'] = '2';
$cur->status = $st;
lh_tick($S, 7028, $io);          // confirmed, the post fails, waits 5
$cur->reply = $ok;
$before = count($posts);
$st['seconds_played'] = '7';
$cur->status = $st;
lh_tick($S, 7033, $io);
same(count($posts), $before + 1, 'restart: retried after the backoff');

// FPP 7, 8 and 9, right after an inserted song is queued: one poll shows the finished song at 0:00, the next
// shows the inserted song. The 0:00 frame is never sent, not even when a heartbeat is due.
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$st = fixture('playing-sequence-and-media');
$st['seconds_played'] = '150';
$cur->status = $st;
$S = lh_new_state();
lh_tick($S, 8000, $io);
same(count($posts), 1, 'insert boundary: song playing is sent');
$st['seconds_played'] = '0';
$cur->status = $st;
lh_tick($S, 8000 + LH_HEARTBEAT_SECONDS, $io);
same(count($posts), 1, 'insert boundary: the 0:00 frame sends nothing, even with a heartbeat due');
$next = $st;
$next['current_song'] = 'Inserted.mp3';
$next['seconds_played'] = '4';
$cur->status = $next;
lh_tick($S, 8005 + LH_HEARTBEAT_SECONDS, $io);
same(count($posts), 2, 'insert boundary: the inserted song is sent next');
same(end($posts)['body']['mediaFilename'], 'Inserted.mp3', 'insert boundary: and it names the inserted song');

// Multisync remote: sends nothing, says why, and sends again the moment it is a player.
$posts = array();
list($cur, $io) = harness('multisync-remote', $posts, $ok);
$S = lh_new_state();
lh_tick($S, 100, $io);
lh_tick($S, 130, $io);
same(count($posts), 0, 'remote: a multisync remote sends nothing');
same(lh_read_json('status.json')['result'], 'remote', 'remote: status says remote');
same(lh_read_json('status.json')['reason'], 'remote', 'remote: with a reason');
same(lh_reason_text('remote', 1), 'This player is a multisync remote. Pair the master player instead.', 'remote: message');
check(lh_fpp_is_remote(fixture('multisync-remote')) && !lh_fpp_is_remote(fixture('playing-sequence-and-media')) && !lh_fpp_is_remote(array()), 'remote: only mode_name remote counts');
$cur->fixture = 'playing-sequence-and-media';
lh_tick($S, 135, $io);
same(count($posts), 1, 'remote: becoming a player sends at once');
same(substr_count((string) file_get_contents(lh_log_file()), 'multisync remote, so it sends nothing'), 1, 'remote: logged once');

// A copied SD card: the hardware id differs from the one the pairing pinned.
same(lh_fpp_uuid(array('uuid' => ' M1-00000000 ')), 'M1-00000000', 'uuid: trimmed');
same(lh_fpp_uuid(array('uuid' => 'Unknown')), null, 'uuid: "Unknown" is no id');
same(lh_fpp_uuid(array('uuid' => '')), null, 'uuid: empty is no id');
same(lh_fpp_uuid(array()), null, 'uuid: missing is no id');
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 1, 'displayName' => 'x', 'pairedAt' => 'x', 'uuid' => 'M1-OTHER'));
$S = lh_new_state();
lh_tick($S, 100, $io);
lh_tick($S, 130, $io);
same(count($posts), 0, 'clone: a different hardware id sends nothing');
same(lh_read_json('status.json')['result'], 'cloned', 'clone: status says cloned');
same(lh_reason_text('cloned', 1), 'This looks like a copy of another player\'s SD card. Unpair and pair this player again.', 'clone: message');
same(lh_config()['uuid'], 'M1-OTHER', 'clone: the pinned id is not overwritten');
same(substr_count((string) file_get_contents(lh_log_file()), 'looks like a copy of another player'), 1, 'clone: logged once');
// Paired before 0.4.1 (no id stored): the first id seen is adopted, and sending goes on.
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 1, 'displayName' => 'x', 'pairedAt' => 'x'));
$S = lh_new_state();
lh_tick($S, 200, $io);
same(count($posts), 1, 'clone: an older pairing with no id sends');
same(lh_config()['uuid'], 'M1-00000000', 'clone: an older pairing adopts the first id it sees');
same(lh_config()['key'], $KEY, 'clone: adopting keeps the key');
// FPP with no usable id: nothing to compare, sends normally.
$noId = fixture('playing-sequence-and-media');
$noId['uuid'] = 'Unknown';
$cur->status = $noId;
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 1, 'displayName' => 'x', 'pairedAt' => 'x', 'uuid' => 'M1-OTHER'));
$S = lh_new_state();
$posts = array();
lh_tick($S, 300, $io);
same(count($posts), 1, 'clone: no id from FPP means no check');
$cur->status = null;
unpair();

// A bad-UTF-8 name (Latin-1) must not blank the status file, the report or an FPP answer.
$latin = "Caf\xE9.mp3";
lh_write_json('status.json', array('song' => $latin, 'result' => 'ok'), 0644);
check(lh_read_json('status.json') !== null && strpos(lh_read_json('status.json')['song'], 'Caf') === 0, 'utf8: a Latin-1 name still writes status.json');
$enc = lh_encode_report(array('source' => 'fpp', 'state' => 'playing', 'mediaFilename' => $latin));
check($enc !== false && json_decode($enc, true)['mediaFilename'] === "Caf\u{FFFD}.mp3", 'utf8: a Latin-1 name still encodes the report');
$probe = $tmp . '/latin1.json';
file_put_contents($probe, "{\"status_name\":\"playing\",\"current_song\":\"$latin\"}");
$r = lh_http('GET', 'file://' . $probe); // curl reports code 0 for file://, but the body is still decoded
check(isset($r['json']['current_song']) && $r['json']['current_song'] === "Caf\u{FFFD}.mp3", 'utf8: an FPP answer with a Latin-1 name still decodes');
unlink($probe);

// A tick that throws is logged once, then once more when it clears.
pair($KEY);
$boom = array('status' => function () { throw new \RuntimeException('disk gone'); }, 'tags' => null, 'post' => null);
$S = lh_new_state();
for ($i = 0; $i < 5; $i++) {
    lh_safe_tick($S, 100 + $i * 5, $boom);
}
same(substr_count((string) file_get_contents(lh_log_file()), 'Poller error: disk gone'), 1, 'errors: a repeated error is logged once');
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
lh_safe_tick($S, 200, $io);
lh_safe_tick($S, 205, $io);
same(substr_count((string) file_get_contents(lh_log_file()), 'Poller error cleared'), 1, 'errors: logged once more when it clears');
$boom2 = array('status' => function () { throw new \RuntimeException('other'); }, 'tags' => null, 'post' => null);
lh_safe_tick($S, 210, $boom2);
lh_safe_tick($S, 215, $boom);
same(substr_count((string) file_get_contents(lh_log_file()), 'Poller error: disk gone'), 2, 'errors: a different error is logged');
unpair();

// status.json lives in RAM when /dev/shm is there, and the settings page reads it from the same place.
$shm = $tmp . '/shm';
@unlink(lh_file('status.json'));
same(lh_status_path(), lh_data_dir() . '/status.json', 'status path: the data folder when there is no /dev/shm');
@mkdir($shm, 0775, true);
putenv('LIGHTHUNT_SHM_DIR=' . $shm);
same(lh_status_path(), $shm . '/lighthunt-fpp-plugin-status.json', 'status path: RAM when /dev/shm is there');
pair($KEY);
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $ok);
$S = lh_new_state();
lh_tick($S, time(), $io);
check(is_file($shm . '/lighthunt-fpp-plugin-status.json') && !is_file(lh_data_dir() . '/status.json'), 'status path: written in RAM, not on the SD card');
// logind empties /dev/shm for fpp when an SSH session as fpp ends. The next tick writes it back, not 60 seconds later.
@unlink($shm . '/lighthunt-fpp-plugin-status.json');
lh_tick($S, time(), $io, 2);
check(is_file($shm . '/lighthunt-fpp-plugin-status.json'), 'status path: a deleted RAM file is written again on the next tick');
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 12326, 'displayName' => 'Elm Street', 'pairedAt' => gmdate('c', time() - 100)));
same(lighthuntfpppluginStatus()['result'], 'ok', 'status path: the page reads it from RAM');
lighthuntfpppluginUnpair();
check(!is_file($shm . '/lighthunt-fpp-plugin-status.json'), 'status path: unpair removes it from RAM');
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/no-shm');

// The page API shows the clone and remote messages.
lh_write_json('config.json', array('key' => $KEY, 'displayId' => 12326, 'displayName' => 'Elm Street', 'pairedAt' => gmdate('c', time() - 100)));
lh_write_json('status.json', array('result' => 'cloned', 'reason' => 'cloned', 'updatedAt' => time()), 0644);
$s = lighthuntfpppluginStatus();
same($s['result'], 'cloned', 'api: cloned result passes through');
check(strpos((string) $s['reason'], 'copy of another player\'s SD card') !== false, 'api: cloned reason is a sentence');
lh_write_json('status.json', array('result' => 'remote', 'reason' => 'remote', 'updatedAt' => time()), 0644);
check(strpos((string) lighthuntfpppluginStatus()['reason'], 'multisync remote') !== false, 'api: remote reason is a sentence');
unpair();
@unlink(lh_file('status.json'));

// Pairing: a pairing that could not be saved is not "paired". Light Hunt hands the key out once, so it waits in pending.json.
$pairedReply = function ($path, $body, $key = null) use ($KEY) {
    return array('code' => 200, 'json' => array('status' => 'paired', 'key' => $KEY, 'display' => array('id' => 12326, 'name' => 'Elm Street')), 'retryAfter' => null, 'serverTime' => null);
};
$noFpp = function () { return null; };
$fppWithId = function () { return fixture('playing-sequence-and-media'); };
unpair();
lh_write_json('pending.json', array('code' => '123456', 'deviceSecret' => 's', 'expiresAt' => gmdate('c', time() + 300), 'deadline' => time() + 300, 'lastCheck' => 0));
@mkdir(lh_file('config.json')); // a folder where the file goes: the rename cannot succeed, like a full or read-only card
$r = lighthuntfpppluginPairCheckWith($pairedReply, $fppWithId);
same($r['status'], 'pending', 'pair: an unsaved pairing is still pending');
same($r['warning'], lh_cant_save_message(), 'pair: and says the player can\'t save');
check(is_file(lh_file('pending.json')), 'pair: pending.json is kept');
check(!is_file(lh_file('config.json')), 'pair: no config was written');
check(count(glob(lh_data_dir() . '/*.tmp')) === 0, 'pair: a failed write leaves no temp file behind');
$never = function () { throw new \RuntimeException('must not ask Light Hunt again'); };
rmdir(lh_file('config.json')); // the card recovers
$r = lighthuntfpppluginPairCheckWith($never, $fppWithId);
same($r, array('status' => 'paired'), 'pair: the next try saves the key it already holds');
same(lh_config()['key'], $KEY, 'pair: the saved key is right');
same(lh_config()['uuid'], 'M1-00000000', 'pair: the hardware id is pinned at pairing');
check(!is_file(lh_file('pending.json')), 'pair: pending.json is removed once saved');
unpair();
lh_write_json('pending.json', array('code' => '123456', 'deviceSecret' => 's', 'expiresAt' => gmdate('c', time() + 300), 'deadline' => time() + 300, 'lastCheck' => 0));
same(lighthuntfpppluginPairCheckWith($pairedReply, $noFpp), array('status' => 'paired'), 'pair: a normal pairing still works');
check(!isset(lh_config()['uuid']), 'pair: no hardware id from FPP means none pinned (the poller adopts one later)');
unpair();

/* ---------- Lifecycle: nothing creates the data folder, nothing restarts the poller ---------- */

$bare = sys_get_temp_dir() . '/lh-bare-' . uniqid(getmypid() . '-');
@mkdir($bare . '/logs', 0775, true);
putenv('FPP_MEDIA_DIR=' . $bare);
lh_data_dir();
lh_write_json('status.json', array('a' => 1));
lh_start_poller();
check(!is_dir($bare . '/plugindata'), 'lib helpers never create the data folder');
check(lh_orphaned(__FILE__), 'a missing data folder means orphaned');
@mkdir($bare . '/plugindata/lighthunt-fpp-plugin', 0775, true);
check(!lh_orphaned(__FILE__) && lh_orphaned(__FILE__ . '.gone'), 'present file and folder is not orphaned; a missing daemon file is');
rmdir($bare . '/plugindata/lighthunt-fpp-plugin');
rmdir($bare . '/plugindata');

// The real daemon, pointed at a media folder with no data folder, exits at once and creates nothing.
$out = array();
exec('FPP_MEDIA_DIR=' . escapeshellarg($bare) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../lighthunt-daemon.php') . ' 2>&1', $out, $rc);
same($rc, 0, 'daemon exits 0 when the data folder is gone');
check(!is_dir($bare . '/plugindata'), 'daemon does not mkdir the data folder');
putenv('FPP_MEDIA_DIR=' . $tmp);

// The page must not restart a poller while fppd is stopped or stopping (marker from preStop.sh).
pair($KEY);
touch(lh_file('stopped'));
lh_start_poller();
check(!lh_daemon_running(), 'the page does not start the poller while stopped');
unlink(lh_file('stopped'));
// fppd not answering (nothing on 127.0.0.1:1) also means no restart.
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
lh_start_poller();
check(!lh_daemon_running(), 'the page does not start the poller when fppd is not answering');
unpair();

/* ---------- Show doctor ---------- */

function dfix($name)
{
    return json_decode(file_get_contents(__DIR__ . '/fixtures/doctor/' . $name . '.json'), true);
}

// Controllers: grouped by address, named without their IP, multicast and inactive ones left out.
$ctl = LightHunt\lh_doc_controllers(dfix('co-universes'));
same(array_column($ctl, 'label'), array('Garage F16', 'Universe 3', 'Mega tree'), 'controllers named by description, IP stripped, else by universe');
same(array_column($ctl, 'ip'), array('192.168.1.50', '192.168.1.51', '192.168.1.52'), 'one controller per address; multicast and inactive skipped');
same(LightHunt\lh_doc_strip_ip('Roof 10.0.0.9:4048 (F48)'), 'Roof (F48)', 'an IP and port are stripped from a label');
same(LightHunt\lh_doc_controllers(null), array(), 'no universes file, no controllers');

// Output channels: the highest channel any enabled output sends.
same(LightHunt\lh_doc_output_channels(array(dfix('co-universes'))), 3072, 'universes output ends at channel 3072');
same(LightHunt\lh_doc_output_channels(array(dfix('co-universes'), dfix('co-pixelStrings'))), 4000, 'pixel strings start at 0, so 4000 channels end at 4000');
same(LightHunt\lh_doc_output_channels(array(array('channelOutputs' => array(array('enabled' => 0, 'startChannel' => 1, 'channelCount' => 99999))))), 0, 'a disabled output sends nothing');

// FSEQ header channel count.
same(LightHunt\lh_doc_fseq_channels('PSEQ' . "\x20\x00\x00\x02\x00\x00" . pack('V', 6000) . str_repeat("\0", 18)), 6000, 'fseq channel count at byte 10');
same(LightHunt\lh_doc_fseq_channels('NOPE' . str_repeat("\0", 28)), null, 'not an fseq');

// Playlist items, with a sub-playlist and a pause.
$pls = array('Christmas Show' => dfix('playlist-christmas'), 'Halloween Extras' => dfix('playlist-extras'), 'Empty' => dfix('playlist-empty'));
$miss = array();
$items = LightHunt\lh_doc_playlist_items('Christmas Show', $pls, $miss);
same(count($items), 5, 'lead-in media, two songs, sub-playlist video, one sequence; the pause is not a song');
same($miss, array(), 'no missing playlists');
$miss = array();
LightHunt\lh_doc_playlist_items('Gone', $pls, $miss);
same(array_keys($miss), array('Gone'), 'a missing playlist file is noted');
$loop = array('A' => array('mainPlaylist' => array(array('type' => 'playlist', 'name' => 'A'))));
$miss = array();
same(LightHunt\lh_doc_playlist_items('A', $loop, $miss), array(), 'a playlist that includes itself ends');
same(LightHunt\lh_doc_scheduled_playlists(dfix('schedule')), array('Christmas Show'), 'only enabled schedule entries count');

same(LightHunt\lh_doc_output_channels(array(array('channelOutputs' => array(array('enabled' => 1, 'channelCount' => -1, 'universes' => array(
    array('active' => 1, 'startChannel' => 1, 'channelCount' => 510, 'universeCount' => 4, 'type' => 1))))))), 2040, 'an E1.31 row covers channelCount x universeCount');
same(array_column(LightHunt\lh_doc_controllers(array('channelOutputs' => array(array('enabled' => 1, 'universes' => array(
    array('active' => 1, 'id' => 10, 'universeCount' => 3, 'type' => 1, 'address' => '10.0.0.8')))))), 'label'), array('Universes 10-12'), 'a row of 3 universes is named by its range');
same(LightHunt\lh_doc_fseq_channels('FSEQ' . str_repeat("\0", 6) . pack('V', 99) . str_repeat("\0", 18)), 99, 'FSEQ magic is read too');
$miss = array();
$inl = array('P' => array('mainPlaylist' => array(
    array('type' => 'sequence', 'enabled' => 0, 'sequenceName' => 'Off.fseq'),
    array('type' => 'playlist', 'playlist' => array('name' => 'Sub', 'mainPlaylist' => array(array('type' => 'media', 'mediaName' => 'In.mp3')))),
)));
same(array_column(LightHunt\lh_doc_playlist_items('P', $inl, $miss), 'media'), array('In.mp3'), 'disabled entries skipped, inline sub-playlists read');
same(LightHunt\lh_doc_tonight(array('schedule' => array('items' => array(
    array('startTime' => strtotime('today 18:00'), 'command' => 'Volume Set', 'args' => array('70'))))), strtotime('today 15:00')), array(), 'a scheduled command is not a show');

// Throttle bits.
same(LightHunt\lh_doc_throttled('throttled=0x50005'), array('undervoltageNow' => true, 'undervoltageSince' => true, 'throttledNow' => true), 'throttle bits');
same(LightHunt\lh_doc_throttled('throttled=0x0')['undervoltageNow'], false, 'no throttle');
same(LightHunt\lh_doc_throttled('')['undervoltageNow'], null, 'unknown when not a Pi');

// A whole run on a healthy show.
$tonightStart = strtotime('today 17:30');
$good = array(
    'controllers' => $ctl,
    'pings' => array('192.168.1.50' => true, '192.168.1.51' => true, '192.168.1.52' => true),
    'outputChannels' => 4000,
    'playlists' => $pls,
    'scheduledPlaylists' => array('Christmas Show'),
    'files' => array(
        'sequences' => array('carol of the bells.fseq' => true, 'wizards in winter.fseq' => true, 'halloween/monster mash.fseq' => true),
        'music' => array('welcome.mp3' => true, 'carol of the bells.mp3' => true, 'wizards in winter.mp3' => true),
        'videos' => array('thriller.mp4' => true),
    ),
    'fseqChannels' => array('Carol of the Bells.fseq' => 3000, 'Wizards in Winter.fseq' => 4000, 'Halloween/Monster Mash.fseq' => 1200),
    'tonight' => array(array('playlist' => 'Christmas Show', 'start' => $tonightStart)),
    'health' => array('undervoltageNow' => false, 'undervoltageSince' => false, 'throttledNow' => false, 'diskPct' => 40.0, 'tempC' => 55.0, 'clockSynced' => true),
);
$res = LightHunt\lh_doctor_run($good);
same(array_column($res, 'id'), LightHunt\LH_DOCTOR_IDS, 'five results in a fixed order');
same(array_unique(array_column($res, 'status')), array('ok'), 'a healthy show is all ok');
same(LightHunt\lh_doctor_verdict($res)['text'], 'Ready for tonight.', 'healthy verdict');

// Everything wrong at once.
$bad = $good;
$bad['pings']['192.168.1.51'] = false;
$bad['outputChannels'] = 3072;
unset($bad['files']['sequences']['wizards in winter.fseq'], $bad['files']['videos']['thriller.mp4']);
$bad['playlists']['Christmas Show']['mainPlaylist'][] = array('type' => 'playlist', 'name' => 'Deleted');
$bad['health'] = array('undervoltageNow' => true, 'undervoltageSince' => true, 'throttledNow' => false, 'diskPct' => 93.2, 'tempC' => 82.0, 'clockSynced' => false);
$res = array();
foreach (LightHunt\lh_doctor_run($bad) as $r) {
    $res[$r['id']] = $r;
}
same($res['controller_unreachable']['status'], 'fail', 'an unreachable controller fails');
same($res['controller_unreachable']['models'], array('Universe 3'), 'it is named, not addressed');
check(strpos(json_encode(LightHunt\lh_doctor_run($bad)), '192.168.') === false, 'no result carries an IP address');
same($res['sequence_exceeds_outputs']['status'], 'warn', 'a sequence bigger than the outputs warns');
same($res['sequence_exceeds_outputs']['models'], array('Wizards in Winter.fseq'), 'the sequence over 3072 channels is named');
same($res['missing_file']['status'], 'fail', 'missing files fail');
same($res['missing_file']['models'], array('Deleted (playlist)', 'Wizards in Winter.fseq', 'Thriller.mp4'), 'missing playlist, sequence and video named');
same($res['pi_health']['status'], 'fail', 'under-voltage now fails');
same($res['pi_health']['models'], array('under-voltage', 'disk', 'clock', 'temperature'), 'health problems listed');
check(stripos($res['pi_health']['detail'], 'supply') === false && stripos($res['pi_health']['detail'], 'cable') === false, 'no power advice in health detail');
same(LightHunt\lh_doctor_verdict(LightHunt\lh_doctor_run($bad))['status'], 'fail', 'any fail makes the verdict not ready');

// Tonight.
$t = $good;
$t['tonight'] = array();
same(LightHunt\lh_doctor_run($t)[3]['status'], 'warn', 'nothing scheduled tonight warns');
$t['tonight'] = null;
same(LightHunt\lh_doctor_run($t)[3]['status'], 'warn', 'an unreadable schedule warns');
$t['tonight'] = array(array('playlist' => 'Empty', 'start' => $tonightStart));
same(LightHunt\lh_doctor_run($t)[3]['status'], 'fail', 'a scheduled playlist with no songs fails');
$t = $good;
$t['controllers'] = array();
$t['outputChannels'] = 0;
same(LightHunt\lh_doctor_run($t)[0]['status'], 'ok', 'no controllers to ping is ok');
same(LightHunt\lh_doctor_run($t)[1]['status'], 'warn', 'no outputs at all warns');

// The report body: ids, statuses, counts, names. No details, no IPs.
$body = LightHunt\lh_doctor_report_body(LightHunt\lh_doctor_run($bad), 1700000000);
same($body['checkedAt'], '2023-11-14T22:13:20+00:00', 'checkedAt is ISO');
same(array_keys($body['results'][0]), array('id', 'status', 'count', 'models'), 'a report row has id, status, count, models');
check(!isset($body['results'][0]['detail']), 'details stay on the player');
$leak = LightHunt\lh_doctor_report_body(array(array('id' => 'controller_unreachable', 'status' => 'fail', 'count' => 1, 'detail' => '', 'models' => array('Roof 10.1.2.3'))), 0);
same($leak['results'][0]['models'], array('Roof'), 'an IP that slipped into a name is stripped before sending');

// Tonight from fppd's schedule answer.
$now = strtotime('today 15:00');
$sched = array('schedule' => array('items' => array(
    array('startTime' => strtotime('today 21:00'), 'endTime' => strtotime('today 23:00'), 'args' => array('Late Show')),
    array('startTime' => strtotime('today 17:30'), 'endTime' => strtotime('today 21:00'), 'args' => array('Christmas Show')),
    array('startTime' => strtotime('tomorrow 17:30'), 'endTime' => strtotime('tomorrow 21:00'), 'args' => array('Christmas Show')),
)));
same(array_column(LightHunt\lh_doc_tonight($sched, $now), 'playlist'), array('Christmas Show', 'Late Show'), 'tonight is sorted and stops at noon tomorrow');
same(LightHunt\lh_doc_tonight(array('nope' => 1), $now), null, 'an unusable schedule answer is null');

// Sending: off, unpaired, sent, 404 logged once.
$sent = array();
$okPost = function ($path, $json, $key) use (&$sent) {
    $sent[] = array($path, json_decode($json, true), $key);
    return array('code' => 200, 'body' => '{}');
};
$doc = array('checkedAt' => 1700000000, 'results' => LightHunt\lh_doctor_run($bad));
unpair();
same(LightHunt\lh_doctor_send($doc, $okPost), 'unpaired', 'nothing is sent while unpaired');
pair($KEY);
same(LightHunt\lh_doctor_report_enabled(), true, 'the report is on by default');
same(LightHunt\lh_doctor_send($doc, $okPost), 'sent', 'a paired player sends');
same($sent[0][0], '/api/relay/doctor', 'to the doctor endpoint');
same($sent[0][2], $KEY, 'with the pairing key');
check(strpos(json_encode($sent[0][1]), '192.168.') === false, 'the sent body has no IP');
same(lighthuntfpppluginDoctorSettingSet(array('report' => 'yes'))['ok'], false, 'the setting must be a boolean');
same(lighthuntfpppluginDoctorSettingSet(array('report' => false))['ok'], true, 'the report can be turned off');
same(LightHunt\lh_doctor_send($doc, $okPost), 'off', 'nothing is sent when turned off');
lighthuntfpppluginDoctorSettingSet(array('report' => true));
$missing = function () {
    return array('code' => 404, 'body' => '');
};
same(LightHunt\lh_doctor_send($doc, $missing), 'missing', 'a 404 means the endpoint is not there yet');
LightHunt\lh_doctor_send($doc, $missing);
same(substr_count((string) @file_get_contents(lh_log_file()), 'does not take Show doctor reports'), 1, 'the 404 is logged once');
LightHunt\lh_doctor_send($doc, $okPost);
check(!is_file(lh_file('doctor-404')), 'a later send clears the 404 marker');

// Run again from the page: checks, saves, sends.
$fakeGather = function ($t) use ($good) {
    return $good;
};
$sent = array();
$r = lighthuntfpppluginDoctorRunWith($fakeGather, $okPost);
same($r['sent'], 'sent', 'Run again sends the summary');
same($r['last']['verdict']['text'], 'Ready for tonight.', 'Run again returns the verdict');
same(lh_read_json('doctor-results.json')['verdict']['status'], 'ok', 'the results are saved for the page');

// The poller sends once, inside the 30 minutes before the first start.
$start = strtotime('today 17:30');
$sent = array();
$checks0 = 0;
$io = array(
    'schedule' => function () use ($sched) {
        return $sched;
    },
    'check' => function ($t) use (&$checks0, $good) {
        $checks0++;
        return array('checkedAt' => $t, 'results' => LightHunt\lh_doctor_run($good), 'verdict' => array());
    },
    'post' => $okPost,
);
$D = LightHunt\lh_doctor_new_state();
LightHunt\lh_doctor_tick($D, $start - 3600, 0, $io);
same(count($sent), 0, 'nothing an hour before');
LightHunt\lh_doctor_tick($D, $start - 1700, 1, $io);
same(count($sent), 1, 'one report 28 minutes before');
LightHunt\lh_doctor_tick($D, $start - 1600, 2, $io);
LightHunt\lh_doctor_tick($D, $start - 100, 400, $io);
same(count($sent), 1, 'only one report per start');
same($checks0, 1, 'the checks run once');
$D = LightHunt\lh_doctor_new_state();
LightHunt\lh_doctor_tick($D, $start + 60, 0, $io);
same(count($sent), 1, 'no report after the show started');
unpair();
$D = LightHunt\lh_doctor_new_state();
LightHunt\lh_doctor_tick($D, $start - 1700, 0, $io);
same(count($sent), 1, 'no report while unpaired');

/* ---------- Show doctor channel layout config ---------- */

$dcfg = $tmp . '/design-config';
@mkdir($dcfg, 0777, true);
file_put_contents($dcfg . '/model-overlays.json', json_encode(array('models' => array(array('Name' => 'Arch', 'StartChannel' => 1, 'ChannelCount' => 150)))));
copy(__DIR__ . '/fixtures/doctor/co-universes.json', $dcfg . '/co-universes.json');
$dc = LightHunt\lh_doctor_design_config($dcfg);
check($dc['overlays']['models'][0]['Name'] === 'Arch', 'design config reads model overlays');
check(is_array($dc['universes']['channelOutputs']), 'design config reads universes');
check(count($dc['others']) === 4 && $dc['others'][0] === null, 'design config lists four other output files, null when missing');
$dc = LightHunt\lh_doctor_design_config($dcfg . '/nope');
check($dc['overlays'] === null && $dc['universes'] === null, 'design config is all null with no config folder');
check(strpos(file_get_contents(__DIR__ . '/../status.php'), "readfile(__DIR__ . '/js/showdoctor.js')") !== false && is_file(__DIR__ . '/../js/showdoctor.js'), 'status page inlines the engine bundle');

/* ---------- Schedule sync ---------- */

same(LightHunt\lh_fpp_schedule_days(array('day' => 7)), array(true, true, true, true, true, true, true), 'day 7 maps to everyday');
same(LightHunt\lh_fpp_schedule_days(array('day' => 8)), array(false, true, true, true, true, true, false), 'day 8 maps to Mon-Fri');
same(LightHunt\lh_fpp_schedule_days(array('day' => 13)), array(false, false, false, false, false, true, true), 'day 13 maps to Fri-Sat');
same(LightHunt\lh_fpp_schedule_days(array('day' => 14)), null, 'odd days skipped cleanly');
same(LightHunt\lh_fpp_schedule_days(array('dayMask' => 65)), array(true, false, false, false, false, false, true), 'dayMask bitmask Sun+Sat');
same(LightHunt\lh_fpp_schedule_days(array('day' => 128 + 32 + 64)), array(false, false, false, false, false, true, true), 'day >= 128 bitmask Fri+Sat');

same(LightHunt\lh_fpp_schedule_time('SunSet', -15), array('type' => 2, 'offset' => '-00:15:00', 'clock' => '00:00:00'), 'SunSet with negative offset');
same(LightHunt\lh_fpp_schedule_time('22:00:00', 0), array('type' => 0, 'offset' => '00:00:00', 'clock' => '22:00:00'), 'clock time');
same(LightHunt\lh_fpp_schedule_time('CivilDusk', 10), array('type' => 4, 'offset' => '00:10:00', 'clock' => '00:00:00'), 'CivilDusk with positive offset');
same(LightHunt\lh_fpp_schedule_time('nope', 0), null, 'unknown time returns null');

$schedFixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/doctor/schedule.json'), true);
$schedPayload = LightHunt\lh_fpp_schedule_payload($schedFixture);
check(preg_match('/^[0-9a-f]{64}$/', $schedPayload['hash']) === 1, 'schedule payload hash is 64 hex chars');
same(count($schedPayload['shows']), 1, 'disabled schedule entry is ignored');
same($schedPayload['shows'][0]['name'], 'Christmas Show', 'enabled playlist name kept');
same($schedPayload['shows'][0]['entries'][0]['StartTimeType'], 2, 'SunSet maps to StartTimeType 2');
same($schedPayload['shows'][0]['entries'][0]['EndTime'], '22:00:00', 'EndTime preserved');
same($schedPayload['shows'][0]['entries'][0]['Sunday'], true, 'Everyday sets Sunday true');

// Schedule sync toggle + tick behavior
$unpairedSched = lighthuntfpppluginScheduleSyncSet(array('enabled' => true));
check($unpairedSched['ok'] === false, 'schedule sync refuses while unpaired');

pair($KEY);
$schedSent = array();
$schedIo = array(
    'schedule' => function () use ($schedFixture) {
        return $schedFixture;
    },
    'post' => function ($path, $body, $key) use (&$schedSent) {
        $schedSent[] = array('path' => $path, 'body' => $body, 'key' => $key);
        return array('code' => 200, 'json' => array('ok' => true));
    },
);
$SS = LightHunt\lh_schedule_new_state();
LightHunt\lh_schedule_tick($SS, 1700000000, 100, $schedIo);
same(count($schedSent), 0, 'schedule sync off by default sends nothing');

$enabledSched = lighthuntfpppluginScheduleSyncSet(array('enabled' => true));
check($enabledSched['ok'] === true && LightHunt\lh_schedule_sync_enabled() === true, 'schedule sync turns on when paired');
LightHunt\lh_schedule_tick($SS, 1700000010, 110, $schedIo);
same(count($schedSent), 1, 'schedule sync posts once when enabled');
same($schedSent[0]['path'], '/api/relay/schedule', 'posts to /api/relay/schedule');
LightHunt\lh_schedule_tick($SS, 1700000700, 800, $schedIo);
same(count($schedSent), 1, 'unchanged schedule does not resend after 10 minutes');
LightHunt\lh_schedule_tick($SS, 1700090000, 86600, $schedIo);
same(count($schedSent), 2, 'daily refresh resends after 24 hours');
lighthuntfpppluginUnpair();
check(LightHunt\lh_schedule_sync_enabled() === false, 'unpair removes schedule sync opt-in');

/* ---------- Only count my show (stats only) ---------- */

use const LightHunt\LH_HARDWARE_SECONDS;

pair($KEY);
@unlink(lh_file('stats.json'));
// An owner's earlier choices, made before the update. The switch file does not exist.
lh_write_json('voting.json', array('enabled' => true));
lh_write_json('schedule.json', array('enabled' => true));
lh_write_json('announcements.json', array('pair' => hash('sha256', $KEY), 'bindings' => array('thanks' => array('index' => 0, 'label' => 'Thanks')),
    'rules' => array('enabled' => true, 'thanks' => true)));
@unlink(lh_file('doctor-settings.json'));
$storedChoices = function () {
    return array_map(function ($f) { return @file_get_contents(lh_file($f)); }, array('voting.json', 'schedule.json', 'announcements.json', 'doctor-settings.json'));
};
$before = $storedChoices();
function gates()
{
    return array(lh_voting_enabled(), LightHunt\lh_schedule_sync_enabled(), LightHunt\lh_voice_enabled(), LightHunt\lh_voice_support_enabled(), LightHunt\lh_doctor_report_enabled());
}
check(!LightHunt\lh_stats_only(), 'stats: off until the owner turns it on');
same(gates(), array(true, true, true, true, true), 'stats: off leaves every earlier choice alone');

// Off: the report is exactly what 1.0.0 sent with these settings, and no hardware goes out.
$posts = array();
list($cur, $io) = harness('playing-sequence-and-media', $posts, $votingOn);
$plays = 0;
$io['playlist'] = function () use (&$plays, $showPl) { $plays++; return $showPl; };
$voteCalls = array();
$io['vote'] = function ($path) use (&$voteCalls) {
    $voteCalls[] = $path;
    return array('code' => 200, 'json' => array('ok' => true, 'roundId' => 'r-stats'), 'retryAfter' => null);
};
$io['playlistRaw'] = function () use ($showPl) { return $showPl; };
$io['command'] = function () { check(false, 'stats: FPP is never told to play anything'); return true; };
$hw = array();
$hwIo = array(
    'gather' => function () { return array('pixels' => 100, 'outputs' => 2, 'controllers' => array(array('type' => 'DDP', 'count' => 1))); },
    'post' => function ($path, $body, $key) use (&$hw) { $hw[] = array($path, $body, $key); return array('code' => 200, 'json' => array('ok' => true), 'retryAfter' => null); },
);
$S = lh_new_state();
$H = LightHunt\lh_hardware_new_state();
lh_tick($S, 50000, $io);
LightHunt\lh_hardware_tick($H, $S, 50000, $hwIo);
same(array_keys($posts[0]['body']), array('source', 'state', 'name', 'mediaFilename', 'mediaTitle', 'mediaArtist', 'remaining', 'duration', 'showName', 'relayVersion', 'fppVersion', 'audienceVersion', 'supportVersion'),
    'stats off: the report has the same fields as before, no statsOnly');
same($posts[0]['body']['supportVersion'], 1, 'stats off: tip notices as before');
check(in_array('/api/relay/vote/round', $voteCalls, true), 'stats off: voting runs as before');
same(count($hw), 0, 'stats off: no hardware counts');

// On: sent at once, marked, with no up next, no voting, no tips, then the counts once a day.
check(lighthuntfpppluginStatsOnlySet(array('enabled' => true))['ok'] === true, 'stats: switched on');
check(lighthuntfpppluginStatsOnlySet(array('enabled' => 'yes'))['ok'] === false, 'stats: only true or false');
same(gates(), array(false, false, false, false, false), 'stats: voting, schedule, announcements, tips and doctor summary are off');
same($storedChoices(), $before, 'stats: the earlier choices stay on the card');
// What came to the plugin later is off too: song names, phone audio and its tab. Light Hunt had said yes to it.
foreach (array('audio-site.json', 'audio-open.json') as $f) { lh_write_json($f, array('at' => 1)); }
$later = function () { return array(LightHunt\lh_voting_list(), LightHunt\lh_audio_wants('clock'), LightHunt\lh_audio_wants('songs'), LightHunt\lh_audio_tab()); };
same($later(), array(false, false, false, false), 'stats: no song names, no phone audio');
lighthuntfpppluginStatsOnlySet(array('enabled' => false));
same($later(), array(true, true, true, true), 'stats: and all of it is back when switched off');
lighthuntfpppluginStatsOnlySet(array('enabled' => true));
foreach (array('audio-site.json', 'audio-open.json') as $f) { @unlink(lh_file($f)); }
$voteCalls = array();
$plays = 0;
// A winner's intro is waiting behind the song on screen: it must not be queued now.
$S['vote']['chain'] = array('roundId' => 'r-x', 'song' => 'Feliz Navidad.fseq', 'intro' => 'Carol of the Bells.fseq', 'at' => 50000, 'playing' => true);
lh_tick($S, 50002, $io);
check($S['vote']['chain'] === null && $S['vote']['queued'] === null, 'stats: a waiting intro is dropped');
same(count($posts), 2, 'stats: switching on reports at once');
// This Light Hunt doesn't know the switch, so it would show whatever it is sent.
same(array_diff_key(end($posts)['body'], array('relayVersion' => 1)), array('source' => 'fpp', 'state' => 'off', 'statsOnly' => true), 'stats: no song until Light Hunt answers that it knows the switch');
lh_tick($S, 50002 + 3599, $io);
same(count($posts), 2, 'stats: and nothing more for an hour, or the page would read as off');
same(lh_read_json('status.json')['reason'], 'stats_unknown', 'stats: the page says why');
$knows = $votingOn;
$knows['json']['statsOnly'] = true;
$cur->reply = $knows;
lh_tick($S, 53602, $io);
same(end($posts)['body']['state'], 'off', 'stats: the answer comes first');
lh_tick($S, 53607, $io);
$body = end($posts)['body'];
same(array($body['state'], $body['mediaTitle']), array('playing', 'Tagged'), 'stats: then the song, on the next poll');
same(lh_read_json('status.json')['reason'], null, 'stats: and the page has nothing to explain');
$cur->reply = $knows;
$cur->reply['json']['counted'] = false;
lh_tick($S, 53630, $io);
same(array(end($posts)['body']['state'], lh_read_json('status.json')['reason']), array('playing', 'stats_not_counted'), 'stats: a show Light Hunt is not counting is told so');
$cur->reply = $knows;
lh_tick($S, 53655, $io);
same(lh_read_json('status.json')['reason'], null, 'stats: and no longer once it is');
same($body['statsOnly'], true, 'stats: the report says statsOnly');
check(!isset($body['upNext']) && !isset($body['audienceVersion']), 'stats: no up next, no ballot question');
same($body['supportVersion'], 0, 'stats: no tip notices');
same($voteCalls, array(), 'stats: no voting call, even with a round open a moment ago and Light Hunt saying voting is on');
same($plays, 0, 'stats: the playlist is not read');
same(lh_read_json('status.json')['voting'], 'off', 'stats: page says voting off');
// Rolled back while running: one report is answered by the old site, and then no song goes.
$cur->reply = $votingOn;
$sent = count($posts);
lh_tick($S, 53700, $io);
lh_tick($S, 53800, $io);
same(count($posts), $sent + 1, 'stats: a site that stops knowing gets no more songs');
$cur->reply = $knows;
lh_tick($S, 57300, $io);
lh_tick($S, 57305, $io);
same(end($posts)['body']['state'], 'playing', 'stats: and gets them again once it knows');

// A title that comes late would be a second name for the same song. It waits for the next start.
$slow = lh_new_state();
$cur->tags = null;
lh_tick($slow, 60000, $io);
lh_tick($slow, 60005, $io);
same(end($posts)['body']['mediaTitle'] ?? null, null, 'stats: no title while Falcon Player is slow');
$cur->tags = array('title' => 'Tagged', 'artist' => 'Artist');
lh_tick($slow, 60200, $io);
same(end($posts)['body']['mediaTitle'] ?? null, null, 'stats: the song keeps the name it started with');
$cur->reply = $votingOn;
LightHunt\lh_hardware_tick($H, $S, 50002, $hwIo);
LightHunt\lh_hardware_tick($H, $S, 50002 + LH_HARDWARE_SECONDS - 1, $hwIo);
same(count($hw), 1, 'stats: hardware once, not again inside a day');
same(array($hw[0][0], array_keys($hw[0][1]), $hw[0][2]), array('/api/relay/hardware', array('pixels', 'outputs', 'controllers'), $KEY), 'stats: path, body and key of the counts');
LightHunt\lh_hardware_tick($H, $S, 50002 + LH_HARDWARE_SECONDS, $hwIo);
same(count($hw), 2, 'stats: and again a day later');
$H2 = LightHunt\lh_hardware_new_state();
LightHunt\lh_hardware_tick($H2, array('lastOk' => true, 'notice' => 'remote', 'key' => $KEY, 'rejected' => null), 1, $hwIo);
LightHunt\lh_hardware_tick($H2, array('lastOk' => false, 'notice' => null, 'key' => $KEY, 'rejected' => null), 1, $hwIo);
LightHunt\lh_hardware_tick($H2, array('lastOk' => true, 'notice' => null, 'key' => $KEY, 'rejected' => $KEY), 1, $hwIo);
LightHunt\lh_hardware_tick($H2, $S, 1, array('gather' => function () { return null; }, 'post' => $hwIo['post']));
same(count($hw), 2, 'stats: nothing from a remote, while offline, when refused, or when the files cannot be read');
same(lighthuntfpppluginStatus()['statsOnly'], true, 'stats: the page is told');
same(lh_voice_play_refused(), 'Announcements are paused while this player only counts your show.', 'stats: manual announcements refused');
check(isset(LightHunt\lh_sign_change(array('action' => 'enable', 'station' => '99.7', 'layout' => 'text', 'model' => '', 'width' => 128, 'height' => 32))['error']), 'stats: the sign cannot be enabled');

// Off again: the earlier choices are back and the report is the old one.
lighthuntfpppluginStatsOnlySet(array('enabled' => false));
same(gates(), array(true, true, true, true, true), 'stats off again: every earlier choice is back');
lh_tick($S, 60300, $io);
check(!isset(end($posts)['body']['statsOnly']), 'stats off again: no statsOnly');
check(in_array('/api/relay/vote/round', $voteCalls, true), 'stats off again: voting opens a round');
// A player that waits for its owner's first choice (updated from before 1.2.0) keeps waiting while the show is only counted.
lh_write_json('voting.json', array('v' => 2, 'legacy' => true));
$cur->reply = $knows;
$cur->reply['json']['voting'] = false;
lighthuntfpppluginStatsOnlySet(array('enabled' => true));
lh_tick($S, 60400, $io);
lh_tick($S, 60405, $io);
same(lh_read_json('voting.json')['legacy'] ?? null, true, 'stats: an answer about voting does not end the wait');
$cur->reply = $votingOn;
lighthuntfpppluginStatsOnlySet(array('enabled' => true));
lighthuntfpppluginUnpair();
check(LightHunt\lh_stats_only(), 'stats: unpair keeps it, so a new pairing shows nothing either');
@unlink(lh_file('stats.json'));

// The counts themselves: totals and fixed types only, never an address or a name.
function lh_voice_play_refused()
{
    $r = LightHunt\lh_aa_change(array('action' => 'thanks'), true, function () { return array('code' => 0); });
    return isset($r['error']) ? $r['error'] : null;
}
$hdir = $tmp . '/hardware-config';
@mkdir($hdir, 0777, true);
same(LightHunt\lh_stats_hardware($hdir), null, 'hardware: no output files sends nothing');
copy(__DIR__ . '/fixtures/doctor/co-universes.json', $hdir . '/co-universes.json');
file_put_contents($hdir . '/co-pixelStrings.json', json_encode(array('channelOutputs' => array(array('type' => 'RPIWS281X', 'subType' => 'Secret cape', 'enabled' => 1, 'outputs' => array(
    array('portNumber' => 0, 'virtualStrings' => array(array('description' => 'Mega tree', 'pixelCount' => 100), array('pixelCount' => 50))),
    array('portNumber' => 1, 'virtualStrings' => array(array('pixelCount' => 0)), 'virtualStringsB' => array(array('pixelCount' => 25))),
    array('portNumber' => 2, 'virtualStrings' => array(array('pixelCount' => 0))),
))))));
file_put_contents($hdir . '/co-other.json', json_encode(array('channelOutputs' => array(
    array('type' => 'LEDPanelMatrix', 'enabled' => 1, 'channelCount' => 6144),
    array('type' => 'DMX-Pro', 'enabled' => 1, 'device' => 'ttyUSB0'),
    array('type' => 'VirtualMatrix', 'enabled' => 1, 'channelCount' => 999999),
    array('type' => 'GenericSerial', 'enabled' => 0),
))));
$h = LightHunt\lh_stats_hardware($hdir);
// Active universe rows: 512 + 2x256 + 512 + 3x1024 (DDP ignores universeCount: 1024) + 512 multicast.
same($h['pixels'], intdiv(512 + 512 + 512 + 1024 + 512, 3) + 175 + 2048, 'hardware: pixels from strings, network and panel channels');
same($h['outputs'], 5 + 2 + 1 + 1, 'hardware: universe rows, pixel ports in use, panel and serial');
same($h['controllers'], array(
    array('type' => 'DDP', 'count' => 1), array('type' => 'E1.31', 'count' => 3), array('type' => 'LED panels', 'count' => 1),
    array('type' => 'Pixel strings', 'count' => 1), array('type' => 'Serial', 'count' => 1),
), 'hardware: one controller per address and protocol, multicast as one');
check(preg_match('/192\.168|239\.|Garage|Mega|yard|Secret|ttyUSB/i', json_encode($h)) === 0, 'hardware: no address, description or device name');
file_put_contents($hdir . '/channeloutputs.json', '{not json');
same(LightHunt\lh_stats_hardware($hdir), null, 'hardware: one unreadable file sends nothing, not a smaller total');

/* ---------- Log never holds a key ---------- */

$log = @file_get_contents(lh_log_file());
check($log !== false && strpos($log, 'lhr_') === false, 'the log never contains a key');
check($log !== false && strpos($log, 'no longer accepts') !== false, 'the 401 is logged once');
same(substr_count((string) $log, 'no longer accepts'), 1, '401 logged once only');

// Every temporary file beside the status file is deleted at uninstall, whichever feature brought it.
preg_match("/function lh_file\\(.*?array\\((.*?)\\)/s", (string) file_get_contents(__DIR__ . '/../lib/lighthunt.php'), $beside);
preg_match_all("/'([a-z-]+\\.json)'/", $beside[1], $beside);
same(count($beside[1]) >= 6, true, 'uninstall: the list of temporary files was found');
$uninstallSrc = (string) file_get_contents(__DIR__ . '/../scripts/fpp_uninstall.sh');
foreach ($beside[1] as $name) same(substr_count($uninstallSrc, "-status.json.$name\""), 1, "uninstall deletes $name");
same(substr_count($uninstallSrc, '"/dev/shm/lighthunt-prepare-next.json"'), 1, 'uninstall deletes /dev/shm/lighthunt-prepare-next.json');

require __DIR__ . '/fppws.php';

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);

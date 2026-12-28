<?php
/**
 * Vote-only playlists (optional): offer unscheduled playlist songs on Light Hunt ballots using
 * source: 'override' + overridesComplete, queue winners from the vote-only playlist (including
 * intro chaining and shout-outs), keep skip-repeats safe, and scan its MP3s for Phone Audio.
 *
 * Run with: php tests/vote-only.php
 */

$tmp = sys_get_temp_dir() . '/lh-vote-only-' . getmypid();
@mkdir($tmp . '/logs', 0775, true);
@mkdir($tmp . '/plugindata/lighthunt-fpp-plugin', 0775, true);
@mkdir($tmp . '/music', 0775, true);
@mkdir($tmp . '/sequences', 0775, true);
@mkdir($tmp . '/playlists', 0775, true);
putenv('FPP_MEDIA_DIR=' . $tmp);
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/no-shm');
require_once __DIR__ . '/../api.php';

use function LightHunt\{
    lh_audio_next,
    lh_audio_show,
    lh_audio_show_playlists,
    lh_file,
    lh_fpp_playlists,
    lh_new_state,
    lh_read_json,
    lh_skip_plan,
    lh_tick,
    lh_vote_catalog_items,
    lh_vote_next_read,
    lh_vote_only_playlist,
    lh_vote_only_playlist_clean,
    lh_vote_position,
    lh_write_json
};

register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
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
function check($cond, $what)
{
    same((bool) $cond, true, $what);
}
function json($v) { return $v; } // FPP helper

const KEY = 'lhr_vvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvv';
function fixture($name) { return json_decode(file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), true); }
function pl_row($type, $seq = null, $media = null, $enabled = 1)
{
    $e = array('type' => $type, 'enabled' => $enabled);
    if ($seq !== null) $e['sequenceName'] = $seq;
    if ($media !== null) $e['mediaName'] = $media;
    return $e;
}
function pair_player($voting = array('enabled' => true))
{
    foreach (array('voting.json', 'status.json', 'songs.json', 'songs-sound', 'round.json', 'handoff.json', 'shoutout.json', 'lighthunt-vote-next.json') as $f) {
        @unlink(lh_file($f));
    }
    lh_write_json('config.json', array('key' => KEY, 'displayId' => 32844, 'displayName' => 'Vest Family Light Show', 'pairedAt' => '2026-12-01T00:00:00Z', 'uuid' => 'M1-TEST'));
    if ($voting !== null) {
        lh_write_json('voting.json', $voting);
    }
}
function status_playing($playlist, $seq, $media, $played, $left, $index, $count, $repeat = 1)
{
    $st = fixture('playing-sequence-and-media');
    $st['uuid'] = 'M1-TEST';
    $st['current_playlist'] = array('playlist' => $playlist, 'index' => (string) $index, 'count' => (string) $count);
    $st['current_sequence'] = $seq === null ? '' : $seq;
    $st['current_song'] = $media === null ? '' : $media;
    $st['seconds_played'] = (string) $played;
    $st['seconds_remaining'] = (string) $left;
    $st['repeat_mode'] = $repeat;
    $st['random'] = 0;
    return $st;
}

/* ---------- 1. Setting sanitization, API endpoints & unpair ---------- */

same(lh_vote_only_playlist_clean(''), '', 'clean: empty string means none');
same(lh_vote_only_playlist_clean('   '), '', 'clean: whitespace trims to none');
same(lh_vote_only_playlist_clean('  Seasonal Requests  '), 'Seasonal Requests', 'clean: trims surrounding spaces');
same(lh_vote_only_playlist_clean('../etc/passwd'), null, 'clean: rejects path traversal');
same(lh_vote_only_playlist_clean('sub/list'), null, 'clean: rejects forward slash');
same(lh_vote_only_playlist_clean('sub\\list'), null, 'clean: rejects backslash');
same(lh_vote_only_playlist_clean('..'), null, 'clean: rejects dot-dot');
same(lh_vote_only_playlist_clean('.'), null, 'clean: rejects single dot');
same(lh_vote_only_playlist_clean("Bad\nName"), null, 'clean: rejects control chars');
same(lh_vote_only_playlist_clean(str_repeat('a', 201)), null, 'clean: rejects names over 200 chars');
same(lh_vote_only_playlist_clean(array('Bonus')), null, 'clean: rejects non-string');
same(lh_vote_only_playlist_clean('lighthunt-skip'), null, 'clean: rejects internal skip playlist');
same(lh_vote_only_playlist_clean('lighthunt-say-1234'), null, 'clean: rejects internal shout-out playlist');

// lh_fpp_playlists filters invalid/internal names, deduplicates and sorts naturally.
$fppLists = lh_fpp_playlists(function () {
    return array('code' => 200, 'json' => array('Main Show', 'bonus 10', 'Bonus 2', 'lighthunt-skip', 'lighthunt-say-abc', '../bad', 'Main Show', ''));
});
same($fppLists, array('Bonus 2', 'bonus 10', 'Main Show'), 'fpp playlists: sanitized, deduped, naturally sorted');
same(lh_fpp_playlists(function () { return array('code' => 500, 'json' => null); }), array(), 'fpp playlists: empty on HTTP error');

// API: unpaired cannot set voteOnlyPlaylist; paired can read/write/clear while preserving other voting keys.
@unlink(lh_file('config.json'));
@unlink(lh_file('voting.json'));
same(lh_vote_only_playlist(), '', 'default voteOnlyPlaylist is empty');
same(lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => 'Bonus'))['ok'], false, 'api: unpaired cannot set voteOnlyPlaylist');

pair_player(array('enabled' => true, 'skipRepeats' => true, 'v' => 2));
same(lighthuntfpppluginStatus()['voteOnlyPlaylist'], '', 'api status: default voteOnlyPlaylist is empty');
same(lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => '../nope'))['ok'], false, 'api: invalid playlist name rejected');
same(lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => 'Bonus Songs')), array('ok' => true, 'voteOnlyPlaylist' => 'Bonus Songs'), 'api: saves valid voteOnlyPlaylist');
same(lh_vote_only_playlist(), 'Bonus Songs', 'saved voteOnlyPlaylist read back');
same(lighthuntfpppluginStatus()['voteOnlyPlaylist'], 'Bonus Songs', 'api status: exposes saved voteOnlyPlaylist');
same(lh_read_json('voting.json')['skipRepeats'] ?? null, true, 'api: saving voteOnlyPlaylist keeps skipRepeats');
same(lh_read_json('voting.json')['enabled'] ?? null, true, 'api: saving voteOnlyPlaylist keeps enabled');

$plApi = lighthuntfpppluginPlaylistsData(function () { return array('Bonus Songs', 'Main Show'); });
same($plApi, array('ok' => true, 'playlists' => array('Bonus Songs', 'Main Show'), 'voteOnlyPlaylist' => 'Bonus Songs'), 'api playlists: returns list and current setting');

same(lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => '  ')), array('ok' => true, 'voteOnlyPlaylist' => ''), 'api: blank clears voteOnlyPlaylist');
same(lh_vote_only_playlist(), '', 'cleared voteOnlyPlaylist is empty');

// Unpair removes voting.json including voteOnlyPlaylist.
lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => 'Bonus Songs'));
lighthuntfpppluginUnpair();
same(lh_vote_only_playlist(), '', 'unpair clears voteOnlyPlaylist');

/* ---------- 2. Catalog extraction & merging (main + override + overridesComplete) ---------- */

$mainPl = array(
    'leadIn' => array(pl_row('sequence', 'LeadIn.fseq')),
    'mainPlaylist' => array(
        pl_row('both', 'Carol.fseq', 'Carol.mp3'),
        pl_row('pause'),
        pl_row('both', 'DisabledMain.fseq', 'DisabledMain.mp3', 0),
        pl_row('both', 'Shared.fseq', 'Shared.mp3'),
        pl_row('both', 'Wizards.fseq', 'Wizards.mp3'),
    ),
    'leadOut' => array(pl_row('sequence', 'LeadOut.fseq')),
);

$bonusPl = array(
    'leadIn' => array(pl_row('sequence', 'BonusLeadIn.fseq')),
    'mainPlaylist' => array(
        pl_row('pause'),
        pl_row('command'),
        pl_row('both', 'DisabledBonus.fseq', 'DisabledBonus.mp3', 0),
        pl_row('playlist'),
        pl_row('both', 'Shared.fseq', 'Shared.mp3'), // also in main: allowed once per source
        pl_row('both', 'Bonus One.fseq', 'Bonus One.mp3'),
        pl_row('both', 'Bonus One.fseq', 'Bonus One.mp3'), // duplicate within override: deduped
        pl_row('sequence', 'Intro Bonus Two.fseq'),
        pl_row('both', 'Bonus Two.fseq', 'Bonus Two.mp3'),
    ),
    'leadOut' => array(),
);

// Disabled rows are skipped in both catalog items and vote position.
same(lh_vote_catalog_items($bonusPl, 'override'), array(
    array('name' => 'Shared.fseq', 'media' => 'Shared.mp3', 'source' => 'override'),
    array('name' => 'Bonus One.fseq', 'media' => 'Bonus One.mp3', 'source' => 'override'),
    array('name' => 'Intro Bonus Two.fseq', 'media' => null, 'source' => 'override'),
    array('name' => 'Bonus Two.fseq', 'media' => 'Bonus Two.mp3', 'source' => 'override'),
), 'override items skip pause/command/disabled/sub-playlist and dedupe within override');
same(lh_vote_position($bonusPl, 'DisabledBonus.fseq'), null, 'position skips disabled entry');
same(lh_vote_position($bonusPl, 'Bonus One.fseq'), 7, 'position counts leadIn(1) + 5 prior rows + 1 = 7');
same(lh_vote_position($bonusPl, 'Bonus Two.fseq'), 10, 'position of Bonus Two is 10');

function make_world($playlists)
{
    $w = new stdClass();
    $w->playlists = $playlists;
    $w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 10, 200, 2, 7, 1);
    $w->votes = array();
    $w->commands = array();
    $w->claim = array('status' => 'no_votes');
    $w->roundN = 0;
    $w->S = lh_new_state();
    $w->t = 10000;
    $w->io = array(
        'status' => function () use ($w) { return $w->status; },
        'tags' => function () { return array('title' => 'T', 'artist' => 'A'); },
        'rand' => function () { return 0.5; },
        'playlist' => function ($name) use ($w) { return $w->playlists[$name] ?? null; },
        'playlistRaw' => function ($name) use ($w) { return $w->playlists[$name] ?? null; },
        'post' => function () { return array('code' => 200, 'retryAfter' => null, 'json' => array('ok' => true, 'viewers' => 2, 'voting' => true)); },
        'vote' => function ($path, $payload) use ($w) {
            $w->votes[] = array('path' => $path, 'body' => $payload);
            if ($path === '/api/relay/vote/round') {
                $w->roundN++;
                return array('code' => 200, 'retryAfter' => null, 'json' => array('ok' => true, 'roundId' => 'r-' . $w->roundN));
            }
            if ($path === '/api/relay/vote/claim') {
                return array('code' => 200, 'retryAfter' => null, 'json' => $w->claim);
            }
            return array('code' => 200, 'retryAfter' => null, 'json' => array('ok' => true, 'paused' => false));
        },
        'command' => function ($pl, $pos, $last = null) use ($w) {
            $w->commands[] = $last === null ? array($pl, $pos) : array($pl, $pos, $last);
            return true;
        },
    );
    return $w;
}
function catalogs($w)
{
    return array_values(array_filter($w->votes, function ($v) { return $v['path'] === '/api/relay/vote/catalog'; }));
}
function results($w)
{
    $out = array();
    foreach ($w->votes as $v) {
        if ($v['path'] === '/api/relay/vote/result') {
            $out[] = $v['body']['roundId'] . ':' . $v['body']['result'];
        }
    }
    return $out;
}

// 2a. Main + voteOnlyPlaylist configured -> main + override items with overridesComplete: true.
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainPl, 'Bonus' => $bonusPl));
lh_tick($w->S, $w->t, $w->io);
$cats = catalogs($w);
same(count($cats), 1, 'catalog: sent once with main + override');
same($cats[0]['body']['overridesComplete'], true, 'catalog: overridesComplete is true when override playlist read succeeded');
same($cats[0]['body']['items'], array(
    array('name' => 'Carol.fseq', 'media' => 'Carol.mp3', 'source' => 'main'),
    array('name' => 'Shared.fseq', 'media' => 'Shared.mp3', 'source' => 'main'),
    array('name' => 'Wizards.fseq', 'media' => 'Wizards.mp3', 'source' => 'main'),
    array('name' => 'Shared.fseq', 'media' => 'Shared.mp3', 'source' => 'override'),
    array('name' => 'Bonus One.fseq', 'media' => 'Bonus One.mp3', 'source' => 'override'),
    array('name' => 'Intro Bonus Two.fseq', 'media' => null, 'source' => 'override'),
    array('name' => 'Bonus Two.fseq', 'media' => 'Bonus Two.mp3', 'source' => 'override'),
), 'catalog: merges main and override sources cleanly, keeping Shared in both sources');
same(lh_read_json('songs.json'), array('Carol.fseq', 'Shared.fseq', 'Wizards.fseq', 'Bonus One.fseq', 'Intro Bonus Two.fseq', 'Bonus Two.fseq'), 'songs.json holds unique songs from main and override');

// 2b. Clearing voteOnlyPlaylist reposts immediately with overridesComplete: true and 0 overrides.
lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => ''));
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
$cats = catalogs($w);
same(count($cats), 2, 'catalog: clearing voteOnlyPlaylist triggers immediate repost');
same($cats[1]['body']['overridesComplete'], true, 'catalog: clearing sends overridesComplete: true');
same(count(array_filter($cats[1]['body']['items'], function ($i) { return ($i['source'] ?? '') === 'override'; })), 0, 'catalog: clearing sends 0 override items');

// 2c. Setting voteOnlyPlaylist equal to running show sends main only with overridesComplete: true.
lighthuntfpppluginVotingSet(array('voteOnlyPlaylist' => 'Main Show'));
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
same(count(catalogs($w)), 2, 'catalog: voteOnlyPlaylist equal to running playlist matches empty override state');

// 2d. Fetch failure on voteOnlyPlaylist sends overridesComplete: false so existing overrides are not wiped, and retries after 60s.
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'MissingBonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainPl)); // MissingBonus returns null
lh_tick($w->S, $w->t, $w->io);
$cats = catalogs($w);
same(count($cats), 1, 'catalog failure: main catalog still posted');
same($cats[0]['body']['overridesComplete'], false, 'catalog failure: overridesComplete is false so existing overrides are preserved');
same(count($cats[0]['body']['items']), 3, 'catalog failure: only main items posted');
same($w->S['vote']['catalogFor'], 'Main Show', 'catalog failure: main playlist still eligible for voting');
// After 60 seconds when playlist recovers, override is fetched and overridesComplete flips to true.
$w->playlists['MissingBonus'] = $bonusPl;
$w->t += 61;
lh_tick($w->S, $w->t, $w->io);
$cats = catalogs($w);
same(count($cats), 2, 'catalog recovery: retries override after 60s');
same($cats[1]['body']['overridesComplete'], true, 'catalog recovery: overridesComplete is true once fetch succeeds');
same(count($cats[1]['body']['items']), 7, 'catalog recovery: main + override items sent');

/* ---------- 3. Playing a vote-only winner (direct, row collision, Phone Audio next, follow-up round) ---------- */

// Set up Bonus playlist where Bonus One is at position 3 (matching showPos 2 + 1 = 3!) to prove it is NEVER skipped as "already next".
$bonusRowCollide = array(
    'leadIn' => array(),
    'mainPlaylist' => array(
        pl_row('pause'),
        pl_row('both', 'Other.fseq', 'Other.mp3'),
        pl_row('both', 'Bonus One.fseq', 'Bonus One.mp3'), // position 3 == Main Show's row 2 + 1!
        pl_row('sequence', 'Intro Bonus Two.fseq'),
        pl_row('both', 'Bonus Two.fseq', 'Bonus Two.mp3'),
    ),
    'leadOut' => array(),
);
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainPl, 'Bonus' => $bonusRowCollide));
$w->claim = array('status' => 'winner', 'lorName' => 'Bonus One.fseq', 'winnerTitle' => 'Bonus One');
// Song 1 in Main Show (row 2) opens ballot.
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
// Claim at 20s left.
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 190, 20, 2, 7, 1);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Bonus', 3)), 'play override: inserts Bonus at exact index 3 even though Main Show next row is also 3');
same(lh_vote_next_read()['nextMedia'] ?? null, 'Bonus One.mp3', 'play override: vote-next IPC carries vote-only audio filename');
same(lh_read_json('status.json')['nextMedia'] ?? null, 'Bonus One.mp3', 'play override: status.json nextMedia carries vote-only audio filename');
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
same(results($w), array('r-1:queued'), 'play override: queued reported (never missing)');
same(lh_read_json('status.json')['nextMedia'] ?? null, 'Bonus One.mp3', 'play override: status.json keeps vote-only nextMedia on subsequent ticks');

// Now the inserted vote-only song starts playing; FPP reports playlist 'Bonus', index 1, count 1.
$w->t += 15;
$w->status = status_playing('Bonus', 'Bonus One.fseq', 'Bonus One.mp3', 5, 195, 1, 1, 0);
$catsBefore = count(catalogs($w));
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
same(results($w), array('r-1:queued', 'r-1:played'), 'play override: played reported when vote-only song starts');
same(count(catalogs($w)), $catsBefore, 'play override: playing inserted Bonus song does NOT overwrite catalog with Bonus as main');
same($w->S['vote']['inWinner'], true, 'play override: inWinner stays true');
same($w->S['vote']['showPlaylist'], 'Main Show', 'play override: remembers Main Show as the underlying show playlist');
same($w->S['vote']['showPos'], 2, 'play override: remembers Main Show resume row 2');

// During the vote-only song, visitors pick Wizards.fseq from Main Show -> must insert from Main Show (row 6)!
$w->claim = array('status' => 'winner', 'lorName' => 'Wizards.fseq', 'winnerTitle' => 'Wizards');
$w->t += 170;
$w->status = status_playing('Bonus', 'Bonus One.fseq', 'Bonus One.mp3', 180, 20, 1, 1, 0);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Bonus', 3), array('Main Show', 6)), 'follow-up round during vote-only song: inserts Main Show winner from Main Show at row 6');

// Winner present in NEITHER Main Show nor Bonus -> missing.
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainPl, 'Bonus' => $bonusRowCollide));
$w->claim = array('status' => 'winner', 'lorName' => 'Nowhere.fseq');
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 190, 20, 2, 7, 1);
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(), 'missing song: nothing inserted');
same(results($w), array('r-1:missing'), 'missing song: reported missing');

/* ---------- 4. Intro chaining with vote-only songs ---------- */

// 4a. Intro in Bonus + winner in Bonus.
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainPl, 'Bonus' => $bonusRowCollide));
$w->claim = array('status' => 'winner', 'lorName' => 'Bonus Two.fseq', 'winnerTitle' => 'Bonus Two', 'intro' => array('lorName' => 'Intro Bonus Two.fseq'));
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 190, 20, 2, 7, 1);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Bonus', 4)), 'intro chain (bonus->bonus): inserts intro from Bonus at index 4');
// Tick while Main Show is still finishing -> must NOT cancel chain!
$w->t += 5;
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 195, 15, 2, 7, 1);
lh_tick($w->S, $w->t, $w->io);
check($w->S['vote']['chain'] !== null, 'intro chain (bonus->bonus): survives ticks while Main Show finishes');
same(results($w), array('r-1:queued'), 'intro chain (bonus->bonus): queued reported once');
// Intro starts from Bonus -> chains Bonus Two from Bonus at index 5!
$w->t += 15;
$w->status = status_playing('Bonus', 'Intro Bonus Two.fseq', null, 1, 8, 1, 1, 0);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Bonus', 4), array('Bonus', 5)), 'intro chain (bonus->bonus): queues Bonus Two from Bonus at index 5 once intro starts');
same(lh_read_json('status.json')['nextMedia'] ?? null, 'Bonus Two.mp3', 'intro chain (bonus->bonus): nextMedia points to Bonus Two.mp3 while intro plays');
// Winner starts -> played!
$w->t += 9;
$w->status = status_playing('Bonus', 'Bonus Two.fseq', 'Bonus Two.mp3', 2, 180, 1, 1, 0);
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
same(results($w), array('r-1:queued', 'r-1:played'), 'intro chain (bonus->bonus): played reported when Bonus Two starts');

// 4b. Intro in Main Show + winner in Bonus.
$mainWithIntro = $mainPl;
$mainWithIntro['mainPlaylist'][] = pl_row('sequence', 'Intro Main.fseq'); // position 7 (leadIn 1 + 6)
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainWithIntro, 'Bonus' => $bonusRowCollide));
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 10, 200, 2, 8, 1);
$w->claim = array('status' => 'winner', 'lorName' => 'Bonus One.fseq', 'intro' => array('lorName' => 'Intro Main.fseq'));
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 190, 20, 2, 8, 1);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Main Show', 7)), 'intro chain (main->bonus): inserts intro from Main Show at index 7');
$w->t += 20;
$w->status = status_playing('Main Show', 'Intro Main.fseq', null, 1, 6, 1, 1, 0);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Main Show', 7), array('Bonus', 3)), 'intro chain (main->bonus): chains winner from Bonus at index 3');
$w->t += 7;
$w->status = status_playing('Bonus', 'Bonus One.fseq', 'Bonus One.mp3', 1, 190, 1, 1, 0);
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
lh_tick($w->S, $w->t, $w->io);
same(results($w), array('r-1:queued', 'r-1:played'), 'intro chain (main->bonus): played reported when Bonus One starts');

// 4c. Missing intro + winner in Bonus -> falls back to playing Bonus One alone.
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $mainPl, 'Bonus' => $bonusRowCollide));
$w->claim = array('status' => 'winner', 'lorName' => 'Bonus One.fseq', 'intro' => array('lorName' => 'MissingIntro.fseq'));
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 190, 20, 2, 7, 1);
lh_tick($w->S, $w->t, $w->io);
same($w->commands, array(array('Bonus', 3)), 'missing intro: falls back to inserting vote-only song alone');

// 4d. Shout-out + vote-only winner whose row number (3) coincides with Main Show next row (2 + 1 = 3):
// shout-out playlist MUST still include the vote-only song behind the clip (never treated as already next!).
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
LightHunt\lh_fseq_write($tmp . '/sequences/Carol.fseq', 64, 50, 4, function () { return str_repeat("\0", 64); });
$shoutId = '11111111-2222-3333-4444-555555555555';
$shoutBytes = 'RIFF' . pack('V', 36) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', 0);
$w = make_world(array('Main Show' => $mainPl, 'Bonus' => $bonusRowCollide));
$w->io['clip'] = function () use ($shoutBytes) { return $shoutBytes; };
$w->io['vote'] = function ($path, $payload) use ($w, $shoutId, $shoutBytes) {
    $w->votes[] = array('path' => $path, 'body' => $payload);
    if ($path === '/api/relay/vote/round') {
        $w->roundN++;
        return array('code' => 200, 'retryAfter' => null, 'json' => array(
            'ok' => true, 'roundId' => 'r-' . $w->roundN,
            'shoutout' => array('id' => $shoutId, 'sha256' => hash('sha256', $shoutBytes)),
        ));
    }
    if ($path === '/api/relay/vote/claim') {
        return array('code' => 200, 'retryAfter' => null, 'json' => array(
            'status' => 'winner', 'lorName' => 'Bonus One.fseq', 'winnerTitle' => 'Bonus One',
            'shoutout' => array('id' => $shoutId, 'name' => 'Josh'),
        ));
    }
    return array('code' => 200, 'retryAfter' => null, 'json' => array('ok' => true, 'paused' => false));
};
lh_tick($w->S, $w->t, $w->io);
$w->t += 5;
$w->status = status_playing('Main Show', 'Carol.fseq', 'Carol.mp3', 190, 20, 2, 7, 1);
lh_tick($w->S, $w->t, $w->io);
same($w->S['vote']['chain']['songInserted'] ?? null, true, 'shout-out + override winner: songInserted is true even when row indices match');
$shoutPlDoc = json_decode((string) @file_get_contents($tmp . '/playlists/lighthunt-say-' . $shoutId . '.json'), true);
$shoutLastRow = is_array($shoutPlDoc['mainPlaylist'] ?? null) ? end($shoutPlDoc['mainPlaylist']) : null;
same($shoutLastRow['sequenceName'] ?? null, 'Bonus One.fseq', 'shout-out + override winner: vote-only song appended to shout-out playlist');
same(lh_read_json('status.json')['nextMedia'] ?? null, 'Bonus One.mp3', 'shout-out + override winner: Phone Audio nextMedia carries Bonus One.mp3');
same(lh_read_json('status.json')['nextClipFirst'] ?? null, true, 'shout-out + override winner: Phone Audio nextClipFirst is true');

// 4e. 500-item combined catalog cap: truncates override list and marks overridesComplete: false.
$bigMainRows = array();
for ($i = 1; $i <= 498; $i++) {
    $bigMainRows[] = pl_row('both', "Main$i.fseq", "Main$i.mp3");
}
$bigMainPl = array('leadIn' => array(), 'mainPlaylist' => $bigMainRows, 'leadOut' => array());
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));
$w = make_world(array('Main Show' => $bigMainPl, 'Bonus' => $bonusPl)); // 498 main + 4 override = 502 > 500
$w->status = status_playing('Main Show', 'Main1.fseq', 'Main1.mp3', 10, 200, 1, 498, 1);
lh_tick($w->S, $w->t, $w->io);
$cats = catalogs($w);
same(count($cats[0]['body']['items']), 500, 'catalog cap: total items capped at LH_VOTE_MAX_ITEMS (500)');
same($cats[0]['body']['overridesComplete'], false, 'catalog cap: overridesComplete is false when override items are truncated');

/* ---------- 5. Skip repeats never skips a vote-only song ---------- */

same(lh_skip_plan($mainPl, 2, true, array('Bonus One.fseq' => 10000), array(), 'Carol.fseq'), null,
    'skip plan: vote-only song in heard never triggers a skip in main playlist');

/* ---------- 6. Phone Audio synergy: lh_audio_show & lh_audio_next ---------- */

file_put_contents($tmp . '/music/Carol.mp3', str_repeat('a', 1024));
file_put_contents($tmp . '/music/Bonus One.mp3', str_repeat('b', 2048));
file_put_contents($tmp . '/music/Bonus Two.mp3', str_repeat('c', 3072));
pair_player(array('enabled' => true, 'voteOnlyPlaylist' => 'Bonus', 'v' => 2));

$sched = array(array('enabled' => 1, 'playlist' => 'Main Show'));
same(lh_audio_show_playlists($sched, array('current_playlist' => array('playlist' => 'Main Show')), 'Bonus'),
    array('Main Show', 'Bonus'), 'audio playlists: includes vote-only playlist alongside scheduled/running');
same(lh_audio_show_playlists($sched, null, ''), array('Main Show'), 'audio playlists: omits empty vote-only playlist');
same(lh_audio_show_playlists($sched, null, '../bad'), array('Main Show'), 'audio playlists: ignores invalid vote-only playlist');

$showAudio = lh_audio_show(array(
    'schedule' => function () use ($sched) { return $sched; },
    'status' => function () { return array('current_playlist' => array('playlist' => 'Main Show')); },
    'playlist' => function ($name) use ($mainPl, $bonusRowCollide) {
        $map = array('Main Show' => $mainPl, 'Bonus' => $bonusRowCollide);
        return isset($map[$name]) ? array('code' => 200, 'json' => $map[$name]) : array('code' => 404, 'json' => null);
    },
));
$audioNames = array_column($showAudio['songs'], 'name');
same($showAudio['playlists'], array('Main Show', 'Bonus'), 'lh_audio_show: scans vote-only playlist from voting.json');
check(in_array('Carol.mp3', $audioNames, true) && in_array('Bonus One.mp3', $audioNames, true) && in_array('Bonus Two.mp3', $audioNames, true),
    'lh_audio_show: includes MP3 files from both Main Show and vote-only playlist');

// lh_audio_next uses carried media for vote-only queued song and intro even when given only mainPl.
$Vempty = array('chain' => null, 'queued' => array('name' => 'Bonus One.fseq', 'media' => 'Bonus One.mp3'));
same(lh_audio_next($Vempty, array(), $mainPl), 'Bonus One.mp3', 'lh_audio_next: returns vote-only queued media');
$VchainIntro = array('chain' => array('intro' => 'Intro Bonus.fseq', 'introMedia' => 'Intro Bonus.mp3', 'song' => 'Bonus Two.fseq', 'songMedia' => 'Bonus Two.mp3', 'playing' => false), 'queued' => null);
same(lh_audio_next($VchainIntro, array(), $mainPl), 'Intro Bonus.mp3', 'lh_audio_next: returns vote-only intro media before intro plays');
$VchainIntro['chain']['playing'] = true;
same(lh_audio_next($VchainIntro, array(), $mainPl), 'Bonus Two.mp3', 'lh_audio_next: returns vote-only song media once intro plays');

if ($failed) {
    echo "$failed of $count vote-only checks failed\n";
    exit(1);
}
echo "OK: $count vote-only checks passed\n";

<?php
/**
 * "Don't repeat a pick": a song visitors just picked and heard does not play again when its own row in the show comes up
 * minutes later. Off until the owner ticks it.
 *
 * In the last seconds of a song, when the next row is one visitors just heard, a one-row playlist goes in after it. That
 * row runs Falcon Player's own "Start Playlist At Item" on the running show. On FPP 10.2 and 10.3 that moves inside the
 * show: nothing is cut off, the show's file is not touched, and its schedule keeps its end time (watched on a Pi 4, FPP 10.2,
 * 2026-12-24; 10.3 has the same code, Playlist.cpp). FPP 7 to 9 lose the jump when it comes from inside an inserted playlist.
 * FPP 10.4 and later stop the whole show and start it again at the chosen row (StopNowAllLevelsImpl, read in the source of
 * 10.4 to 10.6, not watched). The show then counts as started by hand, so that night's LAST SONG sign, thank-you sign and
 * closing announcement would not run. So the option is off there, ticked or not, until that is solved and seen on a player.
 *
 * Everything here is read from FPP's status, never from what voting believes: voting stands still during an internet
 * outage or while it is off, and the show does not. When anything is unclear there is no skip, and the song plays again.
 */

namespace LightHunt;

const LH_SKIP_SECONDS = 1800; // how long a pick counts as just heard
const LH_SKIP_WATCH = 10;     // from here to the end of a song the poller looks every second
const LH_SKIP_LEFT = 4;       // when the jump goes in. Late, so a stop has hardly any time to come after it
const LH_SKIP_BLIND = 15;     // after this long without a look, a song may have come and gone
const LH_SKIP_GIVE_UP = 20;   // a jump takes 4 seconds. One that takes this long is not coming
const LH_SKIP_LIST = 'lighthunt-skip';

/** The owner's tick. It works with voting only, since only a pick is ever skipped. */
function lh_skip_enabled()
{
    return lh_voting_enabled() && (lh_read_json('voting.json')['skipRepeats'] ?? false) === true;
}

/** FPP 10.2 and 10.3 only: see the top of this file. Pure. */
function lh_skip_version($fpp)
{
    return preg_match('/^v?(\d+)\.(\d+)/', (string) ($fpp['version'] ?? ''), $v) === 1 && $v[1] == 10 && ($v[2] == 2 || $v[2] == 3);
}

function lh_skip_new_state()
{
    return array(
        'show' => null,      // the playlist running at the last look, '' for none, null before the first look
        'list' => null,      // that playlist as FPP loaded it, which is not always what the file says now
        'sure' => false,     // false until we saw FPP load it: the file may have changed since
        'row' => null,       // the last row FPP named
        'at' => null,        // the same, when our list has that song there. Stays while an inserted song plays
        'repeat' => false,
        'under' => false,    // another list waits under the show, such as background music. A jump would make FPP forget when that one ends
        'stopping' => false, // the show is ending, or may be. An inserted song says "playing" even then
        'look' => null,      // when we last looked
        'now' => null,       // the song playing then
        'left' => null,      // and the seconds it had left
        'played' => null,    // and had played. Null at the first look at a song: FPP can still show the one before's clock
        'sent' => array(),   // songs we queued, name => true
        'intros' => array(), // song => the intro that goes with it
        'heard' => array(),  // picks that played, name => when
        'skip' => null,      // the jump FPP holds: from which row, over which rows, since when
        'fast' => false,
    );
}

function lh_skip_file()
{
    return lh_media_dir() . '/playlists/' . LH_SKIP_LIST . '.json';
}

/** Lead-in, main and lead-out in one list, as FPP counts rows. */
function lh_skip_rows($list)
{
    $all = array();
    foreach (array('leadIn', 'mainPlaylist', 'leadOut') as $k) {
        $all = array_merge($all, is_array($list[$k] ?? null) ? array_values($list[$k]) : array());
    }
    return $all;
}

/** A playlist whose rows we can count as FPP does, and that a jump leaves as it was. Pure. */
function lh_skip_able($fpp, $list)
{
    foreach (lh_skip_rows($list) as $row) {
        // FPP puts a nested playlist's songs in as rows of their own, and leaves out a row that is switched off.
        // One marked "play once" may be over already.
        if (($row['type'] ?? '') === 'playlist' || (isset($row['enabled']) && !$row['enabled']) || !empty($row['playOnce'])) {
            return false;
        }
    }
    // A jump starts FPP's count of loops again, so a show that ends after a set number of them would go on.
    return is_array($list) && lh_skip_version($fpp) && (int) ($list['loopCount'] ?? 0) === 0 && !lh_shuffled($fpp, $list);
}

/**
 * Where the show goes on after row $at when the next song is one visitors just heard: the names skipped and the row to go to.
 * A pause before a skipped song goes with it, and so does its own intro. A command or a script in the way is never skipped,
 * and then the song plays. Null when the next row should just play, or there is no other song to go to. Pure.
 */
function lh_skip_plan($list, $at, $repeat, $heard, $intros, $now = null)
{
    $rows = lh_skip_rows($list);
    $next = function ($row) use ($list, $repeat) { return lh_vote_next_position(array('current_playlist' => array('index' => $row), 'repeat_mode' => $repeat ? 1 : 0), $list); };
    // The first row from $row on that is not a pause, or null at the end of the show.
    $past = function ($row) use ($rows, $next) {
        for ($i = 0; $row !== null && $i <= count($rows) && ($rows[$row - 1]['type'] ?? '') === 'pause'; $i++) $row = $next($row);
        return $row;
    };
    $name = function ($row) use ($rows) { return $row === null ? null : (lh_vote_row($rows[$row - 1])['name'] ?? null); };
    $names = $seen = array();
    $to = $name($at) === null ? null : $next($at); // only ever from a song, not from a command or a pause
    for ($i = 0; $i < count($rows) && $to !== null; $i++) {
        $row = $past($to);
        $song = $name($row);
        if ($song !== null && !isset($heard[$song])) { // an intro, right before the song it belongs to?
            $behind = $past($next($row));
            $after = $name($behind);
            if ($after !== null && isset($heard[$after]) && ($intros[$after] ?? null) === $song) {
                $row = $behind;
                $song = $after;
            }
        }
        if ($row === $at || isset($seen[(int) $row])) {
            return null; // all the way around: every other song was heard
        }
        $seen[(int) $row] = true;
        // The same clip between all songs ("tune to 98.1") would play twice in a row, once on each side of the gap.
        $twice = $names && $song !== null && $song === ($now ?? $name($at));
        if ($song === null || (!isset($heard[$song]) && !$twice)) {
            return $names ? array('names' => $names, 'row' => $to) : null;
        }
        $names[] = $song;
        unset($heard[$song]); // once each
        $to = $next($row);
    }
    return null;
}

/** Follows the show, and what visitors heard of their picks. Changes nothing in FPP except to take back a jump. */
function lh_skip_follow(&$S, $fpp, $report, $io, $mono)
{
    $S['skip'] = $S['skip'] ?? lh_skip_new_state();
    $K = &$S['skip'];
    $K['fast'] = false;
    if (!lh_skip_enabled() || !lh_skip_version($fpp)) {
        $K = lh_skip_new_state();
    } else {
        $V = $S['vote'];
        $status = (string) ($fpp['status_name'] ?? '');
        $show = $status === 'idle' ? '' : (string) ($fpp['current_playlist']['playlist'] ?? '');
        $index = (int) ($fpp['current_playlist']['index'] ?? 0);
        $count = (int) ($fpp['current_playlist']['count'] ?? 0);
        $name = $report['state'] === 'playing' ? ($report['name'] ?? $report['mediaFilename'] ?? null) : null;
        $load = function () use ($io, $show) { return $show === '' ? null : call_user_func($io['playlistRaw'], $show); };
        // A list of one to three rows is something inserted when it has the show's name, as all of ours do. So a show that
        // short is left alone. With another name it took the show's place, or the owner inserted it: we can't tell which.
        if ($show !== $K['show'] && ($show === '' || $count > 3)) {
            $list = $load();
            $K = array('show' => $show, 'list' => $list, 'sure' => $list !== null && $K['show'] === '', // from any other list it may have come back, not started
                'sent' => $K['sent'], 'intros' => $K['intros'], 'heard' => $K['heard'], 'look' => $K['look']) + lh_skip_new_state();
        }
        if ($K['look'] !== null && $mono - $K['look'] > LH_SKIP_BLIND) { // a pick may have had its own turn meanwhile
            $K['heard'] = array();
            $K['sure'] = false;
        }
        $K['look'] = $mono;
        $played = lh_seconds($fpp['seconds_played'] ?? null);
        if ($K['skip'] !== null && $mono - $K['skip']['since'] > LH_SKIP_GIVE_UP) {
            $K['skip'] = null;
        }
        if ($show !== $K['show']) {
            $K['row'] = $K['at'] = $K['skip'] = null;
            $K['sure'] = false;
        } elseif (($fpp['current_sequence'] ?? '') === 'Global Pause') {
            // FPP's own pause between songs. It names the next row already, and nothing has started or ended yet.
            $K['stopping'] = $K['stopping'] || $status !== 'playing';
        } elseif ($show !== '' && $count > 3) { // a row of the show's own
            $K['list'] = $K['list'] ?? $load();
            if ($K['skip'] !== null && $index !== $K['skip']['from']) {
                if ($index === $K['skip']['row']) {
                    lh_log('Skipped ' . implode(', ', $K['skip']['names']) . ': visitors just heard it');
                } else {
                    $K['sure'] = false; // was the row after the jump over already, or did the show start over? FPP takes a changed file only then
                }
                $K['skip'] = null;
            } elseif ($K['row'] !== null && ($K['sure'] || $index < $K['row']) 
                && $K['left'] !== null && $K['left'] <= LH_POLL_SECONDS + 1 && lh_skip_turned($K['list'], $K['row'], $index)) {
                // It started over by itself, or the lead-in ended. FPP reads a changed file at both, and never at a jump.
                $K['list'] = $load();
                $K['sure'] = $K['list'] !== null;
            } elseif ($K['row'] !== null && ($index < $K['row'] || ($index === $K['row'] && ($name !== $K['now'] ? lh_seconds($fpp['seconds_remaining'] ?? null) > 1 : $K['played'] !== null && $played < $K['played'])))) {
                // The owner clicked an earlier row, or started the show again. Only the second takes a changed file. (After a
                // pick FPP can show the song before it once more, with no time left. That is no restart.)
                $K['sure'] = false;
            }
            $rows = lh_skip_rows($K['list']);
            $mine = $count === count($rows) && isset($rows[$index - 1]) && ($name === null || (lh_vote_row($rows[$index - 1])['name'] ?? null) === $name);
            $K['sure'] = $K['sure'] && $mine;
            $same = $index === $K['row'];
            $K['row'] = $index;
            $K['at'] = $mine ? $index : null;
            $K['repeat'] = !empty($fpp['repeat_mode']) && (string) $fpp['repeat_mode'] !== '0';
            $K['stopping'] = $status !== 'playing';
            $K['under'] = !empty($fpp['breadcrumbs']);
            unset($K['heard'][$name ?? '']); // its own turn came after all
        } elseif ($status !== 'playing' || ($name !== $K['now'] && ($K['left'] === null || $K['left'] > 1))) {
            // Until the show's own row says otherwise. Also when we did not see the song before this one end: a stop pressed
            // in its last seconds would not show any more.
            $K['stopping'] = true;
            if ($name !== null && isset($K['sent'][$name])) $K['heard'][$name] = $mono;
        } elseif ($name !== null && isset($K['sent'][$name]) && $K['skip'] === null) { // not again in the pick's last seconds, once its skip is in
            $K['heard'][$name] = $mono;
        }
        $K['played'] = ($same ?? true) && $name === $K['now'] ? $played : null;
        $K['now'] = $name;
        $K['left'] = lh_seconds($fpp['seconds_remaining'] ?? null);
        $K['heard'] = array_filter($K['heard'], function ($at) use ($mono) { return $mono - $at < LH_SKIP_SECONDS; });
        if ($K['skip'] !== null && ($show === '' || $status !== 'playing')) {
            $K['skip'] = null; // a stop came after the jump went in. Without its file FPP finds nothing to insert, and stops
        }
        $K['fast'] = $K['skip'] !== null;
    }
    if ($K['skip'] === null && is_file(lh_skip_file())) {
        @unlink(lh_skip_file());
    }
}

/** From row $row on to $index with no song between: did the show start over, or leave its lead-in, by itself? Pure. */
function lh_skip_turned($list, $row, $index)
{
    $lead = count(is_array($list['leadIn'] ?? null) ? $list['leadIn'] : array());
    if ($index >= $row && !($row <= $lead && $index > $lead)) {
        return false;
    }
    $rows = lh_skip_rows($list);
    for ($i = 0; $i <= count($rows); $i++) {
        $row = lh_vote_next_position(array('current_playlist' => array('index' => $row), 'repeat_mode' => 1), $list);
        if ($row === null || $row === $index) return $row !== null;
        if (lh_vote_row($rows[$row - 1]) !== null) return false;
    }
    return false;
}

/** The jump that would come after this song, or null. */
function lh_skip_next_jump($K, $fpp)
{
    return !empty($K['heard']) && $K['sure'] && $K['at'] !== null && !$K['stopping'] && !$K['under'] && lh_skip_enabled() && lh_skip_able($fpp, $K['list'])
        ? lh_skip_plan($K['list'], $K['at'], $K['repeat'], $K['heard'], $K['intros'], $K['now']) : null;
}

/** In a song's last seconds, puts the jump in. Never while a pick waits to play: FPP holds one insert, and the pick comes first. */
function lh_skip_tick(&$S, $fpp, $report, $io, $mono)
{
    $K = &$S['skip'];
    $V = $S['vote'];
    // What was queued, before voting forgets it. An intro is never a pick.
    if (($V['queued']['roundId'] ?? null) !== null) $K['sent'][$V['queued']['name']] = true;
    if ($V['chain'] !== null) $K['intros'][$V['chain']['song']] = $V['chain']['intro'];
    $left = $K['left'];
    $K['fast'] = $K['fast'] || ($report['state'] === 'playing' && !empty($K['heard']) && $left !== null && $left <= LH_SKIP_WATCH); // to see it end, also when a pick comes next
    if ($K['skip'] !== null || (string) ($fpp['current_playlist']['playlist'] ?? '') !== $K['show'] || $left === null || $left < 1 || $left > LH_SKIP_WATCH || ($fpp['status_name'] ?? '') !== 'playing'
        || $report['state'] !== 'playing' || ($fpp['current_sequence'] ?? '') === 'Global Pause'
        || $V['queued'] !== null || isset($V['say']) /* a shout-out waits in that slot too */ || lh_vote_finishing($V) || ($V['roundId'] !== null && !$V['claimed'])) {
        return;
    }
    $plan = lh_skip_next_jump($K, $fpp);
    $entry = $fpp['scheduler']['currentPlaylist'] ?? array();
    $end = ($entry['actualEndTime'] ?? 0) ?: ($entry['scheduledEndTime'] ?? null);
    if ($plan === null || (is_numeric($end) && $end > 0 && $end - time() < $left + 60)) { // the schedule is about to stop the show
        return;
    }
    if ($left > LH_SKIP_LEFT) {
        return;
    }
    // Light Hunt may have kept this look waiting for seconds, and someone may have pressed Stop meanwhile. So look again.
    $now = call_user_func($io['status']);
    foreach (array('status_name', 'current_sequence', 'current_song') as $k) {
        if (($now[$k] ?? null) !== ($fpp[$k] ?? null)) return;
    }
    $left = lh_seconds($now['seconds_remaining'] ?? null) ?? 0;
    if (($now['current_playlist'] ?? null) != $fpp['current_playlist'] || $left < 1 || $left > LH_SKIP_LEFT) {
        return;
    }
    $doc = json_encode(array('name' => $K['show'], 'version' => 3, 'repeat' => 0, 'loopCount' => 0, 'desc' => 'Light Hunt skips a song visitors just heard',
        'leadIn' => array(), 'leadOut' => array(), 'mainPlaylist' => array(array('type' => 'command', 'enabled' => 1, 'playOnce' => 0, 'command' => 'Start Playlist At Item',
            'multisyncCommand' => false, 'multisyncHosts' => '', 'args' => array($K['show'], (string) $plan['row'], $K['repeat'] ? 'true' : 'false', 'false'))))); // another repeat value, and FPP starts the show over
    $file = lh_skip_file();
    if ($doc === false || @file_put_contents($file . '.tmp', $doc) !== strlen($doc) || !@rename($file . '.tmp', $file)) {
        @unlink($file . '.tmp');
        return;
    }
    @chmod($file, 0664);
    $K['heard'] = array_diff_key($K['heard'], array_flip($plan['names'])); // tried once a pick, whatever comes of it
    $K['skip'] = array('from' => $K['at'], 'since' => $mono) + $plan;
    if (!call_user_func($io['command'], LH_SKIP_LIST, 1)) {
        $K['skip'] = null;
        @unlink($file);
    }
}

/** A jump is waiting in FPP. Until it is over no call to Light Hunt may hold the poller up, so a stop is seen in time. */
function lh_skip_waiting($S)
{
    return !empty($S['skip']['skip']);
}

/** The songs that come up next, as the show will play them. $items as they are when nothing will be skipped. */
function lh_skip_next($S, $fpp, $items)
{
    $K = $S['skip'] ?? null;
    if (!$items || $K === null || $K['at'] === null || (int) ($fpp['current_playlist']['index'] ?? 0) !== $K['at'] || (empty($K['heard']) && $K['skip'] === null)) {
        return $items;
    }
    $rows = lh_skip_rows($K['list']);
    $order = array($rows[$K['at'] - 1]);
    $skips = false;
    for ($i = 0; $i < 12 && $K['at'] !== null; $i++) { // far enough for three songs with pauses and clips between them
        $plan = $K['skip'] ?? lh_skip_next_jump($K, $fpp);
        $skips = $skips || $plan !== null;
        $K['skip'] = $K['now'] = null;
        $K['heard'] = array_diff_key($K['heard'], array_flip($plan['names'] ?? array()));
        $K['at'] = $plan['row'] ?? lh_vote_next_position(array('current_playlist' => array('index' => $K['at']), 'repeat_mode' => $K['repeat'] ? 1 : 0), $K['list']);
        if ($K['at'] !== null) $order[] = $rows[$K['at'] - 1];
    }
    return $skips ? lh_next_items(array('current_playlist' => array('index' => 1, 'count' => count($order))), array('mainPlaylist' => $order)) : $items;
}

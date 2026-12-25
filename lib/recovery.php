<?php
namespace LightHunt;

/**
 * The poller can die between handing an insert to FPP and reading its reply.
 * Save the item we are about to request first. On restart, only observe that
 * item. The one command we can still issue is the song behind a matching intro.
 */
function lh_handoff_save($h)
{
    if (lh_write_json('handoff.json', $h)) {
        return true;
    }
    lh_log('Cannot save the winning song for recovery after a restart');
    // Never leave an older "intro" record that could issue a second song insert.
    return @unlink(lh_file('handoff.json')) || !is_file(lh_file('handoff.json'));
}

function lh_handoff_clear(&$V)
{
    $V['handoff'] = null;
    @unlink(lh_file('handoff.json'));
}

function lh_handoff_pair($cfg)
{
    // Linux keeps this ID across process restarts. The monotonic clock resets at boot.
    $boot = trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id'));
    return hash('sha256', implode('|', array($cfg['key'], $cfg['displayId'] ?? '', $cfg['pairedAt'] ?? '', $boot)));
}

function lh_handoff_playlist($playlist)
{
    // Ignore runtime counters returned by FPP. Row order and the lead-in set command positions.
    return hash('sha256', json_encode(array(
        count((array) ($playlist['leadIn'] ?? array())),
        array_map(__NAMESPACE__ . '\\lh_vote_row', $playlist['mainPlaylist']),
        count((array) ($playlist['leadOut'] ?? array())),
    ), JSON_INVALID_UTF8_SUBSTITUTE));
}

function lh_handoff_intent(&$V, $fpp, $name, $playlist, $chain, $stage, $inserted, $pos, $repeat)
{
    $uuid = lh_fpp_uuid($fpp);
    if (!$uuid) {
        // Without a player ID the live poller can finish a vote, but cannot recover it.
        return empty($V['handoff']);
    }
    $h = array(
        'pair' => $V['pair'], 'uuid' => $uuid, 'playlist' => $name,
        'rows' => lh_handoff_playlist($playlist), 'stage' => $stage,
        'roundId' => $chain['roundId'], 'intro' => $chain['intro'], 'song' => $chain['song'],
        'winnerTitle' => $V['winnerTitle'] ?? null, 'at' => $chain['at'],
        'from' => $V['sig'], 'played' => $V['played'], 'inserted' => $inserted,
        'showPos' => $pos, 'showRepeat' => $repeat, 'fromInserted' => $V['inWinner'],
        'songInserted' => $chain['songInserted'] ?? null, // set for a shout-out only
        'ack' => $stage === 'song' && !empty($V['handoff']['ack']),
    );
    if (!lh_handoff_save($h)) {
        return false;
    }
    $V['handoff'] = $h;
    return true;
}

/** Remember the actual outcome until the server accepts its idempotent result. */
function lh_handoff_result(&$V, $round, $result)
{
    if (($V['handoff']['roundId'] ?? null) === $round && $V['handoff']['stage'] !== $result
        && ($result === 'played' || $result === 'not_played')) {
        $V['handoff']['stage'] = $result;
        lh_handoff_save($V['handoff']);
    }
}

function lh_handoff_ack(&$V, $owed)
{
    if (($V['handoff']['roundId'] ?? null) !== $owed['roundId']) {
        return;
    }
    if ($owed['result'] === 'queued') {
        $V['handoff']['ack'] = true;
        lh_handoff_save($V['handoff']);
    } else {
        lh_handoff_clear($V);
    }
}

/** Called on the first status after pairing, before the early intro follow in lh_tick. */
function lh_handoff_restore(&$V, $cfg, $fpp, $mono)
{
    $V['pair'] = lh_handoff_pair($cfg);
    $h = lh_read_json('handoff.json');
    if (!$h || ($h['pair'] ?? null) !== $V['pair'] ||
        !isset($h['uuid'], $h['roundId'], $h['playlist'], $h['rows'], $h['at'], $h['from'],
            $h['intro'], $h['song'], $h['stage'], $h['inserted'], $h['fromInserted'], $h['showRepeat']) ||
        $h['uuid'] !== lh_fpp_uuid($fpp) || !is_int($h['at']) || $mono < $h['at'] ||
        !is_string($h['roundId']) || !is_string($h['intro']) || !is_string($h['song']) ||
        !is_string($h['from']) || !is_bool($h['inserted']) || !is_bool($h['fromInserted']) ||
        !in_array($h['stage'], array('intro', 'shout', 'song', 'played', 'not_played'), true)) {
        if (is_file(lh_file('handoff.json'))) {
            lh_handoff_clear($V);
        }
        return;
    }
    $V['handoff'] = $h;
    if (empty($h['ack'])) {
        lh_vote_owe($V, $h['roundId'], 'queued', $mono);
    }
    if ($h['stage'] === 'played' || $h['stage'] === 'not_played') {
        lh_vote_owe($V, $h['roundId'], $h['stage'], $mono);
        return;
    }
    // Seed the pre-insert song so the normal follow code can distinguish an
    // unchanged track, a paused intro, a winning song and a manual skip.
    $V['sig'] = $h['from'];
    $V['played'] = $h['played'] ?? null;
    $V['showPos'] = $h['showPos'] ?? null;
    $V['showRepeat'] = $h['showRepeat'];
    $V['inserted'] = $h['inserted'];
    $V['inWinner'] = $h['fromInserted'];
    $V['openDone'] = true;
    $V['winnerTitle'] = $h['winnerTitle'] ?? null;
    if ($h['stage'] === 'intro' || $h['stage'] === 'shout') {
        $V['chain'] = array(
            'roundId' => $h['roundId'], 'intro' => $h['intro'], 'song' => $h['song'],
            'at' => $h['at'], 'playing' => false, 'restored' => true,
        ) + ($h['stage'] === 'shout' ? array('songInserted' => ($h['songInserted'] ?? null) === true) : array());
    } else {
        $V['queued'] = array('roundId' => $h['roundId'], 'name' => $h['song'], 'chained' => true);
    }
}

/**
 * The ballot that is open, for a poller that starts again in the middle of the song (an update, a crash). Light Hunt knows a
 * ballot by the id of the play it was opened for, and a new id closes the open ballot and throws its votes away. With the
 * same id it answers with the same ballot. Kept beside the status file, in memory: one small write a song.
 */
function lh_round_save($V, $until)
{
    lh_write_json('round.json', array('pair' => $V['pair'], 'instance' => $V['instance'], 'sig' => $V['sig'], 'played' => $V['played'], 'until' => $until));
}

/** Called once when the poller starts, after lh_handoff_restore. The song is taken as still playing; lh_vote_follow says otherwise if it is not. */
function lh_round_restore(&$V, $mono)
{
    $r = lh_read_json('round.json');
    if (!$r || $V['handoff'] !== null || ($r['pair'] ?? null) !== $V['pair'] || !is_string($r['instance'] ?? null) || !is_string($r['sig'] ?? null)
        || !is_numeric($r['until'] ?? null) || $mono >= $r['until']) {
        return; // another pairing, another start of the computer, or the song is over by now
    }
    $V['sig'] = $r['sig'];
    $V['played'] = $r['played'] ?? null;
    $V['instance'] = $r['instance'];
}

/** A pause can outlast the handoff. A later song in another show cannot settle this vote. */
function lh_handoff_expire(&$V, $report, $mono)
{
    $h = $V['handoff'];
    if (!$h || !lh_vote_finishing($V)) {
        return;
    }
    if ($mono - $h['at'] >= LH_VOTE_CHAIN_SECONDS || ($report['showName'] ?? null) !== $h['playlist']
        || $report['state'] === 'off') {
        lh_vote_owe($V, $h['roundId'], 'not_played', $mono);
        $V['chain'] = null;
        $V['queued'] = null;
        $V['inserted'] = false;
    }
}

/** A repeated title on another row or a changed playlist cannot authorize a new insert. */
function lh_handoff_matches($h, $fpp, $name, $playlist, $mono)
{
    $current = $fpp['current_playlist'] ?? array();
    $row = $h['inserted'] ? 1 : lh_vote_position($playlist, $h['intro']);
    return $name === $h['playlist'] && lh_fpp_uuid($fpp) === $h['uuid']
        && $mono - $h['at'] < LH_VOTE_CHAIN_SECONDS
        && (int) ($current['index'] ?? 0) === $row
        && (!$h['inserted'] || (int) ($current['count'] ?? 0) === 1)
        && isset($playlist['mainPlaylist']) && is_array($playlist['mainPlaylist'])
        && lh_handoff_playlist($playlist) === $h['rows'];
}

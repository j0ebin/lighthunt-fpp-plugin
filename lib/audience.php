<?php

namespace LightHunt;

// A visitor prompt is valid only for the response's track and lifetime. Use the poller's
// monotonic clock so a clock correction cannot bring an expired ballot back.
function lh_audience($reply, $mono)
{
    $a = $reply['audience'] ?? null;
    if (!is_array($a) || ($a['version'] ?? null) !== 1
        || (($a['action'] ?? 'none') !== 'none' && ($a['reason'] ?? null) !== 'open')
        || !is_int($a['ttlSeconds'] ?? null) || $a['ttlSeconds'] < 1
        || !in_array($a['action'] ?? null, array('none', 'vote', 'request'), true)) {
        return null;
    }
    if ($a['action'] === 'vote' && (!is_string($a['roundId'] ?? null) || trim($a['roundId']) === '')) {
        return null;
    }
    return array(
        'action' => $a['action'], 'roundId' => $a['roundId'] ?? null,
        'reason' => $a['reason'] ?? null, 'until' => $mono + min(25, $a['ttlSeconds']),
    );
}

function lh_public_title($title)
{
    return is_string($title) && trim($title) !== '' ? lh_clip(trim($title)) : null;
}

function lh_voting_display($S, $mode, $report, $mono)
{
    $v = $S['vote'];
    if ($mode === 'off') return 'off';
    if ($S['lastOk'] !== true) return 'offline';
    if ($mode !== 'ready') return $mode;
    if ($S['intermission']) return 'intermission';
    if ($v['chain'] !== null || $v['queued'] !== null) return 'queued';
    $a = $S['audience'];
    if ($a !== null && $a['until'] > $mono && !$S['dropSeen']) {
        if ($a['action'] === 'none' && in_array($a['reason'], array('view_only', 'quiet', 'empty', 'paused', 'intro', 'closed'), true)) {
            return $a['reason'];
        }
        // The request list accepts songs independently of the single-song ballot.
        if ($a['action'] === 'request') return 'request';
    } else {
        $a = null;
    }
    if ($v['claimed']) return 'closed';
    if ($v['roundId'] === null) {
        return isset($report['duration']) && $report['duration'] + 1 < LH_VOTE_MIN_SONG ? 'short' : 'waiting';
    }
    if (!isset($report['remaining'])) return 'waiting';
    if ($report['remaining'] <= LH_VOTE_CLAIM_LEFT) return 'closing';
    if ($v['openLen'] !== null || $v['shortSeen']) return 'checking';
    return $a && $a['action'] === 'vote' && $a['roundId'] === $v['roundId'] ? 'vote' : 'waiting';
}

function lh_voting_deadline($S, $display, $report, $mono)
{
    if ($display === 'request') return $S['audience']['until'];
    if ($display !== 'vote') return null;
    return min($S['audience']['until'], $mono + $report['remaining'] - LH_VOTE_CLAIM_LEFT);
}

function lh_voting_status($status, $running, $mono)
{
    $mode = $status['voting'] ?? null;
    if ($mode === 'live') return 'waiting'; // A status file left by 0.7 has no ballot proof.
    if (in_array($mode, array('vote', 'request'), true)
        && (!$running || !is_int($status['votingUntil'] ?? null) || $status['votingUntil'] <= $mono || $status['votingUntil'] > $mono + 25)) return 'waiting';
    return $mode;
}

function lh_up_next_title($S, $report, $display)
{
    if ($report['state'] !== 'playing' || $S['lastOk'] !== true || $S['dropSeen'] || $display === 'shuffled') return null;
    $v = $S['vote'];
    $pending = $v['chain'] ?? $v['queued'];
    if ($pending && isset($pending['roundId'])) return $v['winnerTitle'];
    if ($display !== 'off' && $S['votingFlag'] === 'open' && !$v['claimed']
        && !in_array($display, array('view_only', 'quiet', 'short', 'empty', 'intermission'), true)) return null;
    $first = $report['upNext'][0] ?? null;
    if (!$first) return null;
    $title = lh_public_title($first['mediaTitle'] ?? null);
    // This fallback stays on the player's settings page.
    return $title ?? pathinfo($first['mediaFilename'] ?? $first['name'] ?? '', PATHINFO_FILENAME);
}

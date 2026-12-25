<?php
// Use a separate show so none of the synthetic player or server state leaks into other tests.
use function LightHunt\{lh_voting_status, lh_tick, lh_read_json, lh_new_state, lh_write_json, lh_file};

(function () {
    global $KEY;
    pair($KEY);
    lh_write_json('voting.json', array('enabled' => true));
    $reports = array();
    $receipt = array('action' => 'vote', 'version' => 1, 'reason' => 'open', 'ttlSeconds' => 25, 'roundId' => 'a');
    $response = array('code' => 200, 'json' => array('ok' => true, 'voting' => true,
        'song' => array('title' => 'Display title'), 'audience' => $receipt));
    list($player, $io) = harness(null, $reports, $response);
    $player->status = vote_status('First.fseq', null, 5, 115, 1);
    $player->status['current_playlist']['count'] = '3';
    $io['playlist'] = $io['playlistRaw'] = function () {
        return array('mainPlaylist' => array(pl_entry('sequence', 'First.fseq'),
            pl_entry('sequence', 'Expected.fseq'), pl_entry('sequence', 'Pick.fseq')));
    };
    $calls = array();
    $io['vote'] = function ($path, $body) use (&$calls, &$receipt) {
        $calls[] = basename($path);
        if (in_array(basename($path), array('claim', 'round'), true)) {
            same($body['audienceVersion'] ?? null, 1, 'audience: capability on ' . basename($path));
        }
        if (basename($path) === 'round') return array('code' => 200, 'json' => array('roundId' => 'a', 'audience' => $receipt));
        if (basename($path) === 'claim') return array('code' => 200, 'json' => array(
            'status' => 'winner', 'lorName' => 'Pick.fseq', 'winnerTitle' => 'Visitor choice'));
        return array('code' => 200, 'json' => array('ok' => true));
    };
    $io['command'] = function ($name, $pos) { return $name === 'Show' && $pos === 3; };
    $s = lh_new_state();
    $tick = function ($time) use (&$s, $io) {
        lh_tick($s, 1700000000 + $time, $io, $time);
        return lh_read_json('status.json');
    };
    $first = $tick(100);
    same($reports[0]['body']['audienceVersion'], 1, 'audience: opt in on reports');
    same($first['song'], 'Display title', 'audience: use the public song name');
    same($first['voting'], 'checking', 'audience: confirm length on another poll');
    $live = $tick(105);
    same($live['voting'], 'vote', 'audience: correct ballot and confirmed length');
    same($live['upNext'], null, 'audience: hide playlist guesses');
    same(lh_voting_status($live, false, 106), 'waiting', 'audience: no open ballot from a stopped poller');
    same(lh_voting_status($live, true, 125), 'waiting', 'audience: expire the cached ballot in the API');
    $player->status['seconds_remaining'] = '23';
    $player->status['seconds_played'] = '97';
    same($tick(110)['votingUntil'], 113, 'audience: expire at claim time even before the next poll');
    $player->status['seconds_remaining'] = '18';
    $won = $tick(115);
    same($won['voting'], 'queued', 'audience: stop prompting on claim');
    same($won['upNext'], 'Visitor choice', 'audience: the winner replaces the predicted song');

    foreach (array('view_only', 'quiet', 'paused', 'empty', 'intro') as $reason) {
        $s = lh_new_state();
        $receipt['action'] = 'none';
        $receipt['reason'] = $reason;
        $player->status['seconds_remaining'] = '100';
        same($tick(200)['voting'], $reason, 'audience: ' . $reason);
    }
    $s = lh_new_state();
    $receipt = array('version' => 1, 'action' => 'request', 'reason' => 'open', 'ttlSeconds' => 60);
    $request = $tick(300);
    same($request['voting'], 'request', 'audience: request list is independent of the ballot');
    same($request['votingUntil'], 325, 'audience: limit excessive lifetimes');
    $player->reply = array('code' => 503, 'json' => null);
    same($tick(320)['voting'], 'offline', 'audience: drop requests on network error');
    $player->reply = $response;
    $player->reply['json']['intermission'] = true;
    $s = lh_new_state();
    $calls = array();
    $break = $tick(400);
    same($break['song'], 'Intermission', 'audience: owner-marked intermission');
    check(!in_array('round', $calls, true), 'audience: no ballot for a marked intermission');
    $player->reply = $response;
    foreach (array(null, array('version' => 1, 'action' => 'vote', 'reason' => 'open', 'ttlSeconds' => 10, 'roundId' => 'wrong'),
        array('version' => 2, 'action' => 'vote', 'ttlSeconds' => 10, 'roundId' => 'a'),
        array('version' => 1, 'action' => 'vote', 'ttlSeconds' => 0, 'roundId' => 'a')) as $bad) {
        $s = lh_new_state();
        $receipt = $bad;
        $tick(500);
        same($tick(505)['voting'], 'waiting', 'audience: ignore missing, expired or unrelated proof');
    }
    lh_write_json('voting.json', array('enabled' => false));
    $s = lh_new_state();
    same($tick(600)['upNext'], 'Expected', 'audience: show the regular order when voting is off');
    check(!isset(end($reports)['body']['audienceVersion']), 'audience: no extra requests when disabled');
})();

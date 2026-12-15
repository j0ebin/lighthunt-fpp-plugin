<?php
// Recreate the daemon state while keeping the player files and the simulated FPP queue.
use function LightHunt\{lh_file, lh_new_state, lh_read_json, lh_tick, lh_write_json};

$startHandoff = function () use (&$S, &$votes, &$commands, &$t, $carol) {
    intro_fresh($S, $votes, $commands, $t);
    intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
};
$ghostIntro = vote_status_inserted('Intro - Ghost.fseq', null, 1, 11);
$ghostSong = vote_status_inserted('Ghost.fseq', null, 1, 118);

$startHandoff();
$pending = lh_read_json('handoff.json');
check($pending['stage'] === 'intro' && $pending['ack'], 'recovery: the player remembers the intro after the queued receipt');
check(strpos(json_encode($pending), 'lhr_') === false, 'recovery: no pairing key in the handoff');
$S = lh_new_state();
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8)), 'recovery: do not repeat the intro while its previous song plays');
same(lh_read_json('handoff.json'), $pending, 'recovery: no new state on an unchanged poll');
$cur->status = $ghostIntro;
$cur->status['status_name'] = 'paused';
$S = lh_new_state();
lh_tick($S, $t++, $io);
same(count($commands), 1, 'recovery: do not insert during a pause');
$cur->status = $ghostIntro;
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8), array('Show', 9)), 'recovery: queue the missing song when the matching intro resumes');
same(lh_read_json('handoff.json')['stage'], 'song', 'recovery: remember that the song may be queued');
$S = lh_new_state();
lh_tick($S, $t++, $io);
same(count($commands), 2, 'recovery: never repeat the song insert after a second restart');
same($results(), array('r-2:queued'), 'recovery: no early played or repeat queued receipt');
$cur->status = $ghostSong;
lh_tick($S, $t++, $io);
$S = lh_new_state(); // the outcome is known but the next result POST has not happened
lh_tick($S, $t++, $io);
lh_tick($S, $t++, $io);
same($results(), array('r-2:queued', 'r-2:played'), 'recovery: send the observed result once');
same(lh_read_json('handoff.json'), null, 'recovery: remove the file once the server has the result');

// A long pause must not leave an insert armed for a later run of the playlist.
$startHandoff();
$cur->status = $ghostIntro;
lh_tick($S, $t++, $io);
$S = lh_new_state();
$cur->status['status_name'] = 'paused';
lh_tick($S, $t++, $io);
lh_tick($S, $t += LightHunt\LH_VOTE_CHAIN_SECONDS, $io);
same($results(), array('r-2:queued', 'r-2:not_played'), 'recovery: expire an unresolved song while paused');
same(lh_read_json('handoff.json'), null, 'recovery: clear an expired song after reporting it');

// A player that cannot identify itself keeps ordinary in-process chaining only.
intro_fresh($S, $votes, $commands, $t);
$regularStatus = $io['status'];
$io['status'] = function () use ($regularStatus) {
    $status = $regularStatus();
    $status['uuid'] = 'unknown';
    return $status;
};
intro_claim($S, $t, $carol[0], $carol[1], 1, 'Ghost.fseq', 'Intro - Ghost.fseq');
same(lh_read_json('handoff.json'), null, 'recovery: skip persistence without a player ID');
$cur->status = $ghostIntro;
lh_tick($S, $t++, $io);
same($commands, array(array('Show', 8), array('Show', 9)), 'recovery: ordinary playback survives a missing UUID');
$io['status'] = $regularStatus;

// Simulate a poller exiting inside each command. FPP may have taken it before the connection died.
foreach (array(8, 9) as $interruptedRow) {
    intro_fresh($S, $votes, $commands, $t);
    $crashIo = $io;
    $atCrash = null;
    $crashIo['command'] = function ($playlist, $row) use ($interruptedRow, $io, &$atCrash) {
        $ok = $io['command']($playlist, $row);
        if ($row === $interruptedRow) {
            $atCrash = lh_read_json('handoff.json');
            throw new RuntimeException('lost reply');
        }
        return $ok;
    };
    $cur->status = iv($carol[0], $carol[1], 1, 200, 1);
    lh_tick($S, $t++, $crashIo);
    $cur->status = iv($carol[0], $carol[1], 185, 20, 1);
    lh_tick($S, $t++, $crashIo);
    if ($interruptedRow === 9) {
        $cur->status = $ghostIntro;
        lh_tick($S, $t++, $crashIo);
    }
    same($atCrash['stage'], $interruptedRow === 8 ? 'intro' : 'song', "recovery: intent on disk during row $interruptedRow");
    // Rewind to the instant of the lost reply, before any post-command writes or receipts.
    lh_write_json('handoff.json', $atCrash);
    $votes = array();
    $S = lh_new_state();
    $cur->status = $ghostIntro;
    lh_tick($S, $t++, $io);
    $cur->status = $ghostSong;
    lh_tick($S, $t++, $io);
    lh_tick($S, $t++, $io);
    same($commands, array(array('Show', 8), array('Show', 9)), "recovery: no repeat after losing reply for row $interruptedRow");
    same($results(), array('r-2:queued', 'r-2:played'), "recovery: confirm playback once after losing reply for row $interruptedRow");
}

// A natural intro and its song were already next. Neither needs an insert.
intro_fresh($S, $votes, $commands, $t);
intro_claim($S, $t, null, 'Sleigh Ride.mp3', 7, 'Ghost.fseq', 'Intro - Ghost.fseq');
$S = lh_new_state();
$cur->status = iv('Intro - Ghost.fseq', null, 1, 11, 8);
lh_tick($S, $t++, $io);
same($commands, array(), 'recovery: natural intro and song stay in the playlist');
same($S['vote']['queued']['name'], 'Ghost.fseq', 'recovery: follow a song that already plays next');

foreach (array('expired', 'changed rows', 'wrong show', 'wrong entry', 'skipped', 'different pairing', 'different player', 'corrupt') as $reason) {
    $startHandoff();
    $S = lh_new_state();
    $cur->status = $ghostIntro;
    if ($reason === 'expired') $t += LightHunt\LH_VOTE_CHAIN_SECONDS;
    if ($reason === 'changed rows') $plFile->raw['mainPlaylist'][] = pl_entry('pause');
    if ($reason === 'wrong show') $cur->status['current_playlist']['playlist'] = 'Different Show';
    if ($reason === 'wrong entry') $cur->status['current_playlist']['index'] = '2';
    if ($reason === 'skipped') $cur->status = vote_status_inserted('Other.fseq', null, 1, 11);
    if ($reason === 'different pairing') pair($KEY2);
    if ($reason === 'different player') {
        $changed = lh_read_json('handoff.json');
        $changed['uuid'] = 'other-player';
        lh_write_json('handoff.json', $changed);
    }
    if ($reason === 'corrupt') file_put_contents(lh_file('handoff.json'), '{');
    lh_tick($S, $t++, $io);
    lh_tick($S, $t++, $io);
    same($commands, array(array('Show', 8)), "recovery: no song insert when $reason");
    same(lh_read_json('handoff.json'), null, "recovery: clear handoff when $reason");
    $discard = in_array($reason, array('different pairing', 'different player', 'corrupt'), true);
    same($results(), $discard ? array('r-2:queued') : array('r-2:queued', 'r-2:not_played'), "recovery: report only to the same display when $reason");
    $plFile->raw = $introPl;
    pair($KEY);
}

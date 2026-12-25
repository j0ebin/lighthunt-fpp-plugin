<?php
// A visitor's shout-out between two songs. Uses the show, the simulated player and the helpers from run.php.
use function LightHunt\{lh_file, lh_media_dir, lh_new_state, lh_poll_seconds, lh_read_json, lh_shout_choices, lh_shout_choose, lh_shout_picks, lh_shout_seen, lh_tick, lh_write_json};

foreach (array('music', 'sequences', 'playlists') as $d) {
    @mkdir(lh_media_dir() . '/' . $d, 0775, true);
}
$sayId = '11111111-2222-4333-8444-555555555555';
$sayMedia = "lighthunt-say-$sayId.wav";
$sayList = "lighthunt-say-$sayId";
$clip = 'RIFF pretend this is Merry Christmas to Emma';
/** A light file's frames, unpacked, behind 28 blank bytes, so channel c of frame f is at 27 + f * width + c. '' when there is none. */
function lh_test_light($path)
{
    $info = LightHunt\lh_fseq_info($path);
    if (!$info) return '';
    $file = file_get_contents($path);
    $out = str_repeat("\0", 28);
    $at = unpack('v', $file, 4)[1];
    for ($i = 0; $i < ord($file[21]); $i++) {
        $long = unpack('V', $file, 36 + 8 * $i)[1];
        if ($long) $out .= gzuncompress(substr($file, $at, $long));
        $at += $long;
    }
    return $out;
}
// The show's own light file: 400 channels.
$showLights = pack('a4vCCvVVCCvvCCv', 'PSEQ', 28, 0, 1, 28, 400, 1, 25, 0, 0, 0, 1, 2, 0) . str_repeat("\x05", 400);
foreach (array('Carol of the Bells', 'Ghost', 'Tree Twinkle') as $song) { // a clip needs the light file of the song before it
    file_put_contents(lh_media_dir() . "/sequences/$song.fseq", $showLights);
}
// The props, as xLights uploads them. A flame unit, a motor and a moving head are always 1 channel per node there.
$props = array(
    array('Name' => 'Flame', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 1, 'ChannelCount' => 4, 'ChannelCountPerNode' => 1),
    array('Name' => 'Mega_Tree', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 11, 'ChannelCount' => 150, 'ChannelCountPerNode' => 3),
    array('Name' => 'Skull_Jaw', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 100, 'ChannelCount' => 2, 'ChannelCountPerNode' => 1),
    array('Name' => 'Flood', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 170, 'ChannelCount' => 3, 'ChannelCountPerNode' => 3),
    array('Name' => 'No_Node_Size', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 181, 'ChannelCount' => 100),
    array('Name' => 'Made_By_Hand', 'Type' => 'Channel', 'StartChannel' => 291, 'ChannelCount' => 90, 'ChannelCountPerNode' => 3),
    array('Name' => 'Matrix', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 386, 'ChannelCount' => 900, 'ChannelCountPerNode' => 4),
);
$putProps = function ($models) {
    @mkdir(lh_media_dir() . '/config', 0775, true);
    file_put_contents(lh_media_dir() . '/config/model-overlays.json', json_encode(array('models' => $models)));
};
$putProps($props);

$plFile->merged = $plFile->raw = $introPl;
$cur->reply = $votingOn;
$say = (object) array('offer' => null, 'bytes' => $clip, 'sha' => null, 'fetched' => array());
$sayIo = $io;
$sayIo['clip'] = function ($id, $key) use ($say) { $say->fetched[] = $id; return $say->bytes; };
$sayIo['command'] = function ($playlist, $first, $last = null) use (&$commands, $vc) {
    $commands[] = $last === null ? array($playlist, $first) : array($playlist, $first, $last);
    return $vc->commandOk;
};
$sayIo['vote'] = function ($path, $payload, $key) use ($io, $say) {
    $r = call_user_func($io['vote'], $path, $payload, $key);
    if ($path === '/api/relay/vote/round' && $say->offer) $r['json']['shoutout'] = $say->offer;
    return $r;
};
$sayResults = function () use (&$votes) {
    return array_values(array_filter(array_map(function ($v) {
        return $v['path'] === '/api/relay/shoutout/result' ? $v['body']['id'] . ':' . $v['body']['result'] : null;
    }, $votes)));
};
$body = function ($path) use (&$votes) {
    $all = array_values(array_filter($votes, function ($v) use ($path) { return $v['path'] === $path; }));
    return $all ? end($all)['body'] : null;
};
$sayFiles = function () { return array_map('basename', array_merge(glob(lh_media_dir() . '/music/lighthunt-*'), glob(lh_media_dir() . '/playlists/lighthunt-*'))); };
// FPP 10.2 in a shout-out's playlist: the show's name (it stands inside the file). Lights off, clip, dark, lights off: item 1
// is row 2, and the winner behind them is row 5.
$inSay = function ($seq, $media, $played, $left, $item, $items = 2) { return iv($seq, $media, $played, $left, $item === 1 ? 2 : 5, $items === 2 ? 5 : 4); };
$later = function () use (&$t) { // half an hour and more goes by
    foreach (array_merge(glob(lh_media_dir() . '/music/lighthunt-*'), glob(lh_media_dir() . '/playlists/lighthunt-*')) as $f) touch($f, time() - 3600);
    $t += 3600;
};
// Carol plays, the ballot opens (and the clip downloads), then the winner is claimed near the end.
$sayClaim = function ($winner, $extra = array(), $index = 1) use (&$S, &$votes, &$commands, &$t, $cur, $vc, $say, $sayId, $clip, &$sayIo, $carol) {
    intro_fresh($S, $votes, $commands, $t);
    foreach (array_merge(glob(lh_media_dir() . '/music/lighthunt-*'), glob(lh_media_dir() . '/playlists/lighthunt-*')) as $f) unlink($f);
    @unlink(lh_file('shoutout.json'));
    $say->fetched = array();
    $say->offer = array('id' => $sayId, 'sha256' => $say->sha ?? hash('sha256', $clip));
    $vc->claim = array('code' => 200, 'json' => ($winner === null ? array('status' => 'no_votes') : array('status' => 'winner', 'songId' => 's', 'lorName' => $winner))
        + $extra + array('shoutout' => array('id' => $sayId)), 'retryAfter' => null);
    $cur->status = iv($carol[0], $carol[1], 1, 200, $index);
    lh_tick($S, $t++, $sayIo);
    $cur->status = iv($carol[0], $carol[1], 185, 20, $index);
    lh_tick($S, $t++, $sayIo);
    lh_tick($S, $t++, $sayIo);
};

// The clip and the winner go to the player together, as one small playlist.
$sayClaim('Ghost.fseq');
same($body('/api/relay/vote/round')['shoutoutVersion'] ?? null, 1, 'shout-out: the player says it can play them');
same($say->fetched, array($sayId), 'shout-out: the clip downloads once, when the ballot opens');
same($body('/api/relay/vote/claim')['shoutoutReady'] ?? null, $sayId, 'shout-out: the claim says which clip is ready');
same($commands, array(array($sayList, 1, 5)), 'shout-out: one insert holds the clip and the winner');
$list = json_decode((string) @file_get_contents(lh_media_dir() . "/playlists/$sayList.json"), true);
same(array_map(function ($e) { return ($e['command'] ?? '') . ($e['sequenceName'] ?? '') . '+' . ($e['mediaName'] ?? ''); }, $list['mainPlaylist'] ?? array()),
    array('All Lights Off+', 'lighthunt-glow.fseq+' . $sayMedia, 'lighthunt-dark.fseq+', 'All Lights Off+', 'Ghost.fseq+'), 'shout-out: every player dark, then glow and clip, then the winner exactly as the show has it');
same($list['name'] ?? null, 'Show', 'shout-out: the playlist carries the show\'s name, which is the one FPP shows');
$glowFile = lh_media_dir() . '/sequences/lighthunt-glow.fseq';
$glow = lh_test_light($glowFile);
$info = LightHunt\lh_fseq_info($glowFile);
same(array($info['version'], $info['channels'], $info['frames'], $info['stepMs'], strlen($glow)), array(2, 400, 48, 250, 28 + 400 * 48), 'shout-out: the glow is a version 2 file as wide as the show');
// Channels are counted from 1, as owners see them.
$lit = function ($glow, $frame = 0) { $on = array(); for ($c = 1; $c <= 400; $c++) { $v = ord($glow[27 + $frame * 400 + $c]); if ($v) $on[$c] = $v; } return $on; };
same(array($lit($glow), $lit($glow, 47)), array(array(), array()), 'glow: nothing at all until the owner ticks a light');
same($results(), array('r-2:queued'), 'shout-out: the winner is reported queued once');
same(lh_poll_seconds($S, $t), 1, 'shout-out: 1 second polls until the clip is heard');

// While it plays, visitors never see the clip as a song, and the show keeps its own name.
$sent = count($posts);
$catalogs = count(array_filter(vote_paths($votes), function ($p) { return $p === '/api/relay/vote/catalog'; }));
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1);
$S['vote']['catalogAt'] = -100000; // the ballot list is due again: with the wrong show name it would hold one song
lh_tick($S, $t++, $sayIo);
same(count($posts), $sent, 'shout-out: the clip is never reported as the song playing');
same(lh_read_json('status.json')['song'], 'Shout-out', 'shout-out: the plugin page says what is playing');
$list = $body('/api/relay/vote/catalog');
same(count($list['items']), 9, 'shout-out: a ballot list sent meanwhile is still the whole show');
lh_tick($S, $t++, $sayIo);
same($sayResults(), array("$sayId:played"), 'shout-out: played is reported when it is heard');
same(count($commands), 1, 'shout-out: nothing more is inserted while it plays');
same(count(array_filter(vote_paths($votes), function ($p) { return $p === '/api/relay/vote/round'; })), 1, 'shout-out: the clip gets no ballot');
$cur->status = $inSay('Ghost.fseq', null, 1, 100, 2);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same($results(), array('r-2:queued', 'r-2:played'), 'shout-out: the winner is reported played');
same(end($posts)['body']['showName'] ?? null, 'Show', 'shout-out: the winner is reported under the real show');
check($S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, 'shout-out: the plugin still knows where the show resumes');
same(lh_poll_seconds($S, $t), 5, 'shout-out: back to 5 second polls');
check(in_array($sayMedia, $sayFiles(), true), 'shout-out: files stay while the player may still read them');
check(strpos((string) end($posts)['body']['name'], 'lighthunt') === false, 'shout-out: no file of ours is ever named to visitors');

// The next winner is judged from the show's own row, not from the small playlist's. Row 3 is not next after row 1.
$say->offer = null;
$vc->claim = array('code' => 200, 'json' => array('status' => 'winner', 'songId' => 's', 'lorName' => 'Tree Twinkle.fseq'), 'retryAfter' => null);
$cur->status = $inSay('Ghost.fseq', null, 85, 15, 2);
lh_tick($S, $t++, $sayIo);
same($commands, array(array($sayList, 1, 5), array('Show', 3)), 'shout-out: the next winner still goes in');
$cur->status = vote_status_inserted('Tree Twinkle.fseq', null, 1, 100);
$later();
lh_tick($S, $t++, $sayIo);
same($sayFiles(), array(), 'shout-out: the clip and its playlist are gone within half an hour');

// Two shout-outs in a row: the second is queued while the first one's playlist still runs.
$sayClaim('Ghost.fseq');
foreach (array($inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1), $inSay('Ghost.fseq', null, 1, 200, 2)) as $i => $cur->status) {
    if ($i) $say->offer['id'] = '22222222-2222-4333-8444-555555555555';
    lh_tick($S, $t++, $sayIo);
}
$votes = array();
$vc->claim['json'] = array('status' => 'winner', 'songId' => 's', 'lorName' => 'Last Song.fseq', 'shoutout' => array('id' => $say->offer['id']));
$cur->status = $inSay('Ghost.fseq', null, 185, 15, 2);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same(end($commands), array('lighthunt-say-22222222-2222-4333-8444-555555555555', 1, 5), 'in a row: the second goes in');
same(array_map(function ($r) { return substr($r, strpos($r, ':')); }, $results()), array(':played', ':queued'), 'in a row: the first winner played, the second is still awaited');
same(end($posts)['body']['showName'] ?? null, 'Show', 'in a row: the show keeps its name');

// The winner was next anyway: only the clip goes in, or the winner would play twice.
$sayClaim('Tree Twinkle.fseq', array(), 2);
same($commands, array(array($sayList, 1, 4)), 'next anyway: only the clip is inserted');
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1, 1);
lh_tick($S, $t++, $sayIo);
$cur->status = iv('Tree Twinkle.fseq', null, 1, 100, 3);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same($results(), array('r-2:queued', 'r-2:played'), 'next anyway: the winner is still reported played');
check($S['vote']['inWinner'] === false && $S['vote']['showPos'] === null, 'next anyway: back on the show itself');

// A clip that never got its turn goes too, paired or not. One that comes back after that downloads again.
$sayClaim('Ghost.fseq', array('shoutout' => null));
same($sayFiles(), array($sayMedia), 'unused: the clip waits');
$later();
$cur->status = iv('Tree Twinkle.fseq', null, 1, 200, 3);
lh_tick($S, $t++, $sayIo);
same(array(count($say->fetched), $sayFiles()), array(2, array($sayMedia)), 'unused: offered again after its file was swept, it downloads again');
unpair();
$later();
lh_tick($S, $t++, $sayIo);
same($sayFiles(), array(), 'unused: unpaired, it still leaves the player');
pair($KEY);

// Nobody voted: the clip plays alone.
$sayClaim(null);
same($commands, array(array($sayList, 1, 4)), 'no winner: the clip still plays');
same(lh_poll_seconds($S, $t), 1, 'no winner: 1 second polls until the clip is heard');
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1, 1);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same($sayResults(), array("$sayId:played"), 'no winner: played is reported');
same($results(), array(), 'no winner: no song result');

// The player skips a bad clip: the winner plays, and the plugin still knows it is on an inserted song.
$sayClaim('Ghost.fseq');
$cur->status = $inSay('Ghost.fseq', null, 1, 100, 2);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same($sayResults(), array("$sayId:not_played"), 'skipped clip: reported not played');
same($results(), array('r-2:queued', 'r-2:played'), 'skipped clip: the winner is reported played');
check($S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, 'skipped clip: the plugin still knows where the show resumes');

// Anything wrong with the clip leaves the winner to play alone.
foreach (array('the download fails' => null, 'the file is not the one promised' => 'junk', 'the file is far too big' => str_repeat('x', 2000000)) as $label => $bytes) {
    $say->bytes = $bytes;
    $say->sha = strlen((string) $bytes) > 1000 ? hash('sha256', $bytes) : null; // the big one is exactly what was promised
    $sayClaim('Ghost.fseq');
    same($commands, array(array('Show', 9)), "alone: $label");
    check(!isset($body('/api/relay/vote/claim')['shoutoutReady']), "alone: the claim offers nothing when $label");
}
$say->bytes = $clip;
$say->sha = null;
$sayClaim('Ghost.fseq', array('shoutout' => array('id' => '99999999-2222-4333-8444-555555555555')));
same($commands, array(array('Show', 9)), 'alone: a clip the player does not have');
$sayClaim('Ghost.fseq', array('intro' => array('songId' => 'i', 'lorName' => 'Intro - Ghost.fseq')));
same($commands, array(array('Show', 8)), 'intro: a winner with its own intro keeps it');
same($sayResults(), array("$sayId:not_played"), 'intro: the shout-out is reported not played');
foreach (array('../../evil', 'x', 5, null) as $bad) {
    $say->fetched = array();
    intro_fresh($S, $votes, $commands, $t);
    $say->offer = array('id' => $bad, 'sha256' => hash('sha256', $clip));
    $cur->status = iv($carol[0], $carol[1], 1, 200, 1);
    lh_tick($S, $t++, $sayIo);
    same($say->fetched, array(), 'ignored: a clip id that is not one, ' . json_encode($bad));
}
$vc->commandOk = false;
$sayClaim('Ghost.fseq');
same($commands, array(array($sayList, 1, 5), array('Show', 9)), 'refused: the winner is tried alone');
same($sayResults(), array("$sayId:not_played"), 'refused: the shout-out is reported not played');
$vc->commandOk = true;

// The same shout-out handed out again later is not played again, even after a restart.
$sayClaim('Ghost.fseq');
$S = lh_new_state();
$votes = $commands = array();
@unlink(lh_file('handoff.json'));
$cur->status = iv($carol[0], $carol[1], 1, 200, 1);
lh_tick($S, $t += 1000, $sayIo);
$cur->status = iv($carol[0], $carol[1], 185, 20, 1);
lh_tick($S, ++$t, $sayIo);
same($commands, array(array('Show', 9)), 'again: a shout-out plays once');

// The poller restarts before the clip, during it, and during the winner. Nothing is inserted twice.
foreach (array('before the clip' => 0, 'during the clip' => 1, 'during the winner' => 2) as $label => $when) {
    $sayClaim('Ghost.fseq');
    foreach (array($cur->status, $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1), $inSay('Ghost.fseq', null, 1, 100, 2)) as $i => $st) {
        $cur->status = $st;
        if ($i === $when) $S = lh_new_state();
        lh_tick($S, $t++, $sayIo);
        lh_tick($S, $t++, $sayIo);
    }
    same($commands, array(array($sayList, 1, 5)), "restart $label: one insert");
    same(array_values(array_unique($results())), array('r-2:queued', 'r-2:played'), "restart $label: the winner is reported played");
    check($S['vote']['inWinner'] === true && $S['vote']['showPos'] === 1, "restart $label: the plugin still knows where the show resumes");
    same(end($posts)['body']['showName'] ?? null, 'Show', "restart $label: the show keeps its name");
}

// The owner picks the lights. $glowNow is what the last claim left on the player.
$glowNow = function ($frame = 0) use ($lit) { return $lit(lh_test_light(lh_media_dir() . '/sequences/lighthunt-glow.fseq') ?: str_repeat("\0", 28 + 400 * 48), $frame); };
$keys = function () { return array_column(lh_shout_choices()['lights'], 'key', 'name'); };
$force = function ($picks) { lh_write_json('shoutout-lights.json', array('picks' => $picks)); }; // past the page's own checks
$tree = array_fill_keys(array_merge(range(11, 99), range(102, 160)), 60); // the jaw motor at 100 stays out of it
$pixels = $tree + array_fill_keys(range(386, 400), 60);
same(array_map(function ($l) { return array($l['name'], $l['pixels'], $l['on']); }, lh_shout_choices()['lights']),
    array(array('Mega_Tree', 50, false), array('Matrix', 225, false)), 'pick: the page lists only strings of 25 or more color pixels, all off');
same(lh_shout_choose(array($keys()['Mega_Tree']), lh_shout_seen())['ok'], true, 'pick: a light is saved');
$sayClaim('Ghost.fseq');
same(array($glowNow(), $glowNow(47)), array($tree, $tree), 'pick: only the ticked light glows, from the first frame to the last');
lh_shout_choose(array_values($keys()), lh_shout_seen());
$sayClaim('Ghost.fseq');
same($glowNow(), $pixels, 'pick: both glow');
// Nothing else can be saved, and nothing else glows even with its key in the file.
$flame = '4/1/Flame';
foreach (array('a flame' => array($flame), 'a light and a flame' => array($keys()['Matrix'], $flame), 'no list' => null, 'a word' => 'Matrix', 'a list in a list' => array(array($keys()['Matrix'])), 'a null' => array(null)) as $label => $bad) {
    same(lh_shout_choose($bad, lh_shout_seen())['ok'], false, "pick: refused, $label");
}
same(array_column(lh_shout_choices()['lights'], 'on'), array(true, true), 'pick: a refused save changes nothing');
$every = array_map(function ($p) { return $p['ChannelCount'] . '/' . ($p['ChannelCountPerNode'] ?? '') . '/' . $p['Name']; }, $props);
$force($every);
$sayClaim('Ghost.fseq');
same($glowNow(), $pixels, 'glow: only strings of 25 or more color pixels, never a flame, a motor, a flood or a prop we can\'t place');
$force(array(null, '', 0, true, array(), $keys()['Mega_Tree']));
$sayClaim('Ghost.fseq');
same($glowNow(), $tree, 'dark: a real tick among junk lights that one light and no more');
foreach (array('a word' => 'all', 'numbers' => array(1, 2), 'nulls' => array(null, null)) as $label => $junk) {
    $force($junk);
    $sayClaim('Ghost.fseq');
    same($glowNow(), array(), "dark: ticks that make no sense, $label");
}
// The glow is written when the song starts. A light ticked or unticked during the song still counts.
foreach (array(array(array('Mega_Tree', 'Matrix'), array('Matrix')), array(array(), array('Mega_Tree'))) as $i => $change) {
    $pick = function ($names) use ($keys) { return lh_shout_choose(array_values(array_intersect_key($keys(), array_flip($names))), lh_shout_seen()); };
    $pick($change[0]);
    $sayClaim('Ghost.fseq'); // makes the file as the old ticks want it
    intro_fresh($S, $votes, $commands, $t);
    unlink(lh_file('shoutout.json'));
    unlink(lh_media_dir() . '/sequences/lighthunt-glow.fseq');
    $cur->status = iv($carol[0], $carol[1], 1, 200, 1);
    lh_tick($S, $t++, $sayIo);
    check(is_file(lh_media_dir() . '/sequences/lighthunt-glow.fseq'), 'pick: the light file is written early in the song, not in its last seconds');
    $before = $glowNow();
    $pick($change[1]);
    $cur->status = iv($carol[0], $carol[1], 185, 20, 1);
    lh_tick($S, $t++, $sayIo);
    same(array($before == $glowNow(), $glowNow(), count($commands)), array(false, $i ? $tree : array_fill_keys(range(386, 400), 60), 1), "pick: a change during the song counts ($i)");
}
// Two props on the same channels: one of them unticked keeps those channels dark.
$putProps(array_merge($props, array(array('Name' => 'Topper', 'xLights' => true, 'StartChannel' => 131, 'ChannelCount' => 75, 'ChannelCountPerNode' => 3))));
$pick(array('Mega_Tree'));
$sayClaim('Ghost.fseq');
same(array_keys($glowNow()), array_merge(range(11, 99), range(102, 130)), 'pick: an unticked prop stays dark inside a ticked one');
same(array_column(lh_shout_choices()['others'], 'name'), array('Skull_Jaw', 'Flood', 'No_Node_Size'), 'pick: the page hears of a prop inside a light that can never glow');
// Numbers saved as text still say where a motor is.
$putProps(array($props[1], array('StartChannel' => '100', 'ChannelCount' => '2') + $props[2]));
$sayClaim('Ghost.fseq');
same($glowNow(), $tree, 'pick: a motor whose channels are saved as text stays still');
// An overlay that is not a string of channels, and numbers no show has.
$putProps(array($props[1], array('Type' => 'FB', 'Name' => 'Screen', 'StartChannel' => 201) + $props[1], array('ChannelCount' => '1e20', 'StartChannel' => 130) + $props[2], array('StartChannel' => 9e18) + $props[2]));
$sayClaim('Ghost.fseq');
same(array(array_keys($glowNow()), array_column(lh_shout_choices()['lights'], 'name')), array(range(11, 129), array('Mega_Tree')), 'pick: only real channels, and a count past the end reaches the end');
// An upload that lands while the light file is made: every read of the list after the first finds half a file.
$putProps($props);
class LhOnce { // stands in for the media folder, where the list reads well once
    public static $reads = 0; public static $dir; public $context; private $h;
    function stream_open($path, $mode) {
        $real = self::$dir . substr($path, strlen('lhonce://media'));
        if (substr($path, -19) === 'model-overlays.json' && ++self::$reads > 1) $real = 'data:,{"models":[';
        return (bool) ($this->h = @fopen($real, $mode));
    }
    function stream_read($n) { return fread($this->h, $n); }
    function stream_eof() { return feof($this->h); }
    function stream_stat() { return fstat($this->h); }
}
LhOnce::$dir = lh_media_dir();
stream_wrapper_register('lhonce', 'LhOnce');
putenv('FPP_MEDIA_DIR=lhonce://media');
$frame = LightHunt\lh_shout_lights(400);
putenv('FPP_MEDIA_DIR=' . LhOnce::$dir);
same(array(LhOnce::$reads, $lit(str_repeat("\0", 28) . $frame)), array(1, $tree), 'upload: the list is read once, so half a file can never leave a motor lit');
// The song's own light file goes away during the song. The clip still brings its light file, as wide as that song was.
foreach (array('gone' => null, 'empty' => '') as $label => $left) {
    intro_fresh($S, $votes, $commands, $t);
    @unlink(lh_file('shoutout.json'));
    $cur->status = iv($carol[0], $carol[1], 1, 200, 1);
    lh_tick($S, $t++, $sayIo);
    unlink(lh_media_dir() . '/sequences/Carol of the Bells.fseq');
    if ($left !== null) file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', $left);
    $cur->status = iv($carol[0], $carol[1], 185, 20, 1);
    lh_tick($S, $t++, $sayIo);
    $list = json_decode((string) @file_get_contents(lh_media_dir() . "/playlists/$sayList.json"), true);
    same(array($list['mainPlaylist'][1]['type'] ?? null, $glowNow()), array('both', $tree), "upload: the song's file is $label at the end of the song");
    file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', $showLights);
}
// Two pages open. The older one can't switch a light back on.
$twice = lh_shout_seen(); // a page from before two saves that end where they began
$before = lh_shout_picks();
lh_shout_choose(array_values($keys()), lh_shout_seen());
lh_shout_choose($before, lh_shout_seen());
same(array(lh_shout_picks() === $before, lh_shout_choose(array_values($keys()), $twice)['ok']), array(true, false), 'page: refused after two saves, also when the ticks are the same again');
$old = lh_shout_seen();
$pick(array());
same(array(lh_shout_choose(array_values($keys()), $old)['ok'], lh_shout_choose(array_values($keys()), null)['ok'], array_column(lh_shout_choices()['lights'], 'on')), array(false, false, array(false, false)), 'page: an older page is refused');
$pick(array('Mega_Tree'));
// xLights uploads again. A prop that only moved keeps its tick. One with a new size or name has to be ticked again.
$putProps(array(array('StartChannel' => 201) + $props[1]));
$sayClaim('Ghost.fseq');
same(array(array_keys($glowNow()), lh_shout_choices()['gone']), array(range(201, 350), array()), 'upload: a tick follows a prop that moved');
foreach (array('bigger' => array('ChannelCount' => 153), 'other pixels' => array('ChannelCountPerNode' => 5), 'renamed' => array('Name' => 'Fogger')) as $label => $new) {
    $putProps(array($new + $props[1]));
    $sayClaim('Ghost.fseq');
    same(array($glowNow(), lh_shout_choices()['gone'], array_column(lh_shout_choices()['lights'], 'on')), array(array(), array('Mega_Tree'), array(false)), "upload: ticked again when it is $label");
}
same(lh_shout_choose(array($every[1]), lh_shout_seen())['ok'], false, 'upload: a page opened before it can\'t save the old prop');
$putProps($props);
// The card shows only for a show that has shout-outs, and an unpair clears the ticks for good.
require_once __DIR__ . '/../api.php';
$status = function () { return lighthuntfpppluginStatus()['shoutouts']; };
same($status(), true, 'page: listed for a show with shout-outs');
unlink(lh_file('shoutout-lights.json'));
$say->offer = null;
intro_fresh($S, $votes, $commands, $t);
$cur->status = iv($carol[0], $carol[1], 1, 200, 1);
lh_tick($S, $t++, $sayIo);
same(array($status(), lh_shout_choose(array(), lh_shout_seen())['ok']), array(false, false), 'page: nothing for a show without them, and nothing can be saved');
$offerNone = $sayIo;
$offerNone['vote'] = function ($path, $payload, $key) use ($sayIo) {
    $r = call_user_func($sayIo['vote'], $path, $payload, $key);
    if ($path === '/api/relay/vote/round') $r['json']['shoutout'] = array(); // {} from Light Hunt
    return $r;
};
$say->fetched = array();
intro_fresh($S, $votes, $commands, $t);
lh_tick($S, $t++, $offerNone);
same(array($status(), lh_read_json('shoutout-lights.json')['picks'], $say->fetched), array(true, array(), array()), 'page: listed from the first ballot, before anyone sends one, all off');
// Unpaired while the ballot was being asked for: the next pairing must not find a list.
unlink(lh_file('shoutout-lights.json'));
$kept = file_get_contents(lh_file('config.json'));
$unpairIo = $offerNone;
$unpairIo['vote'] = function ($path, $payload, $key) use ($offerNone) {
    if ($path === '/api/relay/vote/round') unlink(lh_file('config.json'));
    return call_user_func($offerNone['vote'], $path, $payload, $key);
};
intro_fresh($S, $votes, $commands, $t);
lh_tick($S, $t++, $unpairIo);
same($status(), false, 'page: an unpair during the ballot leaves no list behind');
file_put_contents(lh_file('config.json'), $kept);
intro_fresh($S, $votes, $commands, $t);
lh_tick($S, $t++, $offerNone);
$pick(array('Matrix'));
intro_fresh($S, $votes, $commands, $t);
lh_tick($S, $t++, $offerNone);
same(count(lh_read_json('shoutout-lights.json')['picks']), 1, 'page: later ballots keep the ticks');
$kept = array_map(function ($f) { return @file_get_contents(lh_file($f)); }, array('config.json' => 'config.json', 'voting.json' => 'voting.json'));
lighthuntfpppluginUnpair();
same(is_file(lh_file('shoutout-lights.json')), false, 'unpair: the ticks go with it');
lh_write_json('shoutout-lights.json', array('picks' => array('x')));
@unlink(lh_file('matrix.lock'));
mkdir(lh_file('matrix.lock')); // a lock nobody can open
lighthuntfpppluginUnpair();
same(is_file(lh_file('shoutout-lights.json')), false, 'unpair: also when the lock can not be opened');
rmdir(lh_file('matrix.lock'));
foreach (array_filter($kept, 'is_string') as $f => $was) file_put_contents(lh_file($f), $was);
$force($every); // from here on, every prop is ticked

// A light file that lists only some channels: after two compression blocks, channels 11 to 110 and 301 to 400. The glow
// reaches the last of them, so everything that song could have left on, and past it to the end of the last ticked prop.
$range = function ($from, $count) { return substr(pack('V', $from), 0, 3) . substr(pack('V', $count), 0, 3); };
file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', pack('a4vCCvVVCCCCCCVV', 'PSEQ', 60, 0, 2, 32, 200, 1, 25, 0, 1, 2, 2, 0, 1, 0)
    . str_repeat("\xFF", 16) . $range(10, 100) . $range(300, 100) . str_repeat("\x05", 60));
unlink(lh_media_dir() . '/sequences/lighthunt-glow.fseq');
$sayClaim('Ghost.fseq');
$glow = lh_test_light(lh_media_dir() . '/sequences/lighthunt-glow.fseq') ?: str_repeat("\0", 428);
same(array(strlen($glow), $lit($glow)), array(28 + 1285 * 48, $pixels), 'glow: as wide as the last ticked prop, past a light file that skips channels');
// One we can't read, or one that was cut short, means no light file, so no clip: a sound alone could leave a light on.
foreach (array('not a light file at all, but long enough', substr((string) file_get_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq'), 0, 54)) as $i => $junk) {
    file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', $junk);
    $sayClaim('Ghost.fseq');
    same(array($commands, isset($body('/api/relay/vote/claim')['shoutoutReady'])), array(array(array('Show', 9)), false), "no light file: no clip, the winner plays alone ($i)");
}
file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', $showLights);

// With no props we can call pixels, the lights go dark for the clip, whatever was ticked. FPP sends nothing at all with sound
// only, which would leave a flame or a motor as the last song left it.
foreach (array('only a flame' => array($props[0]), 'a bank of moving heads' => array(array('ChannelCount' => 120, 'Name' => 'Flame') + $props[0]), 'no node size' => array($props[4]), 'made by hand' => array($props[5]), 'too few pixels' => array($props[3]),
    'nothing listed' => array(), 'a start that makes no sense' => array(array('StartChannel' => 0) + $props[1]),
    'junk' => array('x', null, array('StartChannel' => 'a') + $props[1])) as $label => $models) {
    $putProps($models);
    $force(array_merge($every, array('120/1/Flame')));
    $sayClaim('Ghost.fseq');
    $list = json_decode((string) @file_get_contents(lh_media_dir() . "/playlists/$sayList.json"), true);
    same(array($list['mainPlaylist'][1]['type'] ?? null, $lit(lh_test_light(lh_media_dir() . '/sequences/lighthunt-glow.fseq'), 20)), array('both', array()), "dark: $label");
}
// Past the song's last channel, a ticked prop still glows: the file is made wide enough, up to the most a player can have.
$putProps(array(array('StartChannel' => 401) + $props[1]));
$force($every);
$sayClaim('Ghost.fseq');
$glow = lh_test_light(lh_media_dir() . '/sequences/lighthunt-glow.fseq');
same(array(strlen($glow), trim(substr($glow, 28, 400), "\0"), substr($glow, 28 + 400, 150)), array(28 + 550 * 48, '', str_repeat(chr(60), 150)), 'glow: reaches a ticked prop past the end of the song');
same(LightHunt\lh_shout_reach(1, array(), array()), 64, 'glow: never so narrow that FPP 7 to 9 cut the file off');
same(LightHunt\lh_shout_reach(400, array(array('StartChannel' => 999990) + $props[1]), array()), 1000000, 'glow: never wider than a player can have');
// A flood, a DMX fixture or a prop made by hand can have 3 channels per node too. Inside a pixel prop's channels, it stays at 0.
$putProps(array($props[1], array('Name' => 'Fixture', 'xLights' => true, 'StartChannel' => 50, 'ChannelCount' => 3, 'ChannelCountPerNode' => 3),
    array('Name' => 'By_Hand', 'StartChannel' => 90, 'ChannelCount' => 90, 'ChannelCountPerNode' => 3)));
$force(array_merge($every, array('3/3/Fixture', '90/3/By_Hand')));
$sayClaim('Ghost.fseq');
$on = $lit(lh_test_light(lh_media_dir() . '/sequences/lighthunt-glow.fseq'));
check(isset($on[49], $on[53], $on[89]) && !isset($on[50]) && !isset($on[52]) && !isset($on[90]), 'glow: never on something small or unknown inside a pixel prop');

unlink(lh_media_dir() . '/config/model-overlays.json');
$sayClaim('Ghost.fseq');
$list = json_decode((string) @file_get_contents(lh_media_dir() . "/playlists/$sayList.json"), true);
same($list['mainPlaylist'][1]['type'] ?? null, 'both', 'dark: no list of props at all');
$putProps($props);

// From the review: each of these failed once.
foreach (array('Ghost.fseq', null) as $winner) {
    $sayClaim($winner);
    $S = lh_new_state();
    lh_tick($S, $t++, $sayIo);
    same($sayFiles(), array($sayMedia, "$sayList.json"), 'restart: the files stay, because FPP opens them only when the song ends');
}
// A pause in the last seconds, nobody voted: resuming is not a new song.
$sayClaim(null);
$cur->status['status_name'] = 'paused';
lh_tick($S, $t++, $sayIo);
$cur->status['status_name'] = 'playing';
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same($sayResults(), array(), 'pause: no result before the clip had its turn');
// The show stops first: no 1 second polls all night.
$cur->status = fixture('idle');
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same(array(lh_poll_seconds($S, $t), $sayResults()), array(5, array("$sayId:not_played")), 'stopped: the wait is over at once');
// A, then B, then A handed out again.
$id2 = '22222222-2222-4333-8444-555555555555';
$sayClaim(null);
$commands = array();
foreach (array($id2, $sayId) as $id) {
    $say->offer = array('id' => $id, 'sha256' => hash('sha256', $clip));
    $vc->claim['json'] = array('status' => 'no_votes', 'shoutout' => array('id' => $id));
    foreach (array(iv('Tree Twinkle.fseq', null, 1, 200, 3), iv($carol[0], $carol[1], 1, 200, 1), iv($carol[0], $carol[1], 185, 15, 1)) as $cur->status) lh_tick($S, $t += 5, $sayIo);
}
same(array_column($commands, 0), array("lighthunt-say-$id2"), 'again: not after another one either');
// Light Hunt can't take shout-out results: song results still go out.
$sayClaim('Ghost.fseq');
$badIo = $sayIo;
$badIo['vote'] = function ($path, $payload, $key) use ($sayIo) {
    $r = call_user_func($sayIo['vote'], $path, $payload, $key);
    return $path === '/api/relay/shoutout/result' ? array('code' => 500, 'json' => null, 'retryAfter' => null) : $r;
};
foreach (array($inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1), $inSay('Ghost.fseq', null, 1, 200, 2), $inSay('Ghost.fseq', null, 6, 195, 2), $inSay('Ghost.fseq', null, 11, 190, 2)) as $cur->status) lh_tick($S, $t += 5, $badIo);
same($results(), array('r-2:queued', 'r-2:played'), 'results: a shout-out result that fails holds up no song');
// For one poll the player can show the new song with the clip's clock. The song still gets its ballot.
$sayClaim('Ghost.fseq');
$votes = array();
foreach (array($inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1), $inSay('Ghost.fseq', null, 0, 1, 2), $inSay('Ghost.fseq', null, 5, 200, 2)) as $cur->status) lh_tick($S, $t++, $sayIo);
check(in_array('/api/relay/vote/round', vote_paths($votes), true), 'ballot: a stale clock after the clip does not cost the song its ballot');
// The same song wins again right after the clip: visitors see it start over within two polls, not after 20 seconds.
$plFile->merged = $plFile->raw = array('leadIn' => array(), 'leadOut' => array(), 'mainPlaylist' => array_merge($introPl['mainPlaylist'], array(pl_entry('sequence', 'Closer.fseq'))));
$sayClaim('Carol of the Bells.fseq');
$sent = count($posts);
foreach (array($inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1), $inSay($carol[0], $carol[1], 0, 200, 2), $inSay($carol[0], $carol[1], 1, 199, 2)) as $cur->status) lh_tick($S, $t++, $sayIo);
same(count($posts) - $sent, 1, 'same song: the restart is reported');
$plFile->merged = $plFile->raw = $introPl;

// From the second review.
// A clip belongs to the song it was offered for. The next song does not call it ready, and a swept file is not ready either.
$sayClaim('Ghost.fseq', array('shoutout' => null));
$say->offer = null;
$votes = array();
foreach (array(iv('Tree Twinkle.fseq', null, 1, 200, 3), iv('Tree Twinkle.fseq', null, 185, 15, 3)) as $cur->status) lh_tick($S, $t += 5, $sayIo);
check(!isset($body('/api/relay/vote/claim')['shoutoutReady']), 'ready: only for the song it was offered for');
$sayClaim('Ghost.fseq', array('shoutout' => null));
$votes = array();
$S['vote']['claimed'] = false; // the same song, asked again after its clip was swept
$S['vote']['shout'] = array('id' => $sayId, 'media' => $sayMedia, 'channels' => 400);
$later();
lh_tick($S, $t, $sayIo);
check($body('/api/relay/vote/claim') !== null && !isset($body('/api/relay/vote/claim')['shoutoutReady']), 'ready: not when the file is gone');
// The poller starts while a clip plays that it knows nothing about, and the player still shows the last song's clock.
$sayClaim(null);
$S = lh_new_state();
$votes = array();
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 200, 1, 1);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
check(!in_array('/api/relay/vote/round', vote_paths($votes), true), 'ballot: never for a clip');
// While the clip plays, automatic announcements keep quiet, as they do for an intro.
same(lh_read_json('status.json')['intro'], true, 'announcements: quiet while a clip plays');
// Nobody voted, so only the clip waits. Announcements hold off for that too, or one could talk over it.
$sayClaim(null);
same(array(lh_read_json('status.json')['voting'], lh_read_json('status.json')['shoutout']), array('closed', true), 'announcements: quiet while a clip waits and nobody voted');
$sayFresh = array('result' => 'ok', 'signUntil' => 30, 'signDisplay' => 7, 'state' => 'playing', 'voting' => 'closed');
same(array(LightHunt\lh_voice_fresh($sayFresh, array('displayId' => 7), 5, 'welcome'), LightHunt\lh_voice_fresh($sayFresh + array('shoutout' => true), array('displayId' => 7), 5, 'welcome')),
    array(true, false), 'announcements: the timer waits for a clip');
// Results of shout-outs are sent once. Twenty that fail do not push a song's result out or make it wait.
$sayClaim('Ghost.fseq');
for ($i = 0; $i < 20; $i++) LightHunt\lh_shout_owe($S['vote'], "x$i", 'played', $t);
foreach (array($inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1), $inSay('Ghost.fseq', null, 1, 200, 2), $inSay('Ghost.fseq', null, 6, 195, 2)) as $cur->status) lh_tick($S, $t += 5, $badIo);
same(array($results(), $S['vote']['results']), array(array('r-2:queued', 'r-2:played'), array()), 'results: failed shout-out results are dropped');
// The player can name the glow before the clip. That is still one item, and never a song.
$sayClaim('Ghost.fseq');
$sent = count($posts);
foreach (array($inSay('lighthunt-glow.fseq', null, 0, 2, 1), $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1)) as $cur->status) lh_tick($S, $t++, $sayIo);
same(count($posts), $sent, 'glow first: not reported as a song');
$cur->status = $inSay('Ghost.fseq', null, 1, 100, 2);
lh_tick($S, $t++, $sayIo);
lh_tick($S, $t++, $sayIo);
same(array($sayResults(), $results()), array(array("$sayId:played"), array('r-2:queued', 'r-2:played')), 'glow first: the clip and the winner are both reported played');
$say->offer = null;

// The name on the owner's sign. Asked for only while the owner has it there, shown while the clip plays, then gone.
$sign = array('width' => 128, 'height' => 32, 'layout' => 'text', 'station' => '99.7', 'displayId' => 7, 'displayName' => 'Test', 'mode' => 'enable');
$named = array('shoutout' => array('id' => $sayId, 'name' => 'Emma'));
foreach (array('no sign' => null, 'sign without names' => array('messages' => array('now')) + $sign,
    'sign switched off' => array('messages' => array('shoutout'), 'mode' => '') + $sign) as $label => $cfg) {
    $cfg === null ? @unlink(lh_file('matrix.json')) : lh_write_json('matrix.json', $cfg);
    $sayClaim('Ghost.fseq');
    same(array(isset($body('/api/relay/vote/claim')['shoutoutReady']), isset($body('/api/relay/vote/claim')['shoutoutName'])), array(true, false), "sign: the name is not asked for with $label");
}
$cfg = array('messages' => array('now', 'shoutout')) + $sign;
lh_write_json('matrix.json', $cfg);
$onSign = function ($at) use (&$cfg) {
    $doc = lh_read_json('status.json');
    $scene = LightHunt\lh_sign_scene($cfg, array('signUntil' => $at + 30, 'signDisplay' => 7, 'show' => array()) + $doc, $at);
    return $scene['kind'] . ':' . ($scene['title'] ?? '');
};
$sayClaim('Ghost.fseq', $named);
same($body('/api/relay/vote/claim')['shoutoutName'] ?? null, true, 'sign: the name is asked for when the owner shows it');
$ends = $t - 1 + 20; // the last poll said 20 seconds are left
check($onSign($ends - 1) !== 'shoutout:Emma' && $onSign($ends) === 'shoutout:Emma', 'sign: the name comes on when the song ends, without waiting to hear the clip');
$cfg['messages'] = array('now');
check($onSign($ends) !== 'shoutout:Emma', 'sign: unticked during the song, the name stays off');
$cfg['messages'] = array('now', 'shoutout');
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1);
lh_tick($S, $t++, $sayIo);
same(array($onSign($t), lh_poll_seconds($S, $t)), array('shoutout:Emma', 1), 'sign: the name stays while the clip plays, with 1 second polls');
$cur->status = $inSay('Ghost.fseq', null, 1, 100, 2);
lh_tick($S, $t++, $sayIo);
same(array(lh_read_json('status.json')['shoutName'], lh_poll_seconds($S, $t)), array(null, 5), 'sign: the next song takes the name off');
$sayClaim('Ghost.fseq', $named);
$cur->status = iv('Tree Twinkle.fseq', null, 1, 200, 3); // the owner starts something else, so the clip never plays
lh_tick($S, $t++, $sayIo);
same(lh_read_json('status.json')['shoutName'], null, 'sign: no name for a clip that never played');
// A slow connection holds the poller up while the next song starts. The sign takes the name off by itself, when the clip is over.
$wav = 'RIFF' . pack('V', 0) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', 64000) . str_repeat("\0", 64000); // 4 seconds
$say->bytes = $wav;
$say->sha = hash('sha256', $wav);
$sayClaim('Ghost.fseq', $named);
$ends = $t - 1 + 20;
same(array($onSign($ends), $onSign($ends + 4), $onSign($ends + 5) === 'shoutout:Emma'), array('shoutout:Emma', 'shoutout:Emma', false), 'sign: the name comes off by itself when the clip is over');
$t = $ends + 1;
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 2, 1);
lh_tick($S, $t, $sayIo);
same(array($onSign($t), $onSign($ends + 5) === 'shoutout:Emma'), array('shoutout:Emma', false), 'sign: hearing the clip late does not keep the name on longer');
$t = $ends + 6;
lh_tick($S, $t++, $sayIo);
same(array(lh_read_json('status.json')['shoutName'], lh_poll_seconds($S, $t)), array(null, 5), 'sign: and the 1 second polls end with it, even with no next song');
$say->bytes = $clip;
$say->sha = null;
// The sign can't show a name now, so the name is not asked for.
foreach (array('a QR layout' => array('layout' => 'qr'), 'a station layout' => array('layout' => 'fm'), 'a 15 second test' => array('mode' => 'test'),
    'a panel too low for a second line' => array('height' => 12),
    'a blackout' => array('darkStart' => LightHunt\lh_show_time(time() - 3600, LightHunt\lh_show_zone()), 'darkEnd' => LightHunt\lh_show_time(time() + 3600, LightHunt\lh_show_zone())),
    'a damaged file' => array('messages' => 'shoutout', 'layout' => 'x')) as $label => $change) {
    lh_write_json('matrix.json', $change + $cfg);
    $sayClaim('Ghost.fseq');
    same(array($body('/api/relay/vote/claim')['shoutoutReady'] ?? null, isset($body('/api/relay/vote/claim')['shoutoutName'])), array($sayId, false), "sign: the name is not asked for with $label");
}
lh_write_json('matrix.json', $cfg);
foreach (array('Emma 5', '', 'A name too long', "Em\nma", array('x'), '<b>') as $bad) {
    $sayClaim('Ghost.fseq', array('shoutout' => array('id' => $sayId, 'name' => $bad)));
    same(array(lh_read_json('status.json')['shoutName'], count($commands)), array(null, 1), 'sign: a name that is not one is left off, and the clip still plays');
}
// Whole or not at all, in every panel size and layout the page offers.
foreach (array(array(64, 16), array(64, 32), array(64, 64), array(128, 32)) as $size) {
    foreach (array('split', 'text', 'qr', 'fm') as $layout) {
        foreach (array('Emma', 'Christopher', "D'Angelo", 'Wwwwwwwwwwwwww') as $name) {
            $lines = LightHunt\lh_sign_frame(array('width' => $size[0], 'height' => $size[1], 'layout' => $layout) + $sign, array('kind' => 'shoutout', 'title' => $name))['lines'];
            foreach ($lines as $line) {
                check(in_array($line, array('SHOUT-OUT', 'HELLO', 'TUNE TO', 'TUNE', '99.7 FM', '99.7', strtoupper($name)), true), "sign: $name on {$size[0]} by {$size[1]} $layout shows \"$line\"");
            }
        }
    }
}
same(LightHunt\lh_sign_frame($cfg, array('kind' => 'shoutout', 'title' => 'Emma'))['lines'], array('SHOUT-OUT', 'EMMA', '99.7 FM'), 'sign: what a 128 by 32 panel shows');
@unlink(lh_file('matrix.json'));

// "Only count my show" switches voting off, and a shout-out rides on voting: no round, no download, no insert.
lh_write_json('stats.json', array('enabled' => true));
$sayClaim('Ghost.fseq');
same(array($votes, $say->fetched, $commands, $sayFiles()), array(array(), array(), array(), array()), 'stats only: no ballot, so no clip is fetched or played');
@unlink(lh_file('stats.json'));
// Switched on while FPP already holds a clip: it is dropped here, and the clip never goes out as a song.
$sayClaim('Ghost.fseq');
check($S['vote']['say'] !== null, 'stats only: a clip is waiting');
lh_write_json('stats.json', array('enabled' => true));
$n = count($posts);
$cur->status = $inSay('lighthunt-glow.fseq', $sayMedia, 1, 5, 1);
lh_tick($S, $t++, $sayIo);
$sentNames = array_filter(array_slice($posts, $n), function ($p) { return isset($p['body']['name']) || isset($p['body']['mediaFilename']); });
same(array($S['vote']['say'], count($commands), $sentNames), array(null, 1, array()), 'stats only: the waiting clip is dropped and never reported');
@unlink(lh_file('stats.json'));

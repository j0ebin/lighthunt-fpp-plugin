<?php
// Talking faces. Runs after shoutout.php and uses its show, props and helpers.
use function LightHunt\{lh_file, lh_fseq_info, lh_fseq_write, lh_media_dir, lh_read_json, lh_shout_choose, lh_shout_seen, lh_talk_choices, lh_talk_choose,
    lh_talk_kind, lh_talk_seen, lh_talk_test, lh_talk_track, lh_tick, lh_write_json};

/** A clip $ms long, 2000 bytes a second, with $chunk (an array, or raw text) as its mouth track. */
$wavOf = function ($chunk, $ms = 4500) {
    $data = str_repeat("\0", 2 * $ms);
    $body = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 1000, 2000, 2, 16) . 'data' . pack('V', strlen($data)) . $data;
    if ($chunk !== null) {
        $json = is_string($chunk) ? $chunk : json_encode($chunk);
        $json .= strlen($json) % 2 ? ' ' : '';
        $body .= 'LHmt' . pack('V', strlen($json)) . $json;
    }
    return 'RIFF' . pack('V', strlen($body)) . $body;
};
$talk = array('v' => 1, 'phrase' => 'merry', 'paced' => true, 'ms' => 4500,
    'mouth' => array(array(400, 'etc'), array(475, 'AI'), array(900, 'rest'), array(2500, 'MBP'), array(2600, 'U'), array(2700, 'O'), array(3000, 'rest')));

// The track, and everything that is not one.
$tmpWav = lh_media_dir() . '/music/lh-track-test.wav';
$trackOf = function ($bytes) use ($tmpWav) { file_put_contents($tmpWav, $bytes); return lh_talk_track($tmpWav); };
same($trackOf($wavOf($talk)), array('phrase' => 'merry', 'paced' => true, 'ms' => 4500, 'mouth' => $talk['mouth']), 'track: read from its chunk');
$good = $wavOf($talk);
foreach (array('no chunk' => $wavOf(null), 'bad JSON' => $wavOf('{"v":1,'), 'an unknown version' => $wavOf(array('v' => 2) + $talk),
    'an unknown phrase' => $wavOf(array('phrase' => '../x') + $talk), 'an unknown shape' => $wavOf(array('mouth' => array(array(0, 'ZZ'), array(9, 'rest'))) + $talk),
    'times out of order' => $wavOf(array('mouth' => array(array(500, 'AI'), array(400, 'rest'))) + $talk), 'no rest at the end' => $wavOf(array('mouth' => array(array(0, 'AI'), array(9, 'O'))) + $talk),
    'one mark' => $wavOf(array('mouth' => array(array(0, 'rest'))) + $talk), 'far too big' => $wavOf(array('x' => str_repeat('x', 9000)) + $talk),
    'a chunk longer than the file' => substr($good, 0, -4), 'a data size past the end' => substr_replace($good, pack('V', 0x7fffffff), 40, 4),
    'not a WAV' => 'RIFF junk', 'empty' => '') as $label => $bytes) {
    same($trackOf($bytes), null, "track: none with $label");
}
unlink($tmpWav);

// A face with 25 pixels in GRB order at channel 201, one with 4 channels a pixel at 281, and a motor inside the first.
$faceProps = array($props[1],
    array('Name' => 'Singing_Tree', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 201, 'ChannelCount' => 75, 'ChannelCountPerNode' => 3),
    array('Name' => 'Bulb', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 281, 'ChannelCount' => 100, 'ChannelCountPerNode' => 4),
    array('Name' => 'Motor', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 246, 'ChannelCount' => 1, 'ChannelCountPerNode' => 1),
    array('Name' => 'Topper', 'xLights' => true, 'Type' => 'Channel', 'StartChannel' => 181, 'ChannelCount' => 75, 'ChannelCountPerNode' => 3));
$putProps($faceProps);
$tree = array('key' => '75/3/Singing_Tree', 'name' => 'Singing Tree', 'face' => 'Default', 'kind' => 'tree', 'on' => true, 'pixels' => 25, 'node' => 3, 'order' => 'GRB',
    'parts' => array('outline' => '0-3', 'eyesOpen' => '4-5', 'eyesClosed' => '6', 'mouth' => array('rest' => '7-8', 'AI' => '9-12', 'etc' => '13-14', 'O' => '15')),
    'colors' => array('outline' => '#102030', 'eyes' => '#405060', 'mouth' => '#708090'));
$bulb = array('key' => '100/4/Bulb', 'name' => 'Bulb', 'kind' => 'bulb', 'pixels' => 25, 'node' => 4, 'order' => 'WRGB') + $tree;
$pick = function ($names) { $k = array_column(LightHunt\lh_shout_choices()['lights'], 'key', 'name'); return lh_shout_choose(array_values(array_intersect_key($k, array_flip($names))), lh_shout_seen()); };
@unlink(lh_file('talking-faces.json'));
$pick(array('Mega_Tree', 'Topper'));

// Saving. Nothing off the player's own list, and nothing out of shape.
$save = function ($faces, $offset = 0, $seen = null) { return lh_talk_choose($faces, $offset, $seen ?? lh_talk_seen()); };
foreach (array('a prop not on the list' => array('key' => '75/3/Flame'), 'the motor' => array('key' => '1/1/Motor'), 'more pixels than the prop' => array('pixels' => 26),
    'other bytes a pixel' => array('node' => 4), 'a kind of its own' => array('kind' => 'dragon'), 'a long name' => array('name' => str_repeat('n', 101)),
    'on as text' => array('on' => 'yes'), 'an order with two reds' => array('order' => 'RRB'), 'an order too long for the pixel' => array('order' => 'RGBW'),
    'a node past the end' => array('parts' => array('outline' => '0-25') + $tree['parts']), 'a range backwards' => array('parts' => array('eyesOpen' => '5-4') + $tree['parts']),
    'a shape of its own' => array('parts' => array('mouth' => array('ZZ' => '1')) + $tree['parts']), 'no mouth at all' => array('parts' => array('mouth' => array()) + $tree['parts']),
    'a colour word' => array('colors' => array('mouth' => 'red') + $tree['colors'])) as $label => $wrong) {
    same($save(array($wrong + $tree))['ok'], false, "save: refused, $label");
}
foreach (array('a mouth offset too far' => array(array($tree), 501), 'an offset as text' => array(array($tree), '0'), 'no list' => array(null, 0),
    '21 faces' => array(array_fill(0, 21, $tree), 0), 'a stale page' => array(array($tree), 0, 'old')) as $label => $args) {
    same($save(...$args)['ok'], false, "save: refused, $label");
}
check(!is_file(lh_file('talking-faces.json')), 'save: a refused save writes nothing');
$before = lh_talk_seen();
$answer = $save(array($tree));
same(array($answer['ok'], $answer['offsetMs'], $answer['faces'][0]['name'], isset($answer['faces'][0]['gone']), $answer['facesSeen'] !== $before, $answer['seen'] === lh_shout_seen()),
    array(true, 0, 'Singing Tree', false, true, true), 'save: saved, and the answer carries the new facesSeen');
same($save(array($tree), 0, $before)['ok'], false, 'save: a page from before that save is refused');

// 5 channels a pixel, two of them white: the one order with a letter twice.
$putProps(array(array('Name' => 'Five', 'StartChannel' => 1, 'ChannelCount' => 125, 'ChannelCountPerNode' => 5) + $faceProps[1]));
$five = array('key' => '125/5/Five', 'node' => 5, 'order' => 'RGBWW') + $tree;
same(array($save(array($five))['ok'], $save(array(array('order' => 'RRGBW') + $five))['ok']), array(true, false), 'save: RGBWW, and no other letter twice');
$putProps($faceProps);
$save(array($tree));

// One clip, byte by byte. 110 frames of 50 ms: 4.5 seconds of sound and one more.
$say->bytes = $wavOf($talk);
$say->sha = hash('sha256', $say->bytes);
$faceFile = lh_media_dir() . "/sequences/lighthunt-say-$sayId.fseq";
$played = function () use ($sayList) {
    $list = json_decode((string) @file_get_contents(lh_media_dir() . "/playlists/$sayList.json"), true);
    return array_column($list['mainPlaylist'] ?? array(), null, 'type')['both']['sequenceName'] ?? null;
};
// The glow as channel => value: the tree, and the topper up to where the face starts. The topper's own end (246 to 255) is past the
// motor and inside the face's block, so it is the face's.
$glowing = array_fill_keys(array_merge(range(11, 160), range(181, 200)), 60);
$faceAt = function ($start, $nodes, $closed, $bytes = null, $node = 3) use ($glowing) {
    $px = $bytes ?? array('outline' => array(0x20, 0x10, 0x30), 'eyes' => array(0x50, 0x40, 0x60), 'mouth' => array(0x80, 0x70, 0x90)); // green, red, blue
    $want = $glowing;
    for ($c = $start; $c < $start + 25 * $node; $c++) unset($want[$c]);
    foreach (array('outline' => range(0, 3), 'eyes' => $closed ? array(6) : array(4, 5), 'mouth' => $nodes) as $part => $list) {
        foreach ($list as $n) foreach ($px[$part] as $i => $v) if ($v) $want[$start + $n * $node + $i] = $v;
    }
    unset($want[246]); // the motor
    ksort($want);
    return $want;
};
$sayClaim('Ghost.fseq');
same(array($played(), $body('/api/relay/vote/claim')['shoutoutReady'] ?? null), array("lighthunt-say-$sayId.fseq", $sayId), 'talk: the clip plays with a light file of its own');
same($body('/api/relay/vote/round')['shoutoutFace'] ?? null, 'tree', 'talk: Light Hunt hears what will say it');
$info = lh_fseq_info($faceFile);
same(array($info['version'], $info['channels'], $info['frames'], $info['stepMs']), array(2, 400, 110, 50), 'talk: version 2, as wide as the song, a second past the sound');
$light = lh_test_light($faceFile);
$rest = array(7, 8);
foreach (array(0 => array($rest, false), 8 => array(array(13, 14), false), 10 => array(array(9, 10, 11, 12), false), 32 => array($rest, false), 33 => array($rest, true),
    35 => array($rest, true), 36 => array($rest, false), 50 => array($rest, false), 52 => array(array(13, 14), false), 55 => array(array(15), false), 109 => array($rest, false)) as $f => $w) {
    same($lit($light, $f), $faceAt(201, $w[0], $w[1]), "talk: frame $f"); // 50 is MBP, which this face has as rest; 52 is U, which it has as "etc"
}
same($lit($light, 55)[246] ?? 0, 0, 'talk: the mouth never moves the motor inside the face');

// 4 channels a pixel, and white stays off. The mouth moved 100 ms later.
$save(array($bulb), 100);
$sayClaim('Ghost.fseq');
$light = lh_test_light($faceFile);
$four = array('outline' => array(0, 0x10, 0x20, 0x30), 'eyes' => array(0, 0x40, 0x50, 0x60), 'mouth' => array(0, 0x70, 0x80, 0x90));
$bulbFrame = function ($nodes) use ($four) {
    $want = array_fill_keys(array_merge(range(11, 160), range(181, 200)), 60); // the tree is not ticked for glow: dark inside the topper
    foreach (array('outline' => range(0, 3), 'eyes' => array(4, 5), 'mouth' => $nodes) as $part => $list) {
        foreach ($list as $n) foreach ($four[$part] as $i => $v) if ($v) $want[281 + $n * 4 + $i] = $v;
    }
    ksort($want);
    return $want;
};
same(array($lit($light, 11), $lit($light, 12)), array($bulbFrame(array(13, 14)), $bulbFrame(array(9, 10, 11, 12))), 'talk: four channels a pixel, and the offset moves the mouth');
$save(array($tree), 100);
$sayClaim('Ghost.fseq');
$light = lh_test_light($faceFile);
same(array($lit($light, 34), $lit($light, 35), $lit($light, 37), $lit($light, 38)), array($faceAt(201, $rest, false), $faceAt(201, $rest, true), $faceAt(201, $rest, true), $faceAt(201, $rest, false)), 'talk: the blink moves with the mouth');

// The prop moved since the owner saved it: the face follows. Both save and play use the player's own list.
$save(array($tree));
$moved = $faceProps;
$moved[1]['StartChannel'] = 301;
unset($moved[2], $moved[3]);
$putProps(array_values($moved));
$sayClaim('Ghost.fseq');
$want = $faceAt(301, $rest, false);
$want += array_fill_keys(range(201, 255), 60); // where it was: only the topper now
ksort($want);
same($lit(lh_test_light($faceFile), 0), $want, 'moved: the face plays at its new start channel');

// Left the list, or changed size: never played, and the page says so.
foreach (array('gone from the list' => null, 'bigger' => array('ChannelCount' => 78), 'renamed' => array('Name' => 'Fogger')) as $label => $change) {
    $putProps($change === null ? array($props[1]) : array($props[1], $change + $faceProps[1]));
    $sayClaim('Ghost.fseq');
    same(array($played(), lh_talk_choices()['faces'][0]['gone'] ?? false, lh_talk_kind(), isset($body('/api/relay/vote/round')['shoutoutFace'])),
        array('lighthunt-glow.fseq', true, null, false), "gone: a prop $label is never played");
}
$putProps($faceProps);
$save(array(array('on' => false) + $tree));
$sayClaim('Ghost.fseq');
same($played(), 'lighthunt-glow.fseq', 'off: a face that is not ticked leaves the glow');
$save(array($tree));

// Prepared when the song starts, and written again at its end only when the owner changed something.
foreach (array('nothing' => null, 'a light unticked' => array('Mega_Tree')) as $label => $ticks) {
    intro_fresh($S, $votes, $commands, $t);
    @unlink(lh_file('shoutout.json'));
    $cur->status = iv($carol[0], $carol[1], 1, 200, 1);
    lh_tick($S, $t++, $sayIo);
    check(is_file($faceFile), 'reuse: the light file is made early in the song');
    file_put_contents($faceFile, 'marker');
    if ($ticks) $pick($ticks);
    $cur->status = iv($carol[0], $carol[1], 185, 20, 1);
    lh_tick($S, $t++, $sayIo);
    same(array(file_get_contents($faceFile) === 'marker', $played()), array(!$ticks, "lighthunt-say-$sayId.fseq"), "reuse: after $label changed");
}
$pick(array('Mega_Tree', 'Topper'));

// No mouth track: the glow, as before.
foreach (array('no chunk' => null, 'a broken chunk' => '{nope') as $label => $chunk) {
    $say->bytes = $wavOf($chunk);
    $say->sha = hash('sha256', $say->bytes);
    $sayClaim('Ghost.fseq');
    same(array($played(), $body('/api/relay/vote/claim')['shoutoutReady'] ?? null), array('lighthunt-glow.fseq', $sayId), "fallback: the glow with $label");
}
$say->bytes = $wavOf($talk);
$say->sha = hash('sha256', $say->bytes);

// A face, but the song's file can't be read: no clip at all.
file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', 'junk');
$sayClaim('Ghost.fseq');
same(array($commands, isset($body('/api/relay/vote/claim')['shoutoutReady'])), array(array(array('Show', 9)), false), 'no light file: no clip, even with a face');
file_put_contents(lh_media_dir() . '/sequences/Carol of the Bells.fseq', $showLights);

// The owner's own sequence comes first, for a paced clip only. We never write it or remove it.
$own = lh_media_dir() . '/sequences/LightHunt-Talk-merry.fseq';
lh_fseq_write($own, 400, 50, 2, function () { return str_repeat("\x01", 400); });
$ownBytes = file_get_contents($own);
$sayClaim('Ghost.fseq');
same($played(), 'LightHunt-Talk-merry.fseq', 'own: the owner\'s sequence plays');
same(lh_talk_choices()['own'], array(array('phrase' => 'merry', 'file' => 'LightHunt-Talk-merry.fseq')), 'own: the page hears of it');
$darkWide = function () { return lh_fseq_info(lh_media_dir() . '/sequences/lighthunt-dark.fseq')['channels']; };
lh_fseq_write($own, 900, 50, 2, function () { return str_repeat("\x01", 900); });
$sayClaim('Ghost.fseq');
same(array($played(), $darkWide()), array('LightHunt-Talk-merry.fseq', 900), 'own: the dark at the end reaches all the owner\'s sequence lit');
file_put_contents($own, $ownBytes);
$sayClaim('Ghost.fseq');
$sent = count($posts);
$cur->status = $inSay('LightHunt-Talk-merry.fseq', null, 0, 4, 1);
lh_tick($S, $t++, $sayIo);
same(count($posts), $sent, 'own: never reported as a song');
$later();
foreach (glob(lh_media_dir() . '/sequences/{lighthunt-say-,LightHunt-Talk-}*', GLOB_BRACE) as $f) touch($f, time() - 3600);
lh_tick($S, $t++, $sayIo);
same(array(file_get_contents($own) === $ownBytes, glob(lh_media_dir() . '/sequences/lighthunt-say-*')), array(true, array()), 'sweep: our light files go, the owner\'s sequence stays');
preg_match_all('/"\$MEDIADIR"(\S+)/', (string) file_get_contents(__DIR__ . '/../scripts/fpp_uninstall.sh'), $removed);
same(array_values(array_filter($removed[1], function ($p) { return fnmatch($p, '/sequences/LightHunt-Talk-merry.fseq'); })), array(), 'uninstall: nothing matches the owner\'s sequence');
check((bool) array_filter($removed[1], function ($p) use ($sayId) { return fnmatch($p, "/sequences/lighthunt-say-$sayId.fseq"); }), 'uninstall: our light files go');
$say->bytes = $wavOf(array('paced' => false) + $talk);
$say->sha = hash('sha256', $say->bytes);
$sayClaim('Ghost.fseq');
same($played(), "lighthunt-say-$sayId.fseq", 'own: not for a clip that is not paced');
$say->bytes = $wavOf($talk);
$say->sha = hash('sha256', $say->bytes);
file_put_contents($own, $showLights); // version 1
$sayClaim('Ghost.fseq');
same($played(), "lighthunt-say-$sayId.fseq", 'own: never a version 1 file');
unlink($own);

// The test button: the same way a visitor's clip goes, on an idle player only, lights off after.
$source = lh_media_dir() . '/talk-test-source.wav';
$started = array();
$testIo = array('status' => function () { return array('status_name' => 'idle'); }, 'start' => function ($name) use (&$started) { $started[] = $name; return true; });
same(lh_talk_test($source, $testIo)['ok'], false, 'test: a plain answer without the test clip');
file_put_contents($source, $wavOf($talk));
foreach (array('playing' => array('status_name' => 'playing'), 'no answer' => null) as $label => $st) {
    same(lh_talk_test($source, array('status' => function () use ($st) { return $st; }) + $testIo)['ok'], false, "test: refused, $label");
}
same($started, array(), 'test: nothing started');
// A schedule starts while the light file is being written: never stopped by the test.
$reads = 0;
same(array(lh_talk_test($source, array('status' => function () use (&$reads) { return array('status_name' => $reads++ ? 'playing' : 'idle'); }) + $testIo)['ok'], $started),
    array(false, array()), 'test: not started over a show that began meanwhile');
same(lh_talk_test($source, $testIo), array('ok' => true, 'ms' => 4500), 'test: started');
$list = json_decode((string) file_get_contents(lh_media_dir() . '/playlists/lighthunt-say-test.json'), true)['mainPlaylist'];
same(array($started, array_column($list, 'command'), $list[1]['sequenceName'], $list[1]['mediaName'], $list[2]['sequenceName'], count($list)),
    array(array('lighthunt-say-test'), array('All Lights Off', 'All Lights Off'), 'lighthunt-say-test.fseq', 'lighthunt-say-test.wav', 'lighthunt-dark.fseq', 4), 'test: the same rows as a visitor\'s clip');
same(lh_fseq_info(lh_media_dir() . '/sequences/lighthunt-say-test.fseq')['channels'], 380, 'test: as wide as the props reach');
// A player that lists no props can still test the owner's own sequence.
$putProps(array());
same(lh_talk_test($source, $testIo)['ok'], false, 'test: nothing to light');
lh_fseq_write($own, 900, 50, 2, function () { return str_repeat("\x01", 900); });
same(array(lh_talk_test($source, $testIo)['ok'], $darkWide()), array(true, 900), 'test: the owner\'s own sequence, with no props listed');
unlink($own);

// A face past the song's last channel (400): every light file reaches it.
$putProps(array($props[1], array('StartChannel' => 601) + $faceProps[1]));
$sayClaim('Ghost.fseq');
same(array($played(), lh_fseq_info($faceFile)['channels'], lh_fseq_info(lh_media_dir() . '/sequences/lighthunt-dark.fseq')['channels']),
    array("lighthunt-say-$sayId.fseq", 675, 675), 'wide: as wide as the face, the dark file too');
same(ord(lh_test_light($faceFile)[27 + 601]), 0x20, 'wide: the face is lit there');
// A million channels and 4.2 seconds fits.
check(104 * LightHunt\LH_SHOUT_MAX_CHANNELS <= LightHunt\LH_TALK_MAX_BYTES, 'wide: the biggest show has room');
// Past that no face can play: nobody is told one will, and the test does not pass on the glow.
$putProps(array($props[1], array('StartChannel' => 999950) + $faceProps[1]));
same(array(lh_talk_kind(), lh_talk_test($source, $testIo)['ok']), array(null, false), 'wide: a face past the last channel is not promised');

// No dark file, no clip: nothing else could clear the lights after it.
$putProps($faceProps);
$dark = lh_media_dir() . '/sequences/lighthunt-dark.fseq';
@unlink($dark);
mkdir($dark);
$sayClaim('Ghost.fseq');
same(array($commands, isset($body('/api/relay/vote/claim')['shoutoutReady'])), array(array(array('Show', 9)), false), 'dark: no file, no clip');
rmdir($dark);

// The prop is missing for a moment and the page saves anyway: a saved face stays, a new one must be on the list.
$putProps(array($props[1]));
$later1 = array('key' => '75/3/Fogger', 'name' => 'Fogger') + $tree;
same(array($save(array($tree), 50)['ok'], count(lh_read_json('talking-faces.json')['faces']), $save(array($tree, $later1))['ok']), array(true, 1, false), 'save: a gone face is kept');
$putProps($faceProps);
// One odd face nobody ticked does not block the rest; ticked, it is named.
$answer = $save(array($tree, array('on' => false, 'name' => 'Odd One', 'order' => 'RRB') + $tree));
same(array($answer['ok'], count(lh_read_json('talking-faces.json')['faces'])), array(true, 1), 'save: an odd unticked face is skipped');
check(strpos($save(array($tree, array('name' => 'Odd One', 'order' => 'RRB') + $tree))['error'] ?? '', 'Odd One') === 0, 'save: a ticked one is named');

// Unpairing takes the faces with the ticks.
$kept = array_map(function ($f) { return @file_get_contents(lh_file($f)); }, array('config.json' => 'config.json', 'voting.json' => 'voting.json'));
lighthuntfpppluginUnpair();
check(!is_file(lh_file('talking-faces.json')), 'unpair: the faces go');
same(lh_talk_choose(array(), 0, lh_talk_seen())['ok'], false, 'unpair: nothing can be saved');
foreach (array_filter($kept, 'is_string') as $f => $was) file_put_contents(lh_file($f), $was);
$say->bytes = $clip;
$say->sha = $say->offer = null;
$putProps($props);

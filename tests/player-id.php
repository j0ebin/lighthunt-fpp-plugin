<?php
// A player id that Falcon Player 10.5 changed itself is taken over once. A copied SD card is still caught.
// Run with: php tests/player-id.php
namespace LightHunt;

$media = sys_get_temp_dir() . '/lh-player-id-' . getmypid();
foreach (array('plugindata/lighthunt-fpp-plugin', 'logs') as $d) mkdir("$media/$d", 0775, true);
putenv('FPP_MEDIA_DIR=' . $media);
putenv('LIGHTHUNT_SHM_DIR=' . $media . '/none');
require_once __DIR__ . '/../lib/lighthunt.php';
$count = 0;
function same($got, $want, $what)
{
    global $count;
    $count++;
    if ($got !== $want) {
        fwrite(STDERR, "FAIL: $what\n  got  " . json_encode($got) . "\n  want " . json_encode($want) . "\n");
        exit(1);
    }
}
const KEY = 'lhr_kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

// The rule itself: saved id, new id, Falcon Player version => taken over?
foreach (array(
    array('M4-OLD', 'M4-NEW', '10.5', true, 'a board whose shipped id FPP 10.5 replaced'),
    array('M4-OLD', 'M5-NEW', '10.6', true, 'a board whose serial chip FPP can now read'),
    array('M4-OLD', 'M5-NEW', 'v10.5.1-2-gabc', true, 'a version as git names it'),
    array('M4-OLD', 'M4-NEW', '11.0', true, 'and later versions'),
    array('M4-OLD', 'M4-NEW', '10.4', false, 'FPP 10.4 changes no id, so this is a copied card'),
    array('M4-OLD', 'M4-NEW', '9.5', false, 'FPP 9 too'),
    array('M4-OLD', 'M4-NEW', '', false, 'no version, no guess'),
    array('M1-OLD', 'M1-NEW', '10.6', false, 'a copied card on a Pi'),
    array('M3-OLD', 'M3-NEW', '10.6', false, 'a copied card on a Pi with the other kind of id'),
    array('M1-OLD', 'M4-NEW', '10.6', false, 'a Pi\'s card in another board'),
    array('M4-OLD', 'M1-NEW', '10.6', false, 'a board\'s card in a Pi'),
    array('M5-OLD', 'M5-NEW', '10.6', false, 'an id FPP 10.5 made does not change again'),
) as $c) {
    same(lh_uuid_moved(array('uuid' => $c[0]), $c[1], array('version' => $c[2])), $c[3], $c[4]);
}
same(lh_uuid_moved(array('uuid' => 'M4-NEW', 'uuidWas' => 'M4-OLD'), 'M4-NEWER', array('version' => '10.6')), false, 'once per pairing');

// Through the poller's own step.
$posts = array();
$status = array('fppd' => 'running', 'version' => '10.6', 'mode_name' => 'player', 'status_name' => 'playing', 'status' => 1, 'uuid' => 'M4-NEW',
    'current_sequence' => 'A.fseq', 'current_song' => 'A.mp3', 'seconds_played' => '5', 'seconds_remaining' => '100',
    'current_playlist' => array('playlist' => 'Show', 'index' => '1', 'count' => '3'));
$io = array(
    'status' => function () use (&$status) { return $status; },
    'tags' => function () { return null; },
    'rand' => function () { return 0.5; },
    'post' => function ($key, $json) use (&$posts) { $posts[] = json_decode($json, true); return array('code' => 200, 'json' => array('ok' => true), 'retryAfter' => null); },
);
$pair = function ($uuid) { lh_write_json('config.json', array('key' => KEY, 'displayId' => 1, 'displayName' => 'x', 'pairedAt' => 'x', 'uuid' => $uuid)); };
$log = function ($text) { return substr_count((string) @file_get_contents(lh_log_file()), $text); };

$pair('M4-OLD');
$S = lh_new_state();
lh_tick($S, 100, $io);
same(array(count($posts), lh_read_json('status.json')['result']), array(1, 'ok'), 'FPP 10.6 changed the id of a board: the song is still sent');
same(array(lh_config()['uuid'], lh_config()['uuidWas'], lh_config()['key']), array('M4-NEW', 'M4-OLD', KEY), 'the new id is saved, with a note of the old one, and the pairing stays');
same(array($log('new hardware id'), $log('M4-')), array(1, 0), 'the log says so once, and names no id');

$status['uuid'] = 'M4-THIRD';
$S = lh_new_state();
$posts = array();
lh_tick($S, 200, $io);
same(array(count($posts), lh_read_json('status.json')['result'], lh_config()['uuid']), array(0, 'cloned', 'M4-NEW'), 'a second change is a copied card: nothing is sent and the saved id stays');

foreach (array(array('M1-OLD', 'M1-NEW', '10.6', 'a copied card on a Pi is still caught'), array('M4-OLD', 'M4-NEW', '10.4', 'and one on a board with FPP 10.4')) as $c) {
    $pair($c[0]);
    $status = array('uuid' => $c[1], 'version' => $c[2]) + $status;
    $S = lh_new_state();
    $posts = array();
    lh_tick($S, 300, $io);
    same(array(count($posts), lh_read_json('status.json')['result'], lh_config()['uuid'], isset(lh_config()['uuidWas'])), array(0, 'cloned', $c[0], false), $c[3]);
}

exec('rm -r ' . escapeshellarg($media));
echo "OK: $count player id checks passed\n";

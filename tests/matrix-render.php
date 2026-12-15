<?php
// Run with php tests/matrix-render.php. No FPP, GD or network access required.
namespace LightHunt;

require_once __DIR__ . '/../lib/matrix-render.php';

$count = 0;
function matrix_expect($condition, $what)
{
    global $count;
    if (!$condition) throw new \RuntimeException($what);
    $count++;
}

function matrix_frame($layout, $width, $height, $id, $kind = 'station', $title = '', $station = '107.9')
{
    $config = array('layout'=>$layout, 'width'=>$width, 'height'=>$height, 'station'=>$station,
        'displayId'=>$id, 'displayName'=>'Cedar Lights');
    $frame = lh_matrix_render($config, array('kind'=>$kind, 'title'=>$title));
    matrix_expect($frame['width'] === $width && $frame['height'] === $height &&
        strlen($frame['rgb']) === $width * $height * 3, "RGB size for $width by $height");
    return $frame;
}

// Full-panel RGB fixtures from matrixQrPanelPixels in src/lib/yardSign/scanUrl.ts.
// These cover both sides of the version-2 capacity limit and integer scaling.
foreach (array(
    array(64, 32, 1, '8eed3180512892a00d67ab23fa3918e16376619bad0c230cb3e187e653c55807'),
    array(64, 64, '42', 'e2a6f366a53a87e8d74a3bfd05a37bfcf77a7c0fcec0468e987a59b415b9f656'),
    array(128, 32, '1234567890123', '7cb9931a9fb09d63b0b353366aceac23c493217a7a5951839f0d0b61fabbc86d'),
    array(64, 64, '12345678901234', 'fb6478b9755bb06b04fe7bba36fd17547422320d1395596dd5b2892b1c4a36c7'),
    array(96, 96, '123456789012345678901234567890123456', '0aec4eb1d23c501cc11a1a5396f78485038a741eb77f3a1deb28e5b80e02326c'),
) as list($width, $height, $id, $hash)) {
    $frame = matrix_frame('qr', $width, $height, $id);
    matrix_expect($frame['url'] === "HTTPS://LIGHTSHUNT.COM/Q/$id" && !$frame['lines'] && !$frame['warning'], 'Only the paired URL');
    matrix_expect(hash('sha256', $frame['rgb']) === $hash, "Website QR pixels for $id");
}

// Check the whole square, including its white border, on each change of message.
$qr = matrix_frame('qr', 29, 29, 42);
foreach (array('station'=>'TUNE TO', 'vote'=>'SCAN TO VOTE', 'request'=>'REQUEST A SONG', 'display'=>'CEDAR LIGHTS',
    'now'=>'NOW PLAYING', 'next'=>'UP NEXT', 'intermission'=>'INTERMISSION', 'intro'=>'COMING UP', 'winner'=>'YOU PICKED') as $kind=>$line) {
    $frame = matrix_frame('split', 128, 32, 42, $kind, 'Jingle Bells');
    matrix_expect($frame['lines'][0] === $line && end($frame['lines']) === '107.9 FM', "Message and FM for $kind");
    $square = '';
    for ($row = 1; $row <= 29; $row++) $square .= substr($frame['rgb'], 3 * ($row * 128 + 1), 3 * 29);
    matrix_expect($square === $qr['rgb'], "Stationary QR for $kind");
}

foreach (array(array(64, 16, 42), array(64, 32, '12345678901234'), array(64, 32, null),
    array(64, 32, '../43'), array(64, 32, 0), array(64, 32, -3), array(128, 64, str_repeat('1', 37))) as list($w, $h, $id)) {
    $fm = matrix_frame('fm', $w, $h, 42, 'vote');
    matrix_expect(!$fm['url'] && !$fm['warning'] && $fm['lines'] === array('TUNE TO', '107.9 FM'), 'FM ignores the ballot');
    foreach (array('qr', 'split') as $layout) {
        $frame = matrix_frame($layout, $w, $h, $id, 'vote');
        matrix_expect($frame['warning'] && !$frame['url'] && $frame['rgb'] === $fm['rgb'], 'No stale, clipped or unrelated QR');
    }
}
$frame = matrix_frame('split', 64, 32, 42, 'request');
matrix_expect($frame['lines'] === array('REQUEST', '107.9 FM') && $frame['url'], 'Short request fits');
$frame = matrix_frame('split', 64, 64, 42, 'vote');
matrix_expect($frame['lines'] === array('VOTE', '107.9 FM') && $frame['url'], 'Reserve room for the station');
$frame = matrix_frame('text', 64, 16, 42, 'next', str_repeat('Sleigh Ride ', 300));
matrix_expect(!$frame['url'] && $frame['lines'] === array('UP NEXT', 'SLEIGH RIDE...'), 'Static shortened title');
$frame = matrix_frame('text', 64, 32, 42, 'now', '');
matrix_expect($frame['lines'] === array('107.9 FM'), 'No title means no now-playing label');
$frame = matrix_frame('text', 64, 32, 42, 'vote', '', '99.7');
matrix_expect($frame['lines'] === array('VOTE NOW', '99.7 FM'), 'No scan instruction without a QR');
$frame = matrix_frame('split', 128, 32, 42, 'vote', '', '108.1');
matrix_expect($frame['lines'] === array('WELCOME') && $frame['warning'] && !$frame['url'], 'Invalid frequency');
$frame = matrix_frame('fm', 8, 4, 42);
matrix_expect($frame['warning'] && !$frame['lines'] && trim($frame['rgb'], "\0") === '', 'Never clip a frequency');
foreach (array(0, -1, 1025, 10000000) as $width) {
    try {
        matrix_frame('qr', $width, 64, 42);
        throw new \RuntimeException('Oversize allocation');
    } catch (\InvalidArgumentException $expected) {
        matrix_expect(true, 'Reject invalid size');
    }
}
echo "OK: $count matrix rendering checks passed\n";

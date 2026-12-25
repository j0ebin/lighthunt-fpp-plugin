<?php
namespace LightHunt;

/**
 * Talking shout-outs: a singing face the owner ticked says the visitor's message. The clip carries its own mouth track
 * in a chunk of the WAV, the plugin page finds the faces in xLights' layout and saves them here, and one light file is
 * written per clip. Only a prop that may glow (lh_shout_key) can be a face, so flames and motors never are.
 */
require_once __DIR__ . '/fseq.php';

const LH_TALK_FACES = 'talking-faces.json';
const LH_TALK_OWN = 'LightHunt-Talk-';   // the owner's own sequences: only ever read, never written or removed
const LH_TALK_STEP_MS = 50;
const LH_TALK_BLINK_MS = 150;
const LH_TALK_MAX_BYTES = 320000000;      // channels times frames of one clip's light file
const LH_TALK_PHRASES = array('merry', 'holidays', 'halloween', 'birthday', 'hello');
const LH_TALK_SHAPES = array('rest', 'MBP', 'FV', 'E', 'etc', 'L', 'AI', 'O', 'U', 'WQ');
const LH_TALK_KINDS = array('tree', 'bulb', 'pumpkin', 'santa', 'snowman', 'reindeer', 'elf', 'ghost', 'skull', 'witch', 'gingerbread', 'face');

/** A WAV's bytes and where each chunk's data sits, id => array(offset, size). Stops at a chunk the file can't hold. */
function lh_talk_wav($path)
{
    $bytes = is_file($path) ? (string) @file_get_contents($path, false, null, 0, LH_SHOUT_MAX_BYTES) : '';
    $at = array();
    if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WAVE') {
        for ($i = 12; $i + 8 <= strlen($bytes); $i += 8 + $size + ($size & 1)) {
            $size = unpack('V', $bytes, $i + 4)[1];
            if ($size < 0 || $size > strlen($bytes) - $i - 8) { // below 0: past 2 GB on a 32-bit player
                break;
            }
            $at += array(substr($bytes, $i, 4) => array($i + 8, $size));
        }
    }
    return array($bytes, $at);
}

/** How long a clip's sound lasts, from its data chunk's own size. 0 when that makes no sense; no clip is over 15 seconds. */
function lh_talk_ms($path)
{
    list($bytes, $at) = lh_talk_wav($path);
    $rate = isset($at['fmt ']) && $at['fmt '][1] >= 16 ? unpack('V', $bytes, $at['fmt '][0] + 8)[1] : 0;
    $ms = $rate > 0 && isset($at['data']) ? (int) ceil($at['data'][1] * 1000 / $rate) : 0;
    return $ms <= 15000 ? $ms : 0;
}

/** The mouth track inside a clip, or null: then the clip plays with no mouth. */
function lh_talk_track(string $wav): ?array
{
    list($bytes, $at) = lh_talk_wav($wav);
    if (!isset($at['data'], $at['LHmt']) || $at['LHmt'][1] > 8192) {
        return null;
    }
    $t = json_decode(substr($bytes, $at['LHmt'][0], $at['LHmt'][1]), true);
    $marks = $t['mouth'] ?? null;
    if (!is_array($t) || ($t['v'] ?? null) !== 1 || !in_array($t['phrase'] ?? null, LH_TALK_PHRASES, true)
        || !is_bool($t['paced'] ?? null) || !is_int($t['ms'] ?? null) || $t['ms'] < 1 || $t['ms'] > 15000
        || !is_array($marks) || count($marks) < 2 || count($marks) > 400) {
        return null;
    }
    $last = 0;
    foreach ($marks as $m) {
        if (!is_array($m) || count($m) !== 2 || !isset($m[0], $m[1]) || !is_int($m[0]) || $m[0] < $last || $m[0] > 15000
            || !in_array($m[1], LH_TALK_SHAPES, true)) {
            return null;
        }
        $last = $m[0];
    }
    if (end($marks)[1] !== 'rest') {
        return null;
    }
    return array('phrase' => $t['phrase'], 'paced' => $t['paced'], 'ms' => $t['ms'], 'mouth' => array_values($marks));
}

/** "0-59,70" as node offsets below $pixels, or null. */
function lh_talk_nodes($text, $pixels)
{
    if (!is_string($text) || strlen($text) > 20000) {
        return null;
    }
    $nodes = array();
    foreach ($text === '' ? array() : explode(',', $text) as $range) {
        if (!preg_match('/^(\d{1,6})(?:-(\d{1,6}))?$/D', $range, $m)) {
            return null;
        }
        $from = (int) $m[1];
        $to = isset($m[2]) ? (int) $m[2] : $from;
        if ($to < $from || $to >= $pixels) {
            return null;
        }
        for ($n = $from; $n <= $to; $n++) {
            $nodes[$n] = $n;
        }
    }
    return $nodes;
}

/** One face as it is saved, or null when anything about it is off. The page's word is never taken, nor is the file's. */
function lh_talk_face($f)
{
    if (!is_array($f)) {
        return null;
    }
    foreach (array('key' => 400, 'name' => 100, 'face' => 100) as $field => $max) {
        if (!is_string($f[$field] ?? null) || $f[$field] === '' || strlen($f[$field]) > $max) {
            return null;
        }
    }
    $pixels = $f['pixels'] ?? null;
    $node = $f['node'] ?? null;
    $order = $f['order'] ?? null;
    $parts = $f['parts'] ?? null;
    $colors = $f['colors'] ?? null;
    // The key is "channels/node/name": the face has to be of a prop exactly that size.
    if (!is_int($pixels) || $pixels < 1 || $pixels > 20000 || !is_int($node) || $node < 3 || $node > 5
        || strpos($f['key'], ($pixels * $node) . '/' . $node . '/') !== 0
        || !in_array($f['kind'] ?? null, LH_TALK_KINDS, true) || !is_bool($f['on'] ?? null)
        || !is_string($order) || strlen($order) > $node || ($order !== 'RGBWW' && !preg_match('/^(?!.*(.).*\1)(?=.*R)(?=.*G)(?=.*B)[RGBW]{3,4}$/D', $order)) // two whites: 5 a pixel
        || !is_array($parts) || !is_array($parts['mouth'] ?? null) || array_diff(array_keys($parts['mouth']), LH_TALK_SHAPES)
        || !is_array($colors)) {
        return null;
    }
    $mouth = array();
    foreach ($parts['mouth'] as $shape => $text) {
        if (lh_talk_nodes($text, $pixels) === null) {
            return null;
        }
        $mouth[$shape] = $text;
    }
    $clean = array();
    foreach (array('outline', 'eyesOpen', 'eyesClosed') as $part) {
        if (lh_talk_nodes($parts[$part] ?? null, $pixels) === null) {
            return null;
        }
        $clean[$part] = $parts[$part];
    }
    foreach (array('outline', 'eyes', 'mouth') as $part) {
        if (!is_string($colors[$part] ?? null) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $colors[$part])) {
            return null;
        }
    }
    if (implode('', $mouth) === '') {
        return null; // it can't talk
    }
    return array('key' => $f['key'], 'name' => $f['name'], 'face' => $f['face'], 'kind' => $f['kind'], 'on' => $f['on'],
        'pixels' => $pixels, 'node' => $node, 'order' => $order, 'parts' => $clean + array('mouth' => (object) $mouth),
        'colors' => array('outline' => $colors['outline'], 'eyes' => $colors['eyes'], 'mouth' => $colors['mouth']));
}

function lh_talk_offset($saved)
{
    $ms = $saved['offsetMs'] ?? null;
    return is_int($ms) && $ms >= -500 && $ms <= 500 ? $ms : 0;
}

/** The saved faces that still make sense, each with where its prop starts now, or 'gone' when it left the list or changed size. */
function lh_talk_faces($models, $saved)
{
    $from = array();
    foreach ($models as $m) {
        $key = lh_shout_key($m);
        if ($key !== null) {
            $from += array($key => $m['StartChannel']);
        }
    }
    $faces = array();
    foreach (is_array($saved['faces'] ?? null) ? array_slice($saved['faces'], 0, 20) : array() as $f) {
        $f = lh_talk_face($f);
        if ($f !== null) {
            $f['parts']['mouth'] = (array) $f['parts']['mouth'];
            $faces[] = $f + (isset($from[$f['key']]) ? array('from' => $from[$f['key']], 'gone' => false) : array('gone' => true));
        }
    }
    return $faces;
}

/** The faces that would play: ticked and still on the list. */
function lh_talk_playing($models, $saved)
{
    return array_values(array_filter(lh_talk_faces($models, $saved), function ($f) { return $f['on'] && !$f['gone'] && $f['from'] + $f['pixels'] * $f['node'] - 1 <= LH_SHOUT_MAX_CHANNELS; }));
}

/** The owner's own sequence for a phrase, when it is one FPP can safely play: version 1 overruns memory on FPP 7 to 9. */
function lh_talk_own($phrase)
{
    $name = LH_TALK_OWN . $phrase . '.fseq';
    $info = lh_fseq_info(lh_media_dir() . '/sequences/' . $name);
    return $info && $info['version'] === 2 ? $name : null;
}

function lh_talk_owns()
{
    $own = array();
    foreach (LH_TALK_PHRASES as $phrase) {
        $file = lh_talk_own($phrase);
        if ($file !== null) {
            $own[] = array('phrase' => $phrase, 'file' => $file);
        }
    }
    return $own;
}

/** What visitors are told will say their message, or null. */
function lh_talk_kind()
{
    $faces = lh_talk_playing(lh_shout_models(), lh_read_json(LH_TALK_FACES));
    return $faces ? $faces[0]['kind'] : (lh_talk_owns() ? 'face' : null);
}

/** Which save of the faces a page shows, and for which pairing, as lh_shout_seen does for the ticks. */
function lh_talk_seen($saved = null)
{
    return sha1(json_encode(array($saved ?? (lh_read_json(LH_TALK_FACES) ?: array()), lh_config()['pairedAt'] ?? null)));
}

/** Everything the plugin page shows about shout-outs: the lights, the saved faces and the owner's own sequences. */
function lh_talk_choices($fpp = null)
{
    $saved = lh_read_json(LH_TALK_FACES) ?: array();
    $faces = array();
    foreach (lh_talk_faces(lh_shout_models(), $saved) as $f) {
        unset($f['from']);
        if (!$f['gone']) {
            unset($f['gone']);
        }
        $f['parts']['mouth'] = (object) $f['parts']['mouth'];
        $faces[] = $f;
    }
    $fpp = $fpp ?? lh_fpp_status();
    return lh_shout_choices() + array('faces' => $faces, 'offsetMs' => lh_talk_offset($saved), 'facesSeen' => lh_talk_seen($saved),
        'own' => lh_talk_owns(), 'follows' => ($fpp['multisync'] ?? false) === true && !lh_fpp_is_remote($fpp),
        'playing' => $fpp !== null && ($fpp['status_name'] ?? null) !== 'idle');
}

/** Saves the owner's faces. $seen is from the page's answer. Call it under a lock. */
function lh_talk_choose($faces, $offsetMs, $seen)
{
    if (!lh_config() || !is_file(lh_file(LH_SHOUT_PICKS))) {
        return array('ok' => false, 'error' => 'Shout-outs are not on for this player.');
    }
    $saved = lh_read_json(LH_TALK_FACES) ?: array();
    if ($seen !== lh_talk_seen($saved)) {
        return array('ok' => false, 'error' => 'Your faces were changed on another page. Reload this one and set them again.');
    }
    if (!is_int($offsetMs) || $offsetMs < -500 || $offsetMs > 500) {
        return array('ok' => false, 'error' => 'The mouth timing has to be between -500 and 500.');
    }
    if (!is_array($faces) || count($faces) > 20) {
        return array('ok' => false, 'error' => 'You can save up to 20 faces.');
    }
    $keys = array_filter(array_map(__NAMESPACE__ . '\\lh_shout_key', lh_shout_models()), 'is_string');
    // A saved face whose prop is missing for now stays, and never plays until the prop is back.
    $keys = array_merge($keys, array_column(is_array($saved['faces'] ?? null) ? $saved['faces'] : array(), 'key'));
    $clean = array();
    foreach ($faces as $sent) {
        $f = lh_talk_face($sent);
        if ($f !== null && in_array($f['key'], $keys, true)) {
            $clean[] = $f;
        } elseif (($sent['on'] ?? null) !== false) { // an odd one nobody ticked is dropped, not a reason to save nothing
            $name = is_string($sent['name'] ?? null) && $sent['name'] !== '' ? lh_clip($sent['name'], 100) : 'A face';
            return array('ok' => false, 'error' => $name . ' no longer matches your props. Upload your layout with FPP Connect, reload this page and set it again.');
        }
    }
    if (!lh_write_json(LH_TALK_FACES, array('v' => 1, 'offsetMs' => $offsetMs, 'save' => (int) ($saved['save'] ?? 0) + 1, 'faces' => $clean))) {
        return array('ok' => false, 'error' => lh_cant_save_message());
    }
    lh_log('Talking faces saved: ' . count($clean));
    return lh_talk_choices();
}

/** The mouth shape at $ms: each holds until the next, and it is shut before the first. */
function lh_talk_shape($marks, $ms)
{
    $shape = 'rest';
    foreach ($marks as $m) {
        if ($m[0] > $ms) {
            break;
        }
        $shape = $m[1];
    }
    return $shape;
}

/** When the eyes shut: the middle of the longest pause between words, which is the one after the name. Null when there is none. */
function lh_talk_blink($marks)
{
    $at = null;
    $long = LH_TALK_BLINK_MS - 1;
    for ($i = 0; $i + 1 < count($marks); $i++) {
        $gap = $marks[$i + 1][0] - $marks[$i][0];
        if ($marks[$i][1] === 'rest' && $gap > $long) {
            $long = $gap;
            $at = (int) ceil(($marks[$i][0] + ($gap - LH_TALK_BLINK_MS) / 2) / LH_TALK_STEP_MS) * LH_TALK_STEP_MS;
        }
    }
    return $at;
}

/** One frame: $base, then each face's whole block dark and its parts lit, then $dark (what may never light) dark again inside it. */
function lh_talk_frame($base, $faces, $shape, $shut, $dark)
{
    $frame = $base;
    $wide = strlen($frame);
    foreach ($faces as $f) {
        $start = $f['from'] - 1;
        $end = $start + $f['pixels'] * $f['node'];
        for ($i = $start; $i < $wide && $i < $end; $i++) {
            $frame[$i] = "\0";
        }
        $mouth = '';
        // A shape the face lacks: shut lips and rest stand in for each other, then "etc".
        foreach (array($shape, $shape === 'MBP' ? 'rest' : ($shape === 'rest' ? 'MBP' : $shape), 'etc') as $s) {
            if (($f['parts']['mouth'][$s] ?? '') !== '') {
                $mouth = $f['parts']['mouth'][$s];
                break;
            }
        }
        $eyes = $f['parts'][$shut && $f['parts']['eyesClosed'] !== '' ? 'eyesClosed' : 'eyesOpen'];
        foreach (array('outline' => $f['parts']['outline'], 'eyes' => $eyes, 'mouth' => $mouth) as $part => $text) {
            $rgb = array_combine(array('R', 'G', 'B'), array_map('hexdec', str_split(substr($f['colors'][$part], 1), 2)));
            $pixel = '';
            for ($c = 0; $c < $f['node']; $c++) {
                $pixel .= chr($rgb[$f['order'][$c] ?? ''] ?? 0); // white and anything past it stay off
            }
            foreach (lh_talk_nodes($text, $f['pixels']) as $n) {
                $at = $start + $n * $f['node'];
                for ($c = 0; $c < $f['node'] && $at + $c < $wide; $c++) {
                    $frame[$at + $c] = $pixel[$c];
                }
            }
        }
        foreach ($dark as $span) {
            // An overlay the owner drew over the whole face, or the whole yard, is no motor inside it.
            if (!$span[2] && $span[0] <= $start + 1 && $span[1] >= $end) {
                continue;
            }
            for ($i = max($start, $span[0] - 1); $i < $wide && $i < min($end, $span[1]); $i++) {
                $frame[$i] = "\0";
            }
        }
    }
    return $frame;
}

/** Writes one clip's light file: $faces talking, the ticked glow, and 0 on everything else, a second past the sound. */
function lh_talk_light($path, $channels, $track, $faces, $offsetMs, $soundMs, $models)
{
    $frames = (int) ceil(($soundMs + 1000) / LH_TALK_STEP_MS);
    if ($channels < 1 || !$faces || $channels > LH_TALK_MAX_BYTES / $frames) {
        return false;
    }
    $base = lh_shout_lights($channels, $models);
    $dark = array(); // a motor or a flame inside a face's channels stays still, as inside a glowing light
    foreach ($models as $m) {
        $span = lh_shout_key($m) === null ? lh_shout_span($m) : null;
        if ($span) {
            $dark[] = array($span[0], $span[1], ($m['xLights'] ?? null) === true);
        }
    }
    $blink = lh_talk_blink($track['mouth']);
    $made = array(); // there are only about 20 different frames
    return lh_fseq_write($path, $channels, LH_TALK_STEP_MS, $frames, function ($i) use (&$made, $base, $faces, $dark, $blink, $track, $offsetMs, $frames) {
        $ms = $i * LH_TALK_STEP_MS;
        $shape = $i === $frames - 1 ? 'rest' : lh_talk_shape($track['mouth'], $ms - $offsetMs);
        $shut = $blink !== null && $ms - $offsetMs >= $blink && $ms - $offsetMs < $blink + LH_TALK_BLINK_MS;
        return $made[$shape . ($shut ? '-shut' : '')] ?? ($made[$shape . ($shut ? '-shut' : '')] = lh_talk_frame($base, $faces, $shape, $shut, $dark));
    });
}

/** The layout xLights keeps inside the newest light file that has one, for the page to find faces in. */
function lh_talk_layout()
{
    $found = lh_fseq_newest_layout(lh_media_dir() . '/sequences');
    return array('ok' => isset($found['xml'])) + $found;
}

/**
 * Plays the bundled test clip with the saved faces, the way a visitor's clip plays, and leaves the lights off. Only on an
 * idle player. $io, for tests: 'status' => fn(): ?array and 'start' => fn(playlist name): bool. Call it under a lock.
 */
function lh_talk_test($source, $io = array())
{
    $fail = function ($error) { return array('ok' => false, 'error' => $error); };
    if (!lh_config() || !is_file(lh_file(LH_SHOUT_PICKS))) {
        return $fail('Shout-outs are not on for this player.');
    }
    $bytes = is_file($source) ? @file_get_contents($source) : false;
    if ($bytes === false) {
        return $fail('This copy of the plugin has no test clip. Update the plugin, then try again.');
    }
    $st = call_user_func($io['status'] ?? __NAMESPACE__ . '\\lh_fpp_status');
    if (($st['status_name'] ?? null) !== 'idle') {
        return $fail($st === null ? 'Falcon Player is not answering. Try again in a moment.' : 'Your player is playing something. Stop it, then test.');
    }
    $media = LH_SHOUT_PREFIX . 'test.wav';
    if (!lh_shout_put('music/' . $media, $bytes)) {
        return $fail(lh_cant_save_message());
    }
    // No song before it: as wide as the props reach, or the owner's own sequence when this player lists no props.
    $own = lh_talk_own(lh_talk_track(lh_media_dir() . '/music/' . $media)['phrase'] ?? '');
    $channels = $own === null ? 0 : lh_fseq_info(lh_media_dir() . '/sequences/' . $own)['channels'] ?? 0;
    foreach (lh_shout_models() as $m) {
        $span = lh_shout_span($m);
        $channels = max($channels, $span ? min($span[1], LH_SHOUT_MAX_CHANNELS) : 0);
    }
    $sequence = lh_shout_light(array('id' => 'test', 'media' => $media, 'channels' => $channels));
    if ($sequence === null) {
        return $fail('No lights to test with. Upload your layout with FPP Connect first.');
    }
    // The glow standing in for a ticked face is not a test passed.
    if ($sequence === LH_SHOUT_GLOW && array_filter((array) (lh_read_json(LH_TALK_FACES)['faces'] ?? null), function ($f) { return !empty($f['on']); })) {
        return $fail('Your face could not be played. Upload your layout with FPP Connect, reload this page and set it again.');
    }
    $name = LH_SHOUT_PREFIX . 'test';
    $items = lh_shout_items($media, $sequence);
    $start = $io['start'] ?? function ($name) {
        $body = json_encode(array('command' => 'Start Playlist', 'args' => array($name, 'false', 'true')));
        return lh_http('POST', lh_fpp_url() . '/api/command', array('Content-Type: application/json'), $body, 5)['code'] === 200;
    };
    $written = lh_shout_playlist($name, $name, $items);
    // Writing takes seconds on a big show, and a schedule may have started meanwhile. Start Playlist would stop it.
    $st = call_user_func($io['status'] ?? __NAMESPACE__ . '\\lh_fpp_status');
    if (($st['status_name'] ?? null) !== 'idle') {
        return $fail('Your player is playing something. Stop it, then test.');
    }
    if (!$written || !call_user_func($start, $name)) {
        return $fail('Falcon Player did not start the test. Try again.');
    }
    return array('ok' => true, 'ms' => lh_talk_ms(lh_media_dir() . '/music/' . $media));
}

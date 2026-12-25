<?php
namespace LightHunt;

/**
 * Shout-outs: a visitor's short spoken message plays between two songs. Light Hunt offers a clip when a song's
 * ballot opens, so it downloads early in the song. Near the end, the clip and the winning song go to FPP as one
 * small playlist: FPP keeps only the last playlist inserted, so sending them apart loses one of them (seen on
 * FPP 10.2, 2026-12-24). Anything missing or wrong here leaves the winner to play alone.
 */
require_once __DIR__ . '/faces.php';

const LH_SHOUT_PREFIX = 'lighthunt-say-'; // the clip in music/, its playlist in playlists/
const LH_SHOUT_DARK = 'lighthunt-dark.fseq'; // plays for a moment before the owner's own sequence (lh_shout_items)
const LH_SHOUT_GLOW = 'lighthunt-glow.fseq';
const LH_SHOUT_GLOW_LEVEL = 60;           // of 255
const LH_SHOUT_GLOW_FRAMES = 48;          // 12 seconds at 250 ms, longer than any clip: FPP stops it when the clip ends
const LH_SHOUT_KEEP_SECONDS = 1800;
const LH_SHOUT_MAX_BYTES = 1048576;
const LH_SHOUT_MAX_CHANNELS = 1000000;
const LH_SHOUT_PICKS = 'shoutout-lights.json'; // the lights the owner ticked. The file is there once this show has shout-outs

function lh_shout_is_clip($report)
{
    $name = (string) ($report['name'] ?? '');
    return strpos((string) ($report['mediaFilename'] ?? ''), LH_SHOUT_PREFIX) === 0 || $name === LH_SHOUT_GLOW
        || $name === LH_SHOUT_DARK || strpos($name, LH_SHOUT_PREFIX) === 0 || strpos($name, LH_TALK_OWN) === 0;
}

/**
 * Downloads the clip Light Hunt offered for the end of this song, and gets the glow ready. An empty offer means the show has
 * shout-outs and none is due: from then on the plugin page lists the lights to tick, all off.
 */
function lh_shout_prepare(&$V, $offer, $sequence, $io, $key)
{
    $cfg = lh_config();
    if (is_array($offer) && $cfg && lh_read_json(LH_SHOUT_PICKS) === null) {
        lh_sign_locked(function () use ($V) { // the lock an unpair takes: it can happen during the call, and the next pairing starts without the list
            $cfg = lh_config();
            return $cfg && $V['pair'] === lh_handoff_pair($cfg) && lh_write_json(LH_SHOUT_PICKS, array('picks' => array()));
        });
    }
    $id = $offer['id'] ?? null;
    $sha = $offer['sha256'] ?? null;
    if (!isset($io['clip']) || !is_string($sha) || !is_string($id)
        || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id)
        || in_array($id, lh_read_json('shoutout.json')['ids'] ?? array(), true)) {
        return;
    }
    $media = LH_SHOUT_PREFIX . $id . '.wav';
    $bytes = call_user_func($io['clip'], $id, $key);
    if (!is_string($bytes) || strlen($bytes) > LH_SHOUT_MAX_BYTES || !hash_equals($sha, hash('sha256', $bytes))
        || !lh_shout_put('music/' . $media, $bytes)) {
        lh_log('A shout-out could not be downloaded; the show goes on without it');
        return;
    }
    // Written now, while there is time. lh_shout_play looks again at the end, and it is nearly always still right.
    $shout = array('id' => $id, 'media' => $media, 'channels' => lh_shout_channels($sequence));
    $shout['sig'] = lh_shout_sig($shout); // before the writing, so a change made meanwhile is seen at the end
    $light = lh_shout_light($shout);
    if ($light === null) {
        lh_log('No light file could be made for a shout-out; the show goes on without it'); // never sound alone
        return;
    }
    $V['shout'] = $shout + array('sequence' => $light);
}

/** Everything a clip's light file is made from. The same signature means the prepared file is still the right one. */
function lh_shout_sig($shout)
{
    clearstatcache();
    $own = array();
    foreach (LH_TALK_PHRASES as $phrase) {
        $file = lh_media_dir() . '/sequences/' . LH_TALK_OWN . $phrase . '.fseq';
        $own[] = is_file($file) ? array(filesize($file), filemtime($file)) : null;
    }
    $models = lh_media_dir() . '/config/model-overlays.json';
    return md5((string) json_encode(array($shout['id'], $shout['channels'], lh_shout_picks(), lh_read_json(LH_TALK_FACES),
        is_file($models) ? md5_file($models) : null, $own)));
}

/**
 * The light file that plays with a clip, first match: the owner's own sequence for the phrase, the ticked faces saying
 * it, the glow. Null when none can be written, and then there is no clip: from FPP 10.5 the song's lights run on past its
 * sound, and nothing clears them while a sound plays with no light file.
 */
function lh_shout_light($shout)
{
    if ($shout['channels'] < 1) {
        return null; // the song's file can't be read, so nothing says how wide to write
    }
    $clip = lh_media_dir() . '/music/' . $shout['media'];
    $track = lh_talk_track($clip);
    $saved = $track ? lh_read_json(LH_TALK_FACES) : null;
    $models = lh_shout_models(); // one read for the width, the faces and the glow
    $faces = $saved ? lh_talk_playing($models, $saved) : array();
    $own = $track && $track['paced'] ? lh_talk_own($track['phrase']) : null;
    // The owner's file may light more than the song did, and the dark at the end has to reach all of it.
    $wide = $own === null ? 0 : lh_fseq_info(lh_media_dir() . '/sequences/' . $own)['channels'] ?? 0;
    $channels = lh_shout_reach(max($shout['channels'], $wide), $models, $faces);
    // Every clip ends on this, so without it there is no clip.
    if (!lh_fseq_write(lh_media_dir() . '/sequences/' . LH_SHOUT_DARK, $channels, 50, 4, function () use ($channels) { return str_repeat("\0", $channels); })) {
        return null;
    }
    if ($own !== null) {
        return $own;
    }
    $name = LH_SHOUT_PREFIX . $shout['id'] . '.fseq';
    if ($faces && lh_talk_light(lh_media_dir() . '/sequences/' . $name, $channels, $track, $faces,
        lh_talk_offset($saved), lh_talk_ms($clip) ?: $track['ms'], $models)) {
        return $name;
    }
    return lh_shout_glow($channels) ? LH_SHOUT_GLOW : null;
}

/** As wide as the song, or as the last light that may be lit: past the song's last channel it would stay dark in the show. */
function lh_shout_reach($channels, $models, $faces)
{
    foreach ($faces as $f) {
        $channels = max($channels, $f['from'] + $f['pixels'] * $f['node'] - 1);
    }
    $picks = lh_shout_picks();
    foreach ($models as $m) {
        $span = in_array(lh_shout_key($m), $picks, true) ? lh_shout_span($m) : null;
        $channels = max($channels, $span ? $span[1] : 0);
    }
    // FPP 7 to 9 cut off a compressed block that is longer than what it holds, which only a file a few channels wide can be.
    return min(max($channels, 64), LH_SHOUT_MAX_CHANNELS);
}

/** Light Hunt's clip for this round. */
function lh_shout_fetch($id, $key)
{
    $r = lh_http('GET', lh_base_url() . '/api/relay/shoutout/clip?id=' . rawurlencode($id), array('Authorization: Bearer ' . $key), null, LH_VOTE_TIMEOUT);
    return $r['code'] === 200 ? $r['body'] : null;
}

/** Writes a file in FPP's media folder through a temp file, so FPP never reads half of it. */
function lh_shout_put($path, $bytes)
{
    $path = lh_media_dir() . '/' . $path;
    $tmp = $path . '.tmp';
    $ok = @file_put_contents($tmp, $bytes) === strlen($bytes);
    @chmod($tmp, 0664); // a USB drive can refuse this; the file is fine without it
    if ($ok && @rename($tmp, $path)) {
        return true;
    }
    @unlink($tmp);
    return false;
}

/** The props on the list xLights uploads. */
function lh_shout_models()
{
    $models = lh_doc_read_json_file(lh_media_dir() . '/config/model-overlays.json')['models'] ?? null;
    return is_array($models) ? $models : array();
}

/**
 * What a tick is saved as, for a prop that may glow: a string of 25 or more color pixels. Null for everything else. On the
 * list xLights uploads, a flame unit, a motor or a moving head always has 1 channel per node, and a prop with no node size, a
 * small one or one an owner typed in could be anything. Name and size, not where it starts: adding a prop in xLights moves
 * the ones after it, and that is no reason to tick them again. A new name or size is.
 */
function lh_shout_key($m)
{
    $node = is_array($m) ? ($m['ChannelCountPerNode'] ?? null) : null;
    return is_int($node) && $node >= 3 && $node <= 5 && ($m['Type'] ?? 'Channel') === 'Channel' && is_int($m['ChannelCount'] ?? null) && $m['ChannelCount'] >= 25 * $node
        && is_int($m['StartChannel'] ?? null) && $m['StartChannel'] >= 1 && ($m['xLights'] ?? null) === true
        && is_string($m['Name'] ?? null) && $m['Name'] !== '' ? $m['ChannelCount'] . '/' . $node . '/' . $m['Name'] : null;
}

/** The keys the owner ticked. $saved is the file, when it was read already. */
function lh_shout_picks($saved = null)
{
    $picks = ($saved ?? lh_read_json(LH_SHOUT_PICKS))['picks'] ?? null;
    return is_array($picks) ? array_values(array_filter($picks, 'is_string')) : array();
}

/** Where a prop sits, first and last channel counted from 1, or null. Numbers saved as text count: what is not ticked must go dark. */
function lh_shout_span($m)
{
    $from = is_array($m) ? ($m['StartChannel'] ?? null) : null;
    $count = is_array($m) ? ($m['ChannelCount'] ?? null) : null;
    if (!is_numeric($from) || !is_numeric($count) || $from < 1 || $count < 1 || $from > LH_SHOUT_MAX_CHANNELS) {
        return null;
    }
    return array((int) $from, (int) ($from + min($count, LH_SHOUT_MAX_CHANNELS) - 1)); // a huge count reaches the end, never past an int
}

/** Which save a page shows, and for which pairing. A save from a page that shows an older one is refused, also when the ticks are the same again. */
function lh_shout_seen($saved = null)
{
    return sha1(json_encode(array($saved ?? (lh_read_json(LH_SHOUT_PICKS) ?: array()), lh_config()['pairedAt'] ?? null)));
}

/**
 * For the plugin page: every light that may glow, which ones do, and ticked ones that are no longer on the list. Others are the
 * props that may never glow and sit on the same channels as a light: those channels stay dark, and the page says so.
 */
function lh_shout_choices()
{
    $saved = lh_read_json(LH_SHOUT_PICKS) ?: array();
    $picks = lh_shout_picks($saved);
    $models = lh_shout_models();
    $lights = array();
    foreach ($models as $m) {
        $key = lh_shout_key($m);
        if ($key !== null) {
            $lights[] = array('key' => $key, 'name' => $m['Name'], 'pixels' => intdiv($m['ChannelCount'], $m['ChannelCountPerNode']),
                'from' => $m['StartChannel'], 'to' => $m['StartChannel'] + $m['ChannelCount'] - 1, 'on' => in_array($key, $picks, true));
        }
    }
    $gone = array_map(function ($key) { return explode('/', $key, 3)[2] ?? $key; }, array_values(array_diff($picks, array_column($lights, 'key'))));
    $others = array();
    foreach ($models as $m) {
        $span = lh_shout_key($m) === null ? lh_shout_span($m) : null;
        foreach ($span ? $lights : array() as $light) {
            if ($light['from'] <= $span[1] && $span[0] <= $light['to']) {
                $others[] = array('name' => is_string($m['Name'] ?? null) ? $m['Name'] : 'A prop with no name', 'from' => $span[0], 'to' => $span[1]);
                break;
            }
        }
    }
    return array('ok' => true, 'uploaded' => (bool) $models, 'lights' => $lights, 'gone' => $gone, 'others' => $others, 'seen' => lh_shout_seen($saved));
}

/** Saves the owner's ticks. Refuses one that is not on the list right now, so nothing is saved that the page didn't show. $seen is from the page's list. Call it under a lock. */
function lh_shout_choose($keys, $seen)
{
    // Not after an unpair in another tab: the next pairing starts with every light off.
    if (!lh_config() || !is_file(lh_file(LH_SHOUT_PICKS))) {
        return array('ok' => false, 'error' => 'Shout-outs are not on for this player.');
    }
    // A page left open, or a second tab, would switch a light back on that was turned off since.
    $saved = lh_read_json(LH_SHOUT_PICKS) ?: array();
    if ($seen !== lh_shout_seen($saved)) {
        return array('ok' => false, 'error' => 'Your lights were changed on another page. Reload this one and tick them again.');
    }
    if (!is_array($keys) || array_diff(array_map('json_encode', $keys), array_map('json_encode', array_column(lh_shout_choices()['lights'], 'key')))) {
        return array('ok' => false, 'error' => 'Your props changed after this page opened. Reload the page and tick them again.');
    }
    if (!lh_write_json(LH_SHOUT_PICKS, array('picks' => array_values(array_unique($keys)), 'save' => (int) ($saved['save'] ?? 0) + 1, 'changedAt' => gmdate('c')))) {
        return array('ok' => false, 'error' => lh_cant_save_message());
    }
    lh_log('Lights that glow during a shout-out: ' . count(array_unique($keys)));
    return lh_shout_choices();
}

/**
 * One frame of light data: a soft glow on the lights the owner ticked, and 0 (what FPP sends when a show ends) on everything
 * else, so all dark until they tick one.
 */
function lh_shout_lights($channels, $models = null)
{
    $frame = str_repeat("\0", $channels);
    $picks = lh_shout_picks();
    if (!$picks) {
        return $frame;
    }
    $models = $models ?? lh_shout_models(); // read once: an upload between the two passes could leave a motor lit
    // Ticked lights first. Then everything else goes back to 0, so a jaw motor inside a ticked prop's channels stays still.
    foreach (array(true, false) as $glow) {
        foreach ($models as $m) {
            $span = lh_shout_span($m);
            if ($span && $span[0] <= $channels && in_array(lh_shout_key($m), $picks, true) === $glow) {
                $count = min($span[1], $channels) - $span[0] + 1;
                if (!$glow && strspn($frame, "\0", $span[0] - 1, $count) === $count) {
                    continue; // already dark. Each write copies the whole frame, and a big show has hundreds of props
                }
                $frame = substr_replace($frame, str_repeat(chr($glow ? LH_SHOUT_GLOW_LEVEL : 0), $count), $span[0] - 1, $count);
            }
        }
    }
    return $frame;
}

/** How many channels a song's light file reaches. 0 when it can't be read. */
function lh_shout_channels($sequence)
{
    $info = is_string($sequence) && $sequence !== '' && strpos($sequence, '..') === false
        ? lh_fseq_info(lh_media_dir() . '/sequences/' . $sequence) : null;
    return $info && $info['channels'] <= LH_SHOUT_MAX_CHANNELS ? $info['channels'] : 0;
}

/**
 * Writes a light file that holds one soft, still glow, as wide as the song before it. FPP sends no light data at all
 * while a sound-only item plays. False when it can't be written.
 */
function lh_shout_glow($channels)
{
    if ($channels < 1) {
        return false;
    }
    $frame = lh_shout_lights($channels);
    return lh_fseq_write(lh_media_dir() . '/sequences/' . LH_SHOUT_GLOW, $channels, 250, LH_SHOUT_GLOW_FRAMES,
        function () use ($frame) { return $frame; });
}

/** What the claim says about this song's clip: nothing when there is none, or a very long song outlasted its file. */
function lh_shout_ready($V, $show = null)
{
    clearstatcache();
    if ($V['shout'] === null || !is_file(lh_media_dir() . '/music/' . $V['shout']['media'])
        || !is_file(lh_media_dir() . '/sequences/' . ($V['shout']['sequence'] ?? LH_SHOUT_GLOW)) || !is_file(lh_media_dir() . '/sequences/' . LH_SHOUT_DARK)) {
        return array();
    }
    // The name is asked for only when the owner's sign would show it.
    $sign = lh_read_json('matrix.json');
    $wants = ($sign['mode'] ?? '') === 'enable' && ($sign['height'] ?? 0) >= 15 && in_array($sign['layout'] ?? '', array('split', 'text'), true)
        && in_array('shoutout', (array) ($sign['messages'] ?? array()), true)
        && !in_array(lh_sign_window($sign, $show, time()), array('dark', 'idle'), true);
    return array('shoutoutReady' => $V['shout']['id']) + ($wants ? array('shoutoutName' => true) : array());
}

/** The downloaded clip, when Light Hunt's answer at the end of the song says to play it. */
function lh_shout_take(&$V, $answer)
{
    $shout = $V['shout'];
    if ($shout === null || ($answer['id'] ?? null) !== $shout['id']) {
        return null;
    }
    $V['shout'] = null;
    $name = $answer['name'] ?? null;
    return $shout + array('name' => is_string($name) && preg_match("/^[A-Za-z][A-Za-z'-]{0,13}$/D", $name) ? $name : null);
}

/**
 * Queues the clip after the current song, with the winner of $chain behind it unless FPP plays that next anyway.
 * $chain is null when nobody voted. False when FPP got nothing, so the winner can still be queued alone.
 */
function lh_shout_play(&$V, $fpp, $show, $playlist, $shout, $io, $mono, &$chain)
{
    // Writing it takes seconds on a big show and a slow player, so the prepared file is used unless the owner changed
    // something during the song.
    $light = isset($shout['sequence']) && is_file(lh_media_dir() . '/sequences/' . $shout['sequence']) && is_file(lh_media_dir() . '/sequences/' . LH_SHOUT_DARK)
        && $shout['sig'] === lh_shout_sig($shout)
        ? $shout['sequence'] : lh_shout_light($shout);
    if ($light === null) {
        return false;
    }
    if (strpos($light, LH_SHOUT_PREFIX) === 0) {
        @touch(lh_media_dir() . '/sequences/' . $light); // the sweep goes by age. Never the owner's own file
    }
    $items = lh_shout_items($shout['media'], $light);
    if ($chain !== null) {
        $position = lh_vote_position($playlist, $chain['song']);
        $chain['songInserted'] = lh_vote_next_position(lh_vote_resume($V, $fpp), $playlist) !== $position;
        if ($chain['songInserted']) {
            $items[] = array_values($playlist['mainPlaylist'])[$position - 1 - count((array) ($playlist['leadIn'] ?? array()))];
        }
    }
    $name = LH_SHOUT_PREFIX . $shout['id'];
    $cfg = lh_config();
    @touch(lh_media_dir() . '/music/' . $shout['media']); // the sweep goes by age, and a long song could have used that up
    // The show's own name goes inside the file. FPP shows that name, not the file's, so its status and its schedule stay on
    // the show, as with any voted song (seen on FPP 10.2).
    if (!$cfg || $V['pair'] !== lh_handoff_pair($cfg)
        || !lh_shout_playlist($name, $show, $items)
        // Saved before FPP hears of it, so none of the last 50 ever plays twice.
        || !lh_write_json('shoutout.json', array('ids' => array_slice(array_merge(lh_read_json('shoutout.json')['ids'] ?? array(), array($shout['id'])), -50)))) {
        return false;
    }
    $row = lh_vote_resume($V, $fpp);
    if ($chain !== null && !lh_handoff_intent($V, $fpp, $show, $playlist, $chain, 'shout', true, $row['current_playlist']['index'], $row['repeat_mode'])) {
        return false;
    }
    if (!lh_vote_insert($V, $fpp, $io, $name, 1, count($items))) {
        return false;
    }
    lh_log('A shout-out plays after this song');
    $V['say'] = array('id' => $shout['id'], 'media' => $shout['media'], 'at' => $mono, 'name' => $shout['name'] ?? null,
        'seconds' => lh_shout_seconds($shout['media']), 'from' => null);
    return true;
}

/** How long a clip lasts, in seconds. 6 when that makes no sense. */
function lh_shout_seconds($media)
{
    $long = (int) ceil(lh_talk_ms(lh_media_dir() . '/music/' . $media) / 1000);
    return $long >= 1 ? $long : 6;
}

/** The playlist items of a clip: all lights off, the clip with its light file, all lights off again. */
function lh_shout_items($media, $sequence)
{
    // All Lights Off reaches every player in the show. One that follows this one has no light file of ours, and on FPP 7
    // to 10 it would hold the last frame of the song before, a flame included (Sequence.cpp). After the clip it keeps a
    // face or glow from staying lit into a row with no light file.
    $off = array('type' => 'command', 'enabled' => 1, 'playOnce' => 0, 'command' => 'All Lights Off', 'multisyncCommand' => false, 'multisyncHosts' => '', 'args' => array());
    // A moment of 0 on every channel. From FPP 10.5 the lights of what played before run on past its sound, and would
    // relight them after the command. It also settles the channels an owner's own file leaves out.
    $dark = array('type' => 'sequence', 'enabled' => 1, 'playOnce' => 0, 'sequenceName' => LH_SHOUT_DARK);
    $items = array($off, array('type' => 'both', 'enabled' => 1, 'playOnce' => 0, 'mediaName' => $media, 'sequenceName' => $sequence, 'videoOut' => '--Default--'), $dark, $off);
    if (strpos($sequence, LH_TALK_OWN) === 0) {
        array_splice($items, 1, 0, array($dark));
    }
    return $items;
}

/** Writes a shout-out's playlist. $show is the name FPP shows while it plays. */
function lh_shout_playlist($name, $show, $items)
{
    return lh_shout_put('playlists/' . $name . '.json', json_encode(array('name' => (string) $show, 'version' => 3, 'repeat' => 0, 'loopCount' => 0,
        'desc' => 'Light Hunt shout-out', 'leadIn' => array(), 'mainPlaylist' => $items, 'leadOut' => array()), JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Adds what happened to a shout-out to the results owed. Sent once, best effort: a song's result matters more. A clip shorter than a poll can go unheard and read as not played. */
function lh_shout_owe(&$V, $id, $result, $mono)
{
    $V['results'][] = array('shoutId' => $id, 'result' => $result, 'at' => $mono);
}

/**
 * A name someone typed is in each clip, so none stays on the player for long, paired or not. By age only: FPP opens a
 * queued playlist when it switches to it, and after a restart nothing here knows that one is still waiting.
 */
function lh_shout_sweep(&$S, $mono)
{
    if ($S['sweptAt'] !== null && $mono - $S['sweptAt'] < 60) {
        return;
    }
    $S['sweptAt'] = $mono;
    clearstatcache();
    foreach (array('/music/', '/playlists/', '/sequences/') as $dir) { // the prefix is ours: the owner's LightHunt-Talk- files stay
        foreach (glob(lh_media_dir() . $dir . LH_SHOUT_PREFIX . '*') ?: array() as $file) {
            if (abs(time() - (int) @filemtime($file)) > LH_SHOUT_KEEP_SECONDS) {
                @unlink($file);
            }
        }
    }
}

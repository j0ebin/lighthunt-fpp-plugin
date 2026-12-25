<?php
namespace LightHunt;

/**
 * Visitors change the lights, on one WLED controller the owner names.
 *
 * The owner's look comes back without us. Every color goes out as a WLED playlist with one entry: hold for N seconds,
 * then apply the owner's look. WLED runs that timer itself, so the look returns with this process dead, the player off
 * or the internet gone.
 *
 * Two of WLED's 250 preset slots are ours. HOLD changes nothing. While WLED names it as the current preset, nobody has
 * changed a section since our last command. Brightness and nightlights don't clear it, so those are compared as well. LOOK
 * is a copy of the owner's look, written only when that look isn't already saved as a preset.
 *
 * What only a living player can fix: a preset that holds less than a whole look, or a tap on an effect, stops WLED's timer.
 * If that happens while a color is on and this player is dead, the color stays until someone changes the lights.
 *
 * ponytail: one controller per show. Two need a list in lights.json and one step per entry.
 */

const LH_LIGHTS_GAP = 1.2;         // seconds between two changes. The promise is one a second; the rest covers a slow network
const LH_LIGHTS_MAX_HOLD = 45;     // the longest a color lasts without a new command
const LH_LIGHTS_BATTLE_HOLD = 7;   // in a battle: how long the roof waits for our next word
const LH_LIGHTS_OWNER_REST = 600;  // leave the lights alone this long after the owner changes them in WLED
const LH_LIGHTS_MIN_VID = 2412100; // WLED 0.15.0. Before it, a preset the owner taps doesn't stop a running timer
const LH_LIGHTS_PERCENT = 98;      // WLED's effect that fills a section from one end, for battles
const LH_LIGHTS_HOLD_NAME = 'Light Hunt has the lights';
const LH_LIGHTS_LOOK_NAME = 'Light Hunt: your look';

/** A device on the owner's own network, as host or host:port, or null. */
function lh_lights_address($text)
{
    $a = preg_replace('#^http://#', '', rtrim(strtolower(trim((string) $text)), '/'));
    if (!preg_match('/^([a-z0-9.-]{1,80})(:\d{1,5})?$/D', $a, $m)) return null;
    if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $m[1]) ? $a : null;
    }
    return preg_match('/^[a-z0-9-]+\.local$/D', $m[1]) ? $a : null;
}

/** Which LEDs a section covers. The same number can mean other lights after the owner loads a preset. */
function lh_lights_span($s)
{
    return array((int) ($s['start'] ?? 0), (int) ($s['stop'] ?? 0), (int) ($s['startY'] ?? 0), (int) ($s['stopY'] ?? 0));
}

/** What answers there: its sections, or why it can't be used. Reads only. */
function lh_lights_probe($io)
{
    $all = $io['wled']('GET', '/json', null);
    $info = is_array($all) ? ($all['info'] ?? array()) : array();
    if (($info['brand'] ?? '') !== 'WLED') return array('error' => 'No WLED controller answered at that address.');
    if ((int) ($info['vid'] ?? 0) < LH_LIGHTS_MIN_VID) {
        return array('error' => 'This controller runs WLED ' . lh_clip((string) ($info['ver'] ?? '?'), 20) . '. Update it to 0.15 or newer first.');
    }
    $sections = array();
    foreach ($all['state']['seg'] ?? array() as $i => $s) {
        if (($s['stop'] ?? 0) <= ($s['start'] ?? 0)) continue;
        $id = (int) ($s['id'] ?? $i);
        $name = trim((string) ($s['n'] ?? ''));
        $sections[] = array('id' => $id, 'name' => $name !== '' ? lh_clip($name, 40) : 'Segment ' . $id, // WLED's own name for it
            'at' => lh_lights_span($s), 'leds' => $s['stop'] - $s['start'], 'frozen' => !empty($s['frz']));
    }
    return array('name' => lh_clip((string) ($info['name'] ?? 'WLED'), 40), 'version' => (string) ($info['ver'] ?? ''), 'mac' => (string) ($info['mac'] ?? ''),
        'sections' => $sections, 'battles' => ($all['effects'][LH_LIGHTS_PERCENT] ?? '') === 'Percent');
}

/**
 * Finds or makes our two preset slots, once, at setup. $backup gets the owner's presets first and must say it kept them:
 * WLED warns that writing presets can damage the file. Returns array('hold' => id, 'look' => id) or array('error' => text).
 */
function lh_lights_install($io, $backup)
{
    $before = $io['wled']('GET', '/presets.json', null);
    if (!is_array($before)) return array('error' => 'WLED did not answer when asked for its presets.');
    if (!$backup($before)) return array('error' => lh_cant_save_message());
    $hold = $look = null;
    foreach ($before as $id => $p) {
        if (($p['n'] ?? '') === LH_LIGHTS_HOLD_NAME) $hold = (int) $id;
        if (($p['n'] ?? '') === LH_LIGHTS_LOOK_NAME) $look = (int) $id;
    }
    for ($id = 250; $id > 0; $id--) {
        if (isset($before[$id])) continue;
        if (!$hold) $hold = $id;
        elseif (!$look && $id !== $hold) $look = $id;
    }
    if (!$hold || !$look) return array('error' => 'WLED has no free preset slots. Delete two presets in WLED, then try again.');
    if (isset($before[$hold])) return array('hold' => $hold, 'look' => $look);
    // "seg": [] changes no light, but a preset with no known key at all never becomes the current one.
    $io['wled']('POST', '/json/state', array('psave' => $hold, 'n' => LH_LIGHTS_HOLD_NAME, 'o' => true, 'seg' => array()));
    $io['sleep'](1);
    $after = $io['wled']('GET', '/presets.json', null);
    if (!isset($after[$hold])) return array('error' => 'WLED did not save the preset Light Hunt needs. If WLED has a settings PIN, unlock it and try again.');
    foreach ($before as $id => $p) {
        if (($after[$id] ?? null) !== $p) return array('error' => 'WLED changed one of your presets while saving. A copy of all of them is on this player, in plugindata/lighthunt-fpp-plugin, in the file that starts with lights-presets.');
    }
    return array('hold' => $hold, 'look' => $look);
}

/** $now: this process may be a restart, and the one before it may have changed the lights a moment ago. */
function lh_lights_new_state($now)
{
    return array('changedAt' => $now, 'holding' => false, 'song' => false, 'sure' => false, 'holdUntil' => 0, 'bri' => null, 'was' => null, 'end' => null, 'sent' => array(), 'restore' => array(),
        'presets' => null, 'pmt' => null, 'pick' => null, 'battle' => null, 'fill' => null, 'ownerUntil' => 0, 'busyUntil' => 0, 'state' => 'setup', 'fails' => 0);
}

/** Does applying this preset put back everything we change on every one of these sections? One can hold only a brightness, some sections, or no palette. */
function lh_lights_full($presets, $id, $sections, $inList = false)
{
    $p = $presets[$id] ?? array();
    if (isset($p['playlist'])) {
        $ps = $inList ? array() : (array) ($p['playlist']['ps'] ?? array());
        foreach ($ps as $entry) if (!lh_lights_full($presets, $entry, $sections, true)) return false;
        return (bool) $ps;
    }
    $seg = array_column((array) ($p['seg'] ?? array()), null, 'id');
    foreach ($sections as $s) if (!isset($seg[$s]['fx'], $seg[$s]['sx'], $seg[$s]['ix'], $seg[$s]['pal'], $seg[$s]['col'])) return false;
    return true;
}

/**
 * What the controller says, or null. A lost answer is asked for once more, because Wi-Fi drops them. Another WLED at this
 * address (the router gave it away) is not ours to read or change.
 */
function lh_lights_see($cfg, $io)
{
    $si = $io['wled']('GET', '/json/si', null) ?: $io['wled']('GET', '/json/si', null);
    if (!isset($si['state'], $si['info'])) return null;
    return ($si['info']['mac'] ?? '') === $cfg['mac'] ? $si : array('other' => true);
}

/** The owner's look as text, to notice when they change it. Null while it's off, not theirs, or can't be read. */
function lh_lights_print($si, $cfg)
{
    $st = $si['state'] ?? array();
    $list = $st['pl'] ?? -1;
    if (empty($st['on']) || ($st['ps'] ?? -1) === $cfg['hold'] || $list === 0) return null;
    if ($list > 0) return "playlist $list"; // it moves on by itself
    $what = array_flip(array('id', 'on', 'bri', 'fx', 'sx', 'ix', 'pal', 'col'));
    return json_encode(array($st['bri'] ?? null, array_map(function ($s) use ($what) { return array_intersect_key($s, $what); }, $st['seg'] ?? array())));
}

/** One of PLAYER_STATES in src/lib/lights/colors.ts. 'ready' is the only one in which we may change anything. */
function lh_lights_read($si, $cfg, $L, $now)
{
    if (isset($si['other'])) return 'setup';
    if (!isset($si['state'])) return 'unreachable';
    $st = $si['state'];
    if (!empty($si['info']['live'])) return 'show';
    if (empty($st['on']) || empty($st['bri'])) return 'dark';
    if ($now < $L['ownerUntil']) return 'owner';
    if (!empty($st['udpn']['send'])) return 'sync'; // other controllers copy this one, so a color would reach lights the owner never picked
    if (!empty($st['nl']['on']) || $now < $L['busyUntil']) return 'busy';
    $ours = ($st['ps'] ?? -1) === $cfg['hold'];
    if ($ours && !$L['holding']) return 'busy'; // from before a restart. WLED ends it by itself
    if (!$ours && ($st['pl'] ?? -1) === 0) return 'busy'; // a playlist some app sent, which we couldn't start again
    $seg = array_column((array) ($st['seg'] ?? array()), null, 'id');
    foreach ($cfg['sections'] as $s) {
        if (!isset($seg[$s['id']]) || lh_lights_span($seg[$s['id']]) !== $s['at']) return 'setup'; // the owner changed the sections in WLED
        if (!empty($seg[$s['id']]['frz'])) return 'busy';
    }
    return 'ready';
}

/** Did WLED's timer end our color, or did a person or a WLED schedule change something? They always win. */
function lh_lights_notice(&$L, $cfg, $io, $si)
{
    $now = $io['now']();
    if (!$L['holding']) {
        $is = lh_lights_print($si, $cfg);
        if ($is !== null && $L['was'] !== null && $is !== $L['was']) $L['ownerUntil'] = $now + LH_LIGHTS_OWNER_REST;
        $L['was'] = $is;
        return;
    }
    $L['was'] = null;
    if (!isset($si['state'])) return;
    // While a show streams to it, WLED runs no timer and loads no preset. The way back waits for the end of the song, and so do we.
    if (!empty($si['info']['live'])) {
        $L['song'] = true;
        return;
    }
    if ($L['song']) $L['holdUntil'] = max($L['holdUntil'], $now); // what ran out during the song ends now
    $L['song'] = false;
    $st = $si['state'];
    $list = $st['pl'] ?? -1;
    $seg = array_column((array) ($st['seg'] ?? array()), null, 'id');
    $ours = array(); // sections that still show what we sent
    foreach ($L['sent'] as $id => $s) {
        if (($seg[$id]['fx'] ?? null) === $s['fx'] && array_slice($seg[$id]['col'][0] ?? array(), 0, 3) === $s['col'][0]) $ours[] = $id;
    }
    if (($st['ps'] ?? -1) === $cfg['hold']) {
        // Nobody changed a section. But a nightlight stops the timer, a new brightness would be undone by it, and one that
        // ran out seconds ago with our color still up had nothing to go back to: someone deleted that preset.
        if (empty($st['nl']['on']) && ($st['bri'] ?? null) === $L['bri'] && $now < $L['holdUntil'] + 5) {
            if (!$L['sure'] && !$ours) $L['pick'] = null; // the last message never arrived, so it goes out again
            // In a battle a lost message can look like the one before it, so WLED may be counting down the older one.
            if ($L['battle'] === null) $L['sure'] = true;
            return;
        }
        $ours = array_keys($L['sent']);
    } elseif (lh_lights_full((array) $L['presets'], $list > 0 ? $list : ($st['ps'] ?? -1), array_keys($L['sent']))) {
        $ours = array(); // a whole look of their own, whatever it shows
    }
    // Our clock starts when WLED answers, so WLED can finish a little before we expect. Not sure: the message may never have arrived.
    if (!$ours && $list !== 0 && (!$L['sure'] || $now > $L['holdUntil'] - 1.5)) {
        if (!$L['sure']) $L['pick'] = null;
        $L['holding'] = false;
        $L['changedAt'] = max($L['changedAt'], min($now, $L['holdUntil']));
        return;
    }
    $L['ownerUntil'] = $now + LH_LIGHTS_OWNER_REST;
    $L['changedAt'] = $now;
    $L['holding'] = false;
    if (!$ours && $list !== 0) return; // they loaded a whole look, and WLED dropped our timer for it
    // Stop our timer, which would undo what they just did, and put back the sections they left alone. If it already stopped,
    // nothing else ever puts those back, so this is tried at every look until WLED answers.
    $back = array_values(array_intersect_key($L['restore'], array_flip($ours)));
    $io['sleep'](LH_LIGHTS_GAP);
    $L['holding'] = !is_array($io['wled']('POST', '/json/state', array('playlist' => new \stdClass()) + ($back ? array('seg' => $back) : array())));
    $L['changedAt'] = $io['now']();
}

/** Waits until a change is allowed. WLED ending a color by itself counts as one. */
function lh_lights_wait(&$L, $io)
{
    $left = $L['holdUntil'] - $io['now']();
    if ($L['holding'] && $left < 1) {
        $io['sleep'](max(0, $left) + 0.1);
        $L['changedAt'] = max($L['changedAt'], $L['holdUntil']);
    }
    $io['sleep'](max(0, $L['changedAt'] + LH_LIGHTS_GAP - $io['now']()));
}

/** The preset that brings back what the lights show now, saving a copy if there isn't one. Null: we can't promise that, so don't touch them. False: no answer. */
function lh_lights_look(&$L, $cfg, $io, $si)
{
    $st = $si['state'];
    $ids = array_column($cfg['sections'], 'id');
    $pmt = $si['info']['fs']['pmt'] ?? null; // when the presets were last saved
    if (!is_array($L['presets']) || !$pmt || $pmt !== $L['pmt']) {
        $L['presets'] = $io['wled']('GET', '/presets.json', null);
        $L['pmt'] = $pmt;
    }
    if (!is_array($L['presets'])) return false;
    $end = null;
    // Loading a preset again also loads its brightness, and WLED still names it after the owner dims the lights.
    $dimmed = ($L['presets'][$st['ps'] ?? -1]['bri'] ?? $st['bri']) !== $st['bri'];
    if (($st['pl'] ?? -1) > 0) {
        if ($dimmed || !lh_lights_full($L['presets'], $st['pl'], $ids)) return null;
        $end = $st['pl'];
    } elseif (($st['ps'] ?? -1) > 0 && !$dimmed && lh_lights_full($L['presets'], $st['ps'], $ids)) {
        $end = $st['ps'];
    } else {
        $slot = $L['presets'][$cfg['look']]['n'] ?? LH_LIGHTS_LOOK_NAME;
        if ($slot !== LH_LIGHTS_LOOK_NAME) return null; // the owner saved something of theirs there
        $io['wled']('POST', '/json/state', array('psave' => $cfg['look'], 'n' => LH_LIGHTS_LOOK_NAME, 'ib' => true, 'sb' => true));
        $now = array_column($st['seg'], null, 'id');
        for ($try = 0; $try < 4 && !$end; $try++) { // WLED saves in its own time. No color until the copy is really there
            $io['sleep'](0.7);
            $L['presets'] = $io['wled']('GET', '/presets.json', null);
            $L['pmt'] = null;
            if (!is_array($L['presets']) || !lh_lights_full($L['presets'], $cfg['look'], $ids)) continue;
            $saved = array_column($L['presets'][$cfg['look']]['seg'], null, 'id');
            $end = ($L['presets'][$cfg['look']]['bri'] ?? null) === $st['bri'] ? $cfg['look'] : null;
            foreach ($ids as $id) if ($saved[$id]['fx'] !== $now[$id]['fx'] || $saved[$id]['col'] != $now[$id]['col']) $end = null;
        }
        if (!$end) return null;
    }
    $from = $L['presets'][$end];
    if (isset($from['playlist'])) $from = $L['presets'][$from['playlist']['ps'][0]];
    $L['restore'] = array_column($from['seg'], null, 'id');
    return $end;
}

/** One command: the new look of some sections and, in the same request, the timer that brings the owner's look back. */
function lh_lights_send(&$L, $cfg, $io, $seg, $seconds)
{
    lh_lights_wait($L, $io);
    $si = lh_lights_see($cfg, $io); // the owner may have changed something since the last look
    lh_lights_notice($L, $cfg, $io, $si);
    if (!$L['holding']) lh_lights_wait($L, $io); // WLED may have ended one just now
    if (lh_lights_read($si, $cfg, $L, $io['now']()) !== 'ready') return false;
    $end = $L['holding'] ? $L['end'] : lh_lights_look($L, $cfg, $io, $si);
    if ($end === null) $L['busyUntil'] = $io['now']() + 60;
    if (!$end) return false;
    $ok = $io['wled']('POST', '/json/state', array('tt' => 7, 'udpn' => array('nn' => true), 'seg' => $seg,
        'playlist' => array('ps' => array($cfg['hold']), 'dur' => array((int) round($seconds * 10)), 'transition' => array(7), 'repeat' => 1, 'end' => $end)));
    // Counted from the answer, so a slow network makes the gaps longer, never shorter.
    $L['changedAt'] = $io['now']();
    $L['holdUntil'] = $L['changedAt'] + $seconds;
    if (!$L['holding']) $L['sent'] = array();
    $L['holding'] = true;
    $L['sure'] = is_array($ok);
    $L['bri'] = $si['state']['bri'];
    $L['end'] = $end;
    $L['sent'] = array_column($seg, null, 'id') + $L['sent'];
    return true;
}

/** Puts the owner's look back now instead of when the timer runs out. The next look sees that it worked and ends the hold. */
function lh_lights_give_back(&$L, $cfg, $io)
{
    if (!$L['holding']) return;
    lh_lights_wait($L, $io);
    $si = lh_lights_see($cfg, $io);
    lh_lights_notice($L, $cfg, $io, $si);
    if (!$L['holding'] || !empty($si['info']['live']) || ($si['state']['ps'] ?? -1) !== $cfg['hold'] || $io['now']() < $L['ownerUntil']) return;
    $io['wled']('POST', '/json/state', array('ps' => $L['end']));
    $L['changedAt'] = $io['now']();
    $L['holdUntil'] = min($L['holdUntil'], $L['changedAt']);
}

/** The server's color, held to what this player allows: at most half of full white, so no more than half the power. */
function lh_lights_rgb($rgb)
{
    if (!is_array($rgb) || count($rgb) !== 3) return null;
    $rgb = array_map(function ($c) { return max(0, min(255, (int) $c)); }, array_values($rgb));
    $over = array_sum($rgb) / 383;
    return $over > 1 ? array_map(function ($c) use ($over) { return (int) floor($c / $over); }, $rgb) : $rgb;
}

/**
 * A color battle: team A's color fills the section from one end and team B's has the rest. WLED's own "Percent" effect draws
 * it and glides from one share to the next. The same message starts it, moves it and keeps it going, because WLED doesn't
 * restart an effect that is already on.
 *
 * Called only after a good answer from Light Hunt, so with the connection gone nobody renews the hold and WLED puts the
 * owner's look back within 7 seconds.
 */
function lh_lights_battle(&$L, $cfg, $io, $b)
{
    $over = ($b['phase'] ?? '') === 'over';
    $round = $b['id'] . ($over ? ' over' : '');
    // A visitor's color may still be on every section. Twice, because the message can get lost.
    for ($try = 0; $try < 2 && $L['battle'] === null; $try++) lh_lights_give_back($L, $cfg, $io);
    $first = $L['battle'] !== $round;
    if (!$first && $over) return; // the winner's roof ends by itself
    $L['battle'] = $round;
    $fill = ($b['phase'] ?? '') === 'intro' ? 0 : max(0, min(100, (int) ($b['share'] ?? 50)));
    $colors = array(lh_lights_rgb($b['a'] ?? null), lh_lights_rgb($b['b'] ?? null), array(0, 0, 0));
    if (!$colors[0] || !$colors[1]) return;
    $now = $io['now']();
    $moved = $fill !== $L['fill'] && $now - $L['changedAt'] >= 2;
    if ($L['holding'] && !$first && !$moved && $L['holdUntil'] - $now > LH_LIGHTS_BATTLE_HOLD - 3) return;
    $seg = array('id' => $cfg['battle'], 'on' => true, 'fx' => LH_LIGHTS_PERCENT, 'pal' => 0, 'o1' => false, 'col' => $colors,
        'sx' => $over ? 40 : 12, 'ix' => $fill);
    if (!$over) {
        if (lh_lights_send($L, $cfg, $io, array($seg), LH_LIGHTS_BATTLE_HOLD)) $L['fill'] = $fill;
        return;
    }
    // Light Hunt names the winner for 5 seconds, so a lost message goes out again right away and not at the next check-in.
    for ($try = 0; $try < 3 && $io['now']() - $now < 4; $try++) {
        if ($try) $io['sleep'](0.5);
        if (lh_lights_send($L, $cfg, $io, array($seg), $try ? 3 : 5) && $L['sure']) return;
    }
}

/** One round: look at the lights, tell Light Hunt, do what it says. Returns seconds until the next one. */
function lh_lights_step(&$L, $cfg, $io)
{
    $si = lh_lights_see($cfg, $io);
    lh_lights_notice($L, $cfg, $io, $si);
    $L['state'] = lh_lights_read($si, $cfg, $L, $io['now']());
    $names = array_column($cfg['sections'], 'name', 'id');
    $work = $io['server'](array('state' => $L['state'], 'sections' => array_values($names))
        + (isset($cfg['battle'], $names[$cfg['battle']]) ? array('battleSection' => $names[$cfg['battle']]) : array()));
    if (!is_array($work)) { // nothing to do about the lights: WLED ends the hold by itself
        $L['fails']++;
        return $L['holding'] ? 2 : min(30, 2 ** min(5, $L['fails']));
    }
    $L['fails'] = 0;
    $show = $work['show'] ?? null;
    $battle = isset($cfg['battle'], $work['battle']['id']) ? $work['battle'] : null;
    if (!$battle) $L['battle'] = $L['fill'] = null;
    if (!empty($work['stop'])) {
        $L['pick'] = null; // if the server hands the same pick out again, it wants it shown
        lh_lights_give_back($L, $cfg, $io);
    } elseif ($battle) {
        if ($L['state'] === 'ready') lh_lights_battle($L, $cfg, $io, $battle);
    } elseif ($L['state'] === 'ready' && isset($show['id'], $show['rgb'], $show['seconds']) && $show['id'] !== $L['pick']) {
        $rgb = lh_lights_rgb($show['rgb']);
        $seg = array();
        foreach ($cfg['sections'] as $s) {
            $seg[] = array('id' => $s['id'], 'on' => true, 'fx' => 0, 'pal' => 0, 'col' => array($rgb, array(0, 0, 0), array(0, 0, 0)));
        }
        $sent = $rgb && lh_lights_send($L, $cfg, $io, $seg, max(2, min(LH_LIGHTS_MAX_HOLD, (int) $show['seconds'])));
        // Nothing went out: try again at the next check-in, while its turn lasts. Not when the look couldn't be saved, because
        // every try could write a preset.
        $L['pick'] = $sent || !$rgb || $io['now']() < $L['busyUntil'] ? $show['id'] : null;
    }
    return max(1, min(600, (int) ($work['every'] ?? 15)));
}

/** On, with an address, sections and our two preset slots. Null: this player changes no lights. */
function lh_lights_config()
{
    $c = lh_read_json('lights.json');
    return !empty($c['on']) && !empty($c['address']) && !empty($c['mac']) && !empty($c['sections']) && !empty($c['hold']) && !empty($c['look']) ? $c : null;
}

/** The real thing: WLED at the owner's address, Light Hunt, and the clock. */
function lh_lights_io($address, $key)
{
    return array(
        'now' => function () { return hrtime(true) / 1e9; },
        'sleep' => function ($s) { if ($s > 0) usleep((int) ($s * 1e6)); },
        'wled' => function ($method, $path, $body) use ($address) {
            $r = lh_http($method, 'http://' . $address . $path, array('Content-Type: application/json'), $body === null ? null : json_encode($body), 3);
            return $r['code'] === 200 ? $r['json'] : null;
        },
        'server' => function ($report) use ($key) {
            $r = lh_post_json('/api/relay/lights', $report, $key);
            return $r['code'] === 200 ? $r['json'] : null;
        },
    );
}

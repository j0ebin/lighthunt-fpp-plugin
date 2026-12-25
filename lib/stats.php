<?php
/**
 * "Only count my show in Light Show Stats": the owner's switch (stats.json, off unless they turn it on) and the
 * once-a-day hardware counts that go with it.
 *
 * While it is on, reports carry statsOnly, and voting, the sign, announcements, automatic thanks, schedule
 * sync and the Show doctor summary are all treated as off. Their own settings files are not touched, so
 * turning it off brings the owner's earlier choices back.
 *
 * Privacy: the counts are totals and a fixed list of controller types. Addresses are read only to count
 * controllers apart. No address, host name, description or model name is ever put in what is sent.
 */

namespace LightHunt;

const LH_HARDWARE_SECONDS = 86400;
const LH_HARDWARE_RETRY_SECONDS = 3600;

function lh_stats_only()
{
    $s = lh_read_json('stats.json');
    return is_array($s) && isset($s['enabled']) && $s['enabled'] === true;
}

/**
 * ['pixels' => int, 'outputs' => int, 'controllers' => [['type' => string, 'count' => int], ...]] from FPP's channel
 * output files. Null when a file is there but can't be read, or when nothing is set up: better to send nothing
 * than zeros.
 *
 * outputs     = pixel ports with pixels on them, network output rows that are on, LED panel and serial outputs.
 * pixels      = pixels on those ports, plus network and LED panel channels / 3 (all FPP knows about them).
 * controllers = network controllers by protocol, pixel string boards, LED panels, serial adapters.
 */
function lh_stats_hardware($cfgDir)
{
    $protocols = array(0 => 'E1.31', 1 => 'E1.31', 2 => 'ArtNet', 3 => 'ArtNet', 4 => 'DDP', 5 => 'DDP', 6 => 'KiNet', 7 => 'KiNet', 8 => 'Twinkly');
    $channels = 0;
    $pixels = 0;
    $outputs = 0;
    $counts = array();
    $seen = array(); // "type|address", so one controller with many universes counts once
    foreach (array('co-universes.json', 'co-pixelStrings.json', 'co-bbbStrings.json', 'co-other.json', 'channeloutputs.json') as $file) {
        if (!file_exists($cfgDir . '/' . $file)) {
            continue;
        }
        $doc = lh_doc_read_json_file($cfgDir . '/' . $file);
        if (!isset($doc['channelOutputs']) || !is_array($doc['channelOutputs'])) {
            return null;
        }
        foreach ($doc['channelOutputs'] as $out) {
            if (!is_array($out) || empty($out['enabled'])) {
                continue;
            }
            $kind = isset($out['type']) ? (string) $out['type'] : '';
            if (isset($out['universes']) && is_array($out['universes'])) {
                foreach ($out['universes'] as $u) {
                    if (!is_array($u) || (isset($u['active']) && empty($u['active']))) {
                        continue;
                    }
                    $code = isset($u['type']) ? (int) $u['type'] : -1;
                    if (!isset($protocols[$code])) {
                        continue;
                    }
                    $size = isset($u['channelCount']) ? (int) $u['channelCount'] : (isset($u['size']) ? (int) $u['size'] : 0);
                    $channels += max(0, $size) * lh_doc_universe_count($u);
                    $outputs++;
                    $type = $protocols[$code];
                    // Multicast and broadcast have no address of their own: all of one protocol count as one.
                    $address = $code === 0 || $code === 2 || !isset($u['address']) ? '' : trim((string) $u['address']);
                    $seen[$type . '|' . $address] = $type;
                }
                continue;
            }
            $ports = 0;
            $isStrings = false;
            foreach (isset($out['outputs']) && is_array($out['outputs']) ? $out['outputs'] : array() as $port) {
                $onPort = 0;
                foreach (is_array($port) ? $port : array() as $k => $strings) {
                    // virtualStrings, plus virtualStringsB and so on behind a smart receiver.
                    if (strpos((string) $k, 'virtualStrings') !== 0 || !is_array($strings)) {
                        continue;
                    }
                    $isStrings = true;
                    foreach ($strings as $s) {
                        $onPort += isset($s['pixelCount']) ? max(0, (int) $s['pixelCount']) : 0;
                    }
                }
                $pixels += $onPort;
                $ports += $onPort > 0 ? 1 : 0;
            }
            if ($isStrings) {
                if ($ports > 0) {
                    $outputs += $ports;
                    $counts['Pixel strings'] = (isset($counts['Pixel strings']) ? $counts['Pixel strings'] : 0) + 1;
                }
                continue;
            }
            // Anything else FPP can drive (virtual displays, GPIO pins) is not a light controller.
            if (stripos($kind, 'LEDPanel') === 0) {
                $type = 'LED panels';
                $channels += isset($out['channelCount']) ? max(0, (int) $out['channelCount']) : 0;
            } elseif (preg_match('/serial|dmx|renard|pixelnet|^lor/i', $kind)) {
                $type = 'Serial';
            } else {
                continue;
            }
            $outputs++;
            $counts[$type] = (isset($counts[$type]) ? $counts[$type] : 0) + 1;
        }
    }
    foreach ($seen as $type) {
        $counts[$type] = (isset($counts[$type]) ? $counts[$type] : 0) + 1;
    }
    if (!$counts) {
        return null;
    }
    ksort($counts, SORT_STRING);
    $controllers = array();
    foreach ($counts as $type => $count) {
        $controllers[] = array('type' => $type, 'count' => $count);
    }
    return array('pixels' => $pixels + intdiv($channels, 3), 'outputs' => $outputs, 'controllers' => $controllers);
}

function lh_hardware_new_state()
{
    return array('key' => null, 'next' => 0, 'unreadable' => false);
}

/**
 * The poller's part, after lh_tick. Sends once a day, only in stats-only mode and only while the now-playing
 * reports are getting through (so never from a multisync remote, a copied card or a refused pairing).
 * $P is lh_tick's state. $io: 'gather' => fn(): array|null, 'post' => fn(path, body, key): http result.
 */
function lh_hardware_tick(&$H, $P, $mono, $io)
{
    $cfg = lh_config();
    if (!$cfg || !lh_stats_only()) {
        $H = lh_hardware_new_state(); // switched on again, or paired again: send at once
        return;
    }
    if ($P['lastOk'] !== true || $P['notice'] !== null || $P['key'] !== $cfg['key'] || $P['rejected'] === $cfg['key']) {
        return;
    }
    if ($H['key'] !== $cfg['key']) {
        $H = array('key' => $cfg['key']) + lh_hardware_new_state();
    }
    if ($mono < $H['next']) {
        return;
    }
    $H['next'] = $mono + LH_HARDWARE_RETRY_SECONDS;
    $body = call_user_func($io['gather']);
    if ($body === null) {
        if (!$H['unreadable']) {
            lh_log('No hardware counts sent: Falcon Player\'s channel output settings are empty or unreadable.');
        }
        $H['unreadable'] = true;
        return;
    }
    $H['unreadable'] = false;
    $r = call_user_func($io['post'], '/api/relay/hardware', $body, $cfg['key']);
    if ($r['code'] === 200 || $r['code'] === 201 || $r['code'] === 204) {
        $H['next'] = $mono + LH_HARDWARE_SECONDS;
    } elseif ($r['code'] === 429 && isset($r['retryAfter'])) {
        $H['next'] = $mono + max(LH_HARDWARE_RETRY_SECONDS, lh_retry_after($r['retryAfter']));
    }
}

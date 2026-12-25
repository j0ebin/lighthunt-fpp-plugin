<?php
namespace LightHunt {
    require_once __DIR__ . '/voice.php';

    const LH_AA_PLAY = 'Announcement Assistant - Play';
    const LH_AA_ACTIONS = array('welcome', 'parking', 'thanks', 'closing', 'reminder');

    // Called by the web page and the local voice worker. The poller never waits for audio or contacts another plugin.
    function lh_aa_http($path, $data = null)
    {
        return $data === null
            ? lh_http('GET', lh_fpp_url() . $path, array(), null, 1)
            : lh_http('POST', lh_fpp_url() . $path, array('Content-Type: application/json'), json_encode($data), 2);
    }

    function lh_aa_pair()
    {
        $pair = lh_config();
        $status = lh_read_json('status.json');
        if (!$pair || (($status['result'] ?? '') === 'revoked'
            && ($status['updatedAt'] ?? 0) >= strtotime($pair['pairedAt'] ?? ''))) {
            return null;
        }
        return $pair;
    }

    function lh_aa_probe($pair, $http)
    {
        if (!$pair) return array('error' => 'Pair this player on the Overview tab to use announcements.');
        $r = $http('/api/fppd/status');
        $st = $r['json'] ?? null;
        if ($r['code'] !== 200 || !is_array($st)) return array('error' => 'Falcon Player is unavailable. Try again when it is running.');
        if (!is_string($st['version'] ?? null) || !preg_match('/^v?(\d+)(\.|$)/i', $st['version'], $v) || (int) $v[1] < 9) {
            return array('error' => 'Manual announcements require Falcon Player 9 or later.');
        }
        if (lh_fpp_is_remote($st) || (!empty($pair['uuid']) && $pair['uuid'] !== lh_fpp_uuid($st))) {
            return array('error' => 'Use the paired main player for announcements.');
        }
        $r = $http('/api/plugin/fpp-AnnouncementAssistant/slots');
        if ($r['code'] !== 200 || !is_array($r['json'])) {
            return array('error' => 'Install or update Announcement Assistant in Plugin Manager, then refresh the slots.');
        }
        $slots = array();
        foreach ($r['json'] as $row) {
            $i = $row['index'] ?? null;
            $label = $row['label'] ?? null;
            if (!is_int($i) || $i < 0 || $i > 5 || !is_string($label) || trim($label) === '' || isset($slots[$i])) {
                return array('error' => 'Announcement Assistant returned an invalid slot list. Check its settings.');
            }
            $slots[$i] = array('index' => $i, 'label' => $label);
        }
        if (!$slots) return array('error' => 'Set up a recording in Announcement Assistant, then refresh the slots.');
        // The plural path describes a command. The singular GET would run it.
        $r = $http('/api/commands/' . rawurlencode(LH_AA_PLAY));
        if ($r['code'] !== 200 || ($r['json']['name'] ?? null) !== LH_AA_PLAY) {
            return array('error' => 'Falcon Player cannot find the Announcement Assistant Play command. Check the plugin installation.');
        }
        return array('slots' => $slots, 'player' => $st);
    }

    function lh_aa_matches($row, $expected)
    {
        return is_int($row['index'] ?? null) && $row['index'] === ($expected['index'] ?? null)
            && is_string($row['label'] ?? null) && $row['label'] === ($expected['label'] ?? null);
    }

    function lh_aa_settings($pair)
    {
        $config = lh_read_json('announcements.json');
        if (!$pair || ($config['pair'] ?? null) !== hash('sha256', $pair['key']) || !is_array($config['bindings'] ?? null)) {
            return array();
        }
        return $config['bindings'];
    }

    function lh_aa_read($http)
    {
        $pair = lh_aa_pair();
        $bindings = lh_aa_settings($pair);
        $probe = lh_aa_probe($pair, $http);
        return array('enabled' => (bool) $bindings, 'bindings' => $bindings,
            'rules' => lh_voice_config($pair) ?: array('enabled'=>false), 'summary'=>lh_voice_summary($pair, time()),
            'slots' => array_values($probe['slots'] ?? array()), 'error' => $probe['error'] ?? null);
    }

    // Settings and Play share one non-blocking lock. A slow or repeated click never builds a queue.
    function lh_aa_change($in, $play, $http)
    {
        $lock = @fopen(lh_file('announcement.lock'), 'c');
        if (!$lock) return array('error' => lh_cant_save_message());
        if (!flock($lock, LOCK_EX | LOCK_NB)) return array('error' => 'Another announcement request is in progress.');
        try {
            if (!$play && ($in['enabled'] ?? null) === false) {
                return lh_write_json('announcements.json', array()) ? array('ok' => true) : array('error' => lh_cant_save_message());
            }
            if ($play && lh_stats_only()) {
                return array('error' => 'Announcements are paused while this player only counts your show.');
            }
            $pair = lh_aa_pair();
            $saved = lh_aa_settings($pair);
            $action = $in['action'] ?? null;
            if ($play && (!in_array($action, LH_AA_ACTIONS, true) || !lh_aa_matches($in['slot'] ?? null, $saved[$action] ?? null))) {
                return array('error' => 'Save the slot assignment before playing a recording.');
            }
            $probe = lh_aa_probe($pair, $http);
            if (isset($probe['error'])) return $probe;
            if ($pair['key'] !== (lh_aa_pair()['key'] ?? null)) return array('error' => 'Pairing changed. Refresh the slots.');
            $rows = $play ? array($action => $saved[$action]) : ($in['bindings'] ?? null);
            if (!is_array($rows) || !$rows || (!$play && ($in['enabled'] ?? null) !== true)) {
                return array('error' => 'Choose at least one recording before enabling announcements.');
            }
            $bindings = array();
            foreach ($rows as $id => $row) {
                $index = $row['index'] ?? null;
                if (!in_array($id, LH_AA_ACTIONS, true) || !is_int($index) || !lh_aa_matches($row, $probe['slots'][$index] ?? null)) {
                    return array('error' => 'A slot changed. Refresh the slots, choose the recording and save again.');
                }
                $bindings[$id] = $probe['slots'][$index];
            }
            if (!$play) {
                $rules = lh_voice_rules($in['rules'] ?? array(), $bindings);
                if (isset($rules['error'])) return $rules;
                $config = array('pair' => hash('sha256', $pair['key']), 'bindings' => $bindings, 'rules' => $rules);
                return lh_write_json('announcements.json', $config) ? array('ok' => true) : array('error' => lh_cant_save_message());
            }

            $state = lh_read_json('status.json');
            if (!empty($state['intro']) || !empty($state['shoutout']) || in_array($state['voting'] ?? '', array('queued', 'intro'), true)) {
                return array('error'=>'Wait for the next song to start before playing a recording.');
            }
            $now = time();
            $cooldown = lh_voice_config($pair)['cooldown'] ?? 5;
            if (lh_voice_cooling($now, $cooldown)) {
                return array('error' => "Wait $cooldown seconds between announcements.");
            }
            $history = lh_voice_history($pair);
            if ($history === null) return array('error'=>'Cannot read the voice history.');
            return lh_voice_send($history, $action, $bindings[$action], $now, lh_show_zone(), $http);
        } finally {
            fclose($lock);
        }
    }

    function lh_aa_post($play)
    {
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        if ($contentType !== 'application/json' || ($_SERVER['HTTP_X_LIGHTHUNT_MANUAL'] ?? '') !== '1'
            || !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', array('same-origin', 'none'), true)) {
            return array('error' => 'Use the Announcements tab on this player.');
        }
        $in = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($in)) return array('error' => 'Invalid announcement request.');
        return lh_aa_change($in, $play, __NAMESPACE__ . '\\lh_aa_http');
    }
}

namespace {
    function lighthuntfpppluginAnnouncements()
    {
        return json(LightHunt\lh_aa_read('LightHunt\\lh_aa_http'));
    }
    function lighthuntfpppluginAnnouncementSetting()
    {
        return json(LightHunt\lh_aa_post(false));
    }
    function lighthuntfpppluginAnnounce()
    {
        return json(LightHunt\lh_aa_post(true));
    }
}

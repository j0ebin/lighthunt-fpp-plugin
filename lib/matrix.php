<?php
namespace LightHunt;

require_once __DIR__ . '/matrix-output.php';
require_once __DIR__ . '/matrix-render.php';

const LH_SIGN_MESSAGES = array('display', 'now', 'next', 'vote', 'request', 'intermission', 'winner', 'shoutout');

function lh_sign_clock()
{
    return (int) (hrtime(true) / 1e9);
}

function lh_sign_settings($in, $pair)
{
    $station = $in['station'] ?? '';
    if (!is_string($station) || !preg_match('/^\d{2,3}(\.\d)?$/D', $station) || $station < 87.5 || $station > 108) {
        return array('error'=>'Enter an FM frequency from 87.5 to 108.0.');
    }
    if (!lh_matrix_size($in['width'] ?? null, $in['height'] ?? null)
        || !in_array($in['layout'] ?? null, array('fm','text','qr','split'), true)) {
        return array('error'=>'Choose a panel size and layout.');
    }
    $timing = lh_show_options($in);
    if (isset($timing['error'])) return $timing;
    $messages = array();
    foreach (LH_SIGN_MESSAGES as $name) {
        if ($name === 'shoutout' && !is_file(lh_file(LH_SHOUT_PICKS))) continue; // the page hides it for a show without them
        if (is_array($in['messages'] ?? null) && in_array($name, $in['messages'], true)) $messages[] = $name;
    }
    return $timing + array(
        'width'=>$in['width'], 'height'=>$in['height'], 'layout'=>$in['layout'],
        'model'=>lh_matrix_model_name($in['model'] ?? null) ? $in['model'] : '',
        'dedicated'=>($in['dedicated'] ?? null) === true,
        'station'=>number_format((float) $station, 1, '.', ''), 'messages'=>$messages,
        'displayId'=>$pair['displayId'] ?? null, 'displayName'=>$pair['displayName'] ?? '',
    );
}

// Never use a preview scene for live output. The poller's last successful
// report limits the lifetime of every title and invitation.
function lh_sign_scene($cfg, $s, $now, $wall = null)
{
    $station = array('kind'=>'station');
    $show = $s['show'] ?? array();
    $window = lh_sign_window($cfg, $show, $wall ?? time());
    if ($window === 'idle' || $window === 'dark') return array('kind'=>'release','reason'=>$window);
    $left = (int) ($s['signUntil'] ?? 0) - $now;
    if (($s['result'] ?? '') !== 'ok' || $left < 1 || $left > 30
        || empty($cfg['displayId']) || ($s['signDisplay'] ?? null) !== $cfg['displayId']) {
        return array('kind'=>'station', 'local'=>true);
    }
    if ($cfg['layout'] === 'fm' || $cfg['layout'] === 'qr') return $station;
    if ($window === 'starting') return $station;
    if ($window === 'before') {
        $start = $show['next'] ?? $show['start'];
        return array('kind'=>'before','title'=>lh_show_time($start, $show['zone'], 'g:i A'));
    }
    if ($window === 'after') return array('kind'=>'after');
    $on = array_flip($cfg['messages']);
    // Older snapshots have no separate public title. Current snapshots never use a filename here.
    $song = array_key_exists('signTitle', $s) ? $s['signTitle'] : ($s['song'] ?? null);
    $next = array_key_exists('signNext', $s) ? $s['signNext'] : ($s['upNext'] ?? null);
    $vote = lh_voting_status($s, true, $now);
    if (isset($on['shoutout']) && ($s['state'] ?? '') === 'playing' && !empty($s['shoutName'])
        && $now >= ($s['shoutFrom'] ?? PHP_INT_MAX) && $now < ($s['shoutTo'] ?? 0)) {
        return array('kind'=>'shoutout', 'title'=>$s['shoutName']);
    }
    if ($window === 'intermission') return isset($on['intermission']) ? array('kind'=>'intermission') : $station;
    if (($s['state'] ?? '') === 'playing') {
        $winnerLeft = (int) ($s['winnerUntil'] ?? 0) - $now;
        if (isset($on['winner']) && $winnerLeft > 0 && $winnerLeft <= 8 && !empty($s['playedTitle'] ?? $song)) {
            return array('kind'=>'winner', 'title'=>$s['playedTitle'] ?? $song);
        }
        if (!empty($s['intro'])) {
            return $next && isset($on['next']) ? array('kind'=>'intro','title'=>$next) : $station;
        }
        if (!empty($s['intermission']) || $vote === 'intermission') {
            return isset($on['intermission']) ? array('kind'=>'intermission') : $station;
        }
        if ($window === 'last') return array('kind'=>'last');
        if (in_array($vote, array('paused','view_only','quiet','closing'), true)) return $station;
        if (in_array($vote, array('vote','request'), true) && isset($on[$vote])) return array('kind'=>$vote);
        if ($vote === 'queued') return $next && isset($on['next']) ? array('kind'=>'next','title'=>$next) : $station;
        $scenes = array();
        if (isset($on['now']) && $song) $scenes[] = array('kind'=>'now','title'=>$song);
        if (isset($on['next']) && $next && !empty($s['upNext']) && ($s['voting'] ?? null) !== 'vote') {
            $scenes[] = array('kind'=>'next','title'=>$next);
        }
        if ($scenes) return $scenes[intdiv($now, 8) % count($scenes)];
    }
    return isset($on['display']) ? array('kind'=>'display') : $station;
}

function lh_sign_frame($cfg, $scene)
{
    if ($scene['kind'] === 'release') {
        return array('rgb'=>str_repeat("\0", 3 * $cfg['width'] * $cfg['height']), 'width'=>$cfg['width'],
            'height'=>$cfg['height'], 'url'=>null, 'lines'=>array('Panel released'), 'warning'=>null);
    }
    if (!empty($scene['local'])) $cfg['layout'] = 'fm';
    return lh_matrix_render($cfg, $scene);
}

function lh_sign_pair($pair)
{
    return hash('sha256', json_encode(array($pair['key'], $pair['displayId'], $pair['pairedAt'] ?? '')));
}

function lh_sign_state()
{
    $cfg = lh_read_json('matrix.json');
    $live = lh_read_json('matrix-live.json');
    $mode = $cfg['mode'] ?? '';
    $owned = is_file(lh_file('matrix-lease.json'));
    if (($mode || $owned) && lh_stats_only()) {
        return array('active'=>$owned, 'message'=>'Paused while this player only counts your show.', 'mode'=>'');
    }
    $line = 'Off';
    if (!empty($cfg['error'])) $line = $cfg['error'];
    elseif (!$mode && $owned) $line = 'Release pending. Check the model in FPP.';
    elseif ($mode) {
        $line = 'Waiting for the sign renderer.';
        if (($owned || !empty($live['waiting'])) && ($live['id'] ?? null) === ($cfg['id'] ?? '')) {
            $age = lh_sign_clock() - (int) ($live['checked'] ?? 0);
            $line = $age >= 0 && $age <= 12 ? $live['message'] : 'No recent sign update. Check the model in FPP.';
        }
        if (!lh_daemon_running()) $line = 'The poller stopped. Check the model in FPP.';
    }
    return array('active'=>(bool) ($mode || $owned), 'message'=>$line, 'mode'=>$mode);
}

function lh_sign_off($cfg, $error = null, $http = null)
{
    unset($cfg['id'], $cfg['mode'], $cfg['start'], $cfg['error']);
    if ($error) $cfg['error'] = $error;
    if ($cfg && !lh_write_json('matrix.json', $cfg) && !@unlink(lh_file('matrix.json'))) {
        return array('error'=>lh_cant_save_message());
    }
    @unlink(lh_file('matrix-live.json'));
    return lh_matrix_release($http);
}

function lh_sign_change($in, $http = null)
{
    $action = $in['action'] ?? '';
    if ($action === 'release') return lh_sign_off(lh_read_json('matrix.json') ?: array(), null, $http);
    $pair = lh_config();
    $cfg = lh_sign_settings($in, $pair);
    if (isset($cfg['error'])) return $cfg;
    if ($action === 'preview') {
        $kind = $in['scene'] ?? 'station';
        if (!in_array($kind, array_merge(LH_SIGN_MESSAGES, array('before','last','after','intro')), true)) $kind = 'station';
        $scene = array('kind'=>$kind, 'title'=>$kind === 'now' ? 'Carol of the Bells' : 'Jingle Bells');
        if ($kind === 'before') $scene['title'] = '6:30 PM';
        if ($kind === 'shoutout') $scene['title'] = 'Emma';
        if (($in['scene'] ?? '') === 'live') $scene = lh_sign_scene($cfg, lh_read_json('status.json'), lh_sign_clock());
        $frame = lh_sign_frame($cfg, $scene);
        $frame['rgb'] = base64_encode($frame['rgb']);
        return $frame;
    }
    if ($action === 'save') {
        $existing = lh_read_json('matrix.json');
        if (is_array($existing) && !empty($existing['mode'])) {
            if ($cfg['model'] !== ($existing['model'] ?? '')
                || $cfg['width'] !== ($existing['width'] ?? null)
                || $cfg['height'] !== ($existing['height'] ?? null)
                || !$cfg['dedicated']) {
                return array('error'=>'Release the current sign before changing the model.');
            }
            $frame = lh_sign_frame($cfg, array('kind'=>'station'));
            if ($frame['warning']) return array('error'=>$frame['warning']);
            foreach (array('pair', 'uuid', 'mode', 'id', 'start') as $keep) {
                if (array_key_exists($keep, $existing)) $cfg[$keep] = $existing[$keep];
            }
        }
        if (!lh_write_json('matrix.json', $cfg)) return array('error'=>lh_cant_save_message());
        return array('ok'=>true);
    }
    if (!in_array($action, array('enable','test'), true)) return array('error'=>'Choose a sign action.');
    if (lh_stats_only()) return array('error'=>'The sign is paused while this player only counts your show.');
    if (empty($pair['displayId']) || empty($pair['uuid']) || !lh_daemon_running() || is_file(lh_file('stopped'))) {
        return array('error'=>'Pair this player and wait for its first report.');
    }
    $s = lh_read_json('status.json');
    if (!in_array($s['result'] ?? '', array('ok','offline'), true) || ($s['signDisplay'] ?? null) !== $pair['displayId']) {
        return array('error'=>'Wait for a report from this paired player.');
    }
    if ($action === 'test' && lh_sign_window($cfg, array(), time()) === 'dark') {
        return array('error'=>'Testing is unavailable during the sign blackout.');
    }
    if (lh_sign_state()['active']) return array('error'=>'Release the current sign first.');
    if (!$cfg['dedicated'] || !$cfg['model']) return array('error'=>'Choose a dedicated model and confirm it is free.');
    $list = lh_matrix_models($http);
    if ($list['error']) return array('error'=>$list['error']);
    $match = null;
    foreach ($list['models'] as $m) if ($m['name'] === $cfg['model']) $match = $m;
    if (!$match || $match['width'] !== $cfg['width'] || $match['height'] !== $cfg['height']) {
        return array('error'=>'Refresh the models and select the correct panel size.');
    }
    if ($match['error']) return array('error'=>$match['error']);
    $frame = lh_sign_frame($cfg, array('kind'=>'station'));
    if ($frame['warning']) return array('error'=>$frame['warning']);
    $cfg['pair'] = lh_sign_pair($pair);
    $cfg['uuid'] = $pair['uuid'];
    $cfg['mode'] = $action;
    $cfg['id'] = bin2hex(random_bytes(8));
    $cfg['start'] = lh_sign_clock();
    if (!lh_write_json('matrix.json', $cfg)) return array('error'=>lh_cant_save_message());
    return array('ok'=>true);
}

function lh_sign_step($now, $http = null)
{
    $cfg = lh_read_json('matrix.json');
    if (empty($cfg['mode']) || lh_stats_only()) { // the saved mode stays for when stats-only is switched off
        if (is_file(lh_file('matrix-lease.json'))) lh_matrix_release($http);
        return false;
    }
    $pair = lh_config();
    $s = lh_read_json('status.json');
    $live = lh_read_json('matrix-live.json');
    $testing = $cfg['mode'] === 'test';
    if (!$pair || empty($pair['displayId']) || ($cfg['pair'] ?? null) !== lh_sign_pair($pair)
        || in_array($s['result'] ?? '', array('cloned','remote','revoked','unpaired'), true)) {
        lh_sign_off($cfg, 'Check the pairing on this player.', $http);
        return false;
    }
    $same = ($live['id'] ?? null) === $cfg['id'];
    if ($testing && ($now < $cfg['start'] || $now - $cfg['start'] >= 25
        || ($same && $now >= $live['end']))) {
        lh_sign_off($cfg, null, $http);
        return false;
    }
    $scene = $testing ? array('kind'=>'station') : lh_sign_scene($cfg, $s, $now);
    if ($testing && lh_sign_window($cfg, array(), time()) === 'dark') {
        lh_sign_off($cfg, null, $http);
        return false;
    }
    if ($scene['kind'] === 'release') {
        if (lh_matrix_owned()) {
            $out = lh_matrix_release($http);
            if (!empty($out['error'])) {
                lh_sign_off($cfg, $out['error'], $http);
                return false;
            }
        }
        if (!$same || empty($live['waiting']) || $live['scene'] !== $scene['reason'] || $now - $live['checked'] >= 8) {
            $line = $scene['reason'] === 'dark' ? 'Blackout. Panel released.' : 'Waiting for the next show. Panel released.';
            lh_write_json('matrix-live.json', array('id'=>$cfg['id'], 'waiting'=>true, 'scene'=>$scene['reason'],
                'message'=>$line, 'checked'=>$now, 'end'=>0));
        }
        return true;
    }
    $key = hash('sha256', json_encode($scene));
    if ($same && $live['scene'] === $key && $now - $live['checked'] < 5 && lh_matrix_owned()) return true;
    $frame = lh_sign_frame($cfg, $scene);
    $out = $frame['warning'] ? array('error'=>$frame['warning']) : lh_matrix_write($cfg, $frame['rgb'], $http);
    if (!empty($out['error'])) {
        lh_sign_off($cfg, $out['error'], $http);
        return false;
    }
    $text = $testing ? 'Testing for 15 seconds' : (empty($scene['local']) ? 'Live' : 'Station only. Waiting for a fresh report');
    $saved = lh_write_json('matrix-live.json', array('id'=>$cfg['id'], 'scene'=>$key, 'checked'=>$now,
        'end'=>$same ? $live['end'] : $now + 15, 'message'=>$text . ' on ' . $cfg['model'] . '.'));
    if (!$saved) lh_sign_off($cfg, lh_cant_save_message(), $http);
    return $saved;
}

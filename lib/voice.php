<?php
namespace LightHunt;

// Only these local bindings may run automatically. Parking is always manual.
function lh_voice_rules($input, $bindings)
{
    if (($input['enabled'] ?? false) === false) return array('enabled'=>false);
    if ($input['enabled'] !== true) return array('error'=>'Choose whether to run voice rules.');
    $rules = array('enabled'=>true);
    $any = false;
    foreach (array('welcome','reminder','closing','thanks') as $id) {
        $rules[$id] = ($input[$id] ?? false) === true;
        if (!$rules[$id]) continue;
        if (empty($bindings[$id])) return array('error'=>'Choose a recording for each enabled rule.');
        $any = true;
    }
    if (!$any) return array('error'=>'Choose at least one automatic announcement.');
    foreach (array('interval'=>array(5,180,15), 'cooldown'=>array(5,3600,60),
        'maxReminders'=>array(1,24,4), 'maxThanks'=>array(1,60,6)) as $k=>$range) {
        $value = $input[$k] ?? $range[2];
        if (!is_int($value) || $value < $range[0] || $value > $range[1]) {
            return array('error'=>'Check the interval, spacing and limits for this show.');
        }
        $rules[$k] = $value;
    }
    foreach (array('quietStart','quietEnd') as $k) {
        $v = $input[$k] ?? '';
        if ($v !== '' && (!is_string($v) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $v))) {
            return array('error'=>'Enter quiet hours using the player clock.');
        }
        $rules[$k] = $v;
    }
    if (($rules['quietStart'] || $rules['quietEnd']) && (!$rules['quietStart'] || !$rules['quietEnd']
        || $rules['quietStart'] === $rules['quietEnd'])) {
        return array('error'=>'Choose different start and end times or clear both quiet hours.');
    }
    return $rules;
}

function lh_voice_config($pair)
{
    $config = lh_read_json('announcements.json');
    if (!$pair || ($config['pair'] ?? null) !== hash('sha256', $pair['key']) || empty($config['bindings'])) return null;
    $rules = lh_voice_rules($config['rules'] ?? array(), $config['bindings']);
    return !empty($rules['enabled']) ? $rules : null;
}

function lh_voice_enabled()
{
    return !lh_stats_only() && lh_voice_config(lh_aa_pair());
}

function lh_voice_support_enabled()
{
    return !lh_stats_only() && !empty(lh_voice_config(lh_aa_pair())['thanks']);
}

// Strip everything except the event identity and its local expiration.
function lh_voice_event($event, $mono)
{
    if (($event['version'] ?? null) !== 1 || ($event['kind'] ?? null) !== 'tip'
        || !is_string($event['id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $event['id'])
        || !is_int($event['ttlSeconds'] ?? null) || $event['ttlSeconds'] < 1 || $event['ttlSeconds'] > 60) return null;
    return array('version'=>1, 'kind'=>'tip', 'id'=>$event['id'], 'until'=>$mono + $event['ttlSeconds']);
}

function lh_voice_history($pair)
{
    $saved = lh_read_json('voice-history.json');
    if (!$saved && is_file(lh_file('voice-history.json'))) return null;
    $key = hash('sha256', $pair['key']);
    if (($saved['pair'] ?? null) !== $key) return array('pair'=>$key, 'shows'=>array(), 'events'=>array(), 'nights'=>array());
    foreach (array('shows','events','nights') as $k) if (!is_array($saved[$k] ?? null)) return null;
    return $saved;
}

function lh_voice_local($now, $zone)
{
    return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($zone));
}

function lh_voice_night($local)
{
    return ((int) $local->format('H') < 12 ? $local->modify('-1 day') : $local)->format('Y-m-d');
}

function lh_voice_summary($pair, $now)
{
    if (!$pair) return null;
    $history = lh_voice_history($pair);
    if ($history === null) return array('error'=>'Check the local voice history before retrying.');
    $local = lh_voice_local($now, lh_show_zone());
    $nights = array();
    for ($i = 0; $i < 7; $i++) {
        $night = lh_voice_night($local->modify("-$i days"));
        $nights[$night] = $history['nights'][$night] ?? array('manual'=>0, 'automatic'=>0);
    }
    return array('last'=>$history['last'] ?? null, 'nights'=>$nights);
}

function lh_voice_quiet($rules, $local)
{
    $a = $rules['quietStart'];
    $b = $rules['quietEnd'];
    if ($a === '') return false;
    $clock = $local->format('H:i');
    return $a < $b ? $clock >= $a && $clock < $b : $clock >= $a || $clock < $b;
}

function lh_voice_skip(&$history, $action, $now, $reason)
{
    $history['last'] = array('at'=>$now, 'action'=>$action, 'message'=>'Skipped. ' . $reason);
    if (!lh_write_json('voice-history.json', $history)) return array('error'=>lh_cant_save_message());
    return array('skipped'=>true,'error'=>$reason);
}

// Caller holds announcement.lock. Record the attempt before Play so a timeout
// or a crash cannot replay it. A successful FPP response confirms only a request.
function lh_voice_send(&$history, $action, $slot, $now, $zone, $http, $showKey = null)
{
    $night = lh_voice_night(lh_voice_local($now, $zone));
    $mode = $showKey === null ? 'manual' : 'automatic';
    if ($showKey !== null) {
        $prior = $history['shows'][$showKey]['count'][$action] ?? 0;
        $history['shows'][$showKey]['count'][$action] = $prior + 1;
    }
    if (!isset($history['nights'][$night])) $history['nights'][$night] = array('manual'=>0, 'automatic'=>0);
    ++$history['nights'][$night][$mode];
    $history['nights'] = array_slice($history['nights'], -7, null, true);
    $history['last'] = array('at'=>$now,'action'=>$action,'message'=>'Request unconfirmed. Check the show output.');
    if (!lh_write_json('announcement-last.json', array('at'=>$now)) || !lh_write_json('voice-history.json', $history)) {
        return array('error'=>lh_cant_save_message());
    }
    $r = $http('/api/command', array('command'=>LH_AA_PLAY, 'args'=>array((string) $slot['index'])));
    if (($r['code'] ?? null) !== 200) {
        return array('failed'=>true, 'error'=>'Falcon Player did not confirm the request. Check the audio before trying again.');
    }
    $history['last']['message'] = 'Requested. Check the show output to confirm playback.';
    lh_write_json('voice-history.json', $history);
    return array('ok'=>true, 'action'=>$action);
}

function lh_voice_cooling($now, $seconds)
{
    $last = lh_read_json('announcement-last.json');
    return isset($last['at']) && $now - $last['at'] < $seconds;
}

function lh_voice_fresh($status, $pair, $mono, $action)
{
    $left = (int) ($status['signUntil'] ?? 0) - $mono;
    if (($status['result'] ?? '') !== 'ok' || $left < 1 || $left > 30
        || empty($pair['displayId']) || ($status['signDisplay'] ?? null) !== $pair['displayId']) return false;
    if (!empty($status['intermission']) || !empty($status['intro']) || !empty($status['shoutout'])
        || in_array($status['voting'] ?? '', array('queued','intro','intermission','paused','quiet','closing'), true)) return false;
    if ($action === 'closing') return ($status['state'] ?? '') === 'off';
    return ($status['state'] ?? '') === 'playing';
}

// Each tick considers only the current time slot. A quiet, stale, blocked or
// missed slot is consumed rather than queued for the next song.
function lh_voice_step($scene, $status, $now = null, $mono = null, $http = null)
{
    $live = $now === null && $mono === null;
    $now = $now ?? time();
    $mono = $mono ?? (int) (hrtime(true) / 1e9);
    $http = $http ?: __NAMESPACE__ . '\\lh_aa_http';
    $lock = @fopen(lh_file('announcement.lock'), 'c');
    if (!$lock) return array('error'=>lh_cant_save_message());
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) return array('skipped'=>true);
        $pair = lh_aa_pair();
        $rules = lh_voice_config($pair);
        if (!$rules || is_file(lh_file('stopped'))) return array();
        $history = lh_voice_history($pair);
        if ($history === null) return array('error'=>'Cannot read the voice history.');
        $prior = $history;
        $id = $scene['showId'] ?? null;
        $phase = $scene['phase'] ?? 'idle';
        $start = $scene['start'] ?? null;
        $end = $scene['end'] ?? null;
        $scheduled = ($scene['scheduled'] ?? true) && is_int($start) && is_int($end) && $end > $start;
        $key = is_string($id) && $id !== '' ? hash('sha256', $id) : null;
        $due = array();
        $show = $history['shows'][$key] ?? null;
        if ($key && in_array($phase, array('during','last'), true) && ($status['state'] ?? '') === 'playing') {
            if (!$show) $show = array('start'=>is_int($start) ? $start : $now, 'count'=>array());
            $age = $now - $show['start'];
            if ($scheduled && $rules['welcome'] && $age >= 0 && $age < 30 && empty($show['welcome'])) {
                $due['welcome'] = $show['start'] + 30;
                $show['welcome'] = true;
            }
            $interval = 60 * $rules['interval'];
            $n = intdiv($age, $interval);
            if ($phase === 'during' && $rules['reminder'] && $n >= 1 && $age % $interval < 15 && $n > ($show['reminder'] ?? 0)) {
                $due['reminder'] = $show['start'] + $n * $interval + 15;
                $show['reminder'] = $n;
            }
        }
        if ($show && $scheduled && $phase === 'after' && $rules['closing'] && $now >= $end && $now < $end + 30 && empty($show['closing'])) {
            $due['closing'] = $end + 30;
            $show['closing'] = true;
        }
        if ($show && $key) {
            $history['shows'][$key] = $show;
            $history['shows'] = array_slice($history['shows'], -16, null, true);
        }
        $event = $status['support'] ?? null;
        if ($rules['thanks'] && is_int($event['until'] ?? null)) {
            $event['ttlSeconds'] = $event['until'] - $mono;
            $tip = lh_voice_event($event, $mono);
            if ($tip) {
                $hash = hash('sha256', $tip['id']);
                if (!isset($history['events'][$hash])) {
                    $history['events'][$hash] = $now;
                    $history['events'] = array_slice($history['events'], -128, null, true);
                    if ($show && $phase === 'during') $due['thanks'] = $now + $event['ttlSeconds'];
                }
            }
        }
        if ($history !== $prior && !lh_write_json('voice-history.json', $history)) return array('error'=>lh_cant_save_message());
        if (!$due) return array();
        // A welcome or closing message takes precedence during a burst.
        $action = array_key_first($due);
        $skip = function ($why) use (&$history, $action, $now) { return lh_voice_skip($history, $action, $now, $why); };
        $limit = $action === 'thanks' ? $rules['maxThanks'] : ($action === 'reminder' ? $rules['maxReminders'] : 1);
        if (($show['count'][$action] ?? 0) >= $limit) return $skip('Show limit reached.');
        $zone = $scene['zone'] ?? lh_show_zone();
        try {
            $local = lh_voice_local($now, $zone);
        } catch (\Exception $e) {
            return $skip('Check the player time zone.');
        }
        if (lh_voice_quiet($rules, $local)) return $skip('Quiet hours.');
        if (lh_voice_cooling($now, $rules['cooldown'])) return $skip('Another announcement was just requested.');
        if (!lh_voice_fresh($status, $pair, $mono, $action)) return $skip('No fresh show status.');
        $slot = lh_aa_settings($pair)[$action] ?? null;
        $probe = lh_aa_probe($pair, $http);
        if (isset($probe['error'])) return $skip($probe['error']);
        if (!lh_aa_matches($slot, $probe['slots'][$slot['index']] ?? null)) return $skip('Refresh the slot assignments.');
        $player = strtolower($probe['player']['status_name'] ?? '');
        if ($player !== ($action === 'closing' ? 'idle' : 'playing') || !empty($probe['player']['global_pause']['active'])) {
            return $skip('The player changed state.');
        }
        if ($live) {
            $now = time();
            $mono = (int) (hrtime(true) / 1e9);
            $status = lh_read_json('status.json');
            if (($status['show']['showId'] ?? null) !== $id || ($status['show']['phase'] ?? null) !== $phase) {
                return $skip('The show changed.');
            }
        }
        if ($now >= $due[$action] || ($action === 'thanks' && $tip['until'] <= $mono)
            || !lh_voice_fresh($status, $pair, $mono, $action) || lh_voice_quiet($rules, lh_voice_local($now, $zone))
            || is_file(lh_file('stopped')) || $pair['key'] !== (lh_aa_pair()['key'] ?? null)) {
            return $skip('The request expired or the show changed.');
        }
        return lh_voice_send($history, $action, $slot, $now, $zone, $http, $key);
    } finally {
        fclose($lock);
    }
}

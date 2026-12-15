<?php
namespace LightHunt;

// The CLI on the Pi can use UTC while FPP follows /etc/localtime.
function lh_show_zone()
{
    static $zone;
    if ($zone !== null) return $zone;
    $file = (string) @realpath('/etc/localtime');
    $pos = strpos($file, '/zoneinfo/');
    $name = $pos === false ? trim((string) @file_get_contents('/etc/timezone')) : substr($file, $pos + 10);
    try {
        $zone = (new \DateTimeZone($name))->getName();
    } catch (\Exception $e) {
        $zone = date_default_timezone_get();
    }
    return $zone;
}

function lh_show_time($time, $zone, $format = 'H:i')
{
    return (new \DateTimeImmutable('@' . (int) $time))->setTimezone(new \DateTimeZone($zone))->format($format);
}

// Use the scheduler's resolved timestamps. A calendar entry alone cannot prove
// that a show ran, and a graceful stop can finish later than the posted end.
function lh_show_phase($fpp, $report, $intermission, $previous, $now, $zone)
{
    $scheduler = $fpp['scheduler'] ?? array();
    $current = $scheduler['currentPlaylist'] ?? array();
    $enabled = (int) ($scheduler['enabled'] ?? 0) === 1;
    $playlist = $fpp['current_playlist']['playlist'] ?? '';
    $base = array('zone'=>$zone, 'scheduled'=>false, 'phase'=>'idle', 'showId'=>'');
    $start = (int) ($current['actualStartTime'] ?? $current['scheduledStartTime'] ?? 0);
    $end = (int) ($current['actualEndTime'] ?? $current['scheduledEndTime'] ?? 0);
    $playing = ($report['state'] ?? '') === 'playing';
    $scheduled = $enabled && $playlist !== '' && ($current['playlistName'] ?? null) === $playlist
        && $start > 0 && $start <= $now && $end > $start && ($scheduler['status'] ?? '') !== 'manual';
    if ($playing || ($report['state'] ?? '') === 'between') {
        $phase = $playing && !$intermission ? 'during' : 'intermission';
        if (!$scheduled) {
            // A manual playlist can show a title, but it carries no promise of hours.
            $key = 'manual-' . substr(hash('sha256', $playlist), 0, 12) . '-';
            $old = $previous['showId'] ?? '';
            $id = strpos($old, $key) === 0 ? $old : $key . $now;
            return array('phase'=>$phase, 'showId'=>$id) + $base;
        }
        $id = substr(hash('sha256', $playlist . '|' . $start), 0, 24);
        $seen = $playing || (($previous['showId'] ?? '') === $id && !empty($previous['observed']));
        $left = (int) ($report['remaining'] ?? 0);
        if ($phase === 'during' && (strtolower($fpp['status_name'] ?? '') === 'stopping gracefully'
            || ($left > 0 && $now + $left >= $end && (int) ($current['stopType'] ?? -1) === 0))) {
            $phase = 'last';
        }
        return array('phase'=>$phase, 'scheduled'=>true, 'start'=>$start, 'end'=>$end,
            'showId'=>$id, 'observed'=>$seen) + $base;
    }
    if (!$enabled || strtolower($fpp['status_name'] ?? '') !== 'idle') return $base;
    $next = (int) ($scheduler['nextPlaylist']['scheduledStartTime'] ?? 0);
    $before = $next > $now && $next - $now <= 7200 && !empty($scheduler['nextPlaylist']['playlistName']);
    $after = !empty($previous['scheduled']) && !empty($previous['observed']) && !empty($previous['end'])
        && $now >= $previous['end'] && $now - $previous['end'] <= 7200;
    if ($after) {
        $previous['end'] = ($previous['phase'] === 'after') ? $previous['end'] : $now;
        $previous['phase'] = 'after';
        if ($before) $previous['next'] = $next;
        else unset($previous['next']);
        return $previous;
    }
    if ($before) return array('phase'=>'before', 'scheduled'=>true, 'start'=>$next) + $base;
    return $base;
}

function lh_show_options($in)
{
    $options = array('showtimes'=>($in['showtimes'] ?? null) === true);
    foreach (array('beforeMinutes'=>15, 'afterMinutes'=>5) as $key=>$default) {
        $n = $in[$key] ?? $default;
        if (!is_int($n) || $n < 0 || $n > 120) return array('error'=>'Use whole minutes from 0 to 120.');
        $options[$key] = $n;
    }
    foreach (array('darkStart','darkEnd') as $key) {
        $t = $in[$key] ?? '';
        if (!is_string($t) || ($t !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $t))) {
            return array('error'=>'Choose valid blackout times.');
        }
        $options[$key] = $t;
    }
    $a = $options['darkStart'];
    $b = $options['darkEnd'];
    if (($a === '') !== ($b === '') || ($a !== '' && $a === $b)) {
        return array('error'=>'Set both blackout times to different values, or clear both.');
    }
    return $options;
}

function lh_sign_window($cfg, $scene, $wall)
{
    $a = $cfg['darkStart'] ?? '';
    $b = $cfg['darkEnd'] ?? '';
    if ($a && $b) {
        $t = lh_show_time($wall, lh_show_zone());
        if ($a < $b ? ($t >= $a && $t < $b) : ($t >= $a || $t < $b)) return 'dark';
    }
    if (empty($cfg['showtimes'])) return 'during';
    $phase = $scene['phase'] ?? 'idle';
    if ($phase === 'after' && $wall >= $scene['end'] && $wall < $scene['end'] + $cfg['afterMinutes'] * 60) return 'after';
    $next = $phase === 'before' ? ($scene['start'] ?? 0) : ($scene['next'] ?? 0);
    if ($next > $wall && $next - $wall <= $cfg['beforeMinutes'] * 60) return 'before';
    // The scheduled start can fall between polls. Keep the station up until
    // the next player sample without continuing to advertise a time in the past.
    if ($cfg['beforeMinutes'] > 0 && $next > 0 && $wall >= $next && $wall - $next < 8) return 'starting';
    return in_array($phase, array('during','intermission','last'), true) ? $phase : 'idle';
}


function lh_winner_started(&$vote, $mono)
{
    $vote['winnerUntil'] = $mono + 8;
    $vote['playedTitle'] = $vote['winnerTitle'] ?? null;
}

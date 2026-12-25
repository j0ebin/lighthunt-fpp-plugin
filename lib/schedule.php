<?php
/**
 * Schedule sync: reads Falcon Player's local /api/schedule and sends enabled playlists to
 * Light Hunt's POST /api/relay/schedule in the same shape as the Light-O-Rama Relay.
 *
 * Off by default until the owner flips the switch in the plugin page (schedule.json).
 * Light Hunt asks the owner to confirm which playlists to use in Show tools and never
 * overwrites hours the owner edited by hand.
 *
 * PHP 7.4+ safe (no str_starts_with, match, named arguments or nullsafe operators).
 */

namespace LightHunt;

const LH_SCHEDULE_POLL_SECONDS = 600;     // reread /api/schedule every 10 minutes
const LH_SCHEDULE_REFRESH_SECONDS = 86400; // daily resend even when unchanged
const LH_SCHEDULE_RETRY_SECONDS = 300;    // retry after 5 minutes on error or 429
const LH_SCHEDULE_MAX_SHOWS = 20;
const LH_SCHEDULE_MAX_ENTRIES = 50;
const LH_SCHEDULE_MAX_NAME = 64;

/** True only when the owner turned schedule sync on in this plugin's page. */
function lh_schedule_sync_enabled()
{
    $s = lh_read_json('schedule.json');
    return !lh_stats_only() && is_array($s) && isset($s['enabled']) && $s['enabled'] === true;
}

/**
 * Maps an FPP schedule entry's day / dayMask to Sunday..Saturday booleans.
 * Returns null for odd/even day schedules (14, 15) or unknown values that cannot
 * be expressed as fixed days of the week. Pure.
 */
function lh_fpp_schedule_days($entry)
{
    if (!is_array($entry)) {
        return null;
    }
    if (isset($entry['dayMask']) && is_numeric($entry['dayMask'])) {
        $mask = (int) $entry['dayMask'];
        $days = array();
        $any = false;
        for ($d = 0; $d < 7; $d++) {
            $on = ($mask & (1 << $d)) !== 0;
            $days[] = $on;
            if ($on) {
                $any = true;
            }
        }
        return $any ? $days : null;
    }
    if (!isset($entry['day']) || !is_numeric($entry['day'])) {
        return null;
    }
    $day = (int) $entry['day'];
    if ($day >= 0 && $day <= 6) {
        $days = array(false, false, false, false, false, false, false);
        $days[$day] = true;
        return $days;
    }
    if ($day === 7) {
        return array(true, true, true, true, true, true, true); // Everyday
    }
    if ($day === 8) {
        return array(false, true, true, true, true, true, false); // Mon-Fri
    }
    if ($day === 9) {
        return array(true, false, false, false, false, false, true); // Sat-Sun
    }
    if ($day === 10) {
        return array(false, true, false, true, false, true, false); // Mon/Wed/Fri
    }
    if ($day === 11) {
        return array(false, false, true, false, true, false, false); // Tue/Thu
    }
    if ($day === 12) {
        return array(true, true, true, true, true, false, false); // Sun-Thu
    }
    if ($day === 13) {
        return array(false, false, false, false, false, true, true); // Fri-Sat
    }
    if ($day >= 128) {
        // FPP 8+ bitmask encoding: bit 7 set + bits 0..6 for Sun..Sat.
        $days = array();
        $any = false;
        for ($d = 0; $d < 7; $d++) {
            $on = ($day & (1 << $d)) !== 0;
            $days[] = $on;
            if ($on) {
                $any = true;
            }
        }
        return $any ? $days : null;
    }
    return null; // 14 (Odd), 15 (Even) or unknown
}

/** Formats signed integer minutes as a .NET TimeSpan string ("-00:15:00", "00:30:00"). Pure. */
function lh_fpp_format_offset($minutes)
{
    $m = is_numeric($minutes) ? (int) $minutes : 0;
    $neg = $m < 0;
    $abs = abs($m);
    $h = (int) floor($abs / 60);
    $rem = $abs % 60;
    return ($neg ? '-' : '') . sprintf('%02d:%02d:00', $h, $rem);
}

/**
 * Maps an FPP startTime / endTime string and minute offset into LOR/Light Hunt's time fields:
 *   0 = clock time, 1 = sunrise, 2 = sunset, 3 = civil dawn, 4 = civil dusk,
 *   5 = nautical dawn, 6 = nautical dusk.
 * Returns null if the time value is unrecognized. Pure.
 */
function lh_fpp_schedule_time($rawTime, $offsetMinutes = 0)
{
    if (!is_string($rawTime)) {
        return null;
    }
    $t = trim($rawTime);
    if ($t === '') {
        return null;
    }
    $sunMap = array(
        'sunrise' => 1,
        'sunset' => 2,
        'dawn' => 3,
        'civildawn' => 3,
        'dusk' => 4,
        'civildusk' => 4,
        'nautdawn' => 5,
        'nauticaldawn' => 5,
        'nautdusk' => 6,
        'nauticaldusk' => 6,
    );
    $key = strtolower(str_replace(array(' ', '_', '-'), '', $t));
    if (isset($sunMap[$key])) {
        return array(
            'type' => $sunMap[$key],
            'offset' => lh_fpp_format_offset($offsetMinutes),
            'clock' => '00:00:00',
        );
    }
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $t, $m)) {
        $h = (int) $m[1];
        $min = (int) $m[2];
        $sec = isset($m[3]) ? (int) $m[3] : 0;
        if ($h >= 0 && $h <= 23 && $min >= 0 && $min <= 59 && $sec >= 0 && $sec <= 59) {
            return array(
                'type' => 0,
                'offset' => '00:00:00',
                'clock' => sprintf('%02d:%02d:%02d', $h, $min, $sec),
            );
        }
    }
    return null;
}

/** Validates a YYYY-MM-DD date string; returns null for empty or open-ended sentinel dates. Pure. */
function lh_fpp_schedule_date($value, $allowOpenSentinel = false)
{
    if (!is_string($value)) {
        return null;
    }
    $d = substr(trim($value), 0, 10);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
        return null;
    }
    $year = (int) $m[1];
    if ($allowOpenSentinel && $year >= 2099) {
        return null;
    }
    if (!checkdate((int) $m[2], (int) $m[3], $year)) {
        return null;
    }
    return $d;
}

/**
 * Converts FPP's /api/schedule JSON array into the payload for POST /api/relay/schedule.
 * Enabled playlist entries are grouped by playlist name and hashed deterministically. Pure.
 */
function lh_fpp_schedule_payload($entries)
{
    $dayNames = array('Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday');
    $grouped = array();
    if (is_array($entries)) {
        foreach ($entries as $raw) {
            if (!is_array($raw) || empty($raw['enabled'])) {
                continue;
            }
            $playlist = isset($raw['playlist']) && is_string($raw['playlist']) ? trim($raw['playlist']) : '';
            if ($playlist === '') {
                continue;
            }
            $name = substr($playlist, 0, LH_SCHEDULE_MAX_NAME);
            $startDate = lh_fpp_schedule_date(isset($raw['startDate']) ? $raw['startDate'] : '', false);
            if ($startDate === null) {
                continue;
            }
            $endDate = lh_fpp_schedule_date(isset($raw['endDate']) ? $raw['endDate'] : '', true);
            $days = lh_fpp_schedule_days($raw);
            if ($days === null) {
                continue;
            }
            $start = lh_fpp_schedule_time(
                isset($raw['startTime']) ? $raw['startTime'] : '',
                isset($raw['startTimeOffset']) ? $raw['startTimeOffset'] : 0
            );
            $end = lh_fpp_schedule_time(
                isset($raw['endTime']) ? $raw['endTime'] : '',
                isset($raw['endTimeOffset']) ? $raw['endTimeOffset'] : 0
            );
            if ($start === null || $end === null) {
                continue;
            }
            if (!isset($grouped[$name])) {
                if (count($grouped) >= LH_SCHEDULE_MAX_SHOWS) {
                    continue;
                }
                $grouped[$name] = array();
            }
            if (count($grouped[$name]) >= LH_SCHEDULE_MAX_ENTRIES) {
                continue;
            }
            $mapped = array(
                'StartDate' => $startDate,
                'EndDate' => $endDate,
                'StartTimeType' => $start['type'],
                'StartTimeOffset' => $start['offset'],
                'StartTime' => $start['clock'],
                'EndTimeType' => $end['type'],
                'EndTimeOffset' => $end['offset'],
                'EndTime' => $end['clock'],
            );
            for ($i = 0; $i < 7; $i++) {
                $mapped[$dayNames[$i]] = $days[$i];
            }
            $grouped[$name][] = $mapped;
        }
    }
    ksort($grouped, SORT_STRING);
    $shows = array();
    foreach ($grouped as $name => $list) {
        $shows[] = array('name' => $name, 'entries' => $list);
    }
    $canonical = json_encode($shows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return array(
        'hash' => hash('sha256', $canonical !== false ? $canonical : '[]'),
        'shows' => $shows,
    );
}

/** Reads FPP's local schedule array. */
function lh_fpp_schedule_read()
{
    $r = lh_http('GET', lh_fpp_url() . '/api/schedule', array(), null, 3);
    if ($r['code'] === 200 && is_array($r['json'])) {
        return $r['json'];
    }
    return null;
}

function lh_schedule_new_state()
{
    return array(
        'key' => null,
        'nextCheck' => 0,
        'lastHash' => null,
        'lastSentMono' => 0,
        'lastSentAt' => null,
        'showCount' => 0,
        'lastResult' => null,
    );
}

/**
 * Poller tick for FPP schedule sync. Sends only when paired, enabled in schedule.json,
 * and either the schedule changed or 24 hours passed since the last successful send.
 */
function lh_schedule_tick(&$S, $now, $mono, $io)
{
    $cfg = lh_config();
    if (!$cfg || !lh_schedule_sync_enabled()) {
        $S['lastHash'] = null;
        return;
    }
    if ($cfg['key'] !== $S['key']) {
        $S['key'] = $cfg['key'];
        $S['lastHash'] = null;
        $S['lastSentMono'] = 0;
        $S['nextCheck'] = 0;
    }
    if ($mono < $S['nextCheck']) {
        return;
    }
    $S['nextCheck'] = $mono + LH_SCHEDULE_POLL_SECONDS;

    $raw = call_user_func($io['schedule']);
    if (!is_array($raw)) {
        return;
    }
    $payload = lh_fpp_schedule_payload($raw);
    $changed = $payload['hash'] !== $S['lastHash'];
    $stale = $S['lastSentMono'] === 0 || ($mono - $S['lastSentMono']) >= LH_SCHEDULE_REFRESH_SECONDS;
    if (!$changed && !$stale) {
        return;
    }

    $r = call_user_func($io['post'], '/api/relay/schedule', $payload, $cfg['key']);
    if ($r['code'] === 200 && isset($r['json']['ok']) && $r['json']['ok'] === true) {
        $S['lastHash'] = $payload['hash'];
        $S['lastSentMono'] = $mono;
        $S['lastSentAt'] = $now;
        $S['showCount'] = count($payload['shows']);
        $S['lastResult'] = 'ok';
        lh_write_json('schedule-status.json', array(
            'result' => 'ok',
            'showCount' => $S['showCount'],
            'syncedAt' => $now,
        ));
        lh_log('Synced FPP schedule to Light Hunt (' . $S['showCount'] . ' scheduled playlist' . ($S['showCount'] === 1 ? '' : 's') . ')');
        return;
    }

    $S['lastResult'] = 'error';
    $wait = LH_SCHEDULE_RETRY_SECONDS;
    if ($r['code'] === 429 && isset($r['retryAfter'])) {
        $wait = max($wait, lh_retry_after($r['retryAfter']));
    }
    $S['nextCheck'] = $mono + $wait;
    lh_write_json('schedule-status.json', array(
        'result' => 'error',
        'code' => (int) $r['code'],
        'updatedAt' => $now,
    ));
}

<?php
/**
 * Show-aware safe auto-update guard for Falcon Player.
 * Refuses automatic updates while FPP is actively playing or when a scheduled
 * show starts within the safety buffer (default 30 minutes / 1800 seconds).
 *
 * PHP 7.4+ safe.
 */

namespace LightHunt;

/**
 * Checks whether it is safe to run an automatic plugin update right now.
 * Fails closed on null, empty, unreadable, or indeterminate status/schedule/timezone.
 *
 * @param array|null  $status       FPP /api/fppd/status JSON array (expects status_name and optional scheduler).
 * @param array|null  $schedule     FPP /api/schedule JSON array or scheduler payload with nextPlaylist/entries.
 * @param int         $bufferSec    Seconds before the next scheduled show during which updates are blocked (default 1800).
 * @param int|null    $nowUnix      Optional Unix timestamp override for deterministic tests.
 * @param string|null $zoneOverride Optional timezone override for deterministic tests.
 * @return array      ['safe' => bool, 'reason' => string]
 */
function lh_safe_to_update(?array $status, ?array $schedule, int $bufferSec = 1800, ?int $nowUnix = null, ?string $zoneOverride = null): array
{
    $now = $nowUnix !== null ? $nowUnix : time();
    $buffer = $bufferSec > 0 ? $bufferSec : 0;

    // 1. Fail closed on unreadable/empty status; allowlist only explicit idle state.
    if ($status === null || empty($status)) {
        return array('safe' => false, 'reason' => 'unknown');
    }
    if (isset($status['status_name']) && is_string($status['status_name'])) {
        $name = strtolower(trim($status['status_name']));
        if ($name === '') {
            return array('safe' => false, 'reason' => 'unknown');
        }
        if ($name !== 'idle') {
            $activeNames = array('playing', 'paused', 'between', 'stopping gracefully', 'stopping now');
            return array('safe' => false, 'reason' => in_array($name, $activeNames, true) ? 'playing' : 'unknown');
        }
    } elseif (isset($status['status']) && is_numeric($status['status'])) {
        if ((int) $status['status'] !== 0) {
            return array('safe' => false, 'reason' => 'playing');
        }
    } else {
        return array('safe' => false, 'reason' => 'unknown');
    }

    // 2. Align scheduler enabled flag across both nextPlaylist and raw /api/schedule checks.
    $scheduler = isset($status['scheduler']) && is_array($status['scheduler']) ? $status['scheduler'] : array();
    $schedEnabled = !array_key_exists('enabled', $scheduler) || (int) $scheduler['enabled'] === 1;
    if (!$schedEnabled) {
        return array('safe' => true, 'reason' => 'idle');
    }

    if ($schedule === null) {
        return array('safe' => false, 'reason' => 'unknown');
    }

    $hasFutureNextPlaylist = false;
    if (isset($scheduler['nextPlaylist']['scheduledStartTime']) && is_numeric($scheduler['nextPlaylist']['scheduledStartTime'])) {
        $nextStart = (int) $scheduler['nextPlaylist']['scheduledStartTime'];
        if ($nextStart >= $now) {
            if (($nextStart - $now) <= $buffer) {
                return array('safe' => false, 'reason' => 'show_soon');
            }
            $hasFutureNextPlaylist = true;
        }
    }

    // 3. Check optional direct nextPlaylist timestamp inside $schedule.
    if (isset($schedule['nextPlaylist']['scheduledStartTime']) && is_numeric($schedule['nextPlaylist']['scheduledStartTime'])) {
        $nextStart = (int) $schedule['nextPlaylist']['scheduledStartTime'];
        if ($nextStart >= $now) {
            if (($nextStart - $now) <= $buffer) {
                return array('safe' => false, 'reason' => 'show_soon');
            }
            $hasFutureNextPlaylist = true;
        }
    }

    if (empty($schedule)) {
        return $hasFutureNextPlaylist
            ? array('safe' => true, 'reason' => 'idle')
            : array('safe' => false, 'reason' => 'unknown');
    }

    // 4. Inspect schedule entries (supports resolved timestamps or raw FPP /api/schedule rows).
    $zone = $zoneOverride !== null
        ? $zoneOverride
        : (function_exists(__NAMESPACE__ . '\\lh_show_zone') ? lh_show_zone() : date_default_timezone_get());
    try {
        $tz = new \DateTimeZone($zone);
    } catch (\Throwable $e) {
        return array('safe' => false, 'reason' => 'unknown');
    }
    $nowDt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);

    foreach ($schedule as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        if (array_key_exists('enabled', $entry) && empty($entry['enabled'])) {
            continue;
        }
        // Resolved Unix timestamp form.
        foreach (array('scheduledStartTime', 'nextStartTime', 'startUnix') as $tsKey) {
            if (isset($entry[$tsKey]) && is_numeric($entry[$tsKey])) {
                $ts = (int) $entry[$tsKey];
                if ($ts >= $now && ($ts - $now) <= $buffer) {
                    return array('safe' => false, 'reason' => 'show_soon');
                }
            }
        }
        // Raw FPP /api/schedule entry form (requires startTime clock HH:MM[:SS]).
        if (!isset($entry['startTime']) || !is_string($entry['startTime'])) {
            continue;
        }
        $parsedTime = function_exists(__NAMESPACE__ . '\\lh_fpp_schedule_time')
            ? lh_fpp_schedule_time($entry['startTime'], isset($entry['startTimeOffset']) ? $entry['startTimeOffset'] : 0)
            : null;
        if ($parsedTime === null) {
            return array('safe' => false, 'reason' => 'unknown');
        }
        if ($parsedTime['type'] !== 0) {
            return array('safe' => false, 'reason' => 'solar_schedule');
        }
        $days = function_exists(__NAMESPACE__ . '\\lh_fpp_schedule_days')
            ? lh_fpp_schedule_days($entry)
            : array(true, true, true, true, true, true, true);
        if ($days === null) {
            return array('safe' => false, 'reason' => 'unknown');
        }
        $startDate = function_exists(__NAMESPACE__ . '\\lh_fpp_schedule_date') && isset($entry['startDate'])
            ? lh_fpp_schedule_date($entry['startDate'], false)
            : null;
        $endDate = function_exists(__NAMESPACE__ . '\\lh_fpp_schedule_date') && isset($entry['endDate'])
            ? lh_fpp_schedule_date($entry['endDate'], true)
            : null;

        for ($dayOffset = 0; $dayOffset <= 1; $dayOffset++) {
            $candidateDay = $nowDt->modify('+' . $dayOffset . ' day');
            $dateStr = $candidateDay->format('Y-m-d');
            if ($startDate !== null && $dateStr < $startDate) {
                continue;
            }
            if ($endDate !== null && $dateStr > $endDate) {
                continue;
            }
            $dow = (int) $candidateDay->format('w'); // 0 = Sunday .. 6 = Saturday
            if (empty($days[$dow])) {
                continue;
            }
            $candidate = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateStr . ' ' . $parsedTime['clock'], $tz);
            if ($candidate === false) {
                return array('safe' => false, 'reason' => 'unknown');
            }
            $ts = $candidate->getTimestamp();
            if ($ts >= $now && ($ts - $now) <= $buffer) {
                return array('safe' => false, 'reason' => 'show_soon');
            }
        }
    }

    return array('safe' => true, 'reason' => 'idle');
}

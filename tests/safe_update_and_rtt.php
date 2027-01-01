<?php
namespace LightHunt;

require_once __DIR__ . '/../lib/lighthunt.php';

$passed = 0;
function expectCheck($ok, $label)
{
    global $passed;
    if (!$ok) {
        throw new \RuntimeException('FAIL: ' . $label);
    }
    $passed++;
}

// ---------- Show-aware safe updater ----------
$zone = lh_show_zone();
$now = (new \DateTimeImmutable('2026-12-15 16:00:00', new \DateTimeZone($zone)))->getTimestamp();

// Clear schedule (one entry far in the future).
$scheduleClear = array(
    array(
        'enabled' => 1,
        'playlist' => 'Night Show',
        'startDate' => '2026-12-01',
        'endDate' => '2026-12-31',
        'day' => 7,
        'startTime' => '18:00:00',
    ),
);

// Idle with clear schedule -> safe.
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === true && $res['reason'] === 'idle', 'idle with clear schedule is safe');

// Unreadable / empty status -> fail closed.
$res = lh_safe_to_update(null, $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'null status fails closed');
$res = lh_safe_to_update(array(), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'empty status fails closed');
$res = lh_safe_to_update(array('status_name' => ''), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'blank status_name fails closed');
$res = lh_safe_to_update(array('status_name' => 'mystery'), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'unknown status_name fails closed');

// Unreadable / empty schedule (with scheduler enabled and no future nextPlaylist) -> fail closed.
$res = lh_safe_to_update(array('status_name' => 'idle'), null, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'null schedule fails closed');
$res = lh_safe_to_update(array('status_name' => 'idle'), array(), 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'empty schedule fails closed');

// Currently playing or between -> unsafe.
$res = lh_safe_to_update(array('status_name' => 'playing'), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'playing', 'playing blocks update');
$res = lh_safe_to_update(array('status_name' => 'between'), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'playing', 'between blocks update');

// Stopping gracefully -> unsafe (status_name !== idle).
$res = lh_safe_to_update(array('status_name' => 'stopping gracefully'), $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'playing', 'stopping gracefully blocks update');

// Solar schedule starts (type !== 0) -> fail closed with solar_schedule.
$scheduleSolar = array(
    array(
        'enabled' => 1,
        'playlist' => 'Dusk Show',
        'startDate' => '2026-12-01',
        'endDate' => '2026-12-31',
        'day' => 7,
        'startTime' => 'dusk',
    ),
);
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleSolar, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'solar_schedule', 'solar dusk schedule blocks update');

$scheduleSunset = $scheduleSolar;
$scheduleSunset[0]['startTime'] = 'sunset';
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleSunset, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'solar_schedule', 'solar sunset schedule blocks update');

// Invalid timezone -> fail closed.
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleClear, 1800, $now, 'Mars/Olympus');
expectCheck($res['safe'] === false && $res['reason'] === 'unknown', 'invalid timezone fails closed');

// Idle but FPP nextPlaylist starts in 29 minutes -> unsafe.
$statusSoon = array(
    'status_name' => 'idle',
    'scheduler' => array(
        'enabled' => 1,
        'nextPlaylist' => array('scheduledStartTime' => $now + 1740),
    ),
);
$res = lh_safe_to_update($statusSoon, $scheduleClear, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'show_soon', 'nextPlaylist within 30 min blocks update');

// Idle and FPP nextPlaylist starts in 31 minutes -> safe.
$statusLater = array(
    'status_name' => 'idle',
    'scheduler' => array(
        'enabled' => 1,
        'nextPlaylist' => array('scheduledStartTime' => $now + 1860),
    ),
);
$res = lh_safe_to_update($statusLater, array(), 1800, $now, $zone);
expectCheck($res['safe'] === true && $res['reason'] === 'idle', 'nextPlaylist past 30 min buffer is safe');

// Raw FPP /api/schedule entry starting in 25 min today -> unsafe.
$scheduleSoon = array(
    array(
        'enabled' => 1,
        'playlist' => 'Night Show',
        'startDate' => '2026-12-01',
        'endDate' => '2026-12-31',
        'day' => 7, // Everyday
        'startTime' => '16:25:00',
    ),
);
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleSoon, 1800, $now, $zone);
expectCheck($res['safe'] === false && $res['reason'] === 'show_soon', 'raw schedule entry within 30 min blocks update');

// Disabled scheduler ignores both nextPlaylist AND raw /api/schedule entries (including solar/empty).
$statusDisabled = $statusSoon;
$statusDisabled['scheduler']['enabled'] = 0;
$res = lh_safe_to_update($statusDisabled, $scheduleSoon, 1800, $now, $zone);
expectCheck($res['safe'] === true && $res['reason'] === 'idle', 'disabled scheduler ignores nextPlaylist and raw schedule');
$res = lh_safe_to_update($statusDisabled, $scheduleSolar, 1800, $now, $zone);
expectCheck($res['safe'] === true && $res['reason'] === 'idle', 'disabled scheduler ignores solar schedule');
$res = lh_safe_to_update($statusDisabled, array(), 1800, $now, $zone);
expectCheck($res['safe'] === true && $res['reason'] === 'idle', 'disabled scheduler allows empty schedule');

// Disabled raw schedule entry -> safe.
$scheduleSoon[0]['enabled'] = 0;
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleSoon, 1800, $now, $zone);
expectCheck($res['safe'] === true, 'disabled raw schedule entry is safe');

// Custom buffer (e.g. 600 s = 10 min) allows show starting in 25 min.
$scheduleSoon[0]['enabled'] = 1;
$res = lh_safe_to_update(array('status_name' => 'idle'), $scheduleSoon, 600, $now, $zone);
expectCheck($res['safe'] === true, 'custom shorter buffer allows show outside buffer');

// ---------- Asymmetric WAN RTT clock clamp ----------
expectCheck(lh_clamp_asymmetric_wan_offset(80, 100, true) === 0.0, 'trusted clock inside interval clamps to 0');
expectCheck(lh_clamp_asymmetric_wan_offset(0, 50, true) === 0.0, 'trusted clock lower boundary clamps to 0');
expectCheck(lh_clamp_asymmetric_wan_offset(50, 50, true) === 0.0, 'trusted clock upper boundary clamps to 0');
expectCheck(lh_clamp_asymmetric_wan_offset(80, 100, false) === 30.0, 'untrusted clock returns midpoint');
expectCheck(lh_clamp_asymmetric_wan_offset(160, 40, true) === 140.0, 'trusted clock outside interval (positive) returns midpoint');
expectCheck(lh_clamp_asymmetric_wan_offset(-50, 40, true) === -70.0, 'trusted clock outside interval (negative) returns midpoint');

// Verify lh_audio_offset applies clamp when clockTrusted + monoToWallMs are provided, even with no $best.
$m2w = 1000.0;
$samples = array(array('at' => 0.0, 'least' => $m2w - 20.0, 'most' => $m2w + 80.0));
$unclamped = lh_audio_offset($samples, 0.0, null, 0.0, LH_AUDIO_DRIFT, false, $m2w);
$clamped = lh_audio_offset($samples, 0.0, null, 0.0, LH_AUDIO_DRIFT, true, $m2w);
$noWall = lh_audio_offset($samples, 0.0, null, 0.0, LH_AUDIO_DRIFT, true, null);
expectCheck(abs($unclamped['add'] - ($m2w + 30.0)) < 0.001, 'lh_audio_offset untrusted keeps midpoint');
expectCheck(abs($clamped['add'] - $m2w) < 0.001, 'lh_audio_offset trusted clamps to monoToWallMs');
expectCheck(abs($noWall['add'] - ($m2w + 30.0)) < 0.001, 'lh_audio_offset trusted with null monoToWallMs skips clamp');

// Verify lh_audio_offset applies clamp even when $best is populated and NOT in $samples.
$bestInside = array('at' => 0.0, 'least' => $m2w - 15.0, 'most' => $m2w + 35.0);
$newerSlow = array(array('at' => 1000.0, 'least' => $m2w - 40.0, 'most' => $m2w + 180.0));
$bestUntrusted = lh_audio_offset($newerSlow, 1000.0, $bestInside, 0.0, LH_AUDIO_DRIFT, false, $m2w);
$bestClamped = lh_audio_offset($newerSlow, 1000.0, $bestInside, 0.0, LH_AUDIO_DRIFT, true, $m2w);
expectCheck(abs($bestUntrusted['add'] - ($m2w + 10.0)) < 0.001, 'lh_audio_offset with $best untrusted uses $best midpoint');
expectCheck(abs($bestClamped['add'] - $m2w) < 0.001, 'lh_audio_offset with $best trusted and zero inside clamps to monoToWallMs');

// Verify when $clockTrusted is true and zero lies OUTSIDE [least - m2w, most - m2w], $best skewed estimate is retained (not raw midpoint).
$bestOutside = array('at' => 0.0, 'least' => $m2w + 100.0, 'most' => $m2w + 120.0);
$newerWide = array(array('at' => 1000.0, 'least' => $m2w + 50.0, 'most' => $m2w + 260.0));
$outsideClamped = lh_audio_offset($newerWide, 1000.0, $bestOutside, 0.0, LH_AUDIO_DRIFT, true, $m2w);
// $best midpoint is m2w + 110; raw intersection midpoint would be roughly (m2w + 99.5 + m2w + 120.5)/2 or drifted — verify it matches $best estimate, not raw wide midpoint.
$rawWideMid = (($m2w + 50.0 - 0.5) + ($m2w + 260.0 + 0.5)) / 2.0;
expectCheck(abs($outsideClamped['add'] - ($m2w + 110.0)) < 1.0, 'lh_audio_offset with $best trusted and zero outside retains $best estimate');
expectCheck(abs($outsideClamped['add'] - $rawWideMid) > 30.0, 'lh_audio_offset with $best trusted and zero outside does not fall back to raw wide midpoint');

echo "OK: $passed safe_update_and_rtt checks passed\n";

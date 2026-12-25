<?php
/**
 * Visitor lights, as its own process so a slow WLED can never hold up now playing or voting. Started by
 * lighthunt-daemon.php while lights.json is on, and it ends with the daemon. If it is killed, WLED's own timer brings the
 * owner's look back (see lib/lights.php).
 */
namespace LightHunt;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/lib/lighthunt.php';
require_once __DIR__ . '/lib/lights.php';

$parent = $argv[1] ?? '';
if (!preg_match('/^[1-9][0-9]+$/D', $parent)) exit(1);
$lock = @fopen(lh_file('lights-run.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$cfg = lh_lights_config();
$pair = lh_config();
if (!$cfg || !$pair) exit(0);
$io = lh_lights_io($cfg['address'], $pair['key']);
$L = lh_lights_new_state($io['now']());
$alive = function () use ($parent, $cfg) {
    clearstatcache();
    return !lh_orphaned(__FILE__) && !is_file(lh_file('stopped')) && !lh_stats_only() && lh_daemon_running()
        && trim((string) @file_get_contents(lh_file('daemon.lock'))) === $parent && lh_lights_config() == $cfg && lh_config();
};
$said = null;
try {
    while ($alive()) {
        $wait = lh_lights_step($L, $cfg, $io);
        lh_write_json('lights-live.json', array('state' => $L['state'], 'holding' => $L['holding'], 'at' => time()), 0644);
        if ($said !== $L['state']) lh_log('Visitor lights: ' . ($said = $L['state']));
        // One second at a time, so Turn off and Unpair take effect at once.
        for ($until = $io['now']() + $wait; $io['now']() < $until && $alive();) $io['sleep'](min(1, max(0.05, $until - $io['now']())));
    }
} catch (\Throwable $e) {
    lh_log('Visitor lights stopped: ' . $e->getMessage());
} finally {
    // Again until WLED shows the owner's look, for 10 seconds. After that its own timer is what's left.
    for ($end = $io['now']() + 10; $L['holding'] && $io['now']() < $end; $io['sleep'](0.5)) lh_lights_give_back($L, $cfg, $io);
    @unlink(lh_file('lights-live.json'));
}

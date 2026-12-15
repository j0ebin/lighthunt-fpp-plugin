<?php
namespace LightHunt;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/lib/lighthunt.php';

$parent = $argv[1] ?? '';
if (!preg_match('/^[1-9][0-9]+$/D', $parent)) exit(1);
$lock = @fopen(lh_file('voice-run.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
try {
    while (!lh_orphaned(__FILE__) && !is_file(lh_file('stopped')) && lh_daemon_running()
        && trim((string) @file_get_contents(lh_file('daemon.lock'))) === $parent && lh_voice_enabled()) {
        $s = lh_read_json('status.json');
        if (($s['pid'] ?? null) === (int) $parent && !empty($s['show'])) {
            $pair = lh_config();
            $notice = lh_read_json('support.json');
            if ($pair && $notice && ($notice['pair'] ?? null) === lh_handoff_pair($pair)) {
                $s['support'] = $notice['event'] ?? null;
            }
            lh_voice_step($s['show'], $s);
        }
        sleep(1);
        clearstatcache();
    }
} catch (\Throwable $e) {
    lh_log('Voice rules paused. Check the local announcement settings.');
}

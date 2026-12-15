<?php
namespace LightHunt;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/lib/lighthunt.php';
require_once __DIR__ . '/lib/matrix.php';

if (($argv[1] ?? '') === 'release') {
    $out = lh_sign_locked(function () { return lh_matrix_release(); });
    if (!empty($out['error'])) fwrite(STDERR, $out['error'] . PHP_EOL);
    exit(empty($out['error']) ? 0 : 1);
}
$parent = $argv[1] ?? '';
if (!preg_match('/^[1-9][0-9]+$/D', $parent)) exit(1);
$lock = @fopen(lh_file('matrix-run.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

try {
    while (!lh_orphaned(__FILE__) && !is_file(lh_file('stopped')) && lh_daemon_running()
        && trim((string) @file_get_contents(lh_file('daemon.lock'))) === $parent) {
        $running = lh_sign_locked(function () {
            if (is_file(lh_file('stopped'))) return false;
            return lh_sign_step(lh_sign_clock());
        });
        if ($running !== true) break;
        sleep(1);
        clearstatcache();
    }
} catch (\Throwable $e) {
    lh_log('Tune To stopped. Check the assigned model.');
} finally {
    lh_sign_locked(function () {
        if (is_file(lh_file('matrix-lease.json'))) lh_matrix_release();
    });
}

<?php
// Run with php tests/announcements.php. All FPP calls go to the in-memory stand-in.
use function LightHunt\{lh_aa_read, lh_aa_change, lh_aa_post, lh_file, lh_write_json};

$tmp = sys_get_temp_dir() . '/lh-aa-test-' . bin2hex(random_bytes(6));
$dir = $tmp . '/plugindata/lighthunt-fpp-plugin';
mkdir($dir, 0700, true);
mkdir($tmp . '/logs', 0700);
register_shutdown_function(function () use ($tmp, $dir) {
    foreach (array($dir, $tmp . '/logs') as $folder) {
        foreach (glob($folder . '/*') as $file) unlink($file);
        rmdir($folder);
    }
    rmdir($tmp . '/plugindata');
    rmdir($tmp);
});
putenv('FPP_MEDIA_DIR=' . $tmp);
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/not-mounted');
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
require __DIR__ . '/../api.php';

function json($in) { return $in; }

$count = 0;
function expectAA($ok, $description)
{
    global $count;
    if (!$ok) throw new RuntimeException($description);
    ++$count;
}

$routes = array_column(getEndpointslighthuntfppplugin(), 'method', 'endpoint');
expectAA($routes['announcements'] === 'GET' && $routes['announcementsetting'] === 'POST' && $routes['announce'] === 'POST', 'routes');
expectAA(isset(lh_aa_post(true)['error']), 'a browser form cannot play audio');
$status = array('version' => '9.5', 'mode_name' => 'player', 'uuid' => 'demo');
$slots = array(array('index' => 0, 'label' => 'Welcome home'), array('index' => 5, 'label' => 'Slot 6'));
$available = true;
$command = true;
$reply = 200;
$posts = array();
$http = function ($path, $body = null) use (&$status, &$slots, &$command, &$available, &$reply, &$posts) {
    if ($path === '/api/fppd/status') return array('code' => 200, 'json' => $status);
    if ($path === '/api/plugin/fpp-AnnouncementAssistant/slots') return array('code' => $available ? 200 : 404, 'json' => $slots);
    if ($path === '/api/commands/Announcement%20Assistant%20-%20Play') {
        return array('code' => $command ? 200 : 404, 'json' => array('name' => 'Announcement Assistant - Play'));
    }
    if ($path !== '/api/command' || !$body) throw new RuntimeException("Unexpected request $path");
    $posts[] = $body;
    return array('code' => $reply);
};
expectAA(lh_aa_read($http)['error'] !== null, 'unpaired');
$key = 'lhr_' . str_repeat('k', 43);
$pair = array('key' => $key, 'uuid' => 'demo', 'pairedAt' => gmdate('c'));
lh_write_json('config.json', $pair);
$read = lh_aa_read($http);
expectAA(!$read['enabled'] && $read['slots'] === $slots && strpos(json_encode($read), $key) === false, 'off, local slot labels only');
$save = array('enabled' => true, 'bindings' => array('welcome' => $slots[0], 'thanks' => $slots[1]));
$play = array('action' => 'welcome', 'slot' => $slots[0]);
expectAA(isset(lh_aa_change($play, true, $http)['error']), 'off denies play');
$status['version'] = '8.5';
expectAA(isset(lh_aa_change($save, false, $http)['error']), 'old FPP');
$status['version'] = '10.2';
$status['mode_name'] = 'remote';
expectAA(isset(lh_aa_change($save, false, $http)['error']), 'multisync remote');
$status['mode_name'] = 'player';
$status['uuid'] = 'cloned';
expectAA(isset(lh_aa_change($save, false, $http)['error']), 'copied card');
$status['uuid'] = 'demo';
$command = false;
expectAA(isset(lh_aa_change($save, false, $http)['error']), 'missing Play command');
$command = true;
expectAA(isset(lh_aa_change(array('enabled' => true, 'bindings' => array()), false, $http)['error']), 'empty assignments');
expectAA(lh_aa_change($save, false, $http)['ok'] === true && lh_aa_read($http)['enabled'], 'saves assignments');
expectAA(isset(lh_aa_change(array('action' => 'welcome', 'slot' => $slots[1]), true, $http)['error']), 'cannot play a different slot');
expectAA(isset(lh_aa_change(array('action' => 'other', 'slot' => $slots[0]), true, $http)['error']), 'unknown button');
$available = false;
expectAA(isset(lh_aa_change($play, true, $http)['error']), 'uninstalled after saving');
$available = true;
$old = $slots;
$slots = array();
expectAA(isset(lh_aa_change($play, true, $http)['error']), 'no slots');
$slots = array(array('index' => 0, 'label' => 'New label'));
expectAA(isset(lh_aa_change($play, true, $http)['error']), 'renamed slot');
$slots = array(array('index' => '0', 'label' => 'Welcome home'));
expectAA(isset(lh_aa_change($play, true, $http)['error']), 'malformed index');
$slots = $old;
$lock = fopen(lh_file('announcement.lock'), 'c');
flock($lock, LOCK_EX);
expectAA(isset(lh_aa_change($play, true, $http)['error']), 'another request is in flight');
fclose($lock);
expectAA(!$posts, 'discovery, saves and skipped attempts never play audio');
expectAA(lh_aa_change($play, true, $http)['ok'] === true, 'first button can request a recording');
expectAA($posts === array(array('command' => 'Announcement Assistant - Play', 'args' => array('0'))), 'first slot is string zero');
expectAA(isset(lh_aa_change($play, true, $http)['error']) && count($posts) === 1, 'double-click cooldown');
unlink(lh_file('announcement-last.json'));
$reply = 0;
expectAA(lh_aa_change(array('action' => 'thanks', 'slot' => $slots[1]), true, $http)['failed'] === true, 'timeout stays unconfirmed');
expectAA(count($posts) === 2 && $posts[1]['args'] === array('5'), 'no retry or audio path, including names with spaces');
$available = false;
expectAA(lh_aa_change(array('enabled' => false), false, $http)['ok'] && !lh_aa_read($http)['enabled'], 'can disable after uninstall');
$available = true;
lh_aa_change($save, false, $http);
lh_write_json('config.json', array('key' => 'lhr_' . str_repeat('x', 43)));
expectAA(!lh_aa_read($http)['enabled'], 'replacement pairing starts disabled');
lh_write_json('config.json', $pair);
lh_write_json('status.json', array('result' => 'revoked', 'updatedAt' => time()));
expectAA(!lh_aa_read($http)['enabled'], 'revocation disables controls');
lighthuntfpppluginUnpair();
expectAA(!is_file(lh_file('announcements.json')) && !is_file(lh_file('announcement-last.json')), 'unpair cleanup');
echo "OK: $count announcement checks passed\n";

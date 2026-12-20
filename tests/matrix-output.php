<?php
// Run with php tests/matrix-output.php. The HTTP double has no physical outputs.
use function LightHunt\{lh_file, lh_matrix_models, lh_matrix_write, lh_matrix_owned, lh_matrix_release};

$root = sys_get_temp_dir() . '/lh-output-' . bin2hex(random_bytes(6));
$dir = $root . '/plugindata/lighthunt-fpp-plugin';
mkdir($dir, 0700, true);
register_shutdown_function(function () use ($root, $dir) {
    foreach (glob($dir . '/*') as $file) unlink($file);
    rmdir($dir);
    rmdir($root . '/plugindata');
    rmdir($root);
});
putenv('FPP_MEDIA_DIR=' . $root);
putenv('LIGHTHUNT_SHM_DIR=' . $dir);
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
require_once __DIR__ . '/../lib/lighthunt.php';
require_once __DIR__ . '/../lib/matrix-output.php';

$count = 0;
function checkOutput($ok, $description)
{
    global $count;
    if (!$ok) throw new RuntimeException($description);
    ++$count;
}

$status = array('version' => '10.2', 'uuid' => 'pi', 'mode_name' => 'player');
$fixture = array('Name' => 'LH Test', 'StartChannel' => 1, 'ChannelCount' => 12288, 'ChannelCountPerNode' => 3,
    'ColorOrder' => 'RGB', 'Orientation' => 'horizontal', 'StartCorner' => 'TL', 'StrandsPerString' => 1, 'StringCount' => 32,
    'Type' => 'Channel', 'effectRunning' => false, 'isLocked' => false, 'isActive' => 0, 'width' => 128, 'height' => 32);
$model = $fixture;
$config = array('model' => 'LH Test', 'width' => 128, 'height' => 32, 'dedicated' => true);
$pixels = $black = str_repeat("\0", 12288);
$first = str_repeat("\x7b\0\xff", 4096);
$second = str_repeat("\0\xff\0", 4096);
$writes = array();
$fault = '';
$http = function ($path, $body = null) use (&$model, &$pixels, &$writes, &$status, &$fault) {
    $base = '/api/overlays/model/LH%20Test';
    $timeout = array('code' => 0, 'json' => null);
    if ($fault === 'offline') return $timeout;
    if ($path === '/api/fppd/status') return array('code' => 200, 'json' => $status);
    if ($path === '/api/overlays/models') {
        $row = $model;
        unset($row['isLocked']);
        return array('code' => 200, 'json' => $fault === 'empty' ? array() : array($row));
    }
    if ($path === $base) return array('code' => 200, 'json' => $fault === 'missing' ? null : $model);
    if ($path === $base . '/data/raw') return array('code' => 200, 'raw' => $fault === 'truncated' ? '' : $pixels);
    $writes[] = $path;
    if ($path === $base . '/state') {
        if ($body !== array('State' => 0) || trim($pixels, "\0") !== '') throw new RuntimeException('Disable without clearing');
        if ($fault === 'release') return $timeout;
        $model['isActive'] = 0;
    } elseif ($path === $base . '/data?stopEffect=false' . ($model['isActive'] ? '' : '&autoEnable=Enabled')) {
        if ($body['W'] !== 128 || $body['H'] !== 32 || $body['Format'] !== 'rgb') throw new RuntimeException('Bad frame');
        if ($fault === 'drop') return $timeout;
        $pixels = base64_decode($body['Data'], true);
        $model['isActive'] = 1;
        if ($fault === 'lost') return $timeout;
        if ($fault === 'other') $model['effectRunning'] = true;
    } else {
        throw new RuntimeException("Unexpected path $path");
    }
    return array('code' => 200, 'json' => array('Status' => 'OK'));
};

$found = lh_matrix_models($http);
checkOutput($found['version'] === '10.2' && $found['error'] === null && $found['models'] === array(array(
    'name' => 'LH Test', 'width' => 128, 'height' => 32, 'active' => false, 'error' => null)), '10.2 discovery');
$fault = 'empty';
checkOutput(lh_matrix_models($http)['models'] === array(), 'no models');
foreach (array('offline', 'missing', 'truncated') as $fault) {
    checkOutput(!lh_matrix_write($config, $first, $http)['ok'], "block $fault");
}
$fault = '';
foreach (array('10.2', '10.2-3-g00e5f727c', '10.2.1', 'v10.2.0', '10.3.0', '11.0') as $version) {
    $status['version'] = $version;
    checkOutput(lh_matrix_models($http)['error'] === null, "live allowed $version");
}
foreach (array('7.5', '8.5', '9.5', '10.0', '10.1', 'v10.1.9', '10', '10.2foo', "10.2\n", '', 'development') as $version) {
    $status['version'] = $version;
    checkOutput(lh_matrix_models($http)['error'] && !lh_matrix_write($config, $first, $http)['ok'], "preview only $version");
}
$status['version'] = '10.2';
$status['mode_name'] = 'remote';
checkOutput(!lh_matrix_write($config, $first, $http)['ok'], 'remote');
$status['mode_name'] = 'player';
foreach (array('isActive' => 1, 'isLocked' => true, 'Type' => 'Sub', 'ColorOrder' => 'RGBW',
    'ChannelCountPerNode' => 4, 'Orientation' => 'custom', 'width' => 64, 'effectRunning' => true,
    'ChannelCount' => 1024, 'StartChannel' => 0, 'Name' => 'Other') as $key => $value) {
    $model[$key] = $value;
    checkOutput(!lh_matrix_write($config, $first, $http)['ok'], "invalid $key");
    $model = $fixture;
}
foreach (array('../data', '%2F', '.', "name\n", '', 1) as $name) {
    checkOutput(!lh_matrix_write(array('model' => $name) + $config, $first, $http)['ok'], 'invalid path');
}
checkOutput(!lh_matrix_write(array('uuid' => 'other') + $config, $first, $http)['ok'], 'saved player changed');
LightHunt\lh_write_json('config.json', array('uuid' => 'other', 'key' => 'lhr_' . str_repeat('k', 43)));
checkOutput(!lh_matrix_write($config, $first, $http)['ok'], 'pairing copied from another player');
unlink(lh_file('config.json'));
checkOutput(!lh_matrix_write(array('dedicated' => false) + $config, $first, $http)['ok'], 'unconfirmed model');
checkOutput(!lh_matrix_write($config, '', $http)['ok'], 'wrong frame length');
checkOutput(lh_matrix_release($http)['ok'] && !$writes, 'without ownership, no state changes');
$lock = fopen(lh_file('matrix-output.lock'), 'c');
flock($lock, LOCK_EX);
checkOutput(!lh_matrix_write($config, $first, $http)['ok'] && !$writes, 'another writer');
fclose($lock);

$fault = 'lost';
checkOutput(lh_matrix_write($config, $first, $http)['changed'] && $pixels === $first && count($writes) === 1, 'lost response, raw readback matches');
$fault = '';
checkOutput(lh_matrix_owned()['model'] === 'LH Test' && lh_matrix_models($http)['models'][0]['error'] === null, 'recognize current sign');
checkOutput(!lh_matrix_write($config, $first, $http)['changed'] && count($writes) === 1, 'unchanged');
checkOutput(!lh_matrix_write(array('model' => 'Other') + $config, $first, $http)['ok'], 'single model');
checkOutput(lh_matrix_write($config, $second, $http)['ok'] && $pixels === $second && count($writes) === 2, 'changed');
$status['uuid'] = 'other';
checkOutput(!lh_matrix_release($http)['ok'], 'another player');
$status['uuid'] = 'pi';
$model['StartChannel'] = 82;
checkOutput(!lh_matrix_release($http)['ok'], 'mapping changed');
$model = $fixture;
checkOutput(lh_matrix_release($http)['ok'] && lh_matrix_write($config, $second, $http)['ok'], 'recover after manual disable');
$model['isActive'] = 2;
checkOutput(!lh_matrix_release($http)['ok'], 'blending enabled elsewhere');
$model = $fixture;
checkOutput(lh_matrix_release($http)['ok'] && lh_matrix_write($config, $second, $http)['ok'], 'recover after blending');
$before = count($writes);
$pixels = $first;
checkOutput(!lh_matrix_release($http)['ok'] && !lh_matrix_write($config, $second, $http)['ok'] && count($writes) === $before, 'no ownership after foreign write');
$pixels = $second;
checkOutput(!lh_matrix_release($http)['ok'], 'matching pixels do not restore contested ownership');
$model = $fixture;
checkOutput(lh_matrix_release($http)['ok'] && lh_matrix_write($config, $second, $http)['ok'], 'reclaim after owner disabled foreign sign');
$fault = 'drop';
checkOutput(!lh_matrix_write($config, $first, $http)['ok'] && $pixels === $second, 'did not receive changed frame');
$fault = 'release';
checkOutput(!lh_matrix_release($http)['ok'] && $pixels === $black && lh_matrix_owned() !== null, 'failed release keeps record');
$fault = '';
$status['mode_name'] = 'remote';
checkOutput(lh_matrix_release($http)['ok'] && !lh_matrix_owned() && !$model['isActive'], 'release after change to remote');
$status['mode_name'] = 'player';
$fault = 'other';
checkOutput(!lh_matrix_write($config, $first, $http)['ok'] && !lh_matrix_release($http)['ok'] && $pixels === $first, 'another effect starts during write');
$fault = '';
$model['effectRunning'] = false;
checkOutput(!lh_matrix_release($http)['ok'], 'effect ended but ownership is uncertain');
$model = $fixture;
checkOutput(lh_matrix_release($http)['ok'] && !lh_matrix_owned(), 'already disabled');
checkOutput(lh_matrix_write($config, $second, $http)['ok'] && lh_matrix_release($http)['ok'] && $pixels === $black && !$model['isActive'], 'normal release');
echo "OK: $count matrix output checks passed\n";

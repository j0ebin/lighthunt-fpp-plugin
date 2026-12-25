<?php
// Run the adapter's fault tests first, then reuse its isolated FPP and data directory.
require __DIR__ . '/matrix-output.php';
require_once __DIR__ . '/../api.php';
use function LightHunt\{lh_sign_settings, lh_sign_change, lh_sign_clock, lh_sign_step, lh_sign_scene, lh_sign_frame,
    lh_matrix_models, lh_sign_state, lh_read_json, lh_write_json, lh_file, lh_doctor_sign};
$count = 0;
function json($r) { return $r; }
$now = lh_sign_clock();
$pair = array('displayId'=>29696,'displayName'=>'Maple Street','uuid'=>'pi','key'=>'lhr_'.str_repeat('p',43));
$form = array('station'=>'99.7', 'model'=>'LH Test', 'layout'=>'split', 'width'=>128, 'height'=>32,
    'messages'=>LightHunt\LH_SIGN_MESSAGES, 'dedicated'=>true);
$doc = array('state'=>'playing','result'=>'ok','signUntil'=>$now+30,'signDisplay'=>29696,
    'song'=>'Alpha','upNext'=>'Delta','voting'=>'vote','votingUntil'=>$now+10);
$cfg = lh_sign_settings($form, $pair);
checkOutput(!in_array('shoutout', $cfg['messages'], true), 'no shout-out name for a show without shout-outs');
lh_write_json(LightHunt\LH_SHOUT_PICKS, array('picks'=>array()));
$cfg = lh_sign_settings($form, $pair);
checkOutput(in_array('shoutout', $cfg['messages'], true), 'a shout-out name for a show that has them');
checkOutput(isset(lighthuntfpppluginMatrixSetting()['error']), 'a form cannot change the sign');
foreach (array('0', '87.4', '108.5', '99.99', '100 MHz', array()) as $bad) {
    checkOutput(isset(lh_sign_settings(array('station'=>$bad) + $form, $pair)['error']), 'invalid station');
}
checkOutput(lh_sign_scene($cfg, $doc, $now)['kind'] === 'vote', 'vote open');
foreach (array(10, 18) as $offset) {
    checkOutput(lh_sign_scene($cfg, $doc, $now+$offset)['kind'] === 'now', 'no invitation or guess after deadline');
}
$normal = array('voting'=>'off','signUntil'=>30) + $doc;
checkOutput(lh_sign_scene($cfg, $normal, 8)['kind'] === 'next', 'alternate with the known next title');
foreach (array('request'=>'request','intermission'=>'intermission','queued'=>'next') as $vote=>$kind) {
    checkOutput(lh_sign_scene($cfg, array('voting'=>$vote)+$doc, $now)['kind'] === $kind, $kind);
}
foreach (array(array('signDisplay'=>13),array('signUntil'=>$now),array('signUntil'=>$now+31),array('result'=>'offline')) as $stale) {
    $frame = lh_sign_frame($cfg, lh_sign_scene($cfg, $stale+$doc, $now));
    checkOutput(!$frame['url'] && $frame['lines'] === array('TUNE TO','99.7 FM'), 'station only');
}
checkOutput(isset(lh_sign_change(array('action'=>'test')+$form, $http)['error']), 'no live test until paired');
$before = count($writes);
$status['version'] = '9.5';
$savedDraft = array(
    'action' => 'save', 'station' => '98.3', 'model' => '', 'layout' => 'text', 'width' => 64, 'height' => 32,
    'messages' => array('display', 'now'), 'showtimes' => true, 'beforeMinutes' => 20, 'afterMinutes' => 10,
    'darkStart' => '23:00', 'darkEnd' => '06:00', 'dedicated' => false,
);
checkOutput(!empty(lh_sign_change($savedDraft, $http)['ok']), 'save works before pairing, below FPP 10.2, and without a model');
$stored = lh_read_json('matrix.json');
checkOutput($stored['station'] === '98.3' && $stored['layout'] === 'text' && $stored['messages'] === array('display', 'now')
    && $stored['showtimes'] === true && $stored['beforeMinutes'] === 20 && $stored['afterMinutes'] === 10
    && $stored['darkStart'] === '23:00' && $stored['darkEnd'] === '06:00' && $stored['model'] === ''
    && $stored['dedicated'] === false && empty($stored['mode']), 'saved settings persisted without enabling output');
checkOutput(!lh_sign_state()['active'] && !lh_sign_step($now, $http) && count($writes) === $before, 'save never enables live sign output');
checkOutput(strpos(lh_doctor_sign($stored, lh_matrix_models($http), $doc, $now), 'Tune To is off') !== false, 'doctor handles saved settings with no model');
$status['version'] = '10.2';
lh_write_json('config.json', $pair);
lh_write_json('status.json', $doc);
$daemon = fopen(lh_file('daemon.lock'), 'c');
flock($daemon, LOCK_EX);
$before = count($writes);
$matrixApi = lighthuntfpppluginMatrix();
checkOutput($matrixApi['paired'] === true && $matrixApi['displayId'] === 29696
    && $matrixApi['settings']['station'] === '98.3' && $matrixApi['settings']['dedicated'] === false, 'matrix endpoint exposes displayId and saved settings');
$preview = lh_sign_change(array('action'=>'preview','scene'=>'vote')+$form, $http);
checkOutput($preview['url'] === 'HTTPS://LIGHTSHUNT.COM/Q/29696' && count($writes)===$before, 'paired preview never writes');
checkOutput(isset(lh_sign_change(array('action'=>'test','dedicated'=>false)+$form, $http)['error']), 'dedicated model required');
checkOutput(!empty(lh_sign_change(array('action'=>'test')+$form, $http)['ok']), 'test requested');
$start = lh_read_json('matrix.json')['start'];
checkOutput(lh_sign_step($start, $http) && lh_sign_state()['active'], 'test starts');
checkOutput(!lh_sign_step($start+15, $http) && !$model['isActive'] && !lh_sign_state()['active'], 'test expires');
checkOutput(!empty(lh_sign_change(array('action'=>'enable')+$form, $http)['ok']), 'enable');
$enabledCfg = lh_read_json('matrix.json');
checkOutput(!empty(lh_sign_change(array('action'=>'save','station'=>'101.5','showtimes'=>true)+$form, $http)['ok']), 'save while enabled updates settings');
$updatedCfg = lh_read_json('matrix.json');
checkOutput($updatedCfg['station'] === '101.5' && $updatedCfg['showtimes'] === true
    && $updatedCfg['mode'] === 'enable' && $updatedCfg['id'] === $enabledCfg['id']
    && $updatedCfg['start'] === $enabledCfg['start'] && $updatedCfg['pair'] === $enabledCfg['pair'], 'save preserves enabled state');
checkOutput(isset(lh_sign_change(array('action'=>'save','model'=>'Other')+$form, $http)['error']), 'save blocks model change while active');
checkOutput(isset(lh_sign_change(array('action'=>'save','dedicated'=>false)+$form, $http)['error']), 'save blocks unconfirming dedicated while active');
checkOutput(!empty(lh_sign_change(array('action'=>'save')+$form, $http)['ok']), 'restore station before preview check');
checkOutput(lh_sign_step($now, $http) && $pixels === base64_decode($preview['rgb']), 'preview matches sign');
$before = count($writes);
checkOutput(lh_sign_step($now+1, $http) && count($writes)===$before, 'no repeat');
checkOutput(strpos(lh_doctor_sign($cfg, lh_matrix_models($http), $doc, $now), 'fits') !== false && count($writes)===$before, 'local doctor is read only');
checkOutput(lh_sign_step($now+30, $http) && $pixels === $frame['rgb'], 'expired report');
// Stats only releases the panel and keeps the saved mode for later.
lh_write_json('stats.json', array('enabled'=>true));
checkOutput(!lh_sign_step($now+31, $http) && !$model['isActive'] && !lh_sign_state()['active']
    && lh_read_json('matrix.json')['mode'] === 'enable', 'stats only releases the sign');
checkOutput(isset(lh_sign_change(array('action'=>'enable')+$form, $http)['error']), 'stats only refuses to enable');
lh_write_json('stats.json', array('enabled'=>false));
checkOutput(lh_sign_step($now+31, $http) && $model['isActive'], 'the sign comes back');
lh_write_json('status.json', array('result'=>'remote')+$doc);
checkOutput(!lh_sign_step($now+31, $http) && !$model['isActive'] && $pixels === $black, 'remote releases');
lighthuntfpppluginUnpair();
checkOutput(!is_file(lh_file('matrix.json')), 'unpair clears settings');
fclose($daemon);
echo "OK: $count Tune To checks passed\n";

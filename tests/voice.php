<?php
use function LightHunt\{lh_aa_read, lh_aa_change, lh_file, lh_write_json, lh_read_json,
    lh_voice_enabled, lh_voice_event, lh_voice_support_enabled, lh_voice_step, lh_voice_summary, lh_voice_night,
    lh_voice_quiet, lh_voice_local, lh_voice_rules, lh_show_zone};

$root = sys_get_temp_dir() . '/lh-voice-' . bin2hex(random_bytes(6));
$dir = $root . '/plugindata/lighthunt-fpp-plugin';
mkdir($dir, 0700, true);
mkdir($root . '/logs', 0700);
register_shutdown_function(function () use ($root, $dir) {
    foreach (array($dir, $root . '/logs') as $path) {
        foreach (glob($path . '/*') as $f) unlink($f);
        rmdir($path);
    }
    rmdir($root . '/plugindata');
    rmdir($root);
});
putenv('FPP_MEDIA_DIR=' . $root);
putenv('LIGHTHUNT_SHM_DIR=' . $dir);
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
require __DIR__ . '/../api.php';
function json($in) { return $in; }
$count = 0;
function verifyVoice($condition, $description)
{
    global $count;
    if (!$condition) throw new RuntimeException($description);
    ++$count;
}

$pair = array('key'=>'lhr_' . str_repeat('a', 43), 'uuid'=>'Pi', 'displayId'=>123);
lh_write_json('config.json', $pair);
$slots = array();
$bindings = array();
foreach (array('welcome','reminder','thanks','closing','parking') as $index=>$action) {
    $slots[] = $bindings[$action] = array('index'=>$index,'label'=>'Local ' . $action);
}
$commands = array();
$reply = 200;
$player = array('uuid'=>'Pi','mode_name'=>'player','version'=>'10.2','status_name'=>'playing');
$http = function ($path, $body = null) use (&$player, &$slots, &$commands, &$reply) {
    if ($path === '/api/fppd/status') return array('code'=>200,'json'=>$player);
    if ($path === '/api/plugin/fpp-AnnouncementAssistant/slots') return array('code'=>200,'json'=>$slots);
    if ($path === '/api/commands/Announcement%20Assistant%20-%20Play') {
        return array('code'=>200,'json'=>array('name'=>'Announcement Assistant - Play'));
    }
    if ($path !== '/api/command' || $body['command'] !== 'Announcement Assistant - Play'
        || count($body['args']) !== 1 || !is_string($body['args'][0])) throw new RuntimeException('Unexpected command');
    $commands[] = $body['args'][0];
    return array('code'=>$reply);
};

$rules = array('enabled'=>true,'welcome'=>true,'reminder'=>true,'closing'=>true,'thanks'=>true,
    'maxThanks'=>2,'maxReminders'=>1,'quietStart'=>'23:00','quietEnd'=>'06:00');
$save = array('enabled'=>true,'bindings'=>$bindings);
verifyVoice(!lh_voice_enabled() && !lh_voice_support_enabled(), 'default off');
verifyVoice(!empty(lh_aa_change($save,false,$http)['ok']) && !lh_voice_enabled(), 'upgrades keep automatic sound off');
foreach (array(array('interval'=>-1), array('cooldown'=>4), array('maxThanks'=>0), array('quietEnd'=>''),
    array('quietStart'=>'12:90'),array('quietStart'=>'06:00'),array('maxReminders'=>'1')) as $bad) {
    verifyVoice(isset(lh_voice_rules($bad + $rules, $bindings)['error']), 'invalid rule');
}
verifyVoice(isset(lh_voice_rules($rules, array('welcome'=>$bindings['welcome']))['error']), 'missing binding');
verifyVoice(isset(lh_voice_rules(array('enabled'=>true,'parking'=>true), $bindings)['error']), 'parking stays manual');
verifyVoice(!empty(lh_aa_change(array('rules'=>$rules)+$save,false,$http)['ok']), 'save rules');
$info = lh_aa_read($http);
verifyVoice($info['rules']['interval']===15 && $info['rules']['cooldown']===60 && !$commands, 'save silently with preset');
verifyVoice(lh_voice_enabled() && lh_voice_support_enabled(), 'explicit opt-in');
$base = strtotime('2026-12-10T19:00:00Z');
$scene = array('showId'=>'one','phase'=>'during','scheduled'=>true,'start'=>$base,'end'=>$base+2700,'zone'=>'UTC');
$state = array('state'=>'playing','signDisplay'=>123,'result'=>'ok','voting'=>'vote');
$tick = function ($offset, $show = array(), $status = array()) use ($base,$scene,$state,$http) {
    return lh_voice_step($show+$scene, $status+$state+array('signUntil'=>1030+$offset), $base+$offset, 1000+$offset, $http);
};
$tip = function ($id, $offset) {
    return array('support'=>lh_voice_event(array('version'=>1,'kind'=>'tip','id'=>$id,'ttlSeconds'=>60), 1000+$offset));
};
$ev = array('version'=>1,'kind'=>'tip','id'=>'paid_1','ttlSeconds'=>60,'name'=>'private','slot'=>'malicious','amount'=>400);
verifyVoice(lh_voice_event($ev, 1000) === $tip('paid_1',0)['support'], 'strip untrusted fields');
foreach (array(array('kind'=>'click'),array('version'=>2), array('ttlSeconds'=>0),array('ttlSeconds'=>61),
    array('id'=>'../other'), array('id'=>null), array('ttlSeconds'=>'5')) as $bad) {
    verifyVoice(lh_voice_event($bad+$ev,1000)===null, 'reject invalid support');
}
verifyVoice(!$tick(-5, array('phase'=>'before')), 'before show silent');
verifyVoice($tick(0)['action']==='welcome' && $commands===array('0'), 'welcome');
verifyVoice(!$tick(3), 'welcome deduplicated across ticks');
verifyVoice(!empty($tick(10,array(),$tip('early',10))['skipped']), 'global spacing');
verifyVoice(!$tick(61,array(),$tip('early',61)), 'no delayed attempt after cooldown');
verifyVoice(!$tick(65,array(),$tip('expired',3)), 'expired support');
verifyVoice($tick(70,array(),$tip('a',70))['action']==='thanks', 'confirmed tip');
verifyVoice(!$tick(140,array(),$tip('a',140)), 'same ID with fresh timestamp ignored');
verifyVoice(!empty($tick(150,array(),$tip('b',150)+array('intro'=>true))['skipped']), 'no audio during intro');
verifyVoice(!$tick(155,array(),$tip('b',150)), 'blocked event consumed');
$reply = 0;
verifyVoice(!empty($tick(165,array(),$tip('c',165))['failed']), 'unconfirmed command');
$reply = 200;
verifyVoice(!$tick(235,array(),$tip('c',235)) && $commands===array('0','2','2'), 'timeout never retried');
verifyVoice(!empty($tick(240,array(),$tip('d',240))['skipped']), 'per-show thanks limit');
verifyVoice(!$tick(898), 'no early reminder');
verifyVoice($tick(900)['action']==='reminder', '15-minute reminder');
verifyVoice(!$tick(905), 'repeated reminder skipped');
verifyVoice(!empty($tick(1800)['skipped']), 'per-show reminder limit');
$player['status_name'] = 'idle';
$off = array('state'=>'off','voting'=>'waiting');
verifyVoice(!$tick(2700,array('phase'=>'after','showId'=>'cancelled'),$off), 'cancelled show silent');
verifyVoice($tick(2740,array('phase'=>'after','end'=>$base+2740),$off)['action']==='closing', 'closing at actual stop');
verifyVoice(!$tick(2742,array('phase'=>'after','end'=>$base+2740),$off), 'closing once');
verifyVoice($commands===array('0','2','2','1','3'), 'exact show commands');
$player['status_name']='playing';
$second=array('showId'=>'two','start'=>$base+3300,'end'=>$base+5800);
verifyVoice($tick(3300,$second)['action']==='welcome', 'second show welcome');
verifyVoice(!$tick(4225,$second), 'no catch-up on late worker start');
verifyVoice(!empty($tick(5100,$second,array('result'=>'offline'))['skipped']), 'offline silence');
verifyVoice(!$tick(5104,$second), 'no replay after reconnect');
$third = array('showId'=>'third','start'=>$base+6100,'end'=>$base+6200,'phase'=>'last');
verifyVoice($tick(6100,$third)['action']==='welcome', 'scheduled one-song show welcome');
$player['status_name'] = 'idle';
verifyVoice($tick(6200,array('phase'=>'after')+$third,$off)['action']==='closing', 'one-song show closing');
$player['status_name'] = 'playing';
verifyVoice(!empty($tick(15000, array('showId'=>'quiet','start'=>$base+15000,'end'=>$base+18200))['skipped']), 'quiet before midnight');
verifyVoice(lh_voice_quiet($rules,lh_voice_local(strtotime('2026-12-11T05:59:00Z'),'UTC')), 'quiet before 6');
verifyVoice(!lh_voice_quiet($rules,lh_voice_local(strtotime('2026-12-11T06:00:00Z'),'UTC')), 'resume at 6');
verifyVoice(lh_voice_night(lh_voice_local(strtotime('2026-12-11T02:00:00Z'),'UTC'))==='2026-12-10', 'noon boundary');
$report = lh_voice_summary($pair,$base+6200);
verifyVoice(count($report['nights'])===7 && array_sum(array_column($report['nights'],'automatic'))===8, 'nightly attempts include timeout');
verifyVoice(strpos(json_encode($report),'early')===false && strpos(json_encode($report),$pair['key'])===false, 'no tip IDs or key on page');
lh_write_json('status.json', array('intro'=>true));
verifyVoice(isset(lh_aa_change(array('action'=>'parking','slot'=>$bindings['parking']), true, $http)['error']), 'manual waits for the intro to finish');
// The error text, because a second try can also be refused for coming too soon.
lh_write_json('status.json', array('shoutout'=>true));
verifyVoice(strpos(lh_aa_change(array('action'=>'parking','slot'=>$bindings['parking']), true, $http)['error'] ?? '', 'Wait for the next song')===0, 'manual waits for a shout-out');
verifyVoice(lh_aa_change(array('enabled'=>false),false,$http)['ok'] && !lh_voice_support_enabled(), 'master off disables capability');
verifyVoice(!$tick(15500,$third) && count($commands)===8, 'no dispatch with master off');
lighthuntfpppluginUnpair();
verifyVoice(!is_file(lh_file('voice-history.json')), 'unpair removes audio history');
echo "OK: $count voice checks passed\n";

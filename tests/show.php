<?php
namespace LightHunt;
require_once __DIR__ . '/../lib/lighthunt.php';
require_once __DIR__ . '/../lib/matrix.php';
$count = 0;
function expectShow($ok, $reason)
{
    global $count;
    if (!$ok) throw new \RuntimeException($reason);
    $count++;
}
$zone = 'America/Los_Angeles';
$start = (new \DateTimeImmutable('2026-12-14 23:55', new \DateTimeZone($zone)))->getTimestamp();
$end = $start + 600;
$off = array('state'=>'off');
$idle = array('scheduler'=>array('enabled'=>1, 'status'=>'idle', 'nextPlaylist'=>array(
    'playlistName'=>'Holiday','scheduledStartTime'=>$start)), 'status_name'=>'idle');
$current = array('playlistName'=>'Holiday','actualStartTime'=>$start,'actualEndTime'=>$end,'stopType'=>0);
$fpp = array('scheduler'=>array('enabled'=>1,'currentPlaylist'=>$current,'status'=>'playing'),
    'current_playlist'=>array('playlist'=>'Holiday'),'status_name'=>'playing');
$playing = array('state'=>'playing','remaining'=>45);
$cfg = lh_show_options(array('showtimes'=>true)) + array('messages'=>LH_SIGN_MESSAGES, 'layout'=>'split',
    'station'=>'99.7', 'width'=>128, 'height'=>32, 'displayId'=>29696);
$before = lh_show_phase($idle, $off, false, null, $start-60, $zone);
expectShow($before['phase']==='before', 'verified next time');
expectShow(lh_sign_window($cfg, $before, $start-901)==='idle', 'before window');
expectShow(lh_sign_window($cfg, $before, $start-900)==='before', 'inside window');
expectShow(lh_sign_window($cfg, $before, $start)==='starting', 'no blank between polls');
expectShow(lh_sign_window($cfg, $before, $start+8)==='idle', 'start unconfirmed');
$doc = array('result'=>'ok', 'state'=>'off', 'signUntil'=>45, 'signDisplay'=>29696, 'show'=>$before);
$scene = lh_sign_scene($cfg, $doc, 20, $start-60);
expectShow($scene['kind']==='before' && $scene['title']==='11:55 PM', 'player local time');
expectShow(lh_sign_frame($cfg, $scene)['lines']===array('SHOW STARTS','11:55 PM','99.7 FM'), 'time fits');
$cancel = $idle;
$cancel['scheduler']['enabled'] = 0;
expectShow(lh_show_phase($cancel, $off, false, $before, $start-30, $zone)['phase']==='idle', 'canceled night');
expectShow(lh_show_phase($idle, $off, false, $before, $end, $zone)['phase']==='idle', 'missed start cannot close');
$during = lh_show_phase($fpp,$playing,false,$before,$start+10,$zone);
expectShow($during['phase']==='during' && $during['scheduled'], 'scheduled music');
$mid = lh_show_phase($fpp,$playing,true,$during,$start+330,$zone);
expectShow($mid['phase']==='intermission' && $mid['showId']===$during['showId'], 'same show across midnight');
$last = lh_show_phase($fpp,$playing,false,$mid,$end-15,$zone);
expectShow($last['phase']==='last', 'last song will play through scheduled stop');
$fpp['status_name']='stopping gracefully';
expectShow(lh_show_phase($fpp,$playing,false,$last,$end+10,$zone)['phase']==='last', 'graceful stop is still playing');
$idle['scheduler']['nextPlaylist']['scheduledStartTime']=$end+460;
$after=lh_show_phase($idle,$off,false,$last,$end+30,$zone);
expectShow($after['phase']==='after' && $after['end']===$end+30, 'start after window at actual stop');
$again=lh_show_phase($idle,$off,false,$after,$end+45,$zone);
expectShow($again===$after, 'do not extend closing with every poll');
expectShow(lh_sign_window($cfg,$after,$end+100)==='after', 'thank-you');
expectShow(lh_sign_window($cfg,$after,$end+330)==='before', 'second show');
unset($after['next']);
expectShow(lh_sign_window($cfg,$after,$end+330)==='idle', 'release after show');
$fpp['scheduler']['currentPlaylist']['actualStartTime']=$end+460;
$fpp['scheduler']['currentPlaylist']['actualEndTime']=$end+960;
expectShow(lh_show_phase($fpp,$playing,false,$after,$end+461,$zone)['showId']!==$during['showId'], 'two runs of one playlist');
$fpp['scheduler']['status']='manual';
$manual=lh_show_phase($fpp,$playing,false,null,$start,$zone);
expectShow(!$manual['scheduled'] && $manual['phase']==='during', 'manual playback without invented time');
expectShow(lh_show_phase($idle,$off,false,$manual,$end+600,$zone)['phase']==='idle', 'no scheduled closing for manual');
foreach (array('2026-11-01 08:30 UTC'=>'01:30','2026-11-01 09:30 UTC'=>'01:30','2026-03-08 10:15 UTC'=>'03:15') as $utc=>$local) {
    expectShow(lh_show_time(strtotime($utc),$zone)===$local, 'DST ' . $utc);
}
foreach (array(array('beforeMinutes'=>121),array('afterMinutes'=>-1),array('darkStart'=>'20:00'),array('darkStart'=>'20:00','darkEnd'=>'20:00')) as $bad) {
    expectShow(isset(lh_show_options($bad)['error']), 'invalid owner setting');
}
$cfg['darkStart']='23:45';$cfg['darkEnd']='00:10';
$test = new \DateTimeImmutable('2026-12-15 00:05', new \DateTimeZone(lh_show_zone()));
expectShow(lh_sign_window($cfg,$during,$test->getTimestamp())==='dark', 'blackout after midnight');
expectShow(lh_sign_window($cfg,$during,$test->getTimestamp()+300)==='during', 'blackout end');
echo "OK: $count showtime checks passed\n";

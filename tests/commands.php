<?php
// Falcon Player commands: the real scripts leave notes, the poller sends them.
namespace LightHunt;

$media = sys_get_temp_dir() . '/lh-commands-' . uniqid(getmypid() . '-');
mkdir($media . '/plugindata/lighthunt-fpp-plugin', 0775, true);
mkdir($media . '/sequences', 0775, true);
mkdir($media . '/logs', 0775, true);
putenv('FPP_MEDIA_DIR=' . $media);
putenv('LIGHTHUNT_RUN_DIR=' . $media);
require_once __DIR__ . '/../api.php';
eval('namespace { function json($v) { return $v; } }'); // Falcon Player's own, in the global namespace
$count = 0;
function same($got, $want, $what)
{
    global $count;
    $count++;
    if ($got !== $want) {
        fwrite(STDERR, "FAIL: $what (got " . json_encode($got) . ', want ' . json_encode($want) . ")\n");
        exit(1);
    }
}
// As Falcon Player runs them: the script's full path, the owner's arguments, and three variables. Not even a PATH.
function run($script, ...$args)
{
    global $media;
    $p = proc_open(array_merge(array(__DIR__ . '/../commands/' . $script), $args), array(), $pipes, '/', array('MEDIADIR' => $media, 'FPPDIR' => '/opt/fpp', 'SCRIPTDIR' => 'x'));
    return proc_close($p);
}
$list = json_decode(file_get_contents(__DIR__ . '/../commands/descriptions.json'), true);
same(array_column($list, 'name'), array('Light Hunt - Voting', 'Light Hunt - Request Song'), 'the names Falcon Player lists');
foreach ($list as $c) {
    same(is_executable(__DIR__ . '/../commands/' . $c['script']), true, 'Falcon Player can run ' . $c['script']);
}
same($list[0]['args'][0]['contents'], array_keys(LH_COMMANDS), 'every choice in the list is one the poller knows');

$sent = array();
$answer = array('code' => 200, 'json' => array('ok' => true, 'message' => 'Fine.'), 'retryAfter' => null);
$io = array('vote' => function ($path, $body, $key) use (&$sent, &$answer) { $sent[] = array($path, $body, $key); return $answer; });
$S = lh_new_state();
$mono = 1000;
$tick = function ($online = true) use (&$S, &$sent, $io, &$mono) { $sent = array(); lh_command_tick($S, 'key', $io, $mono += 5, $online); return array_column($sent, 1); };
$said = function () { return lh_read_json('command.json')['message'] ?? null; };

lh_write_json('config.json', array('key' => 'lhr_' . str_repeat('k', 43), 'displayId' => 1)); // the switch counts only on a paired player
// Off on this player: nothing is sent, and the page says why.
lh_write_json('voting.json', array('enabled' => false));
same(run('voting.sh', 'Voting on'), 0, 'the script ends well');
same(array($tick(), $said(), lh_command_notes()), array(array(), 'Song voting is off on this player, so nothing changed.', array()), 'nothing goes out while the owner has voting off here');
lh_write_json('voting.json', array('enabled' => true));

// Only count my show: the same, whatever the voting switch says.
lh_write_json('stats.json', array('enabled' => true));
run('voting.sh', 'Voting on');
same(array($tick(), $said(), lh_command_notes()), array(array(), 'Song voting is off on this player, so nothing changed.', array()), 'nothing goes out while the player only counts the show');
@unlink(lh_file('stats.json'));

// Each choice, in the order they were asked for, one a poll.
foreach (array_keys(LH_COMMANDS) as $choice) {
    run('voting.sh', $choice);
    usleep(1100000 / count(LH_COMMANDS)); // a Mac's `date` counts only whole seconds
}
$order = array_map(function ($f) { return LH_COMMANDS[trim(explode("\n", file_get_contents($f))[1])]; }, lh_command_notes());
sort($order);
$want = array_values(LH_COMMANDS);
sort($want);
same($order, $want, 'each command leaves one note');
lh_command_forget();
$note = function ($n, $kind, $what, $age = 0) { $f = lh_file(sprintf('command-%03d-1', $n)); file_put_contents($f, "$kind\n$what\n"); touch($f, time() - $age); };
foreach (array_values(array_keys(LH_COMMANDS)) as $i => $choice) $note($i, 'voting', $choice);
$got = array();
for ($i = 0; $i < 7; $i++) $got[] = $tick();
same($got, array(array(array('command' => 'on')), array(array('command' => 'off')), array(array('command' => 'view_only')), array(array('command' => 'picks')), array(array('command' => 'clear')), array(), array()), 'oldest first, one a poll, each once');

// A button. Names as they come: quotes, spaces, other alphabets, something that looks like a shell command.
foreach (array('Carol of the Bells.fseq', "Rockin' \"Around\" \$(touch x); `id`.fseq", 'Noël Café Lights.fseq', '-n.fseq', '%s\\n.fseq') as $song) {
    run('request.sh', $song);
    same($tick(), array(array('command' => 'request', 'song' => $song)), 'the song arrives as it is: ' . $song);
}
same($said(), 'Fine.', 'the page shows what Light Hunt answered');
same(strpos((string) file_get_contents(lh_log_file()), 'Command "Carol of the Bells.fseq": Fine.') !== false, true, 'and so does the log');

// Light Hunt out of reach: kept, tried again no sooner than 10 seconds, then sent once.
$note(1, 'voting', 'Voting off', 3600);
same(array($tick(false), count(lh_command_notes())), array(array(), 1), 'offline: it waits');
$answer['code'] = 503;
same(array(count($tick()), count($tick()), count($tick()), count(lh_command_notes())), array(1, 0, 1, 1), 'a failure: tried again after 10 seconds');
$answer = array('code' => 429, 'json' => null, 'retryAfter' => 60);
$tick(); $tick();
same(count($tick()), 0, 'told to slow down: it waits as long as asked');
$answer = array('code' => 200, 'json' => array('ok' => true, 'message' => 'Voting is paused.'), 'retryAfter' => null);
$mono += 60;
same(array($tick(), $tick(), $said()), array(array(array('command' => 'off')), array(), 'Voting is paused.'), 'then once');

// Too old, or nonsense.
$note(1, 'request', 'A.fseq', 121);
$note(2, 'voting', 'Voting on', LH_COMMAND_KEEP_SECONDS + 1);
$note(3, 'voting', 'on');
$note(4, 'voting', '');
$note(5, 'request', '');
$note(6, 'request', 'B.fseq', 119);
same($tick(), array(array('command' => 'request', 'song' => 'B.fseq')), 'old and empty notes are dropped, and do not hold up the next');
same(lh_command_notes(), array(), 'none is left');
$answer = array('code' => 400, 'json' => array('error' => 'x'), 'retryAfter' => null);
$note(1, 'request', 'A.fseq');
$tick();
same(array($said(), lh_command_notes()), array('Light Hunt refused it (HTTP 400).', array()), 'a refusal is not tried again');

// A winner whose song waits behind its intro comes first.
$note(1, 'request', 'A.fseq');
$S['vote']['chain'] = array('at' => $mono, 'song' => 'x', 'intro' => 'y', 'playing' => true, 'roundId' => 'r');
same(array($tick(), count(lh_command_notes())), array(array(), 1), 'never while a winner still has to be queued');
$S['vote']['chain'] = null;

// Someone leans on the button.
lh_command_forget();
for ($i = 0; $i < 25; $i++) run('request.sh', 'A.fseq');
same(count(lh_command_notes()), 5, 'at most 5 requests wait');
run('voting.sh', 'Voting off');
same(count(lh_command_notes()), 6, 'and they never crowd out a scheduled "Voting off"');
for ($i = 0; $i < 25; $i++) run('voting.sh', 'Voting on');
same(count(lh_command_notes()), 25, 'of those, at most 20');
// Offline, a request behind an order that may wait half a day still goes out of date.
lh_command_forget();
$note(1, 'voting', 'Voting off', 3600);
$note(2, 'request', 'A.fseq', 121);
$tick(false);
same(array_map('basename', lh_command_notes()), array('command-001-1'), 'an old request behind a waiting order is dropped while offline');
$answer = array('code' => 200, 'json' => null, 'retryAfter' => null);
$mono += 60;
$tick();
same(count(lh_command_notes()), 1, 'a sign-in page that answers 200 is not Light Hunt: the order is kept');
$answer = array('code' => 200, 'json' => array('ok' => true, 'message' => 'Fine.'), 'retryAfter' => null);
$mono += 60;
$tick();
same(lh_command_notes(), array(), 'and sent when Light Hunt answers');
clearstatcache();
same(substr(sprintf('%o', fileperms(lh_file('command.json'))), -3), '644', 'the plugin page can read what the last command did');
$note(3, 'request', 'A.fseq');
\lighthuntfpppluginSavePairing('lhr_' . str_repeat('k', 43), array('id' => 1, 'name' => 'x'), function () { return null; });
same(lh_command_notes(), array(), 'a new pairing gets none of them');

// The list a button picks from.
file_put_contents($media . '/sequences/b.fseq', '');
file_put_contents($media . '/sequences/A.fseq', '');
same(\lighthuntfpppluginSongs(), array('A.fseq', 'b.fseq'), 'before Light Hunt has a list: the sequences on this player');
lh_write_json('songs.json', array('Zoo.fseq', 'Jingle.mp3'));
same(\lighthuntfpppluginSongs(), array('Jingle.mp3', 'Zoo.fseq'), 'then the songs Light Hunt has');

// A player with no plugin data folder (just uninstalled).
exec('rm -r ' . escapeshellarg($media));
same(run('voting.sh', 'Voting on'), 0, 'after an uninstall it does nothing');
same(is_dir($media), false, 'and makes no folder');
echo "OK: $count command checks passed\n";

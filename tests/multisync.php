<?php
/**
 * Tests for FPP Native MultiSync UDP listener (fpp-plugin/lib/multisync.php) and
 * audio-run.php / lib/audio.php integration.
 *
 * Run: php fpp-plugin/tests/multisync.php
 */
namespace LightHunt;

$tmp = sys_get_temp_dir() . '/lh-multisync-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/logs', 0700, true);
@mkdir($tmp . '/plugindata/lighthunt-fpp-plugin', 0700, true);
putenv('FPP_MEDIA_DIR=' . $tmp);
putenv('LIGHTHUNT_SHM_DIR=' . $tmp . '/shm');
putenv('LIGHTHUNT_BASE_URL=http://127.0.0.1:1');
putenv('LIGHTHUNT_FPP_URL=http://127.0.0.1:1');
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });

require_once __DIR__ . '/../lib/lighthunt.php';

$count = $failed = 0;
function same($got, $want, $what)
{
    global $count, $failed;
    $count++;
    if ($got !== $want) {
        $failed++;
        fwrite(STDERR, "FAIL: $what\n  got:  " . json_encode($got) . "\n  want: " . json_encode($want) . "\n");
    }
}
function ok($yes, $what)
{
    same((bool) $yes, true, $what);
}

/** Builds a real binary FPP MultiSync UDP packet matching FPP's ControlPacket + SyncPacket layout. */
function build_multisync_packet($action, $type, $frame, $seconds, $filename, $opts = array())
{
    $magic = array_key_exists('magic', $opts) ? $opts['magic'] : 'FPPD';
    $pktType = array_key_exists('packetType', $opts) ? $opts['packetType'] : 1;
    $trailing = array_key_exists('trailing', $opts) ? $opts['trailing'] : '';
    $namePayload = $filename . "\0" . $trailing;
    $extraLen = array_key_exists('extraDataLen', $opts) ? $opts['extraDataLen'] : (10 + strlen($namePayload));
    $rawSeconds = array_key_exists('rawSeconds', $opts) ? $opts['rawSeconds'] : pack('g', (float) $seconds);
    return pack('a4CvCCV', $magic, $pktType, $extraLen, $action, $type, $frame) . $rawSeconds . $namePayload;
}

/* ---------- 1. Binary packet parsing (START, STOP, SYNC, OPEN) ---------- */

$startPkt = build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3');
$parsedStart = lh_multisync_parse($startPkt);
same($parsedStart, array('action' => 'start', 'file' => 'Wizards.mp3', 'seconds' => 0.0, 'frame' => 0), 'parses SYNC_PKT_START media packet');

$stopPkt = build_multisync_packet(1, 1, 2850, 142.5, 'Wizards.mp3');
$parsedStop = lh_multisync_parse($stopPkt);
same($parsedStop, array('action' => 'stop', 'file' => 'Wizards.mp3', 'seconds' => 142.5, 'frame' => 2850), 'parses SYNC_PKT_STOP media packet');

$stopEmptyName = build_multisync_packet(1, 1, 0, 0.0, '');
same(lh_multisync_parse($stopEmptyName), array('action' => 'stop', 'file' => '', 'seconds' => 0.0, 'frame' => 0), 'allows empty filename on SYNC_PKT_STOP');

$syncPkt = build_multisync_packet(2, 1, 905, 45.25, 'Carol of the Bells.mp3');
$parsedSync = lh_multisync_parse($syncPkt);
same($parsedSync, array('action' => 'sync', 'file' => 'Carol of the Bells.mp3', 'seconds' => 45.25, 'frame' => 905), 'parses SYNC_PKT_SYNC media packet');

$openPkt = build_multisync_packet(3, 1, 0, 0.0, 'Intro.mp3');
$parsedOpen = lh_multisync_parse($openPkt);
same($parsedOpen, array('action' => 'open', 'file' => 'Intro.mp3', 'seconds' => 0.0, 'frame' => 0), 'parses SYNC_PKT_OPEN media packet');

$utf8Pkt = build_multisync_packet(2, 1, 42, 12.5, "No\xc3\xabl 2026 - Sleigh Ride.mp3", array('trailing' => 'IGNORED_TAIL'));
same(lh_multisync_parse($utf8Pkt), array('action' => 'sync', 'file' => "No\xc3\xabl 2026 - Sleigh Ride.mp3", 'seconds' => 12.5, 'frame' => 42), 'stops cleanly at NUL terminator and preserves UTF-8 filename');

// Packet without trailing NUL terminator still parses cleanly up to extraDataLen.
$noNul = pack('a4CvCCVg', 'FPPD', 1, 10 + strlen('NoNul.mp3'), 0, 1, 5, 1.5) . 'NoNul.mp3';
same(lh_multisync_parse($noNul), array('action' => 'start', 'file' => 'NoNul.mp3', 'seconds' => 1.5, 'frame' => 5), 'parses media filename bounded by extraDataLen without NUL');

/* ---------- 2. Sequence-only, corrupt, truncated, NaN, and negative-seconds rejection ---------- */

same(lh_multisync_parse(build_multisync_packet(0, 0, 10, 0.5, 'Wizards.fseq')), null, 'ignores SYNC_FILE_SEQ start packet');
same(lh_multisync_parse(build_multisync_packet(2, 0, 500, 25.0, 'Wizards.fseq')), null, 'ignores SYNC_FILE_SEQ sync packet');
same(lh_multisync_parse(build_multisync_packet(1, 0, 500, 25.0, 'Wizards.fseq')), null, 'ignores SYNC_FILE_SEQ stop packet');

same(lh_multisync_parse(build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3', array('magic' => 'XXXX'))), null, 'rejects wrong magic');
same(lh_multisync_parse(build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3', array('magic' => 'fppd'))), null, 'rejects lowercase magic');
same(lh_multisync_parse(build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3', array('packetType' => 0))), null, 'rejects non-sync packetType 0');
same(lh_multisync_parse(build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3', array('packetType' => 2))), null, 'rejects non-sync packetType 2');
same(lh_multisync_parse(build_multisync_packet(4, 1, 0, 0.0, 'Wizards.mp3')), null, 'rejects unknown syncAction 4');
same(lh_multisync_parse(build_multisync_packet(0, 2, 0, 0.0, 'Wizards.mp3')), null, 'rejects unknown syncType 2');

same(lh_multisync_parse(substr($startPkt, 0, 16)), null, 'rejects packet shorter than 17 bytes');
same(lh_multisync_parse(substr($startPkt, 0, strlen($startPkt) - 1)), null, 'rejects packet shorter than declared extraDataLen');
same(lh_multisync_parse(build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3', array('extraDataLen' => 9))), null, 'rejects extraDataLen < 10');

same(lh_multisync_parse(build_multisync_packet(2, 1, 1, 0.0, 'Wizards.mp3', array('rawSeconds' => pack('g', NAN)))), null, 'rejects NaN secondsElapsed');
same(lh_multisync_parse(build_multisync_packet(2, 1, 1, 0.0, 'Wizards.mp3', array('rawSeconds' => pack('g', INF)))), null, 'rejects +INF secondsElapsed');
same(lh_multisync_parse(build_multisync_packet(2, 1, 1, 0.0, 'Wizards.mp3', array('rawSeconds' => pack('g', -INF)))), null, 'rejects -INF secondsElapsed');
same(lh_multisync_parse(build_multisync_packet(2, 1, 1, -0.05, 'Wizards.mp3')), null, 'rejects negative secondsElapsed');

same(lh_multisync_parse(build_multisync_packet(0, 1, 0, 0.0, '')), null, 'rejects empty filename on START');
same(lh_multisync_parse(build_multisync_packet(2, 1, 0, 5.0, '')), null, 'rejects empty filename on SYNC');
same(lh_multisync_parse(build_multisync_packet(3, 1, 0, 0.0, '')), null, 'rejects empty filename on OPEN');
same(lh_multisync_parse(null), null, 'rejects null input');
same(lh_multisync_parse(''), null, 'rejects empty string');

/* ---------- 3. lh_audio_multisync_to_status & lh_audio_multisync_merge ---------- */

$base = array(
    'fppd' => 'running',
    'version' => '10.2',
    'mode_name' => 'player',
    'uuid' => 'pi-1234',
    'status_name' => 'playing',
    'current_song' => 'Old.mp3',
    'current_sequence' => 'Old.fseq',
    'seconds_remaining' => '90',
    'milliseconds_elapsed' => 50000,
    'current_playlist' => array('playlist' => 'Christmas', 'index' => '2', 'count' => '10'),
);

$stStart = lh_audio_multisync_to_status($parsedStart, $base);
same($stStart['status_name'], 'playing', 'start -> status_name playing');
same($stStart['current_song'], 'Wizards.mp3', 'start -> new current_song');
same($stStart['milliseconds_elapsed'], 0, 'start -> milliseconds_elapsed 0');
same($stStart['seconds_played'], '0', 'start -> seconds_played 0');
same($stStart['current_sequence'], '', 'start on song change clears stale sequence');
same(array_key_exists('seconds_remaining', $stStart), false, 'start on song change clears stale seconds_remaining');
same(array($stStart['version'], $stStart['uuid'], $stStart['mode_name']), array('10.2', 'pi-1234', 'player'), 'start preserves FPP metadata');

$stSyncSame = lh_audio_multisync_to_status(
    array('action' => 'sync', 'file' => 'Old.mp3', 'seconds' => 62.345, 'frame' => 1247),
    $base
);
same($stSyncSame['milliseconds_elapsed'], 62345, 'sync -> exact ms');
same($stSyncSame['seconds_played'], '62', 'sync -> whole seconds');
same($stSyncSame['current_sequence'], 'Old.fseq', 'sync on same song keeps sequence metadata');
same($stSyncSame['seconds_remaining'], '90', 'sync on same song keeps seconds_remaining');

$stStop = lh_audio_multisync_to_status($parsedStop, $base);
same($stStop['status_name'], 'idle', 'stop -> status_name idle');
same($stStop['current_song'], '', 'stop -> clears current_song');
same($stStop['milliseconds_elapsed'], 0, 'stop -> resets milliseconds_elapsed');
same(lh_build_report($stStop)['state'], 'off', 'stop status builds off report');

same(lh_audio_multisync_to_status($parsedOpen, $base), null, 'open returns null (not yet playing)');
same(lh_audio_multisync_to_status(null, $base), null, 'invalid event returns null');

// Merge behavior: prefers fresh HTTP when it agrees, overrides when HTTP lags or fails.
$httpAgreed = array('status_name' => 'playing', 'current_song' => 'Wizards.mp3', 'milliseconds_elapsed' => 45260, 'version' => '10.2');
$syncEvent = array('action' => 'sync', 'file' => 'Wizards.mp3', 'seconds' => 45.25, 'frame' => 905);
same(lh_audio_multisync_merge($httpAgreed, $syncEvent), $httpAgreed, 'merge keeps HTTP status when already in sync');

$httpLaggingSong = array('status_name' => 'playing', 'current_song' => 'Old.mp3', 'milliseconds_elapsed' => 180000, 'version' => '10.2');
$mergedStart = lh_audio_multisync_merge($httpLaggingSong, $parsedStart);
same(array($mergedStart['current_song'], $mergedStart['milliseconds_elapsed']), array('Wizards.mp3', 0), 'merge overrides lagging HTTP song on START');

$mergedStop = lh_audio_multisync_merge($httpLaggingSong, $parsedStop);
same(array($mergedStop['status_name'], $mergedStop['current_song']), array('idle', ''), 'merge overrides lagging HTTP playing on STOP');

$httpLaggingSeek = array('status_name' => 'playing', 'current_song' => 'Wizards.mp3', 'milliseconds_elapsed' => 5000, 'version' => '10.2');
$mergedSeek = lh_audio_multisync_merge($httpLaggingSeek, $syncEvent);
same($mergedSeek['milliseconds_elapsed'], 45250, 'merge overrides lagging HTTP position on seek > LH_AUDIO_MOVED');

$mergedOffline = lh_audio_multisync_merge(null, $syncEvent, $base);
same(array($mergedOffline['current_song'], $mergedOffline['milliseconds_elapsed'], $mergedOffline['version']), array('Wizards.mp3', 45250, '10.2'), 'merge falls back to MultiSync + cached base when HTTP returns null');

/* ---------- 4. Real loopback UDP bind / send / drain / wait round-trip ---------- */

same(lh_multisync_open(-1), null, 'invalid port returns null cleanly without warnings');
same(lh_multisync_drain(null), null, 'drain(null) returns null cleanly');
$tNull0 = lh_audio_ms();
same(lh_multisync_wait(null, 10), null, 'wait(null, 10) degrades to sleep and returns null');
ok(lh_audio_ms() - $tNull0 >= 5.0, 'wait(null, 10) actually slept instead of spinning');

if (function_exists('socket_create')) {
    $rx = lh_multisync_open(0, '127.0.0.1');
    ok(lh_multisync_is_socket($rx), 'lh_multisync_open binds ephemeral loopback UDP socket');
    $boundAddr = '';
    $boundPort = 0;
    ok(socket_getsockname($rx, $boundAddr, $boundPort) && $boundPort > 0, "ephemeral UDP port assigned ($boundPort)");

    $tx = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    ok(lh_multisync_is_socket($tx), 'loopback sender UDP socket created');

    // Empty queue returns null immediately (non-blocking).
    same(lh_multisync_drain($rx), null, 'drain on empty socket returns null immediately');

    // Burst: corrupt + sequence-only + START + SYNC + sequence-only -> drain keeps latest media (SYNC).
    $burst = array(
        'not-a-packet',
        build_multisync_packet(2, 0, 100, 5.0, 'Wizards.fseq'),
        build_multisync_packet(0, 1, 0, 0.0, 'Wizards.mp3'),
        build_multisync_packet(2, 1, 250, 12.5, 'Wizards.mp3'),
        build_multisync_packet(2, 0, 251, 12.55, 'Wizards.fseq'),
    );
    foreach ($burst as $datagram) {
        socket_sendto($tx, $datagram, strlen($datagram), 0, '127.0.0.1', $boundPort);
    }
    usleep(2000);
    $drained = lh_multisync_drain($rx);
    same($drained, array('action' => 'sync', 'file' => 'Wizards.mp3', 'seconds' => 12.5, 'frame' => 250), 'drain skips corrupt/seq packets and returns latest media event');
    same(lh_multisync_drain($rx), null, 'socket is empty after drain');

    // Sequence-only packet during wait must NOT wake early; timeout expires cleanly.
    $seqOnly = build_multisync_packet(2, 0, 300, 15.0, 'Wizards.fseq');
    socket_sendto($tx, $seqOnly, strlen($seqOnly), 0, '127.0.0.1', $boundPort);
    $tSeq0 = lh_audio_ms();
    $resSeq = lh_multisync_wait($rx, 25);
    $seqElapsed = lh_audio_ms() - $tSeq0;
    same($resSeq, null, 'wait ignores sequence-only packet and returns null on timeout');
    ok($seqElapsed >= 18.0, "wait did not wake prematurely on sequence-only packet ({$seqElapsed} ms)");

    // Queued media packet wakes lh_multisync_wait in < 5 ms (vs 500 ms timeout).
    $wakePkt = build_multisync_packet(0, 1, 0, 0.0, 'InstantWake.mp3');
    socket_sendto($tx, $wakePkt, strlen($wakePkt), 0, '127.0.0.1', $boundPort);
    $tWake0 = lh_audio_ms();
    $resWake = lh_multisync_wait($rx, 500);
    $wakeMs = lh_audio_ms() - $tWake0;
    same($resWake, array('action' => 'start', 'file' => 'InstantWake.mp3', 'seconds' => 0.0, 'frame' => 0), 'wait returns media packet immediately');
    ok($wakeMs < 50.0, "wait woke immediately on queued media packet ({$wakeMs} ms vs 500 ms timeout)");

    // Async delivery from child process while parent is actively blocked in socket_select().
    if (function_exists('proc_open')) {
        $asyncPayloadHex = bin2hex(build_multisync_packet(1, 1, 400, 20.0, 'InstantStop.mp3'));
        $childCode = sprintf(
            'fwrite(STDOUT, "R"); fflush(STDOUT); usleep(15000); $s = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP); $p = hex2bin("%s"); socket_sendto($s, $p, strlen($p), 0, "127.0.0.1", %d); socket_close($s);',
            $asyncPayloadHex,
            $boundPort
        );
        $proc = proc_open(array(PHP_BINARY, '-r', $childCode), array(1 => array('pipe', 'w')), $pipes);
        if (is_resource($proc)) {
            @fread($pipes[1], 1);
            fclose($pipes[1]);
        }
        $tAsync0 = lh_audio_ms();
        $resAsync = lh_multisync_wait($rx, 1000);
        $asyncMs = lh_audio_ms() - $tAsync0;
        if (is_resource($proc)) {
            proc_close($proc);
        }
        same($resAsync, array('action' => 'stop', 'file' => 'InstantStop.mp3', 'seconds' => 20.0, 'frame' => 400), 'socket_select wakes on async UDP STOP packet');
        ok($asyncMs < 400.0, "socket_select woke promptly on async UDP packet ({$asyncMs} ms vs 1000 ms timeout)");
    }

    socket_close($tx);
    lh_multisync_close($rx);
}

/* ---------- 4b. Wave 9A: LH_MULTISYNC_ACTION_PREPARE, lh_multisync_parse_any, lh_multisync_stream, float64 sequence frame*stepMs ---------- */

same(LH_MULTISYNC_ACTION_PREPARE, 4, 'LH_MULTISYNC_ACTION_PREPARE constant is 4');

$prepMedia = build_multisync_packet(LH_MULTISYNC_ACTION_PREPARE, 1, 0, 0.0, 'NextSong.mp3');
same(lh_multisync_parse($prepMedia), null, 'lh_multisync_parse stays backwards-compatible (ignores action 4 prepare)');
same(lh_multisync_parse_any($prepMedia), array('type' => 'media', 'action' => 'prepare', 'file' => 'NextSong.mp3', 'seconds' => 0.0, 'frame' => 0), 'lh_multisync_parse_any parses media PREPARE action 4');

$seqSync = build_multisync_packet(2, 0, 1000, 0.0, 'ShowSeq.fseq');
same(lh_multisync_parse($seqSync), null, 'lh_multisync_parse stays backwards-compatible (ignores sequence packets)');
same(lh_multisync_parse_any($seqSync), array('type' => 'sequence', 'action' => 'sync', 'file' => 'ShowSeq.fseq', 'seconds' => 0.0, 'frame' => 1000), 'lh_multisync_parse_any parses sequence SYNC packet');

$seqPrep = build_multisync_packet(4, 0, 0, 0.0, 'NextSeq.fseq');
same(lh_multisync_parse_any($seqPrep), array('type' => 'sequence', 'action' => 'prepare', 'file' => 'NextSeq.fseq', 'seconds' => 0.0, 'frame' => 0), 'lh_multisync_parse_any parses sequence PREPARE packet');

// Sequence frame * stepMs conversion using lh_fseq_step_ms() and float64 arithmetic (32-bit Pi int32-safe!).
$seqDir = $tmp . '/sequences';
@mkdir($seqDir, 0700, true);
$fseq25 = pack('a4vCCvVVCCCCCC', 'PSEQ', 32, 0, 2, 32, 100, 10000, 25, 0, 0, 0, 0, 0) . str_repeat("\0", 64);
$fseq50 = pack('a4vCCvVVCCCCCC', 'PSEQ', 32, 0, 2, 32, 100, 10000, 50, 0, 0, 0, 0, 0) . str_repeat("\0", 64);
file_put_contents("$seqDir/ShowSeq.fseq", $fseq25);
file_put_contents("$seqDir/LongSeq.fseq", $fseq50);

$stSeq = lh_audio_multisync_to_status(
    array('type' => 'sequence', 'action' => 'sync', 'file' => 'ShowSeq.fseq', 'seconds' => 0.0, 'frame' => 1000),
    $base,
    $seqDir
);
same($stSeq['status_name'], 'playing', 'sequence sync -> status_name playing');
same($stSeq['current_sequence'], 'ShowSeq.fseq', 'sequence sync -> current_sequence set');
same($stSeq['milliseconds_elapsed'], 25000, 'sequence sync -> frame 1000 * 25 ms = 25000 ms');
same($stSeq['seconds_played'], '25', 'sequence sync -> seconds_played 25');

// Huge frame count past 32-bit signed int32 limit (100,000,000 * 50 = 5,000,000,000 > 2^31-1): float64 stays positive & exact.
$stHuge = lh_audio_multisync_to_status(
    array('type' => 'sequence', 'action' => 'sync', 'file' => 'LongSeq.fseq', 'seconds' => 0.0, 'frame' => 100000000),
    $base,
    $seqDir
);
same((float) $stHuge['milliseconds_elapsed'], 5000000000.0, 'sequence float64 arithmetic avoids int32 overflow on huge frame counts');
same($stHuge['seconds_played'], '5000000', 'sequence huge frame seconds_played exact');

// Sequence PREPARE returns null (not playing yet); missing fseq falls back to packet seconds; traversal ignored.
same(lh_audio_multisync_to_status(lh_multisync_parse_any($seqPrep), $base, $seqDir), null, 'sequence prepare -> null');
$stMissingSeq = lh_audio_multisync_to_status(
    array('type' => 'sequence', 'action' => 'sync', 'file' => 'Unknown.fseq', 'seconds' => 12.5, 'frame' => 500),
    $base,
    $seqDir
);
same($stMissingSeq['milliseconds_elapsed'], 12500, 'missing fseq falls back to packet seconds');
$stTrav = lh_audio_multisync_to_status(
    array('type' => 'sequence', 'action' => 'sync', 'file' => '../ShowSeq.fseq', 'seconds' => 3.0, 'frame' => 1000),
    $base,
    $seqDir
);
same($stTrav['milliseconds_elapsed'], 3000, 'path traversal does not read parent fseq');

// lh_multisync_stream & lh_multisync_drain_any round-trip via stream_select().
same(lh_multisync_stream(null), null, 'lh_multisync_stream(null) returns null safely');
if (function_exists('socket_create') && function_exists('socket_export_stream')) {
    $rx2 = lh_multisync_open(0, '127.0.0.1');
    $st2 = lh_multisync_stream($rx2);
    ok(is_resource($st2), 'lh_multisync_stream exports usable stream resource');
    $addr2 = '';
    $port2 = 0;
    socket_getsockname($rx2, $addr2, $port2);
    $tx2 = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    socket_sendto($tx2, $prepMedia, strlen($prepMedia), 0, '127.0.0.1', $port2);
    socket_sendto($tx2, $seqSync, strlen($seqSync), 0, '127.0.0.1', $port2);
    $rArr = array($st2);
    $wArr = null;
    $eArr = null;
    same(stream_select($rArr, $wArr, $eArr, 0, 100000), 1, 'exported MultiSync stream triggers stream_select()');
    $allEv = lh_multisync_drain_any($rx2);
    same(count($allEv), 2, 'lh_multisync_drain_any returns both prepare and sequence events');
    same(array($allEv[0]['action'], $allEv[1]['type']), array('prepare', 'sequence'), 'drain_any preserves arrival order and types');
    socket_close($tx2);
    lh_multisync_close($rx2);
}

/* ---------- 5. audio-run.php wiring checks ---------- */

$audioRunSrc = (string) file_get_contents(__DIR__ . '/../audio-run.php');
ok(strpos($audioRunSrc, 'LIGHTHUNT_NO_MULTISYNC') !== false, 'audio-run.php supports LIGHTHUNT_NO_MULTISYNC=1 disable switch');
ok(strpos($audioRunSrc, 'lh_multisync_open()') !== false, 'audio-run.php opens MultiSync UDP socket on startup');
ok(strpos($audioRunSrc, 'lh_multisync_wait($msSock,') !== false, 'audio-run.php waits via lh_multisync_wait()');
ok(strpos($audioRunSrc, 'lh_audio_multisync_merge(') !== false, 'audio-run.php merges MultiSync events into playback status');
ok(strpos($audioRunSrc, 'lh_multisync_close($msSock)') !== false, 'audio-run.php closes MultiSync socket on shutdown');

if ($failed) {
    fwrite(STDERR, "$failed of $count multisync checks failed\n");
    exit(1);
}
echo "OK: $count multisync checks passed\n";

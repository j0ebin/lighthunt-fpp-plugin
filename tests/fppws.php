<?php
// FPP 10.3+ /fppdws?quiet=1 WebSocket client (lib/fppws.php) and lh_audio_ws_merge() tests.
// Included by run.php, or run on its own: php fpp-plugin/tests/fppws.php
if (!function_exists('check')) {
    $failures = 0;
    $checks = 0;
    $alone = true;
    function check($ok, $label)
    {
        global $failures, $checks;
        $checks++;
        if (!$ok) {
            $failures++;
            echo "FAIL: $label\n";
        }
    }
    function same($actual, $expected, $label)
    {
        check($actual === $expected, $label . ' (got ' . json_encode($actual) . ', want ' . json_encode($expected) . ')');
    }
}
require_once __DIR__ . '/../lib/lighthunt.php';

(function () {
    $warnings = 0;
    set_error_handler(function ($no, $msg, $file) use (&$warnings) {
        if ((error_reporting() & $no) && (substr($file, -9) === 'fppws.php' || substr($file, -9) === 'audio.php')) {
            $warnings++;
            echo "warning: $msg in $file\n";
        }
        return false;
    });

    /** Builds an unmasked server-to-client RFC-6455 frame. */
    $serverFrame = function ($opcode, $payload = '', $fin = true, $forceLen = null) {
        $b0 = ($fin ? 0x80 : 0x00) | ($opcode & 0x0F);
        $len = $forceLen !== null ? $forceLen : strlen($payload);
        if (is_array($len)) { // [hi, lo] 64-bit extended length
            return chr($b0) . chr(127) . pack('NN', $len[0], $len[1]) . $payload;
        }
        if ($len <= 125) {
            return chr($b0) . chr($len) . $payload;
        }
        if ($len <= 65535) {
            return chr($b0) . chr(126) . pack('n', $len) . $payload;
        }
        return chr($b0) . chr(127) . pack('NN', 0, $len) . $payload;
    };

    /** Decodes a client-masked RFC-6455 frame from a server-side buffer. */
    $decodeClientFrame = function (&$buf) {
        if (strlen($buf) < 6) return null;
        $b0 = ord($buf[0]);
        $b1 = ord($buf[1]);
        $masked = ($b1 & 0x80) !== 0;
        $len7 = $b1 & 0x7F;
        $off = 2;
        if ($len7 === 126) {
            if (strlen($buf) < 8) return null;
            $len = unpack('n', substr($buf, 2, 2))[1];
            $off = 4;
        } elseif ($len7 === 127) {
            if (strlen($buf) < 14) return null;
            $u = unpack('Nhi/Nlo', substr($buf, 2, 8));
            $len = $u['lo'];
            $off = 10;
        } else {
            $len = $len7;
        }
        if (!$masked || strlen($buf) < $off + 4 + $len) return null;
        $mask = substr($buf, $off, 4);
        $data = $len > 0 ? (substr($buf, $off + 4, $len) ^ str_repeat($mask, intdiv($len + 3, 4))) : '';
        $buf = substr($buf, $off + 4 + $len);
        return array('fin' => ($b0 & 0x80) !== 0, 'op' => $b0 & 0x0F, 'masked' => $masked, 'payload' => $data);
    };

    /** Opens a local non-blocking TCP mock server on an ephemeral loopback port. */
    $openServer = function () {
        $srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        stream_set_blocking($srv, false);
        $addr = stream_socket_get_name($srv, false);
        $port = (int) substr(strrchr($addr, ':'), 1);
        return array($srv, $port);
    };

    /** Completes an RFC-6455 handshake between client $ws and mock server $srv, returning [$conn, $reqHeaders]. */
    $handshake = function ($srv, &$ws, $now, $responseFn = null) {
        $conn = null;
        $req = '';
        $responded = false;
        $end = microtime(true) + 1.0;
        while (microtime(true) < $end) {
            LightHunt\lh_fppws_step($ws, $now);
            if ($conn === null) {
                $c = @stream_socket_accept($srv, 0);
                if (is_resource($c)) {
                    stream_set_blocking($c, false);
                    $conn = $c;
                }
            }
            if ($conn !== null && !$responded) {
                $req .= (string) @fread($conn, 4096);
                if (strpos($req, "\r\n\r\n") !== false) {
                    preg_match('/^Sec-WebSocket-Key:\s*([^\r\n]+)/mi', $req, $km);
                    $key = trim((string) ($km[1] ?? ''));
                    $accept = base64_encode(sha1($key . LightHunt\LH_FPPWS_GUID, true));
                    $resp = $responseFn !== null ? $responseFn($req, $accept)
                        : ("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n");
                    if ($resp !== null) {
                        @fwrite($conn, $resp);
                    }
                    $responded = true;
                }
            }
            if ($ws['state'] === 'open' || $ws['state'] === 'closed') {
                break;
            }
            usleep(1000);
        }
        return array($conn, $req);
    };

    /** Reads bytes from $conn into $buf until $decodeClientFrame succeeds or timeout. */
    $readClientFrame = function ($conn, &$ws, $now, &$buf) use ($decodeClientFrame) {
        $end = microtime(true) + 0.5;
        while (microtime(true) < $end) {
            LightHunt\lh_fppws_step($ws, $now);
            $buf .= (string) @fread($conn, 4096);
            $f = $decodeClientFrame($buf);
            if ($f !== null) return $f;
            usleep(1000);
        }
        return null;
    };

    /* ---------- 1. Semver pre-check: 0 probes on FPP 8 through 10.2 ---------- */

    foreach (array('7.5', '8.0', '8.5', '9.0', '9.5.1', '10.0', '10.1', '10.2', '10.2.9', 'v10.2-1', '', null, 'dev', '10') as $v) {
        same(LightHunt\lh_fppws_version_supported($v), false, 'semver rejects ' . json_encode($v));
    }
    foreach (array('10.3', '10.3.0', '10.3.1', 'v10.3-beta1', '10.4', '10.10', '11.0', '12.5.2') as $v) {
        same(LightHunt\lh_fppws_version_supported($v), true, 'semver accepts ' . json_encode($v));
    }

    list($srv, $port) = $openServer();
    $wsOld = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.2'));
    same(LightHunt\lh_fppws_connect($wsOld, 1000.0), false, 'FPP 10.2 connect refused by semver pre-check');
    same($wsOld['probes'], 0, 'FPP 10.2 receives ZERO /fppdws probe attempts');
    $wsOld8 = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port"));
    same(LightHunt\lh_fppws_connect($wsOld8, 1000.0, '8.5'), false, 'FPP 8.5 connect refused via version arg');
    same($wsOld8['probes'], 0, 'FPP 8.5 receives ZERO /fppdws probe attempts');
    same(@stream_socket_accept($srv, 0), false, 'mock server received zero TCP connections from FPP <= 10.2');

    /* ---------- 2. Endpoint derivation from lh_fpp_url() ---------- */

    $ep = LightHunt\lh_fppws_endpoint('http://127.0.0.1:8080');
    same($ep, array('target' => 'tcp://127.0.0.1:8080', 'host' => '127.0.0.1:8080', 'path' => '/fppdws?quiet=1'), 'endpoint derives tcp + /fppdws?quiet=1');
    $epTls = LightHunt\lh_fppws_endpoint('https://fpp.local');
    same($epTls, array('target' => 'tls://fpp.local:443', 'host' => 'fpp.local', 'path' => '/fppdws?quiet=1'), 'endpoint derives tls + default port 443');

    /* ---------- 3. RFC-6455 handshake, unfragmented, fragmented, byte-by-byte partial reads, interleaved Ping -> Pong ---------- */

    $ws = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.3', 'pingIntervalMs' => 1000.0));
    same(LightHunt\lh_fppws_connect($ws, 10000.0), true, 'FPP 10.3 initiates non-blocking connect');
    same($ws['probes'], 1, 'FPP 10.3 counted 1 probe');
    list($conn, $req) = $handshake($srv, $ws, 10000.0);
    same($ws['state'], 'open', 'RFC-6455 handshake transitions to open');
    check(strpos($req, "GET /fppdws?quiet=1 HTTP/1.1\r\n") === 0, 'handshake requests GET /fppdws?quiet=1');
    check(stripos($req, "Upgrade: websocket\r\n") !== false && stripos($req, "Sec-WebSocket-Version: 13\r\n") !== false, 'handshake sends Upgrade + Version 13');
    check(is_resource(LightHunt\lh_fppws_stream($ws)), 'lh_fppws_stream returns live stream resource');

    // Unfragmented text frame.
    $payload1 = json_encode(array('status_name' => 'playing', 'current_song' => 'Wizards.mp3', 'milliseconds_elapsed' => 1230));
    fwrite($conn, $serverFrame(0x1, $payload1, true));
    $got = array();
    for ($i = 0; $i < 20 && !$got; $i++) { $got = LightHunt\lh_fppws_step($ws, 10050.0); if (!$got) usleep(1000); }
    same($got, array($payload1), 'receives unfragmented text frame');

    // Multi-part fragmented text frame WITH interleaved server Ping -> verified masked Pong!
    $partA = '{"status_name":';
    $partB = '"playing","current_song":';
    $partC = '"Carol.mp3"}';
    fwrite($conn, $serverFrame(0x1, $partA, false));
    fwrite($conn, $serverFrame(0x9, 'ping-42', true)); // interleaved Ping mid-fragment!
    fwrite($conn, $serverFrame(0x0, $partB, false));
    fwrite($conn, $serverFrame(0x0, $partC, true));
    $got = array();
    for ($i = 0; $i < 20 && !$got; $i++) { $got = LightHunt\lh_fppws_step($ws, 10100.0); if (!$got) usleep(1000); }
    same($got, array($partA . $partB . $partC), 'reassembles 3-part fragmented text frame across interleaved Ping');
    $srvBuf = '';
    $pongFrame = $readClientFrame($conn, $ws, 10100.0, $srvBuf);
    same(array($pongFrame['op'] ?? null, $pongFrame['masked'] ?? null, $pongFrame['payload'] ?? null), array(0xA, true, 'ping-42'), 'interleaved server Ping answered with client-masked Pong echoing exact payload');

    // Byte-by-byte partial TCP reads.
    $partialPayload = '{"status_name":"playing","current_song":"ByteByByte.mp3","milliseconds_elapsed":500}';
    $rawFrame = $serverFrame(0x1, $partialPayload, true);
    $gotPartial = array();
    for ($i = 0; $i < strlen($rawFrame); $i++) {
        fwrite($conn, $rawFrame[$i]);
        usleep(300);
        $msgs = LightHunt\lh_fppws_step($ws, 10200.0);
        if ($i < strlen($rawFrame) - 1) {
            if ($msgs) { $gotPartial = $msgs; break; }
        } else {
            for ($k = 0; $k < 20 && !$msgs; $k++) { $msgs = LightHunt\lh_fppws_step($ws, 10200.0); if (!$msgs) usleep(500); }
            $gotPartial = $msgs;
        }
    }
    same($gotPartial, array($partialPayload), 'handles byte-by-byte partial TCP reads cleanly');

    /* ---------- 4. Ping/Pong freshness: tolerates 1 & 2 missed Pongs, ignores app msgs, closes on 3 missed Pongs ---------- */

    // At t=11000 (1.0 s after open at 10000): sends Ping #1.
    LightHunt\lh_fppws_step($ws, 11000.0);
    $ping1 = $readClientFrame($conn, $ws, 11000.0, $srvBuf);
    same(array($ping1['op'] ?? null, $ping1['masked'] ?? null), array(0x9, true), 'sends client-masked Ping #1 at +1.0 s');
    same(array($ws['state'], $ws['missedPongs']), array('open', 0), 'Ping #1 in flight, missedPongs=0');

    // App message arrives WITHOUT Pong -> must NOT reset awaitingPong / missedPongs!
    fwrite($conn, $serverFrame(0x1, '{"status_name":"playing"}', true));
    $appMsgs = array();
    for ($i = 0; $i < 20 && !$appMsgs; $i++) { $appMsgs = LightHunt\lh_fppws_step($ws, 11500.0); if (!$appMsgs) usleep(1000); }
    same(count($appMsgs), 1, 'app message delivered while awaiting Pong');
    same($ws['awaitingPong'], true, 'app message does NOT reset awaitingPong');

    // At t=12000: Ping #1 unanswered -> missedPongs=1 (tolerated!), sends Ping #2.
    LightHunt\lh_fppws_step($ws, 12000.0);
    $ping2 = $readClientFrame($conn, $ws, 12000.0, $srvBuf);
    same(array($ping2['op'] ?? null, $ws['state'], $ws['missedPongs']), array(0x9, 'open', 1), '1 missed Pong tolerated (stays open, sends Ping #2)');

    // At t=13000: Ping #2 unanswered -> missedPongs=2 (tolerated!), sends Ping #3.
    LightHunt\lh_fppws_step($ws, 13000.0);
    $ping3 = $readClientFrame($conn, $ws, 13000.0, $srvBuf);
    same(array($ping3['op'] ?? null, $ws['state'], $ws['missedPongs']), array(0x9, 'open', 2), '2 missed Pongs tolerated (stays open, sends Ping #3)');

    // Server replies with Pong before 3rd miss -> resets missedPongs to 0 and keeps connection alive!
    fwrite($conn, $serverFrame(0xA, 'lh', true));
    for ($i = 0; $i < 20 && $ws['awaitingPong']; $i++) { LightHunt\lh_fppws_step($ws, 13400.0); usleep(1000); }
    same(array($ws['state'], $ws['missedPongs'], $ws['awaitingPong']), array('open', 0, false), 'Pong after 2 missed Pongs resets freshness cleanly');

    // Now simulate 3 consecutive missed Pongs (no Pong replies at all):
    LightHunt\lh_fppws_step($ws, 14000.0); // Ping #1
    LightHunt\lh_fppws_step($ws, 15000.0); // miss 1 + Ping #2
    same(array($ws['state'], $ws['missedPongs']), array('open', 1), 'fresh cycle: 1st missed Pong tolerated');
    LightHunt\lh_fppws_step($ws, 16000.0); // miss 2 + Ping #3
    same(array($ws['state'], $ws['missedPongs']), array('open', 2), 'fresh cycle: 2nd missed Pong tolerated');
    LightHunt\lh_fppws_step($ws, 17000.0); // miss 3 -> STALE teardown!
    same(array($ws['state'], $ws['lastError']), array('closed', 'pong_timeout'), '3 consecutive missed Pongs trigger stale teardown');
    check($ws['nextConnectAt'] >= 18000.0 && $ws['nextConnectAt'] <= 47000.0, 'stale teardown schedules exponential backoff in [1..30 s]');
    fclose($conn);

    /* ---------- 5. Server Close -> client echoes masked Close + closes cleanly ---------- */

    $wsClose = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.4'));
    LightHunt\lh_fppws_connect($wsClose, 20000.0);
    list($connClose) = $handshake($srv, $wsClose, 20000.0);
    same($wsClose['state'], 'open', 'close test: handshake open');
    fwrite($connClose, $serverFrame(0x8, pack('n', 1001) . 'bye', true));
    for ($i = 0; $i < 20 && $wsClose['state'] === 'open'; $i++) { LightHunt\lh_fppws_step($wsClose, 20050.0); usleep(1000); }
    same(array($wsClose['state'], $wsClose['lastError']), array('closed', 'peer_close'), 'peer Close transitions cleanly to closed');
    $closeBuf = '';
    for ($i = 0; $i < 20; $i++) { $closeBuf .= (string) @fread($connClose, 1024); if (strlen($closeBuf) >= 6) break; usleep(1000); }
    $echoClose = $decodeClientFrame($closeBuf);
    same(array($echoClose['op'] ?? null, $echoClose['masked'] ?? null, $echoClose['payload'] ?? null), array(0x8, true, pack('n', 1001)), 'client echoes masked Close frame');
    fclose($connClose);

    /* ---------- 6. >128 KiB rejection (single, int32-unsafe hi32, and fragmented aggregate) ---------- */

    foreach (array(
        array('single >128 KiB', $serverFrame(0x1, '', true, 131073)),
        array('64-bit upper-32 non-zero (32-bit Pi int32 safety)', $serverFrame(0x1, '', true, array(1, 16))),
    ) as list($label, $badFrame)) {
        $wsBig = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '11.0'));
        LightHunt\lh_fppws_connect($wsBig, 30000.0);
        list($cBig) = $handshake($srv, $wsBig, 30000.0);
        fwrite($cBig, $badFrame);
        for ($i = 0; $i < 20 && $wsBig['state'] === 'open'; $i++) { LightHunt\lh_fppws_step($wsBig, 30050.0); usleep(1000); }
        same(array($wsBig['state'], $wsBig['lastError']), array('closed', 'payload_too_large'), "rejects $label");
        fclose($cBig);
    }

    // Fragmented aggregate > 128 KiB (70 KiB + 70 KiB).
    $wsFragBig = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.3'));
    LightHunt\lh_fppws_connect($wsFragBig, 31000.0);
    list($cFragBig) = $handshake($srv, $wsFragBig, 31000.0);
    fwrite($cFragBig, $serverFrame(0x1, str_repeat('a', 70000), false));
    for ($i = 0; $i < 30 && $wsFragBig['frag'] === null; $i++) { LightHunt\lh_fppws_step($wsFragBig, 31050.0); usleep(1000); }
    same($wsFragBig['frag'] !== null, true, 'first 70 KiB fragment buffered');
    fwrite($cFragBig, $serverFrame(0x0, str_repeat('b', 70000), true));
    for ($i = 0; $i < 30 && $wsFragBig['state'] === 'open'; $i++) { LightHunt\lh_fppws_step($wsFragBig, 31100.0); usleep(1000); }
    same(array($wsFragBig['state'], $wsFragBig['lastError']), array('closed', 'payload_too_large'), 'rejects fragmented aggregate > 128 KiB');
    fclose($cFragBig);

    /* ---------- 7. 5 s stale-fragment lifetime cap ---------- */

    $wsStale = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.3', 'pingIntervalMs' => 60000.0));
    LightHunt\lh_fppws_connect($wsStale, 40000.0);
    list($cStale) = $handshake($srv, $wsStale, 40000.0);
    fwrite($cStale, $serverFrame(0x1, '{"status_name":', false));
    for ($i = 0; $i < 20 && $wsStale['frag'] === null; $i++) { LightHunt\lh_fppws_step($wsStale, 40100.0); usleep(1000); }
    LightHunt\lh_fppws_step($wsStale, 44900.0);
    same($wsStale['state'], 'open', 'fragment within 5 s TTL stays open');
    LightHunt\lh_fppws_step($wsStale, 45200.0);
    same(array($wsStale['state'], $wsStale['lastError']), array('closed', 'fragment_timeout'), 'unfinished fragment > 5 s rejected with fragment_timeout');
    fclose($cStale);

    /* ---------- 8. Handshake rejections: HTTP 404 -> 3,600 s backoff, bad Sec-WebSocket-Accept, 250 ms timeout ---------- */

    foreach (array(404, 405, 400, 501) as $code) {
        $ws404 = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.3'));
        LightHunt\lh_fppws_connect($ws404, 50000.0);
        list($c404) = $handshake($srv, $ws404, 50000.0, function () use ($code) {
            return "HTTP/1.1 $code Not Found\r\nContent-Length: 0\r\n\r\n";
        });
        same(array($ws404['state'], $ws404['unsupported'], $ws404['lastError'], $ws404['nextConnectAt']),
            array('closed', true, "http_$code", 50000.0 + 3600000.0), "HTTP $code triggers 3,600 s unsupported backoff");
        same(LightHunt\lh_fppws_connect($ws404, 50000.0 + 3599000.0), false, "HTTP $code suppresses probes before 3,600 s");
        fclose($c404);
    }

    $wsBadAccept = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.3'));
    LightHunt\lh_fppws_connect($wsBadAccept, 60000.0);
    list($cBad) = $handshake($srv, $wsBadAccept, 60000.0, function () {
        return "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: WRONG=\r\n\r\n";
    });
    same(array($wsBadAccept['state'], $wsBadAccept['lastError'], $wsBadAccept['unsupported']), array('closed', 'bad_handshake', false), 'rejects wrong Sec-WebSocket-Accept');
    fclose($cBad);

    $wsHTimeout = LightHunt\lh_fppws_new(array('url' => "http://127.0.0.1:$port", 'version' => '10.3'));
    LightHunt\lh_fppws_connect($wsHTimeout, 70000.0);
    LightHunt\lh_fppws_step($wsHTimeout, 70100.0);
    check(in_array($wsHTimeout['state'], array('connecting', 'handshaking'), true), 'handshake still waiting at 100 ms');
    LightHunt\lh_fppws_step($wsHTimeout, 70260.0);
    same(array($wsHTimeout['state'], $wsHTimeout['lastError']), array('closed', 'handshake_timeout'), 'handshake times out at 250 ms deadline');
    while ($c = @stream_socket_accept($srv, 0)) { fclose($c); }

    fclose($srv);

    /* ---------- 9. lh_fppws_parse_message & lh_audio_ws_merge ---------- */

    $rawStatus = array('status_name' => 'playing', 'current_song' => 'A.mp3', 'milliseconds_elapsed' => 2500);
    same(LightHunt\lh_fppws_parse_message(json_encode($rawStatus)), $rawStatus, 'parse_message accepts top-level status JSON');
    same(LightHunt\lh_fppws_parse_message(json_encode(array('type' => 'status', 'data' => $rawStatus))), $rawStatus, 'parse_message unwraps $msg["data"]');
    same(LightHunt\lh_fppws_parse_message(json_encode(array('status' => $rawStatus))), $rawStatus, 'parse_message unwraps $msg["status"]');
    same(LightHunt\lh_fppws_parse_message(json_encode(array('data' => array('status' => $rawStatus)))), $rawStatus, 'parse_message unwraps nested data.status');
    same(LightHunt\lh_fppws_parse_message('{"current_song":"A.mp3"}'), null, 'parse_message requires status_name');
    same(LightHunt\lh_fppws_parse_message('{"status_name":"  "}'), null, 'parse_message rejects blank status_name');
    same(LightHunt\lh_fppws_parse_message('{bad json'), null, 'parse_message rejects invalid JSON');

    $base = array('version' => '10.3', 'uuid' => 'pi-99', 'mode_name' => 'player');
    $httpFast = array('status_name' => 'playing', 'current_song' => 'A.mp3', 'milliseconds_elapsed' => 2520) + $base;
    same(LightHunt\lh_audio_ws_merge($httpFast, $rawStatus, 5000.0, 5001.0, 5005.0, $base),
        array(5001.0, 5005.0, $httpFast), 'ws_merge keeps fast confirming HTTP bounds [a, b] when consistent');

    $httpLagSong = array('status_name' => 'playing', 'current_song' => 'Old.mp3', 'milliseconds_elapsed' => 99000) + $base;
    $resLagSong = LightHunt\lh_audio_ws_merge($httpLagSong, $rawStatus, 5000.0, 5001.0, 5005.0, $base);
    same(array($resLagSong[0], $resLagSong[1], $resLagSong[2]['current_song'], $resLagSong[2]['version']),
        array(4998.0, 5000.0, 'A.mp3', '10.3'), 'ws_merge falls back to WS [wsAt - 2, wsAt] when HTTP song lags');

    $resSlowHttp = LightHunt\lh_audio_ws_merge($httpFast, $rawStatus, 5000.0, 5001.0, 5150.0, $base);
    same(array($resSlowHttp[0], $resSlowHttp[1], $resSlowHttp[2]['milliseconds_elapsed']),
        array(4998.0, 5000.0, 2500), 'ws_merge falls back to WS [wsAt - 2, wsAt] when HTTP round-trip lags > 80 ms');

    $resOffline = LightHunt\lh_audio_ws_merge(null, $rawStatus, 5000.0, 5001.0, 5500.0, $base);
    same(array($resOffline[0], $resOffline[1], $resOffline[2]['current_song'], $resOffline[2]['uuid']),
        array(4998.0, 5000.0, 'A.mp3', 'pi-99'), 'ws_merge falls back to WS + cached base when HTTP returns null');

    $wsStop = array('status_name' => 'idle', 'current_song' => '', 'milliseconds_elapsed' => 0);
    $resStop = LightHunt\lh_audio_ws_merge($httpFast, $wsStop, 6000.0, 6001.0, 6005.0, $base);
    same(array($resStop[0], $resStop[1], $resStop[2]['status_name']),
        array(5998.0, 6000.0, 'idle'), 'ws_merge applies WS idle immediately when HTTP lags behind stop');

    /* ---------- 10. audio-run.php WS + MultiSync multiplexing wiring ---------- */

    $audioRun = (string) file_get_contents(__DIR__ . '/../audio-run.php');
    check(strpos($audioRun, 'LIGHTHUNT_NO_FPPWS') !== false, 'audio-run.php supports LIGHTHUNT_NO_FPPWS=1 kill-switch');
    check(strpos($audioRun, 'lh_fppws_version_supported(') !== false, 'audio-run.php gates WS on lh_fppws_version_supported()');
    check(strpos($audioRun, 'lh_audio_ws_merge(') !== false, 'audio-run.php merges WS wake events via lh_audio_ws_merge()');
    check(strpos($audioRun, 'lh_multisync_stream(') !== false && strpos($audioRun, 'stream_select(') !== false, 'audio-run.php multiplexes WS and MultiSync in one stream_select()');
    check(strpos($audioRun, 'lh_prepare_next_write(') !== false, 'audio-run.php writes MultiSync PREPARE/OPEN hints to tmpfs');

    same($warnings, 0, 'fppws tests raised zero warnings');
    restore_error_handler();
})();

if (!empty($alone)) {
    echo $failures === 0 ? "OK: $checks fppws checks passed\n" : "$failures of $checks fppws checks failed\n";
    exit($failures === 0 ? 0 : 1);
}

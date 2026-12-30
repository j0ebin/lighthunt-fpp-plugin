<?php
namespace LightHunt;

/**
 * Pure-PHP non-blocking RFC-6455 WebSocket client for Falcon Player 10.3+ (/fppdws?quiet=1).
 * Uses only core PHP streams (PHP 7.4+ / 8.x, 32-bit Pi int32-safe).
 */
const LH_FPPWS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
const LH_FPPWS_MAX_PAYLOAD = 131072;
const LH_FPPWS_FRAG_TTL_MS = 5000.0;
const LH_FPPWS_CONNECT_MS = 250.0;
const LH_FPPWS_STEP_MS = 50.0;
const LH_FPPWS_PING_MS = 1000.0;
const LH_FPPWS_MISSED_MAX = 3;
const LH_FPPWS_BACKOFF_MIN_MS = 1000.0;
const LH_FPPWS_BACKOFF_MAX_MS = 30000.0;
const LH_FPPWS_UNSUPPORTED_MS = 3600000.0;

/** Semver pre-check: true only for FPP >= 10.3 (0 /fppdws probes on FPP 8 through 10.2). */
function lh_fppws_version_supported($versionStr)
{
    if (!is_string($versionStr) || !preg_match('/^\s*v?(\d+)\.(\d+)(?:\b|[^0-9]|$)/i', $versionStr, $m)) return false;
    $major = (int) $m[1];
    $minor = (int) $m[2];
    return $major > 10 || ($major === 10 && $minor >= 3);
}

/** Derives TCP/TLS target, Host header, and /fppdws?quiet=1 path from an FPP base URL (defaults to lh_fpp_url()). */
function lh_fppws_endpoint($fppUrl = null)
{
    $base = is_string($fppUrl) && $fppUrl !== '' ? $fppUrl
        : (function_exists(__NAMESPACE__ . '\\lh_fpp_url') ? lh_fpp_url() : 'http://127.0.0.1');
    $p = @parse_url($base);
    $scheme = strtolower((string) ($p['scheme'] ?? 'http'));
    $tls = $scheme === 'https' || $scheme === 'wss';
    $host = (string) ($p['host'] ?? '127.0.0.1');
    $defPort = $tls ? 443 : 80;
    $port = isset($p['port']) ? (int) $p['port'] : $defPort;
    $basePath = isset($p['path']) ? rtrim((string) $p['path'], '/') : '';
    $path = strpos($basePath, '/fppdws') !== false
        ? $basePath . (isset($p['query']) ? '?' . $p['query'] : '')
        : $basePath . '/fppdws?quiet=1';
    return array('target' => ($tls ? 'tls://' : 'tcp://') . $host . ':' . $port, 'host' => $port === $defPort ? $host : "$host:$port", 'path' => $path);
}

/** Allocates a fresh WebSocket client state array. */
function lh_fppws_new($opts = array())
{
    return array(
        'url' => isset($opts['url']) ? (string) $opts['url'] : null,
        'version' => array_key_exists('version', $opts) ? $opts['version'] : null,
        'sock' => null, 'state' => 'closed', 'accept' => '', 'handshakeAt' => 0.0,
        'rx' => '', 'tx' => '', 'frag' => null,
        'nextConnectAt' => 0.0, 'fails' => 0, 'unsupported' => false,
        'pingIntervalMs' => max(10.0, (float) ($opts['pingIntervalMs'] ?? LH_FPPWS_PING_MS)),
        'fragTtlMs' => max(10.0, (float) ($opts['fragTtlMs'] ?? LH_FPPWS_FRAG_TTL_MS)),
        'connectMs' => max(10.0, (float) ($opts['connectMs'] ?? LH_FPPWS_CONNECT_MS)),
        'stepMs' => max(5.0, (float) ($opts['stepMs'] ?? LH_FPPWS_STEP_MS)),
        'lastPingAt' => 0.0, 'lastPongAt' => 0.0, 'missedPongs' => 0, 'awaitingPong' => false,
        'lastError' => null, 'probes' => 0,
    );
}

/** Encodes a client-masked RFC-6455 frame. */
function lh_fppws_encode_frame($opcode, $payload = '')
{
    $payload = (string) $payload;
    $len = strlen($payload);
    $hdr = chr(0x80 | ($opcode & 0x0F)) . ($len <= 125 ? chr(0x80 | $len)
        : ($len <= 65535 ? chr(0x80 | 126) . pack('n', $len) : chr(0x80 | 127) . pack('NN', 0, $len)));
    $mask = random_bytes(4);
    return $hdr . $mask . ($len === 0 ? '' : ($payload ^ str_repeat($mask, intdiv($len + 3, 4))));
}

/** Closes the underlying stream cleanly (optionally attempting a masked Close frame). */
function lh_fppws_close(&$ws, $sendClose = false)
{
    if (is_resource($ws['sock'])) {
        if ($sendClose && $ws['state'] === 'open') @fwrite($ws['sock'], lh_fppws_encode_frame(0x8, pack('n', 1000)));
        @fclose($ws['sock']);
    }
    $ws['sock'] = null;
    $ws['state'] = 'closed';
    $ws['rx'] = $ws['tx'] = $ws['accept'] = '';
    $ws['frag'] = null;
    $ws['awaitingPong'] = false;
    $ws['missedPongs'] = 0;
}

/** Closes on failure and schedules exponential jittered (1..30 s) or 3,600 s unsupported backoff. */
function lh_fppws_fail(&$ws, $now, $reason, $unsupported = false)
{
    lh_fppws_close($ws, false);
    $ws['lastError'] = $reason;
    if ($unsupported) {
        $ws['unsupported'] = true;
        $ws['nextConnectAt'] = $now + LH_FPPWS_UNSUPPORTED_MS;
        return;
    }
    $ws['fails']++;
    $base = min(LH_FPPWS_BACKOFF_MAX_MS, LH_FPPWS_BACKOFF_MIN_MS * (2 ** min($ws['fails'] - 1, 5)));
    $jitter = 0.8 + (mt_rand(0, 400) / 1000.0);
    $ws['nextConnectAt'] = $now + min(LH_FPPWS_BACKOFF_MAX_MS, max(LH_FPPWS_BACKOFF_MIN_MS, $base * $jitter));
}

/** Starts a non-blocking TCP connection and queues the RFC-6455 upgrade request. */
function lh_fppws_connect(&$ws, $now = null, $versionStr = null)
{
    $now = $now !== null ? (float) $now : (hrtime(true) / 1e6);
    if ($ws['state'] !== 'closed') return true;
    $ver = $versionStr !== null ? $versionStr : $ws['version'];
    if (($ver !== null && !lh_fppws_version_supported($ver)) || $now < $ws['nextConnectAt']) return false;
    $ep = lh_fppws_endpoint($ws['url']);
    $ws['probes']++;
    $errno = 0;
    $errstr = '';
    $sock = @stream_socket_client($ep['target'], $errno, $errstr, $ws['connectMs'] / 1000.0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
    if (!is_resource($sock)) {
        lh_fppws_fail($ws, $now, 'connect_error');
        return false;
    }
    @stream_set_blocking($sock, false);
    $key = base64_encode(random_bytes(16));
    $ws['sock'] = $sock;
    $ws['state'] = 'connecting';
    $ws['handshakeAt'] = $now;
    $ws['accept'] = base64_encode(sha1($key . LH_FPPWS_GUID, true));
    $ws['rx'] = '';
    $ws['frag'] = $ws['lastError'] = null;
    $ws['tx'] = "GET {$ep['path']} HTTP/1.1\r\nHost: {$ep['host']}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n";
    return true;
}

/** Flushes pending outgoing bytes on the non-blocking stream; false on write error. */
function lh_fppws_flush(&$ws)
{
    while ($ws['tx'] !== '' && is_resource($ws['sock'])) {
        $n = @fwrite($ws['sock'], $ws['tx']);
        if ($n === false) return false;
        if ($n === 0) break;
        $ws['tx'] = substr($ws['tx'], $n);
    }
    return true;
}

/** Validates HTTP 101 Switching Protocols response headers in $ws['rx']. */
function lh_fppws_handshake(&$ws, $now)
{
    $end = strpos($ws['rx'], "\r\n\r\n");
    if ($end === false) {
        if (strlen($ws['rx']) > 8192) lh_fppws_fail($ws, $now, 'handshake_overflow');
        return false;
    }
    $lines = explode("\r\n", substr($ws['rx'], 0, $end));
    $ws['rx'] = substr($ws['rx'], $end + 4);
    if (!preg_match('#^HTTP/1\.[01]\s+(\d{3})\b#i', (string) array_shift($lines), $m)) {
        lh_fppws_fail($ws, $now, 'bad_http');
        return false;
    }
    $code = (int) $m[1];
    if (in_array($code, array(400, 404, 405, 501), true)) {
        lh_fppws_fail($ws, $now, 'http_' . $code, true);
        return false;
    }
    if ($code !== 101) {
        lh_fppws_fail($ws, $now, 'http_' . $code);
        return false;
    }
    $hdrs = array();
    foreach ($lines as $line) {
        $c = strpos($line, ':');
        if ($c !== false) {
            $k = strtolower(trim(substr($line, 0, $c)));
            $v = trim(substr($line, $c + 1));
            $hdrs[$k] = isset($hdrs[$k]) ? ($hdrs[$k] . ', ' . $v) : $v;
        }
    }
    if (strtolower((string) ($hdrs['upgrade'] ?? '')) !== 'websocket'
        || preg_match('/(?:^|,)\s*upgrade\s*(?:,|$)/i', (string) ($hdrs['connection'] ?? '')) !== 1
        || !isset($hdrs['sec-websocket-accept']) || !hash_equals($ws['accept'], $hdrs['sec-websocket-accept'])) {
        lh_fppws_fail($ws, $now, 'bad_handshake');
        return false;
    }
    $ws['state'] = 'open';
    $ws['fails'] = $ws['missedPongs'] = 0;
    $ws['unsupported'] = $ws['awaitingPong'] = false;
    $ws['lastPingAt'] = $ws['lastPongAt'] = $now;
    return true;
}

/** Drives one non-blocking step (bounded by 50 ms step deadline). Returns array of complete text payloads. */
function lh_fppws_step(&$ws, $now = null)
{
    $now = $now !== null ? (float) $now : (hrtime(true) / 1e6);
    $messages = array();
    if ($ws['state'] === 'closed' || !is_resource($ws['sock'])) return $messages;
    $stepDeadline = (hrtime(true) / 1e6) + $ws['stepMs'];
    if ($ws['state'] === 'connecting') {
        $r = null; $w = array($ws['sock']); $e = null;
        $ready = @stream_select($r, $w, $e, 0, 0);
        if ($ready === 0) {
            if ($now - $ws['handshakeAt'] >= $ws['connectMs']) lh_fppws_fail($ws, $now, 'handshake_timeout');
            return $messages;
        }
        if ($ready === false || @stream_socket_get_name($ws['sock'], true) === false) {
            lh_fppws_fail($ws, $now, 'connect_error');
            return $messages;
        }
        $ws['state'] = 'handshaking';
    }
    if (!lh_fppws_flush($ws)) { lh_fppws_fail($ws, $now, 'write_error'); return $messages; }
    while (is_resource($ws['sock']) && (hrtime(true) / 1e6) < $stepDeadline) {
        $chunk = @fread($ws['sock'], 16384);
        if ($chunk === false) { lh_fppws_fail($ws, $now, 'read_error'); return $messages; }
        if ($chunk === '') {
            if (@feof($ws['sock'])) { lh_fppws_fail($ws, $now, 'eof'); return $messages; }
            break;
        }
        $ws['rx'] .= $chunk;
        if ($ws['state'] === 'handshaking' && strpos($ws['rx'], "\r\n\r\n") !== false && !lh_fppws_handshake($ws, $now)) return $messages;
        if ($ws['state'] === 'open' && strlen($ws['rx']) > LH_FPPWS_MAX_PAYLOAD + 16384) break;
    }
    if ($ws['state'] === 'handshaking') {
        if ($now - $ws['handshakeAt'] >= $ws['connectMs']) lh_fppws_fail($ws, $now, 'handshake_timeout');
        return $messages;
    }
    while ($ws['state'] === 'open' && strlen($ws['rx']) >= 2 && (hrtime(true) / 1e6) < $stepDeadline) {
        $b0 = ord($ws['rx'][0]);
        $b1 = ord($ws['rx'][1]);
        $fin = ($b0 & 0x80) !== 0;
        $op = $b0 & 0x0F;
        if (($b0 & 0x70) !== 0 || ($b1 & 0x80) !== 0) { lh_fppws_fail($ws, $now, 'protocol_error'); return $messages; }
        $len7 = $b1 & 0x7F;
        $hdrLen = 2;
        if ($len7 === 126) {
            if (strlen($ws['rx']) < 4) break;
            $len = unpack('n', substr($ws['rx'], 2, 2))[1];
            $hdrLen = 4;
        } elseif ($len7 === 127) {
            if (strlen($ws['rx']) < 10) break;
            $u = unpack('Nhi/Nlo', substr($ws['rx'], 2, 8));
            if ($u['hi'] !== 0 || $u['lo'] < 0 || $u['lo'] > LH_FPPWS_MAX_PAYLOAD) { lh_fppws_fail($ws, $now, 'payload_too_large'); return $messages; }
            $len = $u['lo'];
            $hdrLen = 10;
        } else {
            $len = $len7;
        }
        if ($len > LH_FPPWS_MAX_PAYLOAD || ($op === 0x0 && $ws['frag'] !== null && strlen($ws['frag']['data']) + $len > LH_FPPWS_MAX_PAYLOAD)) {
            lh_fppws_fail($ws, $now, 'payload_too_large');
            return $messages;
        }
        if (strlen($ws['rx']) < $hdrLen + $len) break;
        $payload = $len > 0 ? substr($ws['rx'], $hdrLen, $len) : '';
        $ws['rx'] = substr($ws['rx'], $hdrLen + $len);
        if ($op >= 0x8) {
            if (!$fin || $len > 125) { lh_fppws_fail($ws, $now, 'bad_control'); return $messages; }
            if ($op === 0x9) {
                $ws['tx'] .= lh_fppws_encode_frame(0xA, $payload);
            } elseif ($op === 0xA) {
                $ws['missedPongs'] = 0;
                $ws['awaitingPong'] = false;
                $ws['lastPongAt'] = $now;
            } elseif ($op === 0x8) {
                $ws['tx'] .= lh_fppws_encode_frame(0x8, $len >= 2 ? substr($payload, 0, 2) : '');
                lh_fppws_flush($ws);
                lh_fppws_fail($ws, $now, 'peer_close');
                return $messages;
            } else { lh_fppws_fail($ws, $now, 'bad_opcode'); return $messages; }
        } elseif ($op === 0x1 || $op === 0x2) {
            if ($ws['frag'] !== null) { lh_fppws_fail($ws, $now, 'unexpected_frame'); return $messages; }
            if ($fin) { if ($op === 0x1) $messages[] = $payload; }
            else { $ws['frag'] = array('op' => $op, 'data' => $payload, 'at' => $now); }
        } elseif ($op === 0x0) {
            if ($ws['frag'] === null) { lh_fppws_fail($ws, $now, 'unexpected_continuation'); return $messages; }
            if ($now - $ws['frag']['at'] > $ws['fragTtlMs']) { lh_fppws_fail($ws, $now, 'fragment_timeout'); return $messages; }
            $ws['frag']['data'] .= $payload;
            if ($fin) {
                if ($ws['frag']['op'] === 0x1) $messages[] = $ws['frag']['data'];
                $ws['frag'] = null;
            }
        } else { lh_fppws_fail($ws, $now, 'bad_opcode'); return $messages; }
    }
    if ($ws['state'] === 'open' && $ws['frag'] !== null && ($now - $ws['frag']['at']) > $ws['fragTtlMs']) {
        lh_fppws_fail($ws, $now, 'fragment_timeout');
        return $messages;
    }
    if ($ws['state'] === 'open' && ($now - $ws['lastPingAt']) >= $ws['pingIntervalMs']) {
        if ($ws['awaitingPong'] && ++$ws['missedPongs'] >= LH_FPPWS_MISSED_MAX) {
            lh_fppws_fail($ws, $now, 'pong_timeout');
            return $messages;
        }
        $ws['tx'] .= lh_fppws_encode_frame(0x9, 'lh');
        $ws['awaitingPong'] = true;
        $ws['lastPingAt'] = $now;
    }
    if ($ws['state'] === 'open' && !lh_fppws_flush($ws)) lh_fppws_fail($ws, $now, 'write_error');
    return $messages;
}

/** Parses an FPP /fppdws?quiet=1 status JSON message, unwrapping data/status envelopes defensively. */
function lh_fppws_parse_message($json)
{
    $msg = is_string($json) ? json_decode($json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE) : (is_array($json) ? $json : null);
    if (!is_array($msg)) return null;
    $st = $msg;
    if (!isset($st['status_name']) && isset($st['data']) && is_array($st['data'])) $st = $st['data'];
    if (!isset($st['status_name']) && isset($st['status']) && is_array($st['status'])) $st = $st['status'];
    return isset($st['status_name']) && is_string($st['status_name']) && trim($st['status_name']) !== '' ? $st : null;
}

/** Stream resource for stream_select(), or null when closed. */
function lh_fppws_stream($ws) { return isset($ws['sock']) && is_resource($ws['sock']) ? $ws['sock'] : null; }

/** True when the socket has pending outgoing bytes to flush in stream_select(). */
function lh_fppws_needs_write($ws) { return lh_fppws_stream($ws) !== null && $ws['tx'] !== ''; }

/** Next monotonic ms timestamp when a timer (ping, handshake deadline, fragment TTL, or reconnect) is due. */
function lh_fppws_next_due_ms($ws, $now)
{
    if ($ws['state'] === 'closed') return $ws['nextConnectAt'] > 0.0 ? $ws['nextConnectAt'] : $now;
    if ($ws['state'] === 'connecting' || $ws['state'] === 'handshaking') return $ws['handshakeAt'] + $ws['connectMs'];
    $due = $ws['lastPingAt'] + $ws['pingIntervalMs'];
    return $ws['frag'] !== null ? min($due, $ws['frag']['at'] + $ws['fragTtlMs']) : $due;
}

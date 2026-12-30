<?php
namespace LightHunt;

/**
 * Pure-PHP Falcon Player (FPP) Native MultiSync UDP listener (port 32320).
 *
 * Parses FPPD MultiSync media packets (SYNC_FILE_MEDIA) and provides non-blocking
 * socket helpers so audio-run.php can wake in < 5 ms when fppd starts, stops, or
 * seeks a song instead of waiting up to 250 ms for the next HTTP status poll.
 *
 * Compatible with PHP 7.4+ and PHP 8.x across FPP 7/8/9/10.
 */
const LH_MULTISYNC_PORT = 32320;
const LH_MULTISYNC_MAGIC = 'FPPD';
const LH_MULTISYNC_PKT_SYNC = 1;
const LH_MULTISYNC_ACTION_START = 0;
const LH_MULTISYNC_ACTION_STOP = 1;
const LH_MULTISYNC_ACTION_SYNC = 2;
const LH_MULTISYNC_ACTION_OPEN = 3;
const LH_MULTISYNC_ACTION_PREPARE = 4;
const LH_MULTISYNC_TYPE_SEQ = 0;
const LH_MULTISYNC_TYPE_MEDIA = 1;
const LH_MULTISYNC_MCAST_GROUP = '239.70.80.80';

/**
 * Parses any raw FPP MultiSync UDP sync packet (both sequence and media, actions 0..4).
 *
 * Binary layout (little-endian):
 *   0..3   : ASCII magic "FPPD"
 *   4      : uint8  packetType (1 = CTRL_PKT_SYNC)
 *   5..6   : uint16 extraDataLen (payload bytes following the 7-byte header)
 *   7      : uint8  syncAction (0=start, 1=stop, 2=sync, 3=open, 4=prepare)
 *   8      : uint8  syncType   (0=sequence, 1=media)
 *   9..12  : uint32 frameNumber
 *   13..16 : float32 IEEE-754 secondsElapsed
 *   17..   : NUL-terminated UTF-8 filename
 *
 * Returns ['type' => 'sequence'|'media', 'action' => 'start'|'stop'|'sync'|'open'|'prepare',
 *          'file' => string, 'seconds' => float, 'frame' => int] or null on invalid packets.
 */
function lh_multisync_parse_any($bytes)
{
    if (!is_string($bytes)) {
        return null;
    }
    $len = strlen($bytes);
    if ($len < 17) {
        return null;
    }
    if (substr($bytes, 0, 4) !== LH_MULTISYNC_MAGIC) {
        return null;
    }
    if (ord($bytes[4]) !== LH_MULTISYNC_PKT_SYNC) {
        return null;
    }

    $hdr = unpack('vextra/Caction/Ctype/Vframe/gseconds', substr($bytes, 5, 12));
    if (!is_array($hdr)) {
        return null;
    }
    $extraLen = (int) $hdr['extra'];
    if ($extraLen < 10 || $len < 7 + $extraLen) {
        return null;
    }

    $typeCode = (int) $hdr['type'];
    if ($typeCode === LH_MULTISYNC_TYPE_MEDIA) {
        $type = 'media';
    } elseif ($typeCode === LH_MULTISYNC_TYPE_SEQ) {
        $type = 'sequence';
    } else {
        return null;
    }

    $actionMap = array(
        LH_MULTISYNC_ACTION_START => 'start',
        LH_MULTISYNC_ACTION_STOP => 'stop',
        LH_MULTISYNC_ACTION_SYNC => 'sync',
        LH_MULTISYNC_ACTION_OPEN => 'open',
        LH_MULTISYNC_ACTION_PREPARE => 'prepare',
    );
    $actionCode = (int) $hdr['action'];
    if (!isset($actionMap[$actionCode])) {
        return null;
    }
    $action = $actionMap[$actionCode];

    $seconds = (float) $hdr['seconds'];
    if (is_nan($seconds) || !is_finite($seconds) || $seconds < 0.0) {
        return null;
    }

    $nameBytes = substr($bytes, 17, $extraLen - 10);
    $nulPos = strpos($nameBytes, "\0");
    $file = $nulPos === false ? $nameBytes : substr($nameBytes, 0, $nulPos);
    if ($file === '' && $action !== 'stop') {
        return null;
    }

    return array(
        'type' => $type,
        'action' => $action,
        'file' => $file,
        'seconds' => $seconds,
        'frame' => (int) $hdr['frame'],
    );
}

/**
 * Backwards-compatible parser returning only SYNC_FILE_MEDIA events for actions 0..3
 * (start, stop, sync, open) without the 'type' key.
 */
function lh_multisync_parse($bytes)
{
    $pkt = lh_multisync_parse_any($bytes);
    if ($pkt === null || $pkt['type'] !== 'media' || $pkt['action'] === 'prepare') {
        return null;
    }
    unset($pkt['type']);
    return $pkt;
}

/** True when $sock is a live PHP 7.4 socket resource or PHP 8+ Socket object. */
function lh_multisync_is_socket($sock)
{
    if ($sock === null || $sock === false) {
        return false;
    }
    return is_resource($sock) || (class_exists('Socket', false) && $sock instanceof \Socket);
}

/**
 * Opens a non-blocking IPv4 UDP socket bound to FPP's MultiSync port (default 32320)
 * with SO_REUSEADDR and (when available) SO_REUSEPORT so fppd and this plugin coexist.
 * Returns the socket handle/object, or null cleanly without warnings if unavailable.
 */
function lh_multisync_open($port = LH_MULTISYNC_PORT, $bindAddr = '0.0.0.0')
{
    if (!function_exists('socket_create') || !function_exists('socket_bind')
        || !function_exists('socket_set_option') || !function_exists('socket_set_nonblock')
        || !function_exists('socket_recvfrom') || !function_exists('socket_select')) {
        return null;
    }
    if (!defined('AF_INET') || !defined('SOCK_DGRAM') || !defined('SOL_UDP') || !defined('SOL_SOCKET')) {
        return null;
    }
    $port = (int) $port;
    if ($port < 0 || $port > 65535) {
        return null;
    }
    $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if (!lh_multisync_is_socket($sock)) {
        return null;
    }
    if (defined('SO_REUSEADDR')) {
        @socket_set_option($sock, SOL_SOCKET, SO_REUSEADDR, 1);
    }
    if (defined('SO_REUSEPORT')) {
        @socket_set_option($sock, SOL_SOCKET, SO_REUSEPORT, 1);
    }
    if (!@socket_set_nonblock($sock) || !@socket_bind($sock, (string) $bindAddr, $port)) {
        @socket_close($sock);
        return null;
    }
    // Best-effort join of FPP's standard MultiSync multicast group when listening on all interfaces.
    if ($bindAddr === '0.0.0.0' && defined('IPPROTO_IP') && defined('MCAST_JOIN_GROUP')) {
        @socket_set_option($sock, IPPROTO_IP, MCAST_JOIN_GROUP, array(
            'group' => LH_MULTISYNC_MCAST_GROUP,
            'interface' => 0,
        ));
    }
    return $sock;
}

/** Exports a MultiSync UDP socket as a non-blocking stream resource for stream_select(), or null if unavailable. */
function lh_multisync_stream($sock)
{
    if (!lh_multisync_is_socket($sock) || !function_exists('socket_export_stream')) {
        return null;
    }
    $stream = @socket_export_stream($sock);
    if (!is_resource($stream)) {
        return null;
    }
    @stream_set_blocking($stream, false);
    return $stream;
}

/** Closes a MultiSync UDP socket cleanly if open. */
function lh_multisync_close($sock)
{
    if (lh_multisync_is_socket($sock) && function_exists('socket_close')) {
        @socket_close($sock);
    }
}

/**
 * Non-blocking drain of up to $maxPackets queued UDP datagrams, returning all valid
 * media and sequence events (actions 0..4) in arrival order.
 */
function lh_multisync_drain_any($sock, $maxPackets = 32)
{
    if (!lh_multisync_is_socket($sock)) {
        return array();
    }
    $limit = max(1, (int) $maxPackets);
    $events = array();
    for ($i = 0; $i < $limit; $i++) {
        $buf = '';
        $from = '';
        $fromPort = 0;
        $n = @socket_recvfrom($sock, $buf, 1024, 0, $from, $fromPort);
        if ($n === false || $n <= 0) {
            break;
        }
        $pkt = lh_multisync_parse_any($buf);
        if ($pkt !== null) {
            $events[] = $pkt;
        }
    }
    return $events;
}

/**
 * Non-blocking drain of up to $maxPackets queued UDP datagrams.
 * Keeps and returns the latest valid SYNC_FILE_MEDIA event, or null if none arrived.
 */
function lh_multisync_drain($sock, $maxPackets = 32)
{
    if (!lh_multisync_is_socket($sock)) {
        return null;
    }
    $limit = max(1, (int) $maxPackets);
    $latest = null;
    for ($i = 0; $i < $limit; $i++) {
        $buf = '';
        $from = '';
        $fromPort = 0;
        $n = @socket_recvfrom($sock, $buf, 1024, 0, $from, $fromPort);
        if ($n === false || $n <= 0) {
            break;
        }
        $pkt = lh_multisync_parse($buf);
        if ($pkt !== null) {
            $latest = $pkt;
        }
    }
    return $latest;
}

/**
 * Sleeps up to $timeoutMs using socket_select() with near-zero CPU, waking in < 5 ms
 * the instant a valid SYNC_FILE_MEDIA packet arrives. Non-media datagrams (such as
 * sequence sync packets) are drained without waking the caller early.
 *
 * Falls back cleanly to usleep() when $sock is null/invalid.
 */
function lh_multisync_wait($sock, $timeoutMs)
{
    $timeoutMs = max(0.0, (float) $timeoutMs);
    if (!lh_multisync_is_socket($sock)) {
        if ($timeoutMs > 0.0) {
            usleep((int) round($timeoutMs * 1000.0));
        }
        return null;
    }

    // Check already-queued media packets before entering select().
    $queued = lh_multisync_drain($sock);
    if ($queued !== null) {
        return $queued;
    }
    if ($timeoutMs <= 0.0) {
        return null;
    }

    $deadlineNs = hrtime(true) + (int) round($timeoutMs * 1e6);
    $iterations = 0;
    while ($iterations < 64) {
        $iterations++;
        $remainingNs = $deadlineNs - hrtime(true);
        if ($remainingNs <= 0) {
            return null;
        }
        $remainingUs = (int) ceil($remainingNs / 1000.0);
        $sec = intdiv($remainingUs, 1000000);
        $usec = $remainingUs % 1000000;

        $read = array($sock);
        $write = null;
        $except = null;
        $ready = @socket_select($read, $write, $except, $sec, $usec);
        if ($ready === false) {
            // Interrupted (e.g. EINTR) or socket error: avoid busy-spinning.
            $sleepUs = min(5000, max(0, (int) floor(($deadlineNs - hrtime(true)) / 1000.0)));
            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
            return null;
        }
        if ($ready === 0) {
            return null;
        }
        $pkt = lh_multisync_drain($sock);
        if ($pkt !== null) {
            return $pkt;
        }
    }
    return null;
}

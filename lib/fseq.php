<?php
namespace LightHunt;

/**
 * FPP's light files (.fseq): read a header, write a compressed file, and get back the copy of the owner's layout that
 * xLights 2025.12 and later keeps inside one. The format is as in FPP's FSEQFile.cpp. Every number read from a file is
 * checked against the file's size: a half-uploaded or damaged one reads as nothing.
 */
const LH_FSEQ_MAX_CHANNELS = 8388608;
const LH_FSEQ_MAX_FRAMES = 10000;
const LH_FSEQ_MAX_FACE_BYTES = 8388608;   // the faces kept from a layout, and the largest single model looked at
const LH_FSEQ_MAX_LAYOUT_BYTES = 209715200; // unpacked
const LH_FSEQ_UNZIP_SECONDS = 30;
const LH_FSEQ_LOOK_AT = 25;               // the newest light files searched for a layout

/** A 4-byte number, or -1 when it doesn't fit in this PHP's int (32-bit, past 2 GB): a negative number is refused. */
function lh_fseq_u32($bytes, $at)
{
    $n = unpack('V', $bytes, $at)[1];
    return $n < 0 ? -1 : $n;
}

/** lh_fseq_info, plus the codes of headers that point outside the file in 'broken'. */
function lh_fseq_header($path)
{
    clearstatcache();
    $size = is_file($path) ? (int) @filesize($path) : 0;
    $in = $size >= 28 ? @fopen($path, 'rb') : false;
    if (!$in) {
        return null;
    }
    $head = (string) fread($in, 32);
    $data = strlen($head) >= 28 && substr($head, 0, 4) === 'PSEQ' ? unpack('v', $head, 4)[1] : 0; // where the light data starts
    $version = $data ? ord($head[7]) : 0;
    if (($version !== 1 && $version !== 2) || $data > $size || $data < ($version === 1 ? 28 : 32)) {
        fclose($in);
        return null;
    }
    rewind($in);
    $head = (string) fread($in, $data);
    fclose($in);
    if (strlen($head) !== $data) {
        return null;
    }
    $channels = lh_fseq_u32($head, 10);
    $frames = lh_fseq_u32($head, 14);
    $step = ord($head[18]);
    if ($version === 1) {
        $at = unpack('v', $head, 8)[1]; // the fixed header's length
        if ($at < 28) {
            return null;
        }
    } else {
        // 8 bytes for each compression block, then 6 for each range of a file that holds only some channels.
        $table = 32 + 8 * (ord($head[21]) | ((ord($head[20]) & 0xF0) << 4));
        $ranges = ord($head[22]);
        $at = $table + 6 * $ranges;
    }
    if ($at > $data) {
        return null;
    }
    if ($version === 2 && $ranges) {
        $channels = 0;
        for ($i = 0; $i < $ranges; $i++) {
            $r = substr($head, $table + 6 * $i, 6);
            $channels = max($channels, unpack('V', substr($r, 0, 3) . "\0")[1] + unpack('V', substr($r, 3) . "\0")[1]);
        }
    }
    if ($channels < 1 || $frames < 0 || $step < 1) {
        return null;
    }
    $headers = array();
    $broken = array();
    // Each: 2 bytes of length (these 4 included), 2 of code. The end is zero padding.
    while ($at + 4 <= $data) {
        $long = unpack('v', $head, $at)[1];
        $code = substr($head, $at + 2, 2);
        if ($long < 4) {
            break;
        }
        if ($code === 'ED' && $long > 4) {
            // The data sits elsewhere in the file: the real code, 8 bytes of where, 4 of how long.
            if ($at + 18 > $data) {
                break;
            }
            $code = substr($head, $at + 4, 2);
            $low = lh_fseq_u32($head, $at + 6);
            $high = lh_fseq_u32($head, $at + 10);
            $length = lh_fseq_u32($head, $at + 14);
            $offset = $low < 0 || $high < 0 || ($high > 0 && PHP_INT_SIZE < 8) ? -1 : ($high ? $high * 4294967296 + $low : $low); // on 32-bit that number is a float, even times 0
            $at += 18;
            if (!is_int($offset) || $offset < 0 || $length < 0 || $offset > $size || $length > $size - $offset) {
                $broken[] = $code;
                continue;
            }
        } else {
            if ($at + $long > $data) {
                break;
            }
            $offset = $at + 4;
            $length = $long - 4;
            $at += $long;
        }
        $headers[] = array('code' => $code, 'offset' => $offset, 'length' => $length);
    }
    return array('version' => $version, 'channels' => $channels, 'stepMs' => $step, 'frames' => $frames, 'headers' => $headers, 'broken' => $broken);
}

/** What a light file's header says, or null when it isn't a readable one. 'channels' is how far into the show it reaches. */
function lh_fseq_info(string $path): ?array
{
    $info = lh_fseq_header($path);
    unset($info['broken']);
    return $info;
}

/**
 * Fast-path FSEQ v1/v2 stepTime reader: reads only the first 28 bytes (never variable headers or
 * layout blocks) and caches up to 64 entries in an LRU keyed by [path, mtime, size, inode].
 */
function lh_fseq_step_ms(string $path): ?int
{
    static $cache = array();
    clearstatcache(true, $path);
    $st = @stat($path);
    if ($st === false || (($st['mode'] & 0170000) !== 0100000)) {
        return null;
    }
    $size = (int) $st['size'];
    if ($size < 28) {
        return null;
    }
    $key = $path . "\0" . $st['mtime'] . "\0" . $size . "\0" . $st['ino'];
    if (array_key_exists($key, $cache)) {
        $val = $cache[$key];
        unset($cache[$key]);
        $cache[$key] = $val;
        return $val;
    }
    $in = @fopen($path, 'rb');
    if (!$in) {
        return null;
    }
    $head = (string) fread($in, 28);
    fclose($in);
    $step = null;
    if (strlen($head) === 28 && substr($head, 0, 4) === 'PSEQ') {
        $data = unpack('v', $head, 4)[1];
        $version = ord($head[7]);
        $ms = ord($head[18]);
        if (($version === 1 || $version === 2) && $data >= ($version === 1 ? 28 : 32) && $data <= $size && $ms >= 1) {
            $step = $ms;
        }
    }
    if (count($cache) >= 64) {
        unset($cache[array_key_first($cache)]);
    }
    $cache[$key] = $step;
    return $step;
}

/**
 * Writes a full-width version 2.0 file, zlib blocks, laid out as FPP writes one itself. $frame($i) gives the $channels
 * bytes of frame $i. One frame is held at a time. False, and no file, when anything goes wrong.
 */
function lh_fseq_write(string $path, int $channels, int $stepMs, int $frames, callable $frame): bool
{
    if ($channels < 1 || $channels > LH_FSEQ_MAX_CHANNELS || $frames < 1 || $frames > LH_FSEQ_MAX_FRAMES || $stepMs < 1 || $stepMs > 255
        || !function_exists('deflate_init')) {
        return false;
    }
    // FPP's block count (FSEQFile.cpp, computeMaxBlocks): about 64 KB each, at most 255 of at least 2 frames, and room
    // for the first one, which stops at 10 frames so a show starts quickly. A float on 32-bit, hence the casts.
    $per = max(2, intdiv($frames, (int) max(1, min(255, floor($channels * $frames / 65536)))));
    while (intdiv($frames, $per) + 1 > 255) {
        $per++;
    }
    $blocks = intdiv($frames, $per) + 1;
    $blocks += $blocks < 254 ? 2 : ($blocks < 255 ? 1 : 0);
    $start = 32 + 8 * $blocks; // no sparse ranges and no variable headers, and already a multiple of 4

    $tmp = $path . '.' . getmypid() . '.tmp';
    $out = @fopen($tmp, 'wb');
    if (!$out) {
        return false;
    }
    $done = false;
    try {
        $write = function ($bytes) use ($out) {
            return @fwrite($out, $bytes) === strlen($bytes);
        };
        $ok = $write(pack('a4vCCvVVCCCCCC', 'PSEQ', $start, 0, 2, $start, $channels, $frames, $stepMs, 0, 2, $blocks, 0, 0)
            . random_bytes(8) . str_repeat("\0", 8 * $blocks));
        $table = array(); // first frame and packed length of each block
        $z = null;
        $in = 0;
        $long = 0;
        for ($i = 0; $ok && $i < $frames; $i++) {
            $bytes = $frame($i);
            if (!is_string($bytes) || strlen($bytes) !== $channels) {
                $ok = false;
                break;
            }
            if ($in === 0) {
                $z = deflate_init(ZLIB_ENCODING_DEFLATE, array('level' => 3));
                $table[] = array($i, 0);
                $long = 0;
            }
            $in++;
            $end = $i === $frames - 1 || (count($table) === 1 && $in === 10) || ($in === $per && count($table) < $blocks);
            $packed = deflate_add($z, $bytes, $end ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            $ok = is_string($packed) && $write($packed);
            $long += $ok ? strlen($packed) : 0;
            if ($end) {
                $table[count($table) - 1][1] = $long;
                $in = 0;
            }
        }
        $entries = '';
        foreach ($table as $b) {
            $entries .= pack('VV', $b[0], $b[1]);
        }
        $done = $ok && fseek($out, 32) === 0 && $write($entries) && fflush($out);
    } catch (\Throwable $e) {
        $done = false;
    } finally {
        $done = fclose($out) && $done;
        @chmod($tmp, 0664); // a USB drive can refuse this
        $done = $done && @rename($tmp, $path);
        if (!$done) {
            @unlink($tmp);
        }
    }
    return $done;
}

/** The zstd program, which unpacks the layout: PHP on a player can't. Null when there is none. */
function lh_fseq_zstd()
{
    $env = getenv('LIGHTHUNT_ZSTD'); // tests
    $all = $env !== false ? array($env) : array_merge(array('/usr/bin/zstd'), array_map(function ($dir) {
        return $dir . '/zstd';
    }, explode(PATH_SEPARATOR, (string) getenv('PATH'))));
    foreach ($all as $file) {
        if (@is_executable($file) && is_file($file)) {
            return $file;
        }
    }
    return null;
}

/**
 * Takes each whole <model> off the front of $xml and adds those with a face to $kept, leaving what may still be the start
 * of one. False past the size cap. ponytail: one model over 8 MB stops the read, with a face or without.
 */
function lh_fseq_keep_faces(&$xml, &$kept)
{
    while (true) {
        $at = strpos($xml, '<model');
        if ($at === false) {
            $xml = (string) substr($xml, -5);
            return true;
        }
        $xml = (string) substr($xml, $at);
        $long = strlen($xml);
        if ($long < 7) {
            return true;
        }
        if (strpos(" \t\r\n/>", $xml[6]) === false) { // <models>, <modelGroup>
            $xml = substr($xml, 6);
            continue;
        }
        // The end of the start tag, stepping over quoted values: one may hold a ">".
        for ($i = 6; ($i += strcspn($xml, '>"\'', $i)) < $long && $xml[$i] !== '>'; $i++) {
            $i = strpos($xml, $xml[$i], $i + 1);
            if ($i === false) {
                $i = $long;
                break;
            }
        }
        if ($i < $long && $xml[$i - 1] === '/') { // <model ... />: nothing inside, so no face
            $xml = (string) substr($xml, $i + 1);
            continue;
        }
        $end = $i < $long ? strpos($xml, '</model>', $i) : false;
        if ($end === false) {
            return $long <= LH_FSEQ_MAX_FACE_BYTES;
        }
        $model = substr($xml, 0, $end + 8);
        if (strpos($model, '<faceInfo') !== false) {
            $kept .= $model;
        }
        if (strlen($model) > LH_FSEQ_MAX_FACE_BYTES || strlen($kept) > LH_FSEQ_MAX_FACE_BYTES) {
            return false;
        }
        $xml = (string) substr($xml, $end + 8);
    }
}

/** Runs one slice of a file through zstd and returns the models with a face, or null. No shell, and no file name passed. */
function lh_fseq_unzip_faces($path, $offset, $length)
{
    $zstd = lh_fseq_zstd();
    $in = $zstd !== null ? @fopen($path, 'rb') : false;
    if (!$in || fseek($in, $offset) !== 0) {
        return null;
    }
    $run = @proc_open(array($zstd, '-d', '-c', '-q'), array(array('pipe', 'r'), array('pipe', 'w'), array('file', '/dev/null', 'w')), $pipes);
    if (!is_resource($run)) {
        fclose($in);
        return null;
    }
    list($to, $from) = $pipes;
    stream_set_blocking($to, false);
    stream_set_blocking($from, false);
    $send = '';
    $new = '';
    $xml = '';
    $kept = '';
    $total = 0;
    $ok = false;
    $until = microtime(true) + LH_FSEQ_UNZIP_SECONDS;
    while (microtime(true) < $until) {
        if ($to !== null && $send === '') {
            $send = $length > 0 ? (string) fread($in, min(65536, $length)) : '';
            $length -= strlen($send);
            if ($send === '') { // all sent
                fclose($to);
                $to = null;
            }
        }
        $read = array($from);
        $write = $to !== null ? array($to) : array();
        $except = array();
        if (!@stream_select($read, $write, $except, 1)) {
            continue;
        }
        if ($write) {
            $n = @fwrite($to, $send);
            if ($n === false) { // it gave up on the data; its exit code says the rest
                $send = '';
                $length = 0;
            } else {
                $send = (string) substr($send, $n);
            }
        }
        if ($read) {
            $got = (string) fread($from, 65536);
            $end = $got === '' && feof($from);
            $total += strlen($got);
            $new .= $got;
            // In big steps: a pipe gives a few KB at a time, and a long model is looked through again at each.
            if ($end || strlen($new) >= 262144) {
                $xml .= $new;
                $new = '';
                if ($total > LH_FSEQ_MAX_LAYOUT_BYTES || !lh_fseq_keep_faces($xml, $kept)) {
                    break;
                }
            }
            if ($end) {
                $ok = true;
                break;
            }
        }
    }
    fclose($in);
    if ($to !== null) {
        fclose($to);
    }
    fclose($from);
    if (!$ok) {
        proc_terminate($run, 9);
    }
    return proc_close($run) === 0 && $ok && $total > 0 ? $kept : null;
}

/** The models with a singing face from the layout inside a light file: ['xml' => ...] or ['reason' => 'none'|'unreadable']. */
function lh_fseq_layout(string $path): array
{
    $info = lh_fseq_header($path);
    foreach ($info ? $info['headers'] : array() as $h) {
        if ($info['version'] === 2 && $h['code'] === 'XR') {
            $faces = lh_fseq_unzip_faces($path, $h['offset'], $h['length']);
            return $faces === null ? array('reason' => 'unreadable') : array('xml' => '<models>' . $faces . '</models>');
        }
    }
    return array('reason' => in_array('XR', $info['broken'] ?? array(), true) ? 'unreadable' : 'none');
}

/** The layout from the newest light file in $dir that has one, with its name and time, else why the last one had none. */
function lh_fseq_newest_layout(string $dir): array
{
    clearstatcache();
    $files = array();
    foreach (@scandir($dir) ?: array() as $name) {
        if (strtolower(substr($name, -5)) === '.fseq' && stripos($name, 'lighthunt-') !== 0 && is_file($dir . '/' . $name)) {
            $files[$name] = (int) @filemtime($dir . '/' . $name);
        }
    }
    arsort($files);
    $found = array('reason' => 'none');
    foreach (array_slice($files, 0, LH_FSEQ_LOOK_AT, true) as $name => $at) {
        $look = lh_fseq_layout($dir . '/' . $name);
        if (isset($look['xml'])) {
            return $look + array('file' => (string) $name, 'at' => $at);
        }
        if ($look['reason'] === 'unreadable') { // a copy is there: better to say so than "none", which an older file may answer
            $found = $look;
        }
    }
    return $found;
}

<?php
// Light files (lib/fseq.php). Included by run.php, or run on its own: php tests/fseq.php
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
require_once __DIR__ . '/../lib/fseq.php';

(function () {
    // Frames that differ from each other; $want collects them.
    $case = function ($file, $channels, $frames, &$want) {
        return LightHunt\lh_fseq_write($file, $channels, 25, $frames, function ($i) use ($channels, &$want) {
            $f = substr(str_repeat(md5((string) $i, true), intdiv($channels, 16) + 1), 0, $channels);
            $want .= $f;
            return $f;
        });
    };
    $dir = sys_get_temp_dir() . '/lh-fseq-' . uniqid(getmypid() . '-');
    mkdir($dir, 0775, true);
    $warnings = 0;
    set_error_handler(function ($no, $msg, $file) use (&$warnings) {
        if ((error_reporting() & $no) && substr($file, -8) === 'fseq.php') {
            $warnings++;
            echo "warning: $msg\n";
        }
        return false;
    });

    // Reads a written file back the way FPP does: block table, then each block inflated.
    $unpack = function ($file) {
        $b = file_get_contents($file);
        $at = unpack('v', $b, 4)[1];
        $data = '';
        $firsts = array();
        for ($i = 0; $i < ord($b[21]); $i++) {
            $e = unpack('Vfirst/Vlong', $b, 32 + 8 * $i);
            if ($e['long']) {
                $firsts[] = $e['first'];
                $data .= gzuncompress(substr($b, $at, $e['long']));
                $at += $e['long'];
            }
        }
        return array($data, $firsts, ord($b[21]), $at === strlen($b));
    };
    // channels, frames, block slots, first frame of each block
    foreach (array(array(300, 37, 4, array(0, 10)), array(7, 1, 3, array(0)), array(5000, 100, 10, array(0, 10, 24, 38, 52, 66, 80, 94)),
        array(70000, 6, 6, array(0, 2, 4)), array(1, 10000, 4, array(0, 10))) as list($channels, $frames, $slots, $firsts)) {
        $want = '';
        $file = "$dir/w.fseq";
        $ok = $case($file, $channels, $frames, $want);
        $label = "$channels x $frames";
        check($ok, "$label: written");
        same(LightHunt\lh_fseq_info($file), array('version' => 2, 'channels' => $channels, 'stepMs' => 25, 'frames' => $frames, 'headers' => array()), "$label: header");
        list($data, $got, $n, $whole) = $unpack($file);
        check($data === $want, "$label: every byte comes back");
        same(array($n, $got, $whole), array($slots, $firsts, true), "$label: block layout, and nothing after the last block");
    }

    $bad = "$dir/bad.fseq";
    check(!LightHunt\lh_fseq_write($bad, 100, 25, 40, function ($i) { return str_repeat('a', $i === 20 ? 99 : 100); }), 'a short frame fails');
    check(!LightHunt\lh_fseq_write($bad, 100, 25, 40, function () { throw new RuntimeException('x'); }), 'a frame that throws fails');
    check(!LightHunt\lh_fseq_write($bad, 0, 25, 1, 'strval') && !LightHunt\lh_fseq_write($bad, 8388609, 25, 1, 'strval')
        && !LightHunt\lh_fseq_write($bad, 1, 25, 10001, 'strval') && !LightHunt\lh_fseq_write($bad, 1, 0, 1, 'strval'), 'out of range fails');
    check(!LightHunt\lh_fseq_write("$dir/no-folder/x.fseq", 1, 25, 1, function () { return 'a'; }), 'no folder fails');
    same(glob("$dir/bad*"), array(), 'a failed write leaves nothing behind');

    $before = memory_get_usage();
    check(LightHunt\lh_fseq_write("$dir/big.fseq", 500000, 25, 20, function ($i) { return str_repeat(chr($i), 500000); }), 'a wide file');
    check(memory_get_peak_usage() - $before < 16 * 1048576, 'memory stays near one frame');

    // Version 1, as the glow file is written, with a media name header.
    $v1 = pack('a4vCCvVVCCvvCCv', 'PSEQ', 36, 0, 1, 28, 400, 1, 25, 0, 0, 0, 1, 2, 0) . pack('v', 8) . "mfa\0\0\0";
    file_put_contents("$dir/v1.fseq", $v1 . str_repeat("\x05", 400));
    same(LightHunt\lh_fseq_info("$dir/v1.fseq"), array('version' => 1, 'channels' => 400, 'stepMs' => 25, 'frames' => 1,
        'headers' => array(array('code' => 'mf', 'offset' => 32, 'length' => 4))), 'version 1');

    // Version 2 holding channels 11-20 and 101-150: the show's width is 150, not 60.
    $range = function ($from, $count) { return substr(pack('V', $from), 0, 3) . substr(pack('V', $count), 0, 3); };
    $head = function ($data, $channels, $ranges) {
        return pack('a4vCCvVVCCCCCC', 'PSEQ', $data, 0, 2, 32 + 6 * $ranges, $channels, 3, 50, 0, 0, 0, $ranges, 0) . str_repeat("\0", 8);
    };
    file_put_contents("$dir/sparse.fseq", $head(44, 60, 2) . $range(10, 10) . $range(100, 50) . str_repeat('x', 180));
    same(LightHunt\lh_fseq_info("$dir/sparse.fseq")['channels'], 150, 'sparse width is the end of the highest range');

    // A layout copy, as xLights 2025.12 stores it: an extended "XR" header, its data after the light data.
    $zstd = LightHunt\lh_fseq_zstd();
    $pack = function ($xml) use ($zstd, $dir) {
        file_put_contents("$dir/l.xml", $xml);
        exec(escapeshellarg((string) $zstd) . ' -q -f ' . escapeshellarg("$dir/l.xml") . ' -o ' . escapeshellarg("$dir/l.zst"));
        return (string) @file_get_contents("$dir/l.zst");
    };
    $withXr = function ($packed, $offset = null, $length = null) use ($head) {
        $data = 32 + 18;
        return $head($data, 3, 0) . pack('v', 18) . 'EDXR' . pack('VVV', $offset ?? $data + 9, 0, $length ?? strlen($packed)) . str_repeat('L', 9) . $packed;
    };
    $face = '<model name="Tree &quot;1&quot;" CustomModel="a>b" x=\'/>\'><faceInfo Name="f" Type="NodeRange"/><subModel name="s"/></model>';
    $noise = '<model name="Plain"><subModel name="x"/></model><model name="Self" a="1"/><model_x><faceInfo/></model_x><modelGroup name="g"/>';
    $filler = str_repeat('<model name="House" data="' . str_repeat('1;', 400) . '"><aliases/></model>', 700); // many pipe reads
    $xml = '<?xml version="1.0"?><xrgb><models>' . $noise . $filler . $face . $filler . str_replace('Tree', 'Star', $face) . '</models></xrgb>';
    if ($zstd === null) {
        echo "fseq: zstd is not installed, the layout round trip was skipped\n";
        $packed = 'xx';
    } else {
        $packed = $pack($xml);
    }
    file_put_contents("$dir/xr.fseq", $withXr($packed));
    same(LightHunt\lh_fseq_info("$dir/xr.fseq")['headers'], array(array('code' => 'XR', 'offset' => 59, 'length' => strlen($packed))), 'an extended header points at its data');
    if ($zstd !== null) {
        same(LightHunt\lh_fseq_layout("$dir/xr.fseq"), array('xml' => '<models>' . $face . str_replace('Tree', 'Star', $face) . '</models>'), 'only the models with a face');
        file_put_contents("$dir/noface.fseq", $withXr($pack('<models>' . $noise . '</models>')));
        same(LightHunt\lh_fseq_layout("$dir/noface.fseq"), array('xml' => '<models></models>'), 'no faces');
        file_put_contents("$dir/huge.fseq", $withXr($pack('<models><model name="h" d="' . str_repeat('1', 9000000) . '"></model></models>')));
        same(LightHunt\lh_fseq_layout("$dir/huge.fseq"), array('reason' => 'unreadable'), 'a model past the cap');
        file_put_contents("$dir/junk.fseq", $withXr(str_repeat('junk', 100000)));
        same(LightHunt\lh_fseq_layout("$dir/junk.fseq"), array('reason' => 'unreadable'), 'data that is not zstd');
        file_put_contents("$dir/cut.fseq", $withXr(substr($packed, 0, -20)));
        same(LightHunt\lh_fseq_layout("$dir/cut.fseq"), array('reason' => 'unreadable'), 'a cut zstd frame');
    }
    same(LightHunt\lh_fseq_layout("$dir/v1.fseq"), array('reason' => 'none'), 'no layout in a version 1 file');
    file_put_contents("$dir/far.fseq", $withXr($packed, 100000));
    same(array(LightHunt\lh_fseq_info("$dir/far.fseq")['headers'], LightHunt\lh_fseq_layout("$dir/far.fseq")), array(array(), array('reason' => 'unreadable')), 'an offset past the end');

    // On 32-bit PHP 4294967296 is a float. The same code with it written as one stands in for that player.
    $src = str_replace(array('<?php', 'namespace LightHunt;', '4294967296'), array('', 'namespace LightHunt32;', '4294967296.0'), file_get_contents(__DIR__ . '/../lib/fseq.php'));
    file_put_contents("$dir/fseq32.php", '<?php ' . $src);
    require "$dir/fseq32.php";
    same(LightHunt32\lh_fseq_info("$dir/xr.fseq")['headers'], array(array('code' => 'XR', 'offset' => 59, 'length' => strlen($packed))), 'an extended header on 32-bit');

    $had = getenv('LIGHTHUNT_ZSTD');
    putenv("LIGHTHUNT_ZSTD=$dir/no-zstd");
    same(LightHunt\lh_fseq_layout("$dir/xr.fseq"), array('reason' => 'unreadable'), 'no zstd program');
    putenv($had === false ? 'LIGHTHUNT_ZSTD' : "LIGHTHUNT_ZSTD=$had");

    // The newest file with a layout wins; ours are skipped.
    mkdir("$dir/seq");
    foreach (array('Old Song.fseq' => array("$dir/xr.fseq", 100), 'Newer.fseq' => array("$dir/v1.fseq", 200), 'LightHunt-glow.fseq' => array("$dir/xr.fseq", 300)) as $name => $f) {
        copy($f[0], "$dir/seq/$name");
        touch("$dir/seq/$name", $f[1]);
    }
    if ($zstd !== null) {
        $got = LightHunt\lh_fseq_newest_layout("$dir/seq");
        same(array($got['file'] ?? null, $got['at'] ?? null, isset($got['xml'])), array('Old Song.fseq', 100, true), 'the newest layout, not ours');
    }
    same(LightHunt\lh_fseq_newest_layout("$dir/nothing"), array('reason' => 'none'), 'no folder');

    // Cut short and lying headers: no warnings, no hang.
    $good = $withXr($packed);
    putenv("LIGHTHUNT_ZSTD=$dir/no-zstd"); // hundreds of damaged files: the header reading is what is tried here
    $try = function ($bytes) use ($dir) {
        file_put_contents("$dir/t.fseq", $bytes);
        LightHunt\lh_fseq_info("$dir/t.fseq");
        LightHunt\lh_fseq_layout("$dir/t.fseq");
    };
    for ($i = 0; $i <= 60; $i++) {
        $try(substr($good, 0, $i));
    }
    for ($i = 4; $i < 50; $i++) {
        foreach (array("\x00", "\x01", "\x7f", "\xff") as $c) {
            $try(substr_replace($good, $c, $i, 1));
        }
        $try(substr_replace($good, "\xff\xff\xff\xff", $i, 4));
    }
    foreach (array(substr($good, 0, -40), substr_replace($good, "\x10\x00\x00\x00", 46, 4)) as $bytes) {
        putenv($had === false ? 'LIGHTHUNT_ZSTD' : "LIGHTHUNT_ZSTD=$had"); // and two that do reach zstd
        $try($bytes);
    }
    // Fast-path lh_fseq_step_ms: reads only 28 bytes, validates magic/version/dataOffset/stepMs, and caches with immediate replacement invalidation.
    same(LightHunt\lh_fseq_step_ms("$dir/v1.fseq"), 25, 'step_ms reads v1 file');
    same(LightHunt\lh_fseq_step_ms("$dir/sparse.fseq"), 50, 'step_ms reads v2 file');
    same(LightHunt\lh_fseq_step_ms("$dir/xr.fseq"), 50, 'step_ms reads v2 file with XR layout without parsing layout');
    same(LightHunt\lh_fseq_step_ms("$dir/missing.fseq"), null, 'step_ms missing file -> null');
    same(LightHunt\lh_fseq_step_ms($dir), null, 'step_ms directory -> null');
    file_put_contents("$dir/short.fseq", substr($v1, 0, 27));
    same(LightHunt\lh_fseq_step_ms("$dir/short.fseq"), null, 'step_ms < 28 bytes -> null');
    file_put_contents("$dir/badmagic.fseq", 'XXXX' . substr($v1, 4));
    same(LightHunt\lh_fseq_step_ms("$dir/badmagic.fseq"), null, 'step_ms bad magic -> null');
    $badVer = $head(32, 3, 0);
    $badVer[7] = chr(3);
    file_put_contents("$dir/badver.fseq", $badVer . 'xxxx');
    same(LightHunt\lh_fseq_step_ms("$dir/badver.fseq"), null, 'step_ms version 3 -> null');
    $zeroStep = $head(32, 3, 0);
    $zeroStep[18] = chr(0);
    file_put_contents("$dir/zerostep.fseq", $zeroStep . 'xxxx');
    same(LightHunt\lh_fseq_step_ms("$dir/zerostep.fseq"), null, 'step_ms stepMs=0 -> null');
    file_put_contents("$dir/badoff.fseq", $head(999, 3, 0) . 'xxxx');
    same(LightHunt\lh_fseq_step_ms("$dir/badoff.fseq"), null, 'step_ms dataOffset > size -> null');
    file_put_contents("$dir/smalloff.fseq", $head(28, 3, 0) . 'xxxx');
    same(LightHunt\lh_fseq_step_ms("$dir/smalloff.fseq"), null, 'step_ms v2 dataOffset < 32 -> null');

    // Atomic file replacement within the same second invalidates cache immediately via [path, mtime, size, inode].
    $rep = "$dir/replace.fseq";
    $makeStep = function ($ms) {
        return pack('a4vCCvVVCCCCCC', 'PSEQ', 32, 0, 2, 32, 10, 5, $ms, 0, 0, 0, 0, 0) . str_repeat("\0", 20);
    };
    file_put_contents($rep, $makeStep(25));
    same(LightHunt\lh_fseq_step_ms($rep), 25, 'step_ms caches initial 25 ms');
    file_put_contents("$rep.tmp", $makeStep(50));
    rename("$rep.tmp", $rep);
    same(LightHunt\lh_fseq_step_ms($rep), 50, 'step_ms invalidates immediately on atomic file replacement');

    // 64-entry LRU stays bounded and returns accurate stepMs across > 64 distinct files.
    $lruOk = true;
    for ($i = 1; $i <= 70; $i++) {
        $f = "$dir/lru-$i.fseq";
        file_put_contents($f, $makeStep(20 + ($i % 50)));
        if (LightHunt\lh_fseq_step_ms($f) !== 20 + ($i % 50)) {
            $lruOk = false;
        }
    }
    same($lruOk, true, 'step_ms 64-entry LRU handles > 64 files accurately');

    same($warnings, 0, 'damaged files raise no warnings');
    restore_error_handler();
    foreach (array_merge(glob("$dir/seq/*"), glob("$dir/*")) as $f) {
        is_dir($f) ? @rmdir($f) : @unlink($f);
    }
    @rmdir($dir);
})();

if (!empty($alone)) {
    echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks failed\n";
    exit($failures === 0 ? 0 : 1);
}

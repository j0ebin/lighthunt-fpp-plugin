<?php
namespace LightHunt;

require_once __DIR__ . '/matrix-qr.php';

// Each hex digit holds one row of a four-pixel glyph, top to bottom.
// Narrow glyphs use only the low bits so even 107.9 FM fits beside a QR.
const LH_MATRIX_GLYPHS = array(
    'A'=>'699f999', 'B'=>'e99e99e', 'C'=>'7888887', 'D'=>'e99999e',
    'E'=>'f88e88f', 'F'=>'f88e888', 'G'=>'788b997', 'H'=>'999f999',
    'I'=>'7222227', 'J'=>'7111196', 'K'=>'99aca99', 'L'=>'888888f',
    'M'=>'9ff9999', 'N'=>'9ddbb99', 'O'=>'6999996', 'P'=>'e99e888',
    'Q'=>'69999b7', 'R'=>'e99ea99', 'S'=>'788611e', 'T'=>'7222222',
    'U'=>'9999996', 'V'=>'9999966', 'W'=>'9999ff9', 'X'=>'9996999',
    'Y'=>'9997222', 'Z'=>'f11248f',
    '0'=>'6999996', '1'=>'2622227', '2'=>'691248f', '3'=>'e11611e',
    '4'=>'1399f11', '5'=>'f88e11e', '6'=>'688e996', '7'=>'f112244',
    '8'=>'6996996', '9'=>'6997116',
    ' '=>'0000000', '.'=>'0000001', ','=>'0000022', ':'=>'0100010',
    '-'=>'0007000', '+'=>'0027200', '!'=>'1111101', '?'=>'6912202',
    "'"=>'1100000', '&'=>'69469a5', '/'=>'1122244', '('=>'1222221',
    ')'=>'2111112', '#'=>'55f5f55', '%'=>'9122490',
);

function lh_matrix_label($value)
{
    if (!is_string($value)) return '';
    $text = strtr(substr($value, 0, 512), array('’'=>"'", '–'=>'-', '—'=>'-'));
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if (is_string($ascii)) $text = $ascii;
    }
    $out = '';
    foreach (str_split(strtoupper($text)) as $c) $out .= isset(LH_MATRIX_GLYPHS[$c]) ? $c : ' ';
    $out = trim(preg_replace('/ +/', ' ', $out));
    return trim($out, ' ?') === '' ? '' : $out;
}

function lh_matrix_glyph_width($c)
{
    if (strpos("'.!:", $c) !== false) return 1;
    if (strpos(' ,()', $c) !== false) return 2;
    if (strpos('1IT-+/', $c) !== false) return 3;
    return 4;
}

function lh_matrix_line_width($text)
{
    $length = 0;
    foreach (str_split($text) as $char) $length += lh_matrix_glyph_width($char) + 1;
    return max(0, $length - 1);
}

// Only song and display names may be shortened. Keep calls to action intact.
function lh_matrix_fit_title($text, $width)
{
    if (lh_matrix_line_width($text) <= $width) return $text;
    $used = 0;
    $out = '';
    foreach (str_split($text) as $c) {
        $used += lh_matrix_glyph_width($c) + 1;
        if ($used + 5 > $width) break;
        $out .= $c;
    }
    $space = strrpos($out, ' ');
    if ($space !== false && $space >= 3 && strlen($out) - $space <= 4) $out = substr($out, 0, $space);
    return strlen(rtrim($out)) >= 3 ? rtrim($out) . '...' : '';
}

function lh_matrix_lines($config, $scene, $width, $height, $withQr)
{
    if ($height < 7) return array();
    $station = $config['station'];
    if (!$station) return $width >= lh_matrix_line_width('WELCOME') ? array('WELCOME') : array();
    $fm = $station . ' FM';
    if (lh_matrix_line_width($fm) > $width) $fm = $station;
    if (lh_matrix_line_width($fm) > $width) return array();
    if ($height < 15) return array($fm);

    $kind = $scene['kind'] ?? 'station';
    $labels = array(
        'station'=>array('TUNE TO', 'TUNE'),
        'before'=>array('SHOW STARTS', 'START'),
        'last'=>array('LAST SONG', 'LAST'),
        'after'=>array('THANK YOU', 'THANKS'),
        'now'=>array('NOW PLAYING', 'NOW'),
        'next'=>array('UP NEXT', 'NEXT'),
        'intro'=>array('COMING UP', 'NEXT'),
        'winner'=>array('YOU PICKED', 'PICKED'),
        'shoutout'=>array('SHOUT-OUT', 'HELLO'),
        'vote'=>array($withQr ? 'SCAN TO VOTE' : 'VOTE NOW', 'VOTE'),
        'request'=>array('REQUEST A SONG', 'REQUEST'),
        'intermission'=>array('INTERMISSION', 'BREAK'),
        'display'=>array('', ''),
    );
    if (!is_string($kind) || !isset($labels[$kind])) $kind = 'station';
    list($label, $short) = $labels[$kind];
    if (lh_matrix_line_width($label) > $width) $label = $short;
    if (lh_matrix_line_width($label) > $width) $label = '';

    if ($kind === 'before') {
        $time = lh_matrix_label($scene['title'] ?? '');
        if ($time === '' || lh_matrix_line_width($time) > $width || !$label) return array($fm);
        return $height >= 23 ? array($label, $time, $fm) : array($label, $time);
    }
    if ($kind === 'display') {
        $name = lh_matrix_fit_title(lh_matrix_label($config['displayName'] ?? ''), $width);
        return $name === '' ? array($fm) : array($name, $fm);
    }
    if (in_array($kind, array('now', 'next', 'intro', 'winner', 'shoutout'), true)) {
        $title = lh_matrix_fit_title($full = lh_matrix_label($scene['title'] ?? ''), $width);
        if ($title === '' || $label === '') return array($fm);
        // Never part of a name: the check passed the whole name, and what is left of it can be a rude word.
        if ($kind === 'shoutout' && $title !== $full) return array($label, $fm);
        return $height >= 23 ? array($label, $title, $fm) : array($label, $title);
    }
    return $label === '' ? array($fm) : array($label, $fm);
}

function lh_matrix_draw_text(&$rows, $x, $width, $lines)
{
    if (!$lines) return;
    $n = count($lines);
    $height = count($rows);
    $gap = $n > 1 && $height >= $n * 10 ? 3 : 1;
    $room = $height - ($n - 1) * $gap;
    $scales = array_fill(0, $n, 1);
    // Grow the frequency or title first, then its heading.
    while ($room >= 7 * (array_sum($scales) + 1)) {
        $grew = false;
        foreach (array_unique(array(min(1, $n - 1), 0, $n - 1)) as $i) {
            if ($room < 7 * (array_sum($scales) + 1)) break;
            if (lh_matrix_line_width($lines[$i]) * ($scales[$i] + 1) <= $width) {
                $scales[$i]++;
                $grew = true;
            }
        }
        if (!$grew) break;
    }
    $y = intdiv($room - 7 * array_sum($scales), 2);
    foreach ($lines as $i => $line) {
        $scale = $scales[$i];
        $left = $x + intdiv($width - lh_matrix_line_width($line) * $scale, 2);
        $ink = $i === 0 && $n > 1 ? "\x58\xf0\xcd" : ($n === 3 && $i === 1 ? "\xff\xff\xff" : "\xff\xbd\x59");
        $on = str_repeat($ink, $scale);
        $off = str_repeat("\0\0\0", $scale);
        for ($r = 0; $r < 7; $r++) {
            $stripe = '';
            foreach (str_split($line) as $c) {
                if ($stripe !== '') $stripe .= $off;
                $bits = hexdec(LH_MATRIX_GLYPHS[$c][$r]);
                for ($bit = lh_matrix_glyph_width($c) - 1; $bit >= 0; $bit--) {
                    $stripe .= ($bits & (1 << $bit)) ? $on : $off;
                }
            }
            for ($k = 0; $k < $scale; $k++, $y++) {
                $rows[$y] = substr_replace($rows[$y], $stripe, $left * 3, strlen($stripe));
            }
        }
        $y += $gap;
    }
}

function lh_matrix_draw_qr(&$rows, $qr, $x, $y, $scale)
{
    $border = LH_MATRIX_QR_MARGIN;
    $side = count($qr['rows']) + 2 * $border;
    $light = str_repeat("\xff\xff\xff", $scale);
    $dark = str_repeat("\0\0\0", $scale);
    for ($r = 0; $r < $side; $r++) {
        $stripe = '';
        for ($c = 0; $c < $side; $c++) {
            $ink = $c >= $border && ($qr['rows'][$r - $border][$c - $border] ?? '0') === '1';
            $stripe .= $ink ? $dark : $light;
        }
        for ($k = 0; $k < $scale; $k++, $y++) {
            $rows[$y] = substr_replace($rows[$y], $stripe, $x * 3, strlen($stripe));
        }
    }
}

// Preview and output use the same row-major RGB bytes, with no GD dependency.
function lh_matrix_render($config, $scene)
{
    $width = $config['width'] ?? 0;
    $height = $config['height'] ?? 0;
    if (!is_int($width) || !is_int($height) || min($width, $height) < 1 || max($width, $height) > 1024) {
        throw new \InvalidArgumentException('Choose dimensions between 1 and 1024 pixels.');
    }
    $rows = array_fill(0, $height, str_repeat("\0", $width * 3));
    $lines = array();
    $warning = $url = null;
    $layout = $config['layout'] ?? 'fm';
    $station = $config['station'] ?? null;
    if ((!is_string($station) && !is_numeric($station)) || !preg_match('/^\d{2,3}(\.\d)?$/D', (string) $station)
        || $station < 87.5 || $station > 108) {
        $warning = 'Enter an FM station from 87.5 to 108.0.';
        $layout = 'fm';
        $config['station'] = null;
    } else {
        $config['station'] = number_format((float) $station, 1, '.', '');
    }
    $x = 0;
    if ($layout === 'split' || $layout === 'qr') {
        $qr = lh_matrix_qr($config['displayId'] ?? null);
        if (!$qr) {
            $warning = 'Pair a display to show its QR code.';
        } else {
            $side = count($qr['rows']) + 2 * LH_MATRIX_QR_MARGIN;
            $reserve = $layout === 'split' ? lh_matrix_line_width($config['station']) + 2 : 0;
            $scale = intdiv(min($width - $reserve, $height), $side);
            if ($scale >= 1) {
                $size = $side * $scale;
                $left = $layout === 'split' ? 1 : intdiv($width - $size, 2);
                lh_matrix_draw_qr($rows, $qr, $left, intdiv($height - $size, 2), $scale);
                $x = $left + $size + 1;
                $url = $qr['url'];
            } else {
                $minimum = $side + $reserve;
                $warning = "This layout needs at least $minimum by $side pixels. Showing the station only.";
            }
        }
        if (!$url) $layout = 'fm';
    }
    if ($layout !== 'qr') {
        if ($layout !== 'split' && $layout !== 'text') $scene = array('kind' => 'station');
        $lines = lh_matrix_lines($config, $scene, $width - $x, $height, $url !== null);
        if (!$lines) $warning = 'The station does not fit on this panel.';
        lh_matrix_draw_text($rows, $x, $width - $x, $lines);
    }
    $rgb = implode('', $rows);
    return compact('width', 'height', 'rgb', 'lines', 'warning', 'url');
}

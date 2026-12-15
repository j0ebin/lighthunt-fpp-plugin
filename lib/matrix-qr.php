<?php
namespace LightHunt;

// Match buildMatrixScanUrl and fitMatrixQr in src/lib/yardSign/scanUrl.ts.
// Only the fixed alphanumeric URL is supported. Versions 2-M and 3-M each
// use one Reed-Solomon block and a single alignment pattern.
const LH_MATRIX_QR_MARGIN = 2;

function lh_matrix_qr($displayId)
{
    static $cached = null;
    if (!is_int($displayId) && !is_string($displayId)) return null;
    $id = (string) $displayId;
    if (!preg_match('/^[1-9][0-9]{0,35}$/D', $id)) return null;
    if ($cached && $cached['id'] === $id) return $cached;

    $url = 'HTTPS://LIGHTSHUNT.COM/Q/' . $id;
    $side = strlen($url) <= 38 ? 25 : 29;
    $bits = lh_matrix_qr_bits($url, $side);
    $best = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $rows = lh_matrix_qr_rows($side, $bits, $mask);
        $score = lh_matrix_qr_penalty($rows);
        if ($score < $best) {
            $best = $score;
            $chosen = $rows;
        }
    }
    // Keep just this display's mask in memory. A new pairing replaces it.
    $cached = array('id' => $id, 'url' => $url, 'rows' => $chosen);
    return $cached;
}

function lh_matrix_qr_multiply($a, $b)
{
    $product = 0;
    while ($b) {
        if ($b & 1) $product ^= $a;
        $a = ($a << 1) ^ (($a & 128) ? 0x11d : 0);
        $b >>= 1;
    }
    return $product;
}

function lh_matrix_qr_bits($url, $side)
{
    $capacity = $side === 25 ? 28 : 44;
    $parity = $side === 25 ? 16 : 26;
    $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';
    $bits = '0010' . sprintf('%09b', strlen($url));
    for ($i = 0; $i < strlen($url); $i += 2) {
        $c = strpos($alphabet, $url[$i]);
        $bits .= isset($url[$i + 1])
            ? sprintf('%011b', $c * 45 + strpos($alphabet, $url[$i + 1]))
            : sprintf('%06b', $c);
    }
    $bits = substr($bits . '0000', 0, 8 * $capacity);
    $bits = str_pad($bits, 8 * (int) ceil(strlen($bits) / 8), '0');
    $bits = str_pad($bits, 8 * $capacity, '1110110000010001');

    // Build the generator polynomial, then append the remainder in GF(256).
    $generator = array(1);
    $root = 1;
    for ($i = 0; $i < $parity; $i++) {
        $generator[] = 0;
        for ($k = $i + 1; $k > 0; $k--) {
            $generator[$k] ^= lh_matrix_qr_multiply($generator[$k - 1], $root);
        }
        $root = lh_matrix_qr_multiply($root, 2);
    }
    $remainder = array_fill(0, $parity, 0);
    foreach (str_split($bits, 8) as $byte) {
        $factor = bindec($byte) ^ array_shift($remainder);
        $remainder[] = 0;
        for ($k = 0; $k < $parity; $k++) {
            $remainder[$k] ^= lh_matrix_qr_multiply($generator[$k + 1], $factor);
        }
    }
    foreach ($remainder as $byte) $bits .= sprintf('%08b', $byte);
    return $bits . '0000000';
}

function lh_matrix_qr_rows($n, $bits, $mask)
{
    $rows = array_fill(0, $n, str_repeat(' ', $n));
    for ($i = 8; $i < $n - 8; $i++) {
        $rows[6][$i] = $rows[$i][6] = ($i % 2) ? '0' : '1';
    }
    // Place finder squares with separators and the smaller alignment square.
    foreach (array(array(3, 3, 4), array($n-4, 3, 4), array(3, $n-4, 4), array($n-7, $n-7, 2)) as list($cx, $cy, $radius)) {
        for ($y = max(0, $cy - $radius); $y <= min($n - 1, $cy + $radius); $y++) {
            for ($x = max(0, $cx - $radius); $x <= min($n - 1, $cx + $radius); $x++) {
                $d = max(abs($x - $cx), abs($y - $cy));
                $rows[$y][$x] = ($radius === 4 ? ($d === 2 || $d === 4) : $d === 1) ? '0' : '1';
            }
        }
    }
    // The two level bits for M are zero. Add BCH parity and write both copies.
    $format = $mask << 10;
    for ($i = 12; $i >= 10; $i--) {
        if ($format & (1 << $i)) $format ^= 0x537 << ($i - 10);
    }
    $format ^= ($mask << 10) ^ 0x5412;
    for ($i = 0; $i < 15; $i++) {
        $bit = ($format & (1 << $i)) ? '1' : '0';
        $rows[$i < 6 ? $i : ($i < 8 ? $i + 1 : $n - 15 + $i)][8] = $bit;
        $rows[8][$i < 8 ? $n - 1 - $i : ($i === 8 ? 7 : 14 - $i)] = $bit;
    }
    $rows[$n - 8][8] = '1';

    $index = 0;
    $up = true;
    for ($right = $n - 1; $right > 0; $right -= 2) {
        if ($right === 6) $right--;
        for ($i = 0; $i < $n; $i++) {
            $y = $up ? $n - 1 - $i : $i;
            for ($x = $right; $x >= $right - 1; $x--) {
                if ($rows[$y][$x] !== ' ') continue;
                $p = $x * $y;
                $rules = array(($x+$y)%2, $y%2, $x%3, ($x+$y)%3,
                    (intdiv($y,2)+intdiv($x,3))%2, $p%2+$p%3, ($p%2+$p%3)%2, ($p%3+$x+$y)%2);
                $bit = $bits[$index++];
                $rows[$y][$x] = $rules[$mask] ? $bit : ($bit === '1' ? '0' : '1');
            }
        }
        $up = !$up;
    }
    return $rows;
}

function lh_matrix_qr_penalty($rows)
{
    $n = count($rows);
    $columns = array_fill(0, $n, '');
    $points = 0;
    $dark = 0;
    foreach ($rows as $y => $row) {
        $dark += substr_count($row, '1');
        for ($x = 0; $x < $n; $x++) {
            $columns[$x] .= $row[$x];
            if ($x && $y && $row[$x] === $row[$x - 1] &&
                $row[$x] === $rows[$y - 1][$x] && $row[$x] === $rows[$y - 1][$x - 1]) {
                $points += 3;
            }
        }
    }
    foreach (array_merge($rows, $columns) as $line) {
        preg_match_all('/0{5,}|1{5,}/', $line, $runs);
        foreach ($runs[0] as $run) $points += strlen($run) - 2;
        $points += 40 * preg_match_all('/(?=10111010000|00001011101)/', $line);
    }
    return $points + 10 * abs(ceil($dark * 20 / ($n * $n)) - 10);
}

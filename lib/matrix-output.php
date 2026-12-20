<?php
namespace LightHunt;

// FPP 10.2 adds both full-frame writes and raw readback. A model has no
// exclusive API lock. Only use a dedicated model and check its pixels before
// replacing a frame or turning it off.
function lh_matrix_http($path, $body = null)
{
    $url = lh_fpp_url() . $path;
    if (substr($path, -9) === '/data/raw') {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 250, CURLOPT_TIMEOUT_MS => 750,
            CURLOPT_MAXFILESIZE => 3 * 65536,
        ));
        $raw = curl_exec($ch);
        return array('code' => $raw === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'raw' => $raw);
    }
    if ($body === null) return lh_http('GET', $url, array(), null, 1);
    return lh_http('PUT', $url, array('Content-Type: application/json', 'Expect:'), json_encode($body), 1);
}

function lh_matrix_model_name($name)
{
    return is_string($name) && trim($name) === $name && $name !== '.' && $name !== '..'
        && preg_match('/^[a-zA-Z0-9 _().-]{1,128}$/D', $name);
}

function lh_matrix_size($w, $h)
{
    return is_int($w) && is_int($h) && $w > 0 && $h > 0 && $w <= 1024 && $h <= 1024 && $w * $h <= 65536;
}

function lh_matrix_model_error($m)
{
    if (!lh_matrix_model_name($m['Name'] ?? null)) return 'Use a simple model name with letters, numbers, spaces or punctuation such as a hyphen.';
    if (!lh_matrix_size($m['width'] ?? null, $m['height'] ?? null)) return 'Check the model dimensions. Use at most 65,536 pixels.';
    if (($m['Type'] ?? null) !== 'Channel' || ($m['ChannelCountPerNode'] ?? 3) !== 3 ||
        ($m['ColorOrder'] ?? null) !== 'RGB' || ($m['ChannelCount'] ?? null) !== 3 * $m['width'] * $m['height'] ||
        !is_int($m['StartChannel'] ?? null) || $m['StartChannel'] < 1 ||
        !in_array($m['Orientation'] ?? '', array('horizontal', 'vertical', 'H', 'V'), true)) {
        return 'Choose a rectangular RGB Channel model.';
    }
    if (($m['effectRunning'] ?? null) !== false || !empty($m['isLocked']) || !empty($m['effectName'])) {
        return 'Stop the other renderer or effect on this model first.';
    }
    if (!in_array($m['isActive'] ?? null, array(0, 1), true)) return 'Disable blending and check the model state in FPP.';
    return null;
}

function lh_matrix_player_error($st, $release = false)
{
    if (!is_string($st['version'] ?? null)
        || !preg_match('/^v?(\d+)\.(\d+)(?:[.\-]|$)/D', $st['version'], $v)
        || (int) $v[1] < 10
        || ((int) $v[1] === 10 && (int) $v[2] < 2)) {
        return 'Live signs require FPP 10.2 or later. You can still preview the sign.';
    }
    if (!lh_fpp_uuid($st)) return 'Wait for FPP to report the player ID.';
    if (!$release && ($st['mode_name'] ?? '') !== 'player') return 'Use the main FPP player for the live sign.';
    $pair = lh_config();
    if (!$release && !empty($pair['uuid']) && $pair['uuid'] !== lh_fpp_uuid($st)) {
        return 'This pairing belongs to another player. Check the player ID in FPP.';
    }
    return null;
}

function lh_matrix_get($http, $path)
{
    $r = $http($path);
    return ($r['code'] ?? 0) === 200 && is_array($r['json'] ?? null) ? $r['json'] : null;
}

function lh_matrix_models($http = null)
{
    $http = $http ?: __NAMESPACE__ . '\\lh_matrix_http';
    $st = lh_matrix_get($http, '/api/fppd/status');
    $out = array('models' => array(), 'version' => is_string($st['version'] ?? null) ? $st['version'] : '',
        'error' => $st ? lh_matrix_player_error($st) : 'Falcon Player is unavailable.');
    if (!$st) return $out;
    $rows = lh_matrix_get($http, '/api/overlays/models');
    if ($rows === null || ($rows && array_keys($rows) !== range(0, count($rows) - 1))) {
        $out['error'] = 'Cannot read the overlay models from FPP.';
        return $out;
    }
    $lease = lh_matrix_owned();
    foreach ($rows as $row) {
        if (!is_string($row['Name'] ?? null)) continue;
        $active = ($row['isActive'] ?? null) !== 0;
        $error = $out['error'] ?: lh_matrix_model_error($row);
        if (!$error && $active && (($lease['model'] ?? null) !== $row['Name'] || !empty($lease['contested']))) {
            $error = 'This model is active. Release it in the other renderer first.';
        }
        $out['models'][] = array('name' => $row['Name'], 'width' => (int) ($row['width'] ?? 0),
            'height' => (int) ($row['height'] ?? 0), 'active' => $active, 'error' => $error);
    }
    return $out;
}

function lh_matrix_owned()
{
    $lease = lh_read_json('matrix-lease.json');
    if (!lh_matrix_model_name($lease['model'] ?? null) || !lh_matrix_size($lease['width'] ?? null, $lease['height'] ?? null)
        || !is_string($lease['uuid'] ?? null) || !is_string($lease['map'] ?? null) || !is_string($lease['hash'] ?? null)) {
        return null;
    }
    return $lease;
}

function lh_matrix_result($error = null, $changed = false)
{
    return array('ok' => $error === null, 'error' => $error, 'changed' => $changed);
}

function lh_matrix_write($config, $rgb, $http = null)
{
    if (($config['dedicated'] ?? null) !== true || !lh_matrix_model_name($config['model'] ?? null)) {
        return lh_matrix_result('Confirm that only Light Hunt uses this model.');
    }
    if (!lh_matrix_size($config['width'] ?? null, $config['height'] ?? null) ||
        !is_string($rgb) || strlen($rgb) !== 3 * $config['width'] * $config['height']) {
        return lh_matrix_result('The sign frame does not match the model size.');
    }
    return lh_matrix_transfer($config, $rgb, $http);
}

function lh_matrix_release($http = null)
{
    return lh_matrix_transfer(null, null, $http);
}

function lh_matrix_mapping($m)
{
    return hash('sha256', json_encode(array($m['StartChannel'], $m['ChannelCount'], $m['Orientation'],
        $m['StartCorner'] ?? null, $m['StringCount'] ?? null, $m['StrandsPerString'] ?? null, $m['width'], $m['height'])));
}

// After another renderer takes over, a matching frame alone no longer proves
// ownership. Wait for the owner to disable the model in FPP.
function lh_matrix_conflict($lease)
{
    if (empty($lease['contested'])) {
        $lease['contested'] = true;
        if (!lh_write_json('matrix-lease.json', $lease)) return lh_matrix_result(lh_cant_save_message());
    }
    return lh_matrix_result('The sign changed outside Light Hunt. Stop the other renderer and disable this model in FPP.');
}

function lh_matrix_transfer($config, $rgb, $http)
{
    $lock = @fopen(lh_file('matrix-output.lock'), 'c');
    if (!$lock) return lh_matrix_result(lh_cant_save_message());
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) return lh_matrix_result('A sign update is in progress. Try again.');
        $lease = lh_matrix_owned();
        if (!$lease && is_file(lh_file('matrix-lease.json'))) {
            return lh_matrix_result('Check the model in FPP. Light Hunt cannot read the sign ownership record.');
        }
        $release = $config === null;
        if ($release && !$lease) return lh_matrix_result();
        if (!$release && $lease && $config['model'] !== $lease['model']) {
            return lh_matrix_result('Release the previous sign before changing models.');
        }
        $http = $http ?: __NAMESPACE__ . '\\lh_matrix_http';
        $st = lh_matrix_get($http, '/api/fppd/status');
        if (!$st) return lh_matrix_result('Falcon Player is unavailable.');
        $error = lh_matrix_player_error($st, $release);
        if ($error) return lh_matrix_result($error);
        if (($lease && $lease['uuid'] !== lh_fpp_uuid($st)) ||
            (isset($config['uuid']) && $config['uuid'] !== lh_fpp_uuid($st))) {
            return lh_matrix_result('The player ID changed. Check the model in FPP.');
        }
        $selection = $release ? $lease : $config;
        $path = '/api/overlays/model/' . rawurlencode($selection['model']);
        $m = lh_matrix_get($http, $path);
        if (!$m || ($m['Name'] ?? null) !== $selection['model']) return lh_matrix_result('Cannot find this overlay model in FPP.');
        if (($m['isActive'] ?? null) === 0 && $lease) {
            if (!@unlink(lh_file('matrix-lease.json'))) return lh_matrix_result(lh_cant_save_message());
            return lh_matrix_result($release ? null : 'FPP disabled this model. Check it before enabling the sign again.');
        }
        $error = lh_matrix_model_error($m);
        if ($lease && ($error || !empty($lease['contested']) || lh_matrix_mapping($m) !== $lease['map'])) {
            return lh_matrix_conflict($lease);
        }
        if ($error) return lh_matrix_result($error);
        if ($m['width'] !== $selection['width'] || $m['height'] !== $selection['height']) {
            return lh_matrix_result('The model size changed. Refresh the model list.');
        }
        if ($m['isActive'] === 1 && !$lease) return lh_matrix_result('Another renderer is using this model.');
        $map = lh_matrix_mapping($m);
        $current = lh_matrix_frame_hash($http, $path, $m);
        if (!$current) return lh_matrix_result('FPP could not read back the model pixels.');
        if ($lease && $current !== $lease['hash'] && $current !== ($lease['previous'] ?? null)) {
            return lh_matrix_conflict($lease);
        }
        if ($release) {
            // Clear while enabled, so an idle player sends a final black frame.
            $rgb = str_repeat("\0", 3 * $m['width'] * $m['height']);
        }
        $hash = hash('sha256', $rgb);
        $changed = !$lease || $hash !== $current;
        if ($changed) {
            // Record both sides of a possible timeout before FPP receives the frame.
            $next = array('model' => $m['Name'], 'width' => $m['width'], 'height' => $m['height'],
                'uuid' => lh_fpp_uuid($st), 'map' => $map, 'hash' => $hash, 'previous' => $lease ? $current : null);
            if (!lh_write_json('matrix-lease.json', $next)) return lh_matrix_result(lh_cant_save_message());
            // JSON avoids FPP misreading binary RGB that starts with a left brace.
            $url = $path . '/data?stopEffect=false' . (!$lease ? '&autoEnable=Enabled' : '');
            $http($url, array('W' => $m['width'], 'H' => $m['height'], 'Format' => 'rgb', 'Data' => base64_encode($rgb)));
            $after = lh_matrix_get($http, $path);
            if ($after && (($after['Name'] ?? null) !== $m['Name'] || lh_matrix_model_error($after)
                || lh_matrix_mapping($after) !== $map)) return lh_matrix_conflict($next);
            if (($after['isActive'] ?? null) !== 1 || lh_matrix_frame_hash($http, $path, $m) !== $hash) {
                return lh_matrix_result('FPP did not confirm the sign frame. Check the model before retrying.');
            }
            unset($next['previous']);
            if (!lh_write_json('matrix-lease.json', $next)) return lh_matrix_result(lh_cant_save_message());
        }
        if (!$release) return lh_matrix_result(null, $changed);
        $http($path . '/state', array('State' => 0));
        $after = lh_matrix_get($http, $path);
        if (($after['Name'] ?? null) !== $m['Name'] || ($after['isActive'] ?? null) !== 0) {
            return lh_matrix_result('FPP did not confirm release. Check the model and try again.');
        }
        if (!@unlink(lh_file('matrix-lease.json'))) return lh_matrix_result(lh_cant_save_message());
        return lh_matrix_result(null, true);
    } finally {
        fclose($lock);
    }
}

function lh_matrix_frame_hash($http, $path, $m)
{
    $r = $http($path . '/data/raw');
    if (($r['code'] ?? 0) !== 200 || !is_string($r['raw'] ?? null) || strlen($r['raw']) !== 3 * $m['width'] * $m['height']) {
        return null;
    }
    return hash('sha256', $r['raw']);
}

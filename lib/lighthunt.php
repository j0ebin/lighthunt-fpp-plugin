<?php
/**
 * Shared by the background poller (lighthunt-daemon.php) and the settings page API (api.php).
 * Runs on the PHP that ships with Falcon Player 9 and 10 (PHP 7.4 through 8.x), so it avoids
 * newer syntax: no str_starts_with, match, named arguments or nullsafe operators.
 *
 * Everything is in the LightHunt namespace, constants included, because FPP loads api.php into the
 * same PHP process as its own code and every other plugin. define() would make a global constant
 * even here, so these use const. Callers import them with `use const LightHunt\LH_...;`.
 */

namespace LightHunt;

require_once __DIR__ . '/audience.php';
require_once __DIR__ . '/show.php';
require_once __DIR__ . '/announcements.php';
require_once __DIR__ . '/commands.php';
require_once __DIR__ . '/skip.php';

const LH_REPO = 'lighthunt-fpp-plugin';
const LH_VERSION = '1.2.0';
const LH_KEY_RE = '/^lhr_[A-Za-z0-9_-]{43}$/';
// Light Hunt calls a sender stale after 60 seconds (STALE_MS in api/_relay.ts), so this leaves room for two lost posts.
const LH_HEARTBEAT_SECONDS = 20;
const LH_POLL_SECONDS = 5;
/** Poll this often while a winner's intro is queued, so an intro of a few seconds still gets its song queued in time. */
const LH_POLL_FAST_SECONDS = 1;
const LH_MAX_NEXT = 3;
/** How long a read of the running playlist is reused before FPP is asked again. */
const LH_PLAYLIST_SECONDS = 60;
const LH_BACKOFF = [5, 10, 20, 40, 60];
const LH_RETRY_AFTER_MAX = 600;
const LH_TAG_RETRY_SECONDS = 60;
const LH_RESTART_DROP = 5;
const LH_FEEDBACK_MIN = 5;
const LH_FEEDBACK_MAX = 2000;
const LH_LOG_LINES = 20;
const LH_LOG_MAX = 8000;
// Song voting (follows the switch in Show tools once paired; the owner can say no here). Same timings as the Light-O-Rama Relay.
const LH_VOTE_MIN_SONG = 60;      // shorter songs get no ballot
const LH_VOTE_OPEN_LEFT = 30;     // a ballot opens only with more than this many seconds left
const LH_VOTE_CLAIM_LEFT = 20;    // ask for the winner this close to the end
const LH_VOTE_OPEN_RETRY = 15;
const LH_VOTE_RESULT_RETRY = 10;
const LH_VOTE_CATALOG_SECONDS = 600;
const LH_VOTE_MAX_ITEMS = 500;
const LH_VOTE_TIMEOUT = 4;
const LH_VOTE_CHAIN_SECONDS = 600; // an intro that never starts ends its round after this long

/* ---------- Paths, files, log ---------- */

function lh_media_dir()
{
    $env = getenv('FPP_MEDIA_DIR');
    // <media>/plugins/<repoName>/lib -> <media>
    return $env ? rtrim($env, '/') : dirname(__DIR__, 3);
}

/** FPP's log folder, found the way FPP finds it: the LOGDIR it exports, then its settings, then <media>/logs. */
function lh_log_dir()
{
    $env = getenv('LOGDIR');
    if ($env) {
        return rtrim($env, '/');
    }
    if (!empty($GLOBALS['settings']['logDirectory'])) {
        return rtrim($GLOBALS['settings']['logDirectory'], '/');
    }
    return lh_media_dir() . '/logs';
}

function lh_log_file()
{
    return lh_log_dir() . '/plugin-' . LH_REPO . '.log';
}

/**
 * Never creates the folder. Only fpp_install.sh and start.sh (as root) do, so a poller or a page
 * that outlives an uninstall cannot bring the folder back.
 */
function lh_data_dir()
{
    return lh_media_dir() . '/plugindata/' . LH_REPO;
}

/**
 * status.json is rewritten every few seconds around the clock, which wears out an SD card, and it
 * means nothing after a reboot. So it lives in RAM (/dev/shm) when that folder is there, and in the
 * data folder when it is not. LIGHTHUNT_SHM_DIR is for tests.
 */
function lh_status_path()
{
    $shm = getenv('LIGHTHUNT_SHM_DIR') ?: '/dev/shm';
    return is_dir($shm) && is_writable($shm) ? rtrim($shm, '/') . '/' . LH_REPO . '-status.json' : lh_data_dir() . '/status.json';
}

function lh_file($name)
{
    if (in_array($name, array('matrix-lease.json','matrix-live.json','support.json','audio-live.json','round.json','lights-live.json'), true)) return lh_status_path() . '.' . $name;
    return $name === 'status.json' ? lh_status_path() : lh_data_dir() . '/' . $name;
}

/** The one runtime log FPP rotates. Never write the pairing key here. */
function lh_log($message)
{
    @file_put_contents(lh_log_file(), gmdate('Y-m-d H:i:s') . ' UTC ' . $message . "\n", FILE_APPEND);
}

function lh_read_json($name)
{
    $raw = @file_get_contents(lh_file($name));
    $data = $raw === false ? null : json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    return is_array($data) ? $data : null;
}

/** Write through a temp file so a reader never sees half a file. */
function lh_write_json($name, $data, $mode = 0600)
{
    $path = lh_file($name);
    $tmp = $path . '.' . getmypid() . '.tmp';
    $old = umask(0077);
    // A name FPP gave us in Latin-1 must not turn the whole file into nothing.
    $body = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    $ok = $body !== false && @file_put_contents($tmp, $body) === strlen($body);
    umask($old);
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** Shown when the player cannot save Light Hunt's files, at the start of pairing and when it finishes. */
function lh_cant_save_message()
{
    return 'This player can\'t save Light Hunt\'s files. In FPP, open Status/Control, press Restart FPPD, then try again.';
}

/** One change at a time to the sign and the shout-out lights: a web request, the renderer and the poller are three processes. */
function lh_sign_locked($fn)
{
    $lock = @fopen(lh_file('matrix.lock'), 'c');
    if (!$lock) return array('error'=>lh_cant_save_message());
    try {
        if (!flock($lock, LOCK_EX)) return array('error'=>'The sign settings are busy.');
        return $fn();
    } finally {
        fclose($lock);
    }
}

/** Developers can point the plugin at a local Light Hunt server with the LIGHTHUNT_BASE_URL environment variable. */
function lh_base_url()
{
    $env = getenv('LIGHTHUNT_BASE_URL');
    return $env ? rtrim($env, '/') : 'https://lightshunt.com';
}

function lh_fpp_url()
{
    $env = getenv('LIGHTHUNT_FPP_URL');
    return $env ? rtrim($env, '/') : 'http://127.0.0.1';
}

/* ---------- HTTP ---------- */

/**
 * Returns ['code' => int (0 = network failure), 'json' => array|null, 'retryAfter' => int|null,
 * 'errno' => curl error number (0 when curl succeeded), 'error' => curl error text,
 * 'serverTime' => the server's Date header as a Unix time, or null].
 */
function lh_http($method, $url, $headers = array(), $body = null, $timeout = 5)
{
    $retry = null;
    $serverTime = null;
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'LightHuntFPP/' . LH_VERSION,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$retry, &$serverTime) {
            if (stripos($line, 'retry-after:') === 0) {
                $retry = (int) trim(substr($line, 12));
            } elseif (stripos($line, 'date:') === 0) {
                $t = strtotime(trim(substr($line, 5)));
                $serverTime = $t === false ? null : $t;
            }
            return strlen($line);
        },
    ));
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    // No curl_close: it does nothing since PHP 8.0 and is deprecated in 8.5. The handle closes itself.
    if ($raw === false) {
        return array('code' => 0, 'json' => null, 'retryAfter' => null, 'errno' => $errno, 'error' => $error, 'serverTime' => $serverTime);
    }
    // FPP can hand back a Latin-1 file name; substitute it instead of dropping the whole answer.
    $json = json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    return array('code' => $code, 'body' => $raw, 'json' => is_array($json) ? $json : null, 'retryAfter' => $retry, 'errno' => 0, 'error' => '', 'serverTime' => $serverTime);
}

/**
 * Why a Light Hunt request failed, as a short key the status file can hold: 'tls' (certificate or
 * secure handshake, almost always a wrong clock on the player), 'network', or 'http_<code>'.
 */
function lh_reason_key($r)
{
    if ($r['code'] === 0) {
        $errno = isset($r['errno']) ? (int) $r['errno'] : 0;
        return in_array($errno, array(35, 51, 60), true) ? 'tls' : 'network';
    }
    // Light Hunt never answers a 200 that way, so something else did (a proxy, a captive portal, a filter).
    return (int) $r['code'] === 200 ? 'bad_reply' : 'http_' . (int) $r['code'];
}

/** The sentence for a reason key. $now is the player's clock, shown so the owner can spot a wrong date. */
function lh_reason_text($key, $now)
{
    if ($key === 'tls') {
        return 'Secure connection to Light Hunt failed. Check this player\'s date and time (it says ' . date('D j M Y, H:i T', $now) . ').';
    }
    if ($key === 'network') {
        return 'Could not reach Light Hunt. Check this device has internet access.';
    }
    if ($key === 'bad_reply') {
        return 'Something other than Light Hunt answered. Check this network for a proxy, a login page or a filter.';
    }
    if ($key === 'cloned') {
        return 'This looks like a copy of another player\'s SD card. Unpair and pair this player again.';
    }
    if ($key === 'remote') {
        return 'This player is a multisync remote. Pair the master player instead.';
    }
    if ($key === 'stats_unknown') {
        return 'Light Hunt can\'t count this show without showing it right now, so no songs are sent. It starts by itself.';
    }
    if ($key === 'stats_not_counted') {
        return 'Light Hunt isn\'t counting this show yet. Either counting hasn\'t opened, or your show is opted out in Show tools on lightshunt.com.';
    }
    if (strpos((string) $key, 'http_') === 0) {
        return 'Light Hunt answered with an error (HTTP ' . (int) substr($key, 5) . ').';
    }
    return null;
}

/**
 * A code's expiry on this player's clock. Light Hunt's expiresAt is on Light Hunt's clock, so a
 * player whose clock is off would see every new code as already expired (or never expiring). Measure
 * the code's lifetime on Light Hunt's clock (expiresAt minus its Date header) and add it to our now.
 */
function lh_local_deadline($expiresAt, $serverTime, $now)
{
    $expires = strtotime((string) $expiresAt);
    if ($expires === false) {
        return $now + 600; // codes live 10 minutes
    }
    return $now + ($expires - ($serverTime === null ? $now : $serverTime));
}

/** When a pending pairing runs out, on this player's clock. */
function lh_pending_deadline($pending)
{
    if (isset($pending['deadline'])) {
        return (int) $pending['deadline'];
    }
    $t = isset($pending['expiresAt']) ? strtotime($pending['expiresAt']) : false;
    return $t === false ? 0 : $t;
}

/** A warning when this player's clock differs from Light Hunt's by more than 5 minutes, else null. */
function lh_clock_warning($serverTime, $now)
{
    if ($serverTime === null || abs($serverTime - $now) <= 300) {
        return null;
    }
    $minutes = (int) round(abs($serverTime - $now) / 60);
    return 'This player\'s clock is about ' . $minutes . ' minutes ' . ($now > $serverTime ? 'ahead of' : 'behind')
        . ' Light Hunt\'s (it says ' . date('D j M Y, H:i T', $now) . '). Check this player\'s date and time.';
}

/** Light Hunt POST with a JSON body. */
function lh_post_json($path, $payload, $key = null)
{
    $headers = array('Content-Type: application/json');
    if ($key) {
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    return lh_http('POST', lh_base_url() . $path, $headers, is_string($payload) ? $payload : json_encode($payload), 8);
}

/* ---------- Feedback: sent only when the owner presses Send ---------- */

/** Characters, not bytes. */
function lh_text_length($text)
{
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : (int) preg_match_all('/./su', $text);
}

/** Removes what a log line could use to identify the owner: pairing keys, home folder names, IPv4 addresses. Idempotent. */
function lh_redact_log($text)
{
    $text = preg_replace('/lhr_[A-Za-z0-9_-]+/', '<key>', (string) $text);
    $text = preg_replace('#/home/[^/\s]+#', '/home/<user>', $text);
    $text = preg_replace('#([A-Za-z]:[\\\\/]Users[\\\\/])[^\\\\/\s]+#i', '$1<user>', $text);
    return preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '<ip>', $text);
}

/** The last lines of a log file as one string, or null when it is missing, unreadable (the web user may not own it) or empty. */
function lh_log_tail($path, $lines = LH_LOG_LINES)
{
    $size = is_file($path) && is_readable($path) ? @filesize($path) : false;
    $fh = $size === false ? false : @fopen($path, 'r');
    if (!$fh) {
        return null;
    }
    $cut = $size > 65536;
    if ($cut) {
        fseek($fh, -65536, SEEK_END);
    }
    $raw = stream_get_contents($fh);
    fclose($fh);
    $all = $raw === false ? array() : preg_split('/\r?\n/', rtrim($raw));
    if ($cut) {
        array_shift($all); // the first line may be cut in half
    }
    $all = array_slice($all, -$lines);
    $text = implode("\n", $all);
    return trim($text) === '' ? null : $text;
}

/** What this player knows about itself. Only the owner's Send button ever puts it on the wire. */
function lh_feedback_context()
{
    $status = lh_read_json('status.json');
    $fpp = lh_fpp_status();
    $ctx = array('pluginVersion' => LH_VERSION, 'phpVersion' => PHP_VERSION, 'paired' => (bool) lh_config());
    if ($fpp) {
        $ctx['fppVersion'] = isset($fpp['version']) ? $fpp['version'] : null;
        $ctx['fppBranch'] = isset($fpp['branch']) ? $fpp['branch'] : null;
    }
    if ($status) {
        $ctx['lastResult'] = isset($status['result']) ? $status['result'] : null;
        $ctx['lastReason'] = isset($status['reason']) ? $status['reason'] : null;
        $ctx['lastReportAt'] = !empty($status['lastReportAt']) ? gmdate('c', (int) $status['lastReportAt']) : null;
    }
    $tail = lh_log_tail(lh_log_file());
    if ($tail !== null) {
        $ctx['log'] = $tail;
    }
    return $ctx;
}

/**
 * The body for POST /api/feedback/report. Pure. Only the keys Light Hunt accepts for source "fpp" get through,
 * values are clipped, and the log (only when $includeLog) is redacted again and cut to its last 8000 characters.
 * The pairing key is never part of it: it travels as the Authorization header.
 */
function lh_build_feedback($message, $email, $context, $includeLog)
{
    $ctx = array();
    foreach (array('pluginVersion', 'fppVersion', 'fppBranch', 'phpVersion', 'lastResult', 'lastReason', 'lastReportAt', 'paired') as $k) {
        if (!isset($context[$k]) || $context[$k] === '') {
            continue;
        }
        $ctx[$k] = (is_bool($context[$k]) || is_int($context[$k])) ? $context[$k] : lh_clip($context[$k]);
    }
    if ($includeLog && isset($context['log']) && is_string($context['log'])) {
        $log = lh_redact_log($context['log']);
        if (strlen($log) > LH_LOG_MAX) {
            $log = preg_replace('/^[^\n]*\n/', '', substr($log, -LH_LOG_MAX), 1); // drop the cut-off first line
        }
        if (trim($log) !== '') {
            $ctx['log'] = $log;
        }
    }
    $out = array('source' => 'fpp', 'message' => lh_clip(trim((string) $message), LH_FEEDBACK_MAX));
    $email = trim((string) $email);
    if ($email !== '') {
        $out['email'] = lh_clip($email, 254);
    }
    $out['context'] = $ctx;
    return $out;
}

/** The owner-facing result of a /api/feedback/report call. */
function lh_feedback_result($r)
{
    if ($r['code'] === 200) {
        return array('ok' => true);
    }
    if ($r['code'] === 429) {
        return array('ok' => false, 'reason' => 'Too many reports, try again later.');
    }
    if (isset($r['json']['code']) && $r['json']['code'] === 'invalid_email') {
        return array('ok' => false, 'reason' => 'Light Hunt did not accept that email address.');
    }
    return array('ok' => false, 'reason' => lh_reason_text(lh_reason_key($r), time()));
}

/* ---------- Falcon Player ---------- */

/** FPP's local status, or null when fppd is not answering. */
function lh_fpp_status()
{
    $r = lh_http('GET', lh_fpp_url() . '/api/fppd/status', array(), null, 3);
    return $r['code'] === 200 ? $r['json'] : null;
}

/**
 * FPP's hardware id for this player (the Pi's serial, say), from /api/fppd/status "uuid". FPP says
 * "Unknown" when it cannot find one; that is no id at all.
 */
function lh_fpp_uuid($st)
{
    $u = isset($st['uuid']) && is_string($st['uuid']) ? trim($st['uuid']) : '';
    return ($u === '' || strtolower($u) === 'unknown') ? null : $u;
}

/**
 * A player id that Falcon Player itself changed, and no copied card. FPP 10.5 gives a new id to a few boards that are not
 * Raspberry Pis: ones that still carried an id shipped inside an FPP image, or whose serial chip it can now read
 * (scripts/get_uuid). Those ids start with M4-, and the new one with M4- or M5-. A Pi's id starts with M1- or M3- and never
 * changes, so a copied card on a Pi is still caught. Once per pairing: 'uuidWas' is the note that it happened. Pure.
 */
function lh_uuid_moved($cfg, $uuid, $fpp)
{
    return empty($cfg['uuidWas']) && strpos((string) ($cfg['uuid'] ?? ''), 'M4-') === 0 && preg_match('/^M[45]-/', (string) $uuid) === 1
        && preg_match('/^v?(\d+)\.(\d+)/', (string) ($fpp['version'] ?? ''), $v) === 1 && ($v[1] > 10 || ($v[1] == 10 && $v[2] >= 5));
}

/** True when FPP is a multisync remote: it plays what the master tells it to, so the master is the one to pair. */
function lh_fpp_is_remote($st)
{
    return isset($st['mode_name']) && is_string($st['mode_name']) && strtolower(trim($st['mode_name'])) === 'remote';
}

/**
 * Title and artist tags of an audio file, through FPP's own media endpoint. Empty strings when the file
 * has none. Null when FPP gave no real answer (a timeout or a 5xx while ffprobe is busy), so the caller
 * tries again later instead of remembering "no tags". A 200 and a 404 are real answers.
 */
function lh_fpp_tags($file)
{
    $r = lh_http('GET', lh_fpp_url() . '/api/media/' . rawurlencode($file) . '/meta', array(), null, 5);
    if ($r['code'] !== 200 && $r['code'] !== 404) {
        return null;
    }
    $tags = ($r['code'] === 200 && isset($r['json']['format']['tags']) && is_array($r['json']['format']['tags']))
        ? array_change_key_case($r['json']['format']['tags'], CASE_LOWER) : array();
    return array(
        'title' => isset($tags['title']) ? trim((string) $tags['title']) : '',
        'artist' => isset($tags['artist']) ? trim((string) $tags['artist']) : '',
    );
}

/**
 * A playlist's entries through FPP's own API. Null when FPP can't say. Merged, sub-playlists are spelled out
 * (for Up next); unmerged, the entries are as saved, so their positions are the ones FPP's commands count.
 */
function lh_fpp_playlist($name, $merge = true)
{
    $r = lh_http('GET', lh_fpp_url() . '/api/playlist/' . rawurlencode($name) . ($merge ? '?mergeSubs=1' : ''), array(), null, 5);
    return $r['code'] === 200 && is_array($r['json']) ? $r['json'] : null;
}

/**
 * Sanitizes a vote-only playlist name: '' for none, trimmed non-empty string if safe, or null if invalid.
 * Rejects control characters, path separators, traversal segments, and Light Hunt's own internal playlists. Pure.
 */
function lh_vote_only_playlist_clean($name)
{
    if (!is_string($name)) {
        return null;
    }
    $s = trim($name);
    if ($s === '') {
        return '';
    }
    if (strlen($s) > 200 || preg_match('/[\x00-\x1F\x7F]/', $s) === 1
        || strpos($s, '/') !== false || strpos($s, '\\') !== false || strpos($s, '..') !== false || $s === '.') {
        return null;
    }
    if (strpos($s, LH_SHOUT_PREFIX) === 0 || $s === LH_SKIP_LIST) {
        return null;
    }
    return $s;
}

/** The optional vote-only playlist name from voting.json, or '' when none is set. */
function lh_vote_only_playlist()
{
    $raw = lh_read_json('voting.json')['voteOnlyPlaylist'] ?? '';
    $clean = lh_vote_only_playlist_clean($raw);
    return $clean !== null ? $clean : '';
}

/** FPP's playlist names from /api/playlists, sanitized and sorted. Empty array when FPP cannot answer. */
function lh_fpp_playlists($http = null)
{
    $r = $http !== null
        ? call_user_func($http, 'GET', lh_fpp_url() . '/api/playlists')
        : lh_http('GET', lh_fpp_url() . '/api/playlists', array(), null, 3);
    if (!is_array($r) || (int) ($r['code'] ?? 0) !== 200 || !is_array($r['json'] ?? null)) {
        return array();
    }
    $names = array();
    foreach ($r['json'] as $entry) {
        $clean = lh_vote_only_playlist_clean($entry);
        if ($clean !== null && $clean !== '') {
            $names[$clean] = true;
        }
    }
    $list = array_map('strval', array_keys($names));
    sort($list, SORT_NATURAL | SORT_FLAG_CASE);
    return $list;
}

/**
 * Plays entry $position (1-based, counted across lead-in, main and lead-out), or $position to $last, of $playlist once, after the
 * current item finishes, then FPP goes back to where it was. FPP's "Insert Playlist After Current" command,
 * the same on FPP 8, 9 and 10. It never cuts off what is playing. False only when FPP refused it. No answer
 * (code 0) is not a refusal: FPP may have taken the command, and sending another item would push this one out
 * of FPP's one insert slot. So it counts as queued, and what plays next settles it.
 */
function lh_fpp_insert_next($playlist, $position, $last = null)
{
    $body = json_encode(array('command' => 'Insert Playlist After Current', 'args' => array((string) $playlist, (string) $position, (string) ($last ?? $position), 'false')));
    $r = lh_http('POST', lh_fpp_url() . '/api/command', array('Content-Type: application/json'), $body, 5);
    // No answer means FPP may have taken it. A connection FPP refused (curl 7) never reached it.
    return $r['code'] === 200 || ($r['code'] === 0 && $r['errno'] !== 7);
}

/**
 * True when FPP shuffles the playlist, so FPP picks the next song itself. FPP 10 puts `random` in its
 * status; FPP 7, 8 and 9 have it only in the playlist file (0 off, 1 shuffle once, 2 every loop). Pure.
 */
function lh_shuffled($st, $playlist)
{
    foreach (array($st, $playlist) as $doc) {
        if (is_array($doc) && !empty($doc['random']) && (int) $doc['random'] > 0) {
            return true;
        }
    }
    return false;
}

/**
 * The next songs FPP will play, from its status and the running playlist. Pure, so it is tested with recorded JSON.
 * Returns up to LH_MAX_NEXT items of ['name' => sequence file, 'mediaFilename' => audio file] (either may be missing).
 * Empty when the playlist is shuffled (FPP picks the next song live), or the position doesn't fit the playlist.
 * index in the status is 1-based across lead-in, main and lead-out; a repeating playlist loops its main section.
 */
function lh_next_items($st, $playlist)
{
    if (!is_array($st) || !is_array($playlist)) {
        return array();
    }
    if (lh_shuffled($st, $playlist)) {
        return array();
    }
    $sections = array();
    foreach (array('leadIn', 'mainPlaylist', 'leadOut') as $k) {
        $sections[$k] = isset($playlist[$k]) && is_array($playlist[$k]) ? array_values($playlist[$k]) : array();
    }
    $lead = count($sections['leadIn']);
    $main = count($sections['mainPlaylist']);
    $all = array_merge($sections['leadIn'], $sections['mainPlaylist'], $sections['leadOut']);
    $total = count($all);
    $pos = isset($st['current_playlist']['index']) ? (int) $st['current_playlist']['index'] : 0;
    $count = isset($st['current_playlist']['count']) ? (int) $st['current_playlist']['count'] : 0;
    if ($pos < 1 || $pos > $total || ($count > 0 && $count !== $total)) {
        return array();
    }
    $repeat = !empty($st['repeat_mode']) && (string) $st['repeat_mode'] !== '0';

    $items = array();
    $i = $pos; // 0-based index of the entry after the current one
    for ($steps = 0; $steps < 2 * $total && count($items) < LH_MAX_NEXT; $steps++) {
        if ($repeat && $main > 0 && $pos <= $lead + $main && $i === $lead + $main) {
            $i = $lead; // a repeating playlist goes back to the top of its main section, not into the lead-out
        }
        if ($i >= $total) {
            break;
        }
        $e = $all[$i++];
        $type = isset($e['type']) ? (string) $e['type'] : '';
        if (!in_array($type, array('both', 'sequence', 'media'), true)) {
            continue; // pauses, commands, scripts and the like are not songs
        }
        $item = array();
        if ($type !== 'media' && !empty($e['sequenceName'])) {
            $item['name'] = lh_clip($e['sequenceName']);
        }
        if ($type !== 'sequence' && !empty($e['mediaName'])) {
            $item['mediaFilename'] = lh_clip($e['mediaName']);
        }
        if ($item) {
            $items[] = $item;
        }
    }
    return $items;
}

function lh_clip($value, $max = 200)
{
    $value = (string) $value;
    if (preg_match('/^.{0,' . (int) $max . '}/su', $value, $m)) {
        return $m[0];
    }
    return substr($value, 0, (int) $max); // not valid UTF-8; the server strips what it cannot read
}

function lh_seconds($value)
{
    return (is_string($value) || is_int($value)) && ctype_digit((string) $value) ? (int) $value : null;
}

/**
 * Maps FPP's /api/fppd/status to the report Light Hunt expects. Pure, so it is tested with recorded JSON.
 * $tags is ['title' => ..., 'artist' => ...] from the media file, or null.
 *
 * playing  = a playlist is running and the current item is a sequence (.fseq) or a media file
 * between  = paused, stopping, or running an item that is not a song (a script, a pause, a command)
 * off      = idle, stopped, testing, or only background audio
 */
function lh_build_report($st, $tags = null)
{
    $statusName = strtolower(trim((string) (isset($st['status_name']) ? $st['status_name'] : '')));
    $seq = trim((string) (isset($st['current_sequence']) ? $st['current_sequence'] : ''));
    $song = trim((string) (isset($st['current_song']) ? $st['current_song'] : ''));
    $isSequence = $seq !== '' && preg_match('/\.fseq$/i', $seq) === 1;

    $running = array('playing', 'playing media', 'stopping gracefully', 'stopping gracefully after loop');
    if (in_array($statusName, $running, true)) {
        $state = ($isSequence || $song !== '') ? 'playing' : 'between';
    } elseif (in_array($statusName, array('paused', 'stopping now'), true)) {
        $state = 'between';
    } else {
        $state = 'off';
    }

    $report = array('source' => 'fpp', 'state' => $state);
    if ($state === 'playing') {
        if ($isSequence) {
            $report['name'] = lh_clip($seq);
        }
        if ($song !== '') {
            $report['mediaFilename'] = lh_clip($song);
        }
        if ($tags && $tags['title'] !== '') {
            $report['mediaTitle'] = lh_clip($tags['title']);
            if ($tags['artist'] !== '') {
                $report['mediaArtist'] = lh_clip($tags['artist']);
            }
        }
        $played = lh_seconds(isset($st['seconds_played']) ? $st['seconds_played'] : null);
        $left = lh_seconds(isset($st['seconds_remaining']) ? $st['seconds_remaining'] : null);
        if ($left !== null) {
            $report['remaining'] = $left;
            if ($played !== null && $played + $left > 0) {
                $report['duration'] = $played + $left;
            }
        }
    }
    $playlist = isset($st['current_playlist']['playlist']) ? trim((string) $st['current_playlist']['playlist']) : '';
    if ($state !== 'off' && $playlist !== '') {
        $report['showName'] = lh_clip($playlist);
    }
    $report['relayVersion'] = LH_VERSION;
    // Show tools needs it to tell Falcon Player 7 from 8 and later: phone audio does not work on 7.
    if (is_string($st['version'] ?? null) && trim($st['version']) !== '') {
        $report['fppVersion'] = lh_clip(trim($st['version']), 40);
    }
    return $report;
}

/** What makes two reports "the same song": a heartbeat resends, a change sends at once. */
function lh_signature($report)
{
    $parts = array();
    foreach (array('state', 'name', 'mediaFilename') as $k) {
        $parts[] = isset($report[$k]) ? $report[$k] : '';
    }
    return implode('|', $parts);
}

function lh_encode_report($report)
{
    return json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/* ---------- Config and status files ---------- */

/** The pairing: ['key' => 'lhr_...', 'displayId' => int, 'displayName' => string, 'pairedAt' => iso]. Mode 0600. */
function lh_config()
{
    $c = lh_read_json('config.json');
    return ($c && isset($c['key']) && is_string($c['key']) && preg_match(LH_KEY_RE, $c['key'])) ? $c : null;
}

/**
 * What the settings page shows. Written by the daemon; holds no secrets. $now is the wall clock (shown
 * to the owner); $mono is the monotonic clock the rewrite interval is counted on.
 */
function lh_write_status_if_needed(&$S, $now, $doc, $mono = null)
{
    $mono = $mono === null ? $now : $mono;
    $doc['version'] = LH_VERSION;
    $doc['pid'] = getmypid();
    $body = json_encode($doc, JSON_INVALID_UTF8_SUBSTITUTE);
    // systemd-logind deletes a user's /dev/shm files when that user's last login session ends (RemoveIPC,
    // on by default), so an owner logging out of SSH as fpp takes the file with it. Write it again then.
    if ($body === $S['lastStatusBody'] && $mono - $S['lastStatusAt'] < 60 && is_file(lh_file('status.json'))) {
        return;
    }
    $doc['updatedAt'] = $now;
    $doc['statusAt'] = microtime(true);
    lh_write_json('status.json', $doc, 0644);
    $S['lastStatusBody'] = $body;
    $S['lastStatusAt'] = $mono;
}

/* ---------- The poll loop, one tick at a time ---------- */

function lh_new_state()
{
    return array(
        'key' => null, 'sig' => null, 'sentAt' => 0, 'nextTry' => 0, 'fails' => 0, 'rejected' => null,
        'tagCache' => array(), 'tagRetry' => array(), 'lastOk' => null, 'lastReportAt' => null, 'viewers' => null,
        'lastStatusBody' => null, 'lastStatusAt' => 0, 'badSig' => null, 'reason' => null,
        'lastPlayed' => null, 'dropSeen' => false, 'restartPending' => false, 'notice' => null, 'lastError' => null,
        'playlistName' => null, 'playlistAt' => 0, 'playlist' => null, 'sweptAt' => null,
        'audience' => null, 'currentTitle' => null, 'intermission' => false,
        'votingFlag' => 'off', 'vote' => lh_vote_state(), 'look' => null, 'lookBefore' => null, 'echo' => false,
        'statsOnly' => false,
        'statsKnown' => false, // Light Hunt has answered that it counts this show without showing it
        'statsCounted' => true, // false when it answered that nothing is being counted
    );
}

/** Seconds to wait after the $fails-th failure in a row: LH_BACKOFF, spread by +/-20% so many players do not retry in step. $rand is 0..1. */
function lh_backoff($fails, $rand = null)
{
    $base = LH_BACKOFF[min(max((int) $fails, 1), count(LH_BACKOFF)) - 1];
    $rand = $rand === null ? mt_rand() / mt_getrandmax() : $rand;
    return max(1, (int) round($base * (0.8 + 0.4 * $rand)));
}

/** Retry-After as seconds: at least 2, at most 10 minutes. A server (or a proxy) cannot park the poller for hours. */
function lh_retry_after($value)
{
    return min(LH_RETRY_AFTER_MAX, max(2, (int) $value));
}

/**
 * One pass. $io supplies 'status' => fn(): array|null, 'tags' => fn(string): array|null, 'post' => fn(key, json): http result,
 * and optionally 'rand' => fn(): float 0..1 for the backoff spread.
 * $now is the wall clock. $mono is a monotonic clock in seconds (the poller passes hrtime): every interval
 * is counted on it, because a Pi with no clock chip steps its wall clock when NTP first answers. Tests may omit it.
 * Never throws and never blocks longer than the HTTP timeouts, so a bad network cannot stall anything else.
 */
function lh_tick(&$S, $now, $io, $mono = null)
{
    $mono = $mono === null ? $now : $mono;
    lh_shout_sweep($S, $mono);
    $cfg = lh_config();
    if (!$cfg) {
        $S['sig'] = null;
        return lh_write_status_if_needed($S, $now, array('result' => 'unpaired'), $mono);
    }
    if ($cfg['key'] === $S['rejected']) {
        return lh_write_status_if_needed($S, $now, array('result' => 'revoked'), $mono);
    }

    $fpp = call_user_func($io['status']);
    if ($fpp === null) {
        // Nothing to say while fppd is down. Light Hunt shows the setlist after 60 seconds.
        return lh_write_status_if_needed($S, $now, array('result' => 'fpp_unreachable'), $mono);
    }

    // Two reasons to stay quiet. Each says so once in the log, and says hello again the moment it clears.
    $uuid = lh_fpp_uuid($fpp);
    if ($uuid !== null && !empty($cfg['uuid']) && $cfg['uuid'] !== $uuid && lh_uuid_moved($cfg, $uuid, $fpp)) {
        $fresh = lh_config();
        $moved = array('uuid' => $uuid, 'uuidWas' => $cfg['uuid']) + (array) $fresh;
        if ($fresh && $fresh['key'] === $cfg['key'] && lh_write_json('config.json', $moved)) {
            lh_log('Falcon Player gave this player a new hardware id, as FPP 10.5 does on some boards. Saved, and sending goes on.');
            $cfg = $moved;
        }
    }
    $notice = null;
    if (lh_fpp_is_remote($fpp)) {
        $notice = 'remote';
    } elseif ($uuid !== null && !empty($cfg['uuid']) && $cfg['uuid'] !== $uuid) {
        $notice = 'cloned';
    }
    if ($notice !== null) {
        if ($S['notice'] !== $notice) {
            lh_log($notice === 'remote'
                ? 'This player is a multisync remote, so it sends nothing. Pair the master player instead.'
                : 'This player\'s hardware id differs from the one it was paired with: the SD card looks like a copy of another player\'s. Sending stopped. Unpair and pair again.');
        }
        $S['notice'] = $notice;
        $S['sig'] = null;
        return lh_write_status_if_needed($S, $now, array('result' => $notice, 'reason' => $notice), $mono);
    }
    $S['notice'] = null;
    if ($uuid !== null && empty($cfg['uuid'])) {
        // Paired before 0.4.1, or the pairing could not read the id: pin the first one this player shows.
        $fresh = lh_config();
        if ($fresh && $fresh['key'] === $cfg['key']) {
            $fresh['uuid'] = $uuid;
            lh_write_json('config.json', $fresh);
        }
    }

    $report = lh_build_report($fpp);
    // Falcon Player issue 3271 (reported on 10.5 and 10.6, the same code is in 10.2): for up to a second after an inserted
    // song ends, the status can name the song from before it once more, at 0:00. One such look is left out whole, as if the
    // poller had looked a second later. Otherwise visitors see the old song for 5 seconds, and "don't repeat a picked song"
    // takes it for a restart. A real restart still shows at the next look, a second on, and counts then.
    $look = lh_signature($report);
    if ($look !== $S['look']) {
        if (!$S['echo'] && $look === $S['lookBefore'] && $report['state'] === 'playing' && strpos((string) $S['look'], 'playing|') === 0
            && lh_seconds($fpp['seconds_played'] ?? null) === 0) {
            $S['echo'] = true;
            $S['dropSeen'] = $look === $S['sig']; // the song told last, after a clip: if it really plays again, this was the first of the two looks a restart needs
            return null;
        }
        $S['lookBefore'] = $S['look'];
        $S['look'] = $look;
    }
    $S['echo'] = false;
    if ($cfg['key'] !== $S['key']) {
        // A new pairing: say hello right away.
        $S['key'] = $cfg['key'];
        $S['show'] = null;
        @unlink(lh_file('support.json'));
        $S['sig'] = null;
        $S['fails'] = 0;
        $S['nextTry'] = 0;
        lh_vote_forget($S['vote']);
        lh_handoff_restore($S['vote'], $cfg, $fpp, $mono);
        lh_round_restore($S['vote'], $mono);
    }
    $statsOnly = lh_stats_only();
    if ($statsOnly !== $S['statsOnly']) {
        $S['statsOnly'] = $statsOnly;
        $S['statsKnown'] = false;
        $S['statsCounted'] = true;
        $S['nextTry'] = 0;
        $S['sig'] = null; // tell Light Hunt at once, either way
    }
    if ($statsOnly) {
        // No voting: drop the round, the waiting intro and anything owed, before the follow below can queue a song.
        $pair = $S['vote']['pair'];
        lh_handoff_clear($S['vote']);
        $S['vote'] = lh_vote_state();
        $S['vote']['pair'] = $pair; // kept, so voting works again if the owner switches back
        $S['votingFlag'] = 'off';
    }
    lh_handoff_expire($S['vote'], $report, $mono);

    // A winner's intro can be a few seconds long, so queue the song behind it before anything slow: the tags, the
    // report and the owed results below can each hold this tick for seconds. File names are enough, no tags needed.
    $followed = $S['vote']['chain'] !== null;
    if ($followed) {
        lh_vote_follow($S, $fpp, $report, $io, $mono);
    }
    $sig = lh_signature($report);
    // The same song twice in a row, or one song on a loop, keeps its signature. Its clock jumping back is the restart.
    $played = lh_seconds(isset($fpp['seconds_played']) ? $fpp['seconds_played'] : null);
    // Right after an inserted song is queued, FPP 7, 8 and 9 show the finished song at 0:00 for a fraction of a
    // second. So a drop counts only when two polls in a row show it, and the first one sends nothing at all
    // (not even a heartbeat): otherwise visitors would see the old song start over until the next poll.
    $drop = $played !== null && $S['lastPlayed'] !== null && $played < $S['lastPlayed'] - LH_RESTART_DROP && $sig === $S['sig'];
    $hold = $drop && !$S['dropSeen'];
    if ($drop && !$hold) {
        $S['restartPending'] = true;
    }
    $S['dropSeen'] = $hold;
    $clip = lh_shout_is_clip($report); // not a song: visitors keep seeing the last one for the few seconds it takes
    if (!$hold && !$clip) {
        $S['lastPlayed'] = $played; // while a drop waits for its second poll, compare against the clock from before it
    }
    $due = !$hold && !$clip && ($sig !== $S['sig'] || $S['restartPending'] || $mono - $S['sentAt'] >= LH_HEARTBEAT_SECONDS) && $mono >= $S['nextTry'];
    if ($report['state'] === 'playing' && isset($report['mediaFilename'])) {
        // Tags are read once per file, when it is first about to be reported. Only a real answer is
        // remembered; a timeout or 5xx from FPP is tried again after a minute. A show that is only counted waits for
        // the song to start again: a new name halfway through would count it twice.
        $file = $report['mediaFilename'];
        $starting = !$statsOnly || $sig !== $S['sig'] || $S['restartPending'];
        if (!isset($S['tagCache'][$file]) && $due && $starting && (!isset($S['tagRetry'][$file]) || $mono >= $S['tagRetry'][$file])) {
            if (count($S['tagCache']) + count($S['tagRetry']) >= 100) {
                $S['tagCache'] = array();
                $S['tagRetry'] = array();
            }
            $tags = call_user_func($io['tags'], $file);
            if ($tags === null) {
                $S['tagRetry'][$file] = $mono + LH_TAG_RETRY_SECONDS;
            } else {
                $S['tagCache'][$file] = $tags;
                unset($S['tagRetry'][$file]);
            }
        }
        if (isset($S['tagCache'][$file])) {
            $report = lh_build_report($fpp, $S['tagCache'][$file]);
        }
    }

    if (isset($io['vote'], $io['playlistRaw'], $io['command'])) {
        lh_skip_follow($S, $fpp, $report, $io, $mono); // before Up next, which leaves out what will be skipped
        $due = $due && !lh_skip_waiting($S);
    }
    // Up next: the following songs in the running playlist, read from FPP at most once a minute.
    if (!$statsOnly && isset($io['playlist']) && $report['state'] !== 'off' && isset($report['showName'])) {
        $name = $report['showName'];
        if ($S['playlistName'] !== $name || $now - $S['playlistAt'] >= LH_PLAYLIST_SECONDS) {
            $S['playlist'] = call_user_func($io['playlist'], $name);
            $S['playlistName'] = $name;
            $S['playlistAt'] = $now;
        }
        $next = lh_skip_next($S, $fpp, lh_next_items($fpp, $S['playlist']));
        foreach ($next as $k => $item) {
            if (!isset($item['mediaFilename'])) {
                continue;
            }
            $file = $item['mediaFilename'];
            if (!isset($S['tagCache'][$file]) && $due) {
                if (count($S['tagCache']) >= 100) {
                    $S['tagCache'] = array();
                }
                $S['tagCache'][$file] = call_user_func($io['tags'], $file);
            }
            $tags = isset($S['tagCache'][$file]) ? $S['tagCache'][$file] : null;
            if ($tags && $tags['title'] !== '') {
                $next[$k]['mediaTitle'] = lh_clip($tags['title']);
                if ($tags['artist'] !== '') {
                    $next[$k]['mediaArtist'] = lh_clip($tags['artist']);
                }
            }
        }
        if ($next) {
            $report['upNext'] = $next;
        }
    }

    if ($sig !== $S['sig'] || $S['restartPending'] || $hold || $S['lastOk'] === false) {
        $S['audience'] = null;
        $S['currentTitle'] = null;
        $S['intermission'] = false;
    }
    if ($due) {
        if ($statsOnly) $report['statsOnly'] = true;
        if (lh_voting_enabled()) $report['audienceVersion'] = 1;
        $report['supportVersion'] = $report['state'] === 'playing' && lh_voice_support_enabled() ? 1 : 0;
        // A site that doesn't know the switch would show the song. So the first report has none, a song goes only while
        // Light Hunt answers that it knows, and otherwise the player asks again in an hour.
        $send = $statsOnly && !$S['statsKnown']
            ? array('source' => 'fpp', 'state' => 'off', 'relayVersion' => $report['relayVersion'], 'statsOnly' => true) : $report;
        $r = call_user_func($io['post'], $cfg['key'], lh_encode_report($send));
        $code = $r['code'];
        // The web server can only acknowledge a tip. A local rule selects the recording.
        $event = $report['supportVersion'] && $code === 200 && ($r['json']['ok'] ?? null) === true
            ? lh_voice_event($r['json']['support'] ?? null, $mono) : null;
        if ($event && (lh_config()['key'] ?? null) === $cfg['key']) {
            lh_write_json('support.json', array('pair'=>lh_handoff_pair($cfg), 'event'=>$event));
        } else {
            @unlink(lh_file('support.json'));
        }
        // Light Hunt answers {"ok": true, ...} on success. A bare 200 is not enough: a proxy or login page also says 200.
        if ($code === 200 && isset($r['json']['ok']) && $r['json']['ok'] === true) {
            if ($S['lastOk'] === false) {
                lh_log('Reports are reaching Light Hunt again');
            }
            $S['lastOk'] = true;
            $S['reason'] = null;
            $S['fails'] = 0;
            $S['sig'] = $sig;
            $S['sentAt'] = $mono;
            $S['lastReportAt'] = $now;
            $S['badSig'] = null;
            $S['restartPending'] = false;
            $S['viewers'] = isset($r['json']['viewers']) ? (int) $r['json']['viewers'] : null;
            $S['audience'] = lh_audience($r['json'], $mono);
            $S['currentTitle'] = lh_public_title($r['json']['song']['title'] ?? null);
            $S['intermission'] = ($r['json']['intermission'] ?? false) === true;
            // Song voting as the owner set it on Light Hunt: on, paused, or off (absent).
            $S['votingFlag'] = isset($r['json']['voting']) && $r['json']['voting'] === true ? 'open'
                : (isset($r['json']['votingPaused']) && $r['json']['votingPaused'] === true ? 'paused' : 'off');
            $known = ($r['json']['statsOnly'] ?? null) === true;
            if ($statsOnly) {
                if ($known && !$S['statsKnown']) {
                    $S['sig'] = null; // the song itself, on the next poll
                }
                if (!$known) {
                    $S['nextTry'] = $mono + 3600;
                }
                $S['statsKnown'] = $known;
                $S['statsCounted'] = ($r['json']['counted'] ?? null) !== false;
            } elseif (($r['json']['voting'] ?? null) === false) {
                // Only a plain "voting is off" ends the wait. An answer with no voting field at all means Light Hunt could not read
                // the switch just then (or is older than this plugin), and says nothing about what the owner chose. Neither does any
                // answer while the show is only counted.
                lh_voting_release();
            }
        } elseif ($code === 401) {
            $S['rejected'] = $cfg['key'];
            lh_handoff_clear($S['vote']);
            lh_vote_forget($S['vote']); // nothing is followed from here on, so a waiting intro must not keep the fast polls going
            lh_log('Light Hunt no longer accepts this pairing (the owner unpaired it). Pair again from the plugin page.');
        } elseif ($code === 429) {
            // Never sooner than a 5 second poll would: the 1 second polls behind an intro must not send more.
            $S['nextTry'] = $mono + max(LH_POLL_SECONDS, lh_retry_after(isset($r['retryAfter']) ? $r['retryAfter'] : 0));
        } elseif ($code === 400 || $code === 413) {
            // The report itself was refused; retrying the same report cannot help. Wait for the next song.
            if ($S['badSig'] !== $sig) {
                lh_log('Light Hunt refused a report (HTTP ' . $code . ')');
            }
            $S['badSig'] = $sig;
            $S['sig'] = $sig;
            $S['sentAt'] = $mono;
            $S['restartPending'] = false;
        } else {
            $S['fails']++;
            $S['nextTry'] = $mono + max(LH_POLL_SECONDS, lh_backoff($S['fails'], isset($io['rand']) ? call_user_func($io['rand']) : null));
            $S['reason'] = lh_reason_key($r);
            if ($S['lastOk'] !== false) {
                $what = $code === 0 ? 'curl error ' . (isset($r['errno']) ? (int) $r['errno'] : 0) . ': ' . (isset($r['error']) ? $r['error'] : '')
                    : ($code === 200 ? 'an answer that was not from Light Hunt' : 'HTTP ' . $code);
                lh_log('Cannot reach Light Hunt (' . $what . '). Retrying with a growing delay.');
            }
            $S['lastOk'] = false;
        }
    }

    // Song voting rides on the same tick, after the report, so it acts on the flag Light Hunt just sent.
    // While Light Hunt is unreachable it makes no Light Hunt calls (they would fail too) but still finishes a
    // winner's intro and song: queueing those needs only FPP. A refused pairing (401) ends all of it.
    $online = $S['rejected'] !== $cfg['key'] && $S['lastOk'] !== false;
    $voting = lh_skip_waiting($S) ? $S['votingWas'] : lh_vote_tick($S, $fpp, $report, $cfg['key'], $io, $mono, $online, $followed);
    $S['votingWas'] = $voting;
    if (isset($io['vote'], $io['playlistRaw'], $io['command'])) {
        lh_skip_tick($S, $fpp, $report, $io, $mono);
        lh_command_tick($S, $cfg['key'], $io, $mono, $online && !lh_skip_waiting($S));
    }

    $display = lh_voting_display($S, $voting, $report, $mono);
    $S['show'] = lh_show_phase($fpp, $report, $S['intermission'], $S['show'] ?? null, $now, lh_show_zone());
    if (isset($S['vote']['say'])) { // when the clip will start: once the song that plays now is over
        $S['vote']['say']['from'] = $mono + (int) (lh_seconds($fpp['seconds_remaining'] ?? null) ?? LH_VOTE_CHAIN_SECONDS);
    }
    if (isset($S['vote']['named']) && (!$clip || $mono > $S['vote']['named']['from'] + $S['vote']['named']['seconds'])) {
        $S['vote']['named'] = null; // the clip is over, also when the show stopped or voting went off meanwhile
    }
    $V = $S['vote'];
    $named = $V['say'] ?? $V['named'];
    $doc = array(
        'result' => $S['rejected'] === $cfg['key'] ? 'revoked' : ($S['lastOk'] === false ? 'offline' : 'ok'),
        'state' => $report['state'],
        'song' => $clip ? 'Shout-out' : ($S['intermission'] ? 'Intermission' : ($S['currentTitle'] ?? $report['mediaTitle'] ?? $report['mediaFilename'] ?? $report['name'] ?? null)),
        'upNext' => lh_up_next_title($S, $report, $display),
        'lastReportAt' => $S['lastReportAt'],
        'viewers' => $S['viewers'],
        'reason' => $S['lastOk'] === false ? $S['reason']
            : (!$statsOnly ? null : (!$S['statsKnown'] ? 'stats_unknown' : ($S['statsCounted'] ? null : 'stats_not_counted'))),
        'voting' => $display,
        'signUntil' => $S['lastOk'] === true ? $S['sentAt'] + 30 : 0,
        'signDisplay' => $cfg['displayId'] ?? null,
        'show' => $S['show'],
        'signTitle' => $S['currentTitle'] ?? $V['playedTitle'] ?? $report['mediaTitle'] ?? null,
        'signNext' => ($V['chain'] || $V['queued']) ? $V['winnerTitle'] : ($report['upNext'][0]['mediaTitle'] ?? null),
        'intro' => $clip || !empty($V['chain']['playing']) || !empty($V['queued']['chained']),
        'shoutout' => $V['say'] !== null, // waiting to play: announcements hold off, as for a queued song
        // For the sign: whose shout-out, from when, until when. Known ahead from the song's own clock and the clip's length:
        // it lasts about four seconds, and this poller can be held up for longer than that by a slow connection.
        'shoutName' => $named['name'] ?? null,
        'shoutFrom' => $named['from'] ?? null,
        'shoutTo' => isset($named['from']) ? $named['from'] + $named['seconds'] + 1 : null,
        'winnerUntil' => $V['winnerUntil'] ?? null,
        'playedTitle' => $V['playedTitle'] ?? null,
        'intermission' => $S['intermission'],
        'votingUntil' => lh_voting_deadline($S, $display, $report, $mono),
        'canSkip' => lh_skip_version($fpp),
        'nextMedia' => lh_audio_ending($fpp, $report, $S['playlist'], $now) ? null : lh_audio_next($V, $report, $S['playlist']), // phone audio's own process reads it here
        'nextClipFirst' => lh_audio_clip_first($V),
    );
    lh_write_status_if_needed($S, $now, $doc, $mono);
}

/* ---------- Song voting: visitors pick the next song. Follows Show tools once paired, unless the owner says no in this plugin. ---------- */

/**
 * The switch on the plugin page, as it stands: on once paired, unless the owner turned it off here. While it is on, the
 * player sends its song names, also with voting off on Light Hunt. Off while the show is only counted. (Before 1.2.0 a
 * missing file meant off.)
 */
function lh_voting_list()
{
    return !lh_stats_only() && lh_config() !== null && (lh_read_json('voting.json')['enabled'] ?? null) !== false;
}

/**
 * A pairing from before 1.2.0 whose switch was never pressed. Its song names go out, but nothing may change the show
 * until the owner has been seen to choose: voting off in Show tools once (then on is a fresh yes), or the switch here.
 * A file that is lost, empty or could not be saved waits too: with no word from the owner here, the answer is never "on".
 * A switch pressed on an older plugin counts as the owner's word, whatever marks that plugin left in the file.
 */
function lh_voting_held()
{
    $v = lh_read_json('voting.json') ?: array();
    return !isset($v['enabled']) && (($v['legacy'] ?? null) === true || !isset($v['v']));
}

/** May a visitors' pick change the show? The list switch above, and not held. */
function lh_voting_enabled()
{
    return lh_voting_list() && !lh_voting_held();
}

/**
 * Once, when the poller starts: marks a pairing that is older than 1.2.0. On it stays on, off stays off, and one that
 * never pressed the switch is held (see lh_voting_held). A pairing made by 1.2.0 carries the mark from the start.
 */
function lh_voting_migrate()
{
    $v = lh_read_json('voting.json') ?: array();
    if (!lh_config() || isset($v['v'])) {
        return;
    }
    $held = !isset($v['enabled']);
    if (lh_write_json('voting.json', array('v' => 2) + ($held ? array('legacy' => true) : array()) + $v)) {
        lh_log('Updated to one voting switch: ' . ($held ? 'song names are sent from now on. Voting follows Show tools once it is switched there.'
            : ($v['enabled'] === true ? 'voting stays on here and follows Show tools.' : 'voting stays off on this player.')));
    }
}

/** The owner chose: Light Hunt said voting is off, so from here on its switch alone decides. */
function lh_voting_release()
{
    if (lh_voting_held()) {
        $v = lh_read_json('voting.json') ?: array();
        unset($v['legacy']);
        lh_write_json('voting.json', array('v' => 2) + $v); // if this can't be saved, the wait goes on: the safe side
    }
}

function lh_vote_state()
{
    return array(
        'winnerTitle' => null, 'sig' => null, 'played' => null, 'instance' => null,
        'catalogFor' => null, 'catalogAt' => 0, 'catalogTry' => 0, 'catalogCount' => null, 'catalogOverride' => null,
        'roundId' => null, 'openDone' => false, 'openTry' => 0, 'claimed' => false,
        'queued' => null, 'inserted' => false, 'insertedPlaylist' => null, 'inWinner' => false,
        'showPos' => null, 'showRepeat' => 0, 'showPlaylist' => null, 'winnerPlaylist' => null, 'dropSeen' => false,
        'openLen' => null, 'shortSeen' => false, // the length this round opened with, until a later poll bears it out
        // A winner with an intro. The handoff records the last insert across poller restarts.
        'chain' => null, 'handoff' => null, 'pair' => null,
        // A visitor's shout-out: the clip downloaded for this song, and the clip FPP was given.
        'shout' => null, 'say' => null, 'named' => null, 'shoutNext' => null,
        'results' => array(), 'nextTry' => 0,
    );
}

/**
 * Drops what belongs to a pairing that ended: the waiting intro and the results owed. An item FPP already holds still
 * plays, so its name stays (with no round to report) and it is known as an inserted item when it starts.
 */
function lh_vote_forget(&$V)
{
    $V['winnerTitle'] = null;
    $V['winnerUntil'] = $V['playedTitle'] = null;
    if ($V['chain'] !== null && empty($V['chain']['playing'])) {
        $V['queued'] = array('roundId' => null, 'name' => $V['chain']['intro']);
    } elseif ($V['queued'] !== null) {
        $V['queued'] = array('roundId' => null, 'name' => $V['queued']['name']);
    }
    $hadNext = $V['chain'] !== null || $V['say'] !== null || $V['queued'] !== null;
    $V['chain'] = null;
    $V['handoff'] = null;
    $V['pair'] = null;
    $V['shout'] = $V['say'] = $V['named'] = null;
    $V['results'] = array();
    if ($hadNext) {
        lh_vote_next_write(null, false);
    }
}

/** True while a winner's intro or a shout-out is queued, or a song waits behind one. */
function lh_vote_finishing($V)
{
    return $V['chain'] !== null || $V['say'] !== null || ($V['queued'] !== null && !empty($V['queued']['chained']));
}

/**
 * A playlist entry as a ballot song: ['name' => the sequence file, or the audio file for a media-only entry,
 * 'media' => the audio file or null]. Null for pauses, commands, scripts, sub-playlists and the like.
 */
function lh_vote_row($e)
{
    $type = is_array($e) && isset($e['type']) ? (string) $e['type'] : '';
    if (!in_array($type, array('both', 'sequence', 'media'), true)) {
        return null;
    }
    $seq = $type !== 'media' && !empty($e['sequenceName']) ? trim(lh_clip($e['sequenceName'])) : '';
    $media = $type !== 'sequence' && !empty($e['mediaName']) ? trim(lh_clip($e['mediaName'], 300)) : '';
    $name = $seq !== '' ? $seq : trim(lh_clip($media));
    return $name === '' ? null : array('name' => $name, 'media' => $media !== '' ? $media : null);
}

/** The songs of a playlist's main section, once each, for Light Hunt's ballot list. Pure. */
function lh_vote_catalog_items($playlist, $source = null, $max = LH_VOTE_MAX_ITEMS)
{
    $main = is_array($playlist) && isset($playlist['mainPlaylist']) && is_array($playlist['mainPlaylist']) ? $playlist['mainPlaylist'] : array();
    $items = array();
    $seen = array();
    foreach ($main as $e) {
        if (count($items) >= $max) {
            break;
        }
        if (is_array($e) && isset($e['enabled']) && !$e['enabled']) {
            continue;
        }
        $row = lh_vote_row($e);
        if ($row === null || isset($seen[$row['name']])) {
            continue;
        }
        $seen[$row['name']] = true;
        if ($source !== null) {
            $row['source'] = $source;
        }
        $items[] = $row;
    }
    return $items;
}

/** Where a song sits in the saved playlist: 1-based across lead-in, main and lead-out, as FPP's commands count. Main section only. Pure. */
function lh_vote_position($playlist, $name)
{
    if (!is_array($playlist) || !isset($playlist['mainPlaylist']) || !is_array($playlist['mainPlaylist'])) {
        return null;
    }
    $lead = isset($playlist['leadIn']) && is_array($playlist['leadIn']) ? count($playlist['leadIn']) : 0;
    foreach (array_values($playlist['mainPlaylist']) as $i => $e) {
        if (is_array($e) && isset($e['enabled']) && !$e['enabled']) {
            continue;
        }
        $row = lh_vote_row($e);
        if ($row !== null && $row['name'] === trim((string) $name)) {
            return $lead + $i + 1;
        }
    }
    return null;
}

/** The audio file of song $name in $playlist's main section, or null. Pure. */
function lh_vote_media($playlist, $name)
{
    if (!is_array($playlist) || !isset($playlist['mainPlaylist']) || !is_array($playlist['mainPlaylist'])) {
        return null;
    }
    foreach ($playlist['mainPlaylist'] as $e) {
        if (is_array($e) && isset($e['enabled']) && !$e['enabled']) {
            continue;
        }
        $row = lh_vote_row($e);
        if ($row !== null && $row['name'] === trim((string) $name)) {
            return $row['media'] === null ? null : lh_clip($row['media']);
        }
    }
    return null;
}

/** The main show playlist name, even while an inserted song from the vote-only playlist is playing. Pure. */
function lh_vote_show_name($V, $report)
{
    $name = isset($report['showName']) ? $report['showName'] : null;
    if ($name !== null && !empty($V['inWinner']) && !empty($V['showPlaylist']) && !empty($V['winnerPlaylist']) && $name === $V['winnerPlaylist']) {
        return $V['showPlaylist'];
    }
    return $name;
}

/** The position FPP plays after the current one on its own, or null at the end. Pure. */
function lh_vote_next_position($st, $playlist)
{
    $pos = isset($st['current_playlist']['index']) ? (int) $st['current_playlist']['index'] : 0;
    $lead = isset($playlist['leadIn']) && is_array($playlist['leadIn']) ? count($playlist['leadIn']) : 0;
    $main = isset($playlist['mainPlaylist']) && is_array($playlist['mainPlaylist']) ? count($playlist['mainPlaylist']) : 0;
    $out = isset($playlist['leadOut']) && is_array($playlist['leadOut']) ? count($playlist['leadOut']) : 0;
    if ($pos < 1) {
        return null;
    }
    $repeat = !empty($st['repeat_mode']) && (string) $st['repeat_mode'] !== '0';
    if ($repeat && $main > 0 && $pos === $lead + $main) {
        return $lead + 1;
    }
    return $pos < $lead + $main + $out ? $pos + 1 : null;
}

/**
 * How long the poller sleeps after a tick: fast while a winner's intro or a shout-out waits to start, or a name is on the sign (so the song behind it is
 * queued while the intro plays, however short it is), else LH_POLL_SECONDS. Light Hunt is told no more often:
 * reports, retries and the ballot list all run on the monotonic clock, not on a count of ticks.
 */
function lh_poll_seconds($S, $mono)
{
    if (!empty($S['skip']['fast']) || !empty($S['echo'])) {
        return LH_POLL_FAST_SECONDS; // 'echo': the look just now was left out, see lh_tick
    }
    $c = $S['vote']['chain'] ?? $S['vote']['say'] ?? $S['vote']['named'];
    return $c !== null && $mono - $c['at'] < LH_VOTE_CHAIN_SECONDS ? LH_POLL_FAST_SECONDS : LH_POLL_SECONDS;
}

/**
 * Notices a change of song, settles what was queued, and queues a winner's song behind its intro. At most once a
 * tick: two looks at one status would count as two polls. Makes no Light Hunt calls.
 */
function lh_vote_follow(&$S, $fpp, $report, $io, $mono)
{
    $V = &$S['vote'];
    $playing = $report['state'] === 'playing';
    if (!$playing && lh_vote_finishing($V)) {
        return; // paused: the same item resuming is not a new song, so keep what was playing and where its clock was
    }
    if ($report['state'] === 'off') {
        $V['shoutNext'] = null;
    }
    $clip = $playing && lh_shout_is_clip($report);
    $sig = $playing ? ($clip ? LH_SHOUT_PREFIX : lh_signature($report)) : null; // FPP can name the glow before the clip: one item
    $played = lh_seconds(isset($fpp['seconds_played']) ? $fpp['seconds_played'] : null);
    // The same song's clock jumping back is a restart, but only when two polls in a row say so. Right after
    // an inserted song is queued, FPP 7, 8 and 9 show the finished song again at 0:00 for a fraction of a
    // second; a poll landing there would read as a restart and settle a winner that did play as not_played.
    // (That glitch lasts about 0.1 s, so it cannot span two polls even at the 1 second chain rate.)
    $drop = $playing && $sig === $V['sig'] && $played !== null && $V['played'] !== null && $played < $V['played'] - LH_RESTART_DROP;
    $newSong = $playing && ($sig !== $V['sig'] || ($drop && $V['dropSeen']));
    $V['dropSeen'] = $drop && !$newSong;
    $V['sig'] = $sig;
    if (!$V['dropSeen']) {
        $V['played'] = $played; // while a drop waits for its second poll, compare against the clock from before it
    }

    if ($newSong) {
        $sayNext = $V['say']['nextMedia'] ?? null;
        $hadNext = $V['say'] !== null || $V['chain'] !== null || $V['queued'] !== null || ($V['shoutNext'] ?? null) !== null;
        $V['winnerUntil'] = $V['playedTitle'] = null;
        $here = array(isset($report['name']) ? $report['name'] : null, isset($report['mediaFilename']) ? $report['mediaFilename'] : null);
        $V['shout'] = null; // it was offered for the song before; Light Hunt offers it again
        // The name stays on the sign while its clip plays, and comes off with the next song.
        $V['named'] = $clip && isset($V['say']['name']) ? array('at' => $mono, 'from' => $mono - (int) $played) + $V['say'] : null;
        if ($V['say'] !== null) {
            lh_shout_owe($V, $V['say']['id'], $clip ? 'played' : 'not_played', $mono);
            $V['say'] = null;
        }
        $chain = $V['chain'];
        $V['chain'] = null;
        // Was the intro an inserted item (FPP shows it as row 1 of 1)? Read before the reset below. A restart of
        // an intro whose song is still waiting to be queued keeps what the first start worked out.
        $introInserted = $chain !== null && !empty($chain['playing']) ? $V['inWinner'] : $V['inserted'];
        $introInsertedPlaylist = $chain !== null && !empty($chain['playing']) ? ($V['winnerPlaylist'] ?? null) : ($V['insertedPlaylist'] ?? null);
        $queuedInsertedPlaylist = $V['insertedPlaylist'] ?? null;
        $V['inWinner'] = false;
        $V['winnerPlaylist'] = null;
        if ($V['queued'] !== null) {
            // The first song after a queued winner is the winner, or the show went another way.
            $won = in_array($V['queued']['name'], $here, true);
            if ($won && $V['queued']['roundId'] !== null) lh_winner_started($V, $mono);
            lh_vote_owe($V, $V['queued']['roundId'], $won ? 'played' : 'not_played', $mono);
            $V['inWinner'] = $won && $V['inserted'];
            $V['winnerPlaylist'] = $V['inWinner'] ? $queuedInsertedPlaylist : null;
            $V['queued'] = null;
        }
        $introStarts = false;
        if ($chain !== null) {
            if (in_array($chain['intro'], $here, true) || ($clip && isset($chain['songInserted']))) {
                $introStarts = true;
                $V['inWinner'] = $introInserted;
                $V['winnerPlaylist'] = $introInserted ? $introInsertedPlaylist : null;
            } else {
                // The song itself, or anything else: the chain is over. Only the song counts as played.
                $won = in_array($chain['song'], $here, true);
                if ($won && $chain['roundId'] !== null) lh_winner_started($V, $mono);
                lh_vote_owe($V, $chain['roundId'], $won ? 'played' : 'not_played', $mono);
                $V['inWinner'] = $won && !empty($chain['songInserted']); // FPP skipped a bad clip and went on to the song behind it
                $V['winnerPlaylist'] = $V['inWinner'] ? ($chain['playlist'] ?? null) : null;
            }
        }
        if (!$V['inWinner']) {
            $V['showPos'] = null; // back on the show's own songs
            $V['showPlaylist'] = null;
            $V['winnerPlaylist'] = null;
        }
        $V['inserted'] = false;
        $V['insertedPlaylist'] = null;
        $V['instance'] = 'fpp-' . bin2hex(random_bytes(8));
        $V['roundId'] = null;
        $V['openDone'] = false;
        $V['openTry'] = 0;
        $V['claimed'] = false;
        if ($introStarts || $clip) {
            $V['openDone'] = true; // an intro gets no ballot of its own: its winner would play between it and its song
        }
        if ($introStarts && isset($chain['songInserted'])) {
            // A shout-out: FPP already holds the song behind it.
            $V['queued'] = array('roundId' => $chain['roundId'], 'name' => $chain['song'], 'chained' => true)
                + (isset($chain['songMedia']) ? array('media' => $chain['songMedia']) : array());
            $V['inserted'] = $chain['songInserted'];
            $V['insertedPlaylist'] = $chain['songInserted'] ? ($chain['playlist'] ?? null) : null;
        } elseif ($introStarts) {
            $chain['playing'] = true;
            $V['chain'] = $chain;
        }
        $V['shoutNext'] = ($clip && $V['queued'] === null && $V['chain'] === null) ? ($sayNext ?? ($V['shoutNext'] ?? null)) : null;
        if ($hadNext || $V['queued'] !== null || $V['chain'] !== null || $V['shoutNext'] !== null) {
            lh_vote_next_write(lh_audio_next($V, $report, $S['playlist']), lh_audio_clip_first($V));
        }
    }
    // The intro is playing: queue its song behind it. Tried again each poll while the intro plays if FPP gave no playlist.
    if ($playing && $V['chain'] !== null && !empty($V['chain']['playing'])) {
        lh_vote_chain_song($S, $fpp, lh_vote_show_name($V, $report), $io, $mono);
    }
}

/**
 * Sends Light Hunt the song list it builds the setlist and the ballots from: the running playlist's songs, when the
 * playlist changes and every 10 minutes. Never a shuffled one. With nothing running, a player that has never sent a list
 * (no songs.json, which outlives restarts) sends tonight's first scheduled playlist once, so a new owner can set up in
 * daylight. Only then: Light Hunt takes each list as the whole show, and a show with static lights at 4 PM before the main
 * show at 6 PM must not have its songs replaced by the static playlist every afternoon. Falcon Player is asked for its
 * schedule only for that, at most once a minute, and that wait never holds up the running show's own list.
 */
function lh_vote_catalog(&$S, $fpp, $report, $key, $io, $mono)
{
    $V = &$S['vote'];
    $name = lh_vote_show_name($V, $report);
    if ($mono < $V['catalogTry'] || $mono < $V['nextTry']) {
        return;
    }
    $idle = $name === null;
    if ($idle) {
        if ($report['state'] === 'playing' || !isset($io['schedule']) || $mono < ($V['idleTry'] ?? 0) || is_file(lh_file('songs.json'))) {
            return;
        }
        $V['idleTry'] = $mono + 60;
        $tonight = lh_doc_tonight(call_user_func($io['schedule']), time());
        $name = $tonight ? $tonight[0]['playlist'] : null;
        if ($name === null) {
            return;
        }
    } elseif (lh_shuffled($fpp, $S['playlistName'] === $name ? $S['playlist'] : null)) {
        return;
    }
    $overrideName = lh_vote_only_playlist();
    $wantOverride = $overrideName !== '' && $overrideName !== $name ? $overrideName : '';
    if ($V['catalogFor'] !== $name || ($V['catalogOverride'] ?? null) !== $wantOverride || $mono - $V['catalogAt'] >= LH_VOTE_CATALOG_SECONDS) {
        $doc = call_user_func($io['playlistRaw'], $name);
        if ($idle && lh_shuffled(null, $doc)) {
            return; // asked again in a minute, in case the owner switches shuffle off
        }
        $mainItems = lh_vote_catalog_items($doc, 'main');
        // A playlist without a single sound file (static lights before the show) leaves the show's list alone: for those
        // hours Show tools would call every song missing, and visitors would see one "song" to ask for. Only when the list
        // on file came from another playlist, one with sound: a show that has none at all, its sound on another player, still
        // votes, and so does a show whose own playlist lost its sound files.
        $sound = (bool) array_filter(array_column($mainItems, 'media'));
        $from = trim((string) @file_get_contents(lh_file('songs-sound')));
        // Three or more different sequences are a show, sound files or not: an owner who moves to a show without any must
        // not sit there with no ballots. A static look has one or two.
        if (!$mainItems || (!$sound && count($mainItems) < 3 && $from !== '' && $from !== (string) $name)) {
            $V['catalogTry'] = $mono + 60;
            if ($mainItems && ($V['silentFor'] ?? null) !== $name) {
                $V['silentFor'] = $name;
                lh_log('Playlist "' . $name . '" has no sound files, so the song list of "' . $from . '" stays as it is and no ballot opens');
            }
        } else {
            $items = $mainItems;
            $overridesComplete = true;
            $overrideFailed = false;
            if ($wantOverride !== '') {
                $overrideDoc = call_user_func($io['playlistRaw'], $wantOverride);
                if (!is_array($overrideDoc)) {
                    // Fetch failed: leave overridesComplete false so existing vote-only songs are not wiped on a transient error.
                    $overridesComplete = false;
                    $overrideFailed = true;
                } else {
                    $allOverrides = lh_vote_catalog_items($overrideDoc, 'override');
                    $room = max(0, LH_VOTE_MAX_ITEMS - count($items));
                    if (count($allOverrides) > $room) {
                        $overridesComplete = false;
                    }
                    $items = array_merge($items, array_slice($allOverrides, 0, $room));
                }
            }
            $r = call_user_func($io['vote'], '/api/relay/vote/catalog', array('items' => $items, 'overridesComplete' => $overridesComplete), $key);
            if ($r['code'] === 200) {
                if ($V['catalogFor'] !== $name || ($V['catalogOverride'] ?? null) !== ($overrideFailed ? null : $wantOverride)) {
                    $extra = $wantOverride !== '' && !$overrideFailed
                        ? ' plus ' . (count($items) - count($mainItems)) . ' vote-only songs from "' . $wantOverride . '"' : '';
                    lh_log('Sent ' . count($mainItems) . ' songs from playlist "' . $name . '"' . $extra . ' for song voting');
                }
                $V['catalogFor'] = $name;
                $V['catalogAt'] = $mono;
                $V['catalogCount'] = count($items);
                $V['catalogOverride'] = $overrideFailed ? null : $wantOverride;
                if ($overrideFailed) {
                    $V['catalogTry'] = $mono + 60;
                }
                lh_write_json('songs.json', array_values(array_unique(array_column($items, 'name'))), 0644); // the list a button's command offers
                $sound ? @file_put_contents(lh_file('songs-sound'), (string) $name) : @unlink(lh_file('songs-sound')); // which playlist with sound the list came from
            } elseif ($r['code'] === 429) {
                $V['catalogTry'] = $mono + lh_retry_after(isset($r['retryAfter']) ? $r['retryAfter'] : 0);
            } else {
                $V['catalogTry'] = $mono + 60;
            }
        }
    }
}

/** What the plugin page says about voting: off, held (a pairing from before 1.2.0 that never chose), shuffled, waiting, setup (Light Hunt has the list, voting is off there), paused or live. */
function lh_vote_tick(&$S, $fpp, $report, $key, $io, $mono, $online = true, $followed = false)
{
    if (!isset($io['vote'], $io['playlistRaw'], $io['command'])) {
        return 'off';
    }
    $V = &$S['vote'];
    // Results already owed go out even after voting is turned off, so Light Hunt's record of each round is right.
    if ($online) {
        lh_vote_send_results($S, $key, $io, $mono);
    }
    if ($V['chain'] !== null && $mono - $V['chain']['at'] >= LH_VOTE_CHAIN_SECONDS) {
        lh_log('The intro for the winning song "' . $V['chain']['song'] . '" never started; giving up on it');
        lh_vote_owe($V, $V['chain']['roundId'], 'not_played', $mono);
        $V['chain'] = null;
        lh_vote_next_write(lh_audio_next($V, $report, $S['playlist']), lh_audio_clip_first($V));
    }
    if ($V['say'] !== null && ($report['state'] === 'off' || $mono - $V['say']['at'] >= LH_VOTE_CHAIN_SECONDS)) {
        lh_shout_owe($V, $V['say']['id'], 'not_played', $mono);
        $V['say'] = null;
        lh_vote_next_write(lh_audio_next($V, $report, $S['playlist']), lh_audio_clip_first($V));
    }
    // A winner whose intro is queued, or whose song waits behind its intro, is finished even after voting is
    // switched off or paused: visitors already saw their pick announced.
    $finishing = lh_vote_finishing($V);
    $enabled = lh_voting_enabled();
    $off = $enabled || !lh_voting_list() ? 'off' : 'held'; // held: the names still go out
    if (!$online && !$finishing) {
        return $enabled ? 'waiting' : $off;
    }
    if (!$enabled && !$finishing) {
        $V['roundId'] = null;
        $V['queued'] = null;
        if ($off === 'held') {
            lh_vote_catalog($S, $fpp, $report, $key, $io, $mono);
        }
        return $off;
    }

    if (!$followed) {
        lh_vote_follow($S, $fpp, $report, $io, $mono);
    }
    $playing = $report['state'] === 'playing';
    $played = lh_seconds(isset($fpp['seconds_played']) ? $fpp['seconds_played'] : null);
    $left = lh_seconds(isset($fpp['seconds_remaining']) ? $fpp['seconds_remaining'] : null);
    $name = lh_vote_show_name($V, $report);
    if (!$enabled) {
        $V['roundId'] = null;
        return $off;
    }
    if (!$playing) {
        $V['roundId'] = null; // a stop or a pause between songs ends this song's round; Light Hunt expires it
        if ($online) {
            lh_vote_catalog($S, $fpp, $report, $key, $io, $mono); // with no show running: tonight's songs, so setup needs no show
        }
        return 'waiting';
    }
    if (!$online) {
        return 'waiting';
    }
    // The playlist as Up next last read it (at most a minute old); lh_vote_play checks again before it inserts.
    if (lh_shuffled($fpp, $name !== null && $S['playlistName'] === $name ? $S['playlist'] : null)) {
        $V['roundId'] = null;
        return 'shuffled'; // FPP picks the next song itself, so a winner could not be played next
    }
    if ($name === null) {
        return 'waiting';
    }

    lh_vote_catalog($S, $fpp, $report, $key, $io, $mono);
    if ($V['catalogFor'] !== $name) {
        return 'waiting';
    }
    if ($S['votingFlag'] !== 'open') {
        $V['roundId'] = null;
        return $S['votingFlag'] === 'paused' ? 'paused' : 'setup';
    }

    if ($S['intermission']) {
        $V['roundId'] = null;
        return 'intermission';
    }

    // For one poll at a song change FPP can show the new item with the old one's length (seen on a Pi 4, FPP 10.2,
    // 2026-11-29), so a 12 second intro got a ballot. Claiming it would play its winner between the intro and the
    // song behind it. So until a poll bears out the length the round opened with, one far shorter holds the claim
    // and a second drops the round. FPP rounds both clocks down, so a 60 second song can read 59; 0 is no reading.
    $short = false;
    if ($V['roundId'] !== null && !$V['claimed'] && $V['openLen'] !== null && (int) $played + (int) $left > 0) {
        $length = (int) $played + (int) $left;
        $short = $length + 1 < LH_VOTE_MIN_SONG && $length * 2 < $V['openLen'];
        if (!$short) {
            $V['openLen'] = null;
        } elseif ($V['shortSeen']) {
            $V['roundId'] = null;
        }
        $V['shortSeen'] = $short;
    }

    // Open this song's ballot once, early enough for visitors to vote.
    if ($V['roundId'] === null && !$V['openDone'] && $mono >= $V['openTry'] && $mono >= $V['nextTry']) {
        $duration = $played !== null && $left !== null ? $played + $left : null;
        // Falcon Player rounds both clocks down, so a song of exactly a minute reads 59 seconds. That one counts.
        if ($left === null || $left <= LH_VOTE_OPEN_LEFT || $duration + 1 < LH_VOTE_MIN_SONG) {
            // In a song's first seconds FPP can still show the clock of the short item before it: look again.
            $V['openDone'] = $played === null || $played >= LH_POLL_SECONDS;
        } else {
            $title = isset($report['mediaTitle']) ? $report['mediaTitle'] : (isset($report['name']) ? $report['name'] : (isset($report['mediaFilename']) ? $report['mediaFilename'] : ''));
            $r = call_user_func($io['vote'], '/api/relay/vote/round', array('audienceVersion' => 1, 'shoutoutVersion' => 1, 'shoutoutFace' => lh_talk_kind(), 'instance' => $V['instance'], 'currentTitle' => $title, 'durationSeconds' => $duration)
                // The name the catalog carries: the title above can be the audio file's tag, which Light Hunt can't match to an intro.
                + (isset($report['name']) ? array('currentName' => $report['name']) : (isset($report['mediaFilename']) ? array('currentName' => $report['mediaFilename']) : array())), $key);
            if ($r['code'] === 200) {
                $V['openDone'] = true;
                $S['audience'] = lh_audience($r['json'], $mono);
                $V['openLen'] = $duration;
                $V['shortSeen'] = false;
                $V['roundId'] = isset($r['json']['roundId']) && is_string($r['json']['roundId']) ? $r['json']['roundId'] : null;
                lh_round_save($V, $mono + (int) $left);
                lh_shout_prepare($V, $r['json']['shoutout'] ?? null, $report['name'] ?? null, $io, $key);
            } elseif ($r['code'] === 429) {
                $V['nextTry'] = $mono + lh_retry_after(isset($r['retryAfter']) ? $r['retryAfter'] : 0);
            } elseif ($r['code'] === 0 || $r['code'] >= 500) {
                $V['openTry'] = $mono + LH_VOTE_OPEN_RETRY;
            } else {
                $V['openDone'] = true;
            }
        }
    }

    // Near the end of the song, ask for the winner and queue it.
    if ($V['roundId'] !== null && !$V['claimed'] && !$short && $left !== null && $left <= LH_VOTE_CLAIM_LEFT && $mono >= $V['nextTry']) {
        $roundId = $V['roundId'];
        $r = call_user_func($io['vote'], '/api/relay/vote/claim', array('audienceVersion' => 1, 'roundId' => $roundId)
            + lh_shout_ready($V, $S['show']), $key);
        if ($r['code'] === 200) {
            $V['claimed'] = true;
            $shout = lh_shout_take($V, $r['json']['shoutout'] ?? null);
            if (isset($r['json']['status']) && $r['json']['status'] === 'winner' && isset($r['json']['lorName']) && is_string($r['json']['lorName'])) {
                $intro = isset($r['json']['intro']['lorName']) && is_string($r['json']['intro']['lorName']) && trim($r['json']['intro']['lorName']) !== ''
                    ? $r['json']['intro']['lorName'] : null;
                $V['winnerTitle'] = lh_public_title($r['json']['winnerTitle'] ?? null);
                lh_vote_play($S, $fpp, $name, $roundId, $r['json']['lorName'], $io, $mono, $intro, $shout);
            } elseif ($shout !== null) {
                $none = null;
                lh_shout_play($V, $fpp, $name, null, $shout, $io, $mono, $none);
                if ($V['say'] !== null) {
                    $V['say']['nextMedia'] = lh_audio_next($V, $report, $S['playlist']);
                    lh_vote_next_write($V['say']['nextMedia'], true);
                }
            }
            if ($shout !== null) {
                if ($V['say'] === null) lh_shout_owe($V, $shout['id'], 'not_played', $mono);
            }
        } elseif ($r['code'] === 429) {
            $V['nextTry'] = $mono + lh_retry_after(isset($r['retryAfter']) ? $r['retryAfter'] : 0);
        } elseif ($r['code'] !== 0 && $r['code'] < 500) {
            $V['claimed'] = true; // refused; trying again cannot help
        }
    }
    return 'ready';
}

/**
 * Gets entry $name of $playlist to play after the current item. Returns 'missing' (not in the main section),
 * 'next' (FPP plays it next anyway, nothing inserted), 'rejected' (FPP refused the command) or 'inserted'.
 * While an inserted item plays, FPP shows it as row 1 of 1. After it FPP goes back to where the show was when
 * the first item went in (showPos), so "next anyway" is read from that row, with the show's own repeat setting:
 * FPP says repeat is off while an inserted item plays. Never cuts the current item off.
 */
function lh_vote_enqueue(&$V, $fpp, $playlistName, $playlist, $name, $io, $chain = null, $isOverride = false)
{
    $position = lh_vote_position($playlist, $name);
    if ($position === null) {
        return 'missing';
    }
    $show = lh_vote_resume($V, $fpp);
    // The owner can unpair while FPP is answering the playlist lookup.
    $cfg = lh_config();
    if (!$cfg || ($V['pair'] ?? null) !== lh_handoff_pair($cfg)) {
        return 'rejected';
    }
    // A vote-only playlist is not the running show, so its songs are never already up next in the main rotation.
    $next = !$isOverride && lh_vote_next_position($show, $playlist) === $position;
    if ($chain !== null && !lh_handoff_intent($V, $fpp, $playlistName, $playlist, $chain,
        $chain['playing'] ? 'song' : 'intro', !$next, $show['current_playlist']['index'], $show['repeat_mode'])) {
        return 'rejected';
    }
    if ($next) {
        return 'next';
    }
    return lh_vote_insert($V, $fpp, $io, $playlistName, $position) ? 'inserted' : 'rejected';
}

/** FPP's status as it will be once inserted items are done: the show's own row, with the show's own repeat setting. */
function lh_vote_resume($V, $fpp)
{
    if ($V['inWinner']) {
        $fpp['current_playlist']['index'] = (int) $V['showPos'];
        $fpp['repeat_mode'] = $V['showRepeat'];
    } else {
        $fpp['current_playlist']['index'] = (int) ($fpp['current_playlist']['index'] ?? 0);
        $fpp['repeat_mode'] = $fpp['repeat_mode'] ?? 0;
    }
    return $fpp;
}

/** Sends one insert to FPP and remembers where the show was. False only when FPP refused it. */
function lh_vote_insert(&$V, $fpp, $io, $playlistName, $position, $last = null)
{
    try {
        $accepted = call_user_func($io['command'], $playlistName, $position, $last);
    } catch (\Throwable $e) {
        // As with a timeout, FPP may already have accepted the insert. Follow playback.
        lh_log('No reply to the insert command. Waiting for the next song.');
        $accepted = true;
    }
    if (!$accepted) {
        return false;
    }
    $V['inserted'] = true;
    $V['insertedPlaylist'] = $playlistName;
    if (!$V['inWinner']) {
        // The show's row when the FIRST item went in; a second insert keeps it.
        $V['showPos'] = isset($fpp['current_playlist']['index']) ? (int) $fpp['current_playlist']['index'] : 0;
        $V['showRepeat'] = isset($fpp['repeat_mode']) ? $fpp['repeat_mode'] : 0;
        $curPl = isset($fpp['current_playlist']['playlist']) ? trim((string) $fpp['current_playlist']['playlist']) : '';
        if ($curPl !== '') {
            $V['showPlaylist'] = $curPl;
        }
    }
    return true;
}

/**
 * Queues the winner to play after the current song, unless FPP plays it next anyway. Never cuts the current song off.
 * Checks the running playlist first, then the optional vote-only playlist when configured.
 * With an $intro (the short sequence that sits before the song), the intro is queued instead and the song is
 * queued once the intro starts (lh_vote_chain_song). If the intro is not in the playlist or FPP refuses it, the
 * song plays alone, as without an intro. A $shout (a visitor's shout-out) goes in with a winner that has no intro.
 */
function lh_vote_play(&$S, $fpp, $playlistName, $roundId, $winner, $io, $mono, $intro = null, $shout = null)
{
    $V = &$S['vote'];
    $playlist = call_user_func($io['playlistRaw'], $playlistName);
    if (lh_shuffled($fpp, $playlist)) {
        // Shuffle went on after this round opened. Nothing is queued, so the round just expires on Light Hunt.
        lh_log('Not playing the winning song "' . $winner . '": playlist "' . $playlistName . '" is shuffled now');
        return;
    }
    $song = trim((string) $winner);
    $songPlaylistName = $playlistName;
    $songPlaylist = $playlist;
    $songIsOverride = false;
    $overrideName = lh_vote_only_playlist();
    $overrideLoaded = false;
    $overridePlaylist = null;
    $loadOverride = function () use (&$overrideLoaded, &$overridePlaylist, $overrideName, $playlistName, $io) {
        if ($overrideLoaded) {
            return $overridePlaylist;
        }
        $overrideLoaded = true;
        if ($overrideName === '' || $overrideName === $playlistName) {
            return null;
        }
        $doc = call_user_func($io['playlistRaw'], $overrideName);
        $overridePlaylist = is_array($doc) ? $doc : null;
        return $overridePlaylist;
    };
    if (lh_vote_position($playlist, $song) === null) {
        $ov = $loadOverride();
        if ($ov !== null && lh_vote_position($ov, $song) !== null) {
            $songPlaylistName = $overrideName;
            $songPlaylist = $ov;
            $songIsOverride = true;
        } else {
            lh_log('The winning song "' . $winner . '" is not in playlist "' . $playlistName . '"'
                . ($overrideName !== '' && $overrideName !== $playlistName ? ' or "' . $overrideName . '"' : '') . ' any more');
            return lh_vote_owe($V, $roundId, 'missing', $mono);
        }
    }
    $songMedia = lh_vote_media($songPlaylist, $song);
    if ($intro !== null && trim((string) $intro) !== $song) {
        $introName = trim((string) $intro);
        $introPlaylistName = $playlistName;
        $introPlaylist = $playlist;
        $introIsOverride = false;
        if (lh_vote_position($playlist, $introName) === null) {
            $ov = $loadOverride();
            if ($ov !== null && lh_vote_position($ov, $introName) !== null) {
                $introPlaylistName = $overrideName;
                $introPlaylist = $ov;
                $introIsOverride = true;
            }
        }
        $introMedia = lh_vote_media($introPlaylist, $introName);
        $chain = array(
            'roundId' => $roundId,
            'song' => $song,
            'intro' => $introName,
            'at' => $mono,
            'playing' => false,
            'playlist' => $songPlaylistName,
            'override' => $songIsOverride,
            'songMedia' => $songMedia,
            'introMedia' => $introMedia,
        );
        $handoffChain = ($introIsOverride || $songIsOverride) ? null : $chain;
        if ($handoffChain === null) {
            lh_handoff_clear($V);
        }
        $res = lh_vote_enqueue($V, $fpp, $introPlaylistName, $introPlaylist, $introName, $io, $handoffChain, $introIsOverride);
        if ($res === 'next' || $res === 'inserted') {
            lh_log('Visitors picked "' . $winner . '"; its intro "' . $intro . '" plays first');
            $V['chain'] = $chain;
            lh_vote_next_write(lh_audio_next($V, array(), $introPlaylist), lh_audio_clip_first($V));
            return lh_vote_owe($V, $roundId, 'queued', $mono);
        }
        lh_handoff_clear($V);
        lh_log('The intro "' . $intro . '" for "' . $winner . '" ' . ($res === 'missing' ? 'is not in the playlist' : 'was refused by Falcon Player') . '; playing the song alone');
    } elseif ($shout !== null) {
        $chain = array(
            'roundId' => $roundId,
            'song' => $song,
            'intro' => $shout['media'],
            'at' => $mono,
            'playing' => false,
            'playlist' => $songPlaylistName,
            'override' => $songIsOverride,
            'songMedia' => $songMedia,
        );
        $shoutPlaylist = $songPlaylist;
        if ($songIsOverride) {
            // A vote-only song is never "already next" in the running show: pad leadIn on a local copy if row numbers coincide.
            $resume = lh_vote_resume($V, $fpp);
            for ($pad = 0; $pad < 2 && lh_vote_next_position($resume, $shoutPlaylist) === lh_vote_position($shoutPlaylist, $song); $pad++) {
                $leadIn = isset($shoutPlaylist['leadIn']) && is_array($shoutPlaylist['leadIn']) ? $shoutPlaylist['leadIn'] : array();
                array_unshift($leadIn, array('type' => 'pause', 'enabled' => 1));
                $shoutPlaylist['leadIn'] = $leadIn;
            }
        }
        if (lh_shout_play($V, $fpp, $playlistName, $shoutPlaylist, $shout, $io, $mono, $chain)) {
            $V['chain'] = $chain;
            lh_vote_next_write(lh_audio_next($V, array(), $songPlaylist), lh_audio_clip_first($V));
            return lh_vote_owe($V, $roundId, 'queued', $mono);
        }
        lh_handoff_clear($V);
    }
    $res = lh_vote_enqueue($V, $fpp, $songPlaylistName, $songPlaylist, $song, $io, null, $songIsOverride);
    if ($res === 'rejected') {
        lh_log('Falcon Player did not accept the winning song "' . $winner . '"');
        return lh_vote_owe($V, $roundId, 'rejected', $mono);
    }
    if ($res === 'inserted') {
        lh_log('Visitors picked "' . $winner . '"; it plays after this song');
    }
    $V['queued'] = array('roundId' => $roundId, 'name' => $song, 'media' => $songMedia);
    lh_vote_next_write(lh_audio_next($V, array(), $songPlaylist), lh_audio_clip_first($V));
    lh_vote_owe($V, $roundId, 'queued', $mono);
}

/**
 * The intro of a winner is playing: queue the song behind it (or nothing, when FPP plays it next anyway).
 * Then the song is the queued item, and the next item change reports played or not_played as for any winner.
 * 'queued' was already reported when the intro was queued. No answer from FPP for the playlist is tried again
 * on the next poll; a refused or vanished song, or a shuffle that began meanwhile, ends the round as not_played.
 * Needs only FPP, so it runs while Light Hunt is unreachable.
 */
function lh_vote_chain_song(&$S, $fpp, $playlistName, $io, $mono)
{
    $V = &$S['vote'];
    $chain = $V['chain'];
    $targetName = !empty($chain['playlist']) ? $chain['playlist'] : $playlistName;
    $targetIsOverride = !empty($chain['override']);
    $playlist = $targetName === null ? null : call_user_func($io['playlistRaw'], $targetName);
    if ($playlist === null) {
        return;
    }
    if (!empty($chain['restored']) && !lh_handoff_matches($V['handoff'], $fpp, $targetName, $playlist, $mono)) {
        lh_log('The saved intro no longer matches the show. Skipping the insert.');
        lh_vote_owe($V, $chain['roundId'], 'not_played', $mono);
        $V['chain'] = null;
        lh_vote_next_write(lh_audio_next($V, array(), $playlist), lh_audio_clip_first($V));
        return;
    }
    $showPlaylist = $playlistName !== null && $S['playlistName'] === $playlistName ? $S['playlist'] : null;
    $shuffled = $targetIsOverride ? lh_shuffled($fpp, $showPlaylist) : lh_shuffled($fpp, $playlist);
    $res = $shuffled ? 'shuffled' : lh_vote_enqueue($V, $fpp, $targetName, $playlist, $chain['song'], $io, $targetIsOverride ? null : $chain, $targetIsOverride);
    if ($res === 'shuffled' || $res === 'missing' || $res === 'rejected') {
        lh_log('Not playing the winning song "' . $chain['song'] . '" after its intro (' . $res . ')');
        lh_vote_owe($V, $chain['roundId'], 'not_played', $mono);
    } else {
        $V['queued'] = array('roundId' => $chain['roundId'], 'name' => $chain['song'], 'chained' => true, 'media' => $chain['songMedia'] ?? lh_vote_media($playlist, $chain['song']));
    }
    $V['chain'] = null;
    lh_vote_next_write(lh_audio_next($V, array(), $playlist), lh_audio_clip_first($V));
}

/** Adds a result to send. At most 20 wait; the oldest goes first if Light Hunt stays out of reach. */
function lh_vote_owe(&$V, $roundId, $result, $mono)
{
    if ($roundId === null) {
        return; // the pairing that round belonged to ended
    }
    $V['results'][] = array('roundId' => $roundId, 'result' => $result, 'at' => $mono);
    lh_handoff_result($V, $roundId, $result);
    if (count($V['results']) > 20) {
        array_shift($V['results']);
    }
}

/** Sends owed results in order. A failure waits 10 seconds; Light Hunt's answer says whether voting just paused itself. */
function lh_vote_send_results(&$S, $key, $io, $mono)
{
    $V = &$S['vote'];
    while ($V['results'] && $mono >= $V['results'][0]['at'] && $mono >= $V['nextTry']) {
        $owed = $V['results'][0];
        $r = isset($owed['shoutId'])
            ? call_user_func($io['vote'], '/api/relay/shoutout/result', array('id' => $owed['shoutId'], 'result' => $owed['result']), $key)
            : call_user_func($io['vote'], '/api/relay/vote/result', array('roundId' => $owed['roundId'], 'result' => $owed['result']), $key);
        if ($r['code'] === 429) {
            $V['nextTry'] = $mono + max(LH_POLL_SECONDS, lh_retry_after(isset($r['retryAfter']) ? $r['retryAfter'] : 0));
            return;
        }
        if ($r['code'] === 0 || $r['code'] >= 500) {
            if (isset($owed['shoutId'])) {
                array_shift($V['results']);
                continue;
            }
            $V['results'][0]['at'] = $mono + LH_VOTE_RESULT_RETRY;
            return;
        }
        array_shift($V['results']);
        if (isset($owed['shoutId'])) {
            continue;
        }
        lh_handoff_ack($V, $owed);
        if ($r['code'] === 200 && isset($r['json']['paused']) && $r['json']['paused'] === true) {
            if ($S['votingFlag'] !== 'paused') {
                lh_log('Song voting paused itself: the show did not play the winning song 3 times in a row. Unpause it in Show tools on Light Hunt.');
            }
            $S['votingFlag'] = 'paused';
        }
    }
}

/** Light Hunt POST for song voting, with a shorter timeout than reports: a tick must not stall the show's now-playing line. */
function lh_vote_post($path, $payload, $key)
{
    return lh_http('POST', lh_base_url() . $path, array('Content-Type: application/json', 'Authorization: Bearer ' . $key),
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LH_VOTE_TIMEOUT);
}

/**
 * lh_tick for the poller loop. A tick that throws is logged once, not every 5 seconds all night, and
 * once more when ticks work again.
 */
function lh_safe_tick(&$S, $now, $io, $mono = null)
{
    try {
        lh_tick($S, $now, $io, $mono);
        if ($S['lastError'] !== null) {
            lh_log('Poller error cleared');
            $S['lastError'] = null;
        }
    } catch (\Throwable $e) {
        if ($S['lastError'] !== $e->getMessage()) {
            lh_log('Poller error: ' . $e->getMessage());
        }
        $S['lastError'] = $e->getMessage();
    }
}

/** True when this plugin has been uninstalled out from under a running poller: its file or data folder is gone. */
function lh_orphaned($daemonFile)
{
    return !is_file($daemonFile) || !is_dir(lh_data_dir());
}

/** True when a poller holds the lock. Opens read-only so the web user can check a lock the poller created as another user. */
function lh_daemon_running()
{
    $path = lh_file('daemon.lock');
    if (!is_file($path)) {
        return false;
    }
    $fh = @fopen($path, 'r');
    if (!$fh) {
        return false;
    }
    $free = flock($fh, LOCK_SH | LOCK_NB);
    if ($free) {
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return !$free;
}

/**
 * Starts the poller from a page request, only when fppd answers and wasn't stopped on purpose.
 * preStop.sh leaves a `stopped` marker that start.sh clears, so a page open in a browser cannot
 * bring the poller back while fppd is shutting down or stopped.
 */
function lh_start_poller()
{
    if (lh_daemon_running() || is_file(lh_file('stopped')) || !is_dir(lh_data_dir()) || lh_fpp_status() === null) {
        return;
    }
    exec('/bin/bash ' . escapeshellarg(dirname(__DIR__) . '/scripts/start.sh') . ' >/dev/null 2>&1 &');
}

function lh_pair_url($code)
{
    return lh_base_url() . '/relay/pair?code=' . rawurlencode($code);
}

// Show doctor: the readiness checks behind the plugin page's Show doctor tab.
require_once __DIR__ . '/doctor.php';
require_once __DIR__ . '/recovery.php';
require_once __DIR__ . '/shoutout.php';
require_once __DIR__ . '/audio.php';
// Schedule sync: opt-in nightly hours sync from FPP's /api/schedule to /api/relay/schedule.
require_once __DIR__ . '/schedule.php';
// "Only count my show": the stats-only switch and its daily hardware counts.
require_once __DIR__ . '/stats.php';
// Show-aware safe auto-update check: idle player and no show starting within buffer.
require_once __DIR__ . '/safe_update.php';

<?php
namespace LightHunt;

require_once __DIR__ . '/multisync.php';
require_once __DIR__ . '/fseq.php';
require_once __DIR__ . '/fppws.php';

/**
 * Phone audio, the player's side. Off until the owner turns it on in Show tools on Light Hunt. Two processes of their
 * own (audio-run.php) do the work, so nothing here can hold up the poller that queues songs or Falcon Player itself:
 *   clock  tells Light Hunt which song started when, in Light Hunt's time, so a phone can play the same song in step.
 *   songs  sends the show's sound files, once, at low priority.
 *
 * Every time below is in milliseconds on this player's monotonic clock, never on its wall clock: a Pi with no clock chip can be
 * hours off and can jump when it finds a time server. Falcon Player only reads out here. Nothing ever tells it to do anything.
 */
const LH_AUDIO_BEAT = 10000;      // a stop is repeated every three of these while a show runs, and a refused report waits one
const LH_AUDIO_SONG_BEAT = 4000;  // a playing song is reported again this often. Looks are a second apart, so that is every 4 to 5 s:
                                  // Light Hunt tells phones nothing plays after 15 s of silence, so one lost report is fine, two are not
const LH_AUDIO_MAX_MS = 600000;   // as in src/lib/audio/contract.ts: a song of over 10 minutes is not taken
const LH_AUDIO_WINDOW = 20000;    // a song's start is worked out from the last this many ms, so a slow sound card is followed
const LH_AUDIO_LAG = 60;          // Falcon Player's own reading can trail the sound by up to this much (its loop, the card's buffer)
const LH_AUDIO_MOVED = 250;       // a start that moved more than this is a new start: a seek, a pause, the song again
const LH_AUDIO_FLOOR = 15;        // error that no number of readings takes away: Falcon Player counts in steps of 10 ms
const LH_AUDIO_DRIFT = 0.0005;    // how far this clock can stray per ms: Linux may bend it by this much while it corrects the time
const LH_AUDIO_SKEW_MIN_SPAN = 60000.0; // minimum span (ms) before 2-parameter linear skew estimator activates
const LH_AUDIO_SKEW_MIN_SAMPLES = 8;    // minimum low-RTT samples before skew estimator activates
const LH_AUDIO_SKEW_MAX_PPM = 5000.0;   // safe clamp bound on estimated clock skew (+/- 5000 ppm)
const LH_AUDIO_SKEW_BUCKET = 3000.0;    // minimum spacing (ms) between stored skew history samples
const LH_AUDIO_SKEW_MAX_HIST = 48;      // bounded skew history buffer size
const LH_AUDIO_QUICK = 40;        // a reading that took at most twice this is quick. The first word about a song waits for one, for up to 1.5 seconds
const LH_AUDIO_NEVER = 900000;    // a show phone audio is not open for is asked about it this seldom: Light Hunt hears from every player
const LH_AUDIO_OFF = 60000;       // Light Hunt said off: ask again after this (LH_AUDIO_NEVER where phone audio is not open)
const LH_AUDIO_IDLE_BEAT = 420000; // on, and nothing plays: a stop is repeated this often, so a switch-off in Show tools is heard in daylight too
const LH_AUDIO_TYPES = array('mp3' => 'audio/mpeg'); // as in src/lib/audio/contract.ts: a phone that joins mid-song can't start any other file in the middle
const LH_AUDIO_MAX_BYTES = 20971520;
const LH_AUDIO_KEEP = 360000;      // the quickest answer about Light Hunt's clock is trusted this long: a 20 MB song takes 320 s to send during a show
const LH_AUDIO_SLOW = 65536;       // bytes a second for an upload while the show plays
const LH_AUDIO_TOLD = 3;            // exit code of the songs process when it was told to stop
const LH_AUDIO_CUT = -1;           // lh_audio_put: a show started during a fast upload

/**
 * The owner pressed "Stop sending" on this player. Nothing leaves it until they start it again here. An empty file is
 * the whole note, because it can be made on a card that is full, where a save with content can't.
 */
function lh_audio_stopped()
{
    return is_file(lh_file('audio-stopped'));
}

/**
 * The owner's switch in Show tools is on (they accepted the terms there): Light Hunt's last answer to a song-start report
 * said send: true. Only that starts the sending of songs. Nothing on this player or its network can.
 */
function lh_audio_site()
{
    return is_file(lh_file('audio-site.json'));
}

/** Phone audio is open for this show on Light Hunt, switched on or not: the same answer said open: true. The tab shows from then on. */
function lh_audio_open()
{
    return is_file(lh_file('audio-open.json'));
}

/**
 * Notes one word of Light Hunt's answer ('site' for send, 'open'), when it changes. Missing or anything but true is a no.
 * A no never depends on a save: the note is taken away, which also works on a card that is full. And a note that is gone
 * while this process still holds a yes was taken away by "Stop sending" on a card that could not save: it stays gone
 * until Light Hunt has said no once, or this process starts again.
 */
function lh_audio_flag(&$A, $name, $yes)
{
    $file = lh_file("audio-$name.json");
    $was = is_file($file);
    $held = $A[$name] ?? null;
    if ($yes === $was || ($yes && $held === true)) {
        $A[$name] = $yes && $was ? true : ($yes ? $held : false);
        return;
    }
    if ($yes ? !lh_write_json("audio-$name.json", array('on' => true, 'at' => gmdate('c')), 0644) : !@unlink($file)) {
        return; // tried again with the next answer
    }
    $A[$name] = $yes;
    if ($name === 'site') {
        lh_log($yes ? 'Phone audio is on in Show tools: this player sends its songs' : 'Phone audio is off in Show tools: no songs are sent');
    }
}

/** Paired and not stopped here: the player asks Light Hunt whether phone audio is on (a small question, every 15 minutes while it is not open for the show). */
function lh_audio_enabled()
{
    return lh_config() !== null && !lh_audio_stopped();
}

/** An upload address Light Hunt named. Never this player or the home network: Falcon Player's own API takes a PUT without a password from here. */
function lh_audio_upload_ok($url)
{
    if (!is_string($url)) return false;
    $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    if (getenv('LIGHTHUNT_BASE_URL') && preg_match('#^http://(127\.0\.0\.1|localhost)[:/]#', $url)) return true; // tests and the stand-in
    if (strpos($url, 'https://') !== 0 || $host === '' || $host === 'localhost' || strpos($host, '.') === false && strpos($host, ':') === false
        || preg_match('/\.(local|lan|home|internal|localdomain)$/', $host)) return false;
    return !filter_var($host, FILTER_VALIDATE_IP) || (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

/**
 * Names one pass over the songs. A new one starts when phone audio comes on, when the owner presses the button, and once
 * a day at noon where the show is, when no show runs: a song added since then is at Light Hunt before the evening.
 * The show's own time zone (lh_show_zone), not PHP's: on the command line PHP has none set and counts in UTC, and noon
 * in UTC is 11 PM in Sydney, in the middle of the show. The plugin page gets the same answer as the poller this way.
 * ponytail: a song added after noon waits for the button or the next noon; phones stay quiet for it meanwhile.
 */
function lh_audio_request($now = null)
{
    $day = (new \DateTimeImmutable('@' . (($now ?? time()) - 43200)))->setTimezone(new \DateTimeZone(lh_show_zone()))->format('Y-m-d');
    return (lh_read_json('audio.json')['request'] ?? 'auto') . '@' . $day;
}

/** This player's monotonic clock in ms. A float, also on a 32-bit Pi. */
function lh_audio_ms()
{
    return hrtime(true) / 1e6;
}

/* ---------- Which song started when ---------- */

function lh_audio_new()
{
    return array(
        'key' => null, 'rejected' => null,
        // What Falcon Player names now, since when, and when it last named another song. 'play' is what Light Hunt is told.
        'song' => null, 'since' => 0.0, 'before' => null, 'looked' => null, 'last' => null, 'play' => null,
        'reads' => array(), 'odd' => array(), 'unsure' => false,
        'shout' => null, // active lighthunt-say-<uuid>.wav clip tracked while stopped between songs
        'shoutLooked' => null, 'shoutEndedAt' => null,
        'samples' => array(), 'sent' => null, 'nextTry' => 0.0, 'fails' => 0, 'askAt' => null, 'old' => false,
        'told' => null, // the last play Light Hunt took as playing. Not kept over a restart: a stop then names none, and always counts
        'doubt' => false, // a "playing" report got no clear answer: Light Hunt may know a play this player is not sure of
        'best' => null,   // the narrowest answer about Light Hunt's clock so far, kept for as long as it still tells something
        'skewSamples' => array(), 'skewPpm' => 0.0, 'skewDrift' => LH_AUDIO_DRIFT,
    );
}

/**
 * When a song started, from readings of its position. A reading says the start was at most (answer came in) - (position): a slow
 * answer or a late position only makes that later. So the earliest one is the best one, however busy the player is.
 */
function lh_audio_start($reads)
{
    return min(array_column($reads, 'most')) - min(array_column($reads, 'half'));
}

/**
 * Does a reading fit the ones before it? 0 when it does, else how many ms the start would have to move. Slow readings only say
 * the start was somewhere in their round trip, so a quick one inside that is no surprise.
 */
function lh_audio_misfit($read, $reads)
{
    $latest = min(array_column($reads, 'most'));
    if ($read['least'] - LH_AUDIO_LAG > $latest) {
        return $read['least'] - LH_AUDIO_LAG - $latest;
    }
    return min(0, $read['most'] + 2 * LH_AUDIO_LAG - max(array_column($reads, 'least')));
}

/** Extracts a shout-out UUID from `lighthunt-say-<uuid>.wav`, or null. */
function lh_audio_shoutout_id($report)
{
    $name = basename((string) ($report['mediaFilename'] ?? ''));
    return preg_match('/^lighthunt-say-([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.wav$/i', $name, $m) === 1
        ? strtolower($m[1]) : null;
}

/** Tracks an active shout-out clip in `$A['shout']` while keeping song transition state untouched. */
function lh_audio_follow_shoutout(&$A, $fpp, $report, $a, $b, $behind)
{
    $id = $report['state'] === 'playing' ? lh_audio_shoutout_id($report) : null;
    $ms = $fpp['milliseconds_elapsed'] ?? null;
    if ($id === null || !is_numeric($ms)) {
        $A['shout'] = null;
        return;
    }
    $s = is_array($A['shout']) && $A['shout']['id'] === $id
        ? $A['shout']
        : array('id' => $id, 'since' => $b, 'before' => $A['looked'], 'reads' => array(), 'startedAt' => null, 'durationMs' => null);
    if ($ms >= 30) {
        // Ignore stale position carried over from the previous song (seen for up to ~0.7 s on FPP 10.2).
        if ($s['before'] !== null && $b - $s['since'] < 2000 && $b - $ms < $s['before'] - 300) {
            $s['reads'] = array();
            $s['startedAt'] = null;
            $s['durationMs'] = null;
            $A['shout'] = $s;
            return;
        }
        $read = array('at' => $b, 'least' => $a - $ms + $behind, 'most' => $b - $ms + $behind, 'half' => ($b - $a) / 2);
        if ($s['reads'] && lh_audio_misfit($read, $s['reads']) != 0) {
            // Invalidate previously settled timing so a seek or restart never re-publishes a stale start.
            $s['reads'] = array();
            $s['startedAt'] = null;
            $s['durationMs'] = null;
        }
        $s['reads'][] = $read;
        $s['reads'] = array_slice($s['reads'], -20);
        // Same 3-read settling rule as songs so two agreeing stale reads can never publish a bogus start.
        if (count($s['reads']) >= 3) {
            $s['startedAt'] = lh_audio_start($s['reads']);
            $rawRem = $fpp['seconds_remaining'] ?? null;
            $rem = is_numeric($rawRem) ? (float) $rawRem : lh_seconds($rawRem);
            if ($rem !== null && $rem > 0) {
                $dur = (int) round($ms + $rem * 1000);
                if ($dur >= 500 && $dur <= 30000) {
                    $s['durationMs'] = $dur;
                }
            }
        }
    } elseif ($s['startedAt'] !== null) {
        // Clip restarted below playable threshold: invalidate prior start until it settles again.
        $s['reads'] = array();
        $s['startedAt'] = null;
        $s['durationMs'] = null;
    }
    $A['shout'] = $s;
}

/**
 * Takes in one look at Falcon Player, asked at $a and answered at $b. For a moment after a change Falcon Player can show the
 * song before, or the new song with the old one's position (up to 0.7 seconds, seen on 10.2), so a start counts only when three
 * looks in a row agree, and a song that was on before needs longer. $behind is how many ms the lights run behind that
 * position (lh_audio_shift): a phone is for someone watching the lights, so the start told is the lights' start.
 */
function lh_audio_follow(&$A, $fpp, $a, $b, $behind = 0)
{
    $wasShout = is_array($A['shout'] ?? null);
    $report = lh_build_report($fpp);
    lh_audio_follow_shoutout($A, $fpp, $report, $a, $b, $behind);
    $inShout = is_array($A['shout'] ?? null);
    if ($inShout) {
        $A['shoutLooked'] = $a;
        $A['shoutEndedAt'] = null;
    } elseif ($wasShout) {
        $A['shoutEndedAt'] = $b;
    }
    $ms = $fpp['milliseconds_elapsed'] ?? null; // Falcon Player 8 and newer
    $playing = $report['state'] === 'playing' && isset($report['mediaFilename']) && !lh_shout_is_clip($report);
    $A['old'] = $playing && !is_numeric($ms);
    $song = $playing && !$A['old'] ? $report['mediaFilename'] : null;
    if ($song !== $A['song']) {
        $A['before'] = $A['song'] !== null ? $A['looked'] : ($song !== null ? ($A['shoutLooked'] ?? null) : null);
        $A['song'] = $song;
        $A['since'] = $b;
        $A['reads'] = $A['odd'] = array();
        if ($song !== null) {
            $A['shoutLooked'] = null;
        }
    }
    $A['looked'] = $a;
    // The song that was just told, named again after a gap: the same play, or the song once more? Nothing is said until the
    // readings show it. Without this the old start went out again, a second into the song's second play.
    $A['unsure'] = $A['play'] !== null && $A['play']['name'] === $song && count($A['reads']) < 3 && $b - $A['since'] < 3000;
    if ($A['play'] !== null && $A['play']['name'] !== $song && ($inShout || $b - $A['since'] >= ($song === null ? 500 : 2000))) {
        $A['play'] = null; // a gap between two songs is shorter than that; a shout-out ends the previous song at once
    }
    // Below 30 ms the sound has not come out yet: Falcon Player holds the position at 0 until it does.
    if ($song === null || $ms < 30) {
        return;
    }
    $read = array('at' => $b, 'least' => $a - $ms + $behind, 'most' => $b - $ms + $behind, 'half' => ($b - $a) / 2);
    if ($A['before'] !== null && $b - $A['since'] < 2000 && $b - $ms < $A['before'] - 300) {
        return; // started before the song before it was over: that is the old song's position
    }
    if ($A['reads'] && lh_audio_misfit($read, $A['reads']) != 0) {
        if (count($A['reads']) < 3 && ($A['play'] === null || $A['play']['name'] !== $song)) {
            // Not yet settled: one stale first reading (e.g. right after a shout-out) must not hold the new song in a 1.2 s odd-buffer.
            $A['reads'] = array($read);
            $A['odd'] = array();
            return;
        }
        if ($A['odd'] && lh_audio_misfit($read, $A['odd']) != 0) {
            $A['odd'] = array();
        }
        $A['odd'][] = $read;
        if (count($A['odd']) < 3 || $b - $A['odd'][0]['at'] < 1200) {
            return;
        }
        $A['reads'] = $A['odd'];
    } else {
        $A['reads'][] = $read;
    }
    $A['odd'] = array();
    $A['reads'] = array_values(array_filter(array_slice($A['reads'], -60), function ($r) use ($b) { return $b - $r['at'] <= LH_AUDIO_WINDOW; }));
    if (count($A['reads']) < 3) {
        return;
    }
    // The sound can fall behind in the middle of a song by less than LH_AUDIO_LAG (a sound card that ran dry for a moment).
    // No reading is odd then, and the earliest one would keep the old start for the whole window, 19 seconds. So a reading
    // goes when the last five looks all say the song cannot have started that early. Five and not three: a position can be
    // stale by 50 ms, and three stale ones in a row are common enough to throw good readings away. The newest always stays.
    $late = min(array_column(array_slice($A['reads'], -5), 'least')) - LH_AUDIO_FLOOR;
    $A['reads'] = array_values(array_filter($A['reads'], function ($r) use ($late) { return $r['most'] >= $late; }));
    $start = lh_audio_start($A['reads']);
    if ($A['play'] !== null && $A['play']['name'] === $song && abs($start - $A['play']['start']) <= LH_AUDIO_MOVED) {
        $A['play']['start'] = $start;
        $A['unsure'] = false;
        $A['shoutEndedAt'] = null;
        return;
    }
    $A['unsure'] = $A['play'] !== null;
    // Three slow answers in a row can all be late by most of their round trip (115 ms was seen in a simulated evening). Half a
    // second more for a quick one costs a listener less than a start that far off.
    $age = $b - $A['reads'][0]['at'];
    if ($age >= ($song === $A['last'] ? 1200 : 150) && ($age >= 1500 || min(array_column($A['reads'], 'half')) <= LH_AUDIO_QUICK)) {
        $A['play'] = array('name' => $song, 'instance' => 'fpp-' . bin2hex(random_bytes(8)), 'start' => $start);
        $A['unsure'] = false;
        $A['last'] = $song;
        $A['shoutEndedAt'] = null;
    }
}

/** How long to wait before the next look, in ms: fast around changes and 250 ms mid-song (4x faster skip detection), seldom when off. */
function lh_audio_pause($A, $fpp, $now)
{
    if ($A['song'] !== null) {
        if ($A['play'] === null || $A['play']['name'] !== $A['song'] || $A['unsure']) {
            // Ten looks a second settle a start. A song that is named but never gets one (its position stays at 0, a
            // sequence that waits) is not worth that for long.
            return $now - $A['since'] < 8000 ? 100 : 1000;
        }
        if ($A['odd']) {
            // Mid-song seek or slip: fast-poll from the first odd reading so seeks settle in ~1.2 s instead of 3+ s.
            return $now - $A['odd'][0]['at'] < 8000 ? 100 : 1000;
        }
        if ($A['reads'] && end($A['reads'])['least'] - LH_AUDIO_FLOOR > min(array_column($A['reads'], 'most'))) {
            return 150; // the newest look says the song started later than an earlier one did: a slip, or a stale position
        }
        $left = 1000 * (lh_seconds($fpp['seconds_remaining'] ?? null) ?? 10);
        return count($A['reads']) < 10 || $left < 3500 ? 150 : 250;
    }
    if (is_array($A['shout'] ?? null)) {
        if (($A['shout']['startedAt'] ?? null) === null) {
            return 100;
        }
        $rawRem = $fpp['seconds_remaining'] ?? null;
        $remSec = is_numeric($rawRem) ? (float) $rawRem : lh_seconds($rawRem);
        $left = $remSec !== null ? 1000 * $remSec : (is_int($A['shout']['durationMs'] ?? null) ? ($A['shout']['startedAt'] + $A['shout']['durationMs'] - $now) : 10000);
        if ($left < 2000) {
            return 100;
        }
        return count($A['shout']['reads'] ?? array()) < 10 || $left < 3500 ? 150 : 250;
    }
    if (($A['shoutEndedAt'] ?? null) !== null && $now - $A['shoutEndedAt'] < 5000 && !$A['old']) {
        return 100;
    }
    return !$fpp || $A['old'] || lh_build_report($fpp)['state'] === 'off' ? 2000 : ($now - $A['since'] < 60000 ? 200 : 1000);
}

/* ---------- Light Hunt's clock ---------- */

/**
 * Updates the bounded 2-parameter linear clock-skew estimator (skewPpm, skewDrift) from low-RTT samples.
 * Stays inactive (skewPpm = 0, skewDrift = LH_AUDIO_DRIFT) until low-RTT samples span >= 60 s with >= 8 samples.
 */
function lh_audio_skew_update(&$A, $new)
{
    $hist = isset($A['skewSamples']) && is_array($A['skewSamples']) ? $A['skewSamples'] : array();
    $nowAt = (float) $new['at'];
    $newWidth = (float) $new['most'] - (float) $new['least'];
    if ($hist) {
        $prev = end($hist);
        $stepDt = max(0.0, $nowAt - (float) $prev['at']);
        $maxStep = $stepDt * 0.0055 + 10.0;
        if ((float) $new['most'] < (float) $prev['least'] - $maxStep || (float) $new['least'] > (float) $prev['most'] + $maxStep) {
            // Step jump exceeds +/- 5500 ppm: reset skew history cleanly.
            $A['skewSamples'] = array($new);
            $A['skewPpm'] = 0.0;
            $A['skewDrift'] = LH_AUDIO_DRIFT;
            return;
        }
        if ($nowAt - (float) $prev['at'] < LH_AUDIO_SKEW_BUCKET) {
            $prevWidth = (float) $prev['most'] - (float) $prev['least'];
            if ($newWidth < $prevWidth * 0.75) {
                $hist[count($hist) - 1] = $new;
            }
        } else {
            $hist[] = $new;
        }
    } else {
        $hist[] = $new;
    }

    $cutoff = $nowAt - LH_AUDIO_KEEP;
    $hist = array_values(array_filter($hist, function ($item) use ($cutoff) {
        return (float) $item['at'] >= $cutoff;
    }));
    if (count($hist) > LH_AUDIO_SKEW_MAX_HIST) {
        $hist = array_slice($hist, -LH_AUDIO_SKEW_MAX_HIST);
    }
    $A['skewSamples'] = $hist;

    $minWidth = INF;
    foreach ($hist as $item) {
        $w = (float) $item['most'] - (float) $item['least'];
        if ($w < $minWidth) {
            $minWidth = $w;
        }
    }
    $rttGate = min(600.0, $minWidth * 2.5 + 40.0);
    $low = array();
    foreach ($hist as $item) {
        if ((float) $item['most'] - (float) $item['least'] <= $rttGate) {
            $low[] = $item;
        }
    }

    if (count($low) < LH_AUDIO_SKEW_MIN_SAMPLES || ((float) end($low)['at'] - (float) $low[0]['at']) < LH_AUDIO_SKEW_MIN_SPAN) {
        $A['skewPpm'] = 0.0;
        $A['skewDrift'] = LH_AUDIO_DRIFT;
        return;
    }

    if (count($low) > 32) {
        $low = array_slice($low, -32);
    }
    $slopes = array();
    $hullMin = -INF;
    $hullMax = INF;
    $n = count($low);
    for ($i = 0; $i < $n - 1; $i++) {
        $si = $low[$i];
        $ti = (float) $si['at'];
        $mi = ((float) $si['least'] + (float) $si['most']) / 2.0;
        for ($j = $i + 1; $j < $n; $j++) {
            $sj = $low[$j];
            $dt = (float) $sj['at'] - $ti;
            if ($dt < 10000.0) {
                continue;
            }
            $mj = ((float) $sj['least'] + (float) $sj['most']) / 2.0;
            $slopes[] = ($mj - $mi) / $dt;
            if ($dt >= 15000.0) {
                $loRate = ((float) $sj['least'] - (float) $si['most']) / $dt;
                $hiRate = ((float) $sj['most'] - (float) $si['least']) / $dt;
                if ($loRate > $hullMin) $hullMin = $loRate;
                if ($hiRate < $hullMax) $hullMax = $hiRate;
            }
        }
    }
    if (!$slopes) {
        $A['skewPpm'] = 0.0;
        $A['skewDrift'] = LH_AUDIO_DRIFT;
        return;
    }
    sort($slopes);
    $cnt = count($slopes);
    $midIdx = intdiv($cnt, 2);
    $slopeEst = ($cnt % 2 === 1) ? $slopes[$midIdx] : ($slopes[$midIdx - 1] + $slopes[$midIdx]) / 2.0;
    $halfHull = 0.0;
    if ($hullMin > -INF && $hullMax < INF && $hullMin <= $hullMax) {
        $slopeEst = min($hullMax, max($hullMin, $slopeEst));
        $halfHull = ($hullMax - $hullMin) / 2.0;
    }
    $maxSlope = LH_AUDIO_SKEW_MAX_PPM / 1e6;
    $slopeEst = min($maxSlope, max(-$maxSlope, $slopeEst));

    $devs = array();
    foreach ($slopes as $sl) {
        $devs[] = abs($sl - $slopeEst);
    }
    sort($devs);
    $p90Idx = min(count($devs) - 1, (int) floor(count($devs) * 0.9));
    $dev90 = $devs[$p90Idx];
    $A['skewPpm'] = $slopeEst * 1e6;
    $A['skewDrift'] = max(LH_AUDIO_DRIFT, min(0.0025, max($halfHull, $dev90)));
}

/**
 * Keeps one answer: asked at $t0, answered at $t1. $server is Light Hunt's time in the middle of its work, and $took is how long
 * it worked. So that middle lies at least half of $took after we asked, and half of $took before we heard.
 */
function lh_audio_sample(&$A, $t0, $t1, $server, $took)
{
    $half = is_numeric($took) && $took > 0 && $took < $t1 - $t0 ? $took / 2 : 0;
    $new = array('at' => $t1, 'least' => $server - 0.5 - $t1 + $half, 'most' => $server + 0.5 - $t0 - $half);
    $A['samples'][] = $new;
    $A['samples'] = array_slice($A['samples'], -12);
    lh_audio_skew_update($A, $new);
    // The twelve newest answers cover under a minute. A line that turns slow one way for longer (this player's own upload of a
    // song, somebody's video call) makes every answer slow and off to one side. So the quickest answer is kept beside them, as
    // a time server does: it had the least room to be lopsided.
    $best = $A['best'] ?? null;
    $skewRate = max(-LH_AUDIO_SKEW_MAX_PPM, min(LH_AUDIO_SKEW_MAX_PPM, (float) ($A['skewPpm'] ?? 0.0))) / 1e6;
    $driftRate = max(LH_AUDIO_DRIFT, (float) ($A['skewDrift'] ?? LH_AUDIO_DRIFT));
    $dtBest = $best === null ? 0.0 : max(0.0, $t1 - $best['at']);
    $shiftBest = $dtBest * $skewRate;
    $stray = $dtBest * $driftRate;
    $fits = $best !== null && $best['least'] + $shiftBest - $stray <= $new['most'] && $best['most'] + $shiftBest + $stray >= $new['least'];
    // A new answer takes its place when it is about as quick (half as slow again is still "as quick": the fresher one wins),
    // when the kept one is too old to trust, or when the two contradict each other.
    if (!$fits || $t1 - $best['at'] > LH_AUDIO_KEEP || $new['most'] - $new['least'] <= ($best['most'] - $best['least']) * 1.5 + 10) {
        $best = $new;
    }
    $A['best'] = $best;
}

/**
 * Asymmetric WAN RTT clock clamp.
 * When NTP is verified healthy ($clockTrusted === true) and zero lies inside
 * [minDiffMs - minRttMs, minDiffMs], returns 0.0 to avoid biasing synced clocks
 * with asymmetric WAN queuing delay; otherwise returns minDiffMs - minRttMs / 2.
 */
function lh_clamp_asymmetric_wan_offset($minDiffMs, $minRttMs, $clockTrusted)
{
    if (!is_numeric($minDiffMs) || !is_numeric($minRttMs)) {
        return 0.0;
    }
    $diff = (float) $minDiffMs;
    $rtt = (float) $minRttMs;
    if ($clockTrusted === true && $diff >= 0.0 && ($diff - $rtt) <= 0.0) {
        return 0.0;
    }
    return $diff - ($rtt / 2.0);
}

/**
 * Checks whether local Linux NTP is synchronized (cached for 60 s).
 * Returns false on non-systemd environments or when status cannot be verified.
 */
function lh_ntp_is_healthy()
{
    static $cached = null;
    static $checkedAt = 0;
    $now = time();
    if ($cached !== null && ($now - $checkedAt) < 60) {
        return $cached;
    }
    $checkedAt = $now;
    $out = @exec('timedatectl show -p NTPSynchronized --value 2>/dev/null');
    $cached = is_string($out) && strtolower(trim($out)) === 'yes';
    return $cached;
}

/**
 * What to add to this player's clock to get Light Hunt's, and how far off that can be. One answer gives half its round trip.
 * Where the limits of several overlap is narrower than any one of them. Null before the first answer.
 * When $clockTrusted === true and $monoToWallMs is provided, applies lh_clamp_asymmetric_wan_offset to avoid asymmetric WAN bias.
 */
function lh_audio_offset($samples, $now, $best = null, $skewPpm = 0.0, $drift = LH_AUDIO_DRIFT, $clockTrusted = false, $monoToWallMs = null)
{
    $skewRate = max(-LH_AUDIO_SKEW_MAX_PPM, min(LH_AUDIO_SKEW_MAX_PPM, (float) $skewPpm)) / 1e6;
    $driftRate = max(LH_AUDIO_DRIFT, (float) $drift);
    $least = -INF;
    $most = INF;
    $kept = false;
    foreach (array_merge(array_reverse($samples), $best === null ? array() : array($best)) as $s) {
        $dt = max(0.0, $now - $s['at']);
        $shift = $dt * $skewRate;
        $stray = $dt * $driftRate;
        $l = max($least, $s['least'] + $shift - $stray);
        $m = min($most, $s['most'] + $shift + $stray);
        if ($l > $m) {
            break; // an older answer that no longer fits: the newer ones count
        }
        $least = $l;
        $most = $m;
        $kept = $s === $best;
    }
    if ($least === -INF) {
        return null;
    }
    $add = ($least + $most) / 2;
    if ($kept && !in_array($best, $samples, true)) {
        // Every newer answer was slower than the kept one, so the line has turned slow. The middle of the kept answer is then
        // the best guess, as far as the newer ones allow it: the middle of what a slow line leaves sits far to one side. An
        // estimate, as errorMs is: it takes this player's clock to stray far less than LH_AUDIO_DRIFT allows, which is the rule.
        $bestShift = max(0.0, $now - $best['at']) * $skewRate;
        $add = min($most, max($least, ($best['least'] + $best['most']) / 2 + $bestShift));
    }
    if ($clockTrusted === true && is_numeric($monoToWallMs)) {
        $m2w = (float) $monoToWallMs;
        $minDiffMs = $most - $m2w;
        $minRttMs = $most - $least;
        // Clamp only when zero lies inside [least - m2w, most - m2w]; otherwise retain $best skewed estimate or midpoint.
        if ($minDiffMs >= 0.0 && ($minDiffMs - $minRttMs) <= 0.0) {
            $add = min($most, max($least, lh_clamp_asymmetric_wan_offset($minDiffMs, $minRttMs, true) + $m2w));
        }
    }
    return array('add' => $add, 'error' => max($add - $least, $most - $add));
}

/* ---------- Telling Light Hunt ---------- */

/**
 * One look and, when it is time, one report. $io: 'status' => fn(): [asked, answered, FPP's status or null],
 * 'post' => fn(key, json): the same two times and ['code', 'json', 'retryAfter'], 'next' => fn(): file name or null,
 * 'shift' => fn(): ms the lights run behind, 'clipFirst' => fn(): bool (may be left out). Returns how many ms to wait before the next call.
 */
function lh_audio_tick(&$A, $io)
{
    $cfg = lh_config();
    if (!$cfg || $cfg['key'] === $A['rejected']) {
        return 5000;
    }
    if ($cfg['key'] !== $A['key']) {
        $A = array('key' => $cfg['key']) + ($A['key'] === null ? $A : lh_audio_new());
    }
    list($a, $b, $fpp) = call_user_func($io['status']);
    $fpp = is_array($fpp) ? $fpp : array();
    $uuid = lh_fpp_uuid($fpp);
    if (lh_fpp_is_remote($fpp) || ($uuid !== null && !empty($cfg['uuid']) && $cfg['uuid'] !== $uuid)) {
        return 5000; // the poller says why on the plugin page
    }
    if (lh_audio_old($fpp) !== null) {
        return 60000; // Falcon Player 7: nothing is asked and nothing is sent. Looked at again in case the player is updated.
    }
    lh_audio_follow($A, $fpp, $a, $b, call_user_func($io['shift']));
    // A player that needs long to answer is asked less often: looking never takes more than a fifth of its time.
    $wait = max(lh_audio_pause($A, $fpp, $b), 4 * ($b - $a));
    // Off on Light Hunt. A show that phone audio is not open for is asked again after 15 minutes, so the players of owners
    // who can't use it yet cost Light Hunt next to nothing. One it is open for (Light Hunt's answer says so): after a minute.
    // A press of the button on the Phone audio tab asks at once. Falcon Player is read every 5 seconds meanwhile, as the poller does.
    $press = lh_read_json('audio.json')['request'] ?? null;
    if (array_key_exists('press', $A) && $press !== $A['press']) {
        $A['askAt'] = null;
    }
    $A['press'] = $press;
    $again = lh_audio_open() ? 0 : LH_AUDIO_NEVER - LH_AUDIO_OFF;
    if ($A['askAt'] !== null && $b < $A['askAt'] + $again) {
        return max($wait, 5000);
    }
    if ($b < $A['nextTry'] || $A['odd'] || $A['unsure'] || ($A['play'] !== null && $A['play']['name'] !== $A['song'])) {
        return $wait; // no connection, or a song that is just changing: a doubtful start is worse than a late one
    }

    $play = $A['play'];
    $ntpHealthy = lh_ntp_is_healthy();
    $monoToWallMs = null;
    if ($ntpHealthy) {
        // Capture wall and monotonic clocks together AFTER timedatectl completes.
        $wallNowMs = microtime(true) * 1000.0;
        $monoNowMs = lh_audio_ms();
        $monoToWallMs = $wallNowMs - $monoNowMs;
    }
    $clock = lh_audio_offset($A['samples'], $b, $A['best'] ?? null, $A['skewPpm'] ?? 0.0, $A['skewDrift'] ?? LH_AUDIO_DRIFT, $ntpHealthy, $monoToWallMs);
    $fresh = count(array_filter($A['samples'], function ($s) use ($b) { return $b - $s['at'] < 45000; })); // more than three at one every 4 seconds, so the pace holds
    // A start in Light Hunt's time needs Light Hunt's time first. Nothing has been said about this song yet, so ask with a stop.
    // Only before the first word about a play: a song the phones already play is never stopped to ask the time.
    $told = $play !== null && $A['told'] === $play['instance'];
    $ask = $play !== null && ($clock === null || ($clock['error'] > 60 && $fresh < 3 && !$told));
    $doc = array('state' => $play !== null && !$ask ? 'playing' : 'stopped');
    if ($doc['state'] === 'playing') {
        // errorMs is an estimate and no longer a hard limit. $clock['error'] is the limit: half of the quickest round trip, less
        // Light Hunt's own work, as if the whole trip could have gone one way. Named in full it kept every phone quiet at a
        // show far from Light Hunt's server (150 ms from Australia). Half of it, a quarter of the trip, is what a phone names
        // for its own clock. In a simulation the real error passed it in 2.5% of reports near the server and 0.1% far away.
        $doc += array('name' => $play['name'], 'instance' => $play['instance'], 'startedAt' => round($play['start'] + $clock['add']),
            'errorMs' => (int) ceil($clock['error'] / 2 + min(array_column($A['reads'], 'half') ?: array(0)) + LH_AUDIO_FLOOR));
    }
    if ($doc['state'] === 'stopped' && $A['told'] !== null && !$A['doubt']) {
        // Which play stopped: the last one told as playing, never the one about to start. Light Hunt drops a stop for any
        // other play than the one it knows, so a stop that arrives late cannot silence the song after it.
        $doc['instance'] = $A['told'];
    }
    $shout = $A['shout'] ?? null;
    if ($doc['state'] === 'stopped' && is_array($shout) && $shout['startedAt'] !== null && $clock !== null) {
        $shoutPayload = array(
            'id' => $shout['id'],
            'startedAt' => round($shout['startedAt'] + $clock['add']),
            'errorMs' => (int) ceil($clock['error'] / 2 + min(array_column($shout['reads'], 'half') ?: array(0)) + LH_AUDIO_FLOOR),
        );
        if (is_int($shout['durationMs'])) {
            $shoutPayload['durationMs'] = $shout['durationMs'];
        }
        $doc['shoutout'] = $shoutPayload;
    }
    // The poller works out the next song every 5 seconds. A stop that was pressed since then is seen here first.
    $stopping = in_array(strtolower(trim((string) ($fpp['status_name'] ?? ''))), array('stopping gracefully', 'stopping now'), true);
    $doc['next'] = $stopping ? null : call_user_func($io['next']);
    // A shout-out clip plays before that song: without this a phone would start the song over the voice.
    if ($doc['next'] !== null && isset($io['clipFirst']) && call_user_func($io['clipFirst'])) {
        $doc['clipFirst'] = true;
    }
    $what = array($doc['state'], $doc['instance'] ?? null, $doc['next'], isset($doc['clipFirst']), $doc['shoutout']['id'] ?? null);
    $since = $A['sent'] === null ? INF : $b - $A['sent']['at'];
    // The first few answers sharpen the clock quickly. After that a song is repeated every 4 to 5 seconds, and a stop only while a show runs.
    // With nothing playing, a show that has phone audio open still says "stopped" every 7 minutes: the answer tells it
    // when the owner switched off in Show tools, so an upload ends and nothing is read at noon. Others ask as before.
    $beat = ($play !== null || isset($doc['shoutout'])) ? ($fresh < 4 ? 2000 : LH_AUDIO_SONG_BEAT) : ($wait < 2000 ? 3 * LH_AUDIO_BEAT : (lh_audio_open() ? LH_AUDIO_IDLE_BEAT : INF));
    $moved = (isset($doc['startedAt'], $A['sent']['startedAt']) && abs($doc['startedAt'] - $A['sent']['startedAt']) > 20 && $since >= 1000)
        || (isset($doc['shoutout']['startedAt'], $A['sent']['shoutoutStartedAt']) && abs($doc['shoutout']['startedAt'] - $A['sent']['shoutoutStartedAt']) > 20 && $since >= 1000);
    if (!$ask && $A['sent'] !== null && $what === $A['sent']['what'] && $since < $beat && !$moved) {
        return $wait;
    }

    list($t0, $t1, $r) = call_user_func($io['post'], $cfg['key'], json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    $code = (int) $r['code'];
    $on = ($r['json']['on'] ?? null) === true;
    $server = $r['json']['serverTime'] ?? null;
    // On, but without the time: no use, and asking again at once would never end. That counts as a failed try.
    if ($code === 200 && ($r['json']['ok'] ?? null) === true && (!$on || is_numeric($server))) {
        $A['fails'] = 0;
        $A['doubt'] = false; // Light Hunt has this report, so what it knows is what this player knows
        if (is_numeric($server)) {
            lh_audio_sample($A, $t0, $t1, (float) $server, $r['json']['tookMs'] ?? 0);
        }
        lh_audio_flag($A, 'site', ($r['json']['send'] ?? null) === true);
        lh_audio_flag($A, 'open', ($r['json']['open'] ?? null) === true);
        $A['askAt'] = $on ? null : $t1 + LH_AUDIO_OFF;
        $A['sent'] = $on ? array('what' => $what, 'at' => $t1, 'startedAt' => $doc['startedAt'] ?? null, 'shoutoutStartedAt' => $doc['shoutout']['startedAt'] ?? null) : null;
        $A['told'] = $on && $doc['state'] === 'playing' ? $doc['instance'] : ($on ? $A['told'] : null);
        lh_audio_save($A, $on ? 'on' : 'off', $doc);
        return $ask && $on ? 50 : $wait;
    }
    if ($doc['state'] === 'playing' && ($code === 0 || $code === 429 || $code >= 500)) {
        // It may have arrived all the same (an answer that took too long). Then Light Hunt knows a play this player can't be
        // sure of, and a stop that named the play before it would be dropped. A stop with no name always counts.
        $A['doubt'] = true;
    }
    if ($code === 401 || $code === 404 || $code === 405) {
        lh_audio_flag($A, 'site', false);
        lh_audio_flag($A, 'open', false);
    }
    if ($code === 401) {
        $A['rejected'] = $cfg['key'];
        lh_audio_save($A, 'revoked', $doc);
    } elseif ($code === 404 || $code === 405) {
        $A['askAt'] = $t1 + 10 * LH_AUDIO_OFF; // a Light Hunt without phone audio
        lh_audio_save($A, 'off', $doc);
    } elseif ($code === 429) {
        // At least what Light Hunt asks for, and longer each time: an answer that names no wait is 2 seconds, and every 2 seconds
        // for a whole evening is too often.
        $A['nextTry'] = $t1 + max(1000 * lh_retry_after($r['retryAfter'] ?? 0), min(LH_AUDIO_BEAT, 500 * 2 ** min($A['fails'] + 1, 5)));
        if (++$A['fails'] === 3) {
            lh_audio_save($A, 'offline', $doc); // the page must not go on saying it works
        }
    } elseif ($code === 400 || $code === 413) {
        $A['nextTry'] = $t1 + LH_AUDIO_BEAT; // the same report would be refused again
        lh_audio_save($A, 'refused', $doc);
    } else {
        $A['fails']++;
        $A['nextTry'] = $t1 + min(LH_AUDIO_BEAT, 500 * 2 ** min($A['fails'], 5));
        if ($A['fails'] === 3) {
            lh_audio_save($A, 'offline', $doc);
        }
    }
    // Light Hunt is down or out of reach, and phone audio is not open for this show: back to asking as seldom as when all is
    // well, and to a look at Falcon Player every 5 seconds. Otherwise every paired player would ask every 10 seconds for as
    // long as an outage lasts. A show that uses phone audio keeps trying: its phones are waiting.
    if ($A['fails'] >= 3 && !lh_audio_open()) {
        $A['askAt'] = $t1 + LH_AUDIO_OFF;
    }
    return $wait;
}

/**
 * The last word when the clock process ends while phones may be playing ("Stop sending", Falcon Player stopping): one stop, so
 * they go quiet now and not when Light Hunt has heard nothing for 15 seconds. Not after an unpair: nothing is sent then.
 */
function lh_audio_bye($A, $io)
{
    $cfg = lh_config();
    if (!$cfg || $cfg['key'] !== $A['key'] || $A['key'] === $A['rejected'] || ($A['sent']['what'][0] ?? null) !== 'playing') {
        return false;
    }
    $doc = array('state' => 'stopped') + ($A['told'] !== null && !$A['doubt'] ? array('instance' => $A['told']) : array()) + array('next' => null);
    call_user_func($io['post'], $cfg['key'], json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    return true;
}

/** For the plugin page, and for this process if it is started again in the middle of a song: the same song stays the same play. */
function lh_audio_save($A, $result, $doc)
{
    lh_write_json('audio-live.json', array('result' => $result, 'updatedAt' => time(), 'name' => $doc['name'] ?? null, 'errorMs' => $doc['errorMs'] ?? null,
        'key' => $A['key'] === null ? null : hash('sha256', $A['key']), 'boot' => lh_audio_boot(), 'at' => lh_audio_ms(),
        'play' => $A['play'], 'last' => $A['last'], 'samples' => $A['samples'], 'best' => $A['best'] ?? null,
        'skewSamples' => $A['skewSamples'] ?? array(), 'skewPpm' => $A['skewPpm'] ?? 0.0, 'skewDrift' => $A['skewDrift'] ?? LH_AUDIO_DRIFT,
        'old' => $A['old']), 0644);
}

/** Changes with every start of the computer, when the monotonic clock starts over too. */
function lh_audio_boot()
{
    return trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id'));
}

/** The state to start with. What an earlier process knew counts for a minute, on the same pairing and the same start of the computer. */
function lh_audio_restore($now)
{
    $A = lh_audio_new();
    $was = lh_read_json('audio-live.json');
    $cfg = lh_config();
    if ($was && $cfg && ($was['key'] ?? null) === hash('sha256', $cfg['key']) && ($was['boot'] ?? null) === lh_audio_boot()
        && $was['at'] <= $now && $now - $was['at'] < 60000) {
        $A['play'] = $was['play'];
        $A['last'] = $was['last'];
        $A['samples'] = $was['samples'];
        if (isset($was['best']) && is_array($was['best'])) $A['best'] = $was['best'];
        if (isset($was['skewSamples']) && is_array($was['skewSamples'])) $A['skewSamples'] = $was['skewSamples'];
        if (isset($was['skewPpm']) && is_numeric($was['skewPpm'])) $A['skewPpm'] = (float) $was['skewPpm'];
        if (isset($was['skewDrift']) && is_numeric($was['skewDrift'])) $A['skewDrift'] = (float) $was['skewDrift'];
        $A['since'] = $now;
    }
    return $A;
}

/**
 * Is this the show's last song? Then no next song is named: phones start the next one by themselves, and would play a
 * second or two of a song the show never plays. True for a graceful stop, a schedule that ends during this song (it is cut
 * off or allowed to finish, by its stop type), and a "stop after this loop" on the loop's last row. The last row of a
 * playlist that does not repeat needs nothing here: lh_next_items names nothing after it. Pure.
 */
function lh_audio_ending($fpp, $report, $playlist, $now)
{
    $status = strtolower(trim((string) ($fpp['status_name'] ?? '')));
    if ($status === 'stopping gracefully' || $status === 'stopping now') {
        return true;
    }
    $index = (int) ($fpp['current_playlist']['index'] ?? 0);
    $last = $index >= count((array) ($playlist['leadIn'] ?? array())) + count((array) ($playlist['mainPlaylist'] ?? array()));
    if ($status === 'stopping gracefully after loop') {
        return $last;
    }
    // A playlist that plays a set number of loops stops after the last one, and the status does not say which loop this is.
    // So no next song on the last row of any of them: a phone then fetches the first song a moment later, which costs nothing.
    if ($last && is_array($playlist) && (int) ($playlist['loopCount'] ?? 0) > 0) {
        return true;
    }
    $entry = $fpp['scheduler']['currentPlaylist'] ?? array();
    $end = (int) (($entry['actualEndTime'] ?? 0) ?: ($entry['scheduledEndTime'] ?? 0));
    $left = $report['remaining'] ?? null;
    // Stop type 2 is "after this loop": Falcon Player then says so in its status, which is handled above.
    return $end > 0 && $left !== null && ($entry['playlistName'] ?? null) === ($fpp['current_playlist']['playlist'] ?? '')
        && in_array((int) ($entry['stopType'] ?? -1), array(0, 1), true) && $now + $left >= $end - 1; // both count in whole seconds
}

/** The file that plays next, for the phone to fetch early. Asked by the poller, which knows what visitors picked. Pure. */
function lh_audio_next($V, $report, $playlist)
{
    $chain = $V['chain'];
    $name = $V['queued']['name'] ?? null;
    $media = $V['queued']['media'] ?? null;
    if ($chain !== null) {
        $forIntro = empty($chain['playing']) && strpos($chain['intro'], LH_SHOUT_PREFIX) !== 0;
        $name = $forIntro ? $chain['intro'] : $chain['song'];
        $media = $forIntro ? ($chain['introMedia'] ?? null) : ($chain['songMedia'] ?? null);
    }
    if ($name === null) {
        return $report['upNext'][0]['mediaFilename'] ?? ($V['shoutNext'] ?? null);
    }
    if (is_string($media) && $media !== '') {
        return lh_clip($media);
    }
    foreach ((array) ($playlist['mainPlaylist'] ?? array()) as $entry) {
        $row = lh_vote_row($entry);
        if ($row !== null && $row['name'] === $name) {
            return $row['media'] === null ? null : lh_clip($row['media']);
        }
    }
    return null;
}

/** Does a shout-out clip that has not started yet come before that file? Pure. */
function lh_audio_clip_first($V)
{
    $chain = $V['chain'];
    // 'say' is a clip that waits for the song to end, with a voted song behind it or on its own.
    return ($V['say'] ?? null) !== null || ($chain !== null && empty($chain['playing']) && strpos($chain['intro'], LH_SHOUT_PREFIX) === 0);
}

/**
 * Converts a parsed FPP MultiSync event (from lh_multisync_parse or lh_multisync_parse_any) into an FPP
 * status array suitable for lh_audio_follow() / lh_build_report(), preserving metadata fields
 * (version, uuid, mode_name, current_playlist) from an optional base status.
 *
 * For sequence events ('type' === 'sequence'), converts frame * stepMs using IEEE-754 float64
 * arithmetic (32-bit PHP int32-safe on long sequences) via lh_fseq_step_ms().
 * Returns null for 'open'/'prepare' or invalid events. Pure (apart from read-only FSEQ header lookup).
 */
function lh_audio_multisync_to_status($event, $base = null, $seqDir = null)
{
    if (!is_array($event) || !isset($event['action']) || !is_string($event['action'])) {
        return null;
    }
    $action = $event['action'];
    $type = isset($event['type']) && is_string($event['type']) ? $event['type'] : 'media';
    $out = is_array($base) ? $base : array();

    if ($action === 'start' || $action === 'sync') {
        $file = isset($event['file']) && is_string($event['file']) ? $event['file'] : '';
        if ($file === '') {
            return null;
        }
        if ($type === 'sequence') {
            $frameRaw = $event['frame'] ?? null;
            if (!is_numeric($frameRaw)) {
                return null;
            }
            $frame = (float) $frameRaw;
            if (is_nan($frame) || !is_finite($frame) || $frame < 0.0) {
                return null;
            }
            $msFloat = null;
            $safeFile = str_replace('\\', '/', $file);
            if (!in_array('..', explode('/', $safeFile), true) && strpos($safeFile, '/') !== 0) {
                $baseDir = is_string($seqDir) && $seqDir !== '' ? rtrim($seqDir, '/') : (lh_media_dir() . '/sequences');
                $stepMs = lh_fseq_step_ms($baseDir . '/' . $safeFile);
                if ($stepMs !== null && $stepMs >= 1) {
                    $msFloat = $frame * (float) $stepMs;
                }
            }
            if ($msFloat === null) {
                $sec = isset($event['seconds']) && is_numeric($event['seconds']) ? (float) $event['seconds'] : -1.0;
                if (is_nan($sec) || !is_finite($sec) || $sec < 0.0) {
                    return null;
                }
                $msFloat = $sec * 1000.0;
            }
            $msRounded = round($msFloat);
            $ms = $msRounded <= (float) PHP_INT_MAX ? (int) $msRounded : $msRounded;
            if (($out['current_sequence'] ?? '') !== $file) {
                $out['current_song'] = '';
                unset($out['seconds_remaining']);
            }
            $out['status_name'] = 'playing';
            $out['current_sequence'] = $file;
            $out['milliseconds_elapsed'] = $ms;
            $out['seconds_played'] = sprintf('%.0f', floor($msRounded / 1000.0));
            return $out;
        }

        $sec = isset($event['seconds']) && is_numeric($event['seconds']) ? (float) $event['seconds'] : -1.0;
        if (is_nan($sec) || !is_finite($sec) || $sec < 0.0) {
            return null;
        }
        $ms = (int) round($sec * 1000.0);
        if (($out['current_song'] ?? '') !== $file) {
            $out['current_sequence'] = '';
            unset($out['seconds_remaining']);
        }
        $out['status_name'] = 'playing';
        $out['current_song'] = $file;
        $out['milliseconds_elapsed'] = $ms;
        $out['seconds_played'] = (string) intdiv($ms, 1000);
        return $out;
    }

    if ($action === 'stop') {
        $out['status_name'] = 'idle';
        $out['current_song'] = '';
        $out['current_sequence'] = '';
        $out['milliseconds_elapsed'] = 0;
        $out['seconds_played'] = '0';
        $out['seconds_remaining'] = '0';
        return $out;
    }

    return null;
}

/**
 * Merges a freshly received MultiSync media or sequence event with an HTTP /api/fppd/status reading.
 * Prefers the HTTP reading when it already reflects the MultiSync state (preserving exact
 * HTTP RTT bounds for lh_audio_follow), and applies the MultiSync event immediately whenever
 * HTTP failed or lags behind a song start, stop, or mid-song seek. Pure.
 */
function lh_audio_multisync_merge($fpp, $event, $fallbackBase = null, $seqDir = null)
{
    if (!is_array($event)) {
        return $fpp;
    }
    $msStatus = lh_audio_multisync_to_status($event, is_array($fpp) ? $fpp : $fallbackBase, $seqDir);
    if ($msStatus === null) {
        return $fpp;
    }
    if (!is_array($fpp)) {
        return $msStatus;
    }
    $action = $event['action'] ?? null;
    $type = isset($event['type']) && is_string($event['type']) ? $event['type'] : 'media';
    $report = lh_build_report($fpp);
    if ($action === 'stop') {
        return $report['state'] === 'playing' ? $msStatus : $fpp;
    }
    if ($action === 'start' || $action === 'sync') {
        $field = $type === 'sequence' ? 'current_sequence' : 'current_song';
        if ($report['state'] !== 'playing' || ($fpp[$field] ?? '') !== $event['file']) {
            return $msStatus;
        }
        if ($action === 'sync' && isset($fpp['milliseconds_elapsed']) && is_numeric($fpp['milliseconds_elapsed'])
            && abs((float) $fpp['milliseconds_elapsed'] - (float) $msStatus['milliseconds_elapsed']) > LH_AUDIO_MOVED) {
            return $msStatus;
        }
    }
    return $fpp;
}

/**
 * Merges an FPP 10.3+ /fppdws?quiet=1 wake event with a confirming localhost HTTP /api/fppd/status reading.
 * Prefers the confirming HTTP reading (with tight [a, b] bounds) when fast and consistent with WS;
 * falls back to WS status with [wsAt - 2, wsAt] bounds whenever HTTP fails, is slow, or lags behind WS.
 * Returns [a, b, status]. Pure.
 */
function lh_audio_ws_merge($fpp, $wsStatus, $wsAt, $a, $b, $fallbackBase = null)
{
    if (!is_array($wsStatus)) {
        return array($a, $b, $fpp);
    }
    $base = is_array($fpp) ? $fpp : (is_array($fallbackBase) ? $fallbackBase : array());
    $wsMerged = $wsStatus + $base;
    $wsB = is_numeric($wsAt) ? (float) $wsAt : (float) $b;
    $wsA = $wsB - 2.0;
    if (!is_array($fpp)) {
        return array($wsA, $wsB, $wsMerged);
    }
    $httpRep = lh_build_report($fpp);
    $wsRep = lh_build_report($wsMerged);
    if ($wsRep['state'] !== 'playing') {
        return $httpRep['state'] === 'playing' ? array($wsA, $wsB, $wsMerged) : array($a, $b, $fpp);
    }
    $wsSong = (string) ($wsMerged['current_song'] ?? '');
    $wsSeq = (string) ($wsMerged['current_sequence'] ?? '');
    if ($httpRep['state'] !== 'playing'
        || ($wsSong !== '' && ($fpp['current_song'] ?? '') !== $wsSong)
        || ($wsSong === '' && $wsSeq !== '' && ($fpp['current_sequence'] ?? '') !== $wsSeq)) {
        return array($wsA, $wsB, $wsMerged);
    }
    if (isset($wsMerged['milliseconds_elapsed']) && is_numeric($wsMerged['milliseconds_elapsed'])) {
        if (!isset($fpp['milliseconds_elapsed']) || !is_numeric($fpp['milliseconds_elapsed'])
            || abs((float) $fpp['milliseconds_elapsed'] - (float) $wsMerged['milliseconds_elapsed']) > LH_AUDIO_MOVED
            || ((float) $b - (float) $a) > 2.0 * LH_AUDIO_QUICK) {
            return array($wsA, $wsB, $wsMerged);
        }
    }
    return array($a, $b, $fpp);
}

/**
 * Zero-delay IPC bus path between the poller (lighthunt-daemon.php) and audio-run.php.
 * Lives in /dev/shm/lighthunt-vote-next.json in RAM when available, falling back to the state dir.
 */
function lh_vote_next_path($dir = null)
{
    if (is_string($dir) && $dir !== '') {
        return rtrim($dir, '/') . '/lighthunt-vote-next.json';
    }
    $shm = getenv('LIGHTHUNT_SHM_DIR') ?: '/dev/shm';
    return is_dir($shm) && is_writable($shm)
        ? rtrim($shm, '/') . '/lighthunt-vote-next.json'
        : lh_data_dir() . '/lighthunt-vote-next.json';
}

/**
 * Atomically publishes the newly queued or cleared next song & clipFirst flag so audio-run.php
 * picks it up in < 100 ms instead of waiting up to 5 seconds for the next status.json refresh.
 */
function lh_vote_next_write($nextMedia, $clipFirst, $dir = null, $now = null)
{
    $path = lh_vote_next_path($dir);
    $parent = dirname($path);
    if (!is_dir($parent) || !is_writable($parent)) {
        return false;
    }
    $payload = array(
        'nextMedia' => is_string($nextMedia) && $nextMedia !== '' ? $nextMedia : null,
        'clipFirst' => (bool) $clipFirst,
        'at' => $now !== null ? (float) $now : microtime(true),
    );
    $tmp = $path . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    $old = umask(0077);
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $ok = $body !== false && @file_put_contents($tmp, $body) === strlen($body);
    umask($old);
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** Reads the fresh vote-next IPC file if present and < $maxAge seconds old; otherwise null. */
function lh_vote_next_read($dir = null, $now = null, $maxAge = 30.0)
{
    $path = lh_vote_next_path($dir);
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($data) || !isset($data['at']) || !is_numeric($data['at'])) {
        return null;
    }
    $t = $now !== null ? (float) $now : microtime(true);
    $at = (float) $data['at'];
    if ($t - $at >= $maxAge || $at > $t + 5.0) {
        return null;
    }
    $nextMedia = isset($data['nextMedia']) && is_string($data['nextMedia']) && $data['nextMedia'] !== '' ? $data['nextMedia'] : null;
    return array(
        'nextMedia' => $nextMedia,
        'clipFirst' => !empty($data['clipFirst']),
        'at' => $at,
    );
}

/**
 * RAM-only tmpfs path for MultiSync PREPARE/OPEN next-song hints (/dev/shm/lighthunt-prepare-next.json).
 * Returns null when /dev/shm is unavailable (never falls back to SD card: zero SD card wear).
 */
function lh_prepare_next_path($dir = null)
{
    if (is_string($dir) && $dir !== '') {
        return rtrim($dir, '/') . '/lighthunt-prepare-next.json';
    }
    $shm = getenv('LIGHTHUNT_SHM_DIR') ?: '/dev/shm';
    return is_dir($shm) && is_writable($shm)
        ? rtrim($shm, '/') . '/lighthunt-prepare-next.json'
        : null;
}

/** Atomically writes the MultiSync PREPARE/OPEN next-song hint to tmpfs (.tmp + rename, zero SD wear). */
function lh_prepare_next_write($nextMedia, $dir = null, $now = null)
{
    $path = lh_prepare_next_path($dir);
    if ($path === null) {
        return false;
    }
    $parent = dirname($path);
    if (!is_dir($parent) || !is_writable($parent)) {
        return false;
    }
    $payload = array(
        'nextMedia' => is_string($nextMedia) && $nextMedia !== '' ? $nextMedia : null,
        'at' => $now !== null ? (float) $now : microtime(true),
    );
    $tmp = $path . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    $old = umask(0077);
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $ok = $body !== false && @file_put_contents($tmp, $body) === strlen($body);
    umask($old);
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** Reads the fresh prepare-next IPC file if present and < $maxAge seconds old (default 15 s); else null. */
function lh_prepare_next_read($dir = null, $now = null, $maxAge = 15.0)
{
    $path = lh_prepare_next_path($dir);
    if ($path === null) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($data) || !isset($data['at']) || !is_numeric($data['at'])) {
        return null;
    }
    $t = $now !== null ? (float) $now : microtime(true);
    $at = (float) $data['at'];
    if ($t - $at >= $maxAge || $at > $t + 5.0) {
        return null;
    }
    $nextMedia = isset($data['nextMedia']) && is_string($data['nextMedia']) && $data['nextMedia'] !== '' ? $data['nextMedia'] : null;
    return array('nextMedia' => $nextMedia, 'at' => $at);
}

/**
 * Resolves the current nextMedia and clipFirst for audio-run.php.
 * Precedence: vote-next.json (when newer than status.json and < 30 s old)
 *           > prepare-next.json (tmpfs, < 15 s old, non-null nextMedia)
 *           > status.json.
 */
function lh_audio_read_next($dir = null, $now = null)
{
    $statusPath = lh_file('status.json');
    clearstatcache(true, $statusPath);
    $status = lh_read_json('status.json');
    $statusTime = 0.0;
    if (is_array($status) && isset($status['statusAt']) && is_numeric($status['statusAt'])) {
        $statusTime = (float) $status['statusAt'];
    } elseif (is_file($statusPath)) {
        $mtime = @filemtime($statusPath);
        $statusTime = $mtime !== false ? (float) $mtime : 0.0;
    }
    $voteNext = lh_vote_next_read($dir, $now, 30.0);
    if ($voteNext !== null && $voteNext['at'] > $statusTime) {
        return array('nextMedia' => $voteNext['nextMedia'], 'clipFirst' => $voteNext['clipFirst']);
    }
    $statusClipFirst = is_array($status) && !empty($status['nextClipFirst']);
    $prepNext = lh_prepare_next_read($dir, $now, 15.0);
    if ($prepNext !== null && $prepNext['nextMedia'] !== null) {
        return array('nextMedia' => $prepNext['nextMedia'], 'clipFirst' => $statusClipFirst);
    }
    $fallbackNext = is_array($status) && isset($status['nextMedia']) && is_string($status['nextMedia']) && $status['nextMedia'] !== ''
        ? $status['nextMedia'] : null;
    return array('nextMedia' => $fallbackNext, 'clipFirst' => $statusClipFirst);
}

/**
 * How many ms the lights run behind the position Falcon Player reports: its "mediaOffset" setting, either sign. Read in
 * Falcon Player's source for 8.5, 9.5, 10.2 and 10.6, which all do the same: the lights are sent for (position - mediaOffset).
 * The other setting, "globalMediaOffset", needs nothing here. Above 0 it holds the sound back, and Falcon Player (9 and newer,
 * 8.5 has no such setting) has already taken it off the position it reports. Below 0 it leaves the position alone.
 */
function lh_audio_behind($settings)
{
    return preg_match('/^mediaOffset\s*=\s*"?(-?\d+)/m', (string) $settings, $m) ? (int) $m[1] : 0;
}

/** That setting, read from Falcon Player's own settings file once a minute. */
function lh_audio_shift()
{
    static $value = 0;
    static $readAt = null;
    if ($readAt === null || lh_audio_ms() - $readAt > 60000) {
        $readAt = lh_audio_ms();
        $value = lh_audio_behind(@file_get_contents(lh_media_dir() . '/settings'));
    }
    return $value;
}

/**
 * One request on a connection that stays open: a new one costs two more round trips, and those would count as clock error.
 * Returns [when the request went out, when the answer was in, ['code', 'json', 'retryAfter']].
 */
function lh_audio_http(&$ch, $url, $timeout, $key = null, $body = null)
{
    $ch = $ch ?: curl_init();
    $retry = null;
    $opts = array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'LightHuntFPP/' . LH_VERSION,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TCP_NODELAY => true,
        CURLOPT_HTTPHEADER => $body === null ? array() : array('Content-Type: application/json', 'Authorization: Bearer ' . $key),
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$retry) {
            if (stripos($line, 'retry-after:') === 0) $retry = (int) trim(substr($line, 12));
            return strlen($line);
        },
    ) + ($body === null ? array(CURLOPT_HTTPGET => true) : array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body));
    if (defined('CURL_HTTP_VERSION_2TLS')) {
        $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    }
    if (defined('CURLOPT_TCP_KEEPALIVE')) {
        $opts[CURLOPT_TCP_KEEPALIVE] = 1;
    }
    curl_setopt_array($ch, $opts);
    $began = lh_audio_ms();
    $raw = curl_exec($ch);
    $done = lh_audio_ms();
    $json = $raw === false ? null : json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    return array($began + 1000 * curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME), $done,
        array('code' => $raw === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => is_array($json) ? $json : null, 'retryAfter' => $retry));
}

/* ---------- The songs ---------- */

/**
 * The playlist names whose sound files phone audio scans: enabled scheduled playlists, the one playing now,
 * and the optional vote-only playlist when configured. Pure.
 */
function lh_audio_show_playlists($schedule, $fpp, $voteOnly = '')
{
    $lists = array();
    foreach (is_array($schedule) ? $schedule : array() as $entry) {
        $name = trim((string) ($entry['playlist'] ?? ''));
        if (!empty($entry['enabled']) && $name !== '' && empty($entry['sequence'])) $lists[$name] = true;
    }
    $now = trim((string) (is_array($fpp) ? ($fpp['current_playlist']['playlist'] ?? '') : ''));
    if ($now !== '' && strpos($now, LH_SHOUT_PREFIX) !== 0) $lists[$now] = true; // a shout-out's own playlist has no songs
    $vo = is_string($voteOnly) ? lh_vote_only_playlist_clean($voteOnly) : null;
    if ($vo !== null && $vo !== '') $lists[$vo] = true;
    return array_map('strval', array_keys($lists));
}

/**
 * The sound files of this show: every playlist in Falcon Player's schedule that is switched on, the one that plays now,
 * and the optional vote-only playlist. 'skipped' are the ones a phone can't get, with the reason in the owner's words.
 * $io is for tests.
 */
function lh_audio_show($io = null)
{
    $schedule = is_array($io) && isset($io['schedule']) ? call_user_func($io['schedule']) : lh_fpp_schedule_read();
    $status = is_array($io) && isset($io['status']) ? call_user_func($io['status']) : lh_fpp_status();
    $voteOnly = is_array($io) && array_key_exists('voteOnly', $io) ? $io['voteOnly'] : lh_vote_only_playlist();
    $lists = lh_audio_show_playlists($schedule, $status, $voteOnly);
    $read = array();
    foreach ($lists as $list) {
        $read[$list] = is_array($io) && isset($io['playlist'])
            ? call_user_func($io['playlist'], $list)
            : lh_http('GET', lh_fpp_url() . '/api/playlist/' . rawurlencode((string) $list) . '?mergeSubs=1', array(), null, 5);
    }
    return lh_audio_songs_of($read);
}

/** The songs to send, from Falcon Player's answers about each playlist (name => lh_http's answer). Reads only file sizes. */
function lh_audio_songs_of($read)
{
    $songs = $skipped = $used = $unread = $names = array();
    $silent = 0; // rows with lights and no sound file
    foreach ($read as $list => $r) {
        // A playlist that is gone (404) has no songs. One Falcon Player could not give just now is not the same as none.
        if ($r['code'] !== 200 && $r['code'] !== 404) $unread[] = (string) $list;
        $doc = $r['code'] === 200 && is_array($r['json']) ? $r['json'] : array();
        foreach (array('leadIn', 'mainPlaylist', 'leadOut') as $part) {
            foreach ((array) ($doc[$part] ?? array()) as $entry) {
                $row = lh_vote_row($entry);
                $media = $row['media'] ?? null;
                $silent += $row !== null && $media === null && !(isset($entry['enabled']) && !$entry['enabled']) ? 1 : 0;
                if ($media === null || (isset($entry['enabled']) && !$entry['enabled']) || strpos($media, LH_SHOUT_PREFIX) === 0) continue;
                $used[$list] = true;
                if (isset($songs[$media]) || isset($skipped[$media])) continue;
                $key = lh_audio_name_key($media);
                $path = lh_media_dir() . '/music/' . $media;
                $type = LH_AUDIO_TYPES[strtolower(pathinfo($media, PATHINFO_EXTENSION))] ?? null;
                $bytes = in_array('..', explode('/', $media), true) || !is_file($path) ? 0 : (int) @filesize($path);
                if ($type === null) {
                    $skipped[$media] = 'Phone audio takes MP3 files only for now. Save it as an MP3.';
                } elseif (!$bytes) {
                    $skipped[$media] = 'The file is not on this player.';
                } elseif ($bytes > LH_AUDIO_MAX_BYTES) {
                    $skipped[$media] = 'Larger than 20 MB. Save it as an MP3.';
                } elseif (isset($names[$key])) {
                    // Light Hunt keeps one song per name, whatever the folder or the capitals. Two would take each other's place
                    // at every pass, and one show's phones would play the other show's song.
                    $skipped[$media] = 'Same name as ' . $names[$key] . '. Phone audio keeps one song per name, so rename one of the two files.';
                } else {
                    $names[$key] = $media;
                    $songs[$media] = array('name' => $media, 'path' => $path, 'type' => $type, 'bytes' => $bytes);
                }
            }
        }
    }
    return array('unread' => $unread, 'playlists' => array_map('strval', array_keys($used)), 'songs' => array_values($songs), 'silent' => $silent,
        'skipped' => array_map(function ($name, $why) { return array('name' => (string) $name, 'why' => $why); }, array_keys($skipped), $skipped));
}

/**
 * Light Hunt's name for a sound file, as audioNameKey in src/lib/audio/names.ts: no folder, no extension, no capitals, single
 * spaces. Two files with the same key are one song there.
 */
function lh_audio_name_key($name)
{
    $parts = preg_split('#[\\\\/]#', (string) $name);
    $base = trim((string) end($parts));
    if (class_exists('Normalizer')) $base = \Normalizer::normalize($base, \Normalizer::FORM_C) ?: $base;
    $base = preg_replace('/\.(mp3|m4a|mp4|aac|wav|ogg|flac|wma|fseq|xsqz?|lms|las|loredit|play)$/i', '', $base);
    $base = trim((string) preg_replace('/\s+/u', ' ', $base));
    return function_exists('mb_strtolower') ? mb_strtolower($base, 'UTF-8') : strtolower($base);
}

/** How long a sound file is, in ms, as Falcon Player reads it. Null when it can't. */
function lh_audio_length($name)
{
    $r = lh_http('GET', lh_fpp_url() . '/api/media/' . rawurlencode($name) . '/meta', array(), null, 10);
    $seconds = $r['json']['format']['duration'] ?? null;
    return is_numeric($seconds) && $seconds > 0 ? (int) round(1000 * $seconds) : null;
}

/** Does a show play right now? No answer from Falcon Player: take it that one does, and go slowly. */
function lh_audio_show_plays()
{
    $fpp = lh_fpp_status();
    return $fpp === null || lh_build_report($fpp)['state'] !== 'off';
}

/**
 * Puts one file where Light Hunt said. Slow while the show plays, so its light data always has room on the network. $go is asked
 * about once a second. Returns the HTTP code, 0 when it failed, and LH_AUDIO_CUT when a show started during a fast upload: the
 * speed can't be changed on the way, so it ends there and the caller sends the file again, slowly.
 */
function lh_audio_put($url, $song, $go, $playing = null)
{
    $playing = $playing ?: __NAMESPACE__ . '\\lh_audio_show_plays';
    $slow = (bool) $playing();
    $cut = false;
    $file = @fopen($song['path'], 'rb');
    if (!$file) return 0;
    $asked = lh_audio_ms();
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_UPLOAD => true,
        CURLOPT_INFILE => $file,
        CURLOPT_INFILESIZE => $song['bytes'],
        CURLOPT_HTTPHEADER => array('Content-Type: ' . $song['type'], 'Expect:'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_LOW_SPEED_LIMIT => 1000,
        CURLOPT_LOW_SPEED_TIME => 60,
        CURLOPT_MAX_SEND_SPEED_LARGE => $slow ? LH_AUDIO_SLOW : 2048 * 1024, // half a megabit while the show plays: a slow home line keeps room for the poller's own calls
        CURLOPT_USERAGENT => 'LightHuntFPP/' . LH_VERSION,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function () use (&$asked, &$cut, $go, $slow, $playing) {
            if (lh_audio_ms() - $asked < 1000) return 0;
            $asked = lh_audio_ms();
            if (!$go()) return 1;
            $cut = !$slow && $playing(); // the show began: a full-speed upload must not run into its first minutes
            return $cut ? 1 : 0;
        },
    ));
    $ok = curl_exec($ch) !== false;
    fclose($file);
    return $cut ? LH_AUDIO_CUT : ($ok ? (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) : 0);
}

/**
 * Sends the songs Light Hunt doesn't have. $io: 'show', 'length', 'put' as above, 'post' => fn(path, payload): lh_http's answer,
 * 'go' => fn(): false when the owner switched it off or Falcon Player is stopping, 'wait' => fn(seconds), 'playing' => fn(): does
 * a show play (may be left out). Returns what the page
 * shows, or null when it was told to stop: started again, it goes on where it was, because Light Hunt says what it has.
 */
function lh_audio_send($request, $io)
{
    $show = call_user_func($io['show']);
    $doc = array('request' => $request, 'state' => 'sending', 'total' => count($show['songs']), 'done' => 0, 'sent' => 0, 'now' => null, 'failed' => array(), 'error' => null);
    $end = function ($state, $error = null) use (&$doc) {
        $doc = array('state' => $state, 'error' => $error, 'now' => null, 'at' => time()) + $doc;
        lh_write_json('audio-songs.json', $doc);
        lh_log('Phone audio songs: ' . $doc['done'] . ' of ' . $doc['total'] . ' at Light Hunt, ' . $doc['sent'] . ' sent now' . ($error ? '. ' . $error : ''));
        return $doc;
    };
    // A full or read-only card: nothing could note that this pass is done, so it would start over for ever. Don't begin.
    if (!lh_write_json('audio-songs.json', $doc)) {
        lh_log('Phone audio songs: not sent. ' . lh_cant_save_message());
        return null;
    }
    $unread = array_values((array) ($show['unread'] ?? array()));
    if (!$show['songs'] && !$unread) return $end('stopped', 'Falcon Player did not name any songs just now. They are looked for again tomorrow at noon, or press the button.');
    $removed = lh_read_json('audio-removed.json') ?: array();
    $lost = 0;
    $offline = false;
    foreach ($show['songs'] as $n => $song) {
        if (($removed[$song['name']] ?? null) === $song['bytes']) { // the owner deleted it in Show tools: never offered again
            $doc['total']--;
            continue;
        }
        // A breath between files: reading and measuring one is work for the player too. A longer one while the show plays, so the
        // clock process gets an answer from Light Hunt over a quiet line between two uploads (it asks every 4 seconds).
        if ($n) call_user_func($io['wait'], isset($io['playing']) && call_user_func($io['playing']) ? 6 : 1);
        $doc['now'] = $song['name'];
        if (!lh_write_json('audio-songs.json', $doc)) return null;
        $offer = array('name' => lh_clip($song['name']), 'sha256' => null, 'bytes' => $song['bytes'], 'durationMs' => null, 'type' => $song['type']);
        $net = false; // did the last try fail for the connection, and not for the file?
        $cuts = 0;
        for ($try = 0; $try < 4; $try++) {
            if ($try) call_user_func($io['wait'], array(0, 5, 20, 60)[$try]);
            if (!call_user_func($io['go'])) return null;
            $net = false;
            $offer['sha256'] = $offer['sha256'] ?: @hash_file('sha256', $song['path']);
            $offer['durationMs'] = $offer['durationMs'] ?: call_user_func($io['length'], $song['name']);
            $why = 'Falcon Player could not read this file.';
            if (!$offer['sha256'] || !$offer['durationMs']) continue; // it may be busy with something else
            if ($offer['durationMs'] > LH_AUDIO_MAX_MS) {
                $why = 'Longer than 10 minutes. Phone audio can\'t take it.';
                break;
            }
            $r = call_user_func($io['post'], '/api/relay/audio/song', $offer);
            $said = is_string($r['json']['error'] ?? null) ? lh_clip($r['json']['error']) : null;
            if ($r['code'] === 401) return $end('stopped', 'Light Hunt no longer accepts this pairing. Unpair and pair this player again.');
            if ($r['code'] === 404 || $r['code'] === 405) return $end('stopped', 'Light Hunt can\'t take songs yet.');
            if ($r['code'] === 409 && in_array('removed', array($r['json']['code'] ?? null, $r['json']['error'] ?? null), true)) {
                $removed[$song['name']] = $song['bytes'];
                lh_write_json('audio-removed.json', $removed);
                $doc['total']--;
                $why = null;
                break;
            }
            if ($r['code'] === 403 || $r['code'] === 409) return $end('stopped', $said ?? 'Phone audio is off for this show. Turn it on in Show tools on Light Hunt.');
            $why = $said ?? lh_reason_text(lh_reason_key($r), time());
            if ($r['code'] === 400 || $r['code'] === 413 || $r['code'] === 415 || $r['code'] === 422) break; // this file, whatever we do
            $net = $r['code'] === 0 || $r['code'] === 429 || $r['code'] >= 500;
            if ($r['code'] !== 200) continue;
            $done = ($r['json']['have'] ?? null) === true;
            if (!$done) {
                $id = $r['json']['id'] ?? null;
                $url = $r['json']['uploadUrl'] ?? null;
                $why = 'The upload did not finish.';
                if (!is_string($id) || !lh_audio_upload_ok($url)) continue;
                $put = call_user_func($io['put'], $url, $song, $io['go']);
                if (!call_user_func($io['go'])) return null;
                if ($put === LH_AUDIO_CUT && $cuts++ < 3) {
                    $try--; // the show began: the same file again at once, slowly. Not a failed try
                    continue;
                }
                // Light Hunt never writes over a file, so an upload that seems to have failed may have arrived. Its answer counts.
                // No answer, 429 or a server error: ask again with the same id before a new offer, which storage would refuse
                // for a file that is already there.
                foreach (array(0, 5, 20) as $pause) {
                    if ($pause) call_user_func($io['wait'], $pause);
                    if (!call_user_func($io['go'])) return null;
                    $r = call_user_func($io['post'], '/api/relay/audio/song/done', array('id' => $id));
                    if ($r['code'] !== 0 && $r['code'] !== 429 && $r['code'] < 500) break;
                }
                $why = is_string($r['json']['error'] ?? null) ? lh_clip($r['json']['error']) : 'The upload did not finish.';
                $done = $r['code'] === 200 && ($r['json']['ok'] ?? null) === true;
                $net = !$done && ($put === 0 || $r['code'] === 0 || $r['code'] === 429 || $r['code'] >= 500);
                if ($r['code'] === 415 || $r['code'] === 413) break; // not a whole MP3, or over 10 minutes after all: never, whatever we do
                $doc['sent'] += $done ? 1 : 0;
            }
            if ($done) {
                $why = null;
                $doc['done']++;
                break;
            }
        }
        if ($why !== null) $doc['failed'][] = array('name' => $song['name'], 'why' => $why);
        $lost = $why !== null && $net ? $lost + 1 : 0;
        $offline = $offline || ($why !== null && $net);
        if ($lost >= 2) break; // two songs in a row: the line is down, and each further song would cost a minute and a half of waiting
    }
    if ($offline && !$unread) {
        // Light Hunt could not be reached for a song. Not "done": the pass stays open, and the poller starts it again after
        // 5 minutes, then 10, up to 6 hours, so tonight's show still gets its songs. Light Hunt says which ones it has by then.
        $doc = array('now' => null, 'offline' => true) + $doc;
        lh_write_json('audio-songs.json', $doc);
        lh_log('Phone audio songs: Light Hunt could not be reached for ' . count($doc['failed']) . ' of them. Trying again later.');
        return null;
    }
    if ($unread) {
        // Not "has all songs": the pass stays open, and the poller starts it again, after 5 minutes, then 10, up to 6 hours.
        $doc = array('now' => null, 'unread' => $unread) + $doc;
        lh_write_json('audio-songs.json', $doc);
        lh_log('Phone audio songs: Falcon Player could not read ' . implode(', ', $unread) . '. Trying again later.');
        return null;
    }
    return $end('done');
}

/* ---------- The processes and the plugin page ---------- */

/** Is there work for this process? 'clock' as long as the owner has it on, 'songs' until the last press of the button is finished. */
function lh_audio_wants($job)
{
    if (lh_stats_only() || !lh_audio_enabled()) return false; // a show that is only counted plays on no phone and sends no songs
    if ($job === 'clock') return true;
    if (!lh_audio_site()) return false;
    $doc = lh_read_json('audio-songs.json');
    return ($doc['request'] ?? null) !== lh_audio_request() || ($doc['state'] ?? null) === 'sending';
}

/** Called by the poller once a loop. Starting a process takes no time, and nothing waits for one. */
function lh_audio_spawn(&$running)
{
    $request = lh_audio_request();
    foreach (array('clock', 'songs') as $job) {
        $now = hrtime(true) / 1e9;
        $ended = isset($running[$job]) ? proc_get_status($running[$job]) : null;
        if ($ended !== null && !$ended['running']) {
            proc_close($running[$job]);
            unset($running[$job]);
            // One that keeps ending, because it is broken or the card is full and it can't note that it is done, is not started
            // again at once: it could keep the player and Light Hunt busy.
            $running["$job wait"] = $now + ($job === 'songs' ? 120 : ($now - $running["$job at"] < 10 ? 20 : 0));
            // A songs job that ended without noting its result (a full or read-only card, a crash, no connection) waits 5 minutes,
            // then 10, 20 and so on up to 6 hours: it must never go over the files again and again.
            $doc = $job === 'songs' ? lh_read_json('audio-songs.json') : null;
            // Told to stop (a new press, off, Stop sending) is not a failure: the process says so with its own exit code.
            $noted = $job !== 'songs' || (int) $ended['exitcode'] === LH_AUDIO_TOLD
                || (($doc['request'] ?? null) === $running["$job for"] && ($doc['state'] ?? null) !== 'sending');
            $running["$job fails"] = $noted ? 0 : ($running["$job fails"] ?? 0) + 1;
            if (!$noted) $running["$job wait"] = $now + min(21600, 300 * 2 ** ($running["$job fails"] - 1));
        }
        // Held only for the pass it was started for. A new press of the button, and the new day's pass, start at once: a person
        // presses seldom, so that can never go over the files again and again.
        $held = $now < ($running["$job wait"] ?? 0) && $request === ($running["$job for"] ?? null);
        if (!isset($running[$job]) && !$held && function_exists('proc_open') && !is_file(lh_file('stopped')) && lh_audio_wants($job)) {
            $p = @proc_open(array(PHP_BINARY, dirname(__DIR__) . '/audio-run.php', (string) getmypid(), $job),
                array(0 => array('file', '/dev/null', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
            if ($p) {
                $running[$job] = $p;
                $running["$job at"] = $now;
                $running["$job for"] = $request;
            }
        }
    }
}

/**
 * Falcon Player 7 and older count a song's position in whole seconds. Their version as text, or null when this one is new
 * enough or unknown. 7 sends no version at all (it joined the status in 8.0), so an answer from fppd without one is "7 or older".
 */
function lh_audio_old($fpp)
{
    if (!isset($fpp['version'])) {
        return isset($fpp['fppd']) ? '7 or older' : null;
    }
    return preg_match('/^v?(\d+)(\.\d+)?/', (string) $fpp['version'], $v) === 1 && $v[1] < 8 ? ltrim($v[0], 'v') : null;
}

/** What the plugin page shows. The list of songs is read fresh, except while they are being sent. */
function lh_audio_page()
{
    $cfg = array('request' => lh_audio_request());
    $on = lh_audio_enabled();
    $sending = lh_audio_wants('songs');
    $dir = lh_data_dir();
    $full = !@is_writable($dir) || (float) @disk_free_space($dir) < 65536;
    $live = $on ? lh_read_json('audio-live.json') : null;
    // "Telling Light Hunt" only while it is true: the poller runs, and the last word is at most 40 seconds old (one goes every 10).
    if ($live && ($live['result'] ?? null) === 'on' && (!lh_daemon_running() || time() - (int) ($live['updatedAt'] ?? 0) > 40)) {
        $live = array('result' => 'stale') + $live;
    }
    $doc = lh_read_json('audio-songs.json');
    $show = $sending ? null : lh_audio_show();
    return array('ok' => true, 'site' => lh_audio_site(), 'open' => lh_audio_open(), 'stopped' => lh_audio_stopped(), 'cantSave' => $full ? lh_cant_save_message() : null, 'paired' => (bool) lh_config(), 'old' => lh_audio_old(lh_fpp_status() ?: array()), 'enabled' => $on, 'sending' => $sending,
        'songs' => $doc && ($doc['request'] ?? null) === $cfg['request'] ? array_diff_key($doc, array('request' => 1)) : null,
        'clock' => $live ? array_intersect_key($live, array_flip(array('result', 'name', 'errorMs', 'updatedAt', 'old'))) : null,
        'show' => $show ? array('playlists' => $show['playlists'], 'count' => count($show['songs']), 'bytes' => array_sum(array_column($show['songs'], 'bytes')), 'skipped' => $show['skipped'], 'silent' => $show['silent'] ?? 0) : null);
}

/** Does the plugin page show the Phone audio tab? Only when Light Hunt says it is open for this show, or something is on or stopped here that the owner must be able to see and switch off. */
function lh_audio_tab()
{
    return !lh_stats_only() && lh_config() !== null && (lh_audio_open() || lh_audio_site() || lh_audio_stopped());
}

/** The owner's buttons: {action: 'off'} stops the sending and the song starts until {action: 'send'}, which also goes over the songs again. Nothing starts here alone: Show tools turns phone audio on. */
function lh_audio_set($in)
{
    $action = $in['action'] ?? null;
    if ($action !== 'send' && $action !== 'off') return array('ok' => false, 'error' => 'Choose send or off.');
    if (!lh_config()) return array('ok' => false, 'error' => 'Pair this player with your display first.');
    $old = $action === 'send' ? lh_audio_old(lh_fpp_status() ?: array()) : null;
    if ($old !== null) return array('ok' => false, 'error' => "Phone audio needs Falcon Player 8 or newer. This player runs $old.");
    if ($action === 'off') {
        // Works on a full card too: an empty file is made and notes are taken away, nothing is written.
        $noted = @touch(lh_file('audio-stopped'));
        @unlink(lh_file('audio-site.json'));
        @unlink(lh_file('audio.json'));
        lh_audio_forget(false);
        lh_log('Phone audio: sending stopped in the plugin page');
        return array('ok' => true) + ($noted ? array() : array('warning' => 'Stopped for now. ' . lh_cant_save_message() . ' After a restart this player follows Show tools again.'));
    }
    @unlink(lh_file('audio-stopped'));
    if (lh_audio_stopped()) return array('ok' => false, 'error' => lh_cant_save_message());
    lh_write_json('audio.json', array('request' => bin2hex(random_bytes(8)), 'changedAt' => gmdate('c'))); // unsaved: it still asks, within 15 minutes
    lh_log('Phone audio: the button on the plugin page asked Light Hunt again');
    return array('ok' => true);
}

/** Unpairing, or switching it off: the next one starts from nothing. */
function lh_audio_forget($all = true)
{
    foreach ($all ? array('audio.json', 'audio-stopped', 'audio-site.json', 'audio-open.json', 'audio-removed.json', 'audio-songs.json', 'audio-live.json') : array('audio-songs.json', 'audio-live.json') as $name) {
        @unlink(lh_file($name));
    }
}

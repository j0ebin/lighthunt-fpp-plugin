<?php
/**
 * Endpoints for the Light Hunt settings page, served by FPP at /api/plugin/lighthunt-fpp-plugin/<endpoint>.
 * The browser never sees the pairing key or the device secret; this file talks to Light Hunt for it.
 */

require_once __DIR__ . '/lib/lighthunt.php';
require_once __DIR__ . '/lib/lights.php';
require_once __DIR__ . '/lib/announcements.php';
require_once __DIR__ . '/lib/matrix.php';

use function LightHunt\lh_base_url;
use function LightHunt\lh_cant_save_message;
use function LightHunt\lh_clock_warning;
use function LightHunt\lh_config;
use function LightHunt\lh_build_feedback;
use function LightHunt\lh_daemon_running;
use function LightHunt\lh_doctor_check;
use function LightHunt\lh_doctor_design_config;
use function LightHunt\lh_doctor_report_enabled;
use function LightHunt\lh_doctor_send;
use function LightHunt\lh_data_dir;
use function LightHunt\lh_encode_report;
use function LightHunt\lh_feedback_context;
use function LightHunt\lh_feedback_result;
use function LightHunt\lh_fpp_uuid;
use function LightHunt\lh_file;
use function LightHunt\lh_local_deadline;
use function LightHunt\lh_log;
use function LightHunt\lh_media_dir;
use function LightHunt\lh_pair_url;
use function LightHunt\lh_pending_deadline;
use function LightHunt\lh_post_json;
use function LightHunt\lh_read_json;
use function LightHunt\lh_reason_key;
use function LightHunt\lh_reason_text;
use function LightHunt\lh_schedule_sync_enabled;
use function LightHunt\lh_start_poller;
use function LightHunt\lh_text_length;
use function LightHunt\lh_voting_enabled;
use function LightHunt\lh_write_json;
use const LightHunt\LH_FEEDBACK_MAX;
use const LightHunt\LH_FEEDBACK_MIN;
use const LightHunt\LH_KEY_RE;
use const LightHunt\LH_VERSION;

// FPP looks up the endpoint list and the callbacks below by these exact global names.
function getEndpointslighthuntfppplugin()
{
    return array(
        array('method' => 'GET', 'endpoint' => 'status', 'callback' => 'lighthuntfpppluginStatus'),
        array('method' => 'POST', 'endpoint' => 'ensure', 'callback' => 'lighthuntfpppluginEnsure'),
        array('method' => 'POST', 'endpoint' => 'pairstart', 'callback' => 'lighthuntfpppluginPairStart'),
        array('method' => 'POST', 'endpoint' => 'paircheck', 'callback' => 'lighthuntfpppluginPairCheck'),
        array('method' => 'POST', 'endpoint' => 'unpair', 'callback' => 'lighthuntfpppluginUnpairPost'),
        array('method' => 'POST', 'endpoint' => 'statsonly', 'callback' => 'lighthuntfpppluginStatsOnly'),
        array('method' => 'POST', 'endpoint' => 'voting', 'callback' => 'lighthuntfpppluginVoting'),
        array('method' => 'GET', 'endpoint' => 'playlists', 'callback' => 'lighthuntfpppluginPlaylists'),
        array('method' => 'GET', 'endpoint' => 'shoutoutlights', 'callback' => 'lighthuntfpppluginShoutoutLights'),
        array('method' => 'POST', 'endpoint' => 'shoutoutlightsset', 'callback' => 'lighthuntfpppluginShoutoutLightsSet'),
        array('method' => 'GET', 'endpoint' => 'shoutoutlayout', 'callback' => 'lighthuntfpppluginShoutoutLayout'),
        array('method' => 'POST', 'endpoint' => 'shoutoutfacesset', 'callback' => 'lighthuntfpppluginShoutoutFacesSet'),
        array('method' => 'POST', 'endpoint' => 'shoutouttest', 'callback' => 'lighthuntfpppluginShoutoutTest'),
        array('method' => 'GET', 'endpoint' => 'audio', 'callback' => 'lighthuntfpppluginAudio'),
        array('method' => 'POST', 'endpoint' => 'audioset', 'callback' => 'lighthuntfpppluginAudioSet'),
        array('method' => 'GET', 'endpoint' => 'lights', 'callback' => 'lighthuntfpppluginLights'),
        array('method' => 'POST', 'endpoint' => 'lightsset', 'callback' => 'lighthuntfpppluginLightsSet'),
        array('method' => 'GET', 'endpoint' => 'songs', 'callback' => 'lighthuntfpppluginSongs'),
        array('method' => 'POST', 'endpoint' => 'schedulesync', 'callback' => 'lighthuntfpppluginScheduleSync'),
        array('method' => 'GET', 'endpoint' => 'feedbackpreview', 'callback' => 'lighthuntfpppluginFeedbackPreview'),
        array('method' => 'POST', 'endpoint' => 'feedback', 'callback' => 'lighthuntfpppluginFeedback'),
        array('method' => 'GET', 'endpoint' => 'announcements', 'callback' => 'lighthuntfpppluginAnnouncements'),
        array('method' => 'POST', 'endpoint' => 'announcementsetting', 'callback' => 'lighthuntfpppluginAnnouncementSetting'),
        array('method' => 'POST', 'endpoint' => 'announce', 'callback' => 'lighthuntfpppluginAnnounce'),
        array('method' => 'GET', 'endpoint' => 'matrix', 'callback' => 'lighthuntfpppluginMatrix'),
        array('method' => 'POST', 'endpoint' => 'matrixsetting', 'callback' => 'lighthuntfpppluginMatrixSetting'),
        array('method' => 'GET', 'endpoint' => 'doctor', 'callback' => 'lighthuntfpppluginDoctor'),
        array('method' => 'POST', 'endpoint' => 'doctorrun', 'callback' => 'lighthuntfpppluginDoctorRun'),
        array('method' => 'GET', 'endpoint' => 'doctordesign', 'callback' => 'lighthuntfpppluginDoctorDesign'),
        array('method' => 'POST', 'endpoint' => 'doctorsetting', 'callback' => 'lighthuntfpppluginDoctorSetting'),
        array('method' => 'GET', 'endpoint' => 'safeupdate', 'callback' => 'lighthuntfpppluginSafeUpdate'),
    );
}

// GET /api/plugin/lighthunt-fpp-plugin/safeupdate
// Read-only pre-update check endpoint. This plugin repository has no built-in auto-updater;
// Falcon Player manages plugin installation and updates externally.
function lighthuntfpppluginSafeUpdate()
{
    $fpp = LightHunt\lh_fpp_status();
    $schedule = LightHunt\lh_fpp_schedule_read();
    $result = LightHunt\lh_safe_to_update(
        is_array($fpp) ? $fpp : null,
        is_array($schedule) ? $schedule : null
    );
    $result['checkOnly'] = true;
    return json($result);
}

// GET /api/plugin/lighthunt-fpp-plugin/status
function lighthuntfpppluginStatus()
{
    $cfg = lh_config();
    $running = lh_daemon_running();
    $status = lh_read_json('status.json');
    // A status written before the current pairing describes the old key, so ignore it until the poller reports again.
    $pairedAt = $cfg && isset($cfg['pairedAt']) ? (int) strtotime($cfg['pairedAt']) : 0;
    $fresh = $status && isset($status['updatedAt']) && time() - (int) $status['updatedAt'] <= 150 && (int) $status['updatedAt'] >= $pairedAt;
    $mono = (int) (hrtime(true) / 1e9);
    $vote = $fresh ? LightHunt\lh_voting_status($status, $running, $mono) : null;
    $out = array(
        'version' => LH_VERSION,
        'paired' => (bool) $cfg,
        'pollerRunning' => $running,
        'sign' => LightHunt\lh_sign_state(),
        'result' => $fresh ? $status['result'] : null,
        'state' => $fresh && isset($status['state']) ? $status['state'] : null,
        'song' => $fresh && isset($status['song']) ? $status['song'] : null,
        'lastReportAt' => $fresh && isset($status['lastReportAt']) ? $status['lastReportAt'] : null,
        'viewers' => $fresh && isset($status['viewers']) ? $status['viewers'] : null,
        'reason' => $fresh && isset($status['reason']) ? lh_reason_text($status['reason'], time()) : null,
        'statsOnly' => LightHunt\lh_stats_only(),
        'votingEnabled' => LightHunt\lh_voting_list(),
        'audioTab' => LightHunt\lh_audio_tab(),
        'skipRepeats' => (lh_read_json('voting.json')['skipRepeats'] ?? false) === true,
        'voteOnlyPlaylist' => LightHunt\lh_vote_only_playlist(),
        'canSkip' => $fresh ? ($status['canSkip'] ?? null) : null,
        'voting' => $vote,
        'votingSeconds' => in_array($vote, array('vote', 'request'), true) ? min(25, $status['votingUntil'] - $mono) : 0,
        'shoutouts' => is_file(lh_file(LightHunt\LH_SHOUT_PICKS)),
        'upNext' => $fresh && $running ? ($status['upNext'] ?? null) : null,
        'command' => $cfg ? lh_read_json('command.json') : null,
        'scheduleSyncEnabled' => lh_schedule_sync_enabled(),
        'scheduleSync' => lh_read_json('schedule-status.json'),
        'display' => null,
        'pending' => null,
    );
    if ($cfg) {
        $out['display'] = array(
            'id' => isset($cfg['displayId']) ? $cfg['displayId'] : null,
            'name' => isset($cfg['displayName']) ? $cfg['displayName'] : null,
            'url' => isset($cfg['displayId']) ? lh_base_url() . '/display/' . (int) $cfg['displayId'] : null,
        );
    }
    $pending = lh_read_json('pending.json');
    if ($pending && isset($pending['expiresAt']) && lh_pending_deadline($pending) > time()) {
        $out['pending'] = array(
            'code' => $pending['code'],
            'url' => lh_pair_url($pending['code']),
            'expiresAt' => $pending['expiresAt'],
            'warning' => isset($pending['warning']) ? $pending['warning'] : null,
        );
    }
    return json($out);
}

// POST /api/plugin/lighthunt-fpp-plugin/ensure (it starts a process, so not GET)
function lighthuntfpppluginEnsure()
{
    if (lh_config()) {
        // Heals a poller that was never started, e.g. right after installing. Does nothing while fppd is
        // stopped or stopping, so this page can never bring the poller back after preStop.sh.
        lh_start_poller();
    }
    return json(array('ok' => true));
}

// POST /api/plugin/lighthunt-fpp-plugin/pairstart
function lighthuntfpppluginPairStart()
{
    // Anyone on the network can reach this route, so a paired player must not be re-paired to another account.
    if (lh_config()) {
        return json(array('ok' => false, 'error' => 'This player is already paired. Press Unpair first.'));
    }
    // Check before asking Light Hunt for a code: a code this player can't save is one the owner never sees.
    $cantSave = lh_cant_save_message();
    if (!is_writable(lh_data_dir())) {
        return json(array('ok' => false, 'error' => $cantSave));
    }
    $r = lh_post_json('/api/relay/pair', array('relayVersion' => LH_VERSION));
    if ($r['code'] !== 201 || !isset($r['json']['code'], $r['json']['deviceSecret'], $r['json']['expiresAt'])) {
        $message = isset($r['json']['error']) ? $r['json']['error'] : lh_reason_text(lh_reason_key($r), time());
        return json(array('ok' => false, 'error' => $message));
    }
    $now = time();
    $warning = lh_clock_warning($r['serverTime'], $now);
    $saved = lh_write_json('pending.json', array(
        'code' => $r['json']['code'],
        'deviceSecret' => $r['json']['deviceSecret'],
        'expiresAt' => $r['json']['expiresAt'],
        // expiresAt is on Light Hunt's clock; this is the same moment on this player's clock.
        'deadline' => lh_local_deadline($r['json']['expiresAt'], $r['serverTime'], $now),
        'warning' => $warning,
        'lastCheck' => 0,
    ));
    if (!$saved) {
        return json(array('ok' => false, 'error' => $cantSave));
    }
    return json(array('ok' => true, 'code' => $r['json']['code'], 'url' => lh_pair_url($r['json']['code']), 'expiresAt' => $r['json']['expiresAt'], 'warning' => $warning));
}

// POST /api/plugin/lighthunt-fpp-plugin/paircheck (it writes files, so not GET)
function lighthuntfpppluginPairCheck()
{
    return json(lighthuntfpppluginPairCheckWith());
}

/** Writes the pairing. Pins this player's hardware id when FPP gives one, so a copy of the SD card can be told apart later. $status is for tests. */
function lighthuntfpppluginSavePairing($key, $display, $status = null)
{
    $fpp = call_user_func($status ? $status : 'LightHunt\\lh_fpp_status');
    $uuid = $fpp ? lh_fpp_uuid($fpp) : null;
    $cfg = array(
        'key' => $key,
        'displayId' => isset($display['id']) ? (int) $display['id'] : null,
        'displayName' => isset($display['name']) ? (string) $display['name'] : null,
        'pairedAt' => gmdate('c'),
    );
    if ($uuid !== null) {
        $cfg['uuid'] = $uuid;
    }
    LightHunt\lh_command_forget();
    // A pairing made by this version: voting follows Show tools from the start (see lh_voting_migrate for older ones).
    $voting = array('v' => 2) + (lh_read_json('voting.json') ?: array()); // pairing again without unpairing keeps a no
    unset($voting['legacy']);
    if (!lh_write_json('voting.json', $voting) || !lh_write_json('config.json', $cfg)) {
        return false;
    }
    @unlink(lh_file('pending.json'));
    lh_log('Paired with display ' . ($cfg['displayId'] !== null ? $cfg['displayId'] : '?'));
    lh_start_poller();
    return true;
}

/** $post and $status are for tests. */
function lighthuntfpppluginPairCheckWith($post = null, $status = null)
{
    $pending = lh_read_json('pending.json');
    if (!$pending) {
        return array('status' => lh_config() ? 'paired' : 'none');
    }
    if (lh_pending_deadline($pending) <= time()) {
        @unlink(lh_file('pending.json'));
        return array('status' => 'expired');
    }
    // Light Hunt hands the key out once. If the last try could not save it, it waits here (inside the code's
    // 10 minutes) and this try only saves it again, without asking Light Hunt.
    if (isset($pending['collected']['key'])) {
        $c = $pending['collected'];
        return lighthuntfpppluginSavePairing($c['key'], isset($c['display']) && is_array($c['display']) ? $c['display'] : array(), $status)
            ? array('status' => 'paired')
            : array('status' => 'pending', 'warning' => lh_cant_save_message());
    }
    // Light Hunt allows 120 checks per code per 10 minutes; stay well under it, even with several tabs open.
    if (time() - (int) (isset($pending['lastCheck']) ? $pending['lastCheck'] : 0) < 5) {
        return array('status' => 'pending');
    }
    $pending['lastCheck'] = time();
    lh_write_json('pending.json', $pending);

    $r = call_user_func($post ? $post : 'LightHunt\\lh_post_json', '/api/relay/pair/status', array('code' => $pending['code'], 'deviceSecret' => $pending['deviceSecret']));
    if ($r['code'] === 200 && isset($r['json']['status']) && $r['json']['status'] === 'pending') {
        return array('status' => 'pending');
    }
    if ($r['code'] === 200 && isset($r['json']['status']) && $r['json']['status'] === 'paired' && isset($r['json']['key']) && preg_match(LH_KEY_RE, $r['json']['key'])) {
        $display = isset($r['json']['display']) && is_array($r['json']['display']) ? $r['json']['display'] : array();
        if (lighthuntfpppluginSavePairing($r['json']['key'], $display, $status)) {
            return array('status' => 'paired');
        }
        // Full or read-only card. Not paired, so keep the code, and keep the key beside it to save on the next try.
        $pending['collected'] = array('key' => $r['json']['key'], 'display' => $display);
        lh_write_json('pending.json', $pending);
        lh_log('Light Hunt accepted the pairing but this player could not save it');
        return array('status' => 'pending', 'warning' => lh_cant_save_message());
    }
    if ($r['code'] === 404 || $r['code'] === 410 || $r['code'] === 409) {
        @unlink(lh_file('pending.json'));
        return array('status' => 'expired');
    }
    $why = $r['code'] === 0 ? lh_reason_text(lh_reason_key($r), time()) : 'Light Hunt answered with an error (HTTP ' . (int) $r['code'] . ').';
    return array('status' => 'pending', 'warning' => $why . ' Still trying.');
}

/**
 * Is this request from the plugin's own page? The page sends a header that a browser will not let another website add
 * (Falcon Player allows no such header from elsewhere), so a site that happens to be open in the owner's browser can't
 * press a button here. The browser's own note of where a request comes from is checked too, where it sends one.
 */
function lh_from_own_page()
{
    return ($_SERVER['HTTP_X_LIGHTHUNT_MANUAL'] ?? '') === '1'
        && in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', array('same-origin', 'none'), true);
}

// POST /api/plugin/lighthunt-fpp-plugin/unpair
function lighthuntfpppluginUnpairPost()
{
    if (!lh_from_own_page()) {
        return json(array('ok' => false, 'error' => 'Reload this page, then unpair from the Light Hunt page of this player.'));
    }
    return lighthuntfpppluginUnpair();
}

function lighthuntfpppluginUnpair()
{
    @unlink(lh_file('config.json'));
    LightHunt\lh_sign_locked(function () {
        @unlink(lh_file('matrix.json'));
        @unlink(lh_file('matrix-live.json'));
        @unlink(lh_file(LightHunt\LH_SHOUT_PICKS)); // under the same lock as a save, so none lands after it
        @unlink(lh_file(LightHunt\LH_TALK_FACES));
        return LightHunt\lh_matrix_release();
    });
    foreach (array('matrix.json', LightHunt\LH_SHOUT_PICKS, LightHunt\LH_TALK_FACES) as $ticks) {
        @unlink(lh_file($ticks)); // again, for a player where the lock can't be opened: no tick outlives a pairing
    }
    @unlink(lh_file('pending.json'));
    @unlink(lh_file('status.json'));
    // A later pairing, maybe to another display, starts fresh: voting follows Show tools, schedule sync is off.
    @unlink(lh_file('voting.json'));
    LightHunt\lh_command_forget();
    @unlink(lh_file('command.json'));
    @unlink(lh_file('songs.json'));
    @unlink(lh_file('songs-sound'));
    @unlink(lh_file('round.json'));
    LightHunt\lh_audio_forget();
    @unlink(lh_file('handoff.json'));
    @unlink(lh_file('announcements.json'));
    @unlink(lh_file('announcement-last.json'));
    @unlink(lh_file('voice-history.json'));
    @unlink(lh_file('support.json'));
    @unlink(lh_file('schedule.json'));
    @unlink(lh_file('schedule-status.json'));
    @unlink(lh_file('lights.json')); // lights-run.php sees this and gives the lights back
    lh_log('Pairing key removed from this device');
    return json(array('ok' => true));
}

// POST /api/plugin/lighthunt-fpp-plugin/schedulesync  {enabled: true|false}
function lighthuntfpppluginScheduleSync()
{
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(lighthuntfpppluginScheduleSyncSet(is_array($in) ? $in : array()));
}

/** Opt-in switch for syncing FPP's nightly schedule hours to Light Hunt. */
function lighthuntfpppluginScheduleSyncSet($in)
{
    if (!isset($in['enabled']) || !is_bool($in['enabled'])) {
        return array('ok' => false, 'error' => 'enabled must be true or false');
    }
    if ($in['enabled'] && !lh_config()) {
        return array('ok' => false, 'error' => 'Pair this player with your display first.');
    }
    if (!lh_write_json('schedule.json', array('enabled' => $in['enabled'], 'changedAt' => gmdate('c')))) {
        return array('ok' => false, 'error' => lh_cant_save_message());
    }
    if (!$in['enabled']) {
        @unlink(lh_file('schedule-status.json'));
    }
    lh_log($in['enabled'] ? 'Schedule sync turned on in the plugin page' : 'Schedule sync turned off in the plugin page');
    return array('ok' => true, 'enabled' => $in['enabled']);
}

// POST /api/plugin/lighthunt-fpp-plugin/statsonly  {enabled: true|false}
function lighthuntfpppluginStatsOnly()
{
    // Not from another website: turned off, it lets this show appear on Light Hunt.
    if (!lh_from_own_page()) {
        return json(array('ok' => false, 'error' => 'Reload this page, then use the Overview tab on this player.'));
    }
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(lighthuntfpppluginStatsOnlySet(is_array($in) ? $in : array()));
}

/**
 * "Only count my show." Allowed before pairing, so a show that wants nothing shown never sends a report that
 * would be. Unpair keeps it, for the same reason.
 */
function lighthuntfpppluginStatsOnlySet($in)
{
    if (!isset($in['enabled']) || !is_bool($in['enabled'])) {
        return array('ok' => false, 'error' => 'enabled must be true or false');
    }
    if (!lh_write_json('stats.json', array('enabled' => $in['enabled'], 'changedAt' => gmdate('c')))) {
        return array('ok' => false, 'error' => lh_cant_save_message());
    }
    lh_log($in['enabled'] ? 'Only counting the show: turned on in the plugin page' : 'Only counting the show: turned off in the plugin page');
    return array('ok' => true, 'enabled' => $in['enabled']);
}

// POST /api/plugin/lighthunt-fpp-plugin/voting  {enabled: true|false}
function lighthuntfpppluginVoting()
{
    // Not from another website: this switch can end a wait for the owner's first choice, or turn off a no.
    if (!lh_from_own_page()) {
        return json(array('ok' => false, 'error' => 'Reload this page, then use the Voting tab on this player.'));
    }
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(lighthuntfpppluginVotingSet(is_array($in) ? $in : array()));
}

/**
 * {enabled}, {skipRepeats} or {voteOnlyPlaylist}. The owner's switch for song voting on this player, on once paired. While it is off the plugin
 * only reads what is playing and sends no song names; on, it follows Show tools and may tell FPP to play the visitors' pick next.
 */
function lighthuntfpppluginVotingSet($in)
{
    $saved = lh_read_json('voting.json') ?: array();
    if (isset($in['skipRepeats']) && is_bool($in['skipRepeats']) && !isset($in['enabled'])) {
        if (!lh_config() || !lh_write_json('voting.json', array('skipRepeats' => $in['skipRepeats']) + $saved)) {
            return array('ok' => false, 'error' => lh_config() ? lh_cant_save_message() : 'Pair this player with your display first.');
        }
        lh_log($in['skipRepeats'] ? 'A picked song skips its own turn' : 'A picked song plays again on its own turn');
        return array('ok' => true, 'skipRepeats' => $in['skipRepeats']);
    }
    if (array_key_exists('voteOnlyPlaylist', $in) && !isset($in['enabled'])) {
        if (!lh_config()) {
            return array('ok' => false, 'error' => 'Pair this player with your display first.');
        }
        $clean = LightHunt\lh_vote_only_playlist_clean($in['voteOnlyPlaylist']);
        if ($clean === null) {
            return array('ok' => false, 'error' => 'That playlist name is not valid.');
        }
        if (!lh_write_json('voting.json', array('voteOnlyPlaylist' => $clean) + $saved)) {
            return array('ok' => false, 'error' => lh_cant_save_message());
        }
        lh_log($clean === '' ? 'Vote-only playlist cleared' : 'Vote-only playlist set to "' . $clean . '"');
        return array('ok' => true, 'voteOnlyPlaylist' => $clean);
    }
    if (!isset($in['enabled']) || !is_bool($in['enabled'])) {
        return array('ok' => false, 'error' => 'enabled must be true or false');
    }
    if ($in['enabled'] && !lh_config()) {
        return array('ok' => false, 'error' => 'Pair this player with your display first.');
    }
    unset($saved['legacy']); // the owner chose here, so nothing is held any more
    if (!lh_write_json('voting.json', array('enabled' => $in['enabled'], 'changedAt' => gmdate('c'), 'v' => 2) + $saved)) {
        return array('ok' => false, 'error' => lh_cant_save_message());
    }
    lh_log($in['enabled'] ? 'Song voting turned on in the plugin page' : 'Song voting turned off in the plugin page');
    return array('ok' => true, 'enabled' => $in['enabled']);
}

// GET /api/plugin/lighthunt-fpp-plugin/playlists: FPP playlists for the optional vote-only playlist picker.
function lighthuntfpppluginPlaylists()
{
    return json(lighthuntfpppluginPlaylistsData());
}

/** $fetch is for tests. */
function lighthuntfpppluginPlaylistsData($fetch = null)
{
    $names = call_user_func($fetch ?: 'LightHunt\\lh_fpp_playlists');
    return array(
        'ok' => true,
        'playlists' => is_array($names) ? array_values($names) : array(),
        'voteOnlyPlaylist' => LightHunt\lh_vote_only_playlist(),
    );
}

// GET /api/plugin/lighthunt-fpp-plugin/shoutoutlights: the lights that may glow during a shout-out and the saved faces.
function lighthuntfpppluginShoutoutLights()
{
    return json(LightHunt\lh_talk_choices());
}

// GET /api/plugin/lighthunt-fpp-plugin/shoutoutlayout: xLights' layout from the newest light file, to find faces in.
function lighthuntfpppluginShoutoutLayout()
{
    return json(LightHunt\lh_talk_layout());
}

// A shout-out change, under the sign lock. Only this player's own page: no other website open in the owner's browser may
// switch a light on. $fn gets the request's JSON.
function lighthuntfpppluginShoutoutPost($fn)
{
    if (!lighthuntfpppluginOwnPage()) return json(array('ok' => false, 'error' => 'Use the Voting tab on this player.'));
    $in = json_decode((string) file_get_contents('php://input'), true);
    $r = LightHunt\lh_sign_locked(function () use ($in, $fn) { return $fn($in); });
    return json($r + array('ok' => false));
}

// POST /api/plugin/lighthunt-fpp-plugin/shoutoutlightsset  {keys: [...], seen: '...'}
function lighthuntfpppluginShoutoutLightsSet()
{
    return lighthuntfpppluginShoutoutPost(function ($in) { return LightHunt\lh_shout_choose($in['keys'] ?? null, $in['seen'] ?? null); });
}

// POST /api/plugin/lighthunt-fpp-plugin/shoutoutfacesset  {faces: [...], offsetMs: 0, seen: facesSeen}
function lighthuntfpppluginShoutoutFacesSet()
{
    return lighthuntfpppluginShoutoutPost(function ($in) { return LightHunt\lh_talk_choose($in['faces'] ?? null, $in['offsetMs'] ?? null, $in['seen'] ?? null); });
}

// POST /api/plugin/lighthunt-fpp-plugin/shoutouttest  {}: plays the bundled clip with the saved faces, on an idle player.
function lighthuntfpppluginShoutoutTest()
{
    return lighthuntfpppluginShoutoutPost(function () { return LightHunt\lh_talk_test(__DIR__ . '/sounds/talk-test.wav'); });
}

// GET /api/plugin/lighthunt-fpp-plugin/audio: phone audio, the songs it would send and how far it is.
function lighthuntfpppluginAudio()
{
    return json(LightHunt\lh_audio_page());
}

// POST /api/plugin/lighthunt-fpp-plugin/audioset  {action: 'send'|'off'}
function lighthuntfpppluginAudioSet()
{
    if (!lighthuntfpppluginOwnPage()) return json(array('ok' => false, 'error' => 'Use the Phone audio tab on this player.'));
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(LightHunt\lh_audio_set(is_array($in) ? $in : array()));
}

/** The same check for the tabs that send JSON: no other website may switch a light on or send the show's songs anywhere. */
function lighthuntfpppluginOwnPage()
{
    return strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) === 'application/json' && lh_from_own_page();
}

// GET /api/plugin/lighthunt-fpp-plugin/lights: what visitors may change, and what the player sees. Asks WLED nothing.
function lighthuntfpppluginLights()
{
    return json(lighthuntfpppluginLightsNow());
}

/** $post is for tests. */
function lighthuntfpppluginLightsNow($post = 'LightHunt\lh_post_json')
{
    $pair = lh_config();
    $c = LightHunt\lh_lights_config();
    $live = lh_read_json('lights-live.json');
    $open = (bool) $c;
    if ($pair && !$c) { // not set up yet: is this open for this show?
        $r = call_user_func($post, '/api/relay/lights', array('state' => 'setup', 'sections' => array()), $pair['key']);
        $open = $r['code'] === 200 && is_array($r['json']) && empty($r['json']['none']);
    }
    return array('ok' => true, 'paired' => (bool) $pair, 'open' => $pair && $open, 'on' => (bool) $c, 'address' => $c['address'] ?? '',
        'sections' => array_column($c['sections'] ?? array(), 'name'), 'state' => $c && $live && time() - (int) $live['at'] < 60 ? $live['state'] : null);
}

// POST /api/plugin/lighthunt-fpp-plugin/lightsset  {do: 'find'|'save'|'off', address, sections: [0, 2]}
function lighthuntfpppluginLightsSet()
{
    if (!lighthuntfpppluginOwnPage()) return json(array('ok' => false, 'error' => 'Use the Lights tab on this player.'));
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(lighthuntfpppluginLightsChange(is_array($in) ? $in : array()) + array('ok' => false));
}

/** $io is for tests. */
function lighthuntfpppluginLightsChange($in, $io = null)
{
    $pair = lh_config();
    if (!$pair) return array('error' => 'Pair this player on the Overview tab first.');
    $was = lh_read_json('lights.json') ?: array();
    if (($in['do'] ?? '') === 'off') { // lights-run.php sees this and gives the lights back
        return lh_write_json('lights.json', array('on' => false) + $was) ? array('ok' => true) : array('error' => lh_cant_save_message());
    }
    $address = LightHunt\lh_lights_address(is_string($in['address'] ?? null) ? $in['address'] : '');
    if (!$address) return array('error' => 'Type the address of a WLED controller on your own network, like 192.168.1.40 or wled-roof.local.');
    $io = $io ?: LightHunt\lh_lights_io($address, $pair['key']);
    $found = LightHunt\lh_lights_probe($io);
    if (isset($found['error'])) return array('error' => $found['error']);
    if (($in['do'] ?? '') !== 'save') {
        // Ticked before, and still the same lights on the same controller.
        $ticked = ($was['mac'] ?? '') === $found['mac'] ? array_column($was['sections'] ?? array(), 'at', 'id') : array();
        foreach ($found['sections'] as &$s) $s['on'] = !$s['frozen'] && ($ticked[$s['id']] ?? null) === $s['at'];
        return array('ok' => true, 'address' => $address, 'name' => $found['name'], 'sections' => $found['sections']);
    }
    $want = is_array($in['sections'] ?? null) ? $in['sections'] : array();
    $sections = array();
    $roof = null; // battles run on the longest one
    foreach ($found['sections'] as $s) {
        if ($s['frozen'] || !in_array($s['id'], $want, true)) continue;
        $sections[] = array('id' => $s['id'], 'name' => $s['name'], 'at' => $s['at']);
        if ($found['battles'] && $s['leds'] >= 30 && (!$roof || $s['leds'] > $roof['leds'])) $roof = $s;
    }
    if (!$sections || count($sections) !== count($want)) return array('error' => 'The sections in WLED changed. Press Find sections and pick them again.');
    $slots = LightHunt\lh_lights_install($io, function ($presets) {
        // Already set up, so nothing gets written: the copy from before we ever wrote stays.
        if (in_array(LightHunt\LH_LIGHTS_HOLD_NAME, array_column($presets, 'n'), true)) return true;
        return lh_write_json('lights-presets-' . date('Ymd-His') . '.json', $presets);
    });
    if (isset($slots['error'])) return $slots;
    if (!lh_config()) return array('error' => 'This player was unpaired.');
    $battle = $roof ? array('battle' => $roof['id']) : array();
    if (!lh_write_json('lights.json', array('on' => true, 'address' => $address, 'mac' => $found['mac'], 'sections' => $sections) + $battle + $slots)) return array('error' => lh_cant_save_message());
    return array('ok' => true); // the daemon looks every few seconds and starts lights-run.php
}

// GET /api/plugin/lighthunt-fpp-plugin/songs: the list in Falcon Player's "Light Hunt - Request Song" command.
function lighthuntfpppluginSongs()
{
    return json(LightHunt\lh_command_songs());
}

// GET /api/plugin/lighthunt-fpp-plugin/feedbackpreview
// The context the feedback form would send, built the same way as the send, so the owner sees the real thing.
function lighthuntfpppluginFeedbackPreview()
{
    $payload = lh_build_feedback('', '', lh_feedback_context(), true);
    return json(array('ok' => true, 'context' => $payload['context']));
}

// POST /api/plugin/lighthunt-fpp-plugin/feedback  {message, email?, includeLog}
function lighthuntfpppluginFeedback()
{
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(lighthuntfpppluginFeedbackSend(is_array($in) ? $in : array()));
}

/** The browser supplies only the words and the log checkbox. Everything else is read here. $post is for tests. */
function lighthuntfpppluginFeedbackSend($in, $post = null)
{
    $message = isset($in['message']) && is_string($in['message']) ? trim($in['message']) : '';
    $length = lh_text_length($message);
    if ($length < LH_FEEDBACK_MIN) {
        return array('ok' => false, 'reason' => 'Write at least ' . LH_FEEDBACK_MIN . ' characters.');
    }
    if ($length > LH_FEEDBACK_MAX) {
        return array('ok' => false, 'reason' => 'Keep it under ' . LH_FEEDBACK_MAX . ' characters.');
    }
    $email = isset($in['email']) && is_string($in['email']) ? trim($in['email']) : '';
    if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        return array('ok' => false, 'reason' => 'That email address does not look right.');
    }
    $cfg = lh_config();
    $payload = lh_build_feedback($message, $email, lh_feedback_context(), isset($in['includeLog']) && $in['includeLog'] === true);
    $r = call_user_func($post ? $post : 'LightHunt\\lh_post_json', '/api/feedback/report', lh_encode_report($payload), $cfg ? $cfg['key'] : null);
    $result = lh_feedback_result($r);
    lh_log($result['ok'] ? 'Feedback sent' : 'Feedback not sent (HTTP ' . (int) $r['code'] . ')');
    return $result;
}

/* ---------- Show doctor ---------- */

// GET /api/plugin/lighthunt-fpp-plugin/doctor: the last check (null before the first) and the report switch.
function lighthuntfpppluginDoctor()
{
    return json(array('ok' => true, 'last' => lh_read_json('doctor-results.json'), 'report' => lh_doctor_report_enabled(), 'paired' => (bool) lh_config()));
}

// GET /api/plugin/lighthunt-fpp-plugin/doctordesign: models and outputs for the channel layout check on this page.
function lighthuntfpppluginDoctorDesign()
{
    return json(array('ok' => true) + lh_doctor_design_config(lh_media_dir() . '/config'));
}

// POST /api/plugin/lighthunt-fpp-plugin/doctorrun: Run again. Checks now, then sends the summary if the report is on.
function lighthuntfpppluginDoctorRun()
{
    return json(lighthuntfpppluginDoctorRunWith());
}

/** $gather and $post are for tests. */
function lighthuntfpppluginDoctorRunWith($gather = null, $post = null)
{
    $doc = lh_doctor_check(time(), $gather);
    return array('ok' => true, 'last' => $doc, 'sent' => lh_doctor_send($doc, $post));
}

// POST /api/plugin/lighthunt-fpp-plugin/doctorsetting  {report: true|false}
function lighthuntfpppluginDoctorSetting()
{
    $in = json_decode((string) file_get_contents('php://input'), true);
    return json(lighthuntfpppluginDoctorSettingSet(is_array($in) ? $in : array()));
}

function lighthuntfpppluginDoctorSettingSet($in)
{
    if (!isset($in['report']) || !is_bool($in['report'])) {
        return array('ok' => false, 'error' => 'report must be true or false');
    }
    if (!lh_write_json('doctor-settings.json', array('report' => $in['report'], 'changedAt' => gmdate('c')))) {
        return array('ok' => false, 'error' => lh_cant_save_message());
    }
    lh_log($in['report'] ? 'Show doctor pre-show report turned on' : 'Show doctor pre-show report turned off');
    return array('ok' => true, 'report' => $in['report']);
}

function lighthuntfpppluginMatrix()
{
    $info = LightHunt\lh_matrix_models();
    $cfg = lh_read_json('matrix.json');
    $pair = lh_config();
    $info['doctor'] = LightHunt\lh_doctor_sign($cfg, $info, lh_read_json('status.json'), LightHunt\lh_sign_clock());
    $info['settings'] = $cfg ? array_intersect_key($cfg, array_flip(array('model','dedicated','width','height','layout','station','messages','showtimes','beforeMinutes','afterMinutes','darkStart','darkEnd'))) : null;
    $info['paired'] = (bool) $pair;
    $info['displayId'] = isset($pair['displayId']) ? (int) $pair['displayId'] : null;
    $info['sign'] = LightHunt\lh_sign_state();
    return json($info);
}

function lighthuntfpppluginMatrixSetting()
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json' || ($_SERVER['HTTP_X_LIGHTHUNT_MANUAL'] ?? '') !== '1'
        || !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', array('same-origin','none'), true)) {
        return json(array('error'=>'Use the Tune To tab on this player.'));
    }
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) return json(array('error'=>'Invalid sign request.'));
    if (($in['action'] ?? null) === 'preview') return json(LightHunt\lh_sign_change($in));
    return json(LightHunt\lh_sign_locked(function () use ($in) { return LightHunt\lh_sign_change($in); }));
}

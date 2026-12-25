<?php
/**
 * Falcon Player commands the owner can schedule or wire to a button (commands/descriptions.json). A command leaves a note
 * in the data folder; the poller sends it, because Falcon Player stands still until a command's script ends.
 */

namespace LightHunt;

const LH_COMMANDS = array('Voting on' => 'on', 'Voting off' => 'off', 'View only on' => 'view_only', 'View only off' => 'picks', 'Clear the line' => 'clear');
const LH_COMMAND_KEEP_SECONDS = 43200; // half a day: "off" at 10 PM still counts when the internet is back at 2 AM
const LH_REQUEST_KEEP_SECONDS = 120; // whoever pressed the button has moved on

/** The notes waiting, oldest first. */
function lh_command_notes()
{
    clearstatcache();
    $files = array_filter(glob(lh_file('command-*')) ?: array(), function ($f) { return substr($f, -4) !== '.tmp'; });
    sort($files);
    return $files;
}

/** Throws the notes away: a new pairing must not get what was meant for the last one. */
function lh_command_forget()
{
    foreach (glob(lh_file('command-*')) ?: array() as $file) {
        @unlink($file);
    }
    @unlink(lh_skip_file()); // unpaired, or removed: nothing of ours stays among the owner's playlists
    @unlink(lh_file('songs-sound'));
    @unlink(lh_file('songs.json')); // the last display's songs: a button must not offer them, and a new pairing may send its first list in daylight
}

/** What the plugin page shows about the last command. */
function lh_command_said($what, $message)
{
    lh_log('Command "' . $what . '": ' . $message);
    lh_write_json('command.json', array('what' => $what, 'message' => $message, 'at' => time()), 0644); // the plugin page may run as another user
}

/** Sends the oldest note. One a poll, so a pile of them never holds up a winner. Kept and tried again while Light Hunt is out of reach. */
function lh_command_tick(&$S, $key, $io, $mono, $online)
{
    foreach (lh_command_notes() as $file) {
        $lines = explode("\n", (string) @file_get_contents($file, false, null, 0, 1000), 2);
        $what = trim(lh_clip(str_replace(array("\r", "\n"), ' ', $lines[1] ?? ''), 300));
        $request = $lines[0] === 'request';
        $body = $request ? array('command' => 'request', 'song' => $what) : array('command' => LH_COMMANDS[$what] ?? null);
        if ($what === '' || $body['command'] === null) {
            @unlink($file);
            lh_command_said($what === '' ? 'nothing' : $what, 'Not a Light Hunt command. Open the command and pick from its list.');
            continue;
        }
        if (abs(time() - (int) @filemtime($file)) > ($request ? LH_REQUEST_KEEP_SECONDS : LH_COMMAND_KEEP_SECONDS)) {
            @unlink($file);
            lh_command_said($what, 'Light Hunt was out of reach for too long, so it was dropped.');
            continue;
        }
        if (!lh_voting_enabled()) {
            @unlink($file);
            lh_command_said($what, 'Song voting is off on this player, so nothing changed.');
            continue;
        }
        if (!$online || $mono < ($S['commandTry'] ?? 0) || lh_vote_finishing($S['vote'])) {
            continue; // stays, and so do the ones behind it, unless they are too old by now
        }
        $r = call_user_func($io['vote'], '/api/relay/vote/command', $body, $key);
        // A 200 that is not Light Hunt's, such as a hotel's sign-in page, is no answer either.
        if ($r['code'] === 0 || $r['code'] === 429 || $r['code'] >= 500 || ($r['code'] === 200 && !is_bool($r['json']['ok'] ?? null))) {
            $S['commandTry'] = $mono + max(10, $r['code'] === 429 ? lh_retry_after($r['retryAfter'] ?? 0) : 0);
            return;
        }
        @unlink($file);
        $message = $r['json']['message'] ?? null;
        lh_command_said($what, $r['code'] === 200 && is_string($message) ? lh_clip($message) : 'Light Hunt refused it (HTTP ' . $r['code'] . ').');
        return;
    }
}

/** The songs a button can ask for, for the command's list: what Light Hunt has, or this player's sequences until it has one. */
function lh_command_songs()
{
    $songs = lh_read_json('songs.json');
    if (!is_array($songs) || !$songs) {
        $songs = array_map('basename', glob(lh_media_dir() . '/sequences/*.fseq') ?: array());
    }
    $songs = array_values(array_filter($songs, 'is_string'));
    sort($songs, SORT_NATURAL | SORT_FLAG_CASE);
    return $songs;
}

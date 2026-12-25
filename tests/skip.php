<?php
// "Don't repeat a pick", run through the real poller step against a small stand-in for Falcon Player's playlist.
namespace LightHunt;

$media = sys_get_temp_dir() . '/lh-skip-' . uniqid(getmypid() . '-');
foreach (array('plugindata/lighthunt-fpp-plugin', 'playlists', 'logs') as $d) mkdir("$media/$d", 0775, true);
putenv('FPP_MEDIA_DIR=' . $media);
putenv('LIGHTHUNT_SHM_DIR=' . $media . '/none');
require_once __DIR__ . '/../lib/lighthunt.php';
$count = 0;
function same($got, $want, $what)
{
    global $count;
    $count++;
    if ($got !== $want) {
        fwrite(STDERR, "FAIL: $what\n  got  " . json_encode($got) . "\n  want " . json_encode($want) . "\n");
        exit(1);
    }
}
function song($n) { return array('type' => 'both', 'sequenceName' => "$n.fseq", 'mediaName' => "$n.mp3"); }

/**
 * Falcon Player as far as this needs it (Playlist.cpp 10.2). It plays its own loaded copy of the list, and takes a changed
 * file only when a loop ends by itself. One insert slot, read from the file when a song ends. An inserted item shows as row
 * 1 of 1, playing, with repeat off, whatever the show underneath is doing. "Start Playlist At Item" on the running show
 * moves inside it, forgets a stop, and counts loops from nought.
 */
class Player
{
    public $file, $rows, $repeat, $row = 1, $inserted = null, $slot = null, $left, $played = 0, $order = array(), $status = 'playing', $version = '10.2', $random = 0, $end = null, $more = array(), $extra = 0, $pauses = 0, $loop = 0, $stop = null, $seen = false, $other = null, $name = 'Show', $under = array(), $gap = null, $lag = false, $lagged = null, $looks = 0;
    const LONG = 60;
    function __construct($songs, $repeat = true, $more = array()) { $this->file = $this->rows = self::rows($songs); $this->repeat = $repeat; $this->more = $more; $this->start(); }
    static function rows($songs) { return array_map(function ($s) { return is_string($s) ? song($s) : $s; }, $songs); }
    function doc() { return $this->more + array('name' => 'Show', 'leadIn' => array(), 'leadOut' => array(), 'mainPlaylist' => $this->file, 'loopCount' => 0, 'random' => $this->random); }
    function now() { return $this->inserted ?? $this->rows[$this->row - 1]; }
    function start() { if (($this->now()['type'] ?? '') === 'command') { $this->left = 1; return $this->second(); } $this->left = isset($this->now()['sequenceName']) ? ($this->now()['long'] ?? self::LONG) : 3; $this->played = 0; if (($this->now()['type'] ?? '') === 'pause') $this->pauses++; if (isset($this->now()['sequenceName'])) $this->order[] = basename($this->now()['sequenceName'], '.fseq') . ($this->inserted ? '*' : ''); }
    function insert($list, $n) { $this->slot = array($list, $n); return true; }
    function stop($how) { $this->stop = $how; $this->seen = true; } // pressed: what plays now says so, a song inserted after it does not
    function idle() { $this->status = 'idle'; $this->stop = null; $this->order[] = '[idle]'; }
    function again() { $this->status = 'playing'; $this->rows = $this->file; $this->row = 1; $this->loop = 0; $this->inserted = null; $this->start(); }
    function second()
    {
        if ($this->status === 'idle') return;
        $this->played++;
        if (--$this->left > 0) return;
        if ($this->slot) {
            list($list, $n) = $this->slot;
            $this->slot = null;
            $path = lh_media_dir() . "/playlists/$list.json";
            $doc = $list === 'Show' ? $this->doc() : (is_file($path) ? json_decode(file_get_contents($path), true) : null);
            $item = $doc['mainPlaylist'][$n - 1] ?? null;
            if ($item && $item['type'] !== 'command') { $this->inserted = $item; $this->seen = false; return $this->start(); }
            if ($item) {
                same(array($item['command'], $item['args'][0], $item['args'][2] === 'true'), array('Start Playlist At Item', 'Show', $this->repeat), 'the jump stays inside the running show');
                $this->inserted = $this->stop = null;
                $this->loop = 0;
                $this->row = (int) $item['args'][1];
                return $this->start();
            }
        }
        $this->inserted = null;
        if ($this->stop === 'song') return $this->idle();
        if (++$this->row > count($this->rows)) {
            $this->loop++;
            if (!$this->repeat || $this->stop === 'loop' || (($this->more['loopCount'] ?? 0) && $this->loop >= $this->more['loopCount'])) return $this->idle();
            $this->rows = $this->file;
            $this->row = 1;
        }
        $this->start();
    }
    function status()
    {
        $this->looks++;
        if ($this->lag && count($this->order) > 1 && $this->lagged !== count($this->order)) { // the first look at this song
            $this->lagged = count($this->order);
            $was = array($this->played, $this->left);
            list($this->played, $this->left) = array(self::LONG - 2, 2);
            $s = $this->status();
            list($this->played, $this->left) = $was;
            return $s;
        }
        if ($this->other) return $this->other->status(); // the scheduler put another list in its place
        $in = $this->inserted !== null;
        $idle = $this->status === 'idle';
        $said = $idle ? 'idle' : ($this->stop && (!$in || $this->seen) ? 'stopping gracefully' . ($this->stop === 'loop' ? ' after loop' : '') : 'playing');
        return ($this->gap && !$in && $this->played < 3 ? $this->gap : array()) + array('version' => $this->version, 'fppd' => 'running', 'mode_name' => 'player', 'status_name' => $said, 'status' => $idle ? 0 : 1, 'random' => $this->random,
            'repeat_mode' => $in ? '0' : ($this->repeat ? '1' : '0'), 'seconds_played' => (string) $this->played, 'seconds_remaining' => (string) $this->left,
            'current_sequence' => $idle ? '' : ($this->now()['sequenceName'] ?? ''), 'current_song' => $idle ? '' : ($this->now()['mediaName'] ?? ''),
            'current_playlist' => array('playlist' => $idle ? '' : $this->name, 'index' => $in ? '1' : (string) $this->row, 'count' => $in ? '1' : (string) (count($this->rows) + $this->extra)),
            'breadcrumbs' => $this->inserted ? array_merge($this->under, array('Show')) : $this->under, 'scheduler' => $this->end === null ? array() : array('currentPlaylist' => array('playlistName' => 'Show', 'actualEndTime' => $this->end)));
    }
}
/**
 * Plays $seconds. $picks is song playing => the song visitors pick while it does, or (song, its intro). Returns what played:
 * an asterisk marks something inserted. $net says at which seconds Light Hunt can be reached. $late: the poller starts mid-show.
 */
function play($p, $seconds, $picks = array(), $options = array('skipRepeats' => true), $each = null, $net = null, $late = false)
{
    lh_write_json('config.json', array('key' => 'lhr_' . str_repeat('k', 43), 'displayId' => 1, 'pairedAt' => 'x'));
    lh_write_json('voting.json', array('enabled' => true) + $options);
    $S = lh_new_state();
    $round = 0;
    $next = array();
    $t = 0;
    $up = function () use (&$t, $net) { return $net === null || $net($t); };
    // A slow answer: the show goes on meanwhile. $GLOBALS['slow'] says how many seconds a call takes.
    $slow = function ($what) use ($p, &$t, $each) { for ($i = isset($GLOBALS['slow']) ? $GLOBALS['slow']($what, $p) : 0; $i > 0; $i--) { if ($each) $each($p, $t); $p->second(); $t++; } };
    $io = array(
        'rand' => function () { return 0.5; }, // the wait before a retry, the same in every run
        'status' => array($p, 'status'), 'tags' => function () { return array('title' => '', 'artist' => ''); },
        'playlist' => array($p, 'doc'), 'playlistRaw' => array($p, 'doc'), 'command' => array($p, 'insert'),
        'post' => function ($key, $json) use (&$next, $up, $slow) { $slow('post'); if (!$up()) return array('code' => 0, 'json' => null); $next[] = array_column(json_decode($json, true)['upNext'] ?? array(), 'name'); return array('code' => 200, 'json' => array('ok' => true, 'voting' => true)); },
        'vote' => function ($path, $body) use (&$round, &$picks, $p, $up, $slow) {
            $slow(basename($path));
            if (!$up()) return array('code' => 0, 'json' => null, 'retryAfter' => null);
            $json = array('ok' => true);
            if ($path === '/api/relay/vote/round') $json = array('status' => 'opened', 'roundId' => 'r' . ++$round);
            if ($path === '/api/relay/vote/claim') {
                $now = end($p->order);
                $json = isset($picks[$now]) ? array('status' => 'winner', 'songId' => 's', 'lorName' => ((array) $picks[$now])[0] . '.fseq') + (is_array($picks[$now]) ? array('intro' => array('lorName' => $picks[$now][1] . '.fseq')) : array()) : array('status' => 'no_votes');
                unset($picks[$now]);
            }
            return array('code' => 200, 'json' => $json, 'retryAfter' => null);
        },
    );
    if (!$late) lh_tick($S, time(), array('status' => function () use ($p) { return array('status_name' => 'idle', 'status' => 0, 'seconds_played' => '0', 'seconds_remaining' => '0', 'current_sequence' => '', 'current_song' => '', 'current_playlist' => array('playlist' => '', 'index' => '0', 'count' => '0')) + $p->status(); }) + $io, 4990);
    for ($poll = 0; $t < $seconds - 1; $t++) {
        if ($each) $each($p, $t);
        if ($t >= $poll) { lh_tick($S, time() + $t, $io, 5000 + $t); $poll = $t + lh_poll_seconds($S, 5000 + $t); }
        $p->second();
    }
    $GLOBALS['next'] = $next;
    return implode(' ', $p->order);
}
// The owner's two switches live in one file, and neither changes the other.
require_once __DIR__ . '/../api.php';
@unlink(lh_file('config.json'));
same(\lighthuntfpppluginVotingSet(array('skipRepeats' => true))['ok'], false, 'an unpaired player saves nothing');
lh_write_json('config.json', array('key' => 'lhr_' . str_repeat('k', 43), 'displayId' => 1));
same(lh_skip_enabled(), false, 'off at first');
\lighthuntfpppluginVotingSet(array('enabled' => false));
\lighthuntfpppluginVotingSet(array('skipRepeats' => true));
same(array(lh_voting_enabled(), lh_skip_enabled()), array(false, false), 'the tick alone does not undo a no on this player, and does nothing while it stands');
\lighthuntfpppluginVotingSet(array('enabled' => true));
same(array(lh_voting_enabled(), lh_skip_enabled()), array(true, true), 'with voting on, it counts');
\lighthuntfpppluginVotingSet(array('enabled' => false));
\lighthuntfpppluginVotingSet(array('enabled' => true));
same(lh_skip_enabled(), true, 'voting off and on again keeps the tick');
\lighthuntfpppluginVotingSet(array('skipRepeats' => false));
same(array(lh_voting_enabled(), lh_skip_enabled()), array(true, false), 'and it comes off alone');
same(\lighthuntfpppluginVotingSet(array('skipRepeats' => 'yes'))['ok'], false, 'only yes or no');

$five = array('A', 'B', 'C', 'D', 'E');

same(play(new Player($five), 480, array('A' => 'C'), array()), 'A C* B C D E A B', 'off until the owner ticks it: the pick plays again two songs later, as today');
same(play(new Player($five), 480, array('A' => 'C')), 'A C* B D E A B C', 'on: its own row is skipped once, and it is back in the next loop');
foreach (array('10.4', '10.6') as $newer) {
    $p = new Player($five);
    $p->version = $newer;
    same(play($p, 480, array('A' => 'C')), 'A C* B C D E A B', "ticked on Falcon Player $newer: treated as off, the pick plays again and the show is never restarted");
    same(lh_read_json('status.json')['canSkip'] ?? null, false, "and the page is told the option can't be used on $newer");
}
play(new Player($five), 300, array('A' => 'C'));
same(in_array(array('C.fseq', 'D.fseq', 'E.fseq'), $next, true), false, 'visitors are not told it comes up next');
same(in_array(array('D.fseq', 'E.fseq', 'A.fseq'), $next, true), true, 'they see the songs that do');
same(is_file($media . '/playlists/lighthunt-skip.json'), false, 'our one-row playlist is gone afterwards');
same(play(new Player($five), 480, array('A' => 'C', 'C*' => 'D')), 'A C* D* B E A B C', 'two picks in a row: both rows are skipped with one jump');
same(play(new Player($five), 420, array('A' => 'B')), 'A B C D E A B', 'the next row anyway: it plays there, once, and is no pick to skip');
same(play(new Player($five), 480, array('B' => 'C', 'D' => 'A')), 'A B C D A* E B C', 'nothing left out: C played in its place, and the jump goes over the end of the list');
same(play(new Player($five), 480, array('A' => 'C', 'B' => 'E')), 'A C* B E* D A B C', 'a pick waits to play: the skip waits a song');
same(play(new Player(array('A', 'B', 'C', 'D')), 420, array('A' => 'D')), 'A D* B C A B C', 'the last row of the list: on to the top');
same(play(new Player(array('A', 'B', 'C')), 360, array('A' => 'C')), 'A C* B C A B', 'a list of three looks like something inserted, so it is left alone');
same(play(new Player(array('A', 'B')), 360, array('B' => 'B')), 'A B B* A B A', 'a show of two never runs dry');

// Every row of the show was picked: there is nothing to go to, so the show just plays on.
same(play(new Player($five), 600, array('A' => 'E', 'E*' => 'D', 'D*' => 'C')), 'A E* D* C* B A B C D E', 'three picks in a row, all behind B: over the end, back to A');
same(play(new Player(array('A', 'B', 'C', 'D')), 600, array('A' => 'C', 'C*' => 'D', 'D*' => 'A', 'A*' => 'C')), 'A C* D* A* C* B C B C D', 'all but one song heard: there is nothing to go to, so C plays, and only then are D and A skipped');
// Longer than half an hour ago.
$long = range('A', 'Z');
$long = array_merge($long, array_map(function ($c) { return "$c$c"; }, range('A', 'P')));
$order = play(new Player($long), 60 * 36, array('A' => 'HH'));
same(array(substr($order, 0, 5), strpos($order, ' GG HH II') !== false), array('A HH*', true), 'half an hour later it may play again');

// A pause between songs goes with the song that is skipped. A command does not: it may switch something on.
$pause = array('type' => 'pause', 'duration' => 3);
$command = array('type' => 'command', 'command' => 'x');
$p = new Player(array('A', $pause, 'B', $pause, 'C', $pause, 'D', $pause));
same(play($p, 440, array('A' => 'C')), 'A C* B D A B C D', 'a show with a pause after every song');
same($p->pauses, 6, 'one pause between songs, as the owner has it, and none doubled');
same(play(new Player(array('A', 'B', $command, 'C', 'D')), 440, array('A' => 'C')), 'A C* B C D A B C', 'a command stands before the pick: both play');
same(play(new Player(array('A', 'B', 'C', $command, 'D')), 440, array('A' => 'C')), 'A C* B D A B C D', 'a command stands behind it: the show goes on with the command');

// When it must do nothing at all.
$quiet = 'A C* B C D E A B';
$p = new Player($five); $p->version = '9.5.2';
same(play($p, 480, array('A' => 'C')), $quiet, 'Falcon Player 9 loses the jump, so it is never tried');
$p = new Player($five); $p->version = '10.1';
same(play($p, 480, array('A' => 'C')), $quiet, 'nor on 10.1');
$p = new Player($five); $p->extra = 2;
same(play($p, 480, array('A' => 'C')), $quiet, 'the file has other rows than the show that runs');
$p = new Player($five);
same(play($p, 480, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) { $p->end = $t > 160 ? time() + 40 : null; }), $quiet, 'the schedule is about to stop the show');
$p = new Player($five);
same(play($p, 200, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) { if ($t === 130) $p->stop('loop'); }), 'A C* B C', 'stopping after this loop: no jump that would forget it');
same(play(new Player($five, true, array('loopCount' => 2)), 900, array('A' => 'C')), 'A C* B C D E A B C D E [idle]', 'a set number of loops: a jump would start the count again, so there is none');
same(play(new Player($five, false), 480, array('C' => 'E')), 'A B C E* D E [idle]', 'the last row of a show that ends: it plays, or the show would stop early');

// A poller that starts in the middle can't know which list Falcon Player loaded: the file may have changed since.
$p = new Player($five);
same(play($p, 960, array('A' => 'C', 'D' => 'B'), array('skipRepeats' => true), null, null, true), 'A C* B C D B* E A C D E A B C D E', 'started mid-show: left alone until the show has started over once');

// What two reviews found on 2026-12-24. Each of these lost a song or brought one back that nobody picked.
$out = function ($t) { return $t < 70 || $t > 420; };
same(play(new Player($five), 960, array('A' => 'D'), array('skipRepeats' => true), null, $out), 'A D* B C D E A B C D E A B C D E', 'the internet drops during the pick: it plays again, and nothing is lost');
foreach (array(65, 100, 150, 200) as $from) foreach (array(60, 170, 400) as $long) {
    $got = play(new Player($five), 960, array('A' => 'D'), array('skipRepeats' => true), null, function ($t) use ($from, $long) { return $t < $from || $t > $from + $long; });
    same(in_array($got, array('A D* B C E A B C D E A B C D E A', 'A D* B C D E A B C D E A B C D E')), true, "D is skipped once or not at all, and nothing else changes: an outage of $long seconds from second $from");
}
same(play(new Player($five), 600, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) { if ($t === 80 || $t === 200) lh_write_json('voting.json', array('enabled' => $t === 200, 'skipRepeats' => true)); }),
    'A C* B C D E A B C D', 'voting switched off during a pick and on again: the show just plays on');

$tune = array('type' => 'both', 'sequenceName' => 'T.fseq', 'mediaName' => 'T.mp3', 'long' => 15);
$p = new Player(array('A', $tune, 'B', $tune, 'C', $tune, 'D', $tune));
same(play($p, 800, array('A' => 'C')), 'A C* T B T D T A T B T C T D T A T B T C T', 'the same clip between all songs: C is skipped once, and the clip never plays twice in a row');

$p = new Player(array($pause, 'A', $pause, 'B', $pause, 'C', $pause, 'D'));
same(play($p, 620, array('B' => 'C')), 'A B C* D A B C D A B', 'picked right before its own turn: skipped once, not again in the next loop');

$p = new Player($five);
same(play($p, 700, array('A' => 'C', 'B' => 'E'), array('skipRepeats' => true), function ($p, $t) { if ($t === 125) $p->stop('loop'); }), 'A C* B E* C D E [idle]', 'a stop pressed before a second pick still counts while that pick plays');
$p = new Player($five);
same(play($p, 400, array('A' => 'C', 'B' => 'E'), array('skipRepeats' => true), function ($p, $t) { if ($t === 200) $p->stop('loop'); }) , 'A C* B E* C D E', 'and so does one pressed during it');
foreach (array('song' => 'A C* B [idle]', 'loop' => 'A C* B C D E [idle]') as $stop => $want) {
    $p = new Player($five);
    same(play($p, 600, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) use ($stop) { if ($t === 177) $p->stop($stop); }), $want, "a stop ($stop) three seconds before the end, after the jump went in");
    same(is_file(lh_skip_file()), false, 'and its file is gone');
}

$p = new Player(array('A', 'B', 'I', 'C', 'I', 'D', 'E'));
same(play($p, 780, array('A' => array('C', 'I'))), 'A I* C* B I D E A B I C I D', 'a pick with an intro: its row goes with its intro, and D keeps the same intro');
$p = new Player(array('A', 'B', 'I', 'C', 'D', 'E'));
same(play($p, 660, array('A' => array('E', 'I'))), 'A I* E* B I C D A B I C', 'the intro itself is no pick: C keeps it');
$p = new Player(array('A', 'B', 'N', 'C', 'D'));
same(play($p, 360, array('A' => 'C')), 'A C* B N D A', 'an announcement we do not know as an intro still plays');

$p = new Player($five);
same(play($p, 720, array('A' => 'D'), array('skipRepeats' => true), function ($p, $t) { if ($t === 130) $p->file = Player::rows(array('A', 'C', 'D', 'B', 'E')); }), 'A D* B C E A C D B E A C', 'the list is changed while it plays: rows are counted in the one that runs, until it starts over');
$p = new Player($five);
$p->file = Player::rows(array('A', 'D', 'C', 'B', 'E'));
same(play($p, 720, array('A' => 'C'), array('skipRepeats' => true), null, null, true), 'A C* B C D E A D C B E A', 'changed before the poller started: nothing is skipped by the wrong list');
same(play(new Player(array('A', 'B', array('type' => 'both', 'sequenceName' => 'X.fseq', 'enabled' => 0), 'C', 'D')), 420, array('A' => 'C')), 'A C* B X C D A', 'a list with a row switched off is left alone');
// FPP 10.4 and later restart the whole show at a jump, so the option is for 10.2 and 10.3 only.
foreach (array('9.5' => false, '10.1' => false, '10.2' => true, 'v10.2-3-gabc' => true, '10.3' => true, '10.3.1' => true, '10.4' => false, '10.5' => false, '10.5.1' => false, '10.6' => false, '10.20' => false, '11.0' => false, '' => false) as $version => $can) {
    same(lh_skip_version(array('version' => (string) $version)), $can, "the option on Falcon Player '$version'");
}
same(lh_skip_able(array('version' => '10.2'), array('mainPlaylist' => array(song('A'), array('type' => 'playlist', 'name' => 'More')))), false, 'and one with another list inside it');
same(lh_skip_able(array('version' => '10.2'), array('mainPlaylist' => array(song('A'), array('playOnce' => 1) + song('B')))), false, 'and one with a row that plays only once');
same(lh_skip_plan(array('leadIn' => array(song('L'), song('M')), 'mainPlaylist' => array(song('A'), song('B'))), 2, true, array('A.fseq' => 1, 'B.fseq' => 1), array()), null, 'from the lead-in, with every song of the show heard: there is nothing to go to');
set_error_handler(function ($n, $m) { fwrite(STDERR, "FAIL: $m\n"); exit(1); });
same(lh_skip_plan(array('mainPlaylist' => array(song('A'), song('B'), $pause)), 1, false, array('B.fseq' => 1), array()), array('names' => array('B.fseq'), 'row' => 3), 'the last song of a show that ends, with a pause behind it');
restore_error_handler();
same(lh_skip_plan(array('leadIn' => array(song('L'), song('M')), 'mainPlaylist' => array(song('A'), song('B'))), 2, true, array('A.fseq' => 1), array()), array('names' => array('A.fseq'), 'row' => 4), 'from the lead-in into the show');

// The scheduler puts a short list in the show's place, with no silence between.
$p = new Player($five);
play($p, 500, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) {
    if ($t === 150) { $p->other = new Player(array('X', 'Y')); $p->other->name = 'Late'; }
    if ($p->other && $t > 150) $p->other->second();
});
same($p->slot, null, 'another list took over: the old show is not brought back');

// Light Hunt answers slowly.
$GLOBALS['slow'] = function ($what, $p) { return $what === 'post' && !$p->inserted && $p->row === 2 && $p->left <= 5 && !$p->stop ? 3 : 0; };
foreach (array(174, 175, 176, 177) as $press) {
    $p = new Player($five);
    same(play($p, 600, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) use ($press) { if ($t === $press) $p->stop('loop'); }), 'A C* B C D E [idle]', "a stop at second $press, while the poller waits for an answer");
}
$GLOBALS['slow'] = function ($what, $p) { return $what === 'claim' && $p->order === array('A') && $p->left > 2 ? $p->left - 2 : 0; };
same(play(new Player(array('A', 'B', 'I', 'C', 'D', 'E')), 460, array('A' => array('C', 'I'))), 'A I* C* B I C D E', 'the end of A goes by unseen while the poller waits for an answer: no skip');
unset($GLOBALS['slow']);

// A stop the plugin can't see: pressed 3 seconds before a pick that is already queued starts, and the pick says "playing".
foreach (array(177, 178, 179) as $press) {
    $p = new Player($five);
    same(play($p, 700, array('A' => 'C', 'B' => 'E'), array('skipRepeats' => true), function ($p, $t) use ($press) { if ($t === $press) $p->stop('loop'); }), 'A C* B E* C D E [idle]', "a stop at second $press, right before a second pick");
}
// The same song on both sides of a pick is not the same clip twice in a row.
same(lh_skip_plan(array('mainPlaylist' => array(song('A'), song('B'), song('A'), song('C'), song('D'))), 1, true, array('B.fseq' => 1), array(), 'D.fseq'), array('names' => array('B.fseq'), 'row' => 3), 'after a pick, the second A stays');
same(lh_skip_plan(array('mainPlaylist' => array(song('A'), song('B'), song('A'), song('C'), song('D'))), 1, true, array('B.fseq' => 1), array(), 'A.fseq'), array('names' => array('B.fseq', 'A.fseq'), 'row' => 4), 'straight after the first A, it goes');
// Background music under the show: a jump would make Falcon Player forget when that ends (Player.cpp, StartPlaylist).
$p = new Player($five);
$p->under = array('Background');
same(play($p, 480, array('A' => 'C')), $quiet, 'a show on top of another list is left alone');
// Falcon Player's own pause between songs names the next row already.
$gap = array('current_sequence' => 'Global Pause', 'current_song' => '', 'seconds_played' => '0', 'seconds_remaining' => '3');
$p = new Player($five);
$p->gap = $gap;
same(play($p, 480, array('A' => 'C')), 'A C* B D E A B C', 'with a pause between songs, nothing is queued a song early');
// For one look after a song starts, the real player can show the clock of the song before.
$p = new Player($five);
$p->lag = true;
same(play($p, 720, array('A' => 'D', 'B' => 'E')), 'A D* B E* C A B C D E A B', 'the old clock at the first look at each song: still D and E are skipped, and nothing else');
// Once the show has stopped, the poller goes back to every 5 seconds.
$p = new Player($five);
play($p, 400, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) { if ($t === 130) $p->stop('song'); });
same($p->looks < 110, true, "a stopped show is not looked at every second ($p->looks looks)");
// The list is changed while a pick plays, and the show started again from the top. Row 1 is the same song, the rest is not.
$p = new Player($five);
same(play($p, 640, array('A' => 'C'), array('skipRepeats' => true), function ($p, $t) { if ($t === 90) { $p->file = Player::rows(array('A', 'B', 'D', 'C', 'E')); $p->again(); } }), 'A C* A B D C E A B D C E', 'started again on the row it was on: nothing is skipped by the old list');
// A stop pressed in Falcon Player's own pause between songs, right before a pick.
$p = new Player($five);
$p->gap = $gap;
$K = array('status_name' => 'stopping gracefully after loop', 'current_playlist' => array('playlist' => 'Show', 'index' => '3', 'count' => '5')) + $gap + $p->status();
$S = array('vote' => lh_vote_state(), 'skip' => array('show' => 'Show', 'list' => $p->doc(), 'sure' => true, 'row' => 2, 'at' => 2, 'look' => 99, 'now' => 'B.fseq', 'left' => 1) + lh_skip_new_state());
lh_skip_follow($S, $K, array('state' => 'playing'), array('playlistRaw' => array($p, 'doc')), 100);
same($S['skip']['stopping'], true, 'a stop seen in the pause between songs is kept');
// Clicking an earlier row plays the list Falcon Player has, not the changed file.
$turn = array('leadIn' => array(song('L')), 'mainPlaylist' => array(song('A'), song('B'), $pause));
same(array(lh_skip_turned($turn, 3, 2), lh_skip_turned($turn, 4, 2), lh_skip_turned($turn, 1, 2), lh_skip_turned($turn, 2, 3), lh_skip_turned($turn, 2, 2)), array(true, true, true, false, false), 'the show started over by itself, or left its lead-in');
same(lh_skip_turned(array('mainPlaylist' => array(song('A'), song('B'), song('C'), song('D'))), 3, 1), false, 'the owner clicked row 1 while D had yet to play');

// What visitors see next, at every song.
play(new Player(array('A', 'B', $command, 'C', 'D', 'E')), 420, array('A' => 'C'));
same(in_array(array('D.fseq', 'E.fseq', 'A.fseq'), $next, true), true, 'C plays after a command, and is named as next until then');
same(in_array(array('C.fseq', 'D.fseq', 'E.fseq'), $next, true), true, 'yes, C');
$p = new Player($five);
play($p, 200, array('A' => 'D'));
same(in_array(array('C.fseq', 'D.fseq', 'E.fseq'), $next, true), false, 'D is two songs away and already left out');
same(in_array(array('C.fseq', 'E.fseq', 'A.fseq'), $next, true), true, 'from the first word about B on');
play(new Player(array('A', $tune, 'B', $tune, 'C', $tune, 'D', $tune)), 300, array('A' => 'C'));
same(in_array(array('T.fseq', 'D.fseq', 'T.fseq'), $next, true), true, 'with a clip between all songs: the clip that plays stays in, the one that is skipped goes');

file_put_contents(lh_skip_file(), '{}');
play(new Player($five), 10);
same(is_file(lh_skip_file()), false, 'a file left by a poller that stopped is cleared away');
file_put_contents(lh_skip_file(), '{}');
lh_command_forget();
same(is_file(lh_skip_file()), false, 'and by unpairing');
exec('rm -r ' . escapeshellarg($media));
echo "OK: $count skip checks passed\n";

<?php
// Visitor lights against a pretend WLED, on a fake clock. Run: php fpp-plugin/tests/lights.php
require __DIR__ . '/../lib/lighthunt.php';
require __DIR__ . '/../lib/lights.php';
require __DIR__ . '/fixtures/wled-sim.php';
use function LightHunt\{lh_lights_send, lh_lights_address, lh_lights_probe, lh_lights_install, lh_lights_new_state, lh_lights_step, lh_lights_give_back, lh_lights_rgb, lh_lights_full};

$count = 0;
function ok($c, $what) { global $count; $count++; if (!$c) { fwrite(STDERR, "FAIL: $what\n"); exit(1); } }

/** A WLED, a player and a stand-in for Light Hunt that takes turns the way lights_poll() does. */
class Rig
{
    public $t = 1000.0;
    public $sim;
    public $io;
    public $cfg;
    public $L;
    public $online = true;
    public $stop = false;
    public $line = array(); // picks waiting: id => rgb
    public $on = null;      // array(id, rgb, since)
    public $asked = array();
    public $posts = 0;
    public $every = 2;
    public $lose = null;    // given (method, how many requests so far): 'request' never gets there, 'answer' never comes back, 'refused' fails at once
    public $sent = 0;
    public $theirs = array(); // when the owner changed something. Only we have to keep a second between two changes

    public function __construct($owner = null)
    {
        $this->sim = new WledSim(function () { return $this->t; });
        if ($owner) $owner($this);
        $this->io = array(
            'now' => function () { return $this->t; },
            'sleep' => function ($s) { $this->t += $s; },
            'wled' => function ($m, $p, $b) {
                $this->t += 0.02;
                if ($m === 'POST') $this->posts++;
                $lost = $this->lose ? ($this->lose)($m, ++$this->sent) : null;
                $r = $lost && $lost !== 'answer' ? null : $this->sim->json($m, $p, $b);
                $this->t += $lost && $lost !== 'refused' ? 3 : 0.02;
                return $lost ? null : $r;
            },
            'server' => function ($report) { return $this->server($report); },
        );
        $slots = lh_lights_install($this->io, function () { return true; });
        $found = lh_lights_probe($this->io);
        $this->cfg = array('mac' => $found['mac'], 'sections' => array_slice($found['sections'], 0, 2)) + $slots;
        $this->sim->changes = array();
        $this->restart();
    }

    public function restart() { $this->L = lh_lights_new_state($this->t); }

    protected function server($report)
    {
        $this->asked[] = $report['state'];
        $this->t += 0.1;
        if (!$this->online) return null;
        // A color it had only just handed out goes back in line when the controller misses an answer.
        if ($report['state'] === 'unreachable' && $this->on && $this->t - $this->on[2] < 8) {
            $this->line = array($this->on[0] => $this->on[1]) + $this->line;
            $this->on = null;
        }
        $runsOn = $report['state'] === 'unreachable' && $this->on && $this->t - $this->on[2] < 45; // and an older one runs on
        if ($this->stop || ($report['state'] !== 'ready' && !$runsOn)) return array('on' => true, 'every' => $this->every, 'stop' => true);
        if ($this->on && $this->t - $this->on[2] >= 45) $this->on = null;
        if (!$runsOn && $this->line && (!$this->on || $this->t - $this->on[2] >= 10)) {
            $id = array_key_first($this->line);
            $this->on = array($id, $this->line[$id], $this->t);
            unset($this->line[$id]);
        }
        return array('on' => true, 'every' => $this->every)
            + ($this->on ? array('show' => array('id' => $this->on[0], 'rgb' => $this->on[1], 'seconds' => (int) ceil(45 - ($this->t - $this->on[2])))) : array());
    }

    /** The player runs for this many seconds. */
    public function run($seconds)
    {
        for ($end = $this->t + $seconds; $this->t < $end;) $this->t += lh_lights_step($this->L, $this->cfg, $this->io);
        $this->sim->tick();
    }

    /** The player is dead for this many seconds. WLED is on its own. */
    public function dead($seconds) { $this->t += $seconds; $this->sim->tick(); }

    /** The owner, in WLED's own app. */
    public function app($body)
    {
        $n = count($this->sim->changes);
        $this->sim->json('POST', '/json/state', $body);
        $this->t += 0.1;
        $this->sim->tick();
        foreach (array_slice($this->sim->changes, $n) as $c) $this->theirs[] = round($c[0], 3);
    }

    /** The shortest time between two changes anywhere on the house. */
    public function gap()
    {
        $times = array_values(array_diff(array_unique(array_map(function ($c) { return round($c[0], 3); }, $this->sim->changes)), $this->theirs));
        sort($times);
        $gap = INF;
        for ($i = 1; $i < count($times); $i++) $gap = min($gap, $times[$i] - $times[$i - 1]);
        return $gap;
    }

    public function shows($id, $rgb)
    {
        $s = $this->sim->st['seg'][$id];
        return $s['fx'] === 0 && $s['col'][0] === $rgb && $this->sim->look()[$id] !== 'dark';
    }
}

$red = array(255, 0, 0);
$blue = array(0, 0, 255);

// Only a device on the owner's own network.
foreach (array('192.168.1.40' => '192.168.1.40', ' http://WLED-roof.local/ ' => 'wled-roof.local', '10.0.0.7:8080' => '10.0.0.7:8080', '172.20.1.1' => '172.20.1.1',
    '8.8.8.8' => null, '172.32.0.1' => null, 'lightshunt.com' => null, '192.168.1.40/json' => null, 'a@192.168.1.4' => null, '169.254.169.254' => null, '' => null) as $in => $out) {
    ok(lh_lights_address($in) === $out, "address $in");
}

// What setup reads and writes.
$r = new Rig();
$found = lh_lights_probe($r->io);
ok(array_column($found['sections'], 'name') === array('Roofline', 'Porch', 'Front door') && $found['battles'], 'sections');
$r->sim->vid = 2405180;
ok(strpos(lh_lights_probe($r->io)['error'], '0.15') !== false, 'WLED 0.14 is refused');
$r->sim->down = true;
ok(isset(lh_lights_probe($r->io)['error']), 'nothing there');
$full = function ($r) { $r->sim->presets[5] = array('n' => 'Christmas', 'on' => true, 'bri' => 128, 'seg' => $r->sim->st['seg']); $r->sim->presets[250] = array('n' => 'Mine', 'bri' => 3); $r->sim->st['ps'] = 5; };
$r = new Rig($full);
ok($r->cfg['hold'] === 249 && $r->cfg['look'] === 248 && $r->sim->presets[250]['n'] === 'Mine' && $r->sim->writes === 1, 'our slots go around the owner\'s');
ok(lh_lights_install($r->io, function () { return true; }) === array('hold' => 249, 'look' => 248) && $r->sim->writes === 1, 'setting up again writes nothing');
ok(isset(lh_lights_install($r->io, function () { return false; })['error']), 'no backup, no writing');

// 50 picks, ten phones at a time. The right sections, the right color, never two changes within a second.
$r = new Rig($full);
$before = $r->sim->look();
$colors = array($red, array(255, 85, 0), array(0, 255, 0), $blue, array(140, 0, 240), array(150, 125, 95));
$right = 0;
for ($round = 0; $round < 5; $round++) {
    for ($i = 0; $i < 10; $i++) $r->line["pick-$round-$i"] = $colors[($round * 10 + $i) % 6];
    while ($r->line) {
        $was = $r->on[0] ?? null;
        $r->run(1);
        if ($r->on && $r->on[0] !== $was && $r->shows(0, $r->on[1]) && $r->shows(1, $r->on[1]) && $r->sim->look()[2] === $before[2]) $right++;
    }
}
ok($right === 50, "50 picks, $right right");
$gap50 = $r->gap();
ok($gap50 >= 1, "one change a second, shortest gap $gap50");
$r->run(60);
ok($r->sim->look() === $before && $r->sim->st['ps'] === 5 && $r->sim->writes === 1, 'then the owner\'s preset, with nothing more written to WLED');

// A server that lost its mind: a new color on every check-in, as fast as it can.
$r->every = 0;
$io = $r->io;
$io['server'] = function () use ($r, $red, $blue) { static $n = 0; $n++; return array('every' => 0, 'show' => array('id' => "x$n", 'rgb' => $n % 2 ? $red : $blue, 'seconds' => 999)); };
$r->sim->changes = array();
for ($i = 0; $i < 60; $i++) lh_lights_step($r->L, $r->cfg, $io);
ok(count($r->sim->changes) > 20 && $r->gap() >= 1, 'the player keeps the limit whatever it is told, gap ' . $r->gap());
$r->dead(46);
ok($r->sim->look() === $before, 'and never holds longer than 45 seconds');
ok(array_sum(lh_lights_rgb(array(255, 255, 255))) <= 383 && lh_lights_rgb(array('9999', -4, 0)) === array(255, 0, 0) && lh_lights_rgb('red') === null, 'half of full white at most');

// Our side dies in every way we have. Whatever the owner had on comes back within a minute.
$looks = array(
    'a saved preset' => $full,
    'a playlist of presets' => function ($r) use ($full) {
        $full($r);
        $r->sim->presets[6] = array('n' => 'Slow', 'playlist' => array('ps' => array(5), 'dur' => array(36000), 'repeat' => 0));
        $r->app(array('ps' => 6));
    },
    'colors set by hand' => function ($r) {},
    'a preset that only sets the brightness' => function ($r) { $r->sim->presets[7] = array('n' => 'Dim', 'bri' => 40); $r->app(array('ps' => 7)); },
);
$deaths = array(
    'killed' => function ($r) { $r->dead(46); },
    'internet cut' => function ($r) { $r->online = false; $r->run(46); },
    'restarted' => function ($r) { $r->restart(); $r->run(46); },
    'WLED off the network' => function ($r) { $r->sim->down = true; $r->run(46); $r->sim->down = false; },
);
foreach ($looks as $look => $owner) {
    foreach ($deaths as $death => $die) {
        $r = new Rig($owner);
        $before = $r->sim->look();
        $r->line['a'] = $red;
        $r->run(6);
        ok($r->shows(0, $red) && $r->shows(1, $red) && $r->sim->look()[2] === $before[2], "$look: colored");
        $at = $r->t;
        $die($r);
        ok($r->sim->look() === $before, "$look, $death: back");
        ok(end($r->sim->changes)[0] - $at <= 45, "$look, $death: within 45 seconds");
        ok($r->gap() >= 1, "$look, $death: one change a second");
        // And the next visitor's color still ends in the owner's look, not in the last visitor's color.
        $r->online = true;
        $r->on = null;
        $r->line['b'] = $blue;
        $r->run(20);
        ok($r->shows(0, $blue), "$look, $death: the next pick works");
        $r->dead(46);
        ok($r->sim->look() === $before, "$look, $death: back again");
    }
}

// The owner takes over in WLED's app, in the middle of a visitor's color.
$r = new Rig($full);
$before = $r->sim->look();
$r->line['a'] = $red;
$r->run(6);
$r->app(array('seg' => array(array('id' => 0, 'col' => array(array(9, 9, 9), array(0, 0, 0), array(0, 0, 0))))));
$mine = $r->sim->look()[0];
$r->line['b'] = $blue;
$r->run(120);
ok($r->sim->look()[0] === $mine, 'what the owner set stays');
ok($r->sim->look()[1] === $before[1] && $r->sim->look()[2] === $before[2], 'the section they left alone is theirs again');
ok(end($r->asked) === 'owner' && $r->gap() >= 1, 'visitors wait');
$r->run(600);
ok(end($r->asked) === 'ready', 'for ten minutes');

foreach (array('another preset' => array('ps' => 8), 'the same preset, early' => array('ps' => 5), 'off' => array('on' => false), 'the brightness' => array('bri' => 20)) as $what => $tap) {
    $r = new Rig(function ($r) use ($full) { $full($r); $r->sim->presets[8] = array('n' => 'Blue', 'on' => true, 'bri' => 90, 'seg' => array_map(function ($s) { return array('fx' => 2) + $s; }, $r->sim->st['seg'])); });
    $r->line['a'] = $red;
    $r->run(6);
    $r->app($tap);
    $r->run(20);
    $then = $r->sim->look();
    $r->line['b'] = $blue;
    $r->run(100);
    ok($r->sim->look() === $then && !$r->shows(0, $red) && !$r->shows(0, $blue) && in_array(end($r->asked), array('owner', 'dark'), true), "the owner picks $what");
}

// One tap to take it back.
$r = new Rig($full);
$before = $r->sim->look();
$r->line['a'] = $red;
$r->run(6);
$r->stop = true;
$at = $r->t;
$r->run(6);
ok($r->sim->look() === $before && end($r->sim->changes)[0] - $at < 5, 'back at the next check-in');
$r->stop = false;
$r->run(5);
ok(end($r->asked) === 'ready', 'and we don\'t take our own way back for a change by the owner');
$r = new Rig($full);
$r->line['a'] = $red;
$r->run(6);
lh_lights_give_back($r->L, $r->cfg, $r->io);
$r->dead(1);
ok($r->sim->look() === $before && $r->gap() >= 1, 'and when the plugin is turned off');

// Each of these is something real WLED does that once left a visitor's color on the house. $full saves its look at 128.
$start = function ($n = 5, $owner = null) use ($full, $red) { // a visitor's red has been up for $n seconds
    $r = new Rig($owner ?: $full);
    $r->line['a'] = $red;
    while (!$r->shows(0, $red)) $r->run(0.5);
    $r->dead(max(0, $n - ($r->t - end($r->sim->changes)[0])));
    return $r;
};
$back = function ($r, $before, $within, $what) use ($red, $blue) {
    $at = $r->t;
    while ($r->t < $at + $within && ($r->sim->st['seg'][0]['fx'] === 0 || $r->sim->st['seg'][1]['fx'] === 0)) $r->run(0.5);
    $seg = function ($l) { return array_map(function ($s) { return array($s['fx'], $s['pal'], $s['col']); }, $l); };
    ok($seg($r->sim->st['seg']) === $seg($before['seg']), "$what: their look is back in $within s");
    $r->run(30);
    ok($seg($r->sim->st['seg']) === $seg($before['seg']) && $r->gap() >= 1, "$what: and stays, one change a second");
};
foreach (array(0, 5, 20, 40, 42, 43, 44, 44.6) as $n) {
    foreach (array('a timed preset dims' => array('bri' => 40), 'a timed preset turns off' => array('on' => false), 'a timed preset sets a speed' => array('seg' => array(array('id' => 2, 'sx' => 9)))) as $what => $preset) {
        $r = $start($n, function ($r) use ($full, $preset) { $full($r); $r->sim->presets[7] = array('n' => 'Timed') + $preset; });
        $before = array('seg' => array('2' => array('fx' => 9) + $r->sim->st['seg'][2]) + $r->sim->presets[5]['seg']);
        ksort($before['seg']);
        $r->app(array('ps' => 7));
        $back($r, $before, 8, "$what at $n s");
        ok($r->sim->st['bri'] === ($preset['bri'] ?? 128) && $r->sim->st['on'] === ($preset['on'] ?? true), "$what at $n s: what they set stays");
        // The next evening the lights come on, and a visitor's color ends in their look, never in yesterday's red.
        $r->run(700);
        $r->app(array('on' => true));
        $r->run(5);
        $r->line['b'] = $blue;
        $r->run(20);
        ok($r->shows(0, $blue), "$what at $n s: the next pick works");
        $r->dead(46);
        ok($r->sim->st['seg'][0]['fx'] === 9 && $r->sim->st['bri'] === ($preset['bri'] ?? 128), "$what at $n s: and ends in their look");
    }
    foreach (array('online' => true, 'internet cut' => false) as $net => $online) {
        $r = $start($n);
        $r->online = $online;
        $before = $r->sim->presets[5];
        $r->app(array('nl' => array('on' => true)));
        $back($r, $before, 8, "a nightlight at $n s, $net");
    }
    $r = $start($n);
    $before = $r->sim->presets[5];
    $r->app(array('bri' => 40));
    $back($r, $before, 8, "they dim it at $n s");
    // In a color's last 2 seconds WLED's timer can end it before the player looks, and that loads the old brightness.
    ok($n > 42 || $r->sim->st['bri'] === 40, "they dim it at $n s: and it stays dim");
}
$r = $start();
$r->app(array('seg' => array(array('id' => 0, 'fx' => 2))));
$r->run(20);
ok($r->sim->st['seg'][0]['fx'] === 2 && $r->sim->st['seg'][1]['fx'] === 9 && end($r->asked) === 'owner', 'a tap on an effect: theirs stays, the other section is theirs again');
$r = $start(5, function ($r) use ($full, $red) { $full($r); $r->sim->presets[7] = array('n' => 'All red', 'on' => true, 'bri' => 90, 'seg' => array_map(function ($s) use ($red) { return array('fx' => 0, 'col' => array($red, array(0, 0, 0), array(0, 0, 0))) + $s; }, $r->sim->st['seg'])); });
$r->app(array('ps' => 7));
$r->run(30);
ok($r->shows(0, $red) && $r->sim->st['ps'] === 7, 'they load a whole look in the visitor\'s very color: it is theirs and stays');
$r = $start(5, function ($r) use ($full) { $full($r); $r->sim->presets[7] = array('n' => 'Off', 'on' => false); });
$before = $r->sim->presets[5];
$n = 0;
$r->lose = function ($m) use (&$n) { return $m === 'POST' && ++$n <= 2 ? 'request' : null; };
$r->app(array('ps' => 7));
$back($r, $before, 30, 'putting it back gets lost twice');
ok($r->sim->st['on'] === false, 'and it stays off');

// Dimmed before the pick, not during it. The preset they loaded is brighter, and so is our copy from the pick before.
foreach (array('their preset' => $full, 'a look never saved' => function ($r) {}) as $what => $owner) {
    $r = $start(5, $owner);
    $r->run(60);
    $r->app(array('bri' => 40));
    $r->run(620);
    $r->line['b'] = $blue;
    $r->run(6);
    ok($r->shows(0, $blue), "$what, dimmed earlier: the pick works");
    $r->dead(46);
    ok($r->sim->st['bri'] === 40 && $r->sim->st['seg'][0]['fx'] === 9, "$what, dimmed earlier: ends dim");
}

// The preset the color ends in is gone, so WLED has nothing to go back to.
foreach (array('timer' => false, 'taken back' => true) as $what => $stop) {
    $r = $start(5, function ($r) {});
    $before = $r->sim->presets[$r->cfg['look']];
    unset($r->sim->presets[$r->cfg['look']]);
    $r->stop = $stop;
    $back($r, $before, 60, "their look's preset is deleted, $what");
}

// A change between two colors shuts visitors out too. The lights coming on, or a playlist moving along, is no change.
$r = $start();
$r->run(60);
$r->app(array('seg' => array(array('id' => 0, 'fx' => 2))));
$r->line['b'] = $blue;
$r->run(590);
ok(!$r->shows(0, $blue) && end($r->asked) === 'owner', 'a change with no color on: visitors wait');
$r->run(30);
ok($r->shows(0, $blue), 'for ten minutes');
$r = new Rig(function ($r) use ($full) { $full($r); $r->sim->st['on'] = false; });
$r->run(10);
$r->app(array('on' => true));
$r->run(5);
ok(end($r->asked) === 'ready', 'the lights come on: visitors can pick');
$r = new Rig(function ($r) use ($full) {
    $full($r);
    $r->sim->presets[4] = array('n' => 'Two', 'on' => true, 'bri' => 90, 'seg' => array_map(function ($s) { return array('fx' => 3) + $s; }, $r->sim->st['seg']));
    $r->sim->presets[6] = array('n' => 'Both', 'playlist' => array('ps' => array(5, 4), 'dur' => array(100, 100), 'repeat' => 0));
    $r->app(array('ps' => 6));
});
$r->run(60);
ok(array_values(array_unique($r->asked)) === array('ready'), 'their playlist moves along: visitors can pick');

// The right controller and the right lights, or none.
$r = $start();
$r->run(60);
$other = new WledSim(function () use ($r) { return $r->t; });
$other->mac = 'ffffffffffff';
$r->sim = $other;
$r->line['b'] = $blue;
$r->on = array('b', $blue, $r->t);
$r->run(60);
ok(end($r->asked) === 'setup' && !$other->changes && !$other->writes, 'another WLED answers at the address: hands off');
$r = $start();
$r->sim = new WledSim(function () use ($r) { return $r->t; });
$r->sim->mac = 'ffffffffffff';
$r->run(60);
ok(!$r->sim->changes && !$r->sim->writes, 'even in the middle of a color');
$r = new Rig($full);
$r->sim->presets[6] = array('n' => 'All one', 'on' => true, 'bri' => 128, 'seg' => array(array('stop' => 200) + $r->sim->st['seg'][0], $r->sim->st['seg'][1]));
$r->app(array('ps' => 6));
$r->sim->changes = array();
$r->on = array('b', $blue, $r->t);
$r->run(10);
ok(end($r->asked) === 'setup' && !$r->sim->changes, 'a preset moved the sections: hands off');
$r->app(array('ps' => 5));
$r->run(700);
ok(end($r->asked) === 'ready', 'and back when the sections are');

// Wi-Fi loses one message, any one of the first forty, on its way there or on its way back. The color always gets there,
// it always ends, and nobody is told the owner changed something.
foreach (array('request', 'answer') as $way) {
    for ($k = 1; $k <= 40; $k++) {
        $r = new Rig($full);
        $before = $r->sim->look();
        $r->lose = function ($m, $n) use ($k, $way) { return $n === $k ? $way : null; };
        $r->line['a'] = $red;
        $r->run(10);
        $r->line['b'] = $blue;
        $r->run(25);
        ok($r->shows(0, $blue), "lost $way $k: the second color shows");
        ok((bool) array_filter($r->sim->changes, function ($c) use ($red) { return $c[1] === 0 && strpos(json_encode($c[2]), '[255,0,0]') !== false; }), "lost $way $k: so did the first");
        ok(!array_diff($r->asked, array('ready')), "lost $way $k: no false alarm");
        $r->run(60);
        ok($r->sim->look() === $before && $r->gap() >= 1, "lost $way $k: their look is back");
    }
}

// WLED refuses two or three requests in a row and is fine again: the page counts down a color, so the house must show it.
for ($k = 1; $k <= 20; $k++) {
    foreach (array(2, 3) as $many) {
        $r = new Rig($full);
        $r->lose = function ($m, $n) use ($k, $many) { return $n >= $k && $n < $k + $many ? 'refused' : null; };
        $r->line['a'] = $red;
        $r->run(20);
        ok(!$r->on || $r->shows(0, $r->on[1]), "refused $many from $k: the house shows the color the page counts down");
        ok((bool) $r->on, "refused $many from $k: the pick still gets its turn");
    }
}

// Not ours to change: nothing is sent at all.
foreach (array(
    'show' => function ($r) { $r->sim->live = true; },
    'dark' => function ($r) { $r->sim->st['on'] = false; },
    'sync' => function ($r) { $r->sim->st['udpn']['send'] = true; },
    'busy' => function ($r) { $r->sim->st['seg'][1]['frz'] = true; },
    'setup' => function ($r) { array_splice($r->sim->st['seg'], 1, 1); },
    'unreachable' => function ($r) { $r->sim->down = true; },
) as $state => $set) {
    $r = new Rig($full);
    $set($r);
    $posts = $r->posts;
    $r->line['a'] = $red;
    $r->on = array('a', $red, $r->t);
    $r->run(10);
    ok(end($r->asked) === $state && $r->posts === $posts && !$r->sim->changes, "$state: hands off, got " . end($r->asked));
}
ok(!lh_lights_full(array(1 => array('playlist' => array('ps' => array(1)))), 1, array(0)), 'a playlist that names itself ends the check');

/** Light Hunt during a battle, the way lights_battle() runs one: 3 seconds of one color, then a minute of pushing, 7 ahead wins early, and a player silent for 10 seconds ends it. */
class BattleRig extends Rig
{
    public $starts = 0;
    public $id = 0;
    public $phase = null;
    public $lead = 0;
    public $ends = null;     // when it ended, or null
    public $heard = 0;       // the last good answer the player got
    public $shares = array(); // time => share, as the server said it
    public $taps = array();

    public function begin()
    {
        $this->id++;
        $this->phase = 'intro';
        $this->starts = $this->t;
        $this->heard = $this->t;
        $this->lead = 0;
        $this->ends = null;
        $this->taps = array_map(function () { return $this->t + 3 + mt_rand(0, 100) / 10; }, range(1, 10));
    }

    /** Ten phones, five on each side, a tap every 10 seconds or a little later. */
    public function people()
    {
        if ($this->phase === 'intro' && $this->t >= $this->starts + 3) $this->phase = 'run';
        if ($this->phase !== 'run') return;
        foreach ($this->taps as $i => $at) {
            if ($this->t < $at) continue;
            $this->taps[$i] = $this->t + 10 + mt_rand(0, 60) / 10;
            $this->lead += $i < 5 ? 1 : -1;
        }
        if (abs($this->lead) >= 7 || $this->t >= $this->starts + 63) $this->finish();
    }

    public function finish() { $this->phase = 'over'; $this->ends = $this->t; }
    public function share() { return max(0, min(100, 50 + 8 * $this->lead)); }

    protected function server($report)
    {
        $this->t += 0.1;
        $this->people();
        if (!$this->online) return null;
        ok(($report['battleSection'] ?? '') === 'Roofline', 'the player names its roof');
        $quiet = $this->t - $this->heard;
        $this->heard = $this->t;
        if ($this->phase !== null && $this->phase !== 'over' && ($quiet > 10 || $report['state'] !== 'ready')) { $this->phase = null; $this->ends = $this->t; }
        if ($this->phase === 'over' && $this->t > $this->ends + 5) $this->phase = null;
        if ($report['state'] !== 'ready') return array('on' => true, 'every' => 5, 'stop' => true);
        if ($this->phase === null) return array('on' => true, 'every' => 2);
        $share = $this->phase === 'over' ? ($this->lead > 0 ? 100 : ($this->lead < 0 ? 0 : 50)) : $this->share();
        $this->shares[] = array($this->t, $this->phase === 'intro' ? 0 : $share);
        return array('on' => true, 'every' => 1, 'battle' => array('id' => 'b' . $this->id, 'phase' => $this->phase, 'share' => $share, 'a' => array(255, 0, 0), 'b' => array(150, 125, 95)));
    }
}

// 20 battles. In each one something breaks at a random moment. The roof only ever shows a share the server said, and the owner's
// look is back within 10 seconds of the end or of the last answer that got through.
mt_srand(20261224);
$breaks = array('nothing', 'internet cut for good', 'internet cut for 5 seconds', 'internet cut for 20 seconds', 'process killed', 'process restarted', 'WLED off the network', 'the owner changes it in WLED', 'the show starts', 'a visitor color was still on');
$worst = 0;
$gapBattles = INF;
$pushes = 0;
for ($n = 0; $n < 20; $n++) {
    $break = $breaks[$n % 10];
    $r = new BattleRig($n < 10 ? $full : null);
    $r->cfg['battle'] = 0;
    $before = $r->sim->look();
    if ($break === 'a visitor color was still on') {
        $r->sim->changes = array();
        lh_lights_send($r->L, $r->cfg, $r->io, array(array('id' => 0, 'on' => true, 'fx' => 0, 'pal' => 0, 'col' => array($blue, array(0, 0, 0), array(0, 0, 0))), array('id' => 1, 'on' => true, 'fx' => 0, 'pal' => 0, 'col' => array($blue, array(0, 0, 0), array(0, 0, 0)))), 45);
        $r->sim->tick();
        ok($r->shows(1, $blue), "battle $n: a visitor's blue is on");
    }
    $r->begin();
    $at = $r->t + 5 + mt_rand(0, 300) / 10;
    $brokeAt = $theirs = null;
    $songOver = 0;
    $dead = false;
    $seen = array();
    for ($stop = $r->t + 100; $r->t < $stop;) {
        if ($brokeAt === null && $r->t >= $at && $r->phase === 'run') {
            $brokeAt = $r->t;
            if (strpos($break, 'internet cut') === 0) $r->online = false;
            if ($break === 'process killed') $dead = true;
            if ($break === 'process restarted') $r->restart();
            if ($break === 'WLED off the network') $r->sim->down = true;
            if ($break === 'the show starts') $r->sim->live = true;
            if ($break === 'the owner changes it in WLED') { $r->app(array('seg' => array(array('id' => 0, 'fx' => 2, 'col' => array(array(9, 9, 9)))))); $theirs = $r->sim->look(); }
        }
        if ($break === 'internet cut for 5 seconds' && $brokeAt && $r->t >= $brokeAt + 5) $r->online = true;
        if ($break === 'internet cut for 20 seconds' && $brokeAt && $r->t >= $brokeAt + 20) $r->online = true;
        if ($break === 'WLED off the network' && $brokeAt && $r->t >= $brokeAt + 20) $r->sim->down = false;
        if ($r->sim->live && $r->t >= $brokeAt + 20) { $r->sim->live = false; $songOver = $r->t; }
        if ($dead) { $r->t += 0.5; $r->people(); $r->sim->tick(); }
        else $r->run(0.5);
        $roof = json_decode($r->sim->look()[0], true);
        $battling = is_array($roof) && $roof[0] === 98;
        if ($battling) $seen[] = $roof[3];
        if ($break === 'nothing' && $r->phase === 'run' && $r->t > $r->starts + 5) {
            $lately = array_column(array_filter($r->shares, function ($s) use ($r) { return $s[0] > $r->t - 5; }), 1);
            ok($battling && in_array($roof[3], $lately, true), "battle $n: the roof keeps up, never blinks back, at " . round($r->t - $r->starts, 1) . ' s');
        }
        // Since when nobody could renew it: the end, or the last answer the player heard.
        $since = $r->ends !== null ? min($r->ends, $r->t) : ($dead ? $brokeAt : $r->heard);
        if ($r->sim->live) continue; // the street sees the show
        $since = max($since, $songOver); // until then WLED can't put anything back
        if ($battling) $worst = max($worst, $r->t - $since);
        $home = $theirs ?: $before;
        if ($r->t - $since > 10) ok($r->sim->look()[0] === $home[0], "battle $n, $break: back within 10 seconds, still " . $r->sim->look()[0] . ' after ' . round($r->t - $since, 1));
        ok($r->sim->look()[2] === $before[2], "battle $n: the front door never changes");
        if ($battling) ok($r->sim->look()[1] === $before[1], "battle $n: the porch keeps the owner's look");
    }
    $said = array_column($r->shares, 1);
    ok(count($seen) > 0 && !array_diff($seen, $said), "battle $n, $break: the roof showed only what the server said");
    if ($break === 'nothing') ok(end($seen) === ($r->lead > 0 ? 100 : ($r->lead < 0 ? 0 : 50)), "battle $n: the winner takes the roof");
    ok($r->sim->look()[0] === ($theirs ?: $before)[0], "battle $n, $break: over");
    $pushes += count(array_unique($seen));
    $gapBattles = min($gapBattles, $r->gap());
}
// A song starts in the middle of a color or a battle. WLED puts nothing back until it ends, so we send nothing and wait. Then the
// owner's look is back and visitors can go on. What the owner tapped during the song stays.
$list = function ($r) use ($full) {
    $full($r);
    $r->sim->presets[6] = array('n' => 'List', 'playlist' => array('ps' => array(5), 'dur' => array(3000), 'repeat' => 0));
    $r->app(array('ps' => 6));
};
foreach (array('a preset' => $full, 'a playlist' => $list, 'never saved' => null) as $look => $owner) {
    foreach (array('color', 'battle') as $what) {
        foreach (array_merge(range(1, 20), array(30, 200)) as $song) {
            foreach (array(false, true) as $tapped) {
                $r = $what === 'battle' ? new BattleRig($owner) : new Rig($owner);
                if ($what === 'battle') $r->cfg['battle'] = 0;
                $home = $r->sim->st['seg'];
                if ($what === 'battle') $r->begin(); else $r->line['a'] = $red;
                $r->run(10);
                $r->sim->live = true;
                $posts = $r->posts;
                $r->run($song / 2);
                if ($tapped) $r->app(array('seg' => array(array('id' => 0, 'fx' => 2, 'col' => array(array(9, 9, 9))))));
                $r->run($song / 2);
                $name = "$song seconds of song in a $what, their look is $look" . ($tapped ? ', and they tap an effect' : '');
                ok($r->posts === $posts, "$name: we send nothing");
                $r->sim->live = false;
                $r->run(50);
                if ($tapped) ok($r->sim->st['seg'][0]['fx'] === 2 && $r->sim->st['seg'][1] == $home[1], "$name: it stays, and the porch is home");
                else ok($r->sim->st['seg'] == $home && $r->L['state'] === 'ready' && !$r->L['ownerUntil'], "$name: home, and open again");
            }
        }
    }
}

// A preset written by hand names an effect and a color, and not the speed, size or palette we change. The look comes back whole.
foreach (array('color', 'battle') as $what) {
    $short = function ($r) {
        $r->sim->presets[8] = array('n' => 'By hand', 'on' => true, 'bri' => 128, 'seg' => array_map(function ($s) { return array('id' => $s['id'], 'fx' => 9, 'col' => $s['col']); }, $r->sim->st['seg']));
        $r->app(array('ps' => 8));
    };
    $r = $what === 'battle' ? new BattleRig($short) : new Rig($short);
    if ($what === 'battle') $r->cfg['battle'] = 0;
    $home = $r->sim->st['seg'];
    if ($what === 'battle') $r->begin(); else $r->line['a'] = $red;
    $r->run(10);
    ok($r->sim->st['seg'] != $home, "a short preset, then a $what: it is on");
    $r->run(90);
    ok($r->sim->st['seg'] == $home, "a short preset, then a $what: speed, size and palette are back too");
}

// A visitor's color is on every section when a battle starts, and the message that clears it gets lost.
foreach (array('request', 'refused', 'answer') as $how) {
    $r = new BattleRig($full);
    $r->cfg['battle'] = 0;
    $porch = $r->sim->look()[1];
    $all = array();
    foreach (array(0, 1) as $id) $all[] = array('id' => $id, 'on' => true, 'fx' => 0, 'pal' => 0, 'col' => array($blue, array(0, 0, 0), array(0, 0, 0)));
    lh_lights_send($r->L, $r->cfg, $r->io, $all, 45);
    $r->sim->tick();
    ok($r->shows(1, $blue), 'a visitor blue is on the porch');
    $r->begin();
    $once = true;
    $r->lose = function ($m) use (&$once, $how) { if ($m !== 'POST' || !$once) return null; $once = false; return $how; };
    $r->run(9);
    ok($r->sim->look()[1] === $porch && $r->sim->st['seg'][0]['fx'] === 98, "the clearing message is lost ($how): the porch is home and the battle is on");
    ok($r->gap() >= 1, "the clearing message is lost ($how): never two changes in a second");
}

// Any one message to WLED gets lost in the middle of a battle: it goes on, and nobody takes that for the owner's hand.
foreach (array('request', 'refused', 'answer') as $how) {
    for ($k = 1; $k <= 40; $k++) {
        $r = new BattleRig($full);
        $r->cfg['battle'] = 0;
        $r->begin();
        $r->run(6);
        $r->sent = 0;
        $r->lose = function ($m, $n) use ($k, $how) { return $n === $k ? $how : null; };
        $r->run(40);
        ok($r->t >= $r->L['ownerUntil'], "battle, $how $k lost: not taken for the owner's hand");
        ok($r->phase === 'run' || $r->phase === 'over' || $r->ends !== null, "battle, $how $k lost: it goes on");
        ok($r->gap() >= 1, "battle, $how $k lost: never two changes in a second");
    }
}

// The one message that shows the winner gets lost: it goes out again, and the look is still back in time.
foreach (array('request', 'refused', 'answer') as $how) {
    foreach (array(1, 2) as $times) {
        $r = new BattleRig($full);
        $r->cfg['battle'] = 0;
        $home = $r->sim->look()[0];
        $r->begin();
        $r->taps = array();
        $r->run(20);
        $r->lead = 3;
        $left = $times;
        $r->lose = function ($m) use (&$left, $how, $r) { return $m === 'POST' && $r->phase === 'over' && $left-- > 0 ? $how : null; };
        $r->finish();
        $r->run(14);
        $shown = null;
        $away = 0;
        foreach ($r->sim->changes as $c) {
            if ($c[1] !== 0 || $c[0] < $r->ends) continue;
            if ((json_decode($c[2], true)[3] ?? null) === 100) $shown = true;
            $away = $c[0] - $r->ends; // the last one is the way home
        }
        if ($times === 1 || $how !== 'request') ok($shown !== null, "winner lost ($how, $times): the roof shows who won");
        ok($r->sim->look()[0] === $home && $away <= 10, "winner lost ($how, $times): home after " . round($away, 1) . ' s');
        ok($r->gap() >= 1, "winner lost ($how, $times): never two changes in a second");
    }
}
ok($worst <= 10 && $gapBattles >= 1, "20 battles: longest wait $worst s, shortest gap $gapBattles s");
ok($pushes > 60, "the roof really moved: $pushes different shares");

// The Lights tab: find, save, off, on this player's own files.
$dir = sys_get_temp_dir() . '/lh-lights-' . getmypid();
mkdir($dir . '/plugindata/lighthunt-fpp-plugin', 0775, true);
mkdir($dir . '/logs');
putenv('FPP_MEDIA_DIR=' . $dir);
putenv('LIGHTHUNT_RUN_DIR=' . $dir);
putenv('LIGHTHUNT_SHM_DIR=' . $dir);
eval('namespace { function json($v) { return $v; } }'); // Falcon Player's own
require __DIR__ . '/../api.php';
$r = new Rig($full);
$r->sim->st['seg'][2]['frz'] = true;
foreach (array(249, 250) as $slot) unset($r->sim->presets[$slot]);
$r->sim->writes = 0;
$tab = function ($in) use ($r) { return lighthuntfpppluginLightsChange($in, $r->io); };
$file = function ($name) { return LightHunt\lh_read_json($name); };
ok(isset($tab(array('do' => 'find', 'address' => '192.168.1.40'))['error']), 'tab: pair first');
LightHunt\lh_write_json('config.json', array('key' => 'lhr_' . str_repeat('a', 43), 'displayId' => 1, 'displayName' => 'x', 'pairedAt' => date('c')));
ok(LightHunt\lh_config() !== null, 'tab: paired');
$asked = array();
$none = function ($path, $body, $key) use (&$asked) { $asked[] = $path; return array('code' => 200, 'json' => array('on' => false, 'every' => 60, 'none' => true)); };
$some = function () { return array('code' => 200, 'json' => array('on' => false, 'every' => 15)); };
$gone = function () { return array('code' => 0, 'json' => null); };
ok(lighthuntfpppluginLightsNow($none)['open'] === false && lighthuntfpppluginLightsNow($gone)['open'] === false && lighthuntfpppluginLightsNow($some)['open'] === true && $asked === array('/api/relay/lights'), 'tab: only for a show Light Hunt opened this for');
ok(isset($tab(array('do' => 'find', 'address' => 'lightshunt.com'))['error']) && isset($tab(array('do' => 'find', 'address' => array('x')))['error']), 'tab: only this network');
$found = $tab(array('do' => 'find', 'address' => 'http://192.168.1.40/'));
ok($found['address'] === '192.168.1.40' && array_column($found['sections'], 'on') === array(false, false, false) && $found['sections'][2]['frozen'], 'tab: finds, ticks nothing');
ok($r->sim->writes === 0 && $file('lights.json') === null, 'tab: finding writes nothing');
foreach (array('frozen' => array(0, 2), 'gone' => array(0, 9), 'none' => array(), 'text' => array('0'), 'not a list' => 'all') as $what => $ids) {
    ok(isset($tab(array('do' => 'save', 'address' => '192.168.1.40', 'sections' => $ids))['error']) && $file('lights.json') === null && $r->sim->writes === 0, "tab: refuses $what");
}
ok($tab(array('do' => 'save', 'address' => '192.168.1.40', 'sections' => array(1))) === array('ok' => true), 'tab: saves');
$c = LightHunt\lh_lights_config();
ok($c['mac'] === $r->sim->mac && $c['sections'] === array(array('id' => 1, 'name' => 'Porch', 'at' => array(120, 170, 0, 0))) && $c['hold'] === 250 && $c['look'] === 249 && $r->sim->writes === 1, 'tab: what the lights process reads');
$copies = glob(LightHunt\lh_file('lights-presets-*.json'));
ok(count($copies) === 1 && json_decode(file_get_contents($copies[0]), true)[5]['n'] === 'Christmas', 'tab: a copy of the owner\'s presets first');
ok($tab(array('do' => 'save', 'address' => '192.168.1.40', 'sections' => array(0, 1))) === array('ok' => true) && $r->sim->writes === 1 && glob(LightHunt\lh_file('lights-presets-*.json')) === $copies, 'tab: changing the sections later writes nothing to WLED');
ok(array_column($tab(array('do' => 'find', 'address' => '192.168.1.40'))['sections'], 'on') === array(true, true, false), 'tab: shows what is ticked');
LightHunt\lh_write_json('lights-live.json', array('state' => 'show', 'holding' => false, 'at' => time()));
$now = lighthuntfpppluginLightsNow($none);
ok($now['open'] && $now['on'] && $now['state'] === 'show' && $now['sections'] === array('Roofline', 'Porch') && count($asked) === 1, 'tab: set up, so Light Hunt is not asked again');
ok($tab(array('do' => 'off')) === array('ok' => true) && LightHunt\lh_lights_config() === null && count($file('lights.json')['sections']) === 2, 'tab: off, and it remembers the sections');
$_SERVER = array('CONTENT_TYPE' => 'text/plain', 'HTTP_X_LIGHTHUNT_MANUAL' => '1') + $_SERVER;
ok(isset(lighthuntfpppluginLightsSet()['error']), 'tab: another website can\'t post here');
lighthuntfpppluginUnpair();
ok($file('lights.json') === null, 'tab: unpairing ends it');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f) : unlink($f);
rmdir($dir);

echo "Visitor lights: $count checks passed. 50 picks, shortest gap " . round($gap50, 2) . " s. 20 battles, shortest gap " . round($gapBattles, 2) . " s, the roof is back " . round($worst, 1) . " s after the end or the last answer at most\n";

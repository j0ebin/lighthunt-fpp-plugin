<?php
/**
 * A pretend WLED 0.15 for tests. Never a real light. It copies what WLED's source does with presets, playlists and `ps`
 * (wled00/json.cpp, playlist.cpp, presets.cpp at v0.15.0), and writes down every change a person on the street would see.
 *
 * In a test: new WledSim(function () { return $clock; }).
 * As a server: php fpp-plugin/tests/fixtures/wled-sim.php 8099, then GET /sim/changes for what the lights did.
 */
class WledSim
{
    public $changes = array(); // array(time, section id, what it shows now)
    public $writes = 0;        // times the preset file was written, which wears out the chip
    public $down = false;
    public $live = false;      // a show is driving the lights
    public $vid = 2412100;
    public $mac = 'a0b1c2d3e4f5';
    public $presets = array(0 => array());
    public $st;
    private $now;
    private $list = null;
    private $later = array(); // WLED does these in its main loop, a moment after it has answered
    private $shown = array();
    private $held = false;     // things may be due since before the show

    public function __construct($now)
    {
        $this->now = $now;
        $seg = function ($id, $name, $start, $stop, $rgb) {
            return array('id' => $id, 'start' => $start, 'stop' => $stop, 'n' => $name, 'on' => true, 'frz' => false, 'bri' => 255,
                'fx' => 9, 'sx' => 128, 'ix' => 128, 'pal' => 3, 'o1' => false, 'col' => array($rgb, array(0, 0, 0), array(0, 0, 0)));
        };
        $this->st = array('on' => true, 'bri' => 128, 'ps' => -1, 'pl' => -1, 'nl' => array('on' => false), 'udpn' => array('send' => false),
            'seg' => array($seg(0, 'Roofline', 0, 120, array(255, 200, 100)), $seg(1, 'Porch', 120, 170, array(0, 90, 255)), $seg(2, 'Front door', 170, 200, array(40, 40, 40))));
        $this->shown = $this->look();
    }

    /** What each section shows, as text. */
    public function look()
    {
        $out = array();
        foreach ($this->st['seg'] as $s) {
            $lit = $this->st['on'] && $this->st['bri'] && $s['on'];
            $out[$s['id']] = $lit ? json_encode(array($s['fx'], $s['pal'], $s['col'], $s['fx'] === 98 ? $s['ix'] : null, $this->st['bri'])) : 'dark';
        }
        return $out;
    }

    /** One request. Null when it can't be reached, like the plugin's own reader. */
    public function json($method, $path, $body)
    {
        $this->tick();
        if ($this->down) return null;
        $body = $body === null ? null : json_decode(json_encode($body), true);
        if ($method === 'POST' && $path === '/json/state') {
            $this->post($body, ($this->now)());
            return array('success' => true);
        }
        $info = array('ver' => '0.15.0', 'vid' => $this->vid, 'brand' => 'WLED', 'name' => 'House', 'live' => $this->live, 'mac' => $this->mac, 'fs' => array('pmt' => 1000 + $this->writes));
        $out = array('/presets.json' => $this->presets, '/json/si' => array('state' => $this->st, 'info' => $info),
            '/json' => array('state' => $this->st, 'info' => $info, 'effects' => array(98 => 'Percent') + array_fill(0, 118, 'Effect')));
        return isset($out[$path]) ? json_decode(json_encode($out[$path]), true) : null;
    }

    /** Everything due by now, each at its own time. */
    public function tick()
    {
        // wled.cpp: while a show streams, the main loop runs no timer and loads or saves no preset. It all waits for the end.
        if ($this->live) {
            $this->held = true;
            return;
        }
        $from = $this->held ? ($this->now)() : 0;
        $this->held = false;
        for (;;) {
            $due = array();
            foreach ($this->later as $k => $l) $due[$k] = $l[0];
            // A playlist stands still while the lights are off or a nightlight runs.
            if ($this->list && $this->st['on'] && $this->st['bri'] && !$this->st['nl']['on']) $due['list'] = $this->list['at'];
            if (!$due || min($due) > ($this->now)()) return;
            $k = array_search(min($due), $due, true);
            if ($k !== 'list') {
                $do = $this->later[$k];
                unset($this->later[$k]);
                $do[1](max($do[0], $from));
            } else {
                $l = $this->list;
                $l['at'] = max($l['at'], $from);
                $next = $l['i'] + 1;
                if ($next < count($l['ps'])) {
                    $this->entry($next, $l['at']);
                } elseif ($l['repeat'] !== 1) {
                    $this->entry(0, $l['at']);
                } else {
                    $this->list = null;
                    $this->st['pl'] = -1;
                    if ($l['end']) $this->preset($l['end'], $l['at'], false);
                }
            }
        }
    }

    private function post($b, $t)
    {
        if (isset($b['psave'])) {
            $id = $b['psave'];
            if (isset($b['o'])) {
                unset($b['psave'], $b['o']);
                $this->presets[$id] = $b;
                $this->writes++;
            } else {
                $this->later[] = array($t + 0.4, function () use ($id, $b) {
                    $this->presets[$id] = array('n' => $b['n'], 'on' => $this->st['on'], 'bri' => $this->st['bri'], 'seg' => $this->st['seg']);
                    $this->writes++;
                });
            }
            return;
        }
        if (isset($b['ps'])) {
            $this->later[] = array($t + 0.02, function ($at) use ($b) { $this->preset($b['ps'], $at, false); });
            return;
        }
        foreach ($b['seg'] ?? array() as $s) if (isset($s['fx'])) { // json.cpp: a request that names an effect stops the playlist
            $this->list = null;
            $this->st['pl'] = -1;
        }
        $this->change($b, $t);
        if (isset($b['playlist'])) $this->playlist($b['playlist'], 0, $t);
    }

    private function change($b, $t)
    {
        $wasOn = $this->st['on'];
        foreach (array('on', 'bri', 'nl', 'udpn') as $k) {
            if (isset($b[$k])) $this->st[$k] = is_array($b[$k]) ? array_intersect_key($b[$k], $this->st[$k]) + $this->st[$k] : $b[$k];
        }
        foreach ($b['seg'] ?? array() as $s) {
            foreach ($this->st['seg'] as $i => $old) if ($old['id'] === ($s['id'] ?? null)) $this->st['seg'][$i] = $s + $old;
        }
        // led.cpp: a new brightness or a nightlight leaves ps as it was. Turning on or off, and any change to a section, clears it.
        if ($wasOn !== $this->st['on'] || !empty($b['seg'])) $this->st['ps'] = -1;
        $this->see($t);
    }

    private function preset($id, $t, $fromList)
    {
        if (!isset($this->presets[$id])) return;
        if (!$fromList) { // since 0.15 a preset someone applies stops the playlist
            $this->list = null;
            $this->st['pl'] = -1;
        }
        $p = $this->presets[$id];
        if (isset($p['playlist'])) {
            $this->playlist($p['playlist'], $id, $t);
            return;
        }
        $this->change($p, $t);
        $this->st['ps'] = $id;
    }

    private function playlist($p, $id, $t)
    {
        $this->list = null;
        $this->st['pl'] = -1;
        if (empty($p['ps'])) return;
        $this->list = array('ps' => $p['ps'], 'dur' => (array) $p['dur'], 'repeat' => $p['repeat'] ?? 0, 'end' => $p['end'] ?? 0, 'i' => 0, 'at' => $t);
        $this->st['pl'] = $id;
        $this->entry(0, $t);
    }

    private function entry($i, $t)
    {
        $l = &$this->list;
        $l['i'] = $i;
        $l['at'] = $t + ($l['dur'][$i] ?? end($l['dur'])) / 10;
        $id = $l['ps'][$i];
        $this->later[] = array($t + 0.02, function ($at) use ($id) { if ($this->list) $this->preset($id, $at, true); });
    }

    private function see($t)
    {
        $look = $this->look();
        foreach ($look as $id => $what) if ($what !== $this->shown[$id] && !$this->live) $this->changes[] = array($t, $id, $what);
        $this->shown = $look;
    }
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;

$sim = new WledSim(function () { return hrtime(true) / 1e9; });
$server = stream_socket_server('tcp://127.0.0.1:' . (int) ($argv[1] ?? 8099), $n, $why) ?: exit("$why\n");
for (;;) {
    $c = @stream_socket_accept($server, 0.05);
    $sim->tick();
    if (!$c) continue;
    stream_set_timeout($c, 2);
    $req = explode(' ', (string) fgets($c));
    $len = 0;
    while (($line = trim((string) fgets($c))) !== '') if (stripos($line, 'content-length:') === 0) $len = (int) substr($line, 15);
    $body = $len ? json_decode(stream_get_contents($c, $len), true) : null;
    $path = $req[1] ?? '';
    if ($path === '/sim/changes') $out = array('changes' => $sim->changes, 'writes' => $sim->writes, 'look' => $sim->look(), 'now' => hrtime(true) / 1e9);
    elseif ($path === '/sim/set') { foreach (array('down', 'live') as $k) if (isset($body[$k])) $sim->$k = $body[$k]; $out = array('ok' => true); }
    else $out = $sim->json($req[0], $path, $body);
    if ($out !== null) {
        $text = json_encode($out);
        fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($text) . "\r\nConnection: close\r\n\r\n" . $text);
    }
    fclose($c);
}

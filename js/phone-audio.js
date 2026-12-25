(function () {
  'use strict';
  // FPP may preload every plugin script in the page head. Initialize once the card exists.
  if (!document.getElementById('lh-pane-audio') || window.lhPhoneAudio) return;
  var api = '/api/plugin/lighthunt-fpp-plugin/';
  var busy = false, timer = null;
  function el(name) { return document.getElementById('lh-pa-' + name); }
  function say(name, text) {
    el(name).textContent = text;
    el(name).classList.toggle('d-none', !text);
  }
  function count(n) { return n + (n === 1 ? ' song' : ' songs'); }
  function size(bytes) { return bytes < 1048576 ? Math.max(1, Math.round(bytes / 1024)) + ' KB' : Math.round(bytes / 1048576) + ' MB'; }
  function list(name, rows) {
    var ul = el(name + '-list');
    ul.textContent = '';
    rows.forEach(function (row) {
      var li = document.createElement('li');
      li.textContent = row.name + '. ' + row.why;
      ul.appendChild(li);
    });
    el(name).classList.toggle('d-none', !rows.length);
  }
  var CLOCK = {
    off: 'Phone audio is off for this show on Light Hunt. Turn it on in Show tools on lightshunt.com.',
    revoked: 'Light Hunt no longer accepts this pairing. Unpair and pair this player again.',
    offline: 'Can\'t reach Light Hunt right now. It keeps trying, and your show plays on.',
    refused: 'Light Hunt did not accept the last song start. It tries again by itself.',
    stale: 'Not telling Light Hunt about song starts right now: the plugin\'s poller is stopped or has not reported for a while. Check the Overview tab.'
  };

  function render(r) {
    clearTimeout(timer);
    var old = r.old || (r.clock && r.clock.old ? 'an older version' : '');
    say('stop', !r.paired ? 'Pair this player on the Overview tab first.'
      : old ? 'Phone audio needs Falcon Player 8 or newer. This player runs ' + old + ', which reports a song\'s position only in whole seconds. Now playing and voting work as before.' : '');
    el('main').classList.toggle('d-none', !r.paired || !!old);
    if (!r.paired || old) { return; }
    var s = r.songs, show = r.show;
    say('show', show ? (show.count ? count(show.count) + ' in ' + show.playlists.join(', ') + ', ' + size(show.bytes) + '.'
      : show.silent ? 'Your playlists name no sound files on this player, only sequences. Phone audio follows the sound this player plays itself. If your sound plays on another player (multisync), phone audio can\'t follow it.'
      : 'No songs found. Add your show\'s playlist to Falcon Player\'s schedule, or start it, then open this tab again.') : '');
    list('skipped', show ? show.skipped : []);
    el('progress').classList.toggle('d-none', !r.sending);
    if (r.sending) {
      el('bar').max = s && s.total ? s.total : 1;
      el('bar').value = s ? s.done : 0;
      say('state', s ? s.done + ' of ' + count(s.total) + ' at Light Hunt.' + (s.now ? ' Now: ' + s.now + '.' : '') : 'Starting. This can take a few seconds.');
    } else if (s) {
      say('state', s.error || s.total === undefined ? 'Stopped. ' + (s.error || 'Press the button again.') : s.done === s.total ? 'Light Hunt has all ' + count(s.total) + '.' : 'Light Hunt has ' + s.done + ' of ' + count(s.total) + '.');
    } else {
      say('state', '');
    }
    if (s && s.offline && !r.sending && !r.stopped) {
      say('state', 'Light Hunt could not be reached for some songs (' + s.done + ' of ' + count(s.total) + ' are there). This player tries again by itself, first after 5 minutes. Or press the button.');
    } else if (s && s.unread && s.unread.length && !r.stopped) {
      say('state', 'Falcon Player could not read ' + s.unread.join(', ') + ' just now, so its songs are not checked yet. This player tries again by itself.');
    } else if (r.cantSave && !r.stopped) {
      say('state', 'Songs are not being sent. ' + r.cantSave + ' This player tries again later, less and less often.');
    } else if (r.stopped) {
      say('state', 'Stopped on this player. Nothing is sent, whatever Show tools says.');
    } else if (!r.site) {
      say('state', 'Phone audio is off in Show tools. Turn it on there, on lightshunt.com, and this player sends the songs by itself. It asks Light Hunt every minute. Press the button to ask now.');
    }
    list('failed', !r.sending && s && s.failed ? s.failed : []);
    var c = r.clock;
    say('clock', !r.enabled ? '' : !c ? 'Song starts: waiting for the first answer from Light Hunt.'
      : c.result === 'on' ? (c.name ? 'Telling Light Hunt when each song starts. Now: ' + c.name + ', to about ' + c.errorMs + ' ms (an estimate).' : 'Telling Light Hunt when each song starts. Nothing is playing now.')
      : CLOCK[c.result] || '');
    el('send').textContent = r.stopped ? 'Start sending again' : r.site ? 'Check the songs again' : 'Ask Light Hunt now';
    el('send').disabled = busy || r.sending || !show || !show.count;
    el('off').classList.toggle('d-none', !!r.stopped);
    // Only while songs are on their way. Otherwise the page asks once, because each ask reads the playlists.
    if (r.sending && !document.getElementById('lh-pane-audio').classList.contains('d-none')) { timer = setTimeout(load, 3000); }
  }
  function request(path, body) {
    var opts = { cache: 'no-store' };
    if (body) {
      opts.method = 'POST';
      opts.headers = { 'Content-Type': 'application/json', 'X-LightHunt-Manual': '1' };
      opts.body = JSON.stringify(body);
    }
    return fetch(api + path, opts).then(function (r) { return r.json(); });
  }

  function load() {
    if (busy) { return; }
    clearTimeout(timer);
    return request('audio').then(render).catch(function () {
      say('message', 'Falcon Player did not answer. Open this tab again.');
    });
  }

  function press(action, doing, done) {
    if (busy) { return; }
    busy = true;
    el('send').disabled = true;
    say('message', doing);
    request('audioset', { action: action }).then(function (r) {
      say('message', r.ok ? (r.warning || done) : r.error);
    }).catch(function () {
      say('message', 'Falcon Player did not answer. Try again.');
    }).then(function () {
      busy = false;
      return load();
    });
  }
  el('send').addEventListener('click', function () { press('send', 'Starting...', 'Started. You can leave this page.'); });
  el('off').addEventListener('click', function () { press('off', 'Stopping...', 'Stopped. This player sends no songs and no song starts.'); });

  window.lhPhoneAudio = { load: load };
})();

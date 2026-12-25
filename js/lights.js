(function () {
  'use strict';
  // FPP may preload every plugin script in the page head. Initialize once the pane exists.
  if (!document.getElementById('lh-pane-lights') || window.lhLights) return;
  var api = '/api/plugin/lighthunt-fpp-plugin/';
  // Keys: PLAYER_STATES in src/lib/lights/colors.ts.
  var STATES = {
    ready: 'Ready. Visitors can pick a color once you let them in, in Show tools.',
    show: 'Your show is playing on this controller, so visitors wait until it stops.',
    dark: 'Your lights are off. A pick never turns on a dark house.',
    owner: 'The lights changed in WLED, by you or by one of its timers, so visitors wait 10 minutes and the change stays.',
    unreachable: 'WLED does not answer. Check its power, its Wi-Fi and the address below.',
    busy: 'WLED is busy: a nightlight is running, a section is frozen, or an app is driving it. Visitors can pick when that ends. If none of those is true, a preset in your WLED playlist leaves out these sections: save that preset again with all of them.',
    sync: 'This controller sends its colors on to other WLED controllers, so a pick would reach lights you did not choose. Turn off sending in WLED\'s sync settings.',
    setup: 'The sections in WLED changed, or another controller has this address now. Press Find sections and pick them again.'
  };
  var on = false, busy = false, found = '';
  function el(name) { return document.getElementById('lh-wl-' + name); }
  function show(name, yes) { el(name).classList.toggle('d-none', !yes); }
  function say(text) { el('message').textContent = text; show('message', !!text); }

  function request(path, body) {
    var opts = { cache: 'no-store' };
    if (body) {
      opts.method = 'POST';
      opts.headers = { 'Content-Type': 'application/json', 'X-LightHunt-Manual': '1' };
      opts.body = JSON.stringify(body);
    }
    return fetch(api + path, opts).then(function (r) { return r.json(); });
  }

  function render(r) {
    on = r.on;
    // The tab shows only for a show Light Hunt opened this for.
    document.getElementById('lh-tab-lights').classList.toggle('d-none', !r.open);
    show('setup', r.open);
    show('off-row', r.on);
    if (r.on && !el('address').value) { el('address').value = r.address; }
    el('state').textContent = !r.paired ? 'Pair this player on the Overview tab first.'
      : !r.open ? 'Visitor lights are not open for your show yet.'
      : !r.on ? 'Off.'
      : (STATES[r.state] || 'Starting. This takes a few seconds.') + ' Visitors may change: ' + r.sections.join(', ') + '.';
  }
  function load() {
    return request('lights').then(render).catch(function () { el('state').textContent = 'Could not read your lights. Open this tab again.'; });
  }

  // One change at a time. The buttons say what is going on, because WLED can take a few seconds to answer.
  function change(body, doing, done) {
    if (busy) { return; }
    busy = true;
    say(doing);
    ['go', 'save', 'off'].forEach(function (b) { el(b).disabled = true; });
    request('lightsset', body).then(function (r) {
      if (r.ok) { done(r); } else { say(r.error || 'That did not work. Try again.'); }
    }).catch(function () {
      say('Falcon Player did not answer. Try again.');
    }).then(function () {
      busy = false;
      ['go', 'save', 'off'].forEach(function (b) { el(b).disabled = false; });
      return load();
    });
  }

  el('find').addEventListener('submit', function (e) {
    e.preventDefault();
    show('pick', false);
    change({ do: 'find', address: el('address').value }, 'Asking WLED...', function (r) {
      found = r.address;
      el('found').textContent = 'What may visitors change on ' + r.name + '?';
      el('list').textContent = '';
      r.sections.forEach(function (s) {
        var row = document.createElement('div');
        row.className = 'form-check py-1';
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.className = 'form-check-input';
        box.id = 'lh-wl-s' + s.id;
        box.value = s.id;
        box.checked = s.on;
        box.disabled = s.frozen;
        var label = document.createElement('label');
        label.className = 'form-check-label';
        label.htmlFor = box.id;
        // WLED counts its segments from 0, and an unnamed one is already called by its number.
        label.textContent = s.name + (s.name === 'Segment ' + s.id ? ', ' : ' (segment ' + s.id + '), ') + s.leds + ' LEDs' + (s.frozen ? '. Frozen in WLED, so it can\'t change' : '');
        row.appendChild(box);
        row.appendChild(label);
        el('list').appendChild(row);
      });
      show('pick', r.sections.length > 0);
      say(r.sections.length ? '' : 'This controller has no sections yet. Set up its lights in WLED first.');
    });
  });
  el('save').addEventListener('click', function () {
    var picked = [].map.call(el('list').querySelectorAll('input:checked'), function (b) { return Number(b.value); });
    if (!picked.length) { say('Tick at least one section first.'); return; }
    change({ do: 'save', address: found, sections: picked }, 'Saving...', function () {
      show('pick', false);
      say('Saved. Now try a color in Show tools.');
    });
  });
  el('off').addEventListener('click', function () {
    change({ do: 'off' }, 'Turning off...', function () { say('Off. If a visitor\'s color was on, your own look comes back now.'); });
  });

  setInterval(function () {
    if (on && !busy && !document.getElementById('lh-pane-lights').classList.contains('d-none')) { load(); }
  }, 5000);
  window.lhLights = { load: load };
  load();
})();

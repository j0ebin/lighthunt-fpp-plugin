(function () {
  'use strict';
  // FPP may preload every plugin script in the page head. Initialize once the card exists.
  if (!document.getElementById('lh-sl') || window.lhShoutLights) return;
  var api = '/api/plugin/lighthunt-fpp-plugin/';
  // Names that sound like a machine. Suggest lights leaves these for the owner to tick.
  var MACHINE = /fog|smok|haz[ey]|flame|fire|torch|burn|motor|servo|relay|pump|valve|blower|bubble|laser|cannon|spark|snow.?(machine|maker)/i;
  var lights = [], others = [], seen = '', busy = false, dirty = false, again = false;
  var faces = [], problems = [], own = [], facesSeen = '', offsetMs = 0, faceDirty = false, playing = false, tested = false, searching = false, timer = null, testEnds = 0;
  var KINDS = ['tree', 'bulb', 'pumpkin', 'santa', 'snowman', 'reindeer', 'elf', 'ghost', 'skull', 'witch', 'gingerbread', 'face'];
  var PHRASES = [['merry', 'Merry Christmas'], ['holidays', 'Happy holidays'], ['halloween', 'Happy Halloween'], ['birthday', 'Happy birthday'], ['hello', 'Hello']];
  var READY = 'Use the ready-made sequences. In Show tools on lightshunt.com, open Shout-outs, then Make a singing prop say them.';
  var WHY = {
    picture: 'its face is made of pictures.',
    'single-node': 'one channel lights a whole part of its face.',
    'several-strings': 'it is wired as more than one string.',
    'too-small': 'it has fewer than 25 color pixels.',
    unreadable: 'its face could not be read.'
  };
  var card = document.getElementById('lh-sl');
  function el(name) { return document.getElementById('lh-sl-' + name); }
  function say(name, text) {
    el(name).textContent = text;
    el(name).classList.toggle('d-none', !text);
  }
  function ticked() { return lights.filter(function (l) { return l.on; }); }
  function count(n) { return n + (n === 1 ? ' light' : ' lights'); }

  // Two props can use the same channels. The player lights those only when both are ticked, so say so.
  function pairs(props) {
    var found = [];
    ticked().forEach(function (a) {
      props.forEach(function (b) {
        if (!b.on && a.from <= b.to && b.from <= a.to) { found.push(a.name + ' shares channels with ' + b.name + '.'); }
      });
    });
    return found.slice(0, 3).join(' ') + (found.length > 3 ? ' And ' + (found.length - 3) + ' more like that.' : '');
  }
  function shared() {
    var off = pairs(lights), never = pairs(others);
    say('shared', ((off && off + ' Tick both, or the lights they share stay dark. ')
      + (never && never + ' That one can\'t glow, so the lights they share stay dark.')).trim());
  }

  function changed() {
    dirty = true;
    say('message', (ticked().length ? count(ticked().length) + ' ticked' : 'Nothing ticked') + '. Not saved yet.');
    shared();
  }

  // Names come from the owner's files, so they only ever go in as text.
  function add(parent, tag, text, cls) {
    var node = document.createElement(tag);
    if (text) { node.textContent = text; }
    if (cls) { node.className = cls; }
    parent.appendChild(node);
    return node;
  }
  function hide(name, on) { el(name).classList.toggle('d-none', on); }
  function talking() { return faces.filter(function (f) { return f.on && !f.gone; }); }
  function talks(n) { return n ? n + (n === 1 ? ' prop talks.' : ' props talk.') : 'No prop talks.'; }

  function paintFaces() {
    el('faces').textContent = '';
    faces.forEach(function (face, i) {
      var row = add(el('faces'), 'div', '', 'mb-2');
      row.style.cssText = 'display:flex;flex-wrap:wrap;gap:.25rem 1rem;align-items:center';
      var check = add(row, 'div', '', 'form-check');
      check.style.flex = '0 1 18rem';
      var box = add(check, 'input', '', 'form-check-input');
      box.type = 'checkbox';
      box.id = 'lh-sl-face-' + i;
      box.checked = !!face.on;
      // Unticking a gone prop is how the owner removes it.
      box.addEventListener('change', function () { face.on = box.checked; face.dropped = face.gone && !box.checked; faceChanged(); });
      var label = add(check, 'label', face.name, 'form-check-label');
      label.htmlFor = box.id;
      add(label, 'span', face.gone ? 'Not on the player now' : face.pixels.toLocaleString() + ' pixels', 'small text-body-secondary').style.display = 'block';
      var kind = add(row, 'select', '', 'form-select');
      kind.style.cssText = 'width:auto;margin-inline-start:1.5rem';
      kind.disabled = !!face.gone;
      kind.setAttribute('aria-label', 'What ' + face.name + ' is');
      KINDS.forEach(function (k) { add(kind, 'option', k.charAt(0).toUpperCase() + k.slice(1)).value = k; });
      kind.value = KINDS.indexOf(face.kind) < 0 ? 'face' : face.kind;
      kind.addEventListener('change', function () { face.kind = kind.value; faceChanged(); });
    });
    var gone = faces.filter(function (f) { return f.gone; }).map(function (f) { return f.name; });
    say('face-gone', gone.length ? 'No longer on the player\'s list, so it cannot talk: ' + gone.join(', ')
      + '. Upload the props from xLights once more with FPP Connect, then press Find my singing props. To remove one, untick it and save.' : '');
    hide('face-pick', !faces.length);
    el('problems').textContent = '';
    problems.forEach(function (text) { add(el('problems'), 'li', text); });
    hide('problems', !problems.length);
    paintRest();
  }

  // Everything under the list: own sequences, the test and the timing.
  function paintRest() {
    el('own-list').textContent = '';
    if (own.length) {
      PHRASES.forEach(function (p) {
        var there = own.some(function (o) { return o.phrase === p[0]; });
        add(el('own-list'), 'li', p[1] + ': ' + (there ? 'on this player' : 'missing (LightHunt-Talk-' + p[0] + ')'));
      });
    }
    var n = talking().length;
    hide('own', !own.length);
    hide('own-wins', !(own.length && n));
    var why = faceDirty ? 'Save your changes first.' : !n ? 'Tick a prop and save it first.'
      : playing ? 'Something is playing. Stop it or wait for it to end, then test.' : '';
    el('test-why').textContent = why;
    el('test').setAttribute('aria-disabled', why ? 'true' : 'false');
    el('test').classList.toggle('disabled', !!why);
    hide('test-wrap', !faces.length);
    hide('offset-wrap', !(tested || offsetMs) || !n);
    el('offset').textContent = offsetMs ? 'Mouth ' + Math.abs(offsetMs) + ' ms ' + (offsetMs > 0 ? 'later' : 'earlier') : 'Mouth not moved (0 ms)';
    el('earlier').setAttribute('aria-disabled', offsetMs <= -500 ? 'true' : 'false');
    el('later').setAttribute('aria-disabled', offsetMs >= 500 ? 'true' : 'false');
  }

  function faceChanged() {
    faceDirty = true;
    say('face-message', 'Not saved yet.');
    paintRest();
  }

  // Ticks that are not saved yet stay, and so does the save they started from.
  function renderTalk(r) {
    if (!faceDirty) {
      faces = (r.faces || []).map(function (f) { return Object.assign({ saved: true }, f); });
      offsetMs = r.offsetMs || 0;
      facesSeen = r.facesSeen;
    }
    own = r.own || [];
    playing = !!r.playing;
    hide('follows', !r.follows);
    paintFaces();
    if (playing) { watch(5000); }
  }

  // Looks again until nothing plays. Only that: a full load would undo ticks.
  function watch(ms) {
    clearTimeout(timer);
    timer = setTimeout(function () {
      if (!card.isConnected || card.classList.contains('d-none')) { return; }
      request('shoutoutlights').then(function (r) {
        playing = !!r.playing;
        paintRest();
        if (playing) { watch(5000); return; }
        if (!testEnds) { return; }
        // Idle before the clip's length is up: a look that came early.
        if (Date.now() < testEnds) { watch(testEnds - Date.now()); return; }
        testEnds = 0;
        say('test-message', 'Test finished. If the mouth didn\'t move, check the prop is ticked and saved.');
      }).catch(function () { watch(10000); });
    }, ms);
  }

  // The player's list has the last word: a face is offered only for a prop it lists, at the same size.
  function found(result, file) {
    var notes = [], blocked = {}, usable = {};
    result.faces.forEach(function (f) {
      if (usable[f.model]) { return; } // a prop with several faces: the first one
      var light = lights.filter(function (l) {
        return l.name === f.overlayName && l.pixels === f.pixels && l.key.split('/')[1] === String(f.node);
      })[0];
      if (!light) { blocked[f.model] = true; return; }
      usable[f.model] = true;
      var old = faces.filter(function (s) { return s.key === light.key; })[0]
        || faces.filter(function (s) { return s.gone && s.name === f.model; })[0]; // moved or resized in xLights: the same prop
      var row = { key: light.key, name: f.model, face: f.face, kind: old ? old.kind : f.kind, on: !!(old && old.on),
        pixels: f.pixels, node: f.node, order: f.order, parts: f.parts, colors: f.colors, saved: !!(old && old.saved) };
      if (old) { faces[faces.indexOf(old)] = row; } else { faces.push(row); }
      faceDirty = true;
    });
    Object.keys(blocked).forEach(function (model) {
      if (usable[model]) { return; }
      notes.push(model + ': the player does not list it yet. Upload the props from xLights once more with FPP Connect, then search again. If it is still missing: ' + READY);
    });
    result.problems.forEach(function (p) {
      if (usable[p.model] || blocked[p.model]) { return; }
      blocked[p.model] = true;
      notes.push(p.model + ': ' + (WHY[p.why] || WHY.unreadable) + ' ' + READY);
    });
    problems = notes;
    var n = Object.keys(usable).length;
    say('talk-message', n ? 'Found ' + n + (n === 1 ? ' singing prop' : ' singing props') + ' in ' + file + '. Tick, then save.'
      : notes.length ? 'No singing prop in ' + file + ' can be used yet.'
      : 'No singing props in ' + file + '. A singing prop has a Face set up in xLights. ' + READY);
    // Stays: a copy of the layout inside an old song can miss a newer prop.
    hide('file-wrap', false);
    hide('missing', !n);
    say('face-message', faceDirty ? 'Not saved yet.' : '');
    paintFaces();
  }

  // Run the first time it is needed. Falcon Player may have loaded it already.
  function read(xml, file) {
    try {
      if (!window.lhFaces) { add(document.body, 'script', el('faces-src').textContent); }
      found(window.lhFaces.read(xml), file);
    } catch (e) {
      say('talk-message', 'Could not read the faces in ' + file + '. ' + READY);
      hide('file-wrap', false);
      hide('missing', true);
    }
  }

  el('find').addEventListener('click', function () {
    if (searching || busy) { return; }
    searching = true;
    say('talk-message', 'Looking in your layout...');
    request('shoutoutlayout').then(function (r) {
      if (r.ok) {
        read(r.xml, r.file + (r.at ? ' (from ' + new Date(r.at * 1000).toLocaleDateString() + ')' : ''));
        return;
      }
      hide('file-wrap', false);
      hide('missing', true);
      say('talk-message', r.reason === 'unreadable' ? 'The copy of your layout on this player could not be read. Choose your layout file instead.'
        : r.reason === 'none' ? 'This player has no copy of your layout (it takes xLights 2025.12 and Falcon Player 9.3 or newer). Choose your layout file instead.'
        : 'Could not look. ' + (r.error || 'Try again.'));
    }).catch(function () {
      say('talk-message', 'Could not look. Falcon Player did not answer. Try again.');
    }).then(function () { searching = false; });
  });

  el('choose').addEventListener('click', function () { el('file').click(); });
  el('file').addEventListener('change', function () {
    var file = el('file').files[0];
    if (!file) { return; }
    var reader = new FileReader();
    reader.onload = function () { read(reader.result, file.name); el('file').value = ''; };
    reader.onerror = function () { say('talk-message', 'Could not open that file. Try again.'); };
    reader.readAsText(file);
  });

  function saveFaces(offset) {
    if (busy) { return; }
    lock(true);
    say('face-message', 'Saving...');
    // Saved faces go back every time, gone ones too: a list that is mid-upload must not delete them. A find nobody ticked stays out.
    var send = faces.filter(function (f) { return f.gone ? !f.dropped : f.on || f.saved; }).map(function (f) {
      return { key: f.key, name: f.name, face: f.face, kind: f.kind, on: !!f.on, pixels: f.pixels, node: f.node, order: f.order, parts: f.parts, colors: f.colors };
    });
    request('shoutoutfacesset', { faces: send, offsetMs: offset, seen: facesSeen }).then(function (r) {
      if (!r.ok) { say('face-message', 'Not saved. ' + r.error); return; }
      faceDirty = false;
      render(r);
      say('face-message', 'Saved. ' + talks(talking().length));
    }).catch(function () {
      say('face-message', 'Not saved. Falcon Player did not answer. Try again.');
    }).then(done);
  }
  el('face-save').addEventListener('click', function () { saveFaces(offsetMs); });
  [['earlier', -50], ['later', 50]].forEach(function (b) {
    el(b[0]).addEventListener('click', function () {
      var to = Math.max(-500, Math.min(500, offsetMs + b[1]));
      if (to !== offsetMs) { saveFaces(to); }
    });
  });

  el('test').addEventListener('click', function () {
    // aria-disabled, not disabled: the button keeps keyboard focus.
    if (busy || el('test').getAttribute('aria-disabled') === 'true') { return; }
    lock(true);
    say('test-message', 'Starting...');
    request('shoutouttest', {}).then(function (r) {
      if (!r.ok) { say('test-message', 'The test did not play. ' + (r.error || 'Try again.')); return; }
      tested = playing = true;
      say('test-message', 'Playing now. Watch the mouth.');
      paintRest();
      var ms = (r.ms || 5000) + 1000;
      testEnds = Date.now() + ms;
      watch(ms);
    }).catch(function () {
      say('test-message', 'The test did not play. Falcon Player did not answer. Try again.');
    }).then(done);
  });

  function render(r) {
    renderTalk(r);
    if (!dirty) { renderLights(r); }
  }

  function renderLights(r) {
    lights = r.lights;
    others = r.others;
    seen = r.seen;
    el('list').textContent = '';
    lights.forEach(function (light, i) {
      var row = document.createElement('div');
      row.className = 'form-check py-1';
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.className = 'form-check-input';
      box.id = 'lh-sl-' + i;
      box.checked = light.on;
      box.addEventListener('change', function () { light.on = box.checked; changed(); });
      var label = document.createElement('label');
      label.className = 'form-check-label';
      label.htmlFor = box.id;
      label.style.overflowWrap = 'anywhere';
      label.textContent = light.name + ' ';
      var size = document.createElement('span');
      size.className = 'small text-body-secondary';
      size.style.display = 'block';
      size.textContent = light.pixels.toLocaleString() + ' pixels';
      label.appendChild(size);
      row.appendChild(box);
      row.appendChild(label);
      el('list').appendChild(row);
    });
    el('pick').classList.toggle('d-none', !lights.length);
    say('none', lights.length ? '' : r.uploaded ? 'None of the props xLights uploaded has 25 or more color pixels, so there is nothing to pick.'
      : 'This player has no prop list yet. To pick lights, upload from xLights with FPP Connect, then open this tab again.');
    say('gone', r.gone.length ? 'No longer on the list, so they stay dark: ' + r.gone.join(', ') + '. If you renamed or resized one in xLights, tick it again.' : '');
    shared();
  }

  // No ticking while the list loads or saves: the answer would wipe it out.
  function lock(on) {
    busy = on;
    el('list').parentNode.disabled = on;
    el('face-set').disabled = on;
  }
  function done() {
    lock(false);
    if (again) { again = false; load(true); }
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

  // Never over ticks that are not saved yet, unless the card was gone: then they were for another pairing.
  function load(fresh) {
    if (busy) { again = again || !!fresh; return; }
    if ((dirty || faceDirty) && !fresh) { if (playing) { watch(0); } return; }
    dirty = faceDirty = false;
    if (fresh) {
      problems = [];
      tested = false;
      testEnds = 0;
      ['talk-message', 'face-message', 'test-message'].forEach(function (name) { say(name, ''); });
      hide('file-wrap', true);
    }
    lock(true);
    request('shoutoutlights').then(function (r) {
      render(r);
      say('message', count(ticked().length) + (ticked().length === 1 ? ' glows.' : ' glow.') + ' Everything else stays dark.');
    }).catch(function () {
      if (!lights.length) { say('none', 'Could not read your lights. Open this tab again.'); }
      if (!faces.length) { say('talk-message', 'Could not read your talking prop. Open this tab again.'); }
    }).then(done);
  }

  el('suggest').addEventListener('click', function () {
    if (busy) { return; }
    var left = [];
    lights.forEach(function (light, i) {
      if (light.on) { return; }
      if (MACHINE.test(light.name)) { left.push(light.name); return; }
      light.on = el(String(i)).checked = true;
    });
    say('suggested', left.length ? 'Left off, because the name sounds like a machine: ' + left.join(', ') + '. Check the rest, then save.' : 'All ticked. Check them, then save.');
    changed();
  });

  el('save').addEventListener('click', function () {
    if (busy) { return; }
    lock(true);
    say('message', 'Saving...');
    request('shoutoutlightsset', { keys: ticked().map(function (l) { return l.key; }), seen: seen }).then(function (r) {
      if (!r.ok) { say('message', 'Not saved. ' + r.error); return; }
      dirty = false;
      render(r);
      say('message', 'Saved. ' + count(ticked().length) + (ticked().length === 1 ? ' glows.' : ' glow.') + ' Everything else stays dark.');
    }).catch(function () {
      say('message', 'Not saved. Falcon Player did not answer. Try again.');
    }).then(done);
  });

  window.lhShoutLights = { load: load };
})();

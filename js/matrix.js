(function () {
  'use strict';
  var root = document.getElementById('lh-pane-matrix');
  // FPP may preload every plugin script in the page head. Initialize once the tab exists.
  if (!root || window.lhTuneTo) return;
  var api = '/api/plugin/lighthunt-fpp-plugin/';
  function el(name) { return document.getElementById('lh-m-' + name); }
  var boxes = Array.prototype.slice.call(root.querySelectorAll('#lh-m-fields input[type=checkbox]'));
  var models = [], ready = false, paired = false, active = false, safe = false, busy = false;
  var serial = 0, delay, loaded = false;
  function request(body) {
    var opts = { cache: 'no-store' };
    if (body) {
      opts.method = 'POST';
      opts.headers = { 'Content-Type': 'application/json', 'X-LightHunt-Manual': '1' };
      opts.body = JSON.stringify(body);
    }
    return fetch(api + (body ? 'matrixsetting' : 'matrix'), opts).then(function (r) {
      if (!r.ok) throw new Error('FPP did not respond.');
      return r.json();
    });
  }
  function model() { return models[el('model').selectedIndex - 1]; }
  function syncEditLink(id) {
    var link = el('edit-display');
    if (!link) return;
    link.href = id ? 'https://lightshunt.com/display/edit/' + encodeURIComponent(id) : 'https://lightshunt.com/my-displays';
  }
  function controls() {
    var m = model();
    var blocked = busy || !paired || !ready || !m || m.error || !safe || active || !el('dedicated').checked;
    el('save').disabled = !!(busy || !loaded);
    el('enable').disabled = el('test').disabled = !!blocked;
    el('release').hidden = !active;
    el('release').disabled = busy;
    el('size').disabled = !!m;
    el('window').hidden = !el('scheduled').checked;
    el('fields').hidden = ['fm','qr'].indexOf(el('layout').value) !== -1;
    el('help').textContent = !paired ? 'Pair the player on Overview to use its QR code and enable output.'
      : !ready ? 'Live output requires FPP 10.2 or later in player mode. Preview is available here.'
      : !models.length ? 'Add a dedicated RGB Channel model in FPP, then refresh the list.'
      : (m && m.error) || (active ? 'Release the sign before changing its settings.' : '');
  }
  function update(s) {
    if (!s) return;
    active = !!s.active;
    if (el('result').dataset.pending && (!active || s.message.indexOf('Waiting') !== 0)) {
      el('result').textContent = '';
      delete el('result').dataset.pending;
    }
    el('state').textContent = s.message;
    document.getElementById('lh-m-summary').textContent = s.message;
    controls();
  }
  function settings(action) {
    var m = model(), size = el('size').value.split(' × ');
    return {
      action: action, model: m ? m.name : '', width: m ? m.width : +size[0], height: m ? m.height : +size[1],
      station: el('station').value.trim(), dedicated: el('dedicated').checked,
      messages: boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; }),
      showtimes: el('scheduled').checked,
      beforeMinutes: el('before').valueAsNumber, afterMinutes: el('after').valueAsNumber,
      darkStart: el('dark-start').value, darkEnd: el('dark-end').value,
      layout: el('layout').value, scene: el('scene').value
    };
  }
  function fitCanvas() {
    var canvas = el('pixels'), box = canvas.parentElement;
    var padding = parseFloat(window.getComputedStyle(box).paddingLeft) || 0;
    var scale = Math.max(1, Math.floor(Math.min((box.clientWidth - padding * 2) / canvas.width, 340 / canvas.height)));
    canvas.style.width = canvas.width * scale + 'px';
  }
  if (window.ResizeObserver) new ResizeObserver(fitCanvas).observe(el('pixels').parentElement);
  function paint(frame) {
    var canvas = el('pixels'), pixels = atob(frame.rgb);
    canvas.width = frame.width;
    canvas.height = frame.height;
    fitCanvas();
    canvas.style.height = 'auto';
    var ctx = canvas.getContext('2d'), image = ctx.createImageData(frame.width, frame.height);
    for (var p = 0, i = 0; p < pixels.length;) {
      image.data[i++] = pixels.charCodeAt(p++);
      image.data[i++] = pixels.charCodeAt(p++);
      image.data[i++] = pixels.charCodeAt(p++);
      image.data[i++] = 255;
    }
    ctx.putImageData(image, 0, 0);
    var caption = [frame.width + ' × ' + frame.height].concat(frame.lines || []);
    if (frame.url) caption.push(frame.url);
    el('caption').textContent = caption.join(' · ');
    canvas.setAttribute('aria-label', 'Preview. ' + caption.join('. '));
  }
  function preview() {
    var id = ++serial;
    clearTimeout(delay);
    safe = false;
    controls();
    var input = settings('preview');
    if (!input.station) input.station = '99.7';
    delay = setTimeout(function () {
      request(input).then(function (r) {
        if (id !== serial) return;
        if (r.error) throw new Error(r.error);
        paint(r);
        safe = !r.warning && !!el('station').value.trim();
        el('fit').textContent = r.warning || (!el('station').value.trim() ? 'Example station. Enter your frequency to test the sign.' : '');
        controls();
      }).catch(function (e) {
        if (id !== serial) return;
        el('pixels').width = 128;
        el('caption').textContent = '';
        el('fit').textContent = e.message;
      });
    }, 140);
  }
  function applySize(w, h) {
    var size = el('size'), label = w + ' × ' + h;
    size.value = label;
    if (size.value !== label) size.add(new Option(label, label, false, true));
  }
  function load(doctor) {
    request().then(function (r) {
      document.getElementById('lh-m-doctor').textContent = r.doctor || r.error;
      if (doctor) return;
      var cfg = r.settings, select = el('model'), prevModel = select.value;
      var name = !loaded && cfg ? (cfg.model || '') : prevModel;
      if (!loaded && !cfg && !r.paired) el('layout').value = 'text';
      if (!loaded && cfg) {
        el('station').value = cfg.station || '';
        el('layout').value = cfg.layout || 'split';
        el('scheduled').checked = !!cfg.showtimes;
        el('before').value = cfg.beforeMinutes === undefined ? 15 : cfg.beforeMinutes;
        el('after').value = cfg.afterMinutes === undefined ? 5 : cfg.afterMinutes;
        el('dark-start').value = cfg.darkStart || '';
        el('dark-end').value = cfg.darkEnd || '';
        boxes.forEach(function (b) { b.checked = (cfg.messages || []).indexOf(b.value) >= 0; });
        el('dedicated').checked = !!cfg.dedicated;
        if (cfg.width && cfg.height) applySize(cfg.width, cfg.height);
      }
      var wasLoaded = loaded;
      loaded = true;
      models = r.models || [];
      paired = r.paired;
      ready = !r.error;
      syncEditLink(r.paired ? r.displayId : null);
      select.options.length = 1;
      models.forEach(function (m) {
        select.add(new Option(m.name + ' (' + m.width + ' × ' + m.height + ')', m.name, false, m.name === name));
      });
      var resetDedicated = wasLoaded ? (prevModel !== select.value) : (!!name && select.value !== name);
      update(r.sign);
      syncModelSize(resetDedicated);
    }).catch(function () {
      if (doctor) document.getElementById('lh-m-doctor').textContent = 'Cannot check the sign.';
      else { ready = false; controls(); el('result').textContent = 'Could not load models. Refresh to try again.'; }
    });
  }
  function syncModelSize(resetDedicated) {
    if (resetDedicated) el('dedicated').checked = false;
    var m = model();
    if (m) applySize(m.width, m.height);
    preview();
  }
  el('refresh').onclick = function () { load(false); };
  el('model').onchange = function () { syncModelSize(true); };
  ['layout','size','scene','scheduled','before','after','dark-start','dark-end'].forEach(function (key) { el(key).onchange = preview; });
  boxes.forEach(function (box) { box.onchange = preview; });
  el('station').oninput = preview;
  el('dedicated').onchange = controls;
  ['save','enable','release','test'].forEach(function (action) {
    el(action).onclick = function () {
      if (busy) return;
      busy = true;
      controls();
      el('result').textContent = '';
      delete el('result').dataset.pending;
      request(settings(action)).then(function (r) {
        if (!r.error && (action === 'enable' || action === 'test')) el('result').dataset.pending = 'yes';
        el('result').textContent = r.error || (action === 'save' ? 'Saved sign settings.'
          : action === 'release' ? 'Sign released.' : 'Request saved. Waiting for the player.');
        load(false);
      }).catch(function () {
        el('result').textContent = action === 'save' ? 'Could not save sign settings. Try again.'
          : 'No confirmation. Check the model in FPP before trying again.';
      }).then(function () { busy = false; controls(); });
    };
  });
  var lastScene = '';
  function status(s) {
    syncEditLink(s && s.paired && s.display ? s.display.id : null);
    // Only a show that has shout-outs sees the choice to put a name on the sign.
    var shout = !!(s && s.shoutouts), option = el('scene').querySelector('[value=shoutout]');
    el('shout').hidden = !shout;
    if (!shout) { el('shout').querySelector('input').checked = false; }
    if (option) { option.hidden = option.disabled = !shout; }
    update(s.sign);
    if (root.classList.contains('d-none') || el('scene').value !== 'live') return;
    var scene = JSON.stringify([s.song, s.upNext, s.voting, s.state, s.result, s.display, s.lastReportAt]);
    if (lastScene !== scene) preview();
    lastScene = scene;
  }
  window.lhTuneTo = { update: status, doctor: function () { load(true); } };
})();

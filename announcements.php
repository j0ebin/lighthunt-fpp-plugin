<div id="lh-pane-announcements" role="tabpanel" aria-labelledby="lh-tab-announcements" class="d-none">
  <div class="card mb-3">
    <div class="card-body">
      <h2 class="h5 card-title">Announcements</h2>
      <p>Set up recordings in Announcement Assistant on this player. Choose which recording each button requests. These settings stay on this player.</p>
      <p><button type="button" id="lh-aa-refresh" class="btn btn-outline-primary">Refresh slots</button></p>
      <p class="alert alert-warning d-none" id="lh-aa-warning" role="status"></p>
      <div id="lh-aa-settings" class="d-none">
        <div class="form-check form-switch mb-3">
          <input type="checkbox" id="lh-aa-on" role="switch" class="form-check-input">
          <label for="lh-aa-on" class="form-check-label">Enable announcements on this player</label>
        </div>
        <div id="lh-aa-choices">
          <p>Anyone with access to this page can request audio once you enable it. Check that each slot has a recording. A test plays on the show output and visitors may hear it.</p>
          <?php foreach (array('welcome' => 'Welcome', 'reminder' => 'Reminder', 'parking' => 'Parking', 'thanks' => 'Thank you', 'closing' => 'Closing') as $lhId => $lhName) { ?>
          <div class="mb-3">
            <label class="form-label fw-semibold" for="lh-aa-slot-<?= $lhId ?>"><?= $lhName ?></label>
            <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center">
              <select id="lh-aa-slot-<?= $lhId ?>" class="form-select" style="flex:1 1 12rem;max-width:26rem;min-width:0"></select>
              <button id="lh-aa-play-<?= $lhId ?>" type="button" class="btn btn-outline-primary" disabled>Play <?= $lhName ?></button>
            </div>
          </div>
          <?php } ?>
          <p class="form-text">Use Play Thank you for cash, charity gifts and tips from other apps. Parking messages always need a button press.</p>
          <hr>
          <div class="form-check form-switch mb-2">
            <input type="checkbox" id="lh-aa-auto" role="switch" class="form-check-input" aria-controls="lh-aa-rules">
            <label class="form-check-label fw-semibold" for="lh-aa-auto">Run automatic announcements</label>
          </div>
          <fieldset class="mb-3 d-none" id="lh-aa-rules" style="min-inline-size:0;min-width:0">
            <legend class="h6">When to request a recording</legend>
            <p>Use the Ignore setting and normal priority in Announcement Assistant. It can skip or delay a request. Keep time-sensitive messages like “Vote now” or “Last song” on manual buttons.</p>
            <?php foreach (array('welcome'=>'Welcome once when a scheduled show starts',
              'reminder'=>'Repeat a general reminder during playback',
              'closing'=>'Request a closing message once after a scheduled show ends',
              'thanks'=>'Thank visitors for confirmed, paid Light Hunt display tips') as $lhRule=>$lhLabel) { ?>
              <div class="form-check mb-2">
                <input type="checkbox" class="form-check-input" id="lh-aa-rule-<?= $lhRule ?>">
                <label class="form-check-label" for="lh-aa-rule-<?= $lhRule ?>"><?= $lhLabel ?></label>
              </div>
            <?php } ?>
            <p class="form-text">With automatic thanks on, Light Hunt sends a short-lived tip ID for this display. The player gets no visitor name or amount. Closely spaced tips can share one thank-you.</p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr));gap:1rem;max-width:50rem">
              <?php foreach (array('interval'=>array('Minutes between reminders',5,180,15),
                'maxReminders'=>array('Reminders per show',1,24,4),
                'maxThanks'=>array('Automatic thanks per show',1,60,6),
                'cooldown'=>array('Seconds between all requests',5,3600,60)) as $lhField=>$lhSpec) { ?>
                <div>
                  <label class="form-label" for="lh-aa-<?= $lhField ?>"><?= $lhSpec[0] ?></label>
                  <input class="form-control" type="number" min="<?= $lhSpec[1] ?>" max="<?= $lhSpec[2] ?>" required value="<?= $lhSpec[3] ?>" id="lh-aa-<?= $lhField ?>">
                </div>
              <?php } ?>
              <div><label class="form-label" for="lh-aa-quietStart">Quiet hours start</label><input class="form-control" id="lh-aa-quietStart" type="time"></div>
              <div><label class="form-label" for="lh-aa-quietEnd">Quiet hours end</label><input class="form-control" id="lh-aa-quietEnd" type="time"></div>
            </div>
            <p class="form-text">Quiet hours use this player’s clock and may span midnight. Clear both times for no quiet hours. Manual buttons still work during quiet hours. Missed reminders never queue here.</p>
          </fieldset>
        </div>
        <button type="button" class="btn btn-primary" id="lh-aa-save" disabled>Save announcements</button>
      </div>
      <details id="lh-aa-history" class="mt-3 d-none">
        <summary>Recording requests on this player</summary>
        <p class="mt-2" id="lh-aa-latest"></p>
        <p>Counts include attempts that Falcon Player could not confirm. Check the show output to verify playback. Each show night starts at noon. Refresh slots to update these counts.</p>
        <table class="table table-sm" style="max-width:32rem">
          <caption>Last seven show nights</caption>
          <thead><tr><th scope="col">Night</th><th scope="col">Manual</th><th scope="col">Automatic</th></tr></thead>
          <tbody id="lh-aa-counts"></tbody>
        </table>
      </details>
      <p class="mt-3 mb-0" id="lh-aa-message" role="status" aria-live="polite"></p>
    </div>
  </div>
</div>
<script>
(function () {
  var ids = ['welcome', 'reminder', 'parking', 'thanks', 'closing'];
  var ruleIds = ['welcome', 'reminder', 'closing', 'thanks'];
  var numbers = ['interval', 'maxReminders', 'maxThanks', 'cooldown'];
  var el = function (id) { return document.getElementById('lh-aa-' + id); };
  var on = el('on'), refresh = el('refresh'), save = el('save'), message = el('message');
  var busy = false, dirty = false, slots = [];

  function sync() {
    refresh.disabled = busy;
    on.disabled = busy;
    el('auto').disabled = busy || !on.checked;
    el('rules').disabled = busy || !on.checked || !el('auto').checked;
    el('rules').classList.toggle('d-none', !on.checked || !el('auto').checked);
    save.disabled = busy || !dirty || (on.checked && !slots.length);
    ids.forEach(function (id) {
      var slot = el('slot-' + id);
      slot.disabled = busy || !slots.length;
      el('play-' + id).disabled = busy || dirty || !on.checked || slot.value === '';
    });
  }

  function render(result) {
    slots = result.slots || [];
    on.checked = !!result.enabled;
    var rules = result.rules || {};
    el('auto').checked = !!rules.enabled;
    ruleIds.forEach(function (key) { el('rule-' + key).checked = !!rules[key]; });
    numbers.forEach(function (key) { el(key).value = rules[key] || el(key).defaultValue; });
    el('quietStart').value = rules.quietStart || '';
    el('quietEnd').value = rules.quietEnd || '';
    var report = result.summary || {}, last = report.last;
    el('history').classList.toggle('d-none', !last && !report.error);
    el('latest').textContent = last ? last.action + ' · ' + new Date(last.at * 1000).toLocaleString() + ' · ' + last.message : report.error || '';
    el('counts').textContent = '';
    Object.keys(report.nights || {}).forEach(function (night) {
      var row = el('counts').insertRow();
      var heading = document.createElement('th');
      heading.scope = 'row';
      heading.textContent = night;
      row.appendChild(heading);
      row.insertCell().textContent = report.nights[night].manual;
      row.insertCell().textContent = report.nights[night].automatic;
    });
    dirty = false;
    var changed = [];
    ids.forEach(function (id) {
      var select = el('slot-' + id);
      var saved = (result.bindings || {})[id];
      select.options.length = 0;
      select.add(new Option('No recording', ''));
      slots.forEach(function (slot, i) {
        select.add(new Option((slot.index + 1) + '. ' + slot.label, String(i)));
        if (saved && saved.index === slot.index && saved.label === slot.label) { select.value = String(i); }
      });
      if (saved && select.value === '') { changed.push(saved.label); }
    });
    var warning = result.error || (changed.length ? 'Slots changed. Reassign and save these recordings before playing them. ' + changed.join(', ') : '');
    el('warning').textContent = warning;
    el('warning').classList.toggle('d-none', !warning);
    el('settings').classList.toggle('d-none', !on.checked && !slots.length);
    el('choices').classList.toggle('d-none', !slots.length);
  }

  function request(path, data) {
    var opts = { method: data ? 'POST' : 'GET', cache: 'no-store' };
    if (data) {
      opts.headers = { 'Content-Type': 'application/json', 'X-LightHunt-Manual': '1' };
      opts.body = JSON.stringify(data);
    }
    return fetch('/api/plugin/lighthunt-fpp-plugin/' + path, opts).then(function (r) {
      if (!r.ok) { throw new Error('FPP request failed'); }
      return r.json();
    });
  }

  function run(path, data) {
    if (busy) { return; }
    busy = true;
    sync();
    message.textContent = data ? 'Sending request...' : 'Checking this player...';
    request(path, data).then(function (r) {
      if (!data) {
        render(r);
        message.textContent = '';
      } else if (!r.ok) {
        message.textContent = (path !== 'announce' || r.failed ? 'Failed. ' : 'Skipped. ') + r.error;
      } else if (path === 'announce') {
        message.textContent = 'Requested. Check the show output to confirm playback.';
      } else {
        dirty = false;
        message.textContent = 'Saved.';
        if (!on.checked) {
          render({slots: slots, error: slots.length ? null : 'Announcements are off. Refresh slots to check again.'});
        } else {
          el('warning').classList.add('d-none');
        }
      }
    }).catch(function () {
      if (!data) { render({error: 'Check the connection to Falcon Player.'}); }
      message.textContent = path === 'announce' ? 'Failed to confirm the request. Check the audio before trying again.' : 'Could not reach the plugin. Refresh the slots and try again.';
    }).then(function () { busy = false; sync(); });
  }

  function change() { dirty = true; message.textContent = 'Save your changes before playing a recording.'; sync(); }
  refresh.addEventListener('click', function () {
    if (!dirty || window.confirm('Discard unsaved announcement changes and refresh the slots?')) { run('announcements'); }
  });
  on.addEventListener('change', change);
  el('auto').addEventListener('change', change);
  el('rules').addEventListener('input', change);
  el('rules').addEventListener('change', change);
  ids.forEach(function (id) {
    var select = el('slot-' + id);
    select.addEventListener('change', change);
    el('play-' + id).addEventListener('click', function () {
      var slot = slots[select.value];
      if (slot && window.confirm('Play "' + slot.label + '" on the show output? Visitors may hear it.')) {
        run('announce', { action: id, slot: slot });
      }
    });
  });
  save.addEventListener('click', function () {
    var bindings = {};
    ids.forEach(function (id) {
      var value = el('slot-' + id).value;
      if (value !== '') { bindings[id] = slots[value]; }
    });
    var rules = { enabled: on.checked && el('auto').checked };
    if (rules.enabled) {
      var invalid = numbers.some(function (key) { return !el(key).reportValidity(); });
      if (invalid) return;
      ruleIds.forEach(function (key) { rules[key] = el('rule-' + key).checked; });
      numbers.forEach(function (key) { rules[key] = Number(el(key).value); });
      rules.quietStart = el('quietStart').value;
      rules.quietEnd = el('quietEnd').value;
    }
    run('announcementsetting', { enabled: on.checked, bindings: bindings, rules: rules });
  });
})();
</script>

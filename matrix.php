<div id="lh-pane-matrix" class="d-none" role="tabpanel" aria-labelledby="lh-tab-matrix">
<style>
#lh-pane-matrix { max-width: 68rem; }
#lh-pane-matrix .lh-sign-head, #lh-pane-matrix .lh-actions { display:flex; flex-wrap:wrap; align-items:center; gap:.7rem; margin-bottom:1rem; }
#lh-pane-matrix .lh-sign-head h2 { margin:0 auto 0 0; }
#lh-pane-matrix .lh-grid { display:grid; grid-template-columns:minmax(0, 3fr) minmax(0, 2fr); gap:1.5rem; }
#lh-pane-matrix .lh-screen { background:#080e11; border:1px solid #263034; padding:12px; border-radius:8px; min-height:104px; display:grid; place-items:center; margin-bottom:.75rem; }
#lh-pane-matrix canvas { display:block; image-rendering:pixelated; max-width:100%; width:auto; max-height:340px; }
#lh-pane-matrix .lh-options {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,9rem),1fr));gap:.25rem .5rem;margin:.4rem 0 1rem}
#lh-pane-matrix #lh-m-fields label {display:flex;align-items:center;gap:.5rem;min-height:44px;cursor:pointer;}
#lh-pane-matrix select, #lh-pane-matrix input[type=text], #lh-pane-matrix input[type=number], #lh-pane-matrix input[type=time] {width:100%;margin:.3rem 0 .85rem; min-height:44px; padding:.4rem; font:inherit; color:inherit; background-color:var(--bs-body-bg,white); border:1px solid #87929a; border-radius:4px;}
#lh-pane-matrix label {display:block;margin:0;}
#lh-pane-matrix .lh-check {display:flex;align-items:baseline;gap:.5rem;margin:.8rem 0}
#lh-pane-matrix button { min-height:44px; white-space:normal; }
#lh-pane-matrix p {overflow-wrap:anywhere;}
#lh-pane-matrix .lh-preview {min-width:0;grid-row:1;align-self:start}
#lh-pane-matrix .lh-setup {grid-column:2;grid-row:1 / 3;min-width:0}
#lh-pane-matrix fieldset {min-width:0}
#lh-pane-matrix .lh-hours {grid-column:1;grid-row:2;align-self:end}
#lh-pane-matrix .lh-panel {border:1px solid var(--bs-border-color,#aab4bf);border-radius:8px;padding:1rem;margin-bottom:1rem}
#lh-pane-matrix .lh-headline {font-size:1.1rem;font-weight:600;margin-bottom:.75rem}
#lh-pane-matrix .lh-check input,#lh-pane-matrix .lh-options input[type=checkbox] {flex-shrink:0;margin:0}
#lh-pane-matrix .lh-check {align-items:flex-start}
#lh-pane-matrix [hidden] {display:none!important}
#lh-pane-matrix #lh-m-state {font-weight:600}
#lh-pane-matrix #lh-m-help:not(:empty), #lh-pane-matrix #lh-m-fit:not(:empty) {border-inline-start:4px solid #d88d0a;padding:.2rem .75rem;margin:.75rem 0}
#lh-pane-matrix #lh-m-station { margin-bottom:.3rem; }
#lh-pane-matrix #lh-m-station-note { margin:0 0 .85rem; }
#lh-pane-matrix .lh-actions {margin:1rem 0 0}
@media(max-width:780px){
 #lh-pane-matrix .lh-grid {display:flex;flex-direction:column;gap:0}
 #lh-pane-matrix .lh-preview,#lh-pane-matrix .lh-hours {width:100%;align-self:stretch}
 #lh-pane-matrix .lh-panel {padding:.8rem}
 #lh-pane-matrix .lh-actions button {flex:1 1 11rem}
 #lh-pane-matrix .lh-screen {padding:6px}
}
</style>
<div class="lh-sign-head"><h2 class="h5">Tune To</h2><span id="lh-m-state" role="status">Checking sign...</span>
  <button type="button" id="lh-m-release" hidden class="btn btn-outline-danger">Release sign</button></div>
<div class="lh-grid">
  <section class="lh-preview">
    <div class="lh-screen"><canvas id="lh-m-pixels" width="128" height="32" role="img" aria-label="Sign preview"></canvas></div>
    <p id="lh-m-caption" class="small"></p>
    <label for="lh-m-scene">Preview a scene</label>
    <select id="lh-m-scene"><option value="station">Tune to station</option><option value="live">Current show</option><option value="before">Before show</option><option value="display">Display name</option><option value="now">Now playing</option><option value="next">Up next</option><option value="vote">Voting open</option><option value="request">Requests open</option><option value="intermission">Intermission</option><option value="intro">Intro</option><option value="winner">Winning song</option><option value="shoutout" hidden disabled>Shout-out name</option><option value="last">Last song</option><option value="after">After show</option></select>
    <p class="small">This preview stays in your browser. Only a test or an enabled sign lights the panel.</p>
    <p id="lh-m-fit" role="status"></p>
  </section>
  <section class="lh-panel lh-setup">
    <h3 class="lh-headline">Panel settings</h3>
    <label for="lh-m-model">Pixel overlay model</label>
    <select id="lh-m-model"><option value="">Preview without a model</option></select>
    <label for="lh-m-size">Panel size in pixels</label>
    <select id="lh-m-size"><option>64 × 16</option><option>64 × 32</option><option>64 × 64</option><option selected>128 × 32</option></select>
    <label for="lh-m-station">FM station in MHz</label>
    <input type="text" id="lh-m-station" inputmode="decimal" maxlength="5" placeholder="99.7" autocomplete="off" aria-describedby="lh-m-station-note">
    <p id="lh-m-station-note" class="small">For your local LED matrix sign only. To set the FM station shown on your Light Hunt display page, open <a id="lh-m-edit-display" href="https://lightshunt.com/my-displays" target="_blank" rel="noopener noreferrer">Edit your display</a> under Visit on lightshunt.com.</p>
    <label for="lh-m-layout">Layout</label>
    <select id="lh-m-layout"><option value="split">QR beside text</option><option value="qr">Full panel QR</option><option value="text">Text only</option><option value="fm">Station only</option></select>
    <fieldset id="lh-m-fields"><legend class="h6">Live messages</legend>
    <div class="lh-options">
    <?php foreach (array('display'=>'Display name','now'=>'Now playing','next'=>'Up next','vote'=>'Vote','request'=>'Requests','intermission'=>'Intermission','winner'=>'Winning song') as $lhKind=>$lhMessage) { ?>
      <label><input type="checkbox" value="<?= $lhKind ?>" checked> <?= $lhMessage ?></label>
    <?php } ?>
      <label id="lh-m-shout" hidden><input type="checkbox" value="shoutout"> Shout-out name</label>
    </div></fieldset>

    <button class="btn btn-outline-secondary" id="lh-m-refresh" type="button">Refresh models</button>
  </section>
    <fieldset class="lh-panel lh-hours">
      <legend class="lh-headline">Show hours</legend>
      <label class="lh-check"><input type="checkbox" id="lh-m-scheduled"> Follow playback and the local FPP schedule</label>
      <div id="lh-m-window" hidden>
        <div class="lh-options">
          <label>Minutes before<input id="lh-m-before" type="number" min="0" max="120" value="15"></label>
          <label>Minutes after<input id="lh-m-after" type="number" min="0" max="120" value="5"></label>
        </div>
        <p class="small">The sign shows the next scheduled start, follows playback and thanks visitors after the last song. It releases the panel between shows. Set either window to zero to skip it. Manual shows follow playback only.</p>
      </div>
      <div class="lh-options">
        <label>Blackout starts<input type="time" id="lh-m-dark-start"></label>
        <label>Blackout ends<input type="time" id="lh-m-dark-end"></label>
      </div>
      <p class="small">Use the player clock. Leave both times empty for no blackout. During a blackout, Light Hunt releases the model. These settings stay on the player.</p>
    </fieldset>
</div>
<section class="lh-panel">
<h3 class="lh-headline">Live output</h3>
<p id="lh-m-help" role="status"></p>
<p>Choose a dedicated RGB Channel model. Stop any other sign renderer and release the model in FPP first. Keep its channels out of your sequences.</p>
<label class="lh-check"><input type="checkbox" id="lh-m-dedicated"> <span>Only Light Hunt uses this model. <strong>Testing and enabling it will change the actual panel.</strong></span></label>
<div class="lh-actions">
  <button type="button" id="lh-m-save" class="btn btn-outline-secondary" disabled>Save settings</button>
  <button type="button" id="lh-m-test" class="btn btn-outline-primary" disabled>Test for 15 seconds</button>
  <button type="button" id="lh-m-enable" class="btn btn-primary" disabled>Enable sign</button>
</div>
<p id="lh-m-result" role="alert"></p>
</section>
<script><?php readfile(__DIR__ . '/js/matrix.js'); ?></script>
</div>

<div id="lh-pane-lights" role="tabpanel" aria-labelledby="lh-tab-lights" class="d-none">
  <div class="card mb-3">
    <div class="card-body">
      <h2 class="h5 card-title">Visitor lights</h2>
      <p>
        People at your show can turn part of your house one of six colors from their phone. Each color lasts 45 seconds at most.
        If you set color battles in Show tools, two teams push two colors across your longest section for about 70 seconds.
        Then WLED puts your own look back by itself, even if this player or your internet is off.
      </p>
      <p id="lh-wl-state" class="fw-semibold" role="status">Reading your lights...</p>
      <p id="lh-wl-off-row" class="d-none"><button type="button" class="btn btn-outline-danger" id="lh-wl-off">Turn off visitor lights</button></p>
      <div id="lh-wl-setup" class="d-none">
        <form id="lh-wl-find" class="mb-3">
          <label class="form-label" for="lh-wl-address">Address of your WLED controller</label>
          <div style="display:flex;flex-wrap:wrap;gap:.5rem">
            <input type="text" class="form-control" style="flex:1 1 12rem;max-width:20rem" id="lh-wl-address" placeholder="192.168.1.40" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="lh-wl-address-help">
            <button type="submit" class="btn btn-primary" id="lh-wl-go">Find sections</button>
          </div>
          <p class="form-text mb-0" id="lh-wl-address-help">It's in the WLED app, under the controller's name. Finding changes nothing on your lights.</p>
        </form>
        <div id="lh-wl-pick" class="d-none">
          <fieldset class="mb-3" style="min-inline-size:0">
            <legend class="h6" id="lh-wl-found">What may visitors change?</legend>
            <p class="form-text mt-0">WLED calls these segments. The names and numbers are the ones you see in WLED.</p>
            <div id="lh-wl-list"></div>
          </fieldset>
          <button type="button" class="btn btn-primary" id="lh-wl-save">Save and turn on</button>
          <p class="form-text">
            Saving adds a preset to WLED called <em>Light Hunt has the lights</em>, after a copy of all your presets goes on this player.
            If your lights show a look you never saved, the first color saves it as a second preset.
          </p>
        </div>
        <p class="form-text mb-0">
          Then try a color and let visitors in, in <a id="lh-wl-tools" href="https://lightshunt.com/for-owners/show" target="_blank" rel="noopener noreferrer">Show tools on Light Hunt</a>.
          While your show plays on this controller, WLED ignores other colors, so visitors wait.
        </p>
      </div>
      <p id="lh-wl-message" class="mt-2 mb-0 d-none" role="status"></p>
    </div>
  </div>
</div>
<script><?php readfile(__DIR__ . '/js/lights.js'); ?></script>

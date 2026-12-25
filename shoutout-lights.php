<div id="lh-sl" class="card mb-3 d-none">
  <style>
    /* Easy to hit with a thumb in the yard. Only sizes, so each theme keeps its own colours. */
    #lh-sl .btn, #lh-sl select { min-height: 44px; }
    #lh-sl .form-check { min-height: 44px; }
    #lh-sl .form-check-label { display: block; min-height: 44px; overflow-wrap: anywhere; }
    #lh-sl li { overflow-wrap: anywhere; }
  </style>
  <div class="card-body">
    <section id="lh-sl-talk" class="mb-4" aria-labelledby="lh-sl-talk-h">
      <h2 class="h5 card-title" id="lh-sl-talk-h">Talking prop</h2>
      <p>A singing tree, bulb or pumpkin says the visitor's message with its mouth.</p>
      <p><button type="button" class="btn btn-outline-primary" id="lh-sl-find">Find my singing props</button></p>
      <p id="lh-sl-talk-message" class="d-none" role="status"></p>
      <div id="lh-sl-file-wrap" class="mb-3 d-none">
        <p class="mb-1 d-none" id="lh-sl-missing">Missing one? Choose your layout file.</p>
        <button type="button" class="btn btn-outline-primary" id="lh-sl-choose" aria-describedby="lh-sl-file-help">Choose your layout file</button>
        <input type="file" id="lh-sl-file" class="d-none" accept=".xml" tabindex="-1">
        <p class="form-text mb-0" id="lh-sl-file-help">
          It is xlights_rgbeffects.xml in your xLights show folder. It is read here in your browser and never leaves your network.
        </p>
      </div>
      <div id="lh-sl-face-gone" class="alert alert-warning d-none" role="status"></div>
      <div id="lh-sl-face-pick" class="d-none">
        <fieldset class="mb-3" id="lh-sl-face-set" style="min-inline-size:0">
          <legend class="h6">Tick the props that talk. More than one can talk at once.</legend>
          <div id="lh-sl-faces"></div>
        </fieldset>
        <p style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
          <button type="button" class="btn btn-primary" id="lh-sl-face-save">Save talking props</button>
          <span id="lh-sl-face-message" role="status"></span>
        </p>
      </div>
      <ul id="lh-sl-problems" class="small ps-3 d-none" aria-label="Faces that can't be used"></ul>
      <div id="lh-sl-own" class="d-none">
        <h3 class="h6">Ready-made sequences on this player</h3>
        <ul id="lh-sl-own-list" class="ps-3"></ul>
        <p id="lh-sl-own-wins" class="d-none">Where a ready-made sequence is there, the ready-made sequence plays instead of the ticked prop.</p>
      </div>
      <div id="lh-sl-test-wrap" class="d-none">
        <h3 class="h6">Test it</h3>
        <p style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
          <button type="button" class="btn btn-outline-primary" id="lh-sl-test" aria-describedby="lh-sl-test-why">Test on my prop</button>
          <span id="lh-sl-test-why"></span>
        </p>
        <p id="lh-sl-test-message" class="d-none" role="status"></p>
        <div id="lh-sl-offset-wrap" class="d-none" role="group" aria-labelledby="lh-sl-offset-h">
          <p class="fw-semibold mb-1" id="lh-sl-offset-h">Mouth early or late?</p>
          <p class="mb-2">If the mouth ran ahead of the voice, press Later. If it lagged behind, press Earlier.</p>
          <p style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
            <button type="button" class="btn btn-outline-primary" id="lh-sl-earlier">Earlier</button>
            <button type="button" class="btn btn-outline-primary" id="lh-sl-later">Later</button>
            <span id="lh-sl-offset" role="status"></span>
          </p>
        </div>
      </div>
      <p id="lh-sl-follows" class="mb-0 d-none">
        A prop on another player can talk only with the ready-made sequences, uploaded to every player. In Show tools on lightshunt.com, open Shout-outs, then Make a singing prop say them.
      </p>
    </section>

    <h2 class="h5 card-title border-top pt-3">Lights that glow while it talks</h2>
    <p>
      When your show says a visitor's message, your lights go dark for a few seconds. Tick the ones that should glow softly instead. A talking prop lights up anyway, you don't need to tick it here.
    </p>
    <div id="lh-sl-gone" class="alert alert-warning d-none" role="status"></div>
    <div id="lh-sl-pick" class="d-none">
      <p class="fw-semibold" id="lh-sl-care">
        Tick only lights. Leave off anything that runs a fogger, a motor or a flame, even if xLights lists it as pixels.
      </p>
      <p style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
        <button type="button" class="btn btn-outline-primary" id="lh-sl-suggest" aria-describedby="lh-sl-suggested">Suggest lights</button>
        <span id="lh-sl-suggested" role="status">Ticks the ones that look like lights. Check them, then save.</span>
      </p>
      <fieldset class="mb-3" style="min-inline-size:0" aria-describedby="lh-sl-care">
        <legend class="h6">Your props with 25 or more color pixels</legend>
        <div id="lh-sl-list" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,15rem),1fr));gap:.25rem 1rem"></div>
      </fieldset>
      <p id="lh-sl-shared" class="mb-3 d-none" role="status"></p>
      <p style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
        <button type="button" class="btn btn-primary" id="lh-sl-save">Save lights</button>
        <span id="lh-sl-message" role="status"></span>
      </p>
      <p class="form-text mb-0">
        xLights uploads this list with FPP Connect. Upload again after you move, rename or resize a prop, or the wrong light could glow.
        A change in the last 20 seconds of a song counts from the next message.
      </p>
    </div>
    <p id="lh-sl-none" class="mb-0 d-none"></p>
  </div>
</div>
<?php // The layout reader sits here unrun until the owner searches. ?>
<script type="text/plain" id="lh-sl-faces-src"><?php if (is_file(__DIR__ . '/js/faces.js')) { readfile(__DIR__ . '/js/faces.js'); } ?></script>
<script><?php readfile(__DIR__ . '/js/shoutout-lights.js'); ?></script>

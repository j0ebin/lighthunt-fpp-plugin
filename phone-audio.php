<div id="lh-pane-audio" role="tabpanel" aria-labelledby="lh-tab-audio" class="d-none">
  <div class="card mb-3">
    <div class="card-body" style="max-width:46rem">
      <h2 class="h5 card-title">Phone audio</h2>
      <p>
        Visitors hear your show on their own phones, in step with the lights. For that, Light Hunt needs your show's sound files
        and the moment each song starts. You turn it on once, in Show tools on lightshunt.com, where you accept the terms. This
        player then sends the songs by itself, within a minute or at once when you press the button below. No song is sent while it is off there.
      </p>
      <p id="lh-pa-stop" class="alert alert-warning d-none" role="status"></p>
      <div id="lh-pa-main" class="d-none">
        <p id="lh-pa-show" class="mb-2"></p>
        <div id="lh-pa-skipped" class="d-none">
          <p class="mb-1">Not sent:</p>
          <ul id="lh-pa-skipped-list" style="overflow-wrap:anywhere"></ul>
        </div>
        <div id="lh-pa-progress" class="d-none mb-3">
          <progress id="lh-pa-bar" max="1" value="0" style="width:100%;height:1rem" aria-describedby="lh-pa-state"></progress>
        </div>
        <p id="lh-pa-state" role="status" class="mb-2"></p>
        <div id="lh-pa-failed" class="d-none">
          <p class="mb-1">Light Hunt doesn't have these yet:</p>
          <ul id="lh-pa-failed-list" style="overflow-wrap:anywhere"></ul>
        </div>
        <p id="lh-pa-clock" role="status" class="d-none"></p>
        <p class="fw-semibold" id="lh-pa-rights">Send only songs you have the right to play to visitors' phones this way.</p>
        <p style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center" class="mb-2">
          <button type="button" class="btn btn-primary" id="lh-pa-send" aria-describedby="lh-pa-rights">Check the songs again</button>
          <button type="button" class="btn btn-outline-secondary d-none" id="lh-pa-off">Stop sending</button>
          <span id="lh-pa-message" role="status"></span>
        </p>
        <p class="form-text mb-0">
          Songs go one at a time, slowly while your show plays, and your show is never changed. This player looks for new songs
          once a day at noon. <em>Stop sending</em> keeps everything on this player, whatever Show tools says, until you start it again here.
          <a href="plugin.php?plugin=lighthunt-fpp-plugin&amp;page=about.php#audio">What it sends</a>
        </p>
      </div>
    </div>
  </div>
</div>
<script><?php readfile(__DIR__ . '/js/phone-audio.js'); ?></script>

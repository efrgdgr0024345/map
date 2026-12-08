<?php
declare(strict_types=1);
header('Cache-Control: no-cache, must-revalidate');
$asset=static function(string $path): string {
    return htmlspecialchars($path.'?v='.substr(hash_file('sha256',__DIR__.'/'.$path),0,12),ENT_QUOTES,'UTF-8');
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#f5f7f1">
  <title>Route logic · Nextstop</title>
  <link rel="icon" href="<?= $asset('assets/black-cat.svg') ?>" type="image/svg+xml">
  <link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=">
  <link rel="stylesheet" href="<?= $asset('assets/routelogic.css') ?>">
  <script src="assets/vendor/leaflet/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" defer></script>
  <script src="<?= $asset('assets/search-stream.js') ?>" defer></script>
  <script src="<?= $asset('assets/routelogic.js') ?>" defer></script>
</head>
<body>
  <header class="trace-topbar">
    <a class="trace-brand" href="./"><img src="<?= $asset('assets/black-cat.svg') ?>" width="36" height="36" alt="">Nextstop</a>
    <div><h1>Route logic</h1><p>Pick a start and destination to watch the journey planner work.</p></div>
  </header>
  <main class="trace-layout">
    <section class="trace-map-panel" aria-label="Map and search controls">
      <div class="trace-tools">
        <button id="pick-start" aria-pressed="true" type="button"><span class="point-letter start-letter">A</span><span><strong>Start</strong><small id="start-coordinate">Pick a point</small></span></button>
        <button id="pick-finish" aria-pressed="false" type="button"><span class="point-letter finish-letter">B</span><span><strong>Destination</strong><small id="finish-coordinate">Pick a point</small></span></button>
        <button id="use-centre" type="button">Use map centre</button>
        <button id="stop-trace" type="button" hidden>Stop search</button>
        <button id="retry-trace" type="button" hidden>Search again</button>
        <button id="clear-trace" type="button" disabled>Clear</button>
      </div>
      <div id="trace-map" class="trace-map" aria-label="Map for selecting start and destination"></div>
      <div class="trace-legend" aria-label="Path colours">
        <span><i class="swatch swatch-chosen"></i>Chosen</span><span><i class="swatch swatch-other"></i>Other paths</span><span><i class="swatch swatch-failed"></i>Rejected</span>
        <span id="trace-map-hint">The map follows the current step.</span>
      </div>
    </section>
    <section class="trace-log" aria-labelledby="trace-heading">
      <header class="trace-log-header">
        <div><h2 id="trace-heading">Search steps</h2><p id="trace-status" role="status">Tap the map to set your starting point.</p></div>
        <div class="trace-view-controls">
          <label for="trace-view">Map view</label>
          <select id="trace-view" disabled>
            <option value="follow">Follow search</option>
            <option value="walks">Walking attempts</option>
            <option value="all">All paths</option>
          </select>
          <button id="back-to-view" type="button" hidden>Back to view</button>
        </div>
      </header>
      <ol id="trace-events" aria-label="Steps in order" tabindex="0"></ol>
    </section>
  </main>
</body>
</html>

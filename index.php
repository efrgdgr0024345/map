<?php
declare(strict_types=1);
header('Cache-Control: no-cache, must-revalidate');
function assetUrl(string $path): string
{
    $file = __DIR__ . '/' . $path;
    $revision = is_file($file) ? substr(hash_file('sha256', $file), 0, 12) : 'pending';
    return htmlspecialchars($path . '?v=' . $revision, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#f6f7f3">
  <meta name="description" content="Find your next Perth bus or train, follow your journey, and see the network in motion on an open map.">
  <title>Nextstop — Perth in motion</title>
  <link rel="icon" type="image/svg+xml" href="<?= assetUrl('assets/black-cat.svg') ?>">
  <link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=">
  <link rel="stylesheet" href="<?= assetUrl('assets/style.css') ?>">
  <link rel="stylesheet" href="<?= assetUrl('assets/planner.css') ?>">
  <link rel="stylesheet" href="<?= assetUrl('assets/pois.css') ?>">
  <link rel="stylesheet" href="<?= assetUrl('assets/support.css') ?>">
  <script src="assets/vendor/leaflet/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" defer></script>
  <script src="<?= assetUrl('assets/search-stream.js') ?>" defer></script>
  <script src="<?= assetUrl('assets/support.js') ?>" data-catalog="<?= assetUrl('assets/support-services.json') ?>" defer></script>
  <script src="<?= assetUrl('assets/app.js') ?>" data-station-catalog="<?= assetUrl('assets/station-maps/manifest.json') ?>" data-stop-notices="<?= assetUrl('assets/stop-notices.json') ?>" data-showers="<?= assetUrl('assets/shower-services.json') ?>" defer></script>
  <script src="<?= assetUrl('assets/pois.js') ?>" defer></script>
  <script src="<?= assetUrl('assets/planner.js') ?>" defer></script>
</head>
<body class="mascot-visible">
  <div id="map" aria-label="Interactive Perth public transport map"></div>
  <button type="button" id="map-view-toggle" class="map-view-toggle" aria-label="Map only — hide controls" aria-pressed="false" title="Map only — hide controls"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5"/></svg><span>Map only</span></button>

  <aside id="map-only-services" class="map-only-services" aria-label="Next services and time to stop" hidden></aside>

  <header class="topbar">
    <a class="brand" href="./" aria-label="Nextstop home"><img class="brand-cat" src="<?= assetUrl(is_file(__DIR__ . '/assets/mascot-head.webp') ? 'assets/mascot-head.webp' : 'assets/black-cat.svg') ?>" alt="" width="46" height="46"><span>nextstop<span class="brand-dot">.</span></span></a>
    <button type="button" id="open-day-planner" class="day-planner-launch" aria-haspopup="dialog">Day planner</button>
    <div class="topbar-right"><span class="city-label" id="current-suburb">Perth, WA</span><div class="local-time"><span class="clock" id="perth-clock">--:--</span><a id="local-weather" href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer" hidden><span id="local-temperature"></span><span id="local-weather-condition"></span></a></div></div>
  </header>

  <button type="button" id="open-panel" class="panel-launcher" aria-controls="journey-panel" aria-expanded="false"><span class="launcher-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></svg></span><span class="launcher-copy"><strong id="launcher-title">Where are you heading?</strong><span id="launcher-detail">Search, choose a stop, or plan a journey</span></span><svg class="launcher-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg></button>
  <button type="button" id="mascot-peek" class="mascot-peek is-arriving" aria-label="Tuck away the cat mascot"><img class="mascot-peek-head" src="<?= assetUrl('assets/mascot-head.webp') ?>" alt="" width="56" height="56"><span class="mascot-paw mascot-paw-left" style="background-image: url('<?= assetUrl('assets/mascot-paws.webp') ?>')" aria-hidden="true"></span><span class="mascot-paw mascot-paw-right" style="background-image: url('<?= assetUrl('assets/mascot-paws.webp') ?>')" aria-hidden="true"></span></button>

  <main class="journey-panel" id="journey-panel" aria-label="Plan your journey" tabindex="-1">
    <button type="button" id="sheet-handle" class="panel-handle" aria-label="Drag down or tap to hide journey panel" aria-controls="journey-panel"><span aria-hidden="true"></span></button>
    <button type="button" id="close-panel" class="panel-close" aria-label="Hide journey panel"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg></button>
    <form id="journey-form" autocomplete="off">
      <div class="location-fields">
        <div class="location-rail" aria-hidden="true"><span class="origin-dot"></span><span class="rail-line"></span><span class="destination-dot"></span></div>
        <div class="location-inputs">
          <div class="location-row">
            <label class="sr-only" for="origin-input">Starting point</label>
            <input id="origin-input" name="origin" type="text" value="Perth Busport" placeholder="Starting point" spellcheck="false" aria-controls="search-results" readonly aria-description="Choose a point on the map, or use Search starting address.">
            <button class="icon-button location-search" type="button" data-search="origin" aria-label="Search starting address" title="Search starting address">⌕</button>
          </div>
          <div class="location-row">
            <label class="sr-only" for="destination-input">Destination</label>
            <input id="destination-input" name="destination" type="text" placeholder="Where are you going?" spellcheck="false" aria-controls="search-results" readonly aria-description="Choose a point on the map, or use Search destination address.">
            <button class="icon-button location-search" type="button" data-search="destination" aria-label="Search destination address" title="Search destination address">⌕</button>
          </div>
        </div>
      </div>
      <div id="search-results" class="search-results" aria-label="Address search results" hidden></div>
      <div class="location-options">
        <button type="button" id="use-location" class="text-button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m20 4-6.1 16-3.5-6.4L4 10.1 20 4Z"/></svg>Use my location</button>
        <button type="button" id="choose-on-map" class="text-button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 10c0 5-7 10-7 10S5 15 5 10a7 7 0 1 1 14 0Z"/><circle cx="12" cy="10" r="2"/></svg>Choose on map</button>
      </div>
      <fieldset class="search-modes"><legend>Travel options</legend><div role="group" aria-label="Allowed travel options">
        <button type="button" data-search-mode="bus" aria-pressed="true">Bus</button>
        <button type="button" data-search-mode="train" aria-pressed="true">Train</button>
        <button type="button" data-search-mode="ferry" aria-pressed="true">Ferry</button>
        <button type="button" data-search-mode="uber" aria-pressed="true">Uber</button>
        <button type="button" data-search-mode="walk" aria-pressed="true">Walk</button>
      </div><p>Walk off hides walking-only trips over 10 min. Walks to stops and transfers remain. Uber is an optional app link.</p></fieldset>
      <fieldset class="journey-timing">
        <legend class="sr-only">When do you want to travel?</legend>
        <div class="journey-time-options" role="group" aria-label="Travel time">
          <button type="button" data-journey-time="now" aria-pressed="true">Leave now</button>
          <button type="button" data-journey-time="arrive" aria-pressed="false">Arrive by</button>
        </div>
        <div id="arrival-fields" hidden>
          <div class="arrival-inputs">
            <label for="arrival-date">Date<input id="arrival-date" type="date" required disabled aria-describedby="arrival-help"></label>
            <label for="arrival-time">Arrive by<input id="arrival-time" type="time" required disabled aria-describedby="arrival-help"></label>
          </div>
          <div class="arrival-shortcuts" role="group" aria-label="Choose an arrival time from now">
            <button type="button" data-arrival-minutes="30">In 30 min</button>
            <button type="button" data-arrival-minutes="60">In 1 hr</button>
            <button type="button" data-arrival-minutes="120">In 2 hr</button>
          </div>
          <p id="arrival-help">Perth time · includes walking and transfers</p>
        </div>
      </fieldset>
      <button type="submit" class="primary-button" id="plan-button"><span>Find my next ride</span><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 19 19 5M6 5h13v13"/></svg></span></button>
      <button type="button" id="forget-saved-trip" class="text-button" hidden>Clear saved trip</button>
    </form>

    <div class="message" id="message" role="status" aria-live="polite" hidden></div>
    <div id="journey-results" hidden>
      <div class="results-heading"><h2>Your journey</h2><button type="button" id="overview-journey" class="text-button">Overview</button><button type="button" id="clear-journey" class="text-button">Clear <span aria-hidden="true">×</span></button></div>
      <div id="journey-arrival-summary" class="journey-arrival-summary" role="status" hidden></div>
      <div id="journey-options" class="journey-options"></div>
      <div id="next-service" class="next-service" hidden></div>
      <div id="itinerary" class="itinerary"></div>
      <aside id="last-mile-uber" class="last-mile-uber" aria-label="Optional Uber for the final walking leg" hidden></aside>
      <button type="button" id="network-toggle" class="network-toggle" aria-pressed="false"><span class="toggle-track"><span></span></span><span>Show the whole network</span></button>
    </div>

    <div class="panel-footer"><details class="about-details"><summary>About &amp; data sources</summary><p class="timetable-attribution"><span class="data-source-label">Data source</span>Timetable data available free of charge from <a href="https://www.transperth.wa.gov.au/About/Spatial-Data-Access" target="_blank" rel="noopener" aria-label="Transperth timetable data source website">www.transperth.wa.gov.au</a></p><p class="about-note">Vehicle positions follow the timetable, rather than live GPS.</p><p class="about-note"><a href="routelogic.php">Watch the route planner work</a></p><p id="phone-source-note" class="about-note">Mapped phone locations show their published source. Coverage and current availability can vary.</p></details></div>
  </main>

  <div class="map-hint" id="map-hint" hidden><span id="map-hint-text">Tap the map to choose your destination</span><button type="button" id="use-map-center" class="map-center-button">Use map centre</button><button type="button" id="cancel-map-pick" aria-label="Cancel map selection">×</button></div>
  <div class="map-warning" id="map-warning" role="status" hidden>Map tiles couldn’t load. Check your connection; you can still search and plan a route.</div>
  <button type="button" id="leave-widget" class="leave-widget" aria-label="When to leave home. Show walking route to the first stop." title="Show walk to your first stop" hidden><span id="leave-label" class="leave-label">LEAVE HOME</span><strong id="leave-title">—</strong><span id="leave-countdown" aria-live="off"></span><span id="boarding-eta" class="boarding-eta" hidden></span></button>
  <p id="search-progress" class="search-progress" role="status" aria-live="polite" hidden></p>
  <div id="map-toast" class="map-toast" role="status" hidden></div>
  <div id="journey-weather" class="journey-weather" role="status" hidden><div><strong>Weather for your trip</strong><ul id="journey-weather-details"></ul></div><button type="button" id="dismiss-journey-weather" aria-label="Dismiss weather note">×</button></div>
  <aside id="station-guidance" class="station-guidance" aria-labelledby="station-guidance-title" tabindex="-1" hidden><div class="guidance-card-heading"><span>STATION GUIDANCE</span><button type="button" id="exit-guidance" aria-label="Back to journey">×</button></div><h2 id="station-guidance-title">Your transfer</h2><button type="button" id="guidance-target-name" title="Show this boarding stop"></button><p id="guidance-detail" role="status"></p><div class="guidance-actions"><button type="button" id="confirm-guidance">I can see this stop</button><button type="button" id="guidance-timetable" class="text-button">Timetable</button></div><details id="station-map-details" class="station-map-details"><summary>Map details <span id="station-map-state"></span></summary><div id="station-map-source"></div></details></aside>
  <aside id="station-browse" class="station-browse-card" aria-labelledby="station-browse-name" hidden><div class="station-browse-heading"><div><span id="station-browse-state">STATION MAP</span><strong id="station-browse-name"></strong></div><button type="button" id="station-browse-toggle" aria-pressed="true">Show routes</button></div><details id="station-browse-details"><summary>Map details</summary><div id="station-browse-source"></div></details></aside>

  <aside id="nearby-bus" class="nearby-bus" aria-label="Next services at nearby stops" hidden></aside>
  <aside class="network-card" aria-label="Network activity">
    <div class="network-pulse" aria-hidden="true"><span></span></div>
    <div><strong id="network-count">Finding services…</strong><span id="network-detail">In this map area</span></div>
    <span class="estimate-label" id="estimate-label">TIMETABLE</span>
  </aside>
  <div class="map-controls"><button type="button" id="map-locate" title="Show my location" aria-label="Show my location"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3"/></svg></button><button type="button" id="map-pois" data-layer-setting="places" aria-label="Hide Perth places" title="Perth places" aria-pressed="true"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 9 9-5 9 5H3Zm1 11h16M6 12v5m4-5v5m4-5v5m4-5v5"/></svg></button><button type="button" id="map-phones" data-layer-setting="phones" hidden aria-label="Show public phones" title="Mapped payphone locations" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 3 3 5-3 3c1 3 2 4 5 5l3-3 5 3-2 5C10 22 2 14 3 5l5-2Z"/></svg><span id="phone-count" class="phone-count" hidden></span></button><button type="button" id="map-toilets" data-layer-setting="toilets" hidden aria-label="Show public toilets" title="Public toilets · live source" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><text x="12" y="12" text-anchor="middle" class="toilet-control-text">WC</text></svg><span id="toilet-count" class="phone-count" hidden></span></button><button type="button" id="map-showers" data-layer-setting="showers" title="Hide shower services" aria-label="Hide shower services" aria-pressed="false" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 13V7a4 4 0 0 1 8 0v1m-4 5h8m-7 0v-1a3 3 0 0 1 6 0v1m-6 3-.5 1m3.5-1v1m3-1 .5 1m-6.5 2-.5 1m3.5-1v1m3-1 .5 1"/></svg></button><button type="button" id="map-transport" title="Hide transport icons" aria-label="Transport icons" aria-pressed="true"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="3" width="14" height="15" rx="3"/><path d="M5 11h14m-11 7v3m8-3v3"/><path class="transport-icon-slash" d="M3 3l18 18"/><circle cx="8" cy="15" r=".7"/><circle cx="16" cy="15" r=".7"/></svg></button><button type="button" id="map-support" title="Forgotten person" aria-label="Forgotten person" aria-controls="support-dialog" aria-haspopup="dialog"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 13 5.8 7.2A3.4 3.4 0 0 1 12 6a3.4 3.4 0 0 1 6.2 1.2L12 13Zm-9 2h4l3 2h4a1.5 1.5 0 0 0 0-3h-2m-9 4 6 3h6l6-4a1.5 1.5 0 0 0-1.7-2.5L16 17"/></svg></button><button type="button" id="open-settings" title="Settings" aria-label="Settings" aria-controls="settings" aria-haspopup="dialog"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h5m4 0h7M4 12h10m4 0h2M4 18h3m4 0h9"/><circle cx="11" cy="6" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="9" cy="18" r="2"/></svg></button><button type="button" id="map-zoom-in" aria-label="Zoom in">+</button><button type="button" id="map-zoom-out" aria-label="Zoom out">−</button><span id="gps-status" class="gps-status" role="status" hidden></span></div>
  <button type="button" id="follow-journey" class="follow-control" aria-pressed="true" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 11 16-7-7 16-2-7-7-2Z"/></svg><span>Following journey</span></button>
  <div class="map-legend"><span><i class="legend-next"></i>Your next ride</span><span><i class="legend-other"></i>Other services</span><span class="legend-note" id="legend-note">Positions estimated from timetable</span><span class="route-cache-status" id="route-cache-status" role="status">Loading network lines…</span></div>
  <dialog id="settings" class="timetable-dialog settings-dialog" aria-labelledby="settings-title">
    <header class="timetable-header"><h2 id="settings-title">Settings</h2><button type="button" id="close-settings" class="dialog-close" aria-label="Close settings" autofocus>×</button></header>
    <fieldset><legend>Map layers</legend>
      <p class="settings-layer-note">Choose which shortcuts appear on the map. Tap a shortcut to show or hide its pins.</p>
      <label class="settings-row"><span><strong data-settings-icon="map-transport">Transport icons</strong><small>Vehicles, stops and departure circles</small></span><input type="checkbox" data-setting="transportPins" checked></label>
      <label class="settings-row"><span><strong data-settings-icon="map-pois">Perth places</strong><small>Curated places and landmarks</small></span><input type="checkbox" data-setting="places" checked></label>
      <label class="settings-row"><span><strong data-settings-icon="map-phones">Public phones</strong><small>Published Telstra payphone locations</small></span><input type="checkbox" data-setting="phones"></label>
      <label class="settings-row"><span><strong data-settings-icon="map-toilets">Public toilets (WC)</strong><small>Public toilet locations from the National Public Toilet Map</small></span><input type="checkbox" data-setting="toilets"></label>
      <label class="settings-row settings-subrow"><span><strong>Only show toilets currently listed as open</strong><small>Turn on to hide amber WC? pins with unknown hours</small></span><input type="checkbox" data-setting="openToiletsOnly" disabled></label>
      <label class="settings-row"><span><strong data-settings-icon="map-showers">Shower services</strong><small>Shower access for a forgotten person or anyone facing hardship</small></span><input type="checkbox" data-setting="showers"></label>
      <details id="show-shower-locations" class="settings-showers" hidden>
        <summary>Find a shower</summary>
        <div id="shower-location-list"></div>
      </details>
    </fieldset>
    <fieldset><legend>Journey aids</legend>
      <label class="settings-row"><span><strong>Nearby services</strong><small>Next departures near your GPS location</small></span><input type="checkbox" data-setting="nearby" checked></label>
      <label class="settings-row"><span><strong>Automatic transfer guidance</strong><small>Open station guidance as you approach a transfer</small></span><input type="checkbox" data-setting="autoTransfer" checked></label>
      <label class="settings-row"><span><strong>Temporary stop notices</strong><small>Selected published notices for affected stops</small></span><input type="checkbox" data-setting="notices" checked></label>
      <label class="settings-row"><span><strong>Later departure check</strong><small>Check for another scheduled ride between the same stops</small></span><input type="checkbox" data-setting="backup" checked></label>
      <label class="settings-row"><span><strong>Boarding tips</strong><small>Perth Busport stand guidance and free bus routes</small></span><input type="checkbox" data-setting="boardingTips" checked></label>
    </fieldset>
    <p class="settings-source"><a href="https://www.transperth.wa.gov.au/Service-Updates/Bus-Updates" target="_blank" rel="noopener noreferrer">All Transperth bus updates ↗</a></p>
  </dialog>
  <dialog id="support-dialog" class="timetable-dialog support-dialog" aria-labelledby="support-title">
    <header class="timetable-header">
      <h2 id="support-title">Forgotten person</h2>
      <button class="dialog-close" type="button" id="support-close" aria-label="Close forgotten person services">×</button>
    </header>
    <label class="support-crisis"><input type="checkbox" id="support-crisis"><span>Crisis helplines</span></label>
    <div id="support-emergency" class="support-emergency" hidden>
      <span>Immediate danger or a life-threatening emergency</span>
      <a href="tel:000" class="support-contact support-call-button">Call 000</a>
    </div>
    <fieldset class="support-filters" id="support-filters">
      <legend>Services</legend>
    </fieldset>
    <fieldset class="support-time" id="support-hours-filter">
      <legend>Opening hours</legend>
      <label><input type="radio" name="support-hours" value="any" checked><span>Any time</span></label>
      <label><input type="radio" name="support-hours" value="open"><span>Open now</span></label>
      <label><input type="radio" name="support-hours" value="soon"><span>Opens within an hour</span></label>
      <label><input type="radio" name="support-hours" value="closed"><span>Currently closed</span></label>
    </fieldset>
    <div class="support-options">
      <p class="support-note">Published Perth times. Call first for space or appointments.</p>
      <button type="button" id="support-map">Show map</button>
    </div>
    <p id="support-status" class="support-status" role="status"></p>
    <div id="support-results" class="support-results"></div>
  </dialog>
  <dialog id="timetable-dialog" class="timetable-dialog" aria-labelledby="timetable-title">
    <div class="timetable-header"><div><div class="eyebrow">YOUR NETWORK, ALL HERE</div><h2 id="timetable-title">Timetable</h2></div><button type="button" id="timetable-close" class="dialog-close" aria-label="Close timetable"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg></button></div>
    <button type="button" id="timetable-back" class="timetable-back" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6M8 12h12"/></svg>Back</button>
    <p id="timetable-description" class="timetable-description">Scheduled times in Perth, Western Australia.</p>
    <div id="timetable-content" class="timetable-content" aria-live="polite"></div>
    <p class="timetable-disclaimer">Timetable estimates, not live vehicle tracking. All times are shown in Perth time.</p>
  </dialog>
  <noscript><div class="noscript">Enable JavaScript to use the map and plan a journey.</div></noscript>
  <dialog id="day-planner" class="day-planner" aria-labelledby="day-planner-title">
    <header class="planner-heading"><div><span class="planner-eyebrow">MAKE TIME FOR YOUR DAY</span><h2 id="day-planner-title">A plan that gets you home.</h2></div><button type="button" id="close-day-planner" class="planner-close" aria-label="Close day planner">×</button></header>
    <nav class="planner-tabs" aria-label="Day planner sections"><button type="button" data-planner-tab="day" aria-pressed="true">My day</button><button type="button" data-planner-tab="places" aria-pressed="false">Saved places</button><button type="button" data-planner-tab="calendar" aria-pressed="false">Google Calendar</button></nav>
    <p id="planner-message" class="planner-message" role="status" hidden></p>
    <section id="planner-day" class="planner-section">
      <div class="planner-row"><label>Start from<select id="planner-origin"></select></label><label>When to leave<select id="planner-departure-mode"><option value="now">Leave now</option><option value="at">Choose a departure time</option></select></label></div>
      <div class="planner-row"><label id="planner-start-field" hidden>Leave at <span>(Perth time)</span><input type="datetime-local" id="planner-start"></label><label>Default stay<select id="planner-default-stay"><option value="15">15 minutes</option><option value="30">30 minutes</option><option value="60" selected>1 hour</option><option value="90">1½ hours</option><option value="120">2 hours</option><option value="custom">Custom duration</option></select><span id="planner-custom-stay-field" hidden><input type="number" id="planner-custom-stay" min="5" max="720" step="5" value="60" aria-label="Custom stay in minutes"></span></label></div>
      <h3>Where are you heading?</h3><div id="planner-place-chips" class="planner-place-chips"></div><p id="planner-empty-places" class="planner-help">Save Home, Gym or Shops to build your day.</p>
      <ol id="planner-stops" class="planner-stops"></ol>
      <label class="planner-check"><input type="checkbox" id="planner-return" checked><span id="planner-return-label">Return home after my last stop</span></label>
      <button type="button" id="planner-build" class="planner-primary">Plan my day</button>
      <div id="planner-results" class="planner-results" hidden></div>
      <div id="planner-reminder-actions" class="planner-actions" hidden><button type="button" id="planner-download">Download phone calendar reminders</button><button type="button" id="planner-google-preview">Add travel to Google Calendar</button><button type="button" id="planner-alerts">Enable alerts while this page is open</button></div>
      <p class="planner-help">Trips use the timetable. Phone reminders depend on calendar sync and notification settings.</p>
    </section>
    <section id="planner-places" class="planner-section" hidden>
      <h3>Your regular places</h3><p class="planner-help">Saved on this device. Add the entrance you normally use.</p><div id="planner-saved-list"></div>
      <form id="planner-place-form"><label>Place name<input id="saved-place-name" maxlength="60" placeholder="Home, Gym, Shops…" required></label><label>Address<input id="saved-place-address" maxlength="160" placeholder="Search a Perth address or place" autocomplete="off"></label><div class="planner-actions"><button type="button" id="saved-place-search">Search address</button><button type="button" id="saved-place-map">Use map centre</button></div><div id="saved-place-results" class="planner-search-results"></div><p id="saved-place-selected" class="planner-help"></p><label>Usual stay <span>(minutes · saved with this place)</span><input type="number" id="saved-place-stay" min="5" max="720" step="5" value="60" required></label><button type="submit" id="saved-place-save" class="planner-primary" disabled>Save place</button></form>
    </section>
    <section id="planner-calendar" class="planner-section" hidden>
      <h3>Your events, your choice</h3><p class="planner-help">Select an event to plan its travel. Nothing is planned or added automatically.</p><p id="calendar-state" role="status"></p><div class="planner-actions"><button type="button" id="calendar-connect">Connect Google Calendar</button><button type="button" id="calendar-disconnect" hidden>Disconnect</button></div>
      <div id="calendar-browser" hidden><label>Calendar day <span>(Perth time)</span><input type="date" id="calendar-date"></label><button type="button" id="calendar-load">Load events</button><div id="calendar-events"></div></div>
      <div id="calendar-event-choice" hidden><h3 id="calendar-event-title"></h3><p id="calendar-event-time" class="planner-help"></p><label>Event entrance / address<input id="calendar-event-address" maxlength="160" autocomplete="off"></label><button type="button" id="calendar-event-search">Find event location</button><div id="calendar-event-results" class="planner-search-results"></div><p id="calendar-event-place" class="planner-help"></p><label class="planner-check"><input id="calendar-event-consent" type="checkbox"> Plan public transport for this selected event</label><button type="button" id="calendar-event-add" class="planner-primary" disabled>Add this event to my day</button></div>
    </section>
    <section id="planner-reminder-preview" class="planner-section" hidden><h3>Review your travel reminders</h3><p class="planner-help">These travel blocks go into a separate Nextstop Trips calendar. Your appointments stay as they are. Reminders are set for ten minutes before leaving and at departure.</p><div id="planner-reminder-list"></div><label class="planner-check"><input type="checkbox" id="planner-reminder-consent"> I agree to add these selected travel reminders to Google Calendar</label><button type="button" id="planner-reminder-save" class="planner-primary" disabled>Add confirmed reminders</button><button type="button" id="planner-reminder-back">Back to my day</button></section>
  </dialog>
  <dialog id="planner-stay" class="planner-stay" aria-labelledby="planner-stay-title"><form id="planner-stay-form"><h2 id="planner-stay-title">How long will you stay?</h2><label>Stay for <span>(minutes)</span><input id="planner-stay-minutes" type="number" min="5" max="720" step="5" value="60" required></label><div class="planner-actions"><button type="button" data-stay="30">30 min</button><button type="button" data-stay="60">1 hour</button><button type="button" data-stay="120">2 hours</button></div><label class="planner-check"><input type="checkbox" id="planner-stay-remember"><span id="planner-stay-remember-label">Remember this stay for this place</span></label><p id="planner-stay-error" class="planner-message is-error" role="alert" hidden></p><div class="planner-actions"><button type="button" id="planner-stay-cancel">Cancel</button><button type="submit" id="planner-stay-save" class="planner-primary">Add to my day</button></div></form></dialog>
</body>
</html>

(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const make = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const status = $('trace-status');
  if (!window.L) { status.textContent = 'The map could not load. Reload the page to try again.'; return; }

  const map = L.map('trace-map', { center: [-31.9505, 115.8586], zoom: 14, maxZoom: 19, minZoom: 8 });
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
  }).addTo(map);
  map.createPane('traceChosen').style.zIndex = 450;
  const endpointLayer = L.layerGroup().addTo(map);
  const drawing = L.layerGroup().addTo(map);
  const log = $('trace-events');
  const colors = ['#5542ae', '#006c94', '#80568a', '#097b92', '#6258ad', '#387088', '#955889', '#214f94'];
  const rejects = ['#af4c28', '#ad3863', '#ad6813', '#973b3e', '#98532f', '#913e77'];
  const green = '#147447';
  const clock = new Intl.DateTimeFormat('en-AU', { timeZone: 'Australia/Perth', hour: 'numeric', minute: '2-digit', hour12: true });
  const time = value => value && Number.isFinite(Date.parse(value)) ? clock.format(new Date(value)) : '—';
  const label = point => point?.name || (point && Number.isFinite(point.lat) ? `${point.lat.toFixed(4)}, ${point.lon.toFixed(4)}` : 'point');
  const location = point => [point.lat, point.lon];
  const duration = seconds => seconds < 60 ? `${seconds} sec` : `${Math.round(seconds / 60)} min`;
  const state = { from: null, to: null, pick: 'from', request: null, paths: new Map(), stops: [], sample: null,
    focus: null, view: 'follow', current: null, lastRejected: null, complete: false, selected: null, alternate: null,
    selectedWalks: new Set(), drawFrame: 0, autoFit: true, fitting: false };

  function updateControls() {
    $('pick-start').setAttribute('aria-pressed', String(state.pick === 'from'));
    $('pick-finish').setAttribute('aria-pressed', String(state.pick === 'to'));
    $('start-coordinate').textContent = state.from ? label(state.from) : 'Pick a point';
    $('finish-coordinate').textContent = state.to ? label(state.to) : 'Pick a point';
    $('use-centre').disabled = !state.pick;
    $('stop-trace').hidden = !state.request;
    $('retry-trace').hidden = Boolean(state.pick || state.request || !state.from || !state.to);
    $('clear-trace').disabled = !state.from && !state.to;
    $('trace-view').disabled = !state.paths.size && !state.request;
    $('back-to-view').hidden = !state.focus;
    $('trace-map-hint').textContent = state.focus ? 'Showing this step at its mapped location.'
      : state.view !== 'follow' ? 'Close paths are spread apart. Select a step for its exact position.'
        : state.paths.has('result') ? 'Showing the chosen journey.'
          : state.complete ? 'Select a search step to inspect it on the map.' : 'The map follows the current step.';
    $('trace-map').classList.toggle('is-picking', Boolean(state.pick));
  }

  function updateEndpoints() {
    endpointLayer.clearLayers();
    for (const [which, point] of [['start', state.from], ['finish', state.to]]) {
      if (!point) continue;
      const badge = L.divIcon({ className: `point-pin ${which}-letter`, html: which === 'start' ? 'A' : 'B', iconSize: [28, 28], iconAnchor: [14, 14] });
      L.marker(location(point), { icon: badge, title: which === 'start' ? 'Starting point' : 'Destination', interactive: false }).addTo(endpointLayer);
    }
  }

  function pathColor(path) {
    if (path.state === 'chosen' || path.state === 'used') return green;
    if (path.state === 'rejected') return rejects[path.lane % rejects.length];
    return colors[path.lane % colors.length];
  }

  function shiftedLine(geometry, pixels) {
    if (!pixels) return geometry;
    const zoom = map.getZoom();
    const points = L.LineUtil.simplify(geometry.map(point => map.project(point, zoom)), 2);
    const first = points[0], end = points.at(-1);
    const direction = first.x < end.x || (first.x === end.x && first.y <= end.y) ? 1 : -1;
    return points.map((point, index) => {
      const before = points[Math.max(0, index - 1)], after = points[Math.min(points.length - 1, index + 1)];
      const dx = after.x - before.x, dy = after.y - before.y, length = Math.hypot(dx, dy) || 1;
      return map.unproject(point.add([-dy * pixels * direction / length, dx * pixels * direction / length]), zoom);
    });
  }

  function visiblePaths() {
    const selected = state.paths.has('result') ? 'result' : null;
    if (state.focus) {
      const key = state.focus.path === state.selected && selected ? selected : state.focus.path;
      return key && state.paths.has(key) ? [[key, state.paths.get(key)]] : [];
    }
    if (state.view === 'follow') {
      const key = selected || state.current;
      return key && state.paths.has(key) ? [[key, state.paths.get(key)]] : [];
    }
    if (state.view === 'walks') return [...state.paths].filter(([key, path]) => key.startsWith('walk:') && !path.skipped);
    return [...state.paths].filter(([key, path]) => key !== state.selected && path.state !== 'used' && !path.skipped);
  }

  function draw() {
    state.drawFrame = 0;
    drawing.clearLayers();
    const paths = visiblePaths();
    if (!state.focus && state.view === 'follow' && !state.current && !state.complete) {
      for (const stop of state.stops) {
        L.circleMarker(location(stop), { radius: stop.shortlisted ? 5 : 3, color: stop.side === 'start' ? '#245a85' : '#6c3e90',
          weight: 1.5, fillOpacity: stop.shortlisted ? .53 : .18 }).bindTooltip(label(stop)).addTo(drawing);
      }
    }
    const combined = !state.focus && paths.length > 1;
    const spacing = Math.min(5, 12 / Math.ceil(paths.length / 2));
    for (const [index, [key, path]] of paths.entries()) {
      const color = pathColor(path);
      const lane = index % 2 ? -(index + 1) / 2 : index / 2 + 1;
      const offset = combined ? lane * spacing : 0;
      const segments = path.segments || [];
      for (const segment of segments) {
        if (!segment.geometry || segment.geometry.length < 2) continue;
        if (key === 'result') {
          L.polyline(segment.geometry, { pane: 'traceChosen', color: '#fff', weight: 8, opacity: .93, interactive: false }).addTo(drawing);
          L.polyline(segment.geometry, { pane: 'traceChosen', color, weight: 5, opacity: .98,
            dashArray: segment.access ? '3 6' : null, interactive: false }).addTo(drawing);
        } else L.polyline(shiftedLine(segment.geometry, offset), { color, weight: combined ? 2.5 : 4, opacity: combined ? .62 : .94,
          dashArray: segment.mode === 'walk' ? '5 5' : null, interactive: false }).addTo(drawing);
      }
      if (segments.every(segment => !segment.geometry?.length) && path.points) {
        for (const point of path.points) {
          L.circleMarker(location(point), { color, radius: 7 + Math.abs(offset) / 2, weight: 2, fillOpacity: .1,
            dashArray: path.state === 'rejected' ? '4 4' : null, interactive: false }).addTo(drawing);
        }
      }
    }
    const sample = state.focus?.point || (!state.focus && state.view === 'follow' && !state.current ? state.sample : null);
    if (sample) L.circleMarker(location(sample), { radius: 10, color: '#284d42', fillOpacity: .13, weight: 2 }).bindTooltip(label(sample)).addTo(drawing);
  }

  function queueDraw() {
    if (!state.drawFrame) state.drawFrame = requestAnimationFrame(draw);
  }

  function fit(points, zoom = 16) {
    if (!points.length) return;
    state.fitting = true;
    map.fitBounds(L.latLngBounds(points), { padding: [35, 35], maxZoom: zoom, animate: false });
    state.fitting = false;
  }

  function fitVisiblePaths(force = false) {
    const points = [state.from, state.to].filter(Boolean).map(location);
    for (const [, path] of visiblePaths()) {
      for (const point of path.points || []) points.push(location(point));
      for (const leg of path.segments || []) for (const point of leg.geometry || []) points.push(point);
    }
    if (force || (points.length && !map.getBounds().pad(-.04).contains(L.latLngBounds(points)))) fit(points);
  }

  function inspectPath(key) {
    const path = state.paths.get(key === state.selected && state.paths.has('result') ? 'result' : key);
    if (!path) return;
    state.focus = { path: key };
    const points = (path.segments || []).flatMap(segment => segment.geometry || []);
    fit(points.length ? points : (path.points || []).map(location));
    updateFocus();
  }

  function updateFocus() {
    for (const button of log.querySelectorAll('[data-path]')) button.setAttribute('aria-pressed', String(state.focus?.path === button.dataset.path));
    updateControls();
    queueDraw();
  }

  function inspectPoint(point) {
    state.focus = { point };
    fit([location(point)], 17);
    updateFocus();
  }

  function row(event, title, description, { path, point, details, color } = {}) {
    const atBottom = log.scrollHeight - log.scrollTop - log.clientHeight < 38;
    const item = make('li', 'trace-event');
    if (color) item.style.setProperty('--event-colour', color);
    const stamp = Number.isFinite(event.elapsedMs) ? `${(event.elapsedMs / 1000).toFixed(1)}s` : '';
    item.append(make('span', 'event-time', stamp));
    const content = make('div', 'event-content');
    content.append(make('strong', 'event-title', title));
    if (description) content.append(make('p', 'event-detail', description));
    if (path || point) {
      const button = make('button', 'event-map', 'Show on map');
      button.type = 'button';
      if (path) { button.dataset.path = path; button.setAttribute('aria-pressed', String(state.focus?.path === path)); }
      button.addEventListener('click', () => path ? inspectPath(path) : inspectPoint(point));
      content.append(button);
    }
    if (details) content.append(details);
    item.append(content); log.append(item);
    if (atBottom) log.scrollTop = log.scrollHeight;
  }

  function detailsList(title, children) {
    const details = make('details');
    details.append(make('summary', '', title));
    const list = make('ul', 'step-details');
    list.append(...children);
    details.append(list);
    return details;
  }

  function rememberPath(key, patch) {
    const path = state.paths.get(key) || { lane: state.paths.size, state: 'candidate' };
    Object.assign(path, patch);
    state.paths.set(key, path);
    if (!state.focus && state.autoFit && (patch.segments || patch.state === 'rejected')) fitVisiblePaths();
    queueDraw();
    return path;
  }

  function recordStops(event) {
    state.stops = [['start', event.origins, event.startCount], ['destination', event.destinations, event.endCount]]
      .flatMap(([side, points, count]) => points.map((point, index) => ({ ...point, side, shortlisted: index < count })));
    const details = detailsList('Show stop list', state.stops.map(stop => {
      const item = make('li'), button = make('button', 'stop-link', `${stop.side === 'start' ? 'Start' : 'Destination'} · ${label(stop)} · ${duration(stop.walk)} walk`);
      button.type = 'button';
      if (!stop.shortlisted) button.append(document.createTextNode(' · wider search'));
      button.addEventListener('click', () => inspectPoint(stop)); item.append(button); return item;
    }));
    row(event, 'Found nearby stops', `${event.startCount} start and ${event.endCount} destination stops in the first scan of this pass. ${state.stops.length} eligible stops within 2 km.`, { details });
    queueDraw();
  }

  function journeyLegs(legs) {
    return detailsList('Show journey legs', legs.map(leg => make('li', '', `${leg.mode === 'walk' ? 'Walk' : `${leg.mode} ${leg.route || leg.routeName || ''}`} · ${label(leg.from)} → ${label(leg.to)} · ${time(leg.departure)}–${time(leg.arrival)}`)));
  }

  function recordCandidate(event, title) {
    const candidate = event.candidate;
    if (!candidate) { row(event, title, 'No complete path found.'); return; }
    const key = `journey:${candidate.id}`;
    if (state.paths.get(key)?.state !== 'rejected') state.current = key;
    const path = rememberPath(key, candidate.segments ? { segments: candidate.segments, points: candidate.segments.flatMap(leg => [leg.from, leg.to]) } : {});
    row(event, title, `Arrives ${time(candidate.arrival)} · ${candidate.transfers} changes · ${candidate.walkMinutes} min estimated walking.`,
      { path: key, color: pathColor(path), details: candidate.segments && journeyLegs(candidate.segments) });
  }

  const failures = {
    'unverified-walk': 'A required walk could not be verified.', 'missed-boarding': 'Cannot reach the boarding stop in time.',
    'missed-transfer': 'Cannot make the transfer in time.', 'transfer-rule': 'The timetable rules prohibit this transfer.',
    timetable: 'The service timings are invalid.', preferences: 'The journey falls outside the travel options.',
    deadline: 'The journey arrives after the deadline.', empty: 'The journey has no usable legs.'
  };
  const walkingStages = { 'request-cache': 'Reused a walk from this request', 'public-stop-cache': 'Loaded a cached public-stop walk',
    'provider-queue': 'Waiting for the walking service', 'provider-request': 'Asked the pedestrian router for a path', 'provider-verify': 'Checking the returned path and access points' };
  const walkingLimits = { 'lookup-limit': 'Walking check limit reached.', 'search-time': 'Total search time limit reached.',
    'walking-time': 'Time limit for walking checks reached.' };

  function timingShortfall(event) {
    const seconds = Math.round((Date.parse(event.ready) - Date.parse(event.departure)) / 1000);
    if (!(seconds > 0)) return '';
    const minutes = Math.floor(seconds / 60), remainder = seconds % 60;
    const late = [minutes && `${minutes} min`, remainder && `${remainder} sec`].filter(Boolean).join(' ');
    return ` Needed ${late} more${event.point ? ` at ${label(event.point)}` : ''}. Departs ${time(event.departure)}.`;
  }

  function recordWalk(event) {
    const key = `walk:${event.id}`;
    if (event.type !== 'walk-skipped') state.current = key;
    const path = rememberPath(key, { points: [event.from, event.to] });
    const route = `${label(event.from)} → ${label(event.to)}`;
    const options = { path: key, color: pathColor(path) };
    if (event.type === 'walk-start') {
      path.skipped = false;
      status.textContent = `Checking walking attempt ${event.attempt}…`;
      row(event, `Walking attempt ${event.attempt}`, route, options);
    } else if (event.type === 'walk-provider') row(event, walkingStages[event.stage], route, options);
    else if (event.type === 'walk-result') {
      rememberPath(key, { state: 'verified', segments: [{ mode: 'walk', geometry: event.geometry }, ...event.accessConnectors.map(link => ({ mode: 'walk', geometry: link.geometry }))] });
      row(event, 'Walking path returned', `${route} · ${Math.round(event.distance)} m · ${duration(event.duration)}${event.accessOnly ? ' · approximate access link' : ''}.`, options);
    } else if (event.type === 'walk-failed') {
      rememberPath(key, { state: 'rejected' });
      const reason = event.reason === 'no_segment' ? 'An endpoint is away from a mapped footpath.' : event.reason === 'no_route' ? 'No connected path was returned.' : 'The walking service could not verify a path.';
      row(event, 'Walking attempt failed', `${route} · ${reason}`, { path: key, color: pathColor(path) });
    } else if (event.type === 'walk-reused') row(event, event.failed ? 'Previous failed lookup skipped' : 'Verified walk reused', route, options);
    else {
      path.skipped = event.reason || 'lookup-limit';
      row(event, 'Walking check skipped', `${route} · ${walkingLimits[path.skipped]}`, options);
    }
  }

  function record(event) {
    if (event.type.startsWith('walk-')) { recordWalk(event); return; }
    switch (event.type) {
      case 'search': row(event, 'Started journey search', `${time(event.time)} Perth time · ${event.modes.join(', ') || 'walking'}.`); break;
      case 'demo': row(event, 'Using the demo timetable', 'The timetable database is unavailable.'); break;
      case 'round':
        state.current = null;
        row(event, `Planning pass ${event.round}`, event.wide ? 'Checking the wider stop list.' : 'Starting with the closest stops.'); queueDraw(); break;
      case 'stops': recordStops(event); break;
      case 'direct-start': status.textContent = 'Checking direct services…'; row(event, 'Checking direct services', 'Looking for trips that serve both ends without a transfer.'); break;
      case 'direct-count': row(event, 'Direct services checked', `${event.examined.toLocaleString()} boarding and alighting pairs · ${event.feasible.toLocaleString()} feasible with the current walk times.`); break;
      case 'direct-result': recordCandidate(event, 'Direct search result'); break;
      case 'scan-start':
        state.current = null; state.sample = null; queueDraw();
        status.textContent = event.direction === 'reverse' ? 'Checking connections from the arrival deadline…' : 'Checking timetable connections…';
        row(event, event.alternate ? 'Searching for an alternative' : 'Scanning timetable connections', `${event.direction === 'reverse' ? 'Backward from the arrival deadline' : 'Forward in departure order'} · ${event.startCount} start stops · ${event.endCount} destination stops.`); break;
      case 'scan-progress':
      case 'scan-count':
        state.sample = event.point || null;
        row(event, event.type === 'scan-count' ? 'Connection scan finished' : 'Connection scan in progress', `${event.examined.toLocaleString()} scheduled hops checked · ${event.reachable.toLocaleString()} reachable.`, { point: event.point }); queueDraw(); break;
      case 'improved':
        state.sample = event.point;
        row(event, event.direction === 'forward' ? 'Earlier arrival found' : 'Later start found', `${label(event.point)} · ${time(event.time)}.`, { point: event.point }); queueDraw(); break;
      case 'scan-result': recordCandidate(event, 'Connection search result'); break;
      case 'widen':
        state.stops.forEach(stop => { stop.shortlisted = true; }); queueDraw();
        row(event, 'Expanded the stop search', `${event.startCount} start stops · ${event.endCount} destination stops.`); break;
      case 'candidate': recordCandidate(event, 'Candidate sent for walking checks'); break;
      case 'skip-same-stop': row(event, 'No walking lookup needed', 'Both endpoints are at the same location.', { point: event.point }); break;
      case 'budget': row(event, 'Reached the search budget', 'Finishing with the work already completed.'); break;
      case 'retry': row(event, 'Running another planning pass', event.reason === 'widen' ? 'Checking farther stops for a feasible or simpler journey.' : 'Using the verified walk times to check the timetable again.'); break;
      case 'no-candidates': row(event, 'No candidate paths in this pass'); break;
      case 'refinement-finished': row(event, 'Walking refinement finished', event.reason === 'unchanged' ? 'The walk times confirmed the timetable plan.' : 'No new walks were checked in this pass.'); break;
      case 'verify-start': status.textContent = 'Checking which journeys are feasible…'; row(event, 'Verifying the final journeys', `${event.candidates} candidate journeys to check.`); break;
      case 'candidate-rejected': {
        const key = `journey:${event.id}`;
        if (event.reason !== 'unverified-walk' || !state.lastRejected) state.lastRejected = key;
        state.current = key;
        const path = rememberPath(key, { state: 'rejected' });
        const walk = state.paths.get(`walk:${event.walkId}`);
        const reason = walk?.skipped ? `A required walk was skipped. ${walkingLimits[walk.skipped]}` : failures[event.reason];
        row(event, 'Candidate rejected', `${reason || 'This journey did not pass verification.'}${timingShortfall(event)}${event.early ? ' Later walks were skipped for this candidate.' : ''}`,
          { path: key, color: pathColor(path) }); break;
      }
      case 'candidate-verified': {
        const key = `journey:${event.id}`;
        state.current = key;
        rememberPath(key, { state: 'verified' });
        row(event, 'Candidate verified', `Arrives ${time(event.arrival)}.`, { path: key }); break;
      }
      case 'selection':
        state.selected = event.chosen ? `journey:${event.chosen}` : null;
        state.alternate = event.alternate ? `journey:${event.alternate}` : null;
        state.selectedWalks = new Set(event.walkIds.map(id => `walk:${id}`));
        row(event, 'Ranked the verified journeys', `${event.verified} feasible journeys · ${event.walkLookups} walking checks.`); break;
    }
  }

  function displayResult(result) {
    state.sample = null; state.complete = true;
    const elapsedMs = performance.now() - state.request.started;
    const chosen = result.journeys?.[0];
    if (!chosen) {
      state.current = state.lastRejected || state.current;
      status.textContent = 'Search finished without a verified journey.';
      const limited = [...state.paths.values()].find(path => path.skipped);
      const message = limited && !result.walkingIssue && result.message?.startsWith('A safe walking connection')
        ? `${walkingLimits[limited.skipped]} The remaining candidates still had unchecked walks.` : result.message;
      row({ elapsedMs }, 'No journey found', message || 'No feasible journey was found in the search window.');
      if (!state.focus && state.autoFit) fitVisiblePaths(true);
      queueDraw(); return;
    }
    for (const [key, path] of state.paths) if (state.selectedWalks.has(key)) path.state = 'used';
    const segments = chosen.legs.flatMap(leg => [leg, ...(leg.accessConnectors || []).map(link => ({ ...link, access: true }))]);
    const demo = result.mode === 'demo';
    rememberPath('result', { state: demo ? 'candidate' : 'chosen', segments });
    if (state.alternate && result.journeys[1]) rememberPath(state.alternate, { segments: result.journeys[1].legs });
    status.textContent = `${demo ? 'Demo journey' : 'Journey chosen'} · arrives ${time(chosen.arrival)}.`;
    row({ elapsedMs }, demo ? 'Illustrative journey' : 'Chosen journey', `${Math.round(chosen.duration / 60)} min · arrives ${time(chosen.arrival)}.`,
      { path: 'result', color: demo ? colors[0] : green, details: journeyLegs(chosen.legs) });
    if (!state.focus && state.autoFit) fitVisiblePaths(true);
  }

  function abortSearch(message) {
    if (!state.request) return;
    state.request.controller.abort(); state.request = null;
    if (message) { status.textContent = message; row({}, message); }
    updateControls();
  }

  function clearTrace() {
    abortSearch();
    state.paths.clear(); state.stops = []; state.sample = null;
    state.focus = null; state.selected = null; state.alternate = null; state.selectedWalks.clear();
    state.current = null; state.lastRejected = null; state.complete = false;
    state.autoFit = true;
    log.replaceChildren();
    updateControls(); queueDraw();
  }

  function selectPoint(latlng) {
    if (!state.pick) return;
    if (latlng.lat < -33.5 || latlng.lat > -30.5 || latlng.lng < 114.5 || latlng.lng > 117.5) {
      status.textContent = 'Choose a point in the Perth region.'; return;
    }
    state[state.pick] = { lat: latlng.lat, lon: latlng.lng };
    updateEndpoints();
    if (state.from && state.to) {
      state.pick = null;
      fit([location(state.from), location(state.to)]);
      runSearch();
    } else {
      state.pick = state.from ? 'to' : 'from';
      status.textContent = state.from ? 'Tap the map to set your destination.' : 'Tap the map to set your starting point.';
    }
    updateControls();
  }

  async function runSearch() {
    clearTrace();
    const request = { controller: new AbortController(), started: performance.now() };
    state.request = request;
    status.textContent = 'Starting the journey search…';
    updateControls();
    const url = new URL('api.php', window.location.href);
    url.search = new URLSearchParams({ action: 'plan', stream: '1', trace: '1', from: location(state.from).join(','), to: location(state.to).join(',') });
    try {
      const response = await fetch(url, { signal: request.controller.signal, headers: { Accept: 'application/x-ndjson' } });
      if (!response.body || !response.headers.get('Content-Type')?.includes('application/x-ndjson')) throw new Error('Live search details are unavailable. Try again shortly.');
      const result = await window.NextstopSearchStream(response, { onTrace: event => { if (state.request === request) record(event); } });
      if (state.request === request) displayResult(result);
    } catch (error) {
      if (state.request === request && error.name !== 'AbortError') {
        status.textContent = error.message; row({}, 'Search paused', error.message);
      }
    } finally {
      if (state.request === request) { state.request = null; updateControls(); }
    }
  }

  for (const [id, point] of [['pick-start', 'from'], ['pick-finish', 'to']]) {
    $(id).addEventListener('click', () => {
      abortSearch(); state.pick = point; updateControls();
      status.textContent = point === 'from' ? 'Tap the map to set your starting point.' : 'Tap the map to set your destination.';
    });
  }
  $('use-centre').addEventListener('click', () => selectPoint(map.getCenter()));
  $('clear-trace').addEventListener('click', () => {
    state.from = null; state.to = null; state.pick = 'from'; clearTrace(); updateEndpoints();
    status.textContent = 'Tap the map to set your starting point.';
  });
  $('stop-trace').addEventListener('click', () => abortSearch('Search stopped.'));
  $('retry-trace').addEventListener('click', runSearch);
  function showView() {
    state.focus = null; state.autoFit = true;
    fitVisiblePaths(true); updateFocus();
  }
  $('trace-view').addEventListener('change', event => { state.view = event.target.value; showView(); });
  $('back-to-view').addEventListener('click', showView);
  map.on('click', event => selectPoint(event.latlng));
  map.on('dragstart zoomstart', () => { if (!state.fitting) state.autoFit = false; });
  map.on('zoomend', queueDraw);
  updateControls();
})();

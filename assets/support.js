/* Published Perth services for immediate needs. */
(() => {
  'use strict';
  const catalogUrl = document.currentScript.dataset.catalog;
  const $ = id => document.getElementById(id);
  const node = (tag, className, text) => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text) element.textContent = text;
    return element;
  };
  const categories = {
    food: 'Meals and groceries', showers: 'Showers', laundry: 'Laundry', toilets: 'Public toilets',
    water: 'Drinking water', essentials: 'Clothing and toiletries', charging: 'Charging and internet',
    phones: 'Public phones', lockers: 'Day lockers', rest: 'Indoor places to rest', health: 'Health care',
    relief: 'Vouchers and emergency relief', tonight: 'Help tonight', transport: 'Free transport', pets: 'Help with pets',
    crisis: 'Crisis helplines'
  };
  const symbols = {
    food: 'M3 3v5a3 3 0 0 0 6 0V3M6 3v18M17 3c-2 2-3 5-3 9h5M19 3v18',
    showers: 'M4 12V7a4 4 0 0 1 8 0v1m-4 5h8m-7 0v-1a3 3 0 0 1 6 0v1m-6 3-1 2m4-2v2m3-2 1 2m-7 2-1 1m4-1v1m3-1 1 1',
    laundry: 'M4 3h16v18H4zM4 7h16M8 5h.1M11 5h.1M16 5h.1M16 14a4 4 0 1 1-8 0 4 4 0 0 1 8 0Zm-8 0c3-2 5 2 8 0',
    toilets: 'M5 3h6v8H5zM5 11h14c0 4-2 7-6 7h-2l-1 3H7l1-4c-2-2-3-3-3-6z',
    water: 'M12 3c-3 5-7 8-7 12a7 7 0 1 0 14 0c0-4-4-7-7-12Zm-3 13a3 3 0 0 0 3 3',
    essentials: 'm8 4-5 3 2 5 3-1v9h8v-9l3 1 2-5-5-3a4 4 0 0 1-8 0Z',
    charging: 'M3 6h16v12H3zM19 10h2v4h-2m-7-6-3 5h4l-2 3',
    phones: 'm6 3 4 4-2 3a12 12 0 0 0 6 6l3-2 4 4-2 3C11 22 2 13 3 5l3-2Z',
    lockers: 'M5 4h14v16H5zM8 4v16m5-10h3m-2 0v4',
    rest: 'M4 12V7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v5m-14 6v2m12-2v2M4 12a2 2 0 0 1 3 1v2h10v-2a2 2 0 0 1 4 0v5H3v-5a2 2 0 0 1 1-1Z',
    health: 'M9 3h6v6h6v6h-6v6H9v-6H3V9h6Z',
    relief: 'M3 6h18v4a2 2 0 1 0 0 4v4H3v-4a2 2 0 1 0 0-4V6Zm9 2v2m0 4v2',
    tonight: 'M3 4v16m0-4h18v4M3 10h18v6M6 10V7h5v3m3 0a3 3 0 0 1 6 0',
    transport: 'M6 3h12a2 2 0 0 1 2 2v12H4V5a2 2 0 0 1 2-2ZM4 11h16M7 17v3m10-3v3M8 14h.1m8 0h.1',
    pets: 'M6 11a2 3 0 1 1-4 0 2 3 0 0 1 4 0Zm6-5a2 3 0 1 1-4 0 2 3 0 0 1 4 0Zm6 0a2 3 0 1 1-4 0 2 3 0 0 1 4 0Zm4 5a2 3 0 1 1-4 0 2 3 0 0 1 4 0ZM12 13c-3 0-6 3-6 5 0 4 4 2 6 2s6 2 6-2c0-2-3-5-6-5Z',
    crisis: 'M3 11a9 9 0 0 1 18 0m-18 0v5h4v-5H3Zm14 0v5h4v-5h-4Zm4 5c0 3-2 4-6 4h-3',
    web: 'M14 3h7v7m0-7-9 9m-2-8H4v16h16v-6',
    email: 'M3 6h18v12H3zM3 7l9 7 9-7',
    map: 'M12 21s6-5 6-11a6 6 0 1 0-12 0c0 6 6 11 6 11Zm2-11a2 2 0 1 1-4 0 2 2 0 0 1 4 0Z',
    chat: 'M4 4h16v12h-8l-6 4v-4H4Z',
    clock: 'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-5v5l3 2'
  };
  function icon(key) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const path = document.createElementNS(svg.namespaceURI, 'path');
    path.setAttribute('d', symbols[key]);
    svg.append(path);
    return svg;
  }
  const shared = new Set(['showers', 'toilets', 'phones']);
  const timeModes = new Set(['any', 'open', 'soon', 'closed']);
  const statusLabel = { open: 'Open by published hours', soon: 'Opens soon', call: 'Call first', closed: 'Closed by published hours' };
  const statusOrder = { open: 0, soon: 1, call: 2, closed: 3 };
  const dayNumbers = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 };
  const perthClock = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Australia/Perth', year: 'numeric', month: '2-digit', day: '2-digit',
    weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
  });
  const perthHours = new Intl.DateTimeFormat('en-AU', { timeZone: 'Australia/Perth', hour: 'numeric', minute: '2-digit' });

  function perthTime(date) {
    const parts = Object.fromEntries(perthClock.formatToParts(date).map(part => [part.type, part.value]));
    const local = [parts.year, parts.month, parts.day].join('-');
    const midnight = Date.parse(`${local}T00:00:00+08:00`);
    const dayAfter = offset => new Date(midnight + (offset + .5) * 86400000).toISOString().slice(0, 10);
    return { day: dayNumbers[parts.weekday], minute: (date.getTime() - midnight) / 60000,
      date: local, midnight, yesterday: dayAfter(-1), tomorrow: dayAfter(1) };
  }

  function schedule(offer, date, holidays) {
    if (offer.closedDates?.includes(date)) return [];
    if (offer.dates?.[date]) return offer.dates[date];
    if (holidays.has(date) && offer.holidays !== 'open') return offer.holidays === 'closed' ? [] : null;
    if (offer.confirmDates && date >= offer.confirmDates[0] && date <= offer.confirmDates[1]) return null;
    return offer.months?.[date.slice(5, 7)] || offer.slots;
  }

  function opening(offer, now, holidays) {
    const slots = schedule(offer, now.date, holidays);
    if (!slots) return { state: 'call' };
    const { day, minute } = now;
    const lastDay = day === 1 ? 7 : day - 1;
    const lastSlots = schedule(offer, now.yesterday, holidays) || [];
    const available = slots.some(([days, start, end]) => days.includes(day) && minute >= start && (end < start || minute < end))
      || (slots.length > 0 && lastSlots.some(([days, start, end]) => days.includes(lastDay) && end < start && minute < end));
    if (available) return { state: 'open' };
    const nextDay = day === 7 ? 1 : day + 1;
    const tomorrow = minute >= 1380 ? schedule(offer, now.tomorrow, holidays) || [] : [];
    const starts = [...slots.filter(([days, start]) => days.includes(day) && start > minute).map(([, start]) => start),
      ...tomorrow.filter(([days]) => days.includes(nextDay)).map(([, start]) => 1440 + start)];
    const next = Math.min(...starts);
    return next <= minute + 60 ? { state: 'soon', opensAt: now.midnight + next * 60000 } : { state: 'closed' };
  }

  function matchesTime(entry, mode) {
    return mode === 'any' || entry.state === mode || (mode === 'closed' && entry.state === 'soon');
  }

  function contact(key, href, label, text) {
    const element = node('a', `support-contact${key === 'phones' ? ' support-call-button' : ''}${text ? '' : ' support-icon-button'}`);
    element.setAttribute('href', href);
    element.setAttribute('aria-label', label);
    element.title = label;
    element.append(icon(key));
    if (text) element.append(node('span', '', text));
    if (href.startsWith('https:')) { element.target = '_blank'; element.rel = 'noopener noreferrer'; }
    return element;
  }

  function callNumber(phone, href) {
    return contact('phones', href || `tel:${phone.replace(/[^0-9+]/g, '')}`, `Call ${phone}`, 'Call');
  }

  function action(text, run, symbol) {
    const button = node('button', 'support-action');
    button.type = 'button';
    if (symbol) button.append(icon(symbol));
    button.append(node('span', '', text));
    button.addEventListener('click', run);
    return button;
  }

  function init(app) {
    const dialog = $('support-dialog'), results = $('support-results'), status = $('support-status');
    const timeField = $('support-hours-filter');
    const fields = new Map(), groups = L.layerGroup().addTo(app.map), markers = new Map();
    let catalog = null, loading = null, error = false, frame = 0, shown = [];
    const active = key => shared.has(key) ? app.layerEnabled(key) : app.preferences[key] === true;
    const checked = () => Object.keys(categories).filter(active);
    const timeFilter = () => timeModes.has(app.preferences.hours) ? app.preferences.hours : app.preferences.openOnly ? 'open' : 'any';
    const publicMatches = key => timeFilter() === 'any' || (timeFilter() === 'open' && key === 'toilets');
    const calls = [
      { key: 'toilets', text: 'Toilets appear on the map with hours and contact details when published.', source: 'https://toiletmap.gov.au/' },
      { key: 'phones', text: 'Standard Australian calls are free from Telstra payphones.', source: 'https://www.telstra.com.au/consumer-advice/payphones', phone: '1800 011 433' }
    ];

    function load() {
      if (catalog || loading) return;
      error = false;
      loading = fetch(catalogUrl).then(response => {
        if (!response.ok) throw new Error('Service directory unavailable');
        return response.json();
      }).then(data => {
        if (!Array.isArray(data.sites) || !Array.isArray(data.holidays)) throw new Error('Unexpected service directory');
        catalog = { ...data, holidays: new Set(data.holidays) };
      }).catch(() => { error = true; }).finally(() => {
        loading = null;
        refresh();
      });
    }

    function pinFor({ category, state }) {
      const symbol = node('span', 'support-pin-symbol');
      symbol.append(icon(category));
      const offset = category === 'water' && active('toilets') && publicMatches('toilets') ? [6, 34] : [22, 35];
      return L.divIcon({ html: symbol, className: `support-marker support-${state}`, iconSize: [44, 40], iconAnchor: offset });
    }

    function sharedShower(site) {
      return active('showers') && timeFilter() === 'any' && site.showerName && app.showerMarker(site.showerName);
    }

    function visible(now) {
      if (!catalog) return [];
      return catalog.sites.flatMap(original => {
        const place = original.locations?.[now.date];
        const site = place ? { ...original, ...place } : original;
        const offers = site.offers.filter(offer => offer.types.some(active)).map(offer => ({ offer, ...opening(offer, now, catalog.holidays) }))
          .filter(entry => matchesTime(entry, timeFilter()))
          .sort((a, b) => statusOrder[a.state] - statusOrder[b.state] || (a.opensAt || 0) - (b.opensAt || 0));
        if (!offers.length) return [];
        const primary = offers[0];
        return [{ site, offers, state: primary.state, opensAt: primary.opensAt, category: primary.offer.types.find(active) }];
      });
    }

    function offerDetails(offers) {
      const list = node('ul', 'support-offers');
      for (const { offer, state, opensAt } of offers) {
        const item = node('li', 'support-offer');
        const label = offer.title || offer.types.filter(active).map(key => categories[key]).join(' · ');
        const timing = opensAt ? `Opens at ${perthHours.format(opensAt)}` : statusLabel[state];
        const contactFirst = offer.callFirst && state !== 'call' ? ' · Call first' : '';
        item.append(node('strong', '', label), node('span', `support-hours support-${state}`, `${timing}${contactFirst} · ${offer.hours}`));
        if (offer.access) item.append(node('small', '', offer.access));
        if (offer.phone || offer.source) {
          const actions = node('div', 'support-actions support-offer-actions');
          if (offer.phone) actions.append(callNumber(offer.phone, offer.phoneHref));
          if (offer.source) actions.append(contact('web', offer.source, `Website for ${label}`));
          item.append(actions);
        }
        list.append(item);
      }
      return list;
    }

    function cardHeading(name, address, category, popup = false) {
      const header = node('div', 'support-card-heading');
      const badge = node('span', `support-category-icon support-category-${category}`);
      badge.setAttribute('role', 'img');
      badge.setAttribute('aria-label', categories[category]);
      badge.append(icon(category));
      const text = node('div');
      text.append(node(popup ? 'strong' : 'h3', 'support-name', name));
      if (address) text.append(node('p', 'support-address', address));
      header.append(badge, text);
      return header;
    }

    function details(record, popup = false) {
      const { site, offers, category } = record;
      const card = node(popup ? 'div' : 'article', popup ? 'support-card support-popup' : 'support-card');
      card.append(cardHeading(site.name, site.address, category, popup), offerDetails(offers));
      const actions = node('div', 'support-actions');
      if (site.phone) actions.append(callNumber(site.phone, site.phoneHref));
      if (site.sms) actions.append(contact('chat', site.smsHref, `Text ${site.sms}`, 'Text'));
      if (site.chat) actions.append(contact('chat', site.chat, `Chat with ${site.name}`, 'Chat'));
      if (site.email) actions.append(contact('email', `mailto:${site.email}`, `Email ${site.name}`));
      actions.append(contact('web', site.source, `Website for ${site.name}`));
      if (site.point) {
        actions.append(popup
          ? action('Plan a trip here', () => app.plan({ lat: site.point[0], lon: site.point[1], name: site.name }), 'map')
          : action('Show on map', () => {
            const shower = sharedShower(site);
            const marker = shower || markers.get(site.id)?.marker;
            if (!marker) return;
            dialog.close();
            app.showPoint(site.point, marker, shower ? () => details(record, true) : null);
          }, 'map'));
      }
      card.append(actions);
      return card;
    }

    function drawMarkers() {
      const retained = new Set();
      for (const record of shown) {
        const { site, state } = record;
        if (!site.point || sharedShower(site)) continue;
        retained.add(site.id);
        const key = JSON.stringify([state, site.point, record.offers.map(entry => [entry.offer.types.filter(active), entry.state, entry.opensAt]), active('toilets')]);
        const saved = markers.get(site.id);
        if (saved?.key === key) continue;
        if (saved) groups.removeLayer(saved.marker);
        const marker = L.marker(site.point, { icon: pinFor(record), pane: 'supportPins', title: site.name,
          alt: `${site.name} · ${categories[record.category]} · ${statusLabel[state]}`, bubblingMouseEvents: false })
          .bindPopup(() => details(record, true), app.popupOptions()).addTo(groups);
        markers.set(site.id, { marker, key });
      }
      for (const [id, { marker }] of markers) {
        if (retained.has(id)) continue;
        groups.removeLayer(marker);
        markers.delete(id);
      }
    }

    function render() {
      frame = 0;
      for (const [key, input] of fields) input.checked = active(key);
      for (const input of timeField.querySelectorAll('input')) input.checked = input.value === timeFilter();
      $('support-emergency').hidden = !active('crisis');
      const enabled = checked();
      const centre = app.map.getCenter();
      const distance = point => point ? app.map.distance(centre, point) : Infinity;
      const isCrisis = record => record.category === 'crisis';
      shown = visible(perthTime(new Date())).sort((a, b) => Number(isCrisis(b)) - Number(isCrisis(a))
        || statusOrder[a.state] - statusOrder[b.state] || (a.opensAt || 0) - (b.opensAt || 0)
        || distance(a.site.point) - distance(b.site.point));
      drawMarkers();
      $('map-support').classList.toggle('support-enabled', enabled.length > 0);
      if (!dialog.open) return;
      const previousFocus = results.contains(document.activeElement) ? document.activeElement : null;
      const publicCards = calls.filter(item => active(item.key) && publicMatches(item.key));
      const withheld = enabled.filter(key => ['phones', 'toilets'].includes(key) && !publicMatches(key));
      const summary = !enabled.length ? 'Select a service.' : error ? 'Service details couldn’t load.'
        : loading ? 'Loading services…' : shown.length ? `${shown.length} services and contacts listed`
          : publicCards.length ? 'See the map for public facilities.'
            : 'No services match these filters.';
      if (status.textContent !== summary) status.textContent = summary;
      // Keep keyboard and touch targets in place when no result has changed.
      const signature = JSON.stringify([enabled, timeFilter(), error, shown.map(record =>
        [record.site.id, record.site.address, record.offers.map(entry => [entry.offer.types, entry.state, entry.opensAt])])]);
      if (results.dataset.signature === signature) return;
      results.dataset.signature = signature;
      results.replaceChildren();
      if (withheld.length) results.append(node('p', 'support-note', `${withheld.map(key => categories[key]).join(' and ')} have limited opening data. Choose Any time to see these map layers.`));
      for (const item of publicCards) {
        const card = node('article', 'support-card support-public');
        card.append(cardHeading(categories[item.key], '', item.key), node('p', '', item.text));
        const actions = node('div', 'support-actions');
        if (item.phone) actions.append(callNumber(item.phone));
        actions.append(contact('web', item.source, `Official map for ${categories[item.key]}`));
        card.append(actions);
        results.append(card);
      }
      for (const record of shown) results.append(details(record));
      if (error) results.append(action('Retry service details', () => { load(); refresh(); }));
      if (previousFocus && !results.contains(previousFocus)) $('support-map').focus({ preventScroll: true });
    }

    function refresh() {
      if (!catalog && !loading && !error && active('showers')) load();
      if (!frame) frame = requestAnimationFrame(render);
    }

    for (const [key, label] of Object.entries(categories)) {
      const crisis = key === 'crisis';
      const input = crisis ? $('support-crisis') : node('input');
      const control = crisis ? input.parentElement : node('label', 'support-check');
      input.dataset.support = key;
      if (crisis) input.after(icon(key));
      else {
        input.type = 'checkbox';
        control.append(input, icon(key), node('span', '', label));
        $('support-filters').append(control);
      }
      fields.set(key, input);
      input.addEventListener('change', () => {
        if (shared.has(key)) app.setLayer(key, input.checked);
        else { app.preferences[key] = input.checked; app.save(); }
        if (input.checked && !catalog) load();
        refresh();
      });
    }

    $('map-support').addEventListener('click', () => {
      if (!dialog.open) dialog.showModal();
      load(); refresh();
    });
    timeField.addEventListener('change', event => {
      app.preferences.hours = event.target.value;
      delete app.preferences.openOnly;
      app.save();
      app.refreshLayers();
      refresh();
    });
    $('support-emergency').querySelector('a').prepend(icon('phones'));
    $('support-close').addEventListener('click', () => dialog.close());
    $('support-map').addEventListener('click', () => {
      dialog.close();
      const points = shown.filter(record => record.site.point)
        .map(({ site }) => ({ lat: site.point[0], lon: site.point[1] }));
      if (points.length) app.focusPoints(points);
      else if (active('toilets') && publicMatches('toilets')) app.focusPublic('toilets');
      else if (active('phones') && publicMatches('phones')) app.focusPublic('phones');
      else if (checked().length && !shown.length) app.empty();
    });
    if (checked().length) load();
    setInterval(() => {
      if (!document.hidden && checked().length && catalog) {
        refresh();
      }
    }, 60000);
    refresh();
    return {
      refresh,
      extraShowerDetails: name => {
        if (!catalog) return null;
        const record = shown.find(({ site }) => site.showerName === name);
        const offers = record?.offers.filter(({ offer }) => offer.types.some(key => key !== 'showers' && active(key)));
        return offers?.length ? offerDetails(offers) : null;
      },
      timeFilter,
      publicMatches,
      filterShowers: () => timeFilter() !== 'any',
      showerPoints: () => visible(perthTime(new Date())).filter(({ site, offers }) => site.point && offers.some(({ offer }) => offer.types.includes('showers')))
        .map(({ site }) => ({ lat: site.point[0], lon: site.point[1] })),
      openShower: name => {
        const { site } = shown.find(entry => entry.site.showerName === name) || {};
        const marker = site && markers.get(site.id)?.marker;
        if (marker) app.showPoint(site.point, marker);
        else app.empty();
      }
    };
  }

  window.NextstopSupport = { init };
})();

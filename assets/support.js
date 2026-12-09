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
    food: ['Meals and groceries', 'MEAL'],
    showers: ['Showers', 'SH'],
    laundry: ['Laundry', 'WASH'],
    toilets: ['Public toilets', 'WC'],
    water: ['Drinking water', 'H₂O'],
    essentials: ['Clothing and toiletries', 'KIT'],
    charging: ['Charging and internet', 'NET'],
    phones: ['Public phones', 'TEL'],
    lockers: ['Day lockers', 'BAG'],
    rest: ['Indoor places to rest', 'REST'],
    health: ['Health care', '+'],
    relief: ['Vouchers and emergency relief', 'AID'],
    tonight: ['Help tonight', 'BED'],
    transport: ['Free transport', 'BUS'],
    pets: ['Help with pets', 'PET']
  };
  const shared = new Set(['showers', 'toilets', 'phones']);
  const statusLabel = { open: 'Open by published hours', call: 'Call first', closed: 'Closed by published hours' };
  const dayNumbers = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 };
  const perthClock = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Australia/Perth', year: 'numeric', month: '2-digit', day: '2-digit',
    weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
  });

  function perthTime(date) {
    const parts = Object.fromEntries(perthClock.formatToParts(date).map(part => [part.type, part.value]));
    const previous = Object.fromEntries(perthClock.formatToParts(new Date(date.getTime() - 86400000)).map(part => [part.type, part.value]));
    return { day: dayNumbers[parts.weekday], minute: Number(parts.hour) * 60 + Number(parts.minute),
      date: [parts.year, parts.month, parts.day].join('-'), yesterday: [previous.year, previous.month, previous.day].join('-') };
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
    if (!slots) return 'call';
    const { day, minute } = now;
    const lastDay = day === 1 ? 7 : day - 1;
    const lastSlots = schedule(offer, now.yesterday, holidays) || [];
    const available = slots.some(([days, start, end]) => days.includes(day) && minute >= start && (end < start || minute < end))
      || (slots.length > 0 && lastSlots.some(([days, start, end]) => days.includes(lastDay) && end < start && minute < end));
    return available ? (offer.callFirst ? 'call' : 'open') : 'closed';
  }

  function link(text, href) {
    const element = node('a', '', text);
    element.href = href;
    if (href.startsWith('https:')) { element.target = '_blank'; element.rel = 'noopener noreferrer'; }
    return element;
  }

  function callNumber(phone, label = 'Call') {
    return link(`${label} ${phone}`, `tel:${phone.replace(/[^0-9+]/g, '')}`);
  }

  function action(text, run) {
    const button = node('button', 'support-action', text);
    button.type = 'button';
    button.addEventListener('click', run);
    return button;
  }

  function init(app) {
    const dialog = $('support-dialog'), results = $('support-results'), status = $('support-status');
    const fields = new Map(), groups = L.layerGroup().addTo(app.map), markers = new Map();
    let catalog = null, loading = null, error = false, frame = 0, shown = [];
    const active = key => shared.has(key) ? app.layerEnabled(key) : app.preferences[key] === true;
    const checked = () => Object.keys(categories).filter(active);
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

    function pinFor(record) {
      const { site, offers, state } = record;
      const primary = offers.find(entry => entry.state === state) || offers[0];
      const key = primary.offer.types.find(active);
      const symbol = node('span', 'support-pin-symbol', categories[key][1]);
      const offset = key === 'water' && active('toilets') ? [6, 34] : [22, 35];
      return L.divIcon({ html: symbol, className: `support-marker support-${state}`, iconSize: [44, 40], iconAnchor: offset });
    }

    function sharedShower(site) {
      return active('showers') && !app.preferences.openOnly && site.showerName && app.showerMarker(site.showerName);
    }

    function visible(now) {
      if (!catalog) return [];
      return catalog.sites.flatMap(original => {
        const place = original.locations?.[now.date];
        const site = place ? { ...original, ...place } : original;
        const offers = site.offers.filter(offer => offer.types.some(active)).map(offer => ({ offer, state: opening(offer, now, catalog.holidays) }))
          .filter(entry => !app.preferences.openOnly || !site.point || entry.state === 'open');
        if (!offers.length) return [];
        const state = ['open', 'call', 'closed'].find(value => offers.some(entry => entry.state === value));
        return [{ site, offers, state }];
      });
    }

    function offerDetails(offers) {
      const list = node('ul', 'support-offers');
      for (const { offer, state } of offers) {
        const item = node('li', 'support-offer');
        item.append(node('strong', '', offer.title || offer.types.map(key => categories[key][0]).join(' · ')),
          node('span', `support-hours support-${state}`, `${statusLabel[state]} · ${offer.hours}`));
        if (offer.access) item.append(node('small', '', offer.access));
        if (offer.phone) item.append(callNumber(offer.phone));
        if (offer.source) item.append(link('Check this service ↗', offer.source));
        list.append(item);
      }
      return list;
    }

    function details(record, popup = false) {
      const { site, offers } = record;
      const card = node(popup ? 'div' : 'article', popup ? 'support-card support-popup' : 'support-card');
      card.append(node(popup ? 'strong' : 'h3', 'support-name', site.name));
      if (site.address) card.append(node('p', 'support-address', site.address));
      card.append(offerDetails(offers));
      const actions = node('div', 'support-actions');
      if (site.phone) actions.append(callNumber(site.phone));
      if (site.email) actions.append(link('Email the service', `mailto:${site.email}`));
      if (!site.phone && !site.email && !offers.some(({ offer }) => offer.phone)) actions.append(node('small', '', 'Phone contact unavailable. See provider details.'));
      if (site.point) {
        actions.append(popup
          ? action('Plan a trip here', () => app.plan({ lat: site.point[0], lon: site.point[1], name: site.name }))
          : action('Show on map', () => {
            const marker = sharedShower(site) || markers.get(site.id)?.marker;
            if (!marker) return;
            dialog.close();
            app.showPoint(site.point, marker);
          }));
      }
      actions.append(link(site.point ? 'Provider details ↗' : 'Service details ↗', site.source));
      card.append(actions);
      return card;
    }

    function drawMarkers() {
      const retained = new Set();
      for (const record of shown) {
        const { site, state } = record;
        if (!site.point || sharedShower(site)) continue;
        retained.add(site.id);
        const key = JSON.stringify([state, site.point, record.offers.map(entry => [entry.offer.types.filter(active), entry.state]), active('toilets')]);
        const saved = markers.get(site.id);
        if (saved?.key === key) continue;
        if (saved) groups.removeLayer(saved.marker);
        const marker = L.marker(site.point, { icon: pinFor(record), pane: 'supportPins', title: site.name,
          alt: `${site.name} · ${statusLabel[state]}`, bubblingMouseEvents: false })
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
      $('support-open-only').checked = app.preferences.openOnly === true;
      const enabled = checked();
      const centre = app.map.getCenter();
      const distance = point => point ? app.map.distance(centre, point) : Infinity;
      const byStatus = { open: 0, call: 1, closed: 2 };
      shown = visible(perthTime(new Date())).sort((a, b) => byStatus[a.state] - byStatus[b.state]
        || distance(a.site.point) - distance(b.site.point));
      drawMarkers();
      $('map-support').classList.toggle('support-enabled', enabled.length > 0);
      if (!dialog.open) return;
      const previousFocus = results.contains(document.activeElement) ? document.activeElement : null;
      const summary = !enabled.length ? 'Select a service.' : error ? 'Service details couldn’t load.'
        : loading ? 'Loading services…' : shown.length ? `${shown.length} services and contacts listed`
          : enabled.some(key => key === 'phones' || key === 'toilets') ? 'See the map for public facilities.'
            : 'No services match these filters.';
      if (status.textContent !== summary) status.textContent = summary;
      // Keep keyboard and touch targets in place when no result has changed.
      const signature = JSON.stringify([enabled, error, shown.map(record =>
        [record.site.id, record.site.address, record.offers.map(entry => [entry.offer.types, entry.state])])]);
      if (results.dataset.signature === signature) return;
      results.dataset.signature = signature;
      results.replaceChildren();
      for (const item of calls.filter(item => active(item.key))) {
        const card = node('article', 'support-card support-public');
        card.append(node('h3', 'support-name', categories[item.key][0]), node('p', '', item.text));
        if (item.phone) card.append(callNumber(item.phone, 'Telstra enquiries'));
        card.append(link('Official map ↗', item.source));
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

    for (const [key, [label]] of Object.entries(categories)) {
      const control = node('label', 'support-check');
      const input = node('input');
      input.type = 'checkbox';
      input.dataset.support = key;
      control.append(input, node('span', '', label));
      $('support-filters').append(control);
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
    $('support-open-only').addEventListener('change', event => {
      app.preferences.openOnly = event.target.checked;
      app.save();
      app.refreshShowers();
      refresh();
    });
    $('support-close').addEventListener('click', () => dialog.close());
    $('support-map').addEventListener('click', () => {
      dialog.close();
      const points = shown.filter(record => record.site.point)
        .map(({ site }) => ({ lat: site.point[0], lon: site.point[1] }));
      if (points.length) app.focusPoints(points);
      else if (active('toilets') || active('phones')) app.focusPublic(active('toilets') ? 'toilets' : 'phones');
      else if (checked().length && !shown.length) app.empty();
    });
    if (checked().length) load();
    setInterval(() => {
      if (!document.hidden && checked().length && catalog) {
        if (app.preferences.openOnly && active('showers')) app.refreshShowers();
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
      filterShowers: () => app.preferences.openOnly === true,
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

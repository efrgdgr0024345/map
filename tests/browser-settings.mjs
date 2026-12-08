/** Settings, stop notices and later-departure UI through the real app with API fixtures. */
import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)('playwright');
const browser = await chromium.launch({
  headless: true,
  executablePath: process.env.CHROMIUM_BINARY || (existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined)
});
const base = process.env.BASE_URL || 'http://127.0.0.1:8080/';
try {
  for (const width of [320, 1366]) {
    const context = await browser.newContext({ viewport: { width, height: 800 }, isMobile: width < 760, hasTouch: width < 760 });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const from = { id: '10496', name: 'Perth Busport Zone A', lat: -31.9505, lon: 115.8586 };
    const to = { id: '10537', name: 'Fixture terminus', lat: -31.958, lon: 115.864 };
    const departure = new Date(Date.now() + 20 * 60000).toISOString();
    const arrival = new Date(Date.now() + 30 * 60000).toISOString();
    const later = new Date(Date.now() + 40 * 60000).toISOString();
    const latest = new Date(Date.now() + 50 * 60000).toISOString();
    const leg = { mode: 'bus', routeId: 'r503', routeName: '503', tripId: 'trip', serviceDate: '20261207', headsign: 'Fixture terminus', from, to, departure, arrival };
    const journey = { id: 'journey', legs: [leg], departure, arrival, walkRouting: 'street' };
    const toilets = [
      { id: '123', name: 'Open toilet', lat: -31.9505, lon: 115.8586, hours: '24 hours', sourceUrl: 'https://toiletmap.gov.au/facility/123' },
      { id: '124', name: 'Unknown hours toilet', lat: -31.9494, lon: 115.8596, hours: 'Hours not supplied', sourceUrl: 'https://toiletmap.gov.au/facility/124' }
    ];
    let backupCalls = 0, phoneCalls = 0, toiletCalls = 0, onlyUnknownToilets = false;
    const pickedDepartures = [];
    const phone = { id: 'p1', name: 'Fixture phone', lat: -31.9505, lon: 115.8587, phoneCount: 1 };
    const visiblePin = selector => page.waitForFunction(selector => [...document.querySelectorAll(selector)].some(pin => {
      const { x, y, width, height } = pin.getBoundingClientRect();
      return document.elementFromPoint(x + width / 2, y + height / 2)?.closest(selector) === pin;
    }), selector);
    if (width === 1366) await page.addInitScript(() => {
      if (!localStorage.getItem('nextstop-settings-v1')) localStorage.setItem('nextstop-settings-v1', JSON.stringify({ unknownToilets: true }));
    });
    await page.route('**/assets/stop-notices.json*', route => route.fulfill({ json: [
      { stop: from.id, routes: ['503'], starts: '2026-01-01T00:00:00+08:00', ends: '2099-01-01T00:00:00+08:00', directions: 'Use the signed temporary stop.', source: '26379' },
      { stop: from.id, routes: ['503'], starts: '2025-01-01T00:00:00+08:00', ends: '2025-12-31T00:00:00+08:00', directions: 'Expired notice.', source: '20000' },
      { stop: from.id, routes: ['30'], starts: '2026-01-01T00:00:00+08:00', ends: '2099-01-01T00:00:00+08:00', directions: 'Different route.', source: '26388' }
    ] }));
    await page.route('https://tile.openstreetmap.org/**', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256"/>' }));
    await page.route('**/api.php*', route => {
      const query = new URL(route.request().url()).searchParams;
      const action = query.get('action');
      if (action === 'later-departure') {
        assert.equal(query.get('from'), from.id);
        assert.equal(query.get('to'), to.id);
        backupCalls++;
      }
      if (action === 'plan' && query.has('boardTrip')) {
        const choice = Object.fromEntries(query);
        pickedDepartures.push(choice);
        if (choice.boardTrip === 'later-trip') return route.fulfill({ json: { mode: 'timetable', journeys: [], message: 'This departure has no onward connection.' } });
        const laterLeg = { ...leg, tripId: 'latest-trip', departure: latest, arrival: new Date(Date.parse(latest) + 600000).toISOString() };
        return route.fulfill({ json: { mode: 'timetable', journeys: [{ ...journey, id: 'picked-journey', departure: latest, arrival: laterLeg.arrival, legs: [laterLeg] }] } });
      }
      const withinBounds = point => {
        const [west, south, east, north] = query.get('bbox').split(',').map(Number);
        return point.lat >= south && point.lat <= north && point.lon >= west && point.lon <= east;
      };
      if (action === 'phones') phoneCalls++;
      if (action === 'toilets') toiletCalls++;
      const data = {
        status: { mode: 'timetable', routeRevision: 'settings-fixture' },
        routes: { revision: 'settings-fixture', lines: [] },
        vehicles: { vehicles: [{ ...leg, id: 'fixture-vehicle', lat: -31.95, lon: 115.8589 }], stops: [from], lines: [], generatedAt: new Date().toISOString() },
        weather: { temperature: 37, weatherCode: 95, uvIndex: 8.2, windGusts: 65 },
        pois: { schemaVersion: 1, places: [] },
        toilets: { toilets: action === 'toilets' ? (onlyUnknownToilets ? toilets.slice(1) : toilets).filter(withinBounds) : [], updatedAt: new Date().toISOString(), stale: false },
        phones: { phones: action === 'phones' && withinBounds(phone) ? [phone] : [], updatedAt: new Date().toISOString(), source: 'Telstra' },
        plan: { mode: 'timetable', journeys: [journey] },
        'later-departure': query.get('list') === '1' ? { checked: true, departures: [leg, { ...leg, tripId: 'later-trip', headsign: 'No onward connection', departure: later }, { ...leg, tripId: 'latest-trip', headsign: 'Latest ride', departure: latest }].map(item => ({ ...item, stopId: from.id })) }
          : { checked: true, departure: later, tripId: 'later-trip' }
      };
      return route.fulfill({ json: data[action] || {} });
    });
    await page.route('**/assets/app.js*', async route => {
      const response = await route.fetch();
      const content = await response.text();
      await route.fulfill({ response, body: content.replace('  init();', '  window.__settingsTest = { setPlace };\n  init();') });
    });
    await page.goto(base);
    const open = page.getByRole('button', { name: 'Settings', exact: true });
    const dialog = page.getByRole('dialog', { name: 'Settings' });
    const setting = name => dialog.locator(`[data-setting="${name}"]`);
    assert.ok(await page.locator('#map-toilets').isHidden());
    assert.ok(await page.locator('#map-phones').isHidden());
    assert.ok(await page.locator('#map-showers').isHidden());
    await open.click();
    assert.equal(await dialog.locator('[data-settings-icon] svg').count(), 5);
    const panelBounds = await dialog.boundingBox();
    const mapOnlyBounds = await dialog.getByRole('button', { name: 'Map only — hide controls' }).boundingBox();
    assert.ok(mapOnlyBounds.x >= panelBounds.x && mapOnlyBounds.x + mapOnlyBounds.width <= panelBounds.x + panelBounds.width);
    assert.ok(mapOnlyBounds.y + mapOnlyBounds.height < (await setting('places').boundingBox()).y);

    assert.ok(await setting('openToiletsOnly').isDisabled());
    await setting('toilets').check();
    await page.waitForFunction(() => document.querySelectorAll('.toilet-marker').length === 2);
    await setting('openToiletsOnly').check();
    assert.equal(await page.locator('.toilet-marker.toilet-unknown').count(), 0);
    assert.equal(await page.locator('.toilet-marker').count(), 1);
    await setting('places').uncheck();
    await setting('phones').check();
    await page.waitForFunction(() => document.querySelectorAll('.phone-marker').length === 1);
    await setting('showers').check();
    await page.waitForFunction(() => document.querySelectorAll('.shower-marker').length === 5);
    assert.equal(await page.locator('.toilet-marker').count(), 1);
    await dialog.getByRole('button', { name: 'Close settings' }).click();
    for (const [id, markers] of [
      ['map-phones', '.phone-marker, .phone-cluster'],
      ['map-toilets', '.toilet-marker, .toilet-cluster'],
      ['map-showers', '.shower-marker']
    ]) {
      const shortcut = page.locator(`#${id}`);
      await shortcut.click();
      if (await shortcut.getAttribute('aria-pressed') === 'true') {
        await visiblePin(markers);
        await shortcut.click();
      }
      assert.ok(await shortcut.isVisible());
      assert.equal(await shortcut.getAttribute('aria-pressed'), 'false');
      assert.equal(await page.locator(markers).count(), 0);
    }
    await open.click();
    assert.ok(await setting('phones').isChecked());
    assert.ok(await setting('toilets').isChecked());
    assert.ok(await setting('showers').isChecked());
    await setting('phones').uncheck();
    assert.ok(await page.locator('#map-phones').isHidden());
    await dialog.getByText('Find a shower', { exact: true }).click();
    await dialog.getByRole('button', { name: /Ruah Engagement Hub/ }).click();
    const shower = page.locator('.shower-popup');
    await shower.getByText('247 James Street, Northbridge').waitFor();
    assert.match(await shower.innerText(), /aged 20 and over/);
    assert.equal(await page.locator('#map-showers').getAttribute('aria-pressed'), 'true');
    assert.equal(await shower.getByRole('link', { name: 'Check with the service ↗' }).getAttribute('href'), 'https://ruah.org.au/services-support/housing-and-homelessness/ruah-engagement-hub/');
    await page.locator('.leaflet-popup-close-button').click();
    await open.click();
    await setting('showers').uncheck();
    assert.equal(await page.locator('.shower-marker').count(), 0);
    assert.ok(await page.locator('#map-showers').isHidden());
    await page.keyboard.press('Escape');
    assert.ok(await dialog.isHidden());
    assert.equal(await page.locator('#map-pois').getAttribute('aria-pressed'), 'false');
    assert.equal(await page.locator('#map-toilets').getAttribute('aria-pressed'), 'false');
    assert.ok(await page.locator('#map-pois').isHidden());
    const transport = page.getByRole('button', { name: 'Transport icons', exact: true });
    const vehicle = page.locator('.vehicle-marker').first();
    const stopPin = page.locator('.stop-marker').first();
    await vehicle.waitFor({ state: 'visible' });
    await stopPin.waitFor({ state: 'visible' });
    await transport.click();
    assert.equal(await transport.getAttribute('aria-pressed'), 'false');
    assert.ok(await vehicle.isHidden() && await stopPin.isHidden());
    const cookie = (await context.cookies()).find(cookie => cookie.name === 'nextstop-map-preferences');
    const preferences = JSON.parse(decodeURIComponent(cookie.value));
    assert.equal(preferences.settings.toilets, true);
    assert.equal(preferences.layers.toilets, false);
    assert.deepEqual(Object.keys(preferences).sort(), ['layers', 'mapOnly', 'searchModes', 'settings']);
    await page.reload();
    await vehicle.waitFor({ state: 'attached' });
    assert.equal(await transport.getAttribute('aria-pressed'), 'false');
    assert.ok(await vehicle.isHidden() && await stopPin.isHidden());
    assert.equal(await page.locator('#map-toilets').getAttribute('aria-pressed'), 'false');
    assert.equal(await page.locator('.toilet-marker').count(), 0);
    await transport.click();
    await vehicle.waitFor({ state: 'visible' });
    await stopPin.waitFor({ state: 'visible' });
    await open.click();
    assert.equal(await setting('places').isChecked(), false);
    assert.equal(await setting('openToiletsOnly').isChecked(), true);
    await dialog.getByRole('button', { name: 'Close settings' }).click();
    await page.locator('#map-toilets').click();
    await page.waitForFunction(() => document.querySelectorAll('.toilet-marker').length === 1);
    await page.evaluate(({ from, to }) => {
      window.__settingsTest.setPlace('origin', from);
      window.__settingsTest.setPlace('destination', to);
    }, { from, to });
    const service = page.locator('#next-service');
    await service.getByText(/Later on this route/).waitFor({ state: 'attached' });
    const forecast = page.locator('#journey-weather');
    await forecast.waitFor({ state: 'visible' });
    assert.match(await forecast.innerText(), /Thunderstorms nearby[\s\S]*37°C[\s\S]*65 km\/h[\s\S]*UV 8\.2 · Very high/);
    await forecast.waitFor({ state: 'hidden', timeout: 8000 });
    if (width < 760) {
      assert.match(await page.locator('#launcher-detail').textContent(), /Temporary boarding stop/);
      await page.locator('#open-panel').click();
    }
    assert.ok(await service.getByText(/Later on this route/).isVisible());
    assert.ok(await service.getByRole('button', { name: 'View later service' }).isVisible());
    assert.equal(backupCalls, 1);
    assert.match(await service.innerText(), /Use the signed temporary stop/);
    assert.match(await service.innerText(), /assigns stands/);
    assert.doesNotMatch(await service.innerText(), /Expired notice|Different route/);
    await service.getByRole('button', { name: 'View later service' }).click();
    const departures = page.getByRole('dialog', { name: /Departures from Perth Busport Zone A/ });
    await departures.getByRole('button', { name: /Latest ride/ }).waitFor();
    assert.equal(await departures.locator('.departure-picker-option').count(), 3);
    await departures.getByRole('button', { name: /No onward connection/ }).click();
    await departures.getByText('This departure has no onward connection.').waitFor();
    assert.equal(await page.evaluate(() => JSON.parse(localStorage.getItem('nextstop-active-trip-v1')).selectedId), 'journey');
    await departures.getByRole('button', { name: /Latest ride/ }).click();
    await departures.waitFor({ state: 'hidden' });
    assert.equal(pickedDepartures.at(-1).boardTrip, 'latest-trip');
    assert.equal(pickedDepartures.at(-1).boardStop, from.id);
    assert.equal(pickedDepartures.at(-1).boardAt, latest);
    const saved = await page.evaluate(() => JSON.parse(localStorage.getItem('nextstop-active-trip-v1')));
    assert.equal(saved.selectedId, 'picked-journey');
    assert.equal(saved.boarding.tripId, 'latest-trip');
    if (await page.locator('#close-panel').isVisible()) await page.locator('#close-panel').click();
    await open.click();
    await setting('notices').uncheck();
    await setting('backup').uncheck();
    await setting('boardingTips').uncheck();
    assert.equal(await service.locator('.rider-note').count(), 0);
    await setting('showers').check();
    await setting('phones').check();
    await dialog.getByRole('button', { name: 'Close settings' }).click();

    const jump = (lat, lon, zoom) => page.evaluate(([lat, lon, zoom]) => Nextstop.getMap().setView([lat, lon], zoom, { animate: false }), [lat, lon, zoom]);
    await jump(-32.45, 115.85, 12);
    await page.locator('#map-showers').click();
    await visiblePin('.shower-marker');
    assert.ok(await page.evaluate(() => Nextstop.getMap().getZoom() >= 16));
    await page.locator('#map-showers').click();
    assert.equal(await page.locator('.shower-marker').count(), 0);

    await jump(-31.95, 115.83, 17);
    const beforePhones = phoneCalls;
    await page.locator('#map-phones').click();
    await visiblePin('.phone-marker');
    assert.equal(phoneCalls - beforePhones, 2, 'an empty phone viewport widens the lookup once');
    await page.locator('#map-phones').click();
    assert.equal(await page.locator('.phone-marker').count(), 0);

    await jump(-31.95, 115.83, 17);
    const beforeToilets = toiletCalls;
    await page.locator('#map-toilets').click();
    await visiblePin('.toilet-marker');
    assert.equal(toiletCalls - beforeToilets, 2, 'an empty toilet viewport widens within the open-only filter');
    assert.equal(await page.locator('.toilet-marker.toilet-unknown').count(), 0);
    await page.locator('#map-toilets').click();
    onlyUnknownToilets = true;
    const beforeEmpty = await page.evaluate(() => Nextstop.getMap().getCenter().toString());
    await page.locator('#map-toilets').click();
    const empty = page.locator('#map-toast').getByText('No toilets listed as open near this area.', { exact: true });
    await empty.waitFor({ state: 'visible' });
    assert.equal(await page.locator('.toilet-marker,.toilet-cluster').count(), 0);
    assert.equal(await page.evaluate(() => Nextstop.getMap().getCenter().toString()), beforeEmpty);
    await empty.waitFor({ state: 'hidden', timeout: 5500 });
    assert.deepEqual(errors, []);
    console.log(`PASS: ${width}px preference cookie, transport filter, trip weather and layer feedback`);
    await context.close();
  }
} finally {
  await browser.close();
}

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
    const leg = { mode: 'bus', routeId: 'r503', routeName: '503', tripId: 'trip', serviceDate: '20261207', headsign: 'Fixture terminus', from, to, departure, arrival };
    const journey = { id: 'journey', legs: [leg], departure, arrival, walkRouting: 'street' };
    const toilets = [
      { id: '123', name: 'Open toilet', lat: -31.9505, lon: 115.8586, hours: '24 hours', sourceUrl: 'https://toiletmap.gov.au/facility/123' },
      { id: '124', name: 'Unknown hours toilet', lat: -31.9494, lon: 115.8596, hours: 'Hours not supplied', sourceUrl: 'https://toiletmap.gov.au/facility/124' }
    ];
    let backupCalls = 0;
    if (width === 1366) await page.addInitScript(() => {
      if (!localStorage.getItem('nextstop-settings-v1')) localStorage.setItem('nextstop-settings-v1', JSON.stringify({ unknownToilets: true }));
    });
    await page.route('**/assets/stop-notices.json*', route => route.fulfill({ json: [
      { stop: from.id, routes: ['503'], starts: '2026-01-01T00:00:00+08:00', ends: '2099-01-01T00:00:00+08:00', directions: 'Use the signed temporary stop.', source: '26379' },
      { stop: from.id, routes: ['503'], starts: '2025-01-01T00:00:00+08:00', ends: '2025-12-31T00:00:00+08:00', directions: 'Expired notice.', source: '20000' },
      { stop: from.id, routes: ['30'], starts: '2026-01-01T00:00:00+08:00', ends: '2099-01-01T00:00:00+08:00', directions: 'Different route.', source: '26388' }
    ] }));
    await page.route('**/api.php*', route => {
      const query = new URL(route.request().url()).searchParams;
      const action = query.get('action');
      if (action === 'later-departure') {
        assert.equal(query.get('from'), from.id);
        assert.equal(query.get('to'), to.id);
        backupCalls++;
      }
      const data = {
        status: { mode: 'timetable', routeRevision: 'settings-fixture' },
        routes: { revision: 'settings-fixture', lines: [] },
        vehicles: { vehicles: [], stops: [], lines: [], generatedAt: new Date().toISOString() },
        pois: { schemaVersion: 1, places: [] },
        toilets: { toilets, updatedAt: new Date().toISOString(), stale: false },
        phones: { phones: [{ id: 'p1', name: 'Fixture phone', lat: -31.9505, lon: 115.8587, phoneCount: 1 }], updatedAt: new Date().toISOString(), source: 'Telstra' },
        plan: { mode: 'timetable', journeys: [journey] },
        'later-departure': { checked: true, departure: later, tripId: 'later-trip' }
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
    assert.equal(await dialog.locator('[data-settings-icon] svg').count(), 4);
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
    await page.reload();
    await page.waitForFunction(() => document.querySelectorAll('.toilet-marker').length === 1);
    await open.click();
    assert.equal(await setting('places').isChecked(), false);
    assert.equal(await setting('openToiletsOnly').isChecked(), true);
    assert.equal(await page.locator('#map-toilets').getAttribute('aria-pressed'), 'true');
    await dialog.getByRole('button', { name: 'Close settings' }).click();
    await page.evaluate(({ from, to }) => {
      window.__settingsTest.setPlace('origin', from);
      window.__settingsTest.setPlace('destination', to);
    }, { from, to });
    const service = page.locator('#next-service');
    await service.getByText(/Later on this route/).waitFor({ state: 'attached' });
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
    if (width < 760) await page.locator('#close-panel').click();
    await open.click();
    await setting('notices').uncheck();
    await setting('backup').uncheck();
    await setting('boardingTips').uncheck();
    assert.equal(await service.locator('.rider-note').count(), 0);
    await dialog.getByRole('button', { name: 'Close settings' }).click();
    assert.deepEqual(errors, []);
    console.log(`PASS: ${width}px settings persistence, layer sync, scoped notices and journey aids`);
    await context.close();
  }
} finally {
  await browser.close();
}

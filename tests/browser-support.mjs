/** The Forgotten person panel uses the real service catalog and the existing map layers. */
import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)('playwright');
const executablePath = process.env.CHROMIUM_BINARY || (existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
const browser = await chromium.launch({ headless: true, executablePath });
try {
  for (const width of [320, 1280]) {
    const page = await browser.newPage({ viewport: { width, height: 850 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.clock.setFixedTime(new Date('2026-12-09T04:15:00Z'));
    await page.route('https://tile.openstreetmap.org/**', route => route.fulfill({
      contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256"/>'
    }));
    await page.route('**/api.php*', route => {
      const action = new URL(route.request().url()).searchParams.get('action');
      const payloads = {
        status: { mode: 'timetable', routeRevision: 'support-test' },
        routes: { revision: 'support-test', lines: [] },
        vehicles: { vehicles: [], stops: [], generatedAt: '2026-12-09T04:15:00Z' },
        pois: { schemaVersion: 1, places: [] },
        toilets: { toilets: [], stale: false },
        phones: { phones: [] }
      };
      return route.fulfill({ json: payloads[action] || {} });
    });
    await page.goto(process.env.BASE_URL || 'http://127.0.0.1:8080/');
    const open = page.getByRole('button', { name: 'Forgotten person', exact: true });
    const panel = page.getByRole('dialog', { name: 'Forgotten person' });
    const meals = panel.getByRole('checkbox', { name: 'Meals and groceries' });
    const showers = panel.getByRole('checkbox', { name: 'Showers', exact: true });
    const close = panel.getByRole('button', { name: 'Close forgotten person services' });
    const check = name => panel.getByRole('checkbox', { name, exact: true });
    const card = name => panel.locator('article').filter({ has: page.getByRole('heading', { name, exact: true }) });
    const pins = page.locator('.support-marker');

    await open.click();
    await panel.getByText('Select a service.').waitFor();
    assert.equal(await panel.getByRole('checkbox').count(), 16);
    assert.equal(await panel.evaluate(el => el.scrollWidth <= el.clientWidth), true, 'the service panel fits the viewport');
    await meals.check();
    const ruah = card('Ruah Engagement Hub');
    await ruah.getByText(/Open by published hours.*8:30 am–2 pm/).waitFor();
    assert.equal(await ruah.getByRole('link', { name: 'Call 13 78 24' }).getAttribute('href'), 'tel:137824');
    await card('Midland Meals').getByText(/Closed by published hours.*6–7:30 pm/).waitFor();
    assert.ok(await pins.count() > 1, 'choosing food shows multiple provider pins');

    await showers.check();
    await page.locator('.shower-marker[title^="Ruah Engagement Hub"]').waitFor({ state: 'attached' });
    await pins.filter({ hasText: 'SH' }).first().waitFor({ state: 'attached' });
    await page.waitForFunction(() => !document.querySelector('.support-marker[title="Ruah Engagement Hub"]'));
    await check('Open now only').check();
    await page.waitForFunction(() => document.querySelectorAll('.shower-marker').length === 0);
    await card('Midland Meals').waitFor({ state: 'detached' });
    const shownRuah = page.locator('.support-marker[title="Ruah Engagement Hub"]');
    await shownRuah.waitFor({ state: 'attached' });
    await ruah.getByRole('button', { name: 'Show on map' }).click();
    await page.locator('.support-popup').getByRole('link', { name: 'Call 13 78 24' }).waitFor();
    assert.ok(await panel.isHidden());
    await page.locator('.support-popup').getByRole('button', { name: 'Plan a trip here' }).click();
    assert.equal(await page.locator('#destination-input').inputValue(), 'Ruah Engagement Hub');

    await open.click();
    await check('Open now only').uncheck();
    await showers.uncheck();
    await meals.uncheck();
    await check('Help tonight').check();
    const entrypoint = card('Entrypoint Perth');
    await entrypoint.getByRole('link', { name: 'Call 1800 124 684' }).waitFor();
    assert.equal(await entrypoint.getByRole('button', { name: 'Show on map' }).count(), 0, 'phone-only contact has no invented map location');
    await close.click();
    await page.reload();
    await open.click();
    assert.ok(await check('Help tonight').isChecked());
    assert.ok(await meals.isChecked() === false);
    await check('Help tonight').uncheck();
    await panel.getByText('Select a service.').waitFor();
    await page.waitForFunction(() => document.querySelectorAll('.support-marker').length === 0);
    assert.deepEqual(errors, []);
    console.log(`PASS: ${width}px service checkboxes, published hours, calls, shared shower layer, map, trip and saved preferences`);
    await page.close();
  }

  const page = await browser.newPage();
  await page.clock.setFixedTime(new Date('2026-12-13T01:00:00Z'));
  await page.route('https://tile.openstreetmap.org/**', route => route.fulfill({ status: 204, body: '' }));
  await page.route('**/api.php*', route => route.fulfill({ json: {} }));
  await page.goto(process.env.BASE_URL || 'http://127.0.0.1:8080/');
  await page.getByRole('button', { name: 'Forgotten person', exact: true }).click();
  await page.getByRole('checkbox', { name: 'Meals and groceries' }).check();
  await page.getByText('Moort-ak Waadiny / Wellington Square, East Perth · 13 December roster').waitFor();
  await page.getByRole('checkbox', { name: 'Health care', exact: true }).check();
  const outreach = page.locator('#support-results article').filter({ hasText: 'East Perth outreach site' });
  await outreach.getByText(/Closed by published hours.*Street Doctor roster/).waitFor();
  console.log('PASS: dated outreach venue and clinic exceptions');
  await page.close();
} finally {
  await browser.close();
}

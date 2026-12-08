/** Route Logic controls and rendering with a deliberately delayed NDJSON fixture. */
import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)('playwright');
const executablePath = process.env.CHROMIUM_BINARY || (existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined);
const browser = await chromium.launch({ headless: true, executablePath });
try {
  for (const width of [390, 1200]) {
    const page = await browser.newPage({ viewport: { width, height: 860 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://tile.openstreetmap.org/**', route => route.fulfill({
      contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256"/>'
    }));
    await page.addInitScript(() => {
      const realFetch = window.fetch;
      window.fetch = (input, options) => {
        const url = new URL(input, location.href);
        if (url.searchParams.get('trace') !== '1') return realFetch(input, options);
        window.traceRequest = Object.fromEntries(url.searchParams);
        const point = key => {
          const [lat, lon] = url.searchParams.get(key).split(',').map(Number);
          return { lat, lon };
        };
        const from = point('from'), to = point('to');
        const geometry = [[from.lat, from.lon], [to.lat, to.lon]];
        const departure = '2026-12-08T12:00:00+08:00', arrival = '2026-12-08T12:04:00+08:00';
        const encode = new TextEncoder();
        return Promise.resolve(new Response(new ReadableStream({ start(controller) {
          const write = object => controller.enqueue(encode.encode(JSON.stringify(object) + '\n'));
          const event = (type, data = {}) => write({ trace: { type, elapsedMs: 10, ...data } });
          controller.enqueue(encode.encode('{"trace":{"type":"walk-'));
          controller.enqueue(encode.encode(`start","attempt":1,"id":"one","from":${JSON.stringify(from)},"to":${JSON.stringify(to)}}}\n`));
          window.releaseWalkingAttempts = () => {
            const path = id => event('walk-result', { id, from, to, duration: 240, distance: 300, geometry, accessConnectors: [] });
            path('one');
            event('walk-start', { attempt: 2, id: 'two', from, to });
            path('two');
            event('walk-start', { attempt: 3, id: 'three', from, to });
            event('walk-failed', { id: 'three', from, to, reason: 'no_route' });
            const candidate = { id: 'bad', arrival, transfers: 0, walkMinutes: 0,
              segments: [{ mode: 'bus', route: 'Fixture', from, to, geometry, departure, arrival }] };
            event('candidate', { candidate });
            event('candidate-rejected', { id: 'bad', reason: 'missed-boarding', ready: '2026-12-08T12:00:50+08:00', departure });
          };
          window.releaseChosenJourney = () => {
            event('selection', { chosen: 'good', walkIds: ['one'], walkLookups: 3, verified: 1 });
            write({ result: { mode: 'timetable', journeys: [{ arrival, duration: 240,
              legs: [{ mode: 'walk', geometry, from, to, departure, arrival }] }] } });
            controller.close();
          };
          window.releaseEmptyJourney = () => {
            event('walk-skipped', { id: 'four', from, to, reason: 'lookup-limit' });
            event('selection', { chosen: null, walkIds: [], walkLookups: 8, verified: 0 });
            write({ result: { mode: 'timetable', journeys: [], message: 'A safe walking connection could not be checked in time. Try a nearby stop or try again.' } });
            controller.close();
          };
        } }), { headers: { 'Content-Type': 'application/x-ndjson' } }));
      };
    });

    await page.goto(new URL('routelogic.php', process.env.BASE_URL || 'http://127.0.0.1:8080/').href);
    const map = page.locator('#trace-map');
    await map.locator('.leaflet-map-pane').waitFor({ state: 'attached' });
    const box = await map.boundingBox();
    await map.click({ position: { x: Math.round(box.width * .38), y: Math.round(box.height * .48) } });
    assert.equal(await page.locator('#pick-finish').getAttribute('aria-pressed'), 'true');
    await map.click({ position: { x: Math.round(box.width * .62), y: Math.round(box.height * .57) } });
    await page.getByText('Walking attempt 1', { exact: true }).waitFor();
    assert.equal(await page.getByText('Chosen journey', { exact: true }).count(), 0);
    assert.equal(await page.locator('.point-pin').count(), 2);
    assert.equal(await page.evaluate(() => window.traceRequest.action), 'plan');
    assert.equal(await page.evaluate(() => window.traceRequest.stream), '1');

    await page.evaluate(() => window.releaseWalkingAttempts());
    await page.getByText('Candidate rejected', { exact: true }).waitFor();
    await page.getByText(/Needed 50 sec more/).waitFor();
    assert.equal(await page.locator('.event-title').filter({ hasText: /^Walking attempt [1-3]$/ }).count(), 3);
    const overlay = page.locator('.leaflet-overlay-pane svg path');
    await overlay.first().waitFor({ state: 'attached' });
    assert.equal(await overlay.count(), 1, 'the default view shows only the step currently displayed');
    const view = page.getByLabel('Map view');
    await view.selectOption('walks');
    const lines = page.locator('.leaflet-overlay-pane svg path[stroke-dasharray="5 5"]');
    await lines.nth(1).waitFor({ state: 'attached' });
    const shapes = await lines.evaluateAll(paths => paths.map(path => path.getAttribute('d')));
    assert.equal(shapes.length, 2);
    assert.equal(new Set(shapes).size, 2, 'identical paths are spread apart');
    assert.equal(await page.locator('.leaflet-overlay-pane svg path[stroke-dasharray="4 4"]').count(), 2, 'failed lookup shows its two endpoints');

    await view.selectOption('follow');
    await page.evaluate(() => window.releaseChosenJourney());
    await page.getByText('Chosen journey', { exact: true }).waitFor();
    await page.locator('.leaflet-traceChosen-pane svg path[stroke="#147447"]').waitFor({ state: 'attached' });
    assert.equal(await overlay.count(), 0, 'the default result shows only the chosen journey');
    await page.getByRole('listitem').filter({ has: page.getByText('Candidate rejected', { exact: true }) }).getByRole('button', { name: 'Show on map' }).click();
    await page.locator('.leaflet-traceChosen-pane svg path[stroke="#147447"]').waitFor({ state: 'detached' });
    assert.equal(await page.locator('.leaflet-overlay-pane svg path').count(), 1, 'inspection isolates the rejected route');
    await page.getByRole('button', { name: 'Back to view', exact: true }).click();
    await page.locator('.leaflet-traceChosen-pane svg path[stroke="#147447"]').waitFor({ state: 'attached' });
    await view.selectOption('all');
    await overlay.nth(1).waitFor({ state: 'attached' });
    await page.getByRole('button', { name: 'Search again', exact: true }).click();
    await page.getByText('Walking attempt 1', { exact: true }).waitFor();
    assert.equal(await page.locator('.point-pin').count(), 2, 'retry retains both selected endpoints');
    await page.evaluate(() => window.releaseEmptyJourney());
    await page.getByText('No journey found', { exact: true }).waitFor();
    await page.getByText(/remaining candidates still had unchecked walks/).waitFor();
    await page.getByRole('button', { name: 'Clear', exact: true }).click();
    assert.equal(await page.locator('.trace-event, .point-pin').count(), 0);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
    assert.deepEqual(errors, []);
    console.log(`PASS: ${width}px Route Logic streams attempts, separates paths, and isolates or clears them`);
    await page.close();
  }
} finally {
  await browser.close();
}

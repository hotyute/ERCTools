import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_schematic_viewer.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_SCHEMATIC_VIEWER_FIXTURE: '1' },
}));
const contentTypes = { js: 'text/javascript', css: 'text/css', svg: 'image/svg+xml' };
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const origin = 'https://schematic-viewer.test';

try {
  for (const width of [1440, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(8000);
    const errors = [];
    const images = [];
    const cameraWrites = [];
    const drawingWrites = [];
    let uploads = 0;
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(origin + '/**', async (route) => {
      const address = new URL(route.request().url());
      if (/^\/assets\/[a-z0-9._-]+$/i.test(address.pathname)) {
        const type = contentTypes[address.pathname.split('.').at(-1)];
        if (!type) return route.fulfill({ status: 404 });
        return route.fulfill({ body: await readFile(resolve(root, 'public', address.pathname.slice(1))), contentType: type });
      }
      if (route.request().method() === 'GET' && /^\/api\/schematics\/sets\/1\/sheets\/\d+$/.test(address.pathname)) {
        images.push(address.pathname);
        return route.fulfill({ contentType: 'image/png', body: Buffer.from(fixture.png, 'base64') });
      }
      if (/^\/api\/schematics\/sets\/1\/sheets\/\d+\/annotations$/.test(address.pathname) && route.request().method() === 'GET') {
        return route.fulfill({ json: { ok: true, annotations: [] } });
      }
      const cameraSave = address.pathname.match(/^\/api\/schematics\/sets\/1\/cameras(?:\/(\d+))?$/);
      if (cameraSave && route.request().method() === 'POST') {
        const id = cameraSave[1] ? Number(cameraSave[1]) : null;
        const payload = route.request().postDataJSON();
        assert.equal(route.request().headers()['x-csrf-token'], 'schematic-test');
        cameraWrites.push({ id, payload });
        return route.fulfill({ json: { ok: true, camera: { ...payload, id: id ?? 3, version: id === null ? 1 : 2 } } });
      }
      if (address.pathname === '/api/schematics/sets' && route.request().method() === 'POST') {
        uploads++;
        assert.match(route.request().headers()['content-type'], /^multipart\/form-data;/);
        assert.equal(route.request().headers()['x-csrf-token'], 'schematic-test');
        assert.match(route.request().postDataBuffer().toString('latin1'), /name="archive"; filename="sample\.zip"/);
        return route.fulfill({ json: { ok: true, set: { id: 1, sheet_count: 2 } } });
      }
      const singleDrawing = address.pathname.match(/^\/api\/schematics\/(sheets|sets\/1\/sheets(?:\/(\d+))?)$/);
      if (singleDrawing && route.request().method() === 'POST') {
        const body = route.request().postDataBuffer().toString('latin1');
        assert.match(route.request().headers()['content-type'], /^multipart\/form-data;/);
        assert.equal(route.request().headers()['x-csrf-token'], 'schematic-test');
        drawingWrites.push({ path: address.pathname, body });
        const sheetId = Number(singleDrawing[2]) || null;
        if (body.includes('filename="invalid.dxf"')) {
          return route.fulfill({ status: 422, json: { ok: false, error: 'The DXF could not be rendered.' } });
        }
        const newSet = singleDrawing[1] === 'sheets';
        return route.fulfill({ status: sheetId ? 200 : 201, json: {
          ok: true, drawing: { id: sheetId ?? (newSet ? 45 : 44), set_id: newSet ? 7 : 1 },
        } });
      }
      if (address.pathname.startsWith('/api/')) return route.fulfill({ json: { ok: true, data: [] } });
      return route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
          <link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/schematics.css">
          <script defer src="/assets/app.js"></script><script defer src="/assets/schematics.js"></script>
          <body data-user-id="1" data-notifications-live="0" data-session-idle-minutes="0" data-csrf-token="schematic-test">
            <div class="app-shell">
              <aside class="sidebar"><nav class="main-nav" aria-label="Main navigation">
                <a href="/dashboard">Overview</a><a class="active" href="/tools/schematics">Schematic Viewer</a>
              </nav></aside>
              <main class="main-area">${address.pathname === '/empty' ? fixture.emptyHtml : fixture.html}</main>
            </div>
          </body>`,
      });
    });
    await page.goto(origin + '/tools/schematics');
    const stage = page.locator('[data-schematic-stage]');
    const title = page.locator('[data-schematic-title]');
    const zoom = page.locator('[data-schematic-percent]');
    const picker = page.locator('[data-schematic-browser]');
    await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
    const horizontal = width >= 901;
    const navigationHost = page.locator('[data-workspace-navigation-host]');
    assert.equal(await navigationHost.isVisible(), horizontal);
    assert.equal(await navigationHost.getByRole('navigation', { name: 'Main navigation' }).count(), horizontal ? 1 : 0);
    if (horizontal) {
      assert.equal(await page.locator('.sidebar').evaluate((element) => getComputedStyle(element).flexDirection), 'row');
      assert.equal(await page.locator('.main-area').evaluate((element) => element.clientWidth), width);
    }
    assert.equal(await title.textContent(), 'First sheet');
    assert.equal(images.length, 1, 'The page fetched more than the selected image.');
    assert.equal(await zoom.textContent(), '100%');
    assert.equal(await stage.locator('button').count(), 0, 'Demo markers appeared on a real drawing surface.');
    await stage.press('=');
    await stage.press('=');
    await stage.press('=');
    const initialPan = await stage.evaluate((element) => element.style.getPropertyValue('--sheet-x'));
    const { x, y, width: canvasWidth, height: canvasHeight } = await stage.boundingBox();
    await page.mouse.move(x + canvasWidth / 2, y + canvasHeight / 2);
    await page.mouse.down();
    await page.mouse.move(x + canvasWidth / 2 + 64, y + canvasHeight / 2, { steps: 4 });
    await page.mouse.up();
    assert.notEqual(await stage.evaluate((element) => element.style.getPropertyValue('--sheet-x')), initialPan);
    await stage.press('0');
    assert.equal(await zoom.textContent(), '100%');
    assert.equal(await stage.evaluate((element) => element.style.getPropertyValue('--sheet-x')), '0px');

    await page.getByRole('button', { name: 'Next drawing' }).click();
    await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
    assert.equal(await title.textContent(), 'Second sheet');
    assert.match(page.url(), /sheet=1$/);
    await page.goBack();
    await page.waitForFunction(() => document.querySelector('[data-schematic-title]').textContent === 'First sheet');
    if (!(await picker.evaluate((element) => element.open))) await picker.locator('summary').click();
    const list = picker.locator('[data-schematic-list]');
    assert.equal(await list.locator('[data-schematic-sheet]').count(), 43);
    assert.equal(await list.evaluate((element) => {
      element.scrollTop = element.scrollHeight;
      const scrolled = element.scrollTop > 0 && element.lastElementChild.previousElementSibling.getBoundingClientRect().bottom <= element.getBoundingClientRect().bottom + 1;
      element.scrollTop = 0;
      return scrolled;
    }), true, 'The full drawing list cannot scroll to the last sheet.');
    await picker.getByRole('searchbox', { name: 'Find a drawing' }).fill('second');
    assert.equal(await picker.getByRole('link', { name: /First sheet/ }).count(), 0);
    await picker.getByRole('searchbox', { name: 'Find a drawing' }).press('Enter');
    assert.equal(await title.textContent(), 'Second sheet');
    await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
    await stage.press('=');
    const zoomBeforeCameraEdit = await zoom.textContent();
    const drawingUrl = page.url();
    const loadedImages = images.length;
    const register = page.locator('[data-schematic-camera-register]');
    const findCamera = register.getByRole('searchbox', { name: 'Find a camera' });
    await register.locator('summary').click();
    assert.equal(await picker.evaluate((element) => element.open), false);
    await findCamera.fill('Camera 12');
    assert.deepEqual(await register.locator('[data-schematic-camera-number]').allTextContents(), ['Camera 012']);
    assert.equal(await register.getByText('Asset ID EQ-120').isVisible(), true);
    await findCamera.fill('EQ-007');
    assert.equal(await register.getByText('Camera 7', { exact: true }).isVisible(), true);
    await findCamera.fill('900');
    assert.equal(await register.getByText('No matching cameras.').isVisible(), true);

    const cameraEditor = page.locator('[data-schematic-camera-dialog]');
    await register.getByRole('button', { name: 'Add camera' }).click();
    await cameraEditor.getByLabel('Camera number').fill('19');
    await cameraEditor.getByLabel('Asset ID').fill('EQ-019');
    await cameraEditor.getByLabel('Maintenance status').selectOption('due');
    await cameraEditor.getByRole('button', { name: 'Save camera' }).click();
    await cameraEditor.waitFor({ state: 'hidden' });
    assert.equal(await register.getByText('Maintenance due').isVisible(), true);
    await register.getByRole('button', { name: 'Edit camera 19' }).click();
    assert.equal(await cameraEditor.getByLabel('Asset ID').inputValue(), 'EQ-019');
    await cameraEditor.getByLabel('Maintenance status').selectOption('complete');
    await cameraEditor.getByRole('button', { name: 'Save camera' }).click();
    await cameraEditor.waitFor({ state: 'hidden' });
    assert.equal(await register.getByText('Maintenance complete').isVisible(), true);
    assert.deepEqual(cameraWrites, [
      { id: null, payload: { camera_number: '19', asset_id: 'EQ-019', maintenance_status: 'due' } },
      { id: 3, payload: { camera_number: '19', asset_id: 'EQ-019', maintenance_status: 'complete', version: 1 } },
    ]);
    assert.equal(await zoom.textContent(), zoomBeforeCameraEdit);
    assert.equal(images.length, loadedImages);
    assert.equal(page.url(), drawingUrl);

    await page.getByRole('button', { name: 'Expand drawing' }).click();
    const expanded = page.locator('[data-schematic-expanded]');
    await expanded.locator('[data-schematic-stage]').waitFor();
    await page.keyboard.press('Escape');
    await page.locator('[data-schematic-workspace] [data-schematic-stage]').waitFor();
    assert.equal(await expanded.evaluate((node) => node.open), false);
    assert.equal(await page.locator('[data-schematic-workspace]').evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true);

    await page.getByRole('button', { name: 'Camera demo' }).click();
    const demo = page.locator('[data-schematic-demo]');
    assert.equal(await demo.getByText('Fictional gallery layout').isVisible(), true);
    assert.equal(await demo.locator('.schematic-demo-map').evaluate((map) => {
      const frame = map.getBoundingClientRect();
      return [...map.querySelectorAll('button, .schematic-demo-place')].every((child) => {
        const bounds = child.getBoundingClientRect();
        return bounds.left >= frame.left && bounds.right <= frame.right;
      });
    }), true, 'The demo clipped a drawing label or camera marker.');
    const directions = ['North', 'East', 'South', 'West', 'North'];
    for (const [index, direction] of directions.entries()) {
      await demo.getByRole('button', { name: `Demo camera ${index + 1}` }).click();
      assert.equal(await demo.locator('[data-demo-camera-label]').textContent(), `Camera ${index + 1}`);
      assert.equal(await demo.locator('[data-demo-direction]').textContent(), direction);
      assert.ok(await demo.locator('[data-demo-location]').textContent());
      assert.ok(await demo.locator('[data-demo-target]').textContent());
      assert.equal(await demo.locator('[aria-pressed="true"]').count(), 1);
    }
    if (process.env.ERC_SCHEMATIC_QA_OUTPUT) await page.screenshot({
      path: resolve(process.env.ERC_SCHEMATIC_QA_OUTPUT, `camera-demo-${width}.png`),
    });
    await demo.getByRole('button', { name: 'Close' }).click();
    if (process.env.ERC_SCHEMATIC_QA_OUTPUT) await page.screenshot({
      path: resolve(process.env.ERC_SCHEMATIC_QA_OUTPUT, `drawing-view-${width}.png`),
    });

    await page.getByRole('button', { name: 'Import set' }).click();
    const importDialog = page.locator('[data-schematic-form-dialog="import"]');
    await importDialog.getByLabel('School or site name').fill('Example college');
    await importDialog.getByLabel('Ubitrac ZIP').setInputFiles({ name: 'sample.zip', mimeType: 'application/zip', buffer: Buffer.from(fixture.zip, 'base64') });
    await Promise.all([page.waitForURL(/set=1$/), importDialog.getByRole('button', { name: 'Import set' }).click()]);
    assert.equal(uploads, 1);

    const drawingDialog = page.locator('[data-schematic-drawing-dialog]');
    const drawingName = drawingDialog.getByLabel('Drawing name');
    const drawingFile = drawingDialog.getByLabel('Drawing file');
    const setName = drawingDialog.getByLabel('School or site name');
    const chooseSet = drawingDialog.getByRole('combobox', { name: 'Add to', exact: true });
    const png = { name: 'Reference layout.png', mimeType: 'image/png', buffer: Buffer.from(fixture.png, 'base64') };
    const dxf = { name: 'Revised example.dxf', mimeType: 'application/dxf', buffer: Buffer.from('0\nEOF\n') };

    await page.getByRole('button', { name: 'Add drawing', exact: true }).click();
    await chooseSet.selectOption('new');
    assert.equal(await setName.getAttribute('required'), '');
    await chooseSet.selectOption('current');
    assert.equal(await setName.isVisible(), false);
    await drawingFile.setInputFiles(png);
    assert.equal(await drawingName.inputValue(), 'Reference layout');
    await Promise.all([page.waitForURL(/set=1&sheet=44$/), drawingDialog.getByRole('button', { name: 'Add drawing' }).click()]);
    assert.equal(drawingWrites[0].path, '/api/schematics/sets/1/sheets');
    assert.match(drawingWrites[0].body, /name="drawing"; filename="Reference layout\.png"/);

    await page.getByRole('button', { name: 'Next drawing' }).click();
    await page.getByRole('button', { name: 'Replace drawing', exact: true }).click();
    assert.equal(await drawingName.inputValue(), 'Second sheet');
    assert.equal(await chooseSet.isVisible(), false);
    assert.equal(await drawingDialog.getByText('Existing annotations keep their positions relative to the drawing.').isVisible(), true);
    await drawingFile.setInputFiles({ ...dxf, name: 'invalid.dxf' });
    await drawingDialog.getByRole('button', { name: 'Replace drawing' }).click();
    await drawingDialog.getByText('The DXF could not be rendered.', { exact: true }).waitFor();
    assert.match(page.url(), /set=1&sheet=1$/);
    assert.equal(await drawingName.inputValue(), 'Second sheet');
    await drawingFile.setInputFiles(dxf);
    await Promise.all([page.waitForNavigation(), drawingDialog.getByRole('button', { name: 'Replace drawing' }).click()]);
    assert.match(page.url(), /set=1&sheet=1$/);
    assert.equal(drawingWrites[2].path, '/api/schematics/sets/1/sheets/1');
    assert.match(drawingWrites[2].body, /name="version"\r\n\r\n1\r\n/);
    assert.match(drawingWrites[2].body, /name="drawing"; filename="Revised example\.dxf"/);

    await page.goto(origin + '/empty');
    await page.getByRole('button', { name: 'Add drawing', exact: true }).click();
    assert.equal(await chooseSet.isVisible(), false);
    await setName.fill('First example set');
    await drawingFile.setInputFiles(png);
    await Promise.all([page.waitForURL(/set=7&sheet=45$/), drawingDialog.getByRole('button', { name: 'Add drawing' }).click()]);
    assert.equal(drawingWrites[3].path, '/api/schematics/sheets');
    assert.match(drawingWrites[3].body, /name="set_name"\r\n\r\nFirst example set\r\n/);
    assert.deepEqual(errors, []);
    console.log(`Schematic Viewer at ${width}px passed navigation, camera tools, ZIP and individual uploads, replacement and retry.`);
    await page.close();
  }
} finally {
  await browser.close();
}

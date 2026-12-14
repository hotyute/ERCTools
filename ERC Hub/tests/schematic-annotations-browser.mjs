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
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const origin = 'https://schematic-annotations.test';
const records = new Map(fixture.annotations.map((annotation) => [annotation.id, annotation]));
const categories = new Map(fixture.categories.map((category) => [category.id, category]));
const writes = [];
const reads = [];
const markerWrites = [];
let lastSeen = null;
let nextReadGate = null;
let nextWriteGate = null;
let nextId = Math.max(...records.keys()) + 1;
let nextCategoryId = Math.max(...categories.keys()) + 1;
const contentTypes = { js: 'text/javascript', css: 'text/css', svg: 'image/svg+xml' };
const closeTo = (actual, expected, tolerance = .015) => assert.ok(Math.abs(actual - expected) <= tolerance, `${actual} was not within ${tolerance} of ${expected}`);

function holdResponse() {
  let release;
  const pending = new Promise((resolve) => { release = resolve; });
  return { pending, release };
}

async function serve(page) {
  await page.route(origin + '/**', async (route) => {
    const address = new URL(route.request().url());
    if (/^\/assets\/[a-z0-9._-]+$/i.test(address.pathname)) {
      const type = contentTypes[address.pathname.split('.').at(-1)];
      if (!type) return route.fulfill({ status: 404 });
      return route.fulfill({ body: await readFile(resolve(root, 'public', address.pathname.slice(1))), contentType: type });
    }
    if (/^\/api\/schematics\/sets\/1\/sheets\/\d+$/.test(address.pathname)) {
      return route.fulfill({ contentType: 'image/png', body: Buffer.from(fixture.png, 'base64') });
    }
    const categoryAction = address.pathname.match(/^\/api\/schematics\/sets\/1\/annotation-categories(?:\/(\d+)(\/delete)?)?$/);
    if (categoryAction) {
      assert.equal(route.request().method(), 'POST');
      assert.equal(route.request().headers()['x-csrf-token'], 'schematic-test');
      const id = Number(categoryAction[1]) || null;
      const body = route.request().postDataJSON();
      if (id) assert.equal(body.version, categories.get(id).version);
      if (categoryAction[2]) {
        categories.delete(id);
        records.forEach((annotation, key) => {
          if (annotation.category_id === id) records.set(key, { ...annotation, category_id: null, version: annotation.version + 1 });
        });
        return route.fulfill({ json: { ok: true, category: null } });
      }
      const category = { id: id ?? nextCategoryId++, name: body.name, version: id ? body.version + 1 : 1 };
      categories.set(category.id, category);
      return route.fulfill({ status: id ? 200 : 201, json: { ok: true, category } });
    }
    const marker = address.pathname.match(/^\/api\/schematics\/sets\/1\/sheets\/(\d+)\/annotations\/(\d+)\/last-seen$/);
    if (marker) {
      assert.equal(route.request().method(), 'POST');
      assert.equal(route.request().headers()['x-csrf-token'], 'schematic-test');
      const sheetId = Number(marker[1]);
      const id = Number(marker[2]);
      const { marked } = route.request().postDataJSON();
      assert.equal(typeof marked, 'boolean');
      assert.equal(records.get(id).sheet_id, sheetId);
      markerWrites.push({ id, marked });
      if (marked) lastSeen = { annotation_id: id, sheet_id: sheetId, marked_at: '2026-12-09T12:34:56Z' };
      else if (lastSeen?.annotation_id === id) lastSeen = null;
      return route.fulfill({ json: { ok: true, last_seen: lastSeen } });
    }
    const annotations = address.pathname.match(/^\/api\/schematics\/sets\/1\/sheets\/(\d+)\/annotations(?:\/(\d+)(\/delete)?)?$/);
    if (annotations) {
      const sheetId = Number(annotations[1]);
      if (route.request().method() === 'GET') {
        reads.push(sheetId);
        const snapshot = {
          annotations: [...records.values()].filter((annotation) => annotation.sheet_id === sheetId),
          last_seen: lastSeen,
          categories: [...categories.values()],
        };
        const gate = nextReadGate;
        nextReadGate = null;
        if (gate) await gate;
        return route.fulfill({ json: { ok: true, ...snapshot } });
      }
      if (route.request().method() === 'POST') {
        assert.equal(route.request().headers()['x-csrf-token'], 'schematic-test');
        const id = annotations[2] ? Number(annotations[2]) : null;
        const body = route.request().postDataJSON();
        writes.push({ sheetId, id, delete: Boolean(annotations[3]), body });
        const gate = nextWriteGate;
        nextWriteGate = null;
        if (gate) await gate;
        if (annotations[3]) {
          assert.ok(records.has(id));
          records.delete(id);
          if (lastSeen?.annotation_id === id) lastSeen = null;
          return route.fulfill({ json: { ok: true } });
        }
        const annotation = {
          ...(id ? records.get(id) : {}), ...body, id: id ?? nextId++, sheet_id: sheetId,
          version: id ? records.get(id).version + 1 : 1,
        };
        records.set(annotation.id, annotation);
        return route.fulfill({ status: id ? 200 : 201, json: { ok: true, annotation } });
      }
    }
    if (address.pathname.startsWith('/api/')) return route.fulfill({ json: { ok: true, data: [] } });
    const template = address.pathname === '/read-only' ? fixture.readerHtml : fixture.html;
    const html = template.replace('&quot;last_seen&quot;:null', `&quot;last_seen&quot;:${JSON.stringify(lastSeen).replaceAll('"', '&quot;')}`);
    return route.fulfill({
      contentType: 'text/html; charset=utf-8',
      body: `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
        <link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/schematics.css">
        <script defer src="/assets/app.js"></script><script defer src="/assets/schematics.js"></script>
        <body data-user-id="1" data-notifications-live="0" data-session-idle-minutes="0" data-csrf-token="schematic-test">
          <div class="app-shell"><aside class="sidebar"><nav class="main-nav" aria-label="Main navigation">
            <a href="/dashboard">Overview</a><a class="active" href="/tools/schematics">Schematic Viewer</a>
          </nav></aside><main class="main-area">${html}</main></div>
        </body>`,
    });
  });
}

function waitForAnnotationList(page) {
  return page.waitForFunction(() => document.querySelector('[data-annotation-layer]').getAttribute('aria-busy') === 'false');
}

async function point(page, x, y) {
  const bounds = await page.locator('[data-schematic-canvas]').boundingBox();
  return { x: bounds.x + bounds.width * x, y: bounds.y + bounds.height * y, bounds };
}

async function drag(page, from, to) {
  const start = await point(page, ...from);
  const end = await point(page, ...to);
  await page.mouse.move(start.x, start.y);
  await page.mouse.down();
  await page.mouse.move(end.x, end.y, { steps: 8 });
  await page.mouse.up();
}

async function assertInfoBesideAnnotation(stage, shape, details, badge = null) {
  const [frame, mark, overlay, marker] = await Promise.all([
    stage.boundingBox(), shape.boundingBox(), details.boundingBox(), badge?.boundingBox(),
  ]);
  assert.ok(frame && mark && overlay);
  const right = (bounds) => bounds.x + bounds.width;
  const bottom = (bounds) => bounds.y + bounds.height;
  assert.ok(overlay.x >= frame.x && right(overlay) <= right(frame), 'Info overlay clipped horizontally.');
  assert.ok(overlay.y >= frame.y && bottom(overlay) <= bottom(frame), 'Info overlay clipped vertically.');
  if (badge) {
    assert.ok(marker && Math.abs(marker.y - bottom(mark) - 5) <= 2, 'Last Seen badge did not follow the annotation.');
  }
  const horizontalGap = Math.max(overlay.x - right(mark), mark.x - right(overlay));
  const verticalGap = Math.max(overlay.y - bottom(marker ?? mark), mark.y - bottom(overlay));
  const isNear = (gap) => gap >= 8 && gap <= 12;
  assert.ok((isNear(horizontalGap) && verticalGap <= 0) || (isNear(verticalGap) && horizontalGap <= 0),
    `Info overlay did not sit beside the annotation: ${JSON.stringify({ frame, mark, overlay, horizontalGap, verticalGap })}`);
  return overlay;
}

try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
  page.setDefaultTimeout(8000);
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await serve(page);
  await page.goto(origin + '/tools/schematics');
  await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
  assert.equal(await page.locator('[data-annotation-id]').count(), 3);
  const toolNames = () => page.locator('[data-annotation-tool]').evaluateAll((buttons) => buttons.map((button) => button.textContent));
  assert.deepEqual(await toolNames(), ['Pan', 'Select', 'Info', 'Crosshair', 'Oval', 'Polygon']);

  const crosshair = page.getByRole('button', { name: 'Crosshair', exact: true });
  const pan = page.getByRole('button', { name: 'Pan', exact: true });
  const info = page.getByRole('button', { name: 'Info', exact: true });
  const nextDrawing = page.getByRole('button', { name: 'Next drawing' });
  const stage = page.locator('[data-schematic-stage]');
  const contextMenu = page.getByRole('menu', { name: 'Annotation actions' });
  const editFromMenu = contextMenu.getByRole('menuitem', { name: 'Edit annotation' });
  const setMarker = contextMenu.getByRole('menuitem', { name: 'Set as Last Seen' });
  const details = stage.locator('[data-schematic-annotation-info]');
  const detailValue = (field) => details.locator(`[data-annotation-info-field="${field}"] dd`).textContent();
  await crosshair.click();
  const imageEdge = await point(page, 0, .5);
  const stageBounds = await stage.boundingBox();
  assert.ok(imageEdge.x - stageBounds.x >= 8);
  await page.mouse.click(imageEdge.x - 5, imageEdge.y);
  assert.equal(await crosshair.isEnabled(), true, 'A margin click started an annotation save.');
  assert.equal(writes.length, 0);
  await drag(page, [.05, .48], [.16, .68]);
  await page.waitForFunction(() => document.querySelector('[data-annotation-id="4"]'));
  let write = writes.at(-1);
  assert.equal(write.body.kind, 'crosshair');
  closeTo(write.body.geometry.x, .05);
  closeTo(write.body.geometry.y, .48);
  closeTo(write.body.geometry.width, .11);
  closeTo(write.body.geometry.height, .2);

  await page.getByRole('button', { name: 'Oval', exact: true }).click();
  await drag(page, [.68, .52], [.9, .82]);
  await page.waitForFunction(() => document.querySelector('[data-annotation-id="5"]'));
  assert.equal(writes.at(-1).body.kind, 'oval');

  await page.getByRole('button', { name: 'Polygon', exact: true }).click();
  for (const polygonPoint of [[.43, .53], [.59, .49], [.65, .72], [.47, .79]]) {
    const click = await point(page, ...polygonPoint);
    await page.mouse.click(click.x, click.y);
  }
  await page.getByRole('button', { name: 'Finish polygon' }).click();
  await page.waitForFunction(() => document.querySelector('[data-annotation-id="6"]'));
  assert.equal(writes.at(-1).body.geometry.points.length, 4);

  assert.equal(await page.getByRole('button', { name: 'Edit annotation', exact: true }).count(), 0);
  await stage.locator('[data-annotation-id="6"] polygon').click({ button: 'right' });
  await editFromMenu.click();
  const editor = page.locator('[data-schematic-annotation-dialog]');
  await editor.getByLabel('Label').fill('Updated synthetic zone');
  const area = editor.getByLabel('Area', { exact: true });
  const secondaryArea = editor.getByLabel('Secondary Area', { exact: true });
  assert.equal(await area.inputValue(), '');
  assert.equal(await secondaryArea.inputValue(), '');
  await area.fill('Example workshop');
  await secondaryArea.fill('Example studio');
  await editor.getByLabel('Annotation colour').fill('#112233');
  await editor.getByLabel('Opacity (%)').fill('42');
  await editor.getByLabel('Border thickness (pixels)').fill('5.5');
  await editor.getByRole('button', { name: 'Save annotation' }).click();
  await editor.waitFor({ state: 'hidden' });
  write = writes.at(-1);
  assert.equal(write.body.label, 'Updated synthetic zone');
  assert.equal(write.body.area, 'Example workshop');
  assert.equal(write.body.secondary_area, 'Example studio');
  assert.equal(write.body.colour, '#112233');
  assert.equal(write.body.opacity, .42);
  assert.equal(write.body.border_width, 5.5);
  assert.equal(await page.locator('[data-annotation-id="6"] text').textContent(), 'Updated synthetic zone');
  await stage.locator('[data-annotation-id="6"]').press('Shift+F10');
  await editFromMenu.press('ArrowDown');
  assert.equal(await setMarker.evaluate((node) => node === document.activeElement), true);
  await setMarker.press('ArrowUp');
  await editFromMenu.press('Enter');
  assert.equal(await area.inputValue(), 'Example workshop');
  assert.equal(await secondaryArea.inputValue(), 'Example studio');
  await editor.getByRole('button', { name: 'Cancel', exact: true }).click();

  const writesBeforeInfo = writes.length;
  await info.click();
  assert.equal(await info.getAttribute('aria-pressed'), 'true');
  const infoPoint = await point(page, .55, .65);
  const blankPoint = await point(page, .39, .35);
  const polygonInfo = page.getByRole('button', { name: 'polygon annotation: Updated synthetic zone', exact: true });
  const polygonOutline = stage.locator('[data-annotation-id="6"] polygon');
  await page.mouse.move(infoPoint.x, infoPoint.y);
  await details.getByText('Updated synthetic zone', { exact: true }).waitFor();
  await assertInfoBesideAnnotation(stage, polygonOutline, details);
  assert.equal(await polygonInfo.getAttribute('aria-pressed'), 'false');
  await page.mouse.move(blankPoint.x, blankPoint.y);
  await details.waitFor({ state: 'hidden' });

  await page.mouse.click(infoPoint.x, infoPoint.y);
  await details.waitFor({ state: 'visible' });
  assert.equal(await detailValue('label'), 'Updated synthetic zone');
  assert.equal(await detailValue('area'), 'Example workshop');
  assert.equal(await detailValue('secondary_area'), 'Example studio');
  assert.equal(await detailValue('kind'), 'polygon');
  assert.equal(await page.locator('dialog[open]').count(), 0);
  const previewPoint = await point(page, .68, .32);
  await page.mouse.move(previewPoint.x, previewPoint.y);
  await details.getByText('Reception', { exact: true }).waitFor();
  await assertInfoBesideAnnotation(stage, stage.locator('[data-annotation-id="2"] ellipse'), details);
  assert.equal(await polygonInfo.getAttribute('aria-pressed'), 'true');
  assert.equal(await details.locator('[data-annotation-info-field="area"]').isVisible(), false);
  await page.mouse.move(blankPoint.x, blankPoint.y);
  await details.getByText('Updated synthetic zone', { exact: true }).waitFor();
  assert.equal(await detailValue('area'), 'Example workshop');
  const initialOverlay = await assertInfoBesideAnnotation(stage, polygonOutline, details);
  const zoomIn = page.getByRole('button', { name: 'Zoom in' });
  await zoomIn.click();
  await zoomIn.click();
  await zoomIn.click();
  const zoomedOverlay = await assertInfoBesideAnnotation(stage, polygonOutline, details);
  assert.notDeepEqual([zoomedOverlay.x, zoomedOverlay.y], [initialOverlay.x, initialOverlay.y]);
  const panOffset = () => stage.evaluate((element) => element.style.getPropertyValue('--sheet-x'));
  const beforePan = await panOffset();
  await drag(page, [.39, .35], [.48, .35]);
  assert.notEqual(await panOffset(), beforePan);
  const pannedOverlay = await assertInfoBesideAnnotation(stage, polygonOutline, details);
  assert.notDeepEqual([pannedOverlay.x, pannedOverlay.y], [zoomedOverlay.x, zoomedOverlay.y]);
  await stage.press('0');
  await polygonInfo.press('Enter');
  await details.waitFor({ state: 'hidden' });
  await polygonInfo.press('Space');
  await details.waitFor({ state: 'visible' });
  assert.equal(writes.length, writesBeforeInfo);

  await page.getByRole('button', { name: 'Select', exact: true }).click();
  assert.equal(await details.isVisible(), false);
  const moveResponse = page.waitForResponse((response) => response.url().endsWith('/annotations/1') && response.request().method() === 'POST');
  await drag(page, [.2, .27], [.25, .3]);
  await moveResponse;
  closeTo(records.get(1).geometry.x, .17);
  closeTo(records.get(1).geometry.y, .19);

  const ovalCentre = await point(page, .68, .32);
  await page.mouse.click(ovalCentre.x, ovalCentre.y);
  const resizeHandle = await page.locator('[data-annotation-id="2"] [data-handle="se"]').boundingBox();
  await page.mouse.move(resizeHandle.x + resizeHandle.width / 2, resizeHandle.y + resizeHandle.height / 2);
  await page.mouse.down();
  const resizeResponse = page.waitForResponse((response) => response.url().endsWith('/annotations/2') && response.request().method() === 'POST');
  await page.mouse.move(resizeHandle.x + 28, resizeHandle.y + 22, { steps: 5 });
  await page.mouse.up();
  await resizeResponse;
  assert.ok(records.get(2).geometry.width > .24 && records.get(2).geometry.height > .28);

  const polygonCentre = await point(page, .36, .75);
  await page.mouse.click(polygonCentre.x, polygonCentre.y);
  const vertex = await page.locator('[data-annotation-id="3"] [data-vertex="0"]').boundingBox();
  await page.mouse.move(vertex.x + vertex.width / 2, vertex.y + vertex.height / 2);
  await page.mouse.down();
  const vertexResponse = page.waitForResponse((response) => response.url().endsWith('/annotations/3') && response.request().method() === 'POST');
  await page.mouse.move(vertex.x - 12, vertex.y - 15, { steps: 5 });
  await page.mouse.up();
  await vertexResponse;
  assert.notDeepEqual(records.get(3).geometry.points[0], fixture.annotations[2].geometry.points[0]);

  const updatedPolygon = await point(page, .55, .65);
  await page.mouse.click(updatedPolygon.x, updatedPolygon.y);
  await page.getByRole('button', { name: 'Delete', exact: true }).click();
  const confirmation = page.getByRole('dialog').filter({ hasText: 'Delete this annotation?' });
  await confirmation.getByRole('button', { name: 'Delete annotation' }).click();
  await page.waitForFunction(() => !document.querySelector('[data-annotation-id="6"]'));
  assert.equal(writes.at(-1).delete, true);

  await stage.focus();
  await stage.press('=');
  await page.getByRole('button', { name: 'Pan', exact: true }).click();
  await drag(page, [.5, .4], [.55, .43]);
  await page.setViewportSize({ width: 1100, height: 850 });
  await page.getByRole('button', { name: 'Crosshair', exact: true }).click();
  await drag(page, [.34, .35], [.5, .55]);
  await page.waitForFunction(() => document.querySelector('[data-annotation-id="7"]'));
  write = writes.at(-1);
  closeTo(write.body.geometry.x, .34);
  closeTo(write.body.geometry.y, .35);
  closeTo(write.body.geometry.width, .16);
  closeTo(write.body.geometry.height, .2);

  await crosshair.click();
  const heldRead = holdResponse();
  nextReadGate = heldRead.pending;
  try {
    const read = page.waitForRequest((request) => request.method() === 'GET' && request.url().endsWith('/annotations'));
    await nextDrawing.click();
    await read;
    await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
    assert.equal(await crosshair.isDisabled(), true, 'Drawing tools became usable before the annotation list loaded.');
    assert.equal(await pan.isEnabled(), true, 'Loading annotations disabled the Pan button.');
    const savedCount = writes.length;
    const placement = await point(page, .5, .5);
    await page.mouse.click(placement.x, placement.y);
    assert.equal(writes.length, savedCount, 'A click started a save while annotations were loading.');
  } finally {
    heldRead.release();
  }
  await waitForAnnotationList(page);
  assert.equal(await page.locator('[data-annotation-id]').count(), 0);
  assert.equal(await crosshair.isEnabled(), true);
  await page.goBack();
  await waitForAnnotationList(page);
  assert.equal(await page.locator('[data-annotation-id]').count(), records.size);

  const heldWrite = holdResponse();
  const expectedId = nextId;
  nextWriteGate = heldWrite.pending;
  try {
    const writing = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/annotations'));
    await crosshair.click();
    await drag(page, [.45, .55], [.53, .64]);
    await writing;
    await nextDrawing.click();
    await waitForAnnotationList(page);
    assert.equal(await crosshair.isEnabled(), true, 'A save on another drawing disabled this drawing’s tools.');
    const readCount = reads.length;
    await page.goBack();
    await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
    assert.equal(await crosshair.isDisabled(), true, 'Returning to a drawing with a pending save enabled edits prematurely.');
    assert.equal(reads.length, readCount, 'Returning to a drawing requested stale annotation data while it was saving.');
  } finally {
    heldWrite.release();
  }
  await waitForAnnotationList(page);
  assert.equal(await page.locator('[data-annotation-id="' + expectedId + '"]').count(), 1, 'The saved annotation disappeared after navigating.');
  assert.equal(await crosshair.isEnabled(), true, 'The annotation toolbar stayed disabled after navigation and a save.');

  await stage.focus();
  await stage.press('0');
  await pan.click();
  const badge = stage.locator('[data-annotation-last-seen-badge]');
  const clearMarker = contextMenu.getByRole('menuitem', { name: 'Clear Last Seen' });
  const firstMarkerPoint = await point(page, .25, .3);
  await page.mouse.click(firstMarkerPoint.x, firstMarkerPoint.y, { button: 'right' });
  await editFromMenu.click();
  assert.equal(await editor.getByLabel('Label').inputValue(), 'Assembly point');
  await editor.getByRole('button', { name: 'Cancel', exact: true }).click();
  assert.equal(await pan.getAttribute('aria-pressed'), 'true');
  await page.mouse.click(firstMarkerPoint.x, firstMarkerPoint.y, { button: 'right' });
  await setMarker.click();
  await badge.waitFor({ state: 'visible' });
  assert.equal(await badge.textContent(), 'Last Seen');
  assert.equal(lastSeen.annotation_id, 1);
  await stage.locator('[data-annotation-id="1"]').press('Shift+F10');
  await clearMarker.waitFor();
  await clearMarker.press('Escape');
  await contextMenu.waitFor({ state: 'hidden' });
  assert.equal(await badge.isVisible(), true);
  await info.click();
  await page.mouse.move(firstMarkerPoint.x, firstMarkerPoint.y);
  await details.locator('[data-annotation-info-field="last_seen"] dd').waitFor({ state: 'visible' });

  await nextDrawing.click();
  await waitForAnnotationList(page);
  assert.equal(await badge.isVisible(), false);
  await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
  await crosshair.click();
  const secondMarkerId = nextId;
  await drag(page, [.24, .4], [.39, .58]);
  await stage.locator(`[data-annotation-id="${secondMarkerId}"]`).waitFor();
  await pan.click();
  const secondMarkerPoint = await point(page, .31, .49);
  await page.mouse.click(secondMarkerPoint.x, secondMarkerPoint.y, { button: 'right' });
  await setMarker.click();
  await badge.waitFor({ state: 'visible' });
  assert.equal(lastSeen.annotation_id, secondMarkerId);
  await page.getByRole('button', { name: 'Previous drawing' }).click();
  await waitForAnnotationList(page);
  assert.equal(await badge.isVisible(), false, 'Replacing the marker left the old drawing marked.');
  await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
  const replacementPoint = await point(page, .25, .3);
  await page.mouse.click(replacementPoint.x, replacementPoint.y, { button: 'right' });
  await setMarker.click();
  await badge.waitFor({ state: 'visible' });
  assert.deepEqual(markerWrites, [{ id: 1, marked: true }, { id: secondMarkerId, marked: true }, { id: 1, marked: true }]);

  const categoryFilter = page.getByRole('combobox', { name: 'Filter annotations by category' });
  const shownAnnotations = () => stage.locator('[data-annotation-id]').evaluateAll((elements) => elements.map((element) => Number(element.dataset.annotationId)));
  await categoryFilter.selectOption({ label: 'Checklist' });
  assert.deepEqual(await shownAnnotations(), [1]);
  assert.equal(await badge.isVisible(), true);
  await categoryFilter.selectOption({ label: 'Uncategorised' });
  assert.equal((await shownAnnotations()).includes(1), false);
  assert.equal(await badge.isVisible(), false);
  await categoryFilter.selectOption('');

  const manageCategories = page.getByRole('button', { name: 'Manage categories' });
  const categoryManager = page.getByRole('dialog', { name: 'Annotation categories' });
  const categoryName = categoryManager.getByLabel('Category name');
  const saveCategory = categoryManager.getByRole('button', { name: 'Save category' });
  const categoryOption = (name) => categoryFilter.locator('option').filter({ hasText: name });
  await manageCategories.click();
  await categoryName.fill('Reference notes');
  await saveCategory.click();
  await categoryOption('Reference notes').waitFor({ state: 'attached' });
  const categoryId = await categoryOption('Reference notes').getAttribute('value');
  assert.equal(await categoryManager.getByRole('combobox', { name: 'Category to edit' }).inputValue(), categoryId);
  await categoryName.fill('Review notes');
  await saveCategory.click();
  await categoryOption('Review notes').waitFor({ state: 'attached' });
  await categoryManager.getByRole('button', { name: 'Close', exact: true }).click();

  const assignedAnnotation = stage.locator('[data-annotation-id="2"]');
  await page.getByRole('button', { name: 'Select', exact: true }).click();
  await stage.locator('[data-annotation-id="1"]').press('Enter');
  await assignedAnnotation.locator('ellipse').click({ button: 'right' });
  await editFromMenu.click();
  assert.equal(await editor.getByLabel('Label').inputValue(), 'Reception');
  await editor.getByRole('combobox', { name: 'Category', exact: true }).selectOption(categoryId);
  await editor.getByRole('button', { name: 'Save annotation' }).click();
  await editor.waitFor({ state: 'hidden' });
  assert.equal(writes.at(-1).id, 2);
  assert.equal(writes.at(-1).body.category_id, Number(categoryId));
  await categoryFilter.selectOption(categoryId);
  assert.deepEqual(await shownAnnotations(), [2]);
  await info.click();
  await assignedAnnotation.press('Enter');
  assert.equal(await detailValue('category'), 'Review notes');
  await nextDrawing.click();
  await waitForAnnotationList(page);
  assert.equal(await categoryFilter.inputValue(), categoryId);
  assert.deepEqual(await shownAnnotations(), []);
  await page.getByText('No matching annotations on this drawing.', { exact: false }).waitFor();
  await page.getByRole('button', { name: 'Previous drawing' }).click();
  await waitForAnnotationList(page);
  assert.deepEqual(await shownAnnotations(), [2]);

  await manageCategories.click();
  await categoryManager.getByRole('combobox', { name: 'Category to edit' }).selectOption(categoryId);
  await categoryManager.getByRole('button', { name: 'Delete category' }).click();
  await page.getByRole('dialog').filter({ hasText: 'Delete this category?' }).getByRole('button', { name: 'Delete category' }).click();
  await categoryOption('Review notes').waitFor({ state: 'detached' });
  await waitForAnnotationList(page);
  await categoryManager.getByRole('button', { name: 'Close', exact: true }).click();
  await assignedAnnotation.waitFor({ state: 'visible' });
  assert.equal(records.get(2).category_id, null);
  assert.equal(await categoryFilter.inputValue(), '');

  if (process.env.ERC_SCHEMATIC_QA_OUTPUT) await page.screenshot({ path: resolve(process.env.ERC_SCHEMATIC_QA_OUTPUT, 'annotations-desktop.png') });
  const writeCount = writes.length;
  await page.goto(origin + '/read-only');
  await page.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
  assert.equal(await page.locator('[data-annotation-id]').count(), 3);
  assert.deepEqual(await toolNames(), ['Pan', 'Info']);
  assert.equal(await page.locator('[data-schematic-annotation-dialog]').count(), 0);
  assert.equal(await page.locator('[data-annotation-menu]').count(), 0);
  assert.equal(await manageCategories.count(), 0);
  await categoryFilter.selectOption({ label: 'Checklist' });
  assert.deepEqual(await shownAnnotations(), [1]);
  await categoryFilter.selectOption('');
  await badge.waitFor({ state: 'visible' });
  await info.click();
  const readerPoint = await point(page, .24, .3);
  await page.mouse.move(readerPoint.x, readerPoint.y);
  await details.getByText('Assembly point', { exact: true }).waitFor();
  await page.mouse.click(readerPoint.x, readerPoint.y);
  assert.equal(await detailValue('label'), 'Assembly point');
  assert.equal(await detailValue('area'), 'Example hall');
  assert.equal(await detailValue('secondary_area'), 'Example entrance');
  assert.equal(await detailValue('category'), 'Checklist');
  await page.mouse.click(readerPoint.x, readerPoint.y);
  await details.waitFor({ state: 'hidden' });
  const readerCrosshair = await point(page, .21, .27);
  await page.mouse.move(readerCrosshair.x, readerCrosshair.y);
  assert.equal(await details.isVisible(), false, 'Moving within a deselected annotation reopened its overlay.');
  const readerBlank = await point(page, .39, .35);
  await page.mouse.move(readerBlank.x, readerBlank.y);
  await page.mouse.move(readerCrosshair.x, readerCrosshair.y);
  await details.getByText('Assembly point', { exact: true }).waitFor();
  await nextDrawing.click();
  await waitForAnnotationList(page);
  assert.equal(await details.isVisible(), false);
  assert.equal(writes.length, writeCount);
  assert.deepEqual(errors, []);
  await page.close();

  const mobile = await browser.newPage({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, reducedMotion: 'reduce' });
  await serve(mobile);
  await mobile.goto(origin + '/tools/schematics');
  await mobile.waitForFunction(() => document.querySelector('[data-schematic-stage]').getAttribute('aria-busy') === 'false');
  assert.equal(await mobile.locator('[data-annotation-id]').count(), 3);
  assert.equal(await mobile.locator('[data-schematic-workspace]').evaluate((element) => element.scrollWidth <= element.clientWidth + 1), true);
  await mobile.getByRole('button', { name: 'Info', exact: true }).tap();
  await mobile.locator('[data-annotation-id="1"]').evaluate((element) => element.scrollIntoView({ block: 'center' }));
  const touchPoint = await point(mobile, .21, .27);
  await mobile.touchscreen.tap(touchPoint.x, touchPoint.y);
  const mobileDetails = mobile.locator('[data-schematic-annotation-info]');
  await mobileDetails.waitFor({ state: 'visible' });
  assert.equal(await mobileDetails.locator('[data-annotation-info-field="label"] dd').textContent(), 'Assembly point');
  const mobileStage = mobile.locator('[data-schematic-stage]');
  const mobileBadge = mobileStage.locator('[data-annotation-last-seen-badge]');
  const crosshairHit = mobileStage.locator('[data-annotation-id="1"] rect');
  await assertInfoBesideAnnotation(mobileStage, crosshairHit, mobileDetails, mobileBadge);
  for (let step = 0; step < 4; step++) await mobileStage.press('=');
  await mobileDetails.waitFor({ state: 'hidden' });
  await mobileStage.press('0');
  await mobileDetails.waitFor({ state: 'visible' });
  await assertInfoBesideAnnotation(mobileStage, crosshairHit, mobileDetails, mobileBadge);
  const pinnedTouchPoint = await point(mobile, .21, .27);
  await mobile.touchscreen.tap(pinnedTouchPoint.x, pinnedTouchPoint.y);
  await mobileDetails.waitFor({ state: 'hidden' });
  const reception = mobileStage.locator('[data-annotation-id="2"] ellipse');
  await reception.scrollIntoViewIfNeeded();
  const receptionPoint = await point(mobile, .68, .32);
  await mobile.touchscreen.tap(receptionPoint.x, receptionPoint.y);
  await mobileDetails.getByText('Reception', { exact: true }).waitFor();
  const edgeOverlay = await assertInfoBesideAnnotation(mobileStage, reception, mobileDetails);
  assert.ok(edgeOverlay.x + edgeOverlay.width <= (await reception.boundingBox()).x);
  await mobile.setViewportSize({ width: 320, height: 844 });
  const mobilePolygon = mobileStage.locator('[data-annotation-id="3"] polygon');
  await mobilePolygon.evaluate((element) => element.scrollIntoView({ block: 'center' }));
  const polygonPoint = await point(mobile, .36, .75);
  await mobile.touchscreen.tap(polygonPoint.x, polygonPoint.y);
  await mobileDetails.getByText('Synthetic zone', { exact: true }).waitFor();
  const narrowOverlay = await assertInfoBesideAnnotation(mobileStage, mobilePolygon, mobileDetails);
  const mobilePolygonBounds = await mobilePolygon.boundingBox();
  assert.ok(narrowOverlay.y >= mobilePolygonBounds.y + mobilePolygonBounds.height);
  const mobileActions = mobile.getByRole('button', { name: 'Annotation actions' });
  await mobileActions.tap();
  await mobile.getByRole('menuitem', { name: 'Edit annotation' }).tap();
  const mobileEditor = mobile.locator('[data-schematic-annotation-dialog]');
  assert.equal(await mobileEditor.getByLabel('Label').inputValue(), 'Synthetic zone');
  await mobileEditor.getByRole('button', { name: 'Close', exact: true }).tap();
  assert.equal(await mobile.getByRole('button', { name: 'Info', exact: true }).getAttribute('aria-pressed'), 'true');
  await mobileActions.tap();
  await mobile.getByRole('menuitem', { name: 'Set as Last Seen' }).tap();
  const mobileMarkerTime = mobileDetails.locator('[data-annotation-info-field="last_seen"] dd');
  await mobileMarkerTime.waitFor({ state: 'visible' });
  assert.equal(lastSeen.annotation_id, 3);
  await mobileActions.tap();
  await mobile.getByRole('menuitem', { name: 'Clear Last Seen' }).tap();
  await mobileBadge.waitFor({ state: 'hidden' });
  assert.equal(lastSeen, null);
  await mobile.getByRole('button', { name: 'Polygon', exact: true }).click();
  assert.equal(await mobile.getByRole('button', { name: 'Polygon', exact: true }).getAttribute('aria-pressed'), 'true');
  assert.equal(await mobileDetails.isVisible(), false);
  await mobile.getByRole('button', { name: 'Manage categories' }).tap();
  const mobileCategories = mobile.getByRole('dialog', { name: 'Annotation categories' });
  await mobileCategories.getByRole('combobox', { name: 'Category to edit' }).selectOption({ label: 'Checklist' });
  assert.equal(await mobileCategories.getByLabel('Category name').inputValue(), 'Checklist');
  assert.equal(await mobileCategories.getByRole('button', { name: 'Delete category' }).isVisible(), true);
  assert.equal(await mobileCategories.evaluate((element) => element.scrollWidth <= element.clientWidth + 1), true);
  await mobileCategories.getByRole('button', { name: 'Close', exact: true }).tap();
  if (process.env.ERC_SCHEMATIC_QA_OUTPUT) await mobile.screenshot({ path: resolve(process.env.ERC_SCHEMATIC_QA_OUTPUT, 'annotations-mobile.png') });
  await mobile.close();
  console.log('Schematic annotations passed editing, categories, anchored Info overlays and Last Seen across drawings, right-click, keyboard and touch.');
} finally {
  await browser.close();
}

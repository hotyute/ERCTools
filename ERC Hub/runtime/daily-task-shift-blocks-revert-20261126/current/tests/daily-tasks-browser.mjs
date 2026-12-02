import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir, mkdtemp, unlink, rmdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const artifacts = join(root, 'runtime', 'daily-tasks-20261108');
await mkdir(artifacts, { recursive: true });
const folder = await mkdtemp(join(artifacts, 'browser-'));
const database = join(folder, 'tasks.sqlite');
const php = 'D:/Tools/php-8.5.11/php.exe';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const env = { ...process.env, ERC_DAILY_TASK_TEST_DB: database };
execFileSync(php, ['tests/daily-tasks-router.php'], { cwd: root, env });
const base = 'http://127.0.0.1:18961';
const server = spawn(php, ['-S', '127.0.0.1:18961', '-t', 'public', 'tests/daily-tasks-router.php'], {
  cwd: root, env, stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true,
});
let output = '';
server.stderr.on('data', chunk => { output += chunk; });
let browser;
const errors = [];
const route = base + '/resources/daily-tasks';

try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/api/daily-tasks')).ok) break; } catch { /* Wait for PHP startup. */ }
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  async function pageFor(user, width) {
    const page = await browser.newPage({ viewport: { width, height: 920 }, extraHTTPHeaders: { 'X-Test-User': String(user) } });
    page.setDefaultTimeout(8000);
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(route);
    await page.locator('[data-daily-list] > *').first().waitFor();
    return page;
  }

  const admin = await pageFor(1, 1440);
  const alice = await pageFor(2, 390);
  const taskViewTabs = admin.locator('.section-tabs[aria-label="Daily Tasks views"]');
  const taskLayoutSwitch = admin.locator('.daily-task-layout[aria-label="Daily Tasks layout"]');
  assert.deepEqual(await taskViewTabs.getByRole('link').allTextContents(), ['My Tasks', 'Team Tasks', 'Recurring']);
  assert.equal(await taskViewTabs.locator('[aria-current="page"]').textContent(), 'My Tasks');
  assert.equal(await taskViewTabs.getByRole('link', { name: 'Team Tasks' }).evaluate(link =>
    getComputedStyle(link).borderTopStyle === 'solid' && getComputedStyle(link).borderTopColor !== 'rgba(0, 0, 0, 0)'), true);
  assert.equal(await taskLayoutSwitch.getAttribute('class'), 'daily-task-tabs daily-task-layout');
  assert.equal(await taskLayoutSwitch.locator('[aria-current="page"]').textContent(), 'Checklist');
  assert.equal(await alice.getByRole('link', { name: 'Team Tasks', exact: true }).count(), 0);
  await alice.getByText('Live updates on', { exact: true }).waitFor();
  assert.equal(await admin.locator('#resources-submenu a[data-site-nav-id="daily-tasks"]').getAttribute('class'), 'active');
  await admin.getByRole('link', { name: 'Team Tasks', exact: true }).click();
  assert.equal(await taskViewTabs.locator('[aria-current="page"]').textContent(), 'Team Tasks');
  const shiftBadgeColours = badge => badge.evaluate(element => {
    const { backgroundColor, color } = getComputedStyle(element);
    return [backgroundColor, color];
  });
  const shiftBadge = code => admin.locator('.daily-task-shift-code').filter({ hasText: code });
  const dayColours = ['rgb(244, 211, 94)', 'rgb(95, 71, 0)'];
  assert.deepEqual(await shiftBadgeColours(shiftBadge('D/CS')), dayColours);
  assert.deepEqual(await shiftBadgeColours(shiftBadge('N')), ['rgb(239, 100, 97)', 'rgb(116, 41, 39)']);
  await admin.locator('[data-daily-new]').click();
  const taskForm = admin.locator('[data-daily-editor]');
  const scope = taskForm.getByLabel('Assign To');
  const people = taskForm.getByRole('group', { name: 'Choose People' });
  const shiftType = taskForm.getByLabel('Rota Shift Type', { exact: true });
  const shiftTypes = taskForm.getByRole('group', { name: 'Choose Shift Types' });
  const taskLink = taskForm.getByRole('textbox', { name: 'Task Link (optional)', exact: true });
  const openInNewTab = taskForm.getByRole('checkbox', { name: 'Open in New Tab', exact: true });
  const instructionFormat = taskForm.getByRole('toolbar', { name: 'Instructions Formatting', exact: true });
  const instructionInput = taskForm.getByRole('textbox', { name: 'Instructions', exact: true });
  const formatBold = instructionFormat.getByRole('button', { name: 'Bold', exact: true });
  const styleOf = locator => locator.evaluate(element => {
    const style = getComputedStyle(element);
    return { weight: style.fontWeight, italic: style.fontStyle, decoration: style.textDecorationLine, align: style.textAlign, color: style.color, size: style.fontSize };
  });
  const normalTextSize = (await styleOf(instructionInput)).size;
  const checklistTextSize = await admin.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--font-caption').trim());
  const selectText = (locator, text) => locator.evaluate((element, text) => {
    element.focus();
    const nodes = [];
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) nodes.push(walker.currentNode);
    const start = nodes.map(node => node.textContent).join('').indexOf(text);
    if (start < 0) throw new Error('Selection text not found: ' + text);
    let offset = 0;
    const range = document.createRange();
    for (const node of nodes) {
      const next = offset + node.length;
      if (start >= offset && start < next) range.setStart(node, start - offset);
      if (start + text.length > offset && start + text.length <= next) { range.setEnd(node, start + text.length - offset); break; }
      offset = next;
    }
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
  }, text);
  const fragmentStyle = (locator, text) => locator.evaluate((element, text) => {
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      if (!walker.currentNode.textContent.includes(text)) continue;
      const target = walker.currentNode.parentElement;
      const style = getComputedStyle(target);
      let underline = false;
      for (let ancestor = target; ancestor && element.contains(ancestor); ancestor = ancestor.parentElement) {
        underline ||= getComputedStyle(ancestor).textDecorationLine.includes('underline');
      }
      return { weight: style.fontWeight, italic: style.fontStyle, decoration: underline ? 'underline' : 'none', color: style.color, size: style.fontSize };
    }
    throw new Error('Styled text not found: ' + text);
  }, text);
  assert.equal(await instructionFormat.locator('input[type="number"]').count(), 0, 'Instruction formatting must not have text size controls.');
  assert.equal(await taskForm.locator('[data-text-format-preview]').count(), 0, 'The input itself must show formatting, not a separate preview.');
  assert.ok(await instructionFormat.locator('button:visible').evaluateAll(buttons => buttons.every(button => button.getBoundingClientRect().width >= 28)),
    'Desktop formatting buttons must have a clear click target.');
  assert.ok((await instructionFormat.boundingBox()).height <= 42, 'Desktop formatting must fit one compact toolbar row.');
  await taskForm.getByLabel('Task Title').fill('Review the Handover');
  await taskForm.getByLabel('Instructions', { exact: true }).fill('Check the shift handover folder and verify the latest notes.');
  await selectText(instructionInput, 'Check');
  await formatBold.click();
  await selectText(instructionInput, 'shift handover');
  await instructionFormat.getByRole('button', { name: 'Italic', exact: true }).click();
  await selectText(instructionInput, 'latest notes.');
  await instructionFormat.getByRole('button', { name: 'Underline', exact: true }).click();
  const colourTrigger = instructionFormat.getByRole('button', { name: 'Text colour', exact: true });
  const palette = taskForm.getByRole('dialog', { name: 'Text colour palette', exact: true });
  const swatches = palette.locator('[data-colour-palette-value]');
  await colourTrigger.click();
  await palette.waitFor();
  assert.equal(await swatches.count(), 12, 'The shared palette must provide twelve standard colours.');
  assert.deepEqual(await swatches.evaluateAll(buttons => buttons.map(button => [button.getAttribute('aria-label'), button.dataset.colourPaletteValue])), [
    ['Black', '#000000'], ['Grey', '#808080'], ['White', '#FFFFFF'], ['Red', '#FF0000'],
    ['Orange', '#FFA500'], ['Yellow', '#FFFF00'], ['Lime', '#00FF00'], ['Green', '#008000'],
    ['Cyan', '#00FFFF'], ['Blue', '#0000FF'], ['Purple', '#800080'], ['Magenta', '#FF00FF'],
  ], 'Presets must use the standard named colours, not darker custom shades.');
  const paletteBounds = await palette.boundingBox();
  assert.equal(paletteBounds.width, 154, 'The palette must retain its original width.');
  assert.ok(paletteBounds.height <= 148, 'The extra swatches must fit the original palette height.');
  assert.ok(await swatches.evaluateAll(buttons => buttons.every(button => {
    const bounds = button.getBoundingClientRect();
    return Math.abs(bounds.width - bounds.height) < 1 && bounds.width === 26;
  })), 'Preset colours must be smaller, 26px square swatches.');
  const customColour = palette.getByRole('button', { name: 'Custom colour…', exact: true });
  assert.ok(await customColour.evaluate(button => {
    const bounds = button.getBoundingClientRect();
    const grid = button.parentElement.querySelector('.colour-palette-swatches').getBoundingClientRect();
    return bounds.top >= grid.bottom && bounds.width > bounds.height;
  }), 'The native colour picker must have a rectangular button below the swatches.');
  await taskForm.screenshot({ path: join(artifacts, 'daily-task-colour-palette-desktop.png') });
  await palette.getByRole('button', { name: 'Blue', exact: true }).click();
  await palette.waitFor({ state: 'hidden' });
  assert.equal((await fragmentStyle(instructionInput, 'latest notes.')).color, 'rgb(0, 0, 255)');
  assert.equal((await fragmentStyle(instructionInput, 'folder')).color, 'rgb(88, 107, 125)', 'A swatch must colour only the selected text.');
  await colourTrigger.click();
  const selectedBlue = palette.getByRole('button', { name: 'Blue', exact: true });
  assert.equal(await selectedBlue.getAttribute('aria-pressed'), 'true');
  await selectedBlue.press('ArrowUp');
  assert.equal(await admin.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Yellow', 'Vertical navigation must follow the four-column grid.');
  await admin.keyboard.press('ArrowDown');
  assert.equal(await admin.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Blue');
  await selectedBlue.press('ArrowRight');
  assert.equal(await admin.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Purple');
  await admin.keyboard.press('Enter');
  assert.equal((await fragmentStyle(instructionInput, 'latest notes.')).color, 'rgb(128, 0, 128)');
  await colourTrigger.click();
  await admin.keyboard.press('Escape');
  await palette.waitFor({ state: 'hidden' });
  assert.equal(await taskForm.isVisible(), true, 'Escape must dismiss the palette, not the task editor.');
  await colourTrigger.click();
  const nativeColour = palette.locator('[data-colour-palette-input]');
  await nativeColour.evaluate(input => {
    window.testNativeColourPickerCalls = 0;
    input.showPicker = () => { window.testNativeColourPickerCalls++; };
  });
  await customColour.click();
  assert.equal(await admin.evaluate(() => window.testNativeColourPickerCalls), 1, 'Custom colour must invoke the native colour picker.');
  await nativeColour.fill('#8b3f72');
  await palette.waitFor({ state: 'hidden' });
  await instructionFormat.getByLabel('Alignment', { exact: true }).selectOption('center');
  assert.equal((await fragmentStyle(instructionInput, 'Check')).weight, '700');
  assert.equal((await fragmentStyle(instructionInput, 'folder')).weight, '400');
  assert.equal((await fragmentStyle(instructionInput, 'shift handover')).italic, 'italic');
  assert.equal((await fragmentStyle(instructionInput, 'latest notes.')).color, 'rgb(139, 63, 114)');
  assert.equal((await fragmentStyle(instructionInput, 'latest notes.')).decoration, 'underline');
  assert.equal((await styleOf(instructionInput)).size, normalTextSize);
  assert.equal(await instructionInput.innerText(), 'Check the shift handover folder and verify the latest notes.',
    'Formatting the input must not replace or trim its value.');
  await taskForm.screenshot({ path: join(artifacts, 'daily-task-instructions-desktop.png') });
  assert.equal(await scope.inputValue(), 'shared');
  assert.equal(await shiftType.inputValue(), '');
  assert.equal(await shiftTypes.isVisible(), false);
  await shiftType.selectOption({ label: 'Office - Day (D)' });
  assert.equal(await shiftTypes.isVisible(), false);
  await scope.selectOption('selected');
  assert.deepEqual(await people.getByRole('checkbox').evaluateAll(choices => choices.map(choice => choice.parentElement.textContent)), ['Alice · Office - Day']);
  await people.getByRole('checkbox', { name: 'Alice · Office - Day', exact: true }).check();
  assert.equal(await openInNewTab.isDisabled(), true);
  await taskLink.fill('javascript:alert(1)');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.getByRole('alert').filter({ hasText: 'Enter a valid http:// or https:// address' }).waitFor();
  assert.equal(await admin.locator('.daily-task-row').filter({ hasText: 'Review the Handover' }).count(), 0);
  const handoverLink = '/rota?view=handover#folder';
  await taskLink.fill(handoverLink);
  await openInNewTab.check();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.getByText('Review the Handover', { exact: true }).waitFor();

  await alice.getByRole('checkbox', { name: 'Review the Handover' }).waitFor();
  const aliceHandover = alice.locator('.daily-task-row').filter({ hasText: 'Review the Handover' });
  const handoverInstructions = aliceHandover.locator('.daily-task-instructions');
  assert.equal((await fragmentStyle(handoverInstructions, 'Check')).weight, '700');
  assert.equal((await fragmentStyle(handoverInstructions, 'folder')).weight, '400');
  assert.deepEqual(await fragmentStyle(handoverInstructions, 'latest notes.'), {
    weight: '400', italic: 'normal', decoration: 'underline', color: 'rgb(139, 63, 114)', size: checklistTextSize,
  }, 'Different words must retain their independent styles after saving.');
  const aliceLink = aliceHandover.getByRole('link', { name: 'Open Link for Review the Handover (opens in a new tab)', exact: true });
  assert.equal(await aliceLink.getAttribute('href'), handoverLink);
  assert.ok(await aliceLink.evaluate(link => {
    const badge = link.parentElement.querySelector('.daily-task-status');
    return badge && (link.compareDocumentPosition(badge) & Node.DOCUMENT_POSITION_FOLLOWING);
  }), 'Open Link must come before the task status.');
  const [destination] = await Promise.all([alice.context().waitForEvent('page', { timeout: 8000 }), aliceLink.click()]);
  await destination.waitForURL(base + handoverLink);
  assert.equal(await destination.evaluate(() => window.opener), null, 'A destination opened in a new tab must not be able to control the Hub tab.');
  await destination.close();
  assert.equal(await aliceHandover.getByRole('checkbox').isChecked(), false, 'Following a link must not check off a task.');

  const adminHandover = admin.locator('.daily-task-row').filter({ hasText: 'Review the Handover' });
  await adminHandover.getByRole('button', { name: 'Edit', exact: true }).click();
  await selectText(instructionInput, 'Check');
  assert.equal(await formatBold.getAttribute('aria-pressed'), 'true');
  assert.equal((await fragmentStyle(instructionInput, 'latest notes.')).decoration, 'underline', 'Reopening a task must restore individual text styles.');
  assert.equal(await taskLink.inputValue(), handoverLink);
  assert.equal(await openInNewTab.isChecked(), true);
  const absoluteLink = base + '/handover-guide#steps';
  await taskLink.fill(absoluteLink);
  await openInNewTab.uncheck();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const sameTabLink = aliceHandover.getByRole('link', { name: 'Open Link for Review the Handover', exact: true });
  await sameTabLink.waitFor();
  assert.equal(await sameTabLink.getAttribute('target'), null);
  await Promise.all([alice.waitForURL(absoluteLink), sameTabLink.click()]);
  await alice.goBack();
  assert.equal(await aliceHandover.getByRole('checkbox').isChecked(), false);

  await adminHandover.getByRole('button', { name: 'Edit', exact: true }).click();
  await selectText(instructionInput, 'Check');
  await instructionFormat.getByRole('button', { name: 'Clear formatting', exact: true }).click();
  assert.equal(await formatBold.getAttribute('aria-pressed'), 'false');
  assert.equal((await fragmentStyle(instructionInput, 'latest notes.')).decoration, 'underline', 'Clearing one selection must not reset the rest of the instructions.');
  assert.equal((await styleOf(instructionInput)).size, normalTextSize);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await alice.waitForFunction(() => {
    const row = [...document.querySelectorAll('.daily-task-row')].find(row => row.textContent.includes('Review the Handover'));
    const walker = document.createTreeWalker(row.querySelector('.daily-task-instructions'), NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) if (walker.currentNode.textContent.includes('Check')) return getComputedStyle(walker.currentNode.parentElement).fontWeight === '400';
    return false;
  });
  assert.equal((await fragmentStyle(handoverInstructions, 'latest notes.')).decoration, 'underline');

  const skipTask = aliceHandover.getByRole('button', { name: 'Skip task', exact: true });
  const skipIcon = skipTask.locator('.daily-task-skip-icon');
  assert.equal(await skipTask.innerText(), '');
  assert.match(await skipIcon.evaluate(icon => getComputedStyle(icon).maskImage), /daily-task-skip\.png/);
  assert.ok((await fetch(base + '/assets/daily-task-skip.png')).ok);
  await alice.setViewportSize({ width: 320, height: 920 });
  assert.ok(await skipTask.evaluate(button => {
    const badge = button.nextElementSibling;
    if (!badge?.matches('.daily-task-status')) return false;
    const buttonBounds = button.getBoundingClientRect();
    const badgeBounds = badge.getBoundingClientRect();
    return buttonBounds.right <= badgeBounds.left && Math.abs((buttonBounds.top + buttonBounds.bottom) - (badgeBounds.top + badgeBounds.bottom)) <= 2;
  }), 'Keep Skip immediately to the left of the status badge on a narrow viewport.');
  await alice.setViewportSize({ width: 390, height: 920 });
  await skipTask.click();
  await aliceHandover.getByText('Skipped', { exact: true }).waitFor();
  await aliceHandover.locator('.daily-task-skip-mark').waitFor();
  assert.equal(await aliceHandover.getByRole('checkbox').count(), 0);
  assert.equal(await alice.locator('[data-daily-progress-text]').textContent(), '1 skipped');
  await admin.getByText(/^Skipped by Alice · .*\d{2}:\d{2}$/).waitFor();
  const discrepancy = admin.getByRole('dialog', { name: 'Flag Discrepancy' });
  const flag = adminHandover.getByRole('button', { name: 'Flag', exact: true });
  assert.equal(await flag.locator('svg').getAttribute('data-hub-icon'), 'flag');
  await flag.locator('svg').evaluate(icon => document.fonts.ready.then(() => {
    if (!icon.getBBox().width) throw new Error('Missing flag symbol');
  }));
  await flag.click();
  await discrepancy.getByText(/^Skipped by Alice/).waitFor();
  const report = 'Please confirm the handover was reviewed.';
  await discrepancy.getByRole('textbox', { name: /Note/ }).fill(report);
  await discrepancy.getByRole('button', { name: 'Flag', exact: true }).click();
  await discrepancy.waitFor({ state: 'hidden' });
  await adminHandover.getByText('Discrepancy Flagged', { exact: true }).waitFor();
  await aliceHandover.getByText(report, { exact: true }).waitFor();
  assert.equal(await aliceHandover.getByRole('button', { name: 'Flag', exact: true }).count(), 0);
  assert.equal(await aliceHandover.getByText('Skipped', { exact: true }).count(), 1);

  await alice.getByRole('button', { name: 'Open notifications', exact: true }).click();
  const notification = alice.locator('[data-notification-id]').filter({ hasText: 'Daily Task Discrepancy' });
  await notification.waitFor();
  const discrepancyLink = await notification.getAttribute('href');
  assert.ok(discrepancyLink.endsWith('#' + await aliceHandover.getAttribute('id')), 'The notification must point to the exact task.');
  await Promise.all([alice.waitForURL(url => url.hash.startsWith('#daily-task-')), notification.click()]);
  await aliceHandover.getByText(report, { exact: true }).waitFor();
  assert.equal(await aliceHandover.evaluate(row => row === document.activeElement), true, 'The notification should focus the flagged task.');
  await admin.getByRole('link', { name: 'Calendar', exact: true }).click();
  assert.equal(await taskLayoutSwitch.locator('[aria-current="page"]').textContent(), 'Calendar');
  const myCalendarUrl = new URL(await taskViewTabs.getByRole('link', { name: 'My Tasks' }).getAttribute('href'), admin.url());
  assert.equal(myCalendarUrl.searchParams.get('layout'), 'calendar');
  assert.equal(myCalendarUrl.searchParams.get('date'), new URL(admin.url()).searchParams.get('date'));
  const skippedDay = admin.locator('[data-daily-calendar-date].is-today');
  await skippedDay.getByText('1 Skipped', { exact: true }).waitFor();
  assert.equal(await skippedDay.locator('.daily-task-calendar-titles li.is-skipped').textContent(), 'Review the Handover');
  await skippedDay.click();
  await aliceHandover.getByRole('button', { name: 'Undo Skip', exact: true }).click();
  await skipTask.waitFor();
  await aliceHandover.getByText('Previous Discrepancy', { exact: true }).waitFor();
  await admin.getByText('0 of 1 completed', { exact: true }).waitFor();

  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Instructions', { exact: true }).fill('An unsaved draft');
  await instructionFormat.getByTitle('Bold', { exact: true }).click();
  assert.equal(await formatBold.getAttribute('aria-pressed'), 'true');
  await colourTrigger.click();
  await palette.getByRole('button', { name: 'Green', exact: true }).click();
  assert.equal(await formatBold.getAttribute('aria-pressed'), 'true', 'Choosing a colour must preserve pending bold formatting.');
  assert.equal(await colourTrigger.locator('span').evaluate(glyph => getComputedStyle(glyph, '::after').backgroundColor), 'rgb(0, 128, 0)',
    'The palette must show the colour selected for subsequent typing.');
  await instructionInput.pressSequentially('.');
  assert.equal((await fragmentStyle(instructionInput, '.')).color, 'rgb(0, 128, 0)');
  const priorRevision = await admin.locator('[data-live-module]').getAttribute('data-live-revision');
  await alice.getByRole('checkbox', { name: 'Review the Handover' }).check();
  await alice.getByText('Completed', { exact: true }).waitFor();
  await admin.waitForFunction(prior => Number(document.querySelector('[data-live-module]').dataset.liveRevision) > Number(prior), priorRevision);
  assert.equal(await taskForm.getByLabel('Instructions', { exact: true }).innerText(), 'An unsaved draft.');
  assert.equal(await formatBold.getAttribute('aria-pressed'), 'true', 'Live changes must not erase formatting in an unsaved task.');
  assert.equal(await admin.getByText('0 of 1 completed', { exact: true }).count(), 1);
  await taskForm.getByRole('button', { name: 'Close task editor', exact: true }).click();
  await admin.getByText('1 of 1 completed', { exact: true }).waitFor();

  const supervisor = await pageFor(4, 1440);
  await supervisor.getByRole('link', { name: 'Recurring', exact: true }).click();
  const bob = await pageFor(3, 320);
  await admin.getByRole('link', { name: 'Recurring', exact: true }).click();
  assert.equal(await taskViewTabs.locator('[aria-current="page"]').textContent(), 'Recurring');
  assert.equal(await taskLayoutSwitch.count(), 0);
  await admin.setViewportSize({ width: 320, height: 720 });
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Night Lock Check');
  assert.equal(await formatBold.getAttribute('aria-pressed'), 'false', 'Creating a new task must reset the previous editor formatting.');
  await taskLink.fill('/training#night-check');
  await openInNewTab.check();
  await shiftType.selectOption({ label: 'Shift Work - Night (N)' });
  await scope.selectOption('selected');
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).check();
  assert.ok(await taskForm.evaluate(dialog => {
    const bounds = dialog.getBoundingClientRect();
    return bounds.left >= 0 && bounds.right <= innerWidth + 1 && bounds.top >= 0 && bounds.bottom <= innerHeight + 1;
  }), 'Recurring editor must fit a 320px viewport.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const nightRule = admin.locator('.daily-task-rule').filter({ hasText: 'Night Lock Check' });
  assert.ok(await nightRule.locator('.daily-task-open-link').evaluate(link => link.nextElementSibling?.matches('.daily-task-status')),
    'Open Link must come before the recurring status.');
  await nightRule.getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await taskLink.inputValue(), '/training#night-check');
  assert.equal(await openInNewTab.isChecked(), true);
  await taskForm.getByLabel('Instructions', { exact: true }).fill('Check both doors before the handover.');
  await selectText(instructionInput, 'both doors');
  await instructionFormat.getByTitle('Italic', { exact: true }).click();
  await instructionFormat.getByLabel('Alignment', { exact: true }).selectOption('right');
  assert.ok(await taskForm.locator('.dialog-body').evaluate(body => body.scrollWidth <= body.clientWidth + 1),
    'Formatting controls must fit a 320px screen without horizontal scrolling.');
  assert.ok(await instructionFormat.locator('button:visible').evaluateAll(buttons => buttons.every(button => button.getBoundingClientRect().width >= 28)),
    'Mobile formatting buttons must keep their click targets.');
  assert.ok((await instructionFormat.boundingBox()).height <= 42, 'Formatting must fit one compact row even on a 320px screen.');
  await instructionFormat.scrollIntoViewIfNeeded();
  await colourTrigger.click();
  assert.ok(await palette.evaluate(panel => {
    const bounds = panel.getBoundingClientRect();
    return bounds.left >= 0 && bounds.top >= 0 && bounds.right <= innerWidth + 1 && bounds.bottom <= innerHeight + 1;
  }), 'The palette must stay within a 320px viewport.');
  await taskForm.screenshot({ path: join(artifacts, 'daily-task-colour-palette-mobile.png') });
  await admin.keyboard.press('Escape');
  await palette.waitFor({ state: 'hidden' });
  await taskForm.screenshot({ path: join(artifacts, 'daily-task-instructions-mobile.png') });
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await nightRule.getByText('Check both doors before the handover.', { exact: true }).waitFor();
  assert.equal(await nightRule.count(), 1, 'Editing instructions must leave one active recurring task.');
  await nightRule.getByText('Active', { exact: true }).waitFor();
  await supervisor.getByText('Check both doors before the handover.', { exact: true }).waitFor();
  assert.equal(await nightRule.locator('.daily-task-instructions').evaluate(element => getComputedStyle(element.firstElementChild).textAlign), 'right');
  await supervisor.close();

  assert.equal(await bob.getByText('Review the Handover', { exact: true }).count(), 0);
  const nightLink = bob.getByRole('link', { name: 'Open Link for Night Lock Check (opens in a new tab)', exact: true });
  assert.equal(await nightLink.getAttribute('href'), '/training#night-check');
  await bob.getByRole('checkbox', { name: 'Night Lock Check' }).check();
  await bob.getByText('Completed', { exact: true }).waitFor();
  const nightInstructions = bob.locator('.daily-task-row').filter({ hasText: 'Night Lock Check' }).locator('.daily-task-instructions');
  assert.deepEqual(await fragmentStyle(nightInstructions, 'both doors'), {
    weight: '400', italic: 'italic', decoration: 'none', color: 'rgb(88, 107, 125)', size: checklistTextSize,
  }, 'A recorded recurring occurrence must keep its instruction formatting without changing the text size.');
  assert.equal((await fragmentStyle(nightInstructions, 'Check')).italic, 'normal');
  assert.equal(await nightLink.getAttribute('target'), '_blank', 'Completing a recurring task must not drop its link or tab setting.');
  await bob.getByRole('link', { name: 'Next Rota day' }).click();
  assert.equal(await bob.getByRole('checkbox', { name: 'Night Lock Check' }).isDisabled(), true);
  await bob.getByRole('link', { name: 'Today', exact: true }).click();
  for (const page of [alice, bob, admin]) {
    const overflow = await page.evaluate(() => {
      if (document.documentElement.scrollWidth <= innerWidth + 1) return null;
      return {
        width: innerWidth, scrollWidth: document.documentElement.scrollWidth,
        outside: [...document.querySelectorAll('body *')].filter(element => {
          const rect = element.getBoundingClientRect();
          return rect.width && rect.right > innerWidth + 1;
        }).slice(0, 18).map(element => [element.tagName, element.className, element.parentElement?.className, Math.round(element.getBoundingClientRect().right)]),
      };
    });
    if (overflow) await page.screenshot({ path: join(artifacts, 'daily-tasks-overflow.png'), fullPage: true });
    assert.equal(overflow, null, 'Daily Tasks page overflows. ' + JSON.stringify(overflow));
  }
  await bob.screenshot({ path: join(artifacts, 'daily-tasks-mobile.png'), fullPage: true });
  await admin.setViewportSize({ width: 1440, height: 920 });
  await admin.getByRole('link', { name: 'Team Tasks', exact: true }).click();
  await admin.getByText('2 of 2 completed', { exact: true }).waitFor();
  await admin.screenshot({ path: join(artifacts, 'daily-tasks-team.png'), fullPage: true });

  const date = await bob.locator('#daily-task-date').inputValue();
  const day = `[data-daily-calendar-date="${date}"]`;
  const calendarLink = { name: 'Calendar', exact: true };
  await bob.getByRole('link', calendarLink).click();
  await bob.locator(day).getByText('1/1', { exact: true }).waitFor();
  assert.ok(await bob.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'The mobile calendar must fit the viewport.');
  await bob.screenshot({ path: join(artifacts, 'daily-tasks-calendar-mobile.png'), fullPage: true });
  await bob.getByRole('link', { name: 'Next month' }).click();
  assert.notEqual(new URL(bob.url()).searchParams.get('date').slice(0, 7), date.slice(0, 7));
  await bob.getByRole('link', { name: 'Previous month' }).click();
  await bob.locator(day).click();
  assert.equal(await bob.getByRole('checkbox', { name: 'Night Lock Check' }).isChecked(), true);

  await admin.getByRole('link', calendarLink).click();
  await admin.locator(day).getByText('2/2', { exact: true }).waitFor();
  await admin.locator(day).getByText('Review the Handover', { exact: true }).waitFor();
  await admin.screenshot({ path: join(artifacts, 'daily-tasks-calendar-team.png'), fullPage: true });
  await admin.locator(day).focus();
  await bob.getByRole('checkbox', { name: 'Night Lock Check' }).uncheck();
  await bob.getByText('Outstanding', { exact: true }).waitFor();
  await admin.locator(day).getByText('1/2', { exact: true }).waitFor();
  assert.equal(await admin.evaluate(() => document.activeElement.dataset.dailyCalendarDate), date, 'Live calendar changes must preserve keyboard focus.');
  await admin.locator(day).click();
  await admin.getByText('1 of 2 completed', { exact: true }).waitFor();

  const aliceShift = admin.locator('.daily-task-shift').filter({ has: admin.getByRole('heading', { name: 'Alice', exact: true }) });
  await aliceShift.getByRole('button', { name: 'Assign Task', exact: true }).click();
  await taskForm.getByLabel('Task Title').fill('Night Lock Check');
  assert.equal(await shiftType.inputValue(), '1:office');
  assert.equal(await shiftTypes.isVisible(), false);
  assert.equal(await people.getByRole('checkbox', { name: 'Alice · Office - Day', exact: true }).isChecked(), true);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.getByRole('link', calendarLink).click();
  await admin.locator(day).getByText('1/3', { exact: true }).waitFor();
  assert.deepEqual(await admin.locator(day).locator('.daily-task-calendar-titles li').allTextContents(), ['Review the Handover', 'Night Lock Check (2)']);

  await admin.locator(day).click();
  await admin.setViewportSize({ width: 320, height: 720 });
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Assigned Handover');
  await taskLink.fill('/handover-guide');
  const staffedShifts = ['Office - Day (D)', 'Shift Work - Night (N)'];
  assert.deepEqual(await shiftType.locator('option').allTextContents(),
    ['Choose a working shift type', 'All Working Shifts', ...staffedShifts, 'Select Shifts']);
  await shiftType.selectOption({ label: 'Select Shifts' });
  assert.deepEqual(await shiftTypes.locator('label').allTextContents(), staffedShifts,
    'Select Shifts must offer only the same staffed shifts as the dropdown.');
  await shiftTypes.getByRole('checkbox', { name: 'Office - Day (D)', exact: true }).check();
  await shiftTypes.getByRole('checkbox', { name: 'Shift Work - Night (N)', exact: true }).check();
  await shiftType.selectOption({ label: 'All Working Shifts' });
  assert.equal(await shiftTypes.isVisible(), false);
  await shiftType.selectOption({ label: 'Select Shifts' });
  assert.equal(await shiftTypes.getByRole('checkbox', { checked: true }).count(), 2);
  await scope.selectOption('selected');
  await people.getByRole('checkbox', { name: 'Alice · Office - Day', exact: true }).check();
  await people.getByRole('checkbox', { name: 'Bob · Shift Work - Night', exact: true }).check();
  assert.ok(await taskForm.locator('.dialog-body').evaluate(body => body.scrollWidth <= body.clientWidth + 1), 'The Team Tasks picker must fit a narrow phone.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.getByText('Assigned Handover', { exact: true }).nth(1).waitFor();
  await aliceShift.locator('.daily-task-row').filter({ hasText: 'Assigned Handover' }).getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await taskForm.getByLabel('Employee’s Rota Shift').inputValue(), '10-2-1');
  assert.equal(await scope.isVisible(), false);
  assert.equal(await taskLink.inputValue(), '/handover-guide');
  await taskLink.fill('');
  assert.equal(await openInNewTab.isDisabled(), true);
  await taskForm.getByLabel('Instructions', { exact: true }).fill('Check Alice’s notes.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await aliceShift.getByText('Check Alice’s notes.', { exact: true }).waitFor();
  await alice.getByText('Check Alice’s notes.', { exact: true }).waitFor();
  const assignedLink = { name: 'Open Link for Assigned Handover', exact: true };
  assert.equal(await alice.getByRole('link', assignedLink).count(), 0);
  assert.equal(await bob.getByRole('link', assignedLink).getAttribute('href'), '/handover-guide');
  await bob.getByRole('checkbox', { name: 'Assigned Handover' }).waitFor();
  await alice.getByRole('checkbox', { name: 'Assigned Handover' }).check();
  await alice.getByText('2 of 3 completed', { exact: true }).waitFor();
  assert.equal(await bob.getByRole('checkbox', { name: 'Assigned Handover' }).isChecked(), false);

  await admin.getByRole('link', { name: 'Recurring', exact: true }).click();
  await admin.setViewportSize({ width: 320, height: 720 });
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Fortnightly Inspection');
  assert.equal(await shiftType.inputValue(), '');
  assert.equal(await shiftType.locator('option').filter({ hasText: 'Both Day Shifts' }).count(), 0);
  await shiftType.selectOption({ label: 'Select Shifts' });
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.getByText('Choose at least one Rota shift type or select All Working Shifts.', { exact: true }).waitFor();
  await shiftTypes.getByRole('checkbox', { name: 'Office - Day (D)', exact: true }).check();
  await shiftTypes.getByRole('checkbox', { name: 'Shift Work - Day (D)', exact: true }).check();
  await shiftTypes.getByRole('checkbox', { name: 'Shift Work - Night (N)', exact: true }).check();
  assert.equal(await scope.inputValue(), 'shared');
  assert.equal(await people.isVisible(), false);
  await scope.selectOption('selected');
  assert.deepEqual(await people.getByRole('checkbox').evaluateAll(choices => choices.map(choice => choice.parentElement.textContent)), ['Alice', 'Bob']);
  const frequency = taskForm.getByLabel('Frequency');
  const weekdayGroup = taskForm.getByRole('group', { name: 'Days of the Week' });
  const monthDay = taskForm.getByLabel('Day of the Month');
  await frequency.selectOption('monthly');
  assert.equal(await weekdayGroup.isVisible(), false);
  assert.equal(await monthDay.isVisible(), true);
  assert.equal(await monthDay.inputValue(), String(Number(date.slice(-2))));
  await frequency.selectOption('weekly');
  assert.equal(await monthDay.isVisible(), false);
  await taskForm.getByLabel(/^Repeat Every/).fill('2');
  for (const weekday of await weekdayGroup.getByRole('checkbox').all()) await weekday.uncheck();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.getByText('Choose at least one day of the week.', { exact: true }).waitFor();
  await weekdayGroup.getByRole('checkbox', { name: 'Monday', exact: true }).check();
  await weekdayGroup.getByRole('checkbox', { name: 'Thursday', exact: true }).check();
  await taskForm.getByText('Each selected shift gets one shared task.', { exact: true }).waitFor();
  await people.getByRole('checkbox', { name: 'Alice', exact: true }).check();
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).check();
  assert.ok(await taskForm.locator('.dialog-body').evaluate(body => body.scrollWidth <= body.clientWidth + 1), 'The mobile recurring editor must fit without horizontal scrolling.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const scheduled = admin.locator('.daily-task-rule').filter({ hasText: 'Fortnightly Inspection' });
  await scheduled.getByText(/Every 2 weeks · Mon, Thu · Office - Day, Shift Work - Day, Shift Work - Night/).waitFor();
  await scheduled.getByText('Alice, Bob', { exact: true }).waitFor();
  await scheduled.getByRole('button', { name: 'Edit', exact: true }).click();
  await taskForm.getByRole('heading', { name: 'Edit Recurring Task', exact: true }).waitFor();
  assert.equal(await frequency.inputValue(), 'weekly');
  assert.equal(await taskForm.getByLabel(/^Repeat Every/).inputValue(), '2');
  assert.equal(await shiftType.inputValue(), 'selected');
  assert.equal(await shiftTypes.getByRole('checkbox', { checked: true }).count(), 3);
  assert.equal(await shiftTypes.getByRole('checkbox', { name: 'Office - Day (D)', exact: true }).isChecked(), true);
  assert.equal(await shiftTypes.getByRole('checkbox', { name: 'Shift Work - Day (D)', exact: true }).isChecked(), true);
  assert.deepEqual(await weekdayGroup.getByRole('checkbox', { checked: true }).evaluateAll(inputs => inputs.map(input => input.value)), ['1', '4']);
  assert.equal(await scope.inputValue(), 'selected');
  assert.equal(await people.getByRole('checkbox', { checked: true }).count(), 2);
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).uncheck();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await scheduled.getByText('Update Scheduled', { exact: true }).waitFor();
  await scheduled.getByText('Alice', { exact: true }).waitFor();
  assert.equal(await scheduled.count(), 1, 'An active schedule with a pending revision must have one management card.');
  await scheduled.getByRole('button', { name: 'Edit', exact: true }).click();
  await shiftType.selectOption({ label: 'All Working Shifts' });
  assert.equal(await shiftTypes.isVisible(), false);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await scheduled.getByText(/Every 2 weeks · Mon, Thu · All Working Shifts/).waitFor();
  await scheduled.getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await shiftType.inputValue(), 'all');
  assert.equal(await shiftTypes.isVisible(), false);
  await taskForm.getByRole('button', { name: 'Close task editor', exact: true }).click();

  const setBobShift = (typeId, shiftCode) => execFileSync(php, ['-r', `
    require 'tests/daily-tasks-fixture.php';
    $db = dailyTaskSqlite(getenv('ERC_DAILY_TASK_TEST_DB'));
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
    $db->beginTransaction();
    $db->prepare('UPDATE rota_entries SET shift_type_id = ?, display_code = ? WHERE staff_id = 11 AND shift_date = ?')
        ->execute([$argv[1], $argv[2], $today->format('Y-m-d')]);
    $db->exec('INSERT INTO rota_audit_log DEFAULT VALUES');
    $db->commit();
  `, String(typeId), shiftCode], { cwd: root, env });
  setBobShift(1, 'D');
  await bob.getByRole('heading', { name: 'Shift Work - Day', exact: true }).waitFor();
  await bob.locator('.daily-task-row').filter({ hasText: 'Assigned Handover' }).getByText('Rota Changed', { exact: true }).waitFor();
  await admin.getByRole('link', { name: 'Team Tasks', exact: true }).click();
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Shared Day Handover');
  assert.equal(await shiftType.locator('option').filter({ hasText: 'Both Day Shifts' }).count(), 0);
  await shiftType.selectOption({ label: 'Select Shifts' });
  assert.deepEqual(await shiftTypes.locator('label').allTextContents(), ['Office - Day (D)', 'Shift Work - Day (D)'],
    'The available choices must follow who is on the Rota.');
  await shiftTypes.getByRole('checkbox', { name: 'Office - Day (D)', exact: true }).check();
  await shiftTypes.getByRole('checkbox', { name: 'Shift Work - Day (D)', exact: true }).check();
  assert.equal(await scope.inputValue(), 'shared');
  await scope.selectOption('selected');
  assert.equal(await people.getByRole('checkbox', { checked: true }).count(), 0);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const handover = admin.locator('.daily-task-row').filter({ hasText: 'Shared Day Handover' });
  await handover.waitFor();
  assert.equal(await handover.count(), 1, 'Team Tasks must show one row for both workers.');
  const sharedDayBadge = admin.locator('.daily-task-shift').filter({ has: handover }).locator('.daily-task-shift-code');
  assert.equal(await sharedDayBadge.innerText(), 'D');
  assert.deepEqual(await shiftBadgeColours(sharedDayBadge), dayColours);
  setBobShift(2, 'N');
  await admin.locator('.daily-task-shift').filter({ has: admin.getByRole('heading', { name: 'Bob', exact: true }) })
    .getByText('Shift Work - Night', { exact: true }).waitFor();
  await handover.getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await shiftType.inputValue(), 'selected');
  assert.equal(await scope.isVisible(), false);
  assert.equal(await shiftTypes.getByRole('checkbox', { name: 'Office - Day (D)', exact: true }).isChecked(), true);
  const savedUnstaffedShift = shiftTypes.getByRole('checkbox', { name: 'Shift Work - Day (D)', exact: true });
  assert.equal(await savedUnstaffedShift.isChecked(), true, 'Editing a shared task must retain its saved shift scope.');
  assert.equal(await savedUnstaffedShift.isDisabled(), true, 'An unstaffed shift must not be selectable.');
  await taskForm.getByLabel('Instructions', { exact: true }).fill('Leave the folder ready for the next shift.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await handover.getByText('Leave the folder ready for the next shift.', { exact: true }).waitFor();
  setBobShift(1, 'D');
  await bob.getByText('Leave the folder ready for the next shift.', { exact: true }).waitFor();
  const dayTask = { name: 'Shared Day Handover', exact: true };
  const bobHandover = bob.locator('.daily-task-row').filter({ hasText: 'Shared Day Handover' });
  const aliceShared = alice.locator('.daily-task-row').filter({ hasText: 'Shared Day Handover' });
  await bobHandover.getByRole('button', { name: 'Skip task', exact: true }).click();
  await handover.getByText(/^Skipped by Bob · .*\d{2}:\d{2}$/).waitFor();
  await aliceShared.getByText('Skipped', { exact: true }).waitFor();
  assert.equal(await aliceShared.getByRole('button', { name: 'Undo Skip', exact: true }).count(), 0);
  await bobHandover.getByRole('button', { name: 'Undo Skip', exact: true }).click();
  await aliceShared.getByRole('button', { name: 'Skip task', exact: true }).waitFor();
  await bob.getByRole('checkbox', dayTask).check();
  await bob.getByText(/^Checked off by Bob · .*\d{2}:\d{2}$/).waitFor();
  await alice.getByText(/^Checked off by Bob · .*\d{2}:\d{2}$/).waitFor();
  assert.ok(await alice.getByRole('checkbox', dayTask).isChecked() && await alice.getByRole('checkbox', dayTask).isDisabled());
  await handover.getByText(/^Checked off by Bob · .*\d{2}:\d{2}$/).waitFor();

  await admin.getByRole('link', { name: 'Recurring', exact: true }).click();
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Shared Opening Check');
  await shiftType.selectOption({ label: 'Office - Day (D)' });
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.locator('.daily-task-rule').filter({ hasText: 'Shared Opening Check' }).getByText('Anyone on Shift', { exact: true }).waitFor();
  await alice.getByRole('checkbox', { name: 'Shared Opening Check', exact: true }).check();
  assert.equal(await bob.getByRole('checkbox', { name: 'Shared Opening Check', exact: true }).count(), 0);
  const opening = alice.locator('.daily-task-row').filter({ hasText: 'Shared Opening Check' });
  await opening.getByText(/^Checked off by Alice · .*\d{2}:\d{2}$/).waitFor();
  const myChecklist = alice.locator('[data-daily-list] .daily-task-checklist');
  assert.equal(await myChecklist.count(), 1, 'My Tasks must use one list for personal and shared tasks.');
  for (const name of ['Assigned Handover', 'Shared Day Handover', 'Shared Opening Check']) {
    assert.equal(await myChecklist.getByRole('checkbox', { name, exact: true }).count(), 1);
  }
  assert.equal(await aliceShared.locator('.daily-task-shared').textContent(), 'Shared');
  assert.equal(await opening.getByRole('checkbox').getAttribute('aria-description'), 'Shared shift task');
  assert.equal(await myChecklist.locator('.daily-task-row').filter({ hasText: 'Assigned Handover' }).locator('.daily-task-shared').count(), 0);
  assert.equal(await alice.locator('.daily-task-shift-head').count(), 1);
  assert.deepEqual(await shiftBadgeColours(alice.locator('.daily-task-shift-code')), dayColours);
  const counts = await alice.locator('[data-daily-progress]').evaluate(bar => [bar.value, bar.max]);
  assert.deepEqual(counts, [await myChecklist.locator('input:checked').count(), await myChecklist.locator('input').count()],
    'A single progress total must cover both personal and shared tasks.');
  assert.ok(await alice.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'The combined checklist and completion details must fit on mobile.');

  await nightRule.getByRole('button', { name: 'Edit', exact: true }).click();
  await admin.evaluate(() => {
    const field = document.querySelector('[data-daily-editor] [data-rich-text-field]');
    const source = field.querySelector('[data-rich-text-source]');
    window.ERCHub.textFormatting.bindRich({ field, source }).set('First second third', { is_bold: true, text_color: '#A1324B' });
  });
  await selectText(instructionInput, 'second');
  await formatBold.click();
  assert.equal((await fragmentStyle(instructionInput, 'First')).weight, '700');
  assert.equal((await fragmentStyle(instructionInput, 'second')).weight, '400', 'An older whole-field style must support individual overrides.');
  await instructionInput.press('Control+z');
  assert.equal((await fragmentStyle(instructionInput, 'second')).weight, '700', 'Native undo must restore the selected style.');
  await instructionInput.press('Control+y');
  assert.equal((await fragmentStyle(instructionInput, 'second')).weight, '400', 'Native redo must reapply only the selected style.');
  await instructionInput.fill('x'.repeat(2001));
  assert.equal(await instructionInput.innerText(), 'First second third', 'The shared editor must retain the last valid input at the character limit.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await nightRule.getByText('First second third', { exact: true }).waitFor();
  assert.equal((await fragmentStyle(nightRule.locator('.daily-task-instructions'), 'First')).weight, '700');
  assert.equal((await fragmentStyle(nightRule.locator('.daily-task-instructions'), 'second')).weight, '400');

  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('End-of-block checks');
  await frequency.selectOption('shift_block');
  await taskForm.getByText(/Day and Night shifts count together/).waitFor();
  assert.equal(await weekdayGroup.isVisible(), false);
  assert.equal(await taskForm.getByLabel(/^Repeat Every/).isVisible(), false);
  await shiftType.selectOption({ label: 'Shift Work - Night (N)' });
  await scope.selectOption('selected');
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).check();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.locator('.daily-task-rule').filter({ hasText: 'End-of-block checks' }).getByText(/Last shift of block · Shift Work - Night/).waitFor();
  execFileSync(php, ['-r', `
    require 'tests/daily-tasks-fixture.php';
    $db = dailyTaskSqlite(getenv('ERC_DAILY_TASK_TEST_DB'));
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
    $db->beginTransaction();
    $db->prepare("DELETE FROM rota_entries WHERE staff_id = 11 AND shift_date BETWEEN ? AND ?")
      ->execute([$today->modify('-4 days')->format('Y-m-d'), $today->format('Y-m-d')]);
    $insert = $db->prepare("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code, work_start_time, work_end_time)
      VALUES (11, ?, ?, ?, '06:00', '07:00')");
    foreach ([[3, 1, 'D'], [2, 1, 'D'], [1, 2, 'N']] as [$offset, $type, $code]) {
      $insert->execute([$today->modify("-$offset days")->format('Y-m-d'), $type, $code]);
    }
    $db->prepare("INSERT INTO rota_planned_shift_cells VALUES (11, ?, 2, NULL)")->execute([$today->format('Y-m-d')]);
    $db->prepare("UPDATE hub_daily_task_rules SET starts_on = ? WHERE title = 'End-of-block checks'")
      ->execute([$today->modify('-3 days')->format('Y-m-d')]);
    $db->exec('INSERT INTO rota_audit_log DEFAULT VALUES');
    $db->commit();
  `], { cwd: root, env });
  const blockReview = admin.locator('.daily-task-block-review').filter({ hasText: 'End-of-block checks' });
  await blockReview.getByRole('heading', { name: 'Needs Reassignment' }).waitFor();
  await blockReview.getByRole('button', { name: 'Reassign', exact: true }).click();
  const reassign = admin.locator('[data-daily-block-assignment]');
  await reassign.getByLabel('Employee’s Rota Shift').selectOption({ label: 'Alice · Office - Day' });
  await reassign.getByRole('button', { name: 'Reassign', exact: true }).click();
  await reassign.waitFor({ state: 'hidden' });
  await blockReview.waitFor({ state: 'hidden' });
  await myChecklist.locator('.daily-task-row').filter({ hasText: 'End-of-block checks' }).getByText('Last Shift of Block', { exact: true }).waitFor();

  const forbidden = await fetch(base + '/api/daily-tasks?view=team&layout=calendar', { headers: { 'X-Test-User': '3' } });
  assert.equal(forbidden.status, 403, 'Team API must enforce Powers.');
  for (const path of ['revision', 'stream']) {
    const observer = await fetch(base + `/api/live/${path}?channel=DAILY-TASKS`, { headers: { 'X-Test-User': '6' } });
    assert.equal(observer.status, 403, 'Observers must not receive Daily Tasks revisions.');
  }
  for (const operation of ['complete', 'skip', 'tasks/1/discrepancy', 'shift-blocks/reassign']) {
    const missingCsrf = await fetch(base + '/api/daily-tasks/' + operation, { method: 'POST', body: '{}' });
    assert.equal(missingCsrf.status, 419, 'Mutation must carry the CSRF token.');
  }
  assert.deepEqual(errors, [], 'Browser runtime errors.');
  console.log('Daily Tasks browser flow passed: combined My Tasks checklist, shared completion, grouped Team Tasks, live updates, discrepancies, recurrence, calendar and mobile layout.');
} catch (error) {
  if (errors.length) console.error('Page errors:', errors);
  if (error.name === 'TimeoutError') console.error(output.slice(-2200));
  throw error;
} finally {
  await browser?.close();
  if (server.exitCode === null) {
    const exited = new Promise(resolve => server.once('exit', resolve));
    server.kill();
    await exited;
  }
  await unlink(database);
  await rmdir(folder);
}

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { readFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (options = {}) => {
  const html = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/appraisals-report-fixture.php')], {
    encoding: 'utf8', env: { ...process.env, ...options },
  });
  assert.doesNotMatch(html, /(?:Warning|Fatal error|Deprecated):/);
  return html.replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
};
const output = process.env.ERC_APPRAISAL_DESIGN_OUTPUT;
if (output) await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
async function pageFor(width, options = {}, motion = 'no-preference') {
  const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion: motion, timezoneId: 'Europe/London' });
  page.on('pageerror', (error) => { errors.push(error.message); console.error('Appraisals page error:', error.message); });
  await page.route('https://appraisals-design.test/assets/**', async (route) => {
    const name = new URL(route.request().url()).pathname.split('/').pop();
    if (name !== 'ag-lockdown-logo.png') return route.abort();
    return route.fulfill({ contentType: 'image/png', body: await readFile(resolve(root, 'public/assets', name)) });
  });
  const defaultView = options.APPRAISAL_FIXTURE_ROLE === 'employee' ? 'mine' : 'all';
  await page.route('https://appraisals-design.test/resources/**', (route) => {
    const query = new URL(route.request().url()).searchParams;
    return route.fulfill({ contentType: 'text/html', body: fixture({ ...options, APPRAISAL_FIXTURE_VIEW: query.get('view') || defaultView }) });
  });
  await page.goto(`https://appraisals-design.test/resources/appraisals?view=${defaultView}`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    const details = JSON.parse(document.querySelector('#appraisal-test-details').textContent);
    window.__appraisalTest = { details, writes: [], toasts: [], refreshes: 0 };
    window.ERCHubLive = { refresh: () => { window.__appraisalTest.refreshes += 1; } };
    window.ERCHub = { ...window.ERCHub,
      toast: (...args) => window.__appraisalTest.toasts.push(args),
      confirm: async () => true,
      api: async (path, options = {}) => {
        const id = Number(path.split('/')[3]) || 42;
        const data = structuredClone(details[id] || details[42]);
        if (options.method === 'POST') {
          window.__appraisalTest.writes.push({ path, body: options.body });
          if (path.endsWith('/response')) {
            data.appraisal.employee_comment = options.body.comment;
            data.appraisal.employee_acknowledged_at = options.body.acknowledge ? '2026-10-07T12:00:00+01:00' : null;
          } else {
            Object.assign(data.appraisal, options.body);
            data.appraisal.version += 1;
          }
          details[id] = data;
        }
        return { ok: true, data };
      },
    };
  });
  if (options.APPRAISAL_FIXTURE_REPORT !== '1') await page.addScriptTag({ path: resolve(root, 'public/assets/appraisals.js') });
  return page;
}
const noOverflow = async (page, selector) => {
  const fits = await page.locator(selector).evaluate(node => node.scrollWidth <= node.clientWidth + 1);
  const detail = fits ? '' : await page.evaluate(() => JSON.stringify({body: [document.body.scrollWidth, document.body.clientWidth], nodes: [...document.querySelectorAll('body *')].filter(node => {
    const bounds = node.getBoundingClientRect(); return !node.closest('.main-nav,.sidebar') && bounds.left >= 0 && bounds.right > window.innerWidth + 1 && getComputedStyle(node).visibility !== 'hidden';
  }).slice(0, 14).map(node => ({tag: node.tagName, class: node.className, width: node.getBoundingClientRect().width, right: node.getBoundingClientRect().right, text: node.textContent.slice(0, 36)}))}));
  assert.ok(fits, `${selector} must not overflow horizontally. ${detail}`);
};
const shot = async (page, name) => {
  if (output) await page.screenshot({ path: resolve(output, `appraisals-${name}-2026-10-07.png`), animations: 'disabled' });
};
const criteriaLayout = async (page, context) => {
  const violations = await page.locator('.appraisal-rating-edit-row').evaluateAll((rows) => rows.flatMap((row, index) => {
    const failures = [];
    const inside = (child, parent) => child.left >= parent.left - 1 && child.right <= parent.right + 1;
    const rowBounds = row.getBoundingClientRect();
    const grade = row.querySelector('[data-rating-grade]');
    const evidence = row.querySelector('[data-rating-comment]');
    for (const control of [grade, evidence]) {
      const bounds = control.getBoundingClientRect();
      const labelBounds = control.closest('label').getBoundingClientRect();
      if (!inside(bounds, labelBounds) || !inside(bounds, rowBounds)) failures.push(`Row ${index + 1}: ${control.tagName} extends beyond its column.`);
    }
    const gradeBounds = grade.getBoundingClientRect();
    const evidenceBounds = evidence.getBoundingClientRect();
    const overlaps = gradeBounds.left < evidenceBounds.right && gradeBounds.right > evidenceBounds.left && gradeBounds.top < evidenceBounds.bottom && gradeBounds.bottom > evidenceBounds.top;
    if (overlaps) failures.push(`Row ${index + 1}: Grade and evidence overlap.`);
    if (gradeBounds.height < 42) failures.push(`Row ${index + 1}: Grade lacks the shared form control height.`);
    if (getComputedStyle(evidence).resize !== 'vertical') failures.push(`Row ${index + 1}: Evidence can resize across columns.`);
    if (row.scrollWidth > row.clientWidth + 1) failures.push(`Row ${index + 1}: Criteria content overflows the row.`);
    return failures;
  }));
  assert.deepEqual(violations, [], `${context}: criteria fields must fit without overlap.`);
  await noOverflow(page, '.appraisal-form-body');
};

try {
  for (const width of process.env.ERC_APPRAISAL_FORMS_ONLY ? [] : [1440, 1280, 1024, 768, 390, 320]) {
    const page = await pageFor(width);
    await noOverflow(page, 'body');
    await noOverflow(page, '.appraisal-register');
    assert.equal(await page.locator('.appraisal-compact-stats small').evaluateAll((labels) => labels.every((label) => label.scrollWidth <= label.clientWidth + 1)), true, 'Statistic labels must be fully readable.');
    assert.match(await page.locator('.appraisal-intro h2').evaluate((node) => getComputedStyle(node).fontFamily),
      process.env.APPRAISAL_FIXTURE_FONT === 'formal' ? /^Georgia/ : /^Tahoma/, 'The selected appraisal typeface must be used.');
    assert.equal(await page.locator('[data-appraisal-row]').count(), 3);
    if (width === 1440) await shot(page, 'register');
    const row = page.locator('[data-appraisal-id="42"]');
    await row.focus(); await page.keyboard.press('Enter');
    const dialog = page.locator('[data-appraisal-detail-dialog]');
    await dialog.locator('.appraisal-report-paper').waitFor();
    assert.match(await dialog.locator('.appraisal-report-cover h2').evaluate(node => getComputedStyle(node).fontFamily), process.env.APPRAISAL_FIXTURE_FONT === 'formal' ? /^Georgia/ : /^Tahoma/);
    assert.match(await dialog.locator('.appraisal-report-paper').evaluate(node => getComputedStyle(node).fontFamily), process.env.APPRAISAL_FIXTURE_FONT === 'formal' ? /^Arial/ : /^Tahoma/);
    await noOverflow(page, '.appraisal-detail-body');
    const plate = await dialog.locator('.appraisal-detail-grade > b').evaluate(node => ({scrollHeight: node.scrollHeight, height: node.clientHeight,
      scrollWidth: node.scrollWidth, width: node.clientWidth, font: getComputedStyle(node).font, code: node.textContent}));
    assert.ok(plate.scrollHeight <= plate.height + 1 && plate.scrollWidth <= plate.width + 1, 'The recorded grade must fit its grade plate: ' + JSON.stringify(plate));
    await noOverflow(page, '.appraisal-report-paper');
    assert.equal(await dialog.getByRole('heading', { name: 'Performance appraisal', exact: true }).count(), 1);
    assert.equal(await dialog.locator('.appraisal-section-number').allTextContents().then((text) => text.join(',')), '01,02,03,04');
    assert.equal(await dialog.locator('.appraisal-assessment-table tbody tr').count(), 4);
    assert.equal(await dialog.locator('.appraisal-assessment-table th[scope="col"]').count(), 3);
    assert.equal(await dialog.locator('.appraisal-assessment-table th[scope="row"]').count(), 4);
    assert.equal(await dialog.locator('.appraisal-rating-grade').evaluateAll((grades) => grades.every((node) => node.scrollHeight <= node.clientHeight + 1 && node.scrollWidth <= node.clientWidth + 1)), true, 'Recorded criterion grades, including A+, must remain complete on one plate.');
    assert.match(await dialog.locator('.appraisal-report-reference').textContent(), /APP-000042/);
    assert.match(await dialog.locator('.appraisal-acknowledgement-record').textContent(), /Jordan Taylor.*7 Oct 2026/s);
    assert.equal(await dialog.locator('.appraisal-report-paper .appraisal-private-note').count(), 0, 'Private working notes must be outside the employee report.');
    const internal = dialog.locator('.appraisal-report-disclosure').first();
    assert.equal(await internal.getAttribute('open'), null, 'Private working notes should initially be collapsed.');
    await internal.locator('summary').click();
    await page.waitForFunction(() => document.querySelector('.appraisal-report-internal').inert === false);
    assert.match(await internal.textContent(), /Fixture manager-only note/);
    assert.equal(await internal.locator('summary').getAttribute('aria-expanded'), 'true');
    await internal.locator('summary').click();
    await page.waitForFunction(() => document.querySelector('.appraisal-report-internal').inert === true);
    await dialog.locator('.appraisal-detail-body').evaluate((body) => { body.scrollTop = 0; });
    if (width === 1440) await shot(page, 'report-desktop');
    if (width === 390) await shot(page, 'report-mobile');
    if (width === 1440 || width === 390) {
      await dialog.locator('.appraisal-assessment-table').scrollIntoViewIfNeeded();
      await shot(page, `assessment-${width === 1440 ? 'desktop' : 'mobile'}`);
    }
    await dialog.getByRole('button', { name: 'Close', exact: true }).last().click();
    assert.equal(await row.evaluate((node) => node === document.activeElement), true, 'Closing the report must return focus to the chosen record.');
    await page.locator('[data-appraisal-search]').fill('Morgan <img');
    assert.equal(await page.locator('[data-appraisal-row]:visible').count(), 1);
    await page.locator('[data-appraisal-search]').fill('');
    await page.locator('[data-appraisal-status]').selectOption('draft');
    assert.equal(await page.locator('[data-appraisal-row]:visible').count(), 1);
    await page.locator('[data-appraisal-id="43"]').click();
    await dialog.locator('.appraisal-assessment-table').waitFor();
    assert.match(await dialog.locator('.appraisal-assessment-table').textContent(), /No criteria have been recorded/);
    assert.match(await dialog.locator('.appraisal-acknowledgement-record').textContent(), /Not yet shared/);
    await dialog.getByRole('button', { name: 'Close', exact: true }).last().click();
    await page.locator('[data-appraisal-status]').selectOption('');
    await page.locator('[data-appraisal-id="44"]').click();
    await dialog.locator('.appraisal-report-paper').waitFor();
    await noOverflow(page, '.appraisal-detail-body');
    const longGrade = await dialog.locator('.appraisal-detail-grade > b').evaluate((node) => ({ width: node.clientWidth, scrollWidth: node.scrollWidth, height: node.clientHeight, scrollHeight: node.scrollHeight, font: getComputedStyle(node).fontSize }));
    assert.equal(longGrade.scrollHeight <= longGrade.height + 1 && longGrade.scrollWidth <= longGrade.width + 1, true, `Long grade code must fit its plate at ${width}px: ${JSON.stringify(longGrade)}`);
    assert.equal(await dialog.locator('.appraisal-detail-person img').count(), 0, 'Employee text must not become HTML.');
    assert.equal(await dialog.locator('.appraisal-assessment-table script').count(), 0, 'Evidence must remain escaped text.');
    assert.match(await dialog.locator('.appraisal-assessment-evidence').first().textContent(), /<script>unsafe\(\)<\/script>/);
    await page.close();
    console.log(`Appraisal report card ${width}px: register, grading matrix, disclosures, long/empty content, filters and keyboard focus passed.`);
  }

  for (const width of [1920, 1440, 1280, 1101, 1100, 1024, 768, 760, 390, 320]) {
    const page = await pageFor(width);
    await page.locator('[data-new-appraisal]').click();
    const editor = page.locator('[data-appraisal-editor-dialog]');
    await editor.locator('.appraisal-rating-edit-row').first().waitFor();
    await criteriaLayout(page, `New appraisal at ${width}px`);
    const first = editor.locator('.appraisal-rating-edit-row').first();
    await first.locator('[data-rating-grade]').selectOption('3');
    await first.locator('[data-rating-comment]').fill('LongEvidenceWithoutSpaces'.repeat(30));
    await first.locator('strong').evaluate((node) => { node.textContent = 'LongCriterionWithoutSpaces'.repeat(8); });
    await criteriaLayout(page, `New appraisal with long content at ${width}px`);
    await editor.locator('[data-dialog-close]').last().click();
    await page.locator('[data-appraisal-id="42"]').click();
    const detail = page.locator('[data-appraisal-detail-dialog]');
    await detail.locator('.appraisal-report-paper').waitFor();
    await detail.locator('[data-appraisal-action="edit"]').click();
    await editor.locator('.appraisal-rating-edit-row').first().waitFor();
    await criteriaLayout(page, `Edit appraisal at ${width}px`);
    assert.equal(await editor.locator('[data-criterion-id="4"] [data-rating-grade]').inputValue(), '4', 'Layout changes must preserve retired grades.');
    if (width === 1440 || width === 390) {
      await editor.locator('.appraisal-form-section.ratings').scrollIntoViewIfNeeded();
      await shot(page, `criteria-editor-${width}`);
    }
    await page.close();
    console.log(`Appraisal criteria ${width}px: New/Edit fields, long options/content and retired grades fit without overlap.`);
  }

  const manager = await pageFor(1440);
  await manager.locator('[data-appraisal-id="42"]').click();
  const detail = manager.locator('[data-appraisal-detail-dialog]');
  await detail.locator('.appraisal-report-paper').waitFor();
  await detail.locator('[data-appraisal-action="edit"]').click();
  const editor = manager.locator('[data-appraisal-editor-dialog]');
  await editor.locator('[name="summary"]').waitFor();
  assert.equal(await editor.locator('[data-criterion-id]').count(), 4, 'Retired criteria must survive in an existing review.');
  assert.equal(await editor.locator('[data-criterion-id="4"] [data-rating-grade]').inputValue(), '4', 'A retired grade must remain selected in its saved criterion.');
  await editor.locator('[name="summary"]').fill('A revised appraisal summary, retained through a live refresh.');
  await manager.locator('[data-appraisals]').evaluate((node) => node.dispatchEvent(new CustomEvent('erc:live-rendered')));
  assert.equal(await editor.locator('[name="summary"]').inputValue(), 'A revised appraisal summary, retained through a live refresh.');
  await editor.locator('[data-add-objective]').click();
  const added = editor.locator('.appraisal-objective-edit-row').last();
  await added.locator('[data-objective-field="title"]').fill('Prepare an evidence checklist');
  await noOverflow(manager, '.appraisal-form-body');
  await shot(manager, 'editor');
  await editor.locator('[data-appraisal-save]').click();
  await manager.waitForFunction(() => window.__appraisalTest.writes.length === 1);
  const write = await manager.evaluate(() => window.__appraisalTest.writes[0]);
  assert.equal(write.path, '/api/appraisals/42');
  assert.equal(write.body.ratings.length, 4);
  assert.equal(write.body.objectives.length, 3);
  assert.equal(write.body.ratings[3].grade_id, 4);
  assert.equal(write.body.summary, 'A revised appraisal summary, retained through a live refresh.');
  await manager.waitForFunction(() => !document.querySelector('[data-appraisal-editor-dialog]').open);
  if (await detail.getAttribute('open') !== null) await detail.getByRole('button', { name: 'Close', exact: true }).last().click();
  await manager.locator('[data-appraisal-framework]').click();
  const framework = manager.locator('[data-appraisal-framework-dialog]');
  await framework.locator('[data-grade-list]').waitFor();
  assert.equal(await framework.locator('.appraisal-framework-row').count(), 8);
  await noOverflow(manager, '.appraisal-framework-body');
  await shot(manager, 'framework');
  await manager.close();

  const mobileManager = await pageFor(390, {}, 'reduce');
  await mobileManager.locator('[data-appraisal-framework]').click();
  await noOverflow(mobileManager, '.appraisal-framework-body');
  assert.equal(await mobileManager.locator('.appraisal-framework-colour.is-long-code').evaluate((node) => node.scrollHeight <= node.clientHeight + 1 && node.scrollWidth <= node.clientWidth + 1), true, 'Long grade codes must also fit the mobile grading framework.');
  await mobileManager.locator('[data-appraisal-framework-dialog] [data-dialog-close]').last().click();
  await mobileManager.locator('[data-new-appraisal]').click();
  assert.equal(await mobileManager.locator('[data-appraisal-editor-dialog]').evaluate((node) => node.open), true, `New appraisal must open: ${errors.join(', ')}`);
  await shot(mobileManager, 'new-mobile');
  await noOverflow(mobileManager, '.appraisal-form-body');
  await mobileManager.locator('[data-appraisal-editor-dialog] [data-dialog-close]').last().click();
  await mobileManager.locator('[data-appraisal-interview-bank]').click();
  await noOverflow(mobileManager, '.appraisal-interview-bank-body');
  await mobileManager.locator('[data-appraisal-interview-bank-dialog] [data-dialog-close]').last().click();
  await mobileManager.locator('[data-appraisal-id="42"]').click();
  await mobileManager.locator('[data-appraisal-action="meeting-prep"]').click();
  await noOverflow(mobileManager, '.appraisal-meeting-body');
  assert.equal(await mobileManager.locator('[data-appraisal-meeting-dialog] .appraisal-interview-question').count(), 1);
  await mobileManager.close();

  const employee = await pageFor(390, { APPRAISAL_FIXTURE_ROLE: 'employee' }, 'reduce');
  assert.equal(await employee.locator('[data-new-appraisal]').count(), 0);
  assert.equal(await employee.locator('[data-appraisal-editor-dialog]').count(), 0);
  await employee.locator('[data-appraisal-id="42"]').click();
  const employeeDetail = employee.locator('[data-appraisal-detail-dialog]');
  await employeeDetail.locator('.appraisal-report-paper').waitFor();
  assert.equal(await employeeDetail.locator('.appraisal-report-internal').count(), 0, 'Employee reports must not expose manager-only material.');
  assert.equal(await employeeDetail.locator('[data-appraisal-action="edit"]').count(), 0);
  assert.equal(await employeeDetail.locator('[data-appraisal-action="respond"]').count(), 1);
  await employeeDetail.locator('[data-appraisal-action="respond"]').click();
  const response = employee.locator('[data-appraisal-response-dialog]');
  await response.locator('[name="comment"]').fill('My employee statement for the permanent review record.');
  await response.locator('[name="acknowledge"]').check();
  await response.locator('[type="submit"]').click();
  await employee.waitForFunction(() => window.__appraisalTest.writes.length === 1);
  assert.equal(await employee.evaluate(() => window.__appraisalTest.writes[0].path), '/api/appraisals/42/response');
  await employee.close();

  const empty = await pageFor(390, { APPRAISAL_FIXTURE_EMPTY: '1' });
  assert.equal(await empty.locator('[data-appraisal-empty]').isVisible(), true);
  await noOverflow(empty, 'body'); await empty.close();

  for (const width of [1440, 390]) {
    const report = await pageFor(width, { APPRAISAL_FIXTURE_REPORT: '1' });
    assert.equal(await report.locator('.appraisal-summary-report').count(), 1);
    assert.equal(await report.getByRole('heading', { name: 'Performance appraisal', exact: true }).count(), 1);
    assert.match(await report.locator('.report-heading h1').evaluate(node => getComputedStyle(node).fontFamily), process.env.APPRAISAL_FIXTURE_FONT === 'formal' ? /^Georgia/ : /^Tahoma/);
    assert.doesNotMatch(await report.locator('.report-sheet').textContent(), /Fixture manager-only note/);
    await noOverflow(report, 'body');
    await report.emulateMedia({ media: 'print' });
    assert.equal(await report.locator('.report-toolbar').isVisible(), false, 'Print controls must not appear on the issued report.');
    await report.close();
  }
  assert.deepEqual(errors, []);
  console.log('Appraisal editor, existing snapshots, private employee view, responses, empty state and issued HTML/print report passed.');
} finally {
  await browser.close();
}

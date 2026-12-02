import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {mkdtemp,rm,rmdir} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root="C:/Users/hotyu/source/repos/ERC Tools/ERC Hub";
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const folder=await mkdtemp(join(tmpdir(),'erc-event-calendar-'));
const database=join(folder,'events.sqlite');
const php='D:/Tools/php-8.5.11/php.exe';
execFileSync(php,[join(root,'tests/event-calendar-fixture.php')],{env:{...process.env,ERC_EVENT_TEST_DB:database,ERC_EVENT_BROWSER_FIXTURE:'1',ERC_EVENT_FIXTURE_JSON:'1'}});
const port=18964,url=`http://127.0.0.1:${port}`;
const server=spawn(php,['-S',`127.0.0.1:${port}`,'-t','public','tests/event-calendar-router.php'],{cwd:root,env:{...process.env,ERC_EVENT_TEST_DB:database},stdio:'pipe',windowsHide:true});
let serverOutput='';server.stderr.on('data',chunk=>serverOutput+=chunk);
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const errors=[];
try {
  for (let retry = 0; retry < 30; retry++) {
    try { if ((await fetch(url + '/api/event-calendar')).ok) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  const weekendContext = await browser.newContext({viewport: {width: 390, height: 850}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const weekend = await weekendContext.newPage();
  weekend.on('pageerror', error => errors.push(error.message));
  await weekend.goto(url + '/tools/event-calendar?date=2026-10-31&view=month');
  await weekend.locator('[data-event-new]').click();
  const weekendEditor = weekend.locator('[data-event-editor]');
  await weekendEditor.locator('[name=title]').fill('Weekend handover series');
  await weekendEditor.locator('[data-event-repeat-details] > summary').click();
  await weekendEditor.locator('[name=repeat_rule]').selectOption('monthly');
  await weekendEditor.getByLabel('Repeat Through').fill('2026-10-31');
  await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'}).check();
  await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Bank Holidays'}).check();
  await weekendEditor.locator('[data-event-rota-link]').click();
  await weekendEditor.locator('[data-event-save]').click();
  await weekendEditor.waitFor({state: 'hidden'});
  await weekend.waitForURL(/date=2026-11-03/);
  const weekendCard = weekend.locator('[data-event-day-list] .event-card').filter({hasText: 'Weekend handover series'});
  await weekendCard.click();
  const weekendDetail = weekend.locator('[data-event-detail]');
  await weekendDetail.getByText('Weekend and Bank Holiday starts move to the next available weekday.').waitFor();
  assert.match(await weekendDetail.locator('.event-detail-fields dd').first().textContent(), /3 Nov 2026/);
  assert.equal(await weekendDetail.getByRole('link', {name: /Open Rota/}).getAttribute('href'), '/rota?month=2026-11&focus_date=2026-11-03');
  await weekendDetail.locator('[data-event-action="edit"]').click();
  assert.equal(await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'}).isChecked(), true);
  assert.equal(await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Bank Holidays'}).isChecked(), true);
  assert.equal(await weekendEditor.getByLabel('Move To').inputValue(), '');
  await weekendEditor.getByLabel('Move Direction').selectOption('backward');
  await weekendEditor.getByLabel('Move To').selectOption('2');
  await weekendEditor.locator('[data-event-save]').click();
  await weekendEditor.waitFor({state: 'hidden'});
  await weekend.waitForURL(/date=2026-10-20/);
  const moved = (await (await weekendContext.request.get(url + '/api/test/rota-days?from=2026-10-20&to=2026-10-31')).json()).days;
  assert.ok(moved['2026-10-20'].some(event => event.title === 'Weekend handover series'));
  assert.ok(!(moved['2026-10-27'] ?? []).some(event => event.title === 'Weekend handover series'));
  await weekendContext.close();

  assert.deepEqual(errors, []);
  console.log('Bank Holiday repeat editor passed mobile creation, editing, and the adjusted Rota date.');
} finally {
  await browser.close();
  server.kill();
  await new Promise(resolve => server.on('exit', resolve));
}
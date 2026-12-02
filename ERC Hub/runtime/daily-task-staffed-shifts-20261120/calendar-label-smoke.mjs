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
  const missingContext = await browser.newContext({viewport: {width: 390, height: 850}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const missingPage = await missingContext.newPage();
  missingPage.on('pageerror', error => errors.push(error.message));
  await missingPage.goto(url + '/tools/event-calendar?date=2027-01-31&view=month');
  await missingPage.locator('[data-event-new]').click();
  const missingEditor = missingPage.locator('[data-event-editor]');
  await missingEditor.locator('[name=title]').fill('Review on the 31st');
  await missingEditor.locator('[data-event-repeat-details] > summary').click();
  await missingEditor.locator('[name=repeat_rule]').selectOption('monthly');
  await missingEditor.getByLabel('Repeat Through').fill('2027-02-28');
  await missingEditor.getByRole('checkbox', {name: 'Adjust for Missing Dates'}).check();
  await missingEditor.locator('[data-event-rota-link]').click();
  await missingEditor.locator('[data-event-save]').click();
  await missingEditor.waitFor({state: 'hidden'});
  await missingPage.goto(url + '/tools/event-calendar?date=2027-03-01&view=month');
  await missingPage.locator('[data-event-day-list] .event-card').filter({hasText: 'Review on the 31st'}).click();
  const missingDetail = missingPage.locator('[data-event-detail]');
  await missingDetail.getByText('Missing dates move to the first day of the next month.').waitFor();
  assert.match(await missingDetail.locator('.event-detail-fields dd').first().textContent(), /1 Mar 2027/);
  await missingDetail.locator('[data-event-action="edit"]').click();
  assert.equal(await missingEditor.getByRole('checkbox', {name: 'Adjust for Missing Dates'}).isChecked(), true);
  assert.equal(await missingEditor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'}).isChecked(), false);
  await missingEditor.getByLabel('Move Direction').selectOption('backward');
  await missingEditor.getByText('Missing dates move to the last day of the month.', {exact: true}).waitFor();
  await missingEditor.locator('[data-event-save]').click();
  await missingEditor.waitFor({state: 'hidden'});
  const monthEndBadges = (await (await missingContext.request.get(url + '/api/test/rota-days?from=2027-02-28&to=2027-03-01')).json()).days;
  assert.ok(monthEndBadges['2027-02-28'].some(event => event.title === 'Review on the 31st'));
  assert.ok(!(monthEndBadges['2027-03-01'] ?? []).some(event => event.title === 'Review on the 31st'));
  await missingContext.close();

  assert.deepEqual(errors, []);
  console.log('Missing date repeat editor passed mobile creation, editing, and the adjusted Rota date.');
} finally {
  await browser.close();
  server.kill();
  await new Promise(resolve => server.on('exit', resolve));
}
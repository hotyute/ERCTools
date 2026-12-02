import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_operational_logs.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_LOGS_FIXTURE: '1' },
}));
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });
const errors = [];

async function logPage(kind, width = 1440) {
  const page = await browser.newPage({ viewport: { width, height: 950 } });
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => route.abort());
  const markup = fixture[kind].replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
  await page.setContent(markup);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(({ call, fault }) => {
    window.__requests = [];
    window.__toasts = [];
    window.__failSave = false;
    window.ERCHub = {
      colourSelect: () => {},
      url: path => path,
      formatRelative: () => 'Just now',
      consumeNotificationArrival: () => null,
      showDialog: dialog => dialog.showModal(),
      closeDialog: dialog => dialog.close(),
      toast: (...args) => window.__toasts.push(args),
      api: async (path, options) => {
        window.__requests.push({ path, options });
        if (window.__failSave) throw new Error('Test save failure');
        if (path === '/api/call-log') return { data: { call } };
        return { data: path.startsWith('/api/call-log/')
          ? { call, events: [], users: [], can_manage: false }
          : { fault, events: [], comments: [], can_manage: false } };
      },
    };
    window.ERCHubLive = { refresh: async () => {} };
    document.addEventListener('click', event => {
      const close = event.target.closest('[data-dialog-close]');
      if (close) window.ERCHub.closeDialog(close.closest('dialog'));
    });
  }, fixture);
  await page.addScriptTag({ path: resolve(root, `public/assets/${kind === 'calls' ? 'call-log' : 'it-faults'}.js`) });
  return page;
}

try {
  for (const kind of ['calls', 'it']) {
    const page = await logPage(kind);
    const prefix = kind === 'calls' ? 'call' : 'fault';
    for (const width of [1920, 1440, 1280, 1251, 1200, 1024, 768, 720, 390, 320]) {
      await page.setViewportSize({ width, height: 950 });
      const geometry = await page.evaluate(prefix => {
        const row = document.querySelector(`.${prefix}-row`);
        const head = document.querySelector(`.${prefix}-list-head`);
        const cells = [...row.children].filter(cell => !cell.classList.contains(`${prefix}-row-arrow`));
        return {
          rowWidth: row.clientWidth, rowScroll: row.scrollWidth,
          rowHeight: row.getBoundingClientRect().height,
          strongSize: getComputedStyle(row.querySelector('strong')).fontSize,
          padding: getComputedStyle(row.querySelector(`.${prefix}-row-main`)).paddingRight,
          headVisible: getComputedStyle(head).display !== 'none',
          headers: [...head.children].map(cell => cell.getBoundingClientRect().x),
          columns: [...row.children].map(cell => cell.getBoundingClientRect().x),
          cells: cells.map(cell => ({
            left: cell.getBoundingClientRect().left, right: cell.getBoundingClientRect().right,
            labels: [...cell.querySelectorAll(`.${prefix}-cell-label`)].map(label => ({
              width: label.clientWidth, scroll: label.scrollWidth,
            })),
          })),
          bounds: row.getBoundingClientRect().toJSON(),
        };
      }, prefix);
      assert.ok(geometry.rowScroll <= geometry.rowWidth + 1, `${kind} rows overflow at ${width}px.`);
      assert.equal(geometry.strongSize, '14px', `${kind} text was shrunk for compactness.`);
      for (const cell of geometry.cells) {
        assert.ok(cell.left >= geometry.bounds.left - 1 && cell.right <= geometry.bounds.right + 1, `${kind} cell escaped its row at ${width}px.`);
        for (const label of cell.labels) assert.ok(label.scroll <= label.width + 1, `${kind} metadata label overflow at ${width}px.`);
      }
      if (geometry.headVisible) {
        assert.equal(geometry.headers.length, geometry.columns.length, `${kind} header count differs from row count.`);
        geometry.headers.forEach((x, index) => assert.ok(Math.abs(x - geometry.columns[index]) < 1.5, `${kind} header misalignment at ${width}px, column ${index}.`));
        assert.equal(geometry.padding, '7px');
        assert.ok(geometry.rowHeight <= 68, `${kind} row did not stay compact at ${width}px (${geometry.rowHeight}px).`);
      }
      console.log(`${kind}: ${width}px, ${Math.round(geometry.rowHeight)}px row, aligned and no row overflow.`);
    }

    const search = page.locator(`[data-${prefix}-search]`);
    await search.fill('Jordan Example');
    assert.equal(await page.locator(`[data-${prefix}-row]:visible`).count(), 1, 'Entrant name search does not find the right log.');
    await search.fill('no such entrant');
    assert.equal(await page.locator(`[data-${prefix}-row]:visible`).count(), 0);
    await page.evaluate(prefix => document.querySelector(prefix === 'call' ? '[data-call-log]' : '[data-it-faults]').dispatchEvent(new Event('erc:live-rendered')), prefix);
    assert.equal(await page.locator(`[data-${prefix}-row]:visible`).count(), 0, 'Live updates forgot the active search.');
    await search.fill('');
    assert.equal(await page.locator(`[data-${prefix}-row]:visible`).count(), 2);
    if (kind === 'calls') {
      assert.equal(await page.locator('.call-row-phone strong').first().innerText(), fixture.call.caller_number);
      assert.equal(await page.locator('.call-row-phone strong').nth(1).innerText(), 'Not recorded');
      assert.equal(await page.locator('.call-row-caller').first().innerText().then(text => text.includes(fixture.call.caller_number)), false, 'Phone number is repeated in the caller column.');
      assert.equal(await page.locator('.call-row-creator strong').first().innerText(), fixture.call.created_by_name);
    } else {
      assert.equal(await page.locator('.fault-row-people strong').nth(1).innerText(), 'Morgan & Team <import>');
      assert.equal(await page.locator('.fault-row-progress small').count(), 0, 'IT rows should not display the retired Owner field.');
      const affected = page.locator('[data-fault-row]:visible .fault-asset-list');
      for (const query of ['All Pods', 'Pod 7']) {
        await search.fill(query);
        assert.deepEqual(await affected.allTextContents(), ['All Pods'], 'A fault affecting all Pods must be findable by label or individual Pod.');
      }
      await search.fill('');
    }
    await page.locator(`[data-${prefix}-row]`).first().click();
    await page.waitForFunction(prefix => document.querySelector(`[data-${prefix}-detail]`).textContent.includes('Entered by'), prefix);
    assert.ok((await page.locator(`[data-${prefix}-detail]`).innerText()).includes('Jordan Example'));
    await page.close();
  }

  const page = await logPage('calls');
  const form = page.locator('[data-call-create-form]');
  const phone = form.locator('[name="caller_number"]');
  const save = form.locator('[type="submit"]');
  const open = async () => {
    await page.locator('[data-new-call]').click();
    await form.locator('[name="caller_name"]').fill('Casey Example');
    await form.locator('[name="subject"]').fill('Call about a rota change');
  };
  await open();
  await save.click();
  assert.equal(await page.evaluate(() => window.__requests.length), 0, 'Blank phone made an API request.');
  assert.equal(await phone.evaluate(input => input.validity.valueMissing), true);
  await phone.fill('    ');
  await save.click();
  assert.equal(await page.evaluate(() => window.__requests.length), 0, 'Whitespace phone made an API request.');
  assert.equal(await phone.evaluate(input => input.validity.valid), false);
  await form.evaluate(element => element.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
  assert.equal(await phone.evaluate(input => input.validity.customError), true);
  await form.locator('[data-dialog-close]').first().click();
  await open();
  assert.equal(await phone.evaluate(input => input.validity.customError), false, 'Reopening the form retained its validation error.');
  await phone.fill('  +44 (0)20 7946 0018 ext. 7  ');
  await page.evaluate(() => { window.__failSave = true; });
  const invalidFields = await form.evaluate(element => [...element.elements]
    .filter(input => input.willValidate && !input.validity.valid)
    .map(input => ({ name: input.name, value: input.value, message: input.validationMessage })));
  assert.deepEqual(invalidFields, [], 'Corrected call form remained invalid.');
  await save.click();
  await page.waitForFunction(() => window.__toasts.some(toast => toast[0] === 'Call not logged'));
  assert.equal(await save.isEnabled(), true, 'Save failure left the button disabled.');
  await page.evaluate(() => { window.__failSave = false; });
  await save.click();
  await page.waitForFunction(() => window.__toasts.some(toast => toast[0] === 'Call logged'));
  assert.equal(await save.isEnabled(), true, 'Successful save disabled the next call’s save button.');
  await open();
  await phone.fill('301');
  await save.click();
  await page.waitForFunction(() => window.__toasts.filter(toast => toast[0] === 'Call logged').length === 2);
  assert.equal(await save.isEnabled(), true);
  const requests = await page.evaluate(() => window.__requests);
  assert.equal(requests.length, 3);
  assert.equal(requests[0].options.body.caller_number, fixture.call.caller_number, 'Saved phone was not trimmed.');
  assert.equal(requests[2].options.body.caller_number, '301');
  await page.close();

  const priorityPage = await logPage('calls', 390);
  await priorityPage.evaluate(call => {
    const priorities = [
      { code: 'normal', name: 'Normal', colour: '#607D98', active: true, behaviour: 'standard' },
      { code: 'urgent', name: 'Urgent', colour: '#AC302D', active: true, behaviour: 'urgent' },
      { code: 'legacy', name: 'Legacy priority', colour: '#506781', active: false, behaviour: 'standard' },
      { code: 'retired', name: 'Retired priority', colour: '#718096', active: false, behaviour: 'standard' },
    ];
    const data = {
      call: { ...call, priority: 'legacy', priority_label: 'Legacy priority' },
      events: [], users: [], statuses: ['open', 'follow_up', 'waiting', 'completed'],
      category_options: [{ name: call.category, active: true, colour: '#8067A5' }],
      priority_options: priorities,
    };
    window.__setCallPriority = code => {
      const definition = priorities.find(item => item.code === code);
      Object.assign(data.call, { priority: code, priority_label: definition.name,
        priority_colour: definition.colour, priority_behaviour: definition.behaviour });
    };
    window.__callEdits = [];
    window.ERCHub.api = async (path, options) => {
      if (path !== '/api/call-log/1') throw new Error(`Unexpected call request: ${path}`);
      if (options?.method === 'POST') {
        const values = options.body;
        window.__callEdits.push(values);
        const { priority, ...details } = values;
        Object.assign(data.call, details);
        if (priority) {
          data.events.push({ event_type: 'priority_changed', message: 'Changed the priority.', old_value: data.call.priority,
            new_value: priority, created_at: '2026-10-02T12:00:00Z', actor_name: 'Test Admin' });
          window.__setCallPriority(priority);
        }
      }
      return { data: structuredClone(data) };
    };
  }, fixture.call);
  await priorityPage.locator('[data-call-row]').first().click();
  const openEdit = priorityPage.getByRole('button', { name: /Edit recorded details/ });
  const edit = priorityPage.locator('[data-call-edit-dialog]');
  const priority = edit.getByRole('combobox', { name: /^Priority\b/ });
  await openEdit.click();
  assert.equal(await priority.inputValue(), 'legacy');
  assert.deepEqual(await priority.locator('option').allTextContents(), ['Normal', 'Urgent', 'Legacy priority']);
  assert.ok(await edit.evaluate(dialog => dialog.scrollWidth <= dialog.clientWidth + 1), 'The edit form must fit a narrow viewport.');
  await priority.selectOption('urgent');
  await edit.locator('[name="subject"]').fill('Updated rota call');
  await edit.getByRole('button', { name: 'Save details', exact: true }).click();
  await edit.waitFor({ state: 'hidden' });
  assert.equal(await priorityPage.locator('[data-call-detail] .call-priority').textContent(), 'Urgent');
  assert.equal(await priorityPage.evaluate(() => window.__callEdits[0].priority), 'urgent');
  await priorityPage.getByRole('button', { name: /View full history/ }).click();
  const history = priorityPage.locator('[data-call-history-dialog]');
  await history.getByText('Changed the priority.', { exact: true }).waitFor();
  assert.equal(await history.locator('.call-event-change ins').textContent(), 'Urgent');
  await history.getByRole('button', { name: 'Back to call', exact: true }).click();

  await openEdit.click();
  assert.equal(await priority.inputValue(), 'urgent');
  await priorityPage.evaluate(() => window.__setCallPriority('normal'));
  await edit.locator('[name="message"]').fill('Corrected the recorded details');
  await edit.getByRole('button', { name: 'Save details', exact: true }).click();
  await edit.waitFor({ state: 'hidden' });
  assert.equal(await priorityPage.evaluate(() => Object.hasOwn(window.__callEdits[1], 'priority')), false);
  assert.equal(await priorityPage.locator('[data-call-detail] .call-priority').textContent(), 'Normal');
  await priorityPage.getByRole('button', { name: /Manage follow-up/ }).click();
  assert.equal(await priorityPage.locator('[data-call-workflow-dialog]').getByRole('combobox', { name: /^Priority\b/ }).inputValue(), 'normal');
  await priorityPage.close();
  assert.deepEqual(errors, []);
  console.log('Entrant search, detail attribution, live filters, phone validation, repeated entry and priority editing checks passed.');
} finally {
  await browser.close();
}

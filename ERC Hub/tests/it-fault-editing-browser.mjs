import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_operational_logs.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_LOGS_FIXTURE: '1' },
}));
try {
  for (const [width, role] of [[1440, 'admin'], [390, 'admin'], [320, 'admin'], [390, 'manager'], [1440, 'staff'], [390, 'observer']]) {
    const page = await browser.newPage({ viewport: { width, height: 950 }, timezoneId: 'America/Los_Angeles', reducedMotion: width === 320 ? 'reduce' : 'no-preference' });
    const errors = []; page.on('pageerror', error => errors.push(error.message));
    await page.clock.setFixedTime(new Date('2026-07-13T14:36:00Z'));
    await page.route('**/*', route => route.abort());
    await page.setContent(fixture.it.replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, ''));
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(({ fault, role }) => {
      window.__fault = { ...fault, revision: 5, reporter_user_id: 2, assigned_to_user_id: null, resolution_note: null, deleted_at: null };
      window.__requests = []; window.__events = []; window.__toasts = []; window.__refreshes = 0;
      const detail = () => ({ fault: structuredClone(window.__fault), can_manage: ['admin', 'manager'].includes(role),
        events: structuredClone(window.__events), assignment_users: [],
        statuses: ['open', 'investigating', 'waiting', 'resolved', 'closed'], priorities: ['low', 'normal', 'high', 'critical'] });
      window.ERCHubLive = { refresh: async () => { window.__refreshes++; } };
      window.ERCHub = { ...window.ERCHub, toast: (...args) => window.__toasts.push(args), api: async (path, options = {}) => {
        window.__requests.push({ path, ...options });
        if (!options.method) return { data: detail() };
        if (window.__failSave) throw new Error('A newer update was saved. Reopen the entry.');
        if (window.__holdSave) {
          window.__holdSave = false;
          await new Promise(resolve => { window.__releaseSave = resolve; });
        }
        if (path === '/api/it-faults') return { fault: { id: 99, reference: 'IT-00099' } };
        const before = window.__fault.title;
        window.__fault = { ...window.__fault, ...options.body, revision: window.__fault.revision + 1 };
        if ('occurred_at' in options.body) {
          window.__fault.occurred_at = `${options.body.occurred_at}:00Z`;
          window.__fault.occurred_label = '17 Nov 2026, 13:57';
        }
        window.__events.push({ id: window.__events.length + 1, event_type: 'entry_edited', actor_name: 'Editor',
          created_at: '2026-10-28T12:00:00Z', message: `Title\nBefore: ${before}\nAfter: ${window.__fault.title}`, old_value: null, new_value: null });
        return { data: detail() };
      } };
    }, { fault: fixture.fault, role });
    await page.addScriptTag({ path: resolve(root, 'public/assets/it-faults.js') });
    await page.locator('[data-fault-row]').first().click();
    const detail = page.locator('[data-fault-detail-dialog]');
    await detail.locator('[data-fault-detail-title]').filter({ hasText: fixture.fault.title }).waitFor();
    assert.equal(await detail.getByText('2 Oct 2026, 10:15', { exact: true }).count(), 1, 'The entry must show the saved occurrence in UK time.');
    assert.equal(await detail.locator('[name="assigned_to_user_id"]').count(), 0, 'IT progress controls must not offer assigned owners.');
    assert.equal(await detail.getByText('Assigned owner', { exact: true }).count(), 0, 'IT metadata must not display an owner.');
    if (!['admin', 'manager'].includes(role)) {
      assert.equal(await page.locator('[data-edit-fault]').count(), 0, `${role} received editing controls.`);
      assert.deepEqual(errors, []); await page.close(); continue;
    }
    const editor = page.locator('[data-fault-report-dialog]'), form = editor.locator('form'), save = form.locator('[type=submit]');
    const occurrence = form.getByLabel('Occurred At', { exact: true });
    const podPicker = form.locator('[data-fault-pods]');
    const pod = (name) => podPicker.getByRole('checkbox', { name, exact: true });
    const allPods = pod('All Pods');
    const checkedPods = () => podPicker.locator('[data-fault-pod]:checked').evaluateAll(inputs => inputs.map(input => input.value));
    const open = async () => { await page.locator('[data-edit-fault]').click(); await editor.waitFor({ state: 'visible' }); };
    await open();
    assert.equal(await editor.locator('h2').textContent(), 'Edit IT Entry');
    for (const field of ['title', 'description', 'category', 'component', 'priority', 'location']) {
      assert.equal(await form.locator(`[name=${field}]`).inputValue(), String(fixture.fault[field] ?? ''), `Edit did not prefill ${field}.`);
    }
    assert.deepEqual(await checkedPods(), ['Pod 3'], 'Editing did not load the original Pod.');
    assert.equal(await occurrence.inputValue(), '2026-10-02T10:15', 'Edit must show the Hub time even on a computer in a different timezone.');
    await form.locator('[name=title]').fill('Cancelled Draft');
    assert.equal(await editor.locator('[data-dialog-close]').last().isVisible(), true, `${width}: Cancel is hidden.`);
    await editor.locator('[data-dialog-close]').last().click();
    assert.equal(await detail.isVisible(), true, 'Cancelling edit must return to the existing entry.');
    assert.equal(await page.evaluate(() => window.__requests.filter(request => request.method === 'POST').length), 0);
    await open();
    assert.equal(await form.locator('[name=title]').inputValue(), fixture.fault.title);
    await form.locator('[name=title]').fill('Corrected Network Entry');
    await form.locator('[name=description]').fill('Revised details with <script>untrusted text</script> preserved as plain text.');
    await form.locator('[name=category]').selectOption('Suggestion');
    await form.locator('[name=component]').selectOption('Software');
    await form.locator('[name=priority]').selectOption('high');
    await form.locator('[name=location]').fill('Office');
    await occurrence.fill('2026-11-17T13:57');
    await pod('Pod 3').uncheck();
    await pod('Pod 5').check();
    await pod('Pod 10').check();
    assert.equal(await podPicker.getByRole('status').textContent(), '2 selected');
    assert.equal(await editor.evaluate(node => { const r = node.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight; }), true, `${width}: edit popup escapes viewport.`);
    assert.equal(await editor.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true);
    await page.screenshot({ path: resolve(root, `tmp/it-entry-edit-${role}-${width}.png`) });
    await page.evaluate(() => { window.__failSave = true; });
    await save.click();
    await page.waitForFunction(() => window.__toasts.some(args => args[0] === 'IT Changes Not Saved'));
    assert.equal(await editor.isVisible(), true, 'A failed edit discarded the popup.');
    assert.equal(await form.locator('[name=title]').inputValue(), 'Corrected Network Entry');
    assert.equal(await occurrence.inputValue(), '2026-11-17T13:57', 'A failed edit must retain the occurrence draft.');
    assert.equal(await save.isEnabled(), true);
    await page.evaluate(() => { window.__failSave = false; window.__holdSave = true; });
    await save.click();
    await page.waitForFunction(() => Boolean(window.__releaseSave));
    assert.equal(await save.isDisabled(), true);
    await page.evaluate(() => {
      const form = document.querySelector('[data-fault-report-form]');
      form.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true }));
      window.__releaseSave(); delete window.__releaseSave;
    });
    await editor.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => document.querySelector('[data-fault-detail-title]')?.textContent === 'Corrected Network Entry');
    const posts = await page.evaluate(() => window.__requests.filter(request => request.method === 'POST'));
    assert.equal(posts.length, 2, 'A pending save must not be submitted twice.');
    assert.equal(posts[1].path, '/api/it-faults/1');
    assert.equal(posts[1].body.revision, 5);
    assert.equal(posts[1].body.asset_name, 'Pod 5, Pod 10');
    assert.equal(posts[1].body.occurred_at, '2026-11-17T13:57');
    assert.equal('reporter_user_id' in posts[1].body, false);
    assert.match(await detail.locator('[data-fault-detail-subtitle]').textContent(), /Jordan Example/);
    assert.equal(await detail.locator('.fault-description script').count(), 0, 'Edited details were rendered as HTML.');
    await detail.locator('.fault-event details summary').click();
    assert.match(await detail.locator('.fault-event details p').textContent(), /Before: Pod 3.*After: Corrected/s);
    await open();
    assert.deepEqual(await checkedPods(), ['Pod 5', 'Pod 10'], 'Reopening an entry did not restore all saved Pods.');
    assert.equal(await occurrence.inputValue(), '2026-11-17T13:57');
    await editor.locator('[data-dialog-close]').last().click();
    await detail.locator('[data-dialog-close]').click();
    await page.waitForFunction(() => window.__refreshes > 0);

    // Historical fields outside today’s lists remain editable without forcing new values.
    await page.evaluate(() => { Object.assign(window.__fault, { asset_name: 'Service Laptop', component: 'Previous Component', description: '', revision: 8, occurred_at: null, occurred_label: null }); });
    await page.locator('[data-fault-row]').first().click(); await page.locator('[data-edit-fault]').waitFor();
    await open();
    assert.deepEqual(await checkedPods(), []);
    assert.match(await podPicker.locator('[data-fault-pod-help]').textContent(), /Previously recorded: Service Laptop/);
    assert.equal(await form.locator('[name=component]').inputValue(), 'Previous Component');
    assert.equal(await form.locator('[name=description]').evaluate(node => node.required), false);
    assert.equal(await occurrence.inputValue(), '', 'A historical entry without an occurrence must not guess a timestamp.');
    await editor.locator('[data-dialog-close]').last().click();
    await detail.locator('[data-dialog-close]').click();
    await page.locator('[data-new-fault]').click();
    assert.equal(await editor.locator('h2').textContent(), 'Issue or suggestion?');
    assert.equal(await form.locator('[data-fault-previous-value]').count(), 0, 'Historical options leaked into a new entry.');
    assert.deepEqual(await checkedPods(), []);
    assert.equal(await pod('Pod 1').evaluate(node => node.validity.customError), true);
    assert.equal(await form.locator('[name=description]').evaluate(node => node.required), true);
    assert.equal(await form.locator('[name=priority]').inputValue(), 'normal');
    assert.equal(await occurrence.inputValue(), '2026-07-13T15:36', 'New entries must default to the current UK time.');
    await form.locator('[name=title]').fill('A New IT Report');
    await form.locator('[name=description]').fill('A separate new issue with enough useful detail.');
    await occurrence.fill('2026-11-20T19:05');
    await allPods.check();
    assert.equal((await checkedPods()).length, 10);
    await pod('Pod 7').uncheck();
    assert.equal(await allPods.evaluate(input => input.indeterminate), true);
    assert.equal(await podPicker.getByRole('status').textContent(), '9 selected');
    await allPods.check();
    await allPods.uncheck();
    assert.equal((await checkedPods()).length, 0);
    assert.equal(await pod('Pod 1').evaluate(node => node.validity.customError), true);
    await allPods.focus();
    await page.keyboard.press('Space');
    assert.equal(await podPicker.getByRole('status').textContent(), '10 selected');
    if (process.env.ERC_IT_ENTRY_OUTPUT) await editor.screenshot({ path: resolve(process.env.ERC_IT_ENTRY_OUTPUT, `new-it-entry-${role}-${width}.png`), animations: 'disabled' });
    assert.deepEqual(await form.evaluate(node => [...node.elements].filter(control => control.willValidate && !control.validity.valid).map(control => ({ name: control.name, value: control.value, validation: control.validationMessage }))), [], `${width}: new entry has invalid controls.`);
    await save.click(); await editor.waitFor({ state: 'hidden' });
    const created = await page.evaluate(() => window.__requests.filter(request => request.method === 'POST').at(-1));
    assert.equal(created.path, '/api/it-faults');
    assert.equal(created.body.asset_name, 'All Pods');
    assert.equal(created.body.occurred_at, '2026-11-20T19:05');
    assert.equal('revision' in created.body, false, 'New entry submission inherited an editing revision.');
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('IT entry UI: All Pods, partial selection, occurrence in UK time, permissions, add/edit, cancel/retry, legacy fields and desktop/mobile layouts passed.');
} finally { await browser.close(); }

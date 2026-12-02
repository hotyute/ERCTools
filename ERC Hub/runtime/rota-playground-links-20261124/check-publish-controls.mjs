import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';

const root = process.cwd();
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: 'sticky' },
}));
fixture.data.month_record.status = 'draft';

const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 970 }, timezoneId: 'Europe/London' });
  await page.route('https://rota-publish.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
  await page.goto('https://rota-publish.test/rota?month=' + fixture.data.month);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    document.body.dataset.notificationsLive = '0';
    document.body.dataset.sessionIdleMinutes = '0';
    window.EventSource = class { addEventListener() {} close() {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(data => {
    window.ERCHub.api = async (path, options) => {
      if (path.startsWith('/api/rota/month?')) return { data: structuredClone(data) };
      if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
      if (path === '/api/rota/staff/temporary') return { staff: [] };
      if (path === '/api/rota/month' && options.method === 'POST') {
        window.submittedMonth = options.body;
        return { month_record: options.body };
      }
      throw new Error('Unexpected test request');
    };
  }, fixture.data);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.locator('[data-month-status]').getByText('Draft rota', { exact: true }).waitFor();
  await page.getByRole('button', { name: 'Edit Rota' }).click();
  await page.getByRole('button', { name: 'Publish & notes' }).click();
  const settings = page.getByRole('dialog', { name: 'Publish the rota' });
  await settings.getByText('Published', { exact: true }).click();
  await settings.getByRole('button', { name: 'Save month' }).click();
  await page.locator('[data-month-status]').getByText('Published', { exact: true }).waitFor();
  assert.deepEqual(await page.evaluate(() => window.submittedMonth), {
    month: fixture.data.month,
    status: 'published',
    announcement: fixture.data.month_record.announcement ?? '',
  });
  console.log('Edit Rota, Publish & notes, Published and Save month verified in the browser.');
} finally {
  await browser.close();
}
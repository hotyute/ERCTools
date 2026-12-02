import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = process.cwd();
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  env: { ...process.env, ERC_NOTICE_ATTACHMENTS_FIXTURE: '1' }, encoding: 'utf8',
});
const systemChrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(systemChrome) ? systemChrome : undefined });
try {
  const page = await browser.newPage({ viewport: { width: 1080, height: 800 } });
  const errors = [];
  page.on('pageerror', (error) => { errors.push(error.message); console.log('PAGE ERROR', error.stack); });
  await page.setContent(`<!doctype html><html><body>${markup}</body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    window.__noticeUpload = null;
    window.ERCHub = {
      api: async (path, options) => {
        if (/^\/api\/notices\/\d+$/.test(path)) {
          const body = options.body;
          window.__noticeUpload = {
            multipart: body instanceof FormData,
            payload: JSON.parse(body.get('notice_payload')),
            names: body.getAll('attachments[]').map((file) => file.name),
          };
          return { notice: { id: Number(path.split('/').pop()) } };
        }
        throw new Error(`Unexpected API call: ${path}`);
      },
      toast: () => {}, formatRelative: () => 'recently', url: (path) => path,
      showDialog: (dialog) => dialog.showModal(), closeDialog: (dialog) => dialog.close(),
    };
    window.ERCHubLinkPreviews = { create: () => ({ bind: () => {}, inline: () => {} }), linkifyRichSurface: () => {}, mediaDescriptor: () => null };
    window.ERCHubLive = { refresh: async () => {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board-views.js') });
  await page.evaluate(() => document.addEventListener('click', (event) => {
    console.log('CLICK TARGET', event.target.tagName, event.target.className?.baseVal || event.target.className);
  }, true));
  page.on('console', message => { if (message.text().startsWith('CLICK TARGET')) console.log(message.text()); });

  const card = page.locator('[data-notice-card]').first();
  assert.match(await card.locator('.notice-classic-summary').innerText(), /4 attachments/);
  await card.locator('[data-notice-classic-expand][aria-controls]').click();
  const toggle = card.locator('[data-notice-attachments-toggle]');
  assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
  assert.equal(await toggle.locator('.notice-attachment-chevron.ui-chevron').count(), 1);
  await toggle.click();
  assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
  assert.equal(await card.locator('.notice-attachment-photo img').count(), 1);
  assert.equal(await card.locator('.notice-attachment-audio audio[controls]').count(), 1);
  assert.equal(await card.locator('.notice-attachment-video video[controls]').count(), 1);
  assert.equal(await card.locator('.notice-attachment-file[download]').count(), 1);
  if (process.env.ERC_NOTICE_ATTACHMENT_SCREENSHOT) {
    await page.screenshot({ path: process.env.ERC_NOTICE_ATTACHMENT_SCREENSHOT });
  }
  await card.locator('[data-edit-notice]').last().click();
  const editor = page.locator('[data-notice-attachment-editor]');
  assert.equal(await editor.locator('.notice-attachment-edit-row').count(), 4);
  await editor.locator('.notice-attachment-edit-row').first().getByRole('button', { name: 'Remove' }).click();
  await editor.locator('.notice-attachment-edit-row').nth(1).getByRole('button', { name: 'Remove' }).click();
  const [tooLargeChooser] = await Promise.all([
    page.waitForEvent('filechooser'),
    page.locator('[data-notice-add-attachments]').click(),
  ]);
  await tooLargeChooser.setFiles({ name: 'oversize.pdf', mimeType: 'application/pdf', buffer: Buffer.alloc(5 * 1024 * 1024 + 1) });
  assert.equal(await editor.locator('.notice-attachment-edit-row').count(), 4);
  const [chooser] = await Promise.all([
    page.waitForEvent('filechooser'),
    page.locator('[data-notice-add-attachments]').click(),
  ]);
  assert.equal(chooser.isMultiple(), true, 'The native Notice Board picker must allow multi-selection.');
  await chooser.setFiles([
    { name: 'new-briefing.mp3', mimeType: 'audio/mpeg', buffer: Buffer.from('ID3\0\0\0\0\0\0\0') },
    { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('Notes') },
  ]);
  assert.equal(await editor.locator('.notice-attachment-edit-row').count(), 6, 'Every file selected in one picker action must appear.');
  await page.locator('[data-notice-form]').evaluate((form) => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
  await page.waitForFunction(() => window.__noticeUpload !== null);
  const uploaded = await page.evaluate(() => window.__noticeUpload);
  assert.equal(uploaded.multipart, true);
  assert.deepEqual(uploaded.payload.remove_attachment_ids, [41, 42]);
  assert.deepEqual(uploaded.names, ['new-briefing.mp3', 'notes.txt']);
  await page.evaluate(() => {
    const board = document.querySelector('[data-notice-board]');
    board.dataset.attachmentsEnabled = '0';
    board.dispatchEvent(new Event('erc:live-rendered'));
  });
  assert.equal(await page.locator('[data-notice-add-attachments]').isHidden(), true);
  assert.equal(await page.locator('[data-notice-attachment-input]').isDisabled(), true);
  assert.deepEqual(errors, []);
  console.log('Notice attachment browser checks passed.');
} finally {
  await browser.close();
}

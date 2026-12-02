import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const projectRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const attemptScript = resolve(projectRoot, 'public/assets/test-attempt.js');

const eventTypes = [
  'visibility_hidden', 'window_blur', 'fullscreen_exit', 'copy', 'cut', 'paste',
  'context_menu', 'blocked_shortcut', 'duplicate_tab', 'refresh', 'network_reconnect',
  'multiple_displays_at_gate', 'multiple_displays_during_attempt',
  'display_configuration_changed', 'screen_check_unavailable',
];

const fixture = `<!doctype html><html><body>
  <div data-test-attempt data-attempt-id="101">
    <section data-security-gate>
      <div class="security-checklist"><span><b>A</b></span><span><b>B</b></span><span><b>C</b></span>
        <span class="screen-check pending" data-screen-check><i></i><b data-screen-check-title>Checking displays</b><small data-screen-check-copy></small></span>
      </div>
      <label data-screen-attestation hidden><input type="checkbox" data-screen-attestation-input></label>
      <button type="button" data-enter-test disabled>Enter</button>
    </section>
    <section data-secure-workspace hidden>
      <div data-fullscreen-blocker hidden><button type="button" data-return-fullscreen>Return</button></div>
      <div data-display-blocker hidden><button type="button" data-recheck-displays>Recheck</button></div>
      <span data-test-timer></span>
      <span data-answer-progress></span>
      <span class="integrity-counter"><strong data-integrity-progress></strong></span>
      <span data-question-position></span>
      <div data-question-stage></div>
      <div data-question-nav></div>
      <div data-autosave-state><span></span></div>
      <button type="button" data-prev-question>Previous</button>
      <button type="button" data-next-question>Next</button>
      <button type="button" data-submit-test>Submit</button>
    </section>
  </div>
</body></html>`;

function policies(overrides = {}) {
  return Object.fromEntries(eventTypes.map((eventType) => [eventType, {
    classification: overrides[eventType] || 'review',
    counts_toward_limit: false,
    auto_submit: false,
  }]));
}

async function scenario(browser, {
  displayCount = 1,
  rules = {},
  requireFullscreen = false,
  reloaded = false,
  previouslyEntered = false,
  screenCheckUnavailable = false,
  forcedEvent = null,
} = {}) {
  const page = await browser.newPage();
  await page.route('https://anti-cheat.test/**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: fixture }));
  await page.goto('https://anti-cheat.test/attempt/101');
  await page.evaluate((config) => {
    window.__displayCount = config.displayCount;
    window.__integrityEvents = [];
    window.__toasts = [];
    window.__hiddenForTest = false;
    window.__fullscreenForTest = null;
    const screenDetails = new EventTarget();
    Object.defineProperty(screenDetails, 'screens', { configurable: true, get: () => Array.from({ length: window.__displayCount }, () => ({})) });
    window.__screenDetailsForTest = screenDetails;
    window.getScreenDetails = async () => {
      if (config.screenCheckUnavailable) throw new DOMException('Permission denied', 'NotAllowedError');
      return screenDetails;
    };
    Object.defineProperty(window.screen, 'isExtended', {
      configurable: true,
      get: () => config.screenCheckUnavailable ? undefined : window.__displayCount > 1,
    });
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => window.__hiddenForTest });
    Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => window.__fullscreenForTest });
    document.documentElement.requestFullscreen = async () => {
      window.__fullscreenForTest = document.documentElement;
      document.dispatchEvent(new Event('fullscreenchange'));
    };
    document.exitFullscreen = async () => {
      window.__fullscreenForTest = null;
      document.dispatchEvent(new Event('fullscreenchange'));
    };
    if (config.reloaded) {
      Object.defineProperty(performance, 'getEntriesByType', { configurable: true, value: () => [{ type: 'reload' }] });
    }
    if (config.previouslyEntered) sessionStorage.setItem('erc-hub-test-entered-101', '1');

    const attempt = {
      id: 101,
      attempt_number: 1,
      title: 'Anti-cheat diagnostic',
      instructions: '',
      expires_at: new Date(Date.now() + 3600000).toISOString(),
      server_time: new Date().toISOString(),
      remaining_seconds: 3600,
      require_fullscreen: config.requireFullscreen,
      max_focus_violations: 3,
      focus_violations: 0,
      integrity_rules: config.rules,
      questions: [{ id: 1, display_order: 1, question_text: 'Diagnostic', question_type: 'text', options: [], answer: [], points: 1 }],
    };
    window.ERCHub = {
      api: async (url, options = {}) => {
        if (!options.method) return { data: attempt };
        if (url.endsWith('/event')) {
          window.__integrityEvents.push(options.body.event_type);
          const forced = options.body.event_type === config.forcedEvent;
          return { data: {
            focus_violations: forced ? 3 : 0,
            max_focus_violations: 3,
            classification: config.rules[options.body.event_type]?.classification || 'review',
            forced_submit: forced,
            finished: forced,
            result_url: forced ? '/tests/result/101' : null,
          } };
        }
        if (url.endsWith('/answer')) return { data: { answer: options.body.answer } };
        if (url.endsWith('/submit')) return { data: { result_url: '/tests/result/101' } };
        throw new Error(`Unexpected API call: ${url}`);
      },
      url: (value) => value,
      toast: (...args) => window.__toasts.push(args),
      confirm: async () => false,
    };
  }, { displayCount, rules: policies(rules), requireFullscreen, reloaded, previouslyEntered, screenCheckUnavailable, forcedEvent });
  await page.addScriptTag({ path: attemptScript });
  await page.waitForFunction(() => document.querySelector('[data-screen-check-title]')?.textContent !== 'Checking displays');
  return page;
}

async function enter(page) {
  await page.locator('[data-enter-test]').click();
  await page.waitForFunction(() => document.querySelector('[data-secure-workspace]')?.hidden === false);
}

async function waitForEvent(page, eventType) {
  await page.waitForFunction((expected) => window.__integrityEvents.includes(expected), eventType);
}

const browser = await chromium.launch({
  headless: true,
  executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe',
});

try {
  {
    const page = await scenario(browser, { displayCount: 2, rules: { multiple_displays_at_gate: 'record', multiple_displays_during_attempt: 'record' } });
    assert.equal(await page.locator('[data-enter-test]').isEnabled(), true, 'Record-only multi-display entry should be enabled');
    await waitForEvent(page, 'multiple_displays_at_gate');
    await enter(page);
    assert.equal(await page.locator('[data-display-blocker]').isHidden(), true, 'Record-only multi-display use should not interrupt the test');
    await page.close();
  }

  {
    const page = await scenario(browser, { displayCount: 2, rules: { multiple_displays_at_gate: 'breach' } });
    assert.equal(await page.locator('[data-enter-test]').isDisabled(), true, 'Breach multi-display entry should be blocked');
    assert.equal(await page.locator('[data-screen-check]').evaluate((node) => node.classList.contains('blocked')), true);
    await page.close();
  }

  {
    const page = await scenario(browser, { rules: { copy: 'record', cut: 'review', paste: 'breach', context_menu: 'review', blocked_shortcut: 'breach' } });
    await enter(page);
    const actions = await page.evaluate(() => {
      const fire = (event) => { document.dispatchEvent(event); return event.defaultPrevented; };
      return {
        copy: fire(new Event('copy', { bubbles: true, cancelable: true })),
        cut: fire(new Event('cut', { bubbles: true, cancelable: true })),
        paste: fire(new Event('paste', { bubbles: true, cancelable: true })),
        context: fire(new Event('contextmenu', { bubbles: true, cancelable: true })),
        shortcut: fire(new KeyboardEvent('keydown', { key: 'F12', bubbles: true, cancelable: true })),
      };
    });
    assert.deepEqual(actions, { copy: false, cut: false, paste: true, context: false, shortcut: true });
    for (const eventType of ['copy', 'cut', 'paste', 'context_menu', 'blocked_shortcut']) await waitForEvent(page, eventType);
    await page.close();
  }

  {
    const page = await scenario(browser, { screenCheckUnavailable: true, rules: { screen_check_unavailable: 'record' } });
    assert.equal(await page.locator('[data-enter-test]').isEnabled(), true, 'A record-only unavailable display check should allow entry');
    await waitForEvent(page, 'screen_check_unavailable');
    await enter(page);
    assert.equal(await page.locator('[data-display-blocker]').isHidden(), true, 'A record-only unavailable check should not interrupt the test');
    await page.close();
  }

  {
    const page = await scenario(browser, { rules: { multiple_displays_at_gate: 'record', multiple_displays_during_attempt: 'breach', display_configuration_changed: 'review' } });
    await enter(page);
    await page.evaluate(() => {
      window.__displayCount = 2;
      window.__screenDetailsForTest.dispatchEvent(new Event('screenschange'));
    });
    await waitForEvent(page, 'display_configuration_changed');
    await waitForEvent(page, 'multiple_displays_during_attempt');
    assert.equal(await page.locator('[data-display-blocker]').isVisible(), true, 'A during-attempt display breach should interrupt the test');
    await page.close();
  }

  {
    const page = await scenario(browser, { requireFullscreen: true, rules: { fullscreen_exit: 'record' } });
    await enter(page);
    await page.evaluate(() => document.exitFullscreen());
    await waitForEvent(page, 'fullscreen_exit');
    assert.equal(await page.locator('[data-fullscreen-blocker]').isVisible(), true, 'Require fullscreen remains a per-test workspace gate');
    await page.close();
  }

  {
    const page = await scenario(browser, { reloaded: true, previouslyEntered: false });
    await enter(page);
    await page.waitForTimeout(80);
    assert.equal((await page.evaluate(() => window.__integrityEvents)).includes('refresh'), false, 'Reloading before first entry should not be flagged');
    await page.close();

    const resumed = await scenario(browser, { reloaded: true, previouslyEntered: true });
    await enter(resumed);
    await waitForEvent(resumed, 'refresh');
    await resumed.close();
  }

  {
    const page = await scenario(browser);
    await enter(page);
    await page.evaluate(() => {
      window.__hiddenForTest = true;
      document.dispatchEvent(new Event('visibilitychange'));
      window.__hiddenForTest = false;
      window.dispatchEvent(new Event('blur'));
      window.dispatchEvent(new Event('online'));
      const peer = new BroadcastChannel('erc-hub-test-101');
      window.__antiCheatPeer = peer;
      peer.postMessage({ type: 'active', tabId: 'different-tab' });
    });
    for (const eventType of ['visibility_hidden', 'window_blur', 'network_reconnect', 'duplicate_tab']) await waitForEvent(page, eventType);
    await page.close();
  }

  {
    const page = await scenario(browser, { forcedEvent: 'copy', rules: { copy: 'breach' } });
    await enter(page);
    await page.evaluate(() => document.dispatchEvent(new Event('copy', { bubbles: true, cancelable: true })));
    await page.waitForFunction(() => window.__toasts.some((toast) => toast[0] === 'Test submitted'));
    await page.close();
  }

  console.log('Anti-cheat browser checks passed (15 configured signals covered).');
} finally {
  await browser.close();
}

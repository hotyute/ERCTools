(() => {
  'use strict';
  const root = document.querySelector('[data-test-attempt]');
  const hub = window.ERCHub;
  if (!root || !hub) return;

  const attemptId = Number(root.dataset.attemptId);
  const gate = root.querySelector('[data-security-gate]');
  const workspace = root.querySelector('[data-secure-workspace]');
  const stage = root.querySelector('[data-question-stage]');
  const nav = root.querySelector('[data-question-nav]');
  const timer = root.querySelector('[data-test-timer]');
  const answerProgress = root.querySelector('[data-answer-progress]');
  const integrityProgress = root.querySelector('[data-integrity-progress]');
  const position = root.querySelector('[data-question-position]');
  const previousButton = root.querySelector('[data-prev-question]');
  const nextButton = root.querySelector('[data-next-question]');
  const submitButton = root.querySelector('[data-submit-test]');
  const autosave = root.querySelector('[data-autosave-state]');
  const fullscreenBlocker = root.querySelector('[data-fullscreen-blocker]');
  const displayBlocker = root.querySelector('[data-display-blocker]');
  const enterButton = root.querySelector('[data-enter-test]');
  const screenCheck = root.querySelector('[data-screen-check]');
  const screenAttestation = root.querySelector('[data-screen-attestation]');
  const screenAttestationInput = root.querySelector('[data-screen-attestation-input]');
  let attempt;
  let current = 0;
  let entered = false;
  let finishing = false;
  let saveTimer = null;
  let timerHandle = null;
  let serverOffset = 0;
  let lastEvent = new Map();
  let channel;
  let screenDetails = null;
  let screenPoll = null;
  let lastDisplayCount = null;
  let gateDisplayEventLogged = false;
  let unavailableEventLogged = false;
  let displayPermissionDenied = false;
  const enteredStorageKey = `erc-hub-test-entered-${attemptId}`;
  let resumedEnteredSession = false;
  try { resumedEnteredSession = window.sessionStorage.getItem(enteredStorageKey) === '1'; } catch {}

  const integrityClassification = (eventType) => attempt?.integrity_rules?.[eventType]?.classification || 'review';
  const enforcesSignal = (eventType) => integrityClassification(eventType) === 'breach';

  const setSaveState = (state, text) => {
    if (!autosave) return;
    autosave.className = `autosave-state ${state}`;
    autosave.querySelector('span').textContent = text;
  };

  const remainingSeconds = () => Math.max(0, Math.ceil((Date.parse(attempt.expires_at) - (Date.now() + serverOffset)) / 1000));
  const renderTimer = () => {
    const remaining = remainingSeconds();
    const hours = Math.floor(remaining / 3600);
    const minutes = Math.floor((remaining % 3600) / 60);
    const seconds = remaining % 60;
    timer.textContent = `${hours ? `${String(hours).padStart(2, '0')}:` : ''}${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
    timer.classList.toggle('warning', remaining <= 300);
    timer.classList.toggle('critical', remaining <= 60);
    if (remaining === 0 && !finishing) finishForTimeout();
  };

  async function finishForTimeout() {
    finishing = true;
    clearInterval(timerHandle);
    try {
      const response = await hub.api(`/api/tests/attempts/${attemptId}`);
      window.location.assign(hub.url(response.data.result_url || `/tests/result/${attemptId}`));
    } catch (error) {
      finishing = false;
      hub.toast('Time has ended', error.message, 'error', 5000);
    }
  }

  function updateProgress() {
    const answered = attempt.questions.filter((question) => Array.isArray(question.answer) && question.answer.length > 0).length;
    answerProgress.textContent = `${answered} / ${attempt.questions.length}`;
    [...nav.children].forEach((button, index) => {
      button.classList.toggle('active', index === current);
      button.classList.toggle('answered', attempt.questions[index].answer?.length > 0);
    });
  }

  function answerFromStage(question) {
    if (question.question_type === 'text') {
      const value = stage.querySelector('textarea')?.value.trim() || '';
      return value ? [value] : [];
    }
    return [...stage.querySelectorAll('input:checked')].map((input) => input.value);
  }

  async function saveCurrent(immediate = false) {
    clearTimeout(saveTimer);
    const question = attempt.questions[current];
    if (!question) return;
    const answer = answerFromStage(question);
    if (JSON.stringify(answer) === JSON.stringify(question.answer || [])) return;
    const execute = async () => {
      setSaveState('saving', 'Saving answer…');
      try {
        const response = await hub.api(`/api/tests/attempts/${attemptId}/answer`, {
          method: 'POST', body: { question_id: question.id, answer },
        });
        question.answer = response.data.answer;
        updateProgress();
        setSaveState('saved', 'All answers saved');
      } catch (error) {
        setSaveState('error', 'Answer not saved');
        hub.toast('Autosave failed', error.message, 'error', 5000);
        throw error;
      }
    };
    if (immediate) return execute();
    saveTimer = window.setTimeout(execute, 650);
  }

  function renderQuestion() {
    const question = attempt.questions[current];
    if (!question) return;
    stage.replaceChildren();
    const heading = document.createElement('header');
    const kicker = document.createElement('span'); kicker.className = 'eyebrow'; kicker.textContent = `QUESTION ${current + 1} OF ${attempt.questions.length}`;
    const title = document.createElement('h2'); title.textContent = question.question_text;
    const meta = document.createElement('p'); meta.textContent = `${question.points} point${question.points === 1 ? '' : 's'} · ${question.question_type === 'multiple' ? 'Choose every correct answer' : question.question_type === 'text' ? 'Enter your answer' : 'Choose one answer'}`;
    heading.append(kicker, title, meta);
    stage.append(heading);
    if (question.question_type === 'text') {
      const label = document.createElement('label'); label.className = 'secure-text-answer';
      const textarea = document.createElement('textarea'); textarea.maxLength = 2000; textarea.placeholder = 'Type your answer here'; textarea.value = question.answer?.[0] || '';
      textarea.addEventListener('input', () => saveCurrent());
      label.append(textarea);
      stage.append(label);
    } else {
      const choices = document.createElement('div'); choices.className = 'secure-answer-list';
      question.options.forEach((option, index) => {
        const label = document.createElement('label');
        const input = document.createElement('input'); input.type = question.question_type === 'multiple' ? 'checkbox' : 'radio'; input.name = `question-${question.id}`; input.value = String(option.key); input.checked = question.answer?.includes(String(option.key));
        const marker = document.createElement('i'); marker.textContent = String.fromCharCode(65 + index);
        const copy = document.createElement('span'); copy.textContent = option.text;
        input.addEventListener('change', () => saveCurrent(true));
        label.append(input, marker, copy);
        choices.append(label);
      });
      stage.append(choices);
    }
    position.textContent = `${current + 1} / ${attempt.questions.length}`;
    previousButton.disabled = current === 0;
    const last = current === attempt.questions.length - 1;
    nextButton.hidden = last;
    submitButton.hidden = !last;
    updateProgress();
  }

  function renderNavigator() {
    nav.replaceChildren();
    attempt.questions.forEach((question, index) => {
      const button = document.createElement('button'); button.type = 'button'; button.textContent = String(index + 1); button.setAttribute('aria-label', `Go to question ${index + 1}`);
      button.addEventListener('click', async () => {
        try { await saveCurrent(true); } catch { return; }
        current = index;
        renderQuestion();
      });
      nav.append(button);
    });
  }

  async function logIntegrity(eventType, details = {}, { allowBeforeEntry = false } = {}) {
    if ((!entered && !allowBeforeEntry) || finishing) return;
    const now = Date.now();
    if (now - (lastEvent.get(eventType) || 0) < 1200) return;
    lastEvent.set(eventType, now);
    try {
      const response = await hub.api(`/api/tests/attempts/${attemptId}/event`, {
        method: 'POST', body: { event_type: eventType, details: { ...details, at: new Date().toISOString() } },
      });
      const data = response.data;
      integrityProgress.textContent = `${data.focus_violations} / ${data.max_focus_violations}`;
      integrityProgress.closest('.integrity-counter')?.classList.toggle('warning', data.focus_violations > 0);
      if (data.forced_submit) {
        finishing = true;
        hub.toast('Test submitted', 'The integrity threshold was reached.', 'error', 4500);
        window.setTimeout(() => window.location.assign(hub.url(data.result_url)), 700);
      }
    } catch (error) {
      if (!finishing) hub.toast('Integrity log delayed', error.message, 'error');
    }
  }

  function logUnavailableDisplayCheck(source, details = {}) {
    if (unavailableEventLogged) return;
    unavailableEventLogged = true;
    logIntegrity('screen_check_unavailable', {
      source,
      secure_context: window.isSecureContext,
      candidate_attested_single_display: Boolean(screenAttestationInput?.checked),
      ...details,
    }, { allowBeforeEntry: true });
  }

  function setScreenStatus(mode, title, copy) {
    if (!screenCheck) return;
    screenCheck.classList.remove('pending', 'clear', 'blocked', 'limited', 'recorded');
    screenCheck.classList.add(mode);
    screenCheck.querySelector('[data-screen-check-title]').textContent = title;
    screenCheck.querySelector('[data-screen-check-copy]').textContent = copy;
    const icon = screenCheck.querySelector('i');
    if (icon) icon.textContent = mode === 'clear' ? '✓' : mode === 'blocked' ? '!' : mode === 'recorded' ? '•' : '▣';
  }

  function detectedDisplayCount() {
    if (screenDetails?.screens && Number.isFinite(screenDetails.screens.length)) return screenDetails.screens.length;
    if (typeof window.screen.isExtended === 'boolean') return window.screen.isExtended ? 2 : 1;
    return null;
  }

  function applyDisplayCount(count, source = 'browser') {
    const previous = lastDisplayCount;
    lastDisplayCount = count;
    const configurationSignal = ['screenschange', 'current-screen-change', 'screen-change'].includes(source)
      || (previous !== null && count !== null && previous !== count);
    if (entered && configurationSignal) {
      logIntegrity('display_configuration_changed', {
        previous_display_count: previous,
        display_count: count,
        source,
      });
    }
    if (count === null) {
      logUnavailableDisplayCheck(source);
      const unavailableBlocks = enforcesSignal('screen_check_unavailable');
      setScreenStatus(
        unavailableBlocks ? 'blocked' : integrityClassification('screen_check_unavailable') === 'record' ? 'recorded' : 'limited',
        unavailableBlocks ? 'Display check required' : 'Display check limited',
        unavailableBlocks
          ? 'Confirm that Windows is using one active display before entering.'
          : 'The unavailable check will be logged, but it will not block entry.'
      );
      if (screenAttestation) screenAttestation.hidden = !unavailableBlocks;
      if (enterButton) enterButton.disabled = unavailableBlocks && !screenAttestationInput?.checked;
      return;
    }
    if (screenAttestation) screenAttestation.hidden = true;
    const multiple = count > 1;
    const entryBlocks = !entered && multiple && enforcesSignal('multiple_displays_at_gate');
    const duringAttemptBlocks = multiple && enforcesSignal('multiple_displays_during_attempt');
    const classification = integrityClassification(entered ? 'multiple_displays_during_attempt' : 'multiple_displays_at_gate');
    setScreenStatus(
      entryBlocks || (entered && duringAttemptBlocks) ? 'blocked' : multiple && classification === 'record' ? 'recorded' : multiple ? 'limited' : 'clear',
      multiple ? `${count} displays detected` : 'Single display confirmed',
      entryBlocks
        ? 'This signal is configured as a breach. Switch Windows to one active display before entering.'
        : multiple
          ? `This signal will be ${classification === 'record' ? 'recorded only' : 'sent for review'} and will not block the test.`
          : 'No additional active display is exposed to the test.'
    );
    if (!entered && enterButton) enterButton.disabled = entryBlocks;
    if (!entered && multiple && !gateDisplayEventLogged) {
      gateDisplayEventLogged = true;
      logIntegrity('multiple_displays_at_gate', { display_count: count, source }, { allowBeforeEntry: true });
    }
    if (entered) {
      displayBlocker.hidden = !duringAttemptBlocks;
      if (multiple && (previous === null || previous <= 1)) {
        logIntegrity('multiple_displays_during_attempt', { display_count: count, source });
      }
    }
  }

  function bindScreenDetails(details) {
    if (!details || screenDetails === details) return;
    screenDetails = details;
    details.addEventListener?.('screenschange', () => applyDisplayCount(detectedDisplayCount(), 'screenschange'));
    details.addEventListener?.('currentscreenchange', () => applyDisplayCount(detectedDisplayCount(), 'current-screen-change'));
  }

  async function checkDisplays({ requestPermission = false } = {}) {
    displayPermissionDenied = false;
    if (!window.isSecureContext) {
      applyDisplayCount(null, 'insecure-context');
      return null;
    }
    if (requestPermission && 'getScreenDetails' in window) {
      try {
        bindScreenDetails(await window.getScreenDetails());
      } catch (error) {
        displayPermissionDenied = true;
        logUnavailableDisplayCheck('permission-denied', { permission_denied: true });
        const fallbackCount = detectedDisplayCount();
        if (fallbackCount !== null) {
          applyDisplayCount(fallbackCount, 'screen-is-extended-fallback');
          return fallbackCount;
        }
        const permissionBlocks = enforcesSignal('screen_check_unavailable');
        setScreenStatus(
          permissionBlocks ? 'blocked' : integrityClassification('screen_check_unavailable') === 'record' ? 'recorded' : 'limited',
          permissionBlocks ? 'Display permission required' : 'Display permission declined',
          permissionBlocks ? 'Allow the display check to enter the secure test.' : 'The unavailable check will be logged and entry can continue.'
        );
        if (permissionBlocks) {
          hub.toast('Display check required', 'Allow access to display information so the test can verify that one screen is active.', 'error', 5500);
        } else if (enterButton) {
          enterButton.disabled = false;
        }
        return null;
      }
    }
    const count = detectedDisplayCount();
    applyDisplayCount(count, screenDetails ? 'window-management' : 'screen-is-extended');
    return count;
  }

  function startDisplayWatch() {
    if (screenPoll) return;
    window.screen.addEventListener?.('change', () => applyDisplayCount(detectedDisplayCount(), 'screen-change'));
    screenPoll = window.setInterval(() => applyDisplayCount(detectedDisplayCount(), 'display-poll'), 2000);
  }

  function enableIntegrityMonitoring() {
    const monitorClipboard = (event) => {
      if (enforcesSignal(event.type)) event.preventDefault();
      logIntegrity(event.type);
    };
    document.addEventListener('copy', monitorClipboard);
    document.addEventListener('cut', monitorClipboard);
    document.addEventListener('paste', monitorClipboard);
    document.addEventListener('contextmenu', (event) => {
      if (enforcesSignal('context_menu')) event.preventDefault();
      logIntegrity('context_menu');
    });
    document.addEventListener('visibilitychange', () => { if (document.hidden) logIntegrity('visibility_hidden'); });
    window.addEventListener('blur', () => { if (!document.hidden) logIntegrity('window_blur'); });
    document.addEventListener('fullscreenchange', () => {
      if (attempt.require_fullscreen && !document.fullscreenElement && !finishing) {
        fullscreenBlocker.hidden = false;
        logIntegrity('fullscreen_exit');
      } else if (document.fullscreenElement) {
        fullscreenBlocker.hidden = true;
      }
    });
    document.addEventListener('keydown', (event) => {
      const key = event.key.toLowerCase();
      // Clipboard commands have dedicated copy/cut/paste events and rules.
      const blocked = event.key === 'F12' || event.key === 'PrintScreen'
        || ((event.ctrlKey || event.metaKey) && ['p', 'u', 's'].includes(key));
      if (blocked) {
        if (enforcesSignal('blocked_shortcut')) event.preventDefault();
        logIntegrity('blocked_shortcut', { key: event.key, ctrl: event.ctrlKey, meta: event.metaKey });
      }
    });
    window.addEventListener('online', () => logIntegrity('network_reconnect'));
    if (resumedEnteredSession && performance.getEntriesByType('navigation')[0]?.type === 'reload') logIntegrity('refresh');

    if ('BroadcastChannel' in window) {
      const tabId = crypto.randomUUID?.() || `${Date.now()}-${Math.random()}`;
      channel = new BroadcastChannel(`erc-hub-test-${attemptId}`);
      channel.addEventListener('message', (event) => {
        if (event.data?.type === 'hello' && event.data.tabId !== tabId) channel.postMessage({ type: 'active', tabId });
        if (event.data?.type === 'active' && event.data.tabId !== tabId) logIntegrity('duplicate_tab');
      });
      channel.postMessage({ type: 'hello', tabId });
    }
  }

  async function enterTest() {
    const displayCount = await checkDisplays({ requestPermission: true });
    if (displayPermissionDenied && enforcesSignal('screen_check_unavailable')) return;
    if (displayCount === null && enforcesSignal('screen_check_unavailable') && !screenAttestationInput?.checked) {
      hub.toast('Confirm the display setup', 'Confirm that Windows is using one active display before entering.', 'error', 5000);
      return;
    }
    if (displayCount !== null && displayCount > 1 && enforcesSignal('multiple_displays_at_gate')) {
      hub.toast('One display is required', 'Switch Windows to a single active display, then try again.', 'error', 5500);
      return;
    }
    if (attempt.require_fullscreen && document.documentElement.requestFullscreen && !document.fullscreenElement) {
      try {
        await document.documentElement.requestFullscreen({ navigationUI: 'hide' });
      } catch {
        hub.toast('Fullscreen is required', 'Allow fullscreen to enter this secure test.', 'error', 5000);
        return;
      }
    }
    entered = true;
    try { window.sessionStorage.setItem(enteredStorageKey, '1'); } catch {}
    document.body.classList.add('secure-test-mode');
    gate.hidden = true;
    workspace.hidden = false;
    renderNavigator();
    renderQuestion();
    enableIntegrityMonitoring();
    renderTimer();
    if (!timerHandle) timerHandle = window.setInterval(renderTimer, 500);
  }

  async function move(delta) {
    try { await saveCurrent(true); } catch { return; }
    current = Math.max(0, Math.min(attempt.questions.length - 1, current + delta));
    renderQuestion();
  }

  async function submitTest() {
    try { await saveCurrent(true); } catch { return; }
    const unanswered = attempt.questions.filter((question) => !question.answer?.length).length;
    const confirmed = await hub.confirm({
      title: 'Submit this test?',
      message: unanswered ? `${unanswered} question${unanswered === 1 ? ' is' : 's are'} unanswered. Submission cannot be undone.` : 'Every answer is saved. Submission cannot be undone.',
      confirmLabel: 'Submit test',
    });
    if (!confirmed) return;
    finishing = true;
    submitButton.disabled = true;
    submitButton.textContent = 'Marking…';
    try {
      const response = await hub.api(`/api/tests/attempts/${attemptId}/submit`, { method: 'POST', body: {} });
      if (document.fullscreenElement) await document.exitFullscreen().catch(() => {});
      window.location.assign(hub.url(response.data.result_url));
    } catch (error) {
      finishing = false;
      submitButton.disabled = false;
      submitButton.textContent = 'Submit test';
      hub.toast('Could not submit test', error.message, 'error', 5000);
    }
  }

  previousButton.addEventListener('click', () => move(-1));
  nextButton.addEventListener('click', () => move(1));
  submitButton.addEventListener('click', submitTest);
  enterButton.addEventListener('click', enterTest);
  screenAttestationInput?.addEventListener('change', () => {
    if (lastDisplayCount === null && enforcesSignal('screen_check_unavailable')) enterButton.disabled = !screenAttestationInput.checked;
  });
  root.querySelector('[data-return-fullscreen]').addEventListener('click', async () => {
    try {
      await document.documentElement.requestFullscreen({ navigationUI: 'hide' });
      fullscreenBlocker.hidden = true;
    } catch {
      hub.toast('Fullscreen is required', 'Allow fullscreen to continue the test.', 'error', 5000);
    }
  });
  root.querySelector('[data-recheck-displays]').addEventListener('click', async () => {
    const count = await checkDisplays({ requestPermission: true });
    if (count !== null && count <= 1) {
      displayBlocker.hidden = true;
      hub.toast('Single display confirmed', 'The secure test can continue.');
    } else if (!displayPermissionDenied) {
      hub.toast('Additional display still detected', 'Switch to one active display and check again.', 'error', 5000);
    }
  });
  window.addEventListener('beforeunload', (event) => {
    if (entered && !finishing) { event.preventDefault(); event.returnValue = ''; }
  });

  hub.api(`/api/tests/attempts/${attemptId}`).then((response) => {
    attempt = response.data;
    if (attempt.finished) {
      window.location.assign(hub.url(attempt.result_url));
      return;
    }
    serverOffset = Date.parse(attempt.server_time) - Date.now();
    const seconds = gate.querySelector('.security-checklist span:nth-child(2) b');
    if (seconds) seconds.textContent = `${Math.ceil(attempt.remaining_seconds / 60)} minutes remaining`;
    renderTimer();
    timerHandle = window.setInterval(renderTimer, 500);
    checkDisplays();
    startDisplayWatch();
  }).catch((error) => {
    root.replaceChildren();
    const failed = document.createElement('div'); failed.className = 'security-gate panel';
    const title = document.createElement('h2'); title.textContent = 'This attempt cannot be opened';
    const message = document.createElement('p'); message.textContent = error.message;
    const link = document.createElement('a'); link.className = 'button primary button-link'; link.href = hub.url('/tests'); link.textContent = 'Back to Test Centre';
    failed.append(title, message, link); root.append(failed);
  });
})();

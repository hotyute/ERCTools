(() => {
  'use strict';

  const body = document.body;
  const baseUrl = (body.dataset.baseUrl || '').replace(/\/$/, '');
  const csrfToken = body.dataset.csrfToken || '';
  const toastStack = document.querySelector('[data-toast-stack]');
  const toastHome = toastStack?.parentElement;
  const openModalDialogs = [];
  let toastPopoverAvailable = Boolean(toastStack?.showPopover && toastStack?.hidePopover);
  if (toastPopoverAvailable) toastStack.setAttribute('popover', 'manual');
  let redirectingToLogin = false;

  const url = (path) => `${baseUrl}/${String(path).replace(/^\//, '')}`;

  const iconSprite = body.dataset.hubIconSprite || url('/assets/hub-icons.svg');

  function icon(name, className = '') {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const symbol = /^[a-z][a-z0-9-]*$/.test(String(name ?? '')) ? name : 'circle';
    svg.setAttribute('class', ('hub-icon ' + className).trim());
    svg.setAttribute('data-hub-icon', symbol);
    svg.setAttribute('viewBox', '0 0 256 256');
    svg.setAttribute('width', '1em');
    svg.setAttribute('height', '1em');
    svg.setAttribute('fill', 'currentColor');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const use = document.createElementNS(svg.namespaceURI, 'use');
    use.setAttribute('href', iconSprite + '#' + symbol);
    svg.append(use);
    return svg;
  }

  function thumbsUpIcon(className) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', className);
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.innerHTML = '<path d="M8 10.25 11.8 3.6a2 2 0 0 1 3.7 1.3L14.6 9H19a2.5 2.5 0 0 1 2.4 3.2l-1.8 6.7a2.8 2.8 0 0 1-2.7 2.1H8Z"/>'
      + '<path d="M3.5 10.25H8V21H3.5A1.5 1.5 0 0 1 2 19.5v-7.75a1.5 1.5 0 0 1 1.5-1.5Z"/>';
    return svg;
  }

  function endSession(reason = 'sign_in_required') {
    if (redirectingToLogin) return;
    redirectingToLogin = true;
    if (reason === 'session_inactive') {
      window.ERCHubRecovery?.prepareForTimeout();
    } else {
      body.dataset.sessionEnding = '1';
      window.ERCHubRecovery?.discardForSignOut();
    }
    const login = reason === 'session_inactive' ? '/login?session=inactive'
      : reason === 'session_revoked' ? '/login?session=revoked' : '/login';
    body.hidden = true;
    window.location.assign(url(login));
  }

  function syncSessionIdentity(data) {
    if (redirectingToLogin) return false;
    if (Number.isSafeInteger(data?.user_id) && Number(body.dataset.userId) > 0 && data.user_id !== Number(body.dataset.userId)) {
      redirectingToLogin = true;
      body.hidden = true;
      window.ERCHubRecovery?.discardForSignOut();
      window.location.reload();
      return false;
    }
    return true;
  }

  function watchSessionStream(stream, reconnect) {
    let ended = false;
    stream.addEventListener('session', (event) => {
      try {
        if (JSON.parse(event.data).reason !== 'session_revoked') return;
      } catch { return; }
      if (ended) return;
      ended = true;
      stream.close();
      // A password change can renew this browser's cookie while an existing
      // stream still has old credentials. Verify the current cookie first.
      const verify = async () => {
        if (redirectingToLogin) return;
        try {
          const response = await api('/api/session/status');
          if (syncSessionIdentity(response.data)) reconnect?.();
        } catch {
          // A 401 already redirects. Network errors must not sign out a valid
          // browser or permanently stop its live connection.
          if (!redirectingToLogin) window.setTimeout(verify, 5000);
        }
      };
      verify();
    });
    return stream;
  }

  function syncToastLayer() {
    if (!toastStack || !toastHome) return;
    const hasToasts = toastStack.childElementCount > 0;
    const topDialog = [...openModalDialogs].reverse().find((dialog) => dialog.open);
    const destination = hasToasts && topDialog ? topDialog : toastHome;
    const moving = toastStack.parentElement !== destination;
    const showing = toastPopoverAvailable && toastStack.matches(':popover-open');
    if (showing && (moving || !hasToasts)) toastStack.hidePopover();
    if (moving) destination.append(toastStack);
    if (hasToasts && toastPopoverAvailable && !toastStack.matches(':popover-open')) {
      try {
        toastStack.showPopover();
      } catch {
        // Older or unusual browsers still show the stack inside the modal.
        toastPopoverAvailable = false;
        toastStack.removeAttribute('popover');
      }
    }
  }

  function trackModal(dialog) {
    const index = openModalDialogs.indexOf(dialog);
    if (index !== -1) openModalDialogs.splice(index, 1);
    openModalDialogs.push(dialog);
    syncToastLayer();
  }

  function forgetModal(dialog) {
    const index = openModalDialogs.indexOf(dialog);
    if (index === -1) return;
    openModalDialogs.splice(index, 1);
    syncToastLayer();
  }

  // Also covers modal dialogs opened or closed outside ERCHub.showDialog.
  new MutationObserver((changes) => {
    for (const change of changes) {
      const dialog = change.target;
      if (!(dialog instanceof HTMLDialogElement)) continue;
      if (dialog.open) trackModal(dialog);
      else forgetModal(dialog);
    }
  }).observe(body, { attributes: true, attributeFilter: ['open'], subtree: true });

  async function api(path, options = {}) {
    const method = String(options.method || 'GET').toUpperCase();
    const replySeen = method === 'POST' && /^\/api\/notices\/[1-9]\d*\/replies\/seen$/.test(path);
    const personalRotaResize = method === 'POST' && path === '/api/rota/day-note-rows/height';
    if (body.dataset.observerReadonly === '1' && method !== 'GET' && method !== 'HEAD'
        && path !== '/api/session/activity' && !replySeen && !personalRotaResize) {
      throw new Error('Your Observer access to this module is read-only.');
    }
    const request = {
      method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        ...(options.headers || {}),
      },
      signal: options.signal,
    };
    if (method !== 'GET' && method !== 'HEAD') {
      request.headers['X-CSRF-Token'] = csrfToken;
    }
    if (options.body !== undefined) {
      if (options.body instanceof FormData) {
        request.body = options.body;
      } else {
        request.headers['Content-Type'] = 'application/json';
        request.body = JSON.stringify(options.body);
      }
    }
    const response = await fetch(url(path), request);
    let payload;
    try {
      payload = await response.json();
    } catch {
      payload = { ok: false, error: 'The server returned an unreadable response.' };
    }
    if (response.status === 401) {
      endSession(payload.reason);
      throw new Error('Your sign-in has expired.');
    }
    if (response.status === 419) {
      toast('Session expired', 'Refresh the page before making more changes.', 'error', 5000);
      throw new Error(payload.error || 'Your page session expired.');
    }
    if (!response.ok || payload.ok === false) {
      const error = new Error(payload.error || 'The request could not be completed.');
      error.status = response.status;
      error.payload = payload;
      throw error;
    }
    return payload;
  }

  function toast(title, message = '', type = 'success', duration = 3000) {
    if (!toastStack) return;
    const item = document.createElement('div');
    item.className = `toast ${type}`;
    const icon = document.createElement('i');
    icon.textContent = type === 'error' ? '!' : '✓';
    const copy = document.createElement('span');
    const strong = document.createElement('strong');
    strong.textContent = title;
    const small = document.createElement('small');
    small.textContent = message;
    copy.append(strong, small);
    const close = document.createElement('button');
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss');
    close.textContent = '×';
    item.append(icon, copy, close);
    toastStack.append(item);
    syncToastLayer();
    const remove = () => {
      if (!item.isConnected) return;
      item.classList.add('removing');
      window.setTimeout(() => { item.remove(); syncToastLayer(); }, 210);
    };
    close.addEventListener('click', remove);
    if (duration > 0) window.setTimeout(remove, duration);
  }

  function installIdleSessionMonitor() {
    const configuredMinutes = Number(body.dataset.sessionIdleMinutes);
    if (!Number.isInteger(configuredMinutes) || configuredMinutes < 1) return;

    let timeoutMs = configuredMinutes * 60000;
    let lastInputAt = Date.now(); // The page navigation was recorded server-side.
    let lastHeartbeatAt = lastInputAt;
    let lastStatusAt = lastInputAt;
    let lastPointerSampleAt = 0;
    let checkingStatus = false;
    let sendingHeartbeat = false;

    function syncServerClock(data) {
      if (!syncSessionIdentity(data)) return;
      const timeoutSeconds = Number(data?.timeout_seconds);
      const remainingSeconds = Number(data?.remaining_seconds);
      if (!Number.isFinite(timeoutSeconds) || timeoutSeconds < 60
        || !Number.isFinite(remainingSeconds) || remainingSeconds < 0) return;
      timeoutMs = timeoutSeconds * 1000;
      // A second tab may have been active while this one was idle. Use the
      // server's remaining time without treating a status check as activity.
      lastInputAt = Math.max(lastInputAt, Date.now() - (timeoutSeconds - remainingSeconds) * 1000);
    }

    async function checkStatus() {
      if (checkingStatus || redirectingToLogin) return;
      checkingStatus = true;
      lastStatusAt = Date.now();
      try {
        const response = await api('/api/session/status');
        syncServerClock(response.data);
      } catch {
        // The shared API handler redirects on an expired session. A transient
        // network error is retried by the next check without extending time.
      } finally {
        checkingStatus = false;
      }
    }

    async function recordActivity() {
      if (sendingHeartbeat || redirectingToLogin) return;
      sendingHeartbeat = true;
      lastHeartbeatAt = Date.now();
      try {
        const response = await api('/api/session/activity', { method: 'POST', body: {} });
        syncServerClock(response.data);
      } catch {
        // A missed heartbeat never grants extra server-side session time.
      } finally {
        sendingHeartbeat = false;
      }
    }

    function onUserActivity(event) {
      if (!event.isTrusted || document.hidden || redirectingToLogin) return;
      const now = Date.now();
      if (event.type === 'pointermove' && now - lastPointerSampleAt < 1000) return;
      if (event.type === 'pointermove') lastPointerSampleAt = now;
      lastInputAt = now;
      if (now - lastHeartbeatAt >= 15000) recordActivity();
    }

    ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart', 'touchmove']
      .forEach((name) => document.addEventListener(name, onUserActivity, { passive: true, capture: true }));
    window.setInterval(() => {
      const now = Date.now();
      if (now - lastStatusAt >= 5000 || now - lastInputAt >= timeoutMs) checkStatus();
    }, 5000);
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) checkStatus();
    });
    window.addEventListener('pageshow', (event) => {
      if (!event.persisted) return;
      // Back/forward cache must not resurrect the document that was signed out.
      if (redirectingToLogin || body.dataset.sessionEnding === '1') window.location.reload();
      else checkStatus();
    });
    window.addEventListener('focus', checkStatus);
  }

  installIdleSessionMonitor();

  // A form's reset() does not reset its submit button's disabled property.
  // Several modules lock that button while saving, then reuse the same dialog.
  // Restore the state it had when the dialog opened whenever that session ends.
  const dialogSubmitStates = new WeakMap();

  function restoreDialogSubmitState(dialog) {
    const state = dialogSubmitStates.get(dialog);
    if (!state) return;
    dialog.removeEventListener('close', state.restore);
    state.buttons.forEach(([button, disabled]) => {
      if (button.isConnected) button.disabled = disabled;
    });
    dialogSubmitStates.delete(dialog);
  }

  function showDialog(dialog) {
    if (!dialog || dialog.open) return;
    refreshColourPalettes(dialog);
    restoreDialogSubmitState(dialog);
    dialog.showModal();
    trackModal(dialog);
    const buttons = [...dialog.querySelectorAll('form button[type="submit"], form button:not([type]), form input[type="submit"]')]
      .map((button) => [button, button.disabled]);
    const restore = () => { if (!dialog.open) restoreDialogSubmitState(dialog); };
    dialogSubmitStates.set(dialog, { buttons, restore });
    dialog.addEventListener('close', restore);
    window.ERCHubRecovery?.dialogOpened(dialog);
  }

  function closeDialog(dialog) {
    if (dialog?.open) dialog.close();
    if (dialog) forgetModal(dialog);
    if (dialog) restoreDialogSubmitState(dialog);
    window.ERCHubRecovery?.scheduleCapture();
  }

  function confirmOverlay({ title, message, confirmLabel = 'Continue', danger = false, verificationText = '' }) {
    let dialog = document.querySelector('[data-confirm-dialog]');
    if (!dialog) {
      dialog = document.createElement('dialog');
      dialog.className = 'overlay-dialog small-dialog confirm-dialog';
      dialog.dataset.confirmDialog = '';
      dialog.innerHTML = `
        <form method="dialog">
          <header class="dialog-head"><div><span class="dialog-kicker">PLEASE CONFIRM</span><h2 data-confirm-title></h2><p data-confirm-message></p></div><button class="dialog-close" type="button" value="cancel" aria-label="Close">×</button></header>
          <div class="confirm-verification" data-confirm-verification hidden><label>Type <strong data-confirm-verification-text></strong> to continue<input type="text" data-confirm-verification-input autocomplete="off" spellcheck="false"></label></div>
          <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" value="cancel">Cancel</button><button class="button primary" type="submit" value="confirm" data-confirm-button></button></footer>
        </form>`;
      document.body.append(dialog);
    }
    dialog.querySelector('[data-confirm-title]').textContent = title;
    dialog.querySelector('[data-confirm-message]').textContent = message;
    const confirmButton = dialog.querySelector('[data-confirm-button]');
    confirmButton.textContent = confirmLabel;
    confirmButton.classList.toggle('danger-button', danger);
    const verification = dialog.querySelector('[data-confirm-verification]');
    const verificationInput = dialog.querySelector('[data-confirm-verification-input]');
    verification.hidden = !verificationText;
    verification.querySelector('[data-confirm-verification-text]').textContent = verificationText;
    verificationInput.value = '';
    confirmButton.disabled = Boolean(verificationText);
    return new Promise((resolve) => {
      const form = dialog.querySelector('form');
      const cancelButtons = dialog.querySelectorAll('[value="cancel"]');
      const settle = (value) => {
        closeDialog(dialog);
        resolve(value);
      };
      const onSubmit = (event) => {
        event.preventDefault();
        if (verificationText && verificationInput.value.trim() !== verificationText) {
          verificationInput.focus();
          return;
        }
        cleanup();
        settle(true);
      };
      const onVerificationInput = () => {
        confirmButton.disabled = verificationInput.value.trim() !== verificationText;
      };
      const onCancel = () => {
        cleanup();
        settle(false);
      };
      const cleanup = () => {
        form.removeEventListener('submit', onSubmit);
        verificationInput.removeEventListener('input', onVerificationInput);
        dialog.removeEventListener('cancel', onCancel);
        cancelButtons.forEach((button) => button.removeEventListener('click', onCancel));
      };
      form.addEventListener('submit', onSubmit);
      verificationInput.addEventListener('input', onVerificationInput);
      dialog.addEventListener('cancel', onCancel, { once: true });
      cancelButtons.forEach((button) => button.addEventListener('click', onCancel));
      showDialog(dialog);
      if (verificationText) window.setTimeout(() => verificationInput.focus(), 20);
    });
  }

  function formatRelative(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const seconds = Math.round((date.getTime() - Date.now()) / 1000);
    const formatter = new Intl.RelativeTimeFormat('en-GB', { numeric: 'auto' });
    const ranges = [
      ['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400],
      ['hour', 3600], ['minute', 60], ['second', 1],
    ];
    for (const [unit, size] of ranges) {
      if (Math.abs(seconds) >= size || unit === 'second') return formatter.format(Math.round(seconds / size), unit);
    }
    return '';
  }

  const profileTrigger = document.querySelector('[data-profile-trigger]');
  const profileMenu = document.querySelector('[data-profile-menu]');
  const notificationPopovers = ['activity', 'messages'].map((inbox) => {
    const prefix = inbox === 'messages' ? 'message-notification' : 'notification';
    const menu = document.querySelector(`[data-${prefix}-menu]`);
    return {
      inbox, menu,
      trigger: document.querySelector(`[data-${prefix}-trigger]`),
      list: menu?.querySelector(`[data-${prefix}-list]`),
      count: menu?.querySelector(`[data-${prefix}-count]`),
      markAll: menu?.querySelector('[data-mark-all-read]'),
    };
  }).filter(({ trigger, menu }) => trigger && menu);
  const notificationBadge = document.querySelector('[data-notification-badge]');
  const notificationPageList = document.querySelector('[data-notification-page-list]');
  const notificationPageInbox = notificationPageList?.dataset.notificationPageList === 'messages' ? 'messages' : 'activity';
  const notificationPageMarkAll = document.querySelector('[data-page-mark-all-read]');
  const notificationPageDeleteAll = document.querySelector('[data-page-delete-all-notifications]');
  const notificationSelectionToolbar = document.querySelector('[data-notification-selection-toolbar]');
  const notificationSelectAll = document.querySelector('[data-notification-select-all]');
  const notificationSelectionCount = document.querySelector('[data-notification-selection-count]');
  const notificationSelectionActions = document.querySelector('[data-notification-selection-actions]');
  const notificationSelectedRead = document.querySelector('[data-notification-selected-read]');
  const notificationSelectedDelete = document.querySelector('[data-notification-selected-delete]');
  const notificationSelectionClear = document.querySelector('[data-notification-selection-clear]');
  const notificationSelectionSize = notificationSelectionToolbar ? createSizeTransition(notificationSelectionToolbar) : null;
  const notificationSelectedIds = new Set();
  const notificationPageItems = new Map();

  const notificationArrivalRoutes = {
    notice: '/tools/notice-board',
    call: '/tools/call-log',
    fault: '/tools/it-faults',
  };

  function notificationHref(href) {
    try {
      const destination = new URL(href, window.location.href);
      const match = /^#(notice|call|fault)-[1-9]\d*$/.exec(destination.hash);
      if (match && destination.origin === window.location.origin
        && destination.pathname === url(notificationArrivalRoutes[match[1]])) {
        destination.searchParams.set('entry_alert', '1');
        return destination.href;
      }
    } catch { /* Keep the original link if it cannot be parsed. */ }
    return href;
  }

  function consumeNotificationArrival(entryType) {
    const destination = new URL(window.location.href);
    const match = /^#(notice|call|fault)-([1-9]\d*)$/.exec(destination.hash);
    const legacyNotice = entryType === 'notice' && destination.searchParams.get('notice_alert') === '1';
    if (match?.[1] !== entryType || (destination.searchParams.get('entry_alert') !== '1' && !legacyNotice)) return null;
    destination.searchParams.delete('entry_alert');
    if (legacyNotice) destination.searchParams.delete('notice_alert');
    window.history.replaceState(window.history.state, '', destination);
    return match[2];
  }

  function highlightNotificationEntry(card, { liftDuration = 3000, beams = true } = {}) {
    const dialog = card instanceof HTMLDialogElement ? card : null;
    if (!card.isConnected || card.closest('[hidden]') || (dialog && !dialog.open)
      || card.classList.contains('notification-arrival')) return;
    if (document.hidden) {
      document.addEventListener('visibilitychange', () => highlightNotificationEntry(card, { liftDuration, beams }), { once: true });
      return;
    }

    const beamDuration = 6000;
    const needsTabIndex = !dialog && !card.hasAttribute('tabindex');
    card.classList.add('notification-arrival');
    if (!dialog) {
      if (needsTabIndex) card.tabIndex = -1;
      const tall = card.offsetHeight > document.documentElement.clientHeight * .82;
      card.scrollIntoView({ block: tall ? 'start' : 'center', behavior: 'instant' });
      card.focus({ preventScroll: true });
    }

    const clearHighlight = () => {
      card.classList.remove('notification-arrival');
      if (needsTabIndex) card.removeAttribute('tabindex');
    };
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !card.animate) {
      const finish = () => {
        window.clearTimeout(timer);
        dialog?.removeEventListener('close', finish);
        clearHighlight();
      };
      const timer = window.setTimeout(finish, beams ? beamDuration : liftDuration);
      dialog?.addEventListener('close', finish, { once: true });
      return;
    }

    const bounds = card.getBoundingClientRect();
    const sideRoom = Math.min(bounds.left, document.documentElement.clientWidth - bounds.right);
    const scale = 1 + Math.min(.065, Math.max(0, (sideRoom - 8) * 2 / bounds.width));
    const restShadow = getComputedStyle(card).boxShadow;
    const liftDistance = Math.min(10, Math.max(0, bounds.top - 2 - (scale - 1) * bounds.height * .15));
    const lift = card.animate([
      { transform: 'none', boxShadow: restShadow, offset: 0, easing: 'cubic-bezier(.16, 1, .3, 1)' },
      { transform: `translateY(${-liftDistance}px) scale(${scale})`, boxShadow: '0 22px 48px #102b4e45, 0 3px 10px #194c4b38', offset: .18 },
      { transform: `translateY(${-liftDistance * .7}px) scale(${1 + (scale - 1) * .78})`, boxShadow: '0 16px 38px #102b4e38, 0 3px 8px #194c4b29', offset: .71, easing: 'ease-in-out' },
      { transform: 'none', boxShadow: restShadow, offset: 1 },
    ], { duration: liftDuration });

    if (!beams) {
      lift.finished.then(clearHighlight, clearHighlight);
      return;
    }

    const svgNode = name => document.createElementNS('http://www.w3.org/2000/svg', name);
    const frame = svgNode('svg');
    frame.setAttribute('class', 'notification-arrival-beams');
    frame.setAttribute('aria-hidden', 'true');
    frame.setAttribute('data-live-runtime', '');
    const traces = [];
    const perimeter = 1000;
    ['#72fff0', '#ffd391'].forEach((colour, beamIndex) => {
      const beam = svgNode('g');
      beam.setAttribute('class', 'notification-arrival-beam');
      beam.setAttribute('stroke', colour);
      for (const [length, width, opacity] of [[115, 5, .25], [72, 3, .68], [28, 2, 1]]) {
        const trace = svgNode('rect');
        trace.setAttribute('pathLength', String(perimeter));
        trace.setAttribute('stroke-dasharray', `${length} ${perimeter - length}`);
        trace.setAttribute('stroke-width', String(width));
        trace.setAttribute('opacity', String(opacity));
        if (opacity === 1) trace.setAttribute('stroke', '#fff');
        beam.append(trace);
        traces.push(trace);
        // Keep the three tails aligned at their leading tip as they travel.
        const start = length - (beamIndex / 2) * perimeter;
        trace.animate([
          { strokeDashoffset: `${start}px` },
          { strokeDashoffset: `${start - 2 * perimeter}px` },
        ], { duration: beamDuration });
      }
      frame.append(beam);
    });
    card.append(frame);
    const fitFrame = () => {
      const radius = Math.max(0, (parseFloat(getComputedStyle(card).borderTopLeftRadius) || 0) - 2);
      for (const trace of traces) {
        trace.setAttribute('x', '2');
        trace.setAttribute('y', '2');
        trace.setAttribute('width', String(Math.max(0, card.clientWidth - 4)));
        trace.setAttribute('height', String(Math.max(0, card.clientHeight - 4)));
        trace.setAttribute('rx', String(radius));
      }
    };
    fitFrame();
    const resize = new ResizeObserver(fitFrame);
    resize.observe(card);
    const fade = frame.animate([
      { opacity: 0, offset: 0 }, { opacity: 1, offset: .05 },
      { opacity: 1, offset: .89 }, { opacity: 0, offset: 1 },
    ], { duration: beamDuration });
    const interrupt = () => {
      lift.cancel();
      fade.cancel();
    };
    const finish = () => {
      dialog?.removeEventListener('close', interrupt);
      resize.disconnect();
      frame.remove();
      clearHighlight();
    };
    dialog?.addEventListener('close', interrupt, { once: true });
    fade.finished.then(finish, finish);
  }

  document.querySelectorAll('a[data-notification-id], a[data-page-notification-id]').forEach((link) => {
    const href = link.getAttribute('href');
    const destination = notificationHref(href);
    if (destination !== href) link.href = destination;
  });
  notificationPageList?.querySelectorAll('[data-page-notification-id]').forEach((link) => {
    notificationPageItems.set(Number(link.dataset.pageNotificationId), { is_read: !link.closest('[data-page-notification-row]').classList.contains('unread') });
  });
  let notificationPageBusy = false;
  const notificationLimit = notificationPageList ? 100 : 8;
  let notificationRequestId = 0;
  let notificationBaselineReady = false;
  let latestNotificationId = 0;
  let previousMessageUnread = null;
  let notificationPageSignature = '';
  let notificationUpdater = null;
  const notificationDates = new Map();
  function hoursBalanceLabel(minutes, person, counterparty, formatDuration) {
    const balance = Math.trunc(Number(minutes) || 0);
    const count = Math.abs(balance);
    const duration = formatDuration ? formatDuration(count) : `${Math.floor(count / 60)}h${count % 60 ? ` ${count % 60}m` : ''}`;
    return balance === 0 ? 'No hours owed'
      : balance > 0 ? `${counterparty} owes ${person} ${duration}` : `${person} owes ${counterparty} ${duration}`;
  }

  function updateHoursReviewBadges(value) {
    const count = Math.max(0, Math.trunc(Number(value) || 0));
    const label = `${count} ${count === 1 ? 'entry' : 'entries'} awaiting approval`;
    document.querySelectorAll('[data-hours-review-count]').forEach((badge) => {
      const text = String(count);
      if (badge.textContent !== text) badge.textContent = text;
      badge.hidden = count === 0;
      badge.setAttribute('aria-label', label);
      badge.title = label;
    });
  }
  document.addEventListener('erc:live-rendered', (event) => {
    const page = event.target;
    if (page?.dataset?.liveModule !== 'leave') return;
    const badge = page.querySelector('[data-hours-review-count]');
    if (badge) updateHoursReviewBadges(badge.textContent);
  }, true);
  function renderModuleNotificationBadges(counts = {}) {
    document.querySelectorAll('[data-module-notification-badge]').forEach((badge) => {
      const count = Math.max(0, Number(counts[badge.dataset.moduleNotificationBadge] || 0));
      badge.textContent = String(Math.min(99, count));
      badge.hidden = count === 0;
      badge.setAttribute('aria-label', count === 1 ? '1 unread notification' : `${count} unread notifications`);
    });
  }

  function notificationInboxData(data, inbox) {
    return inbox === 'messages' ? data?.messages : data;
  }

  function notificationHistoryUrl(inbox) {
    return inbox === 'messages' ? '/notifications?inbox=messages' : '/notifications';
  }

  function notificationEndpoint(path, inbox, limit) {
    const params = new URLSearchParams();
    if (limit !== undefined) params.set('limit', String(limit));
    if (inbox === 'messages') params.set('inbox', inbox);
    const query = params.toString();
    return query ? `${path}?${query}` : path;
  }

  function renderNotifications(data) {
    if (!data) return;
    const count = Number(data.unread_count || 0);
    const items = [...(data.items ?? []), ...(data.messages?.items ?? [])];
    if (notificationBaselineReady && !document.hidden && !document.querySelector('[data-test-attempt]')) {
      const fresh = items.find((item) => !item.is_read && (
        Number(item.id) > latestNotificationId
        || (notificationDates.has(Number(item.id)) && notificationDates.get(Number(item.id)) !== item.created_at)
      ));
      if (fresh) toast('New notification', fresh.title, 'success', 5000);
      else if (previousMessageUnread !== null && Number(data.message_unread_count || 0) > previousMessageUnread) {
        toast('New private message', 'Open Messages to read it.', 'success', 5000);
      }
    }
    items.forEach((item) => {
      latestNotificationId = Math.max(latestNotificationId, Number(item.id) || 0);
      notificationDates.set(Number(item.id), item.created_at);
    });
    notificationBaselineReady = true;
    renderModuleNotificationBadges(data.module_counts || {});
    if (data.hours_review_count !== undefined) updateHoursReviewBadges(data.hours_review_count);
    if (notificationBadge) {
      notificationBadge.textContent = String(Math.min(99, count));
      notificationBadge.hidden = count === 0;
    }
    if (data.message_unread_count !== undefined) {
      const messageCount = Math.max(0, Number(data.message_unread_count) || 0);
      previousMessageUnread = messageCount;
      document.querySelectorAll('[data-message-badge], [data-sidebar-message-badge]').forEach((badge) => {
        badge.textContent = String(Math.min(99, messageCount));
        badge.hidden = messageCount === 0;
        badge.setAttribute('aria-label', `${messageCount} unread ${messageCount === 1 ? 'message' : 'messages'}`);
      });
    }
    notificationPopovers.forEach((popover) => renderNotificationPopover(popover, notificationInboxData(data, popover.inbox)));
  }

  function renderNotificationPopover(popover, data) {
    const { inbox, list, count, markAll } = popover;
    const unread = Number(data?.unread_count || 0);
    if (count) count.textContent = String(unread);
    if (markAll) markAll.disabled = unread === 0;
    if (!list) return;

    const items = data?.items ?? [];
    notificationUpdater ||= createDOMUpdater();
    const content = document.createDocumentFragment();
    if (!items.length) {
      const empty = document.createElement('div');
      empty.className = 'notification-empty';
      const mark = document.createElement('span'); mark.append(icon('check-circle'));
      const strong = document.createElement('strong'); strong.textContent = 'You’re all caught up';
      const small = document.createElement('small');
      small.textContent = inbox === 'messages' ? 'New message notifications will appear here.' : 'New workplace activity will appear here.';
      empty.append(mark, strong, small);
      notificationUpdater.children(list, [empty]);
      return;
    }
    items.slice(0, 8).forEach((item) => {
      const row = document.createElement('article');
      row.className = 'notification-mini-item';
      row.dataset.liveKey = `notification:${item.id}`;
      const link = document.createElement('a');
      link.href = notificationHref(url(item.link_url || notificationHistoryUrl(inbox)));
      link.dataset.notificationId = String(item.id);
      link.classList.toggle('unread', !item.is_read);
      const mark = document.createElement('i'); mark.append(icon(item.icon || 'bell'));
      const copy = document.createElement('span');
      const title = document.createElement('strong'); title.textContent = item.title;
      const message = document.createElement('small'); message.textContent = item.message;
      const time = document.createElement('time');
      time.dateTime = item.created_at;
      time.textContent = formatRelative(item.created_at);
      copy.append(title, message, time);
      link.append(mark, copy);
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.dataset.deleteNotification = String(item.id);
      remove.setAttribute('aria-label', `Delete notification: ${item.title}`);
      remove.title = 'Delete notification';
      remove.append(icon('x'));
      row.append(link, remove);
      content.append(row);
    });
    notificationUpdater.children(list, content.childNodes);
  }
  function syncNotificationSelection({ animate = false } = {}) {
    if (!notificationPageList) return;
    for (const id of notificationSelectedIds) if (!notificationPageItems.has(id)) notificationSelectedIds.delete(id);
    const count = notificationSelectedIds.size;
    const update = () => {
      notificationPageList.querySelectorAll('[data-notification-select]').forEach((checkbox) => {
        const selected = notificationSelectedIds.has(Number(checkbox.dataset.notificationSelect));
        checkbox.checked = selected;
        checkbox.disabled = notificationPageBusy;
        checkbox.closest('[data-page-notification-row]').classList.toggle('is-selected', selected);
      });
      if (notificationSelectionToolbar) notificationSelectionToolbar.hidden = notificationPageItems.size === 0;
      if (notificationSelectAll) {
        notificationSelectAll.checked = count > 0 && count === notificationPageItems.size;
        notificationSelectAll.indeterminate = count > 0 && count < notificationPageItems.size;
        notificationSelectAll.disabled = notificationPageBusy || notificationPageItems.size === 0;
      }
      const countText = `${count} selected`;
      if (notificationSelectionCount && notificationSelectionCount.textContent !== countText) notificationSelectionCount.textContent = countText;
      if (notificationSelectionActions) {
        if (count === 0 && (notificationSelectionActions.contains(document.activeElement) || document.activeElement === notificationSelectionClear)) notificationSelectAll?.focus({ preventScroll: true });
        notificationSelectionActions.hidden = count === 0;
      }
      if (notificationSelectedRead) notificationSelectedRead.disabled = notificationPageBusy
        || ![...notificationSelectedIds].some((id) => !notificationPageItems.get(id)?.is_read);
      if (notificationSelectedDelete) notificationSelectedDelete.disabled = notificationPageBusy || count === 0;
      if (notificationSelectionClear) {
        notificationSelectionClear.disabled = notificationPageBusy;
        notificationSelectionClear.hidden = count === 0;
      }
      if (notificationPageDeleteAll) notificationPageDeleteAll.disabled = notificationPageBusy;
      if (notificationPageMarkAll) notificationPageMarkAll.disabled = notificationPageBusy;
    };
    if (notificationSelectionSize) notificationSelectionSize.change(update, { animate });
    else update();
  }

  function renderNotificationPage(data) {
    if (!notificationPageList) return;
    const inbox = notificationInboxData(data, notificationPageInbox);
    const items = inbox?.items ?? [];
    notificationPageItems.clear();
    items.forEach((item) => notificationPageItems.set(Number(item.id), item));
    syncNotificationSelection();
    if (notificationPageMarkAll) notificationPageMarkAll.hidden = Number(inbox?.unread_count || 0) === 0;
    if (notificationPageDeleteAll) notificationPageDeleteAll.hidden = items.length === 0;
    const signature = JSON.stringify(items.map((item) => [item.id, item.is_read, item.title, item.message, item.created_at, item.link_url, item.icon]));
    if (signature === notificationPageSignature) return;
    notificationPageSignature = signature;
    notificationUpdater ||= createDOMUpdater();
    const content = document.createDocumentFragment();
    if (!items.length) {
      notificationUpdater.children(notificationPageList, [emptyNotificationPage()]);
      return;
    }
    items.forEach((item) => {
      const row = document.createElement('article');
      row.className = 'notification-page-item';
      row.dataset.liveKey = `notification:${item.id}`;
      row.classList.toggle('unread', !item.is_read);
      row.dataset.pageNotificationRow = '';
      const selection = document.createElement('label');
      selection.className = 'notification-selection-control notification-row-select';
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.value = String(item.id);
      checkbox.dataset.notificationSelect = String(item.id);
      checkbox.setAttribute('aria-label', `Select notification: ${item.title}`);
      selection.append(checkbox);
      const link = document.createElement('a');
      link.href = notificationHref(url(item.link_url || notificationHistoryUrl(notificationPageInbox)));
      link.dataset.pageNotificationId = String(item.id);
      const mark = document.createElement('i'); mark.append(icon(item.icon || 'bell'));
      const copy = document.createElement('span');
      const title = document.createElement('strong'); title.textContent = item.title;
      const message = document.createElement('p'); message.textContent = item.message;
      const small = document.createElement('small');
      const time = document.createElement('time');
      time.dateTime = item.created_at;
      time.textContent = formatRelative(item.created_at);
      small.append(time);
      copy.append(title, message, small);
      link.append(mark, copy);
      if (!item.is_read) {
        const unread = document.createElement('b');
        unread.setAttribute('aria-label', 'Unread');
        link.append(unread);
      }
      const arrow = document.createElement('em'); arrow.append(icon('arrow-right'));
      link.append(arrow);
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.dataset.deleteNotification = String(item.id);
      remove.setAttribute('aria-label', `Delete notification: ${item.title}`);
      remove.title = 'Delete notification';
      remove.append(icon('x'));
      row.append(selection, link, remove);
      content.append(row);
    });
    notificationUpdater.children(notificationPageList, content.childNodes);
    syncNotificationSelection();
  }

  function emptyNotificationPage() {
    const empty = document.createElement('div');
    empty.className = 'empty-state test-empty';
    const updates = notificationPageInbox === 'messages' ? 'New message notifications' : 'New activity';
    empty.innerHTML = `<span>${icon('check-circle').outerHTML}</span><strong>You’re all caught up</strong><p>${updates} will appear here.</p>`;
    return empty;
  }

  async function refreshNotifications(silent = true) {
    const requestId = ++notificationRequestId;
    try {
      const response = await api(notificationEndpoint('/api/notifications', notificationPageInbox, notificationLimit));
      if (requestId !== notificationRequestId) return;
      renderNotifications(response.data);
      renderNotificationPage(response.data);
    } catch (error) {
      if (!silent) toast('Notifications unavailable', error.message, 'error');
    }
  }

  async function deleteNotification(id, inbox, pageRow = null, button = null) {
    if (notificationPageBusy) return;
    const confirmed = await confirmOverlay({
      title: 'Delete this notification?',
      message: 'This removes it only from your notification inbox. The related notice, message or record is not deleted.',
      confirmLabel: 'Delete notification',
      danger: true,
    });
    if (!confirmed) return;
    if (button) button.disabled = true;
    try {
      const response = await api(notificationEndpoint(`/api/notifications/${id}`, inbox), { method: 'DELETE' });
      notificationSelectedIds.delete(id);
      notificationPageItems.delete(id);
      if (pageRow) {
        pageRow.remove();
        if (!notificationPageList.querySelector('[data-page-notification-row]')) {
          notificationPageList.append(emptyNotificationPage());
        }
      }
      if (Number(notificationInboxData(response.data, notificationPageInbox)?.unread_count || 0) === 0) {
        if (notificationPageMarkAll) notificationPageMarkAll.hidden = true;
      }
      notificationRequestId++;
      renderNotifications(response.data);
      syncNotificationSelection();
      if (notificationPageList) refreshNotifications();
      toast('Notification deleted', 'It has been removed from your inbox.');
    } catch (error) {
      if (button) button.disabled = false;
      toast('Notification not deleted', error.message, 'error', 5000);
    }
  }

  const topbarPopovers = [...notificationPopovers];
  if (profileTrigger && profileMenu) topbarPopovers.push({ trigger: profileTrigger, menu: profileMenu });

  function setPopoverOpen({ trigger, menu }, open) {
    menu.hidden = !open;
    trigger.setAttribute('aria-expanded', String(open));
  }

  topbarPopovers.forEach((popover) => {
    popover.trigger.addEventListener('click', (event) => {
      const opening = popover.menu.hidden;
      topbarPopovers.forEach((item) => setPopoverOpen(item, opening && item === popover));
      if (opening && popover.inbox) {
        if (event.detail === 0) popover.menu.querySelector('a')?.focus({ preventScroll: true });
        refreshNotifications();
      }
    });
  });
  if (topbarPopovers.length) {
    document.addEventListener('click', (event) => {
      topbarPopovers.forEach((popover) => {
        if (!popover.menu.hidden && !popover.menu.contains(event.target) && !popover.trigger.contains(event.target)) {
          setPopoverOpen(popover, false);
        }
      });
    });
    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape') return;
      const popover = topbarPopovers.find(({ menu }) => !menu.hidden);
      if (!popover) return;
      const returnFocus = popover.menu.contains(document.activeElement);
      setPopoverOpen(popover, false);
      if (returnFocus) popover.trigger.focus({ preventScroll: true });
    });
  }

  async function openNotification(event, link, id, inbox) {
    event.preventDefault();
    const destination = link.href;
    try {
      await api(notificationEndpoint('/api/notifications/read', inbox), { method: 'POST', body: { ids: [id] } });
    } finally {
      window.location.assign(destination);
    }
  }

  notificationPopovers.forEach(({ inbox, list, markAll }) => {
    list?.addEventListener('click', async (event) => {
      const remove = event.target.closest('[data-delete-notification]');
      if (remove) {
        event.preventDefault();
        event.stopPropagation();
        await deleteNotification(Number(remove.dataset.deleteNotification), inbox, null, remove);
        return;
      }
      const link = event.target.closest('[data-notification-id]');
      if (link) await openNotification(event, link, Number(link.dataset.notificationId), inbox);
    });
    markAll?.addEventListener('click', async () => {
      try {
        const response = await api(notificationEndpoint('/api/notifications/read', inbox), { method: 'POST', body: { all: true } });
        notificationRequestId++;
        renderNotifications(response.data);
        if (notificationPageList) refreshNotifications();
      } catch (error) {
        toast('Could not update notifications', error.message, 'error');
      }
    });
  });

  if (notificationPopovers.length && body.dataset.notificationsLive === '1') {
    const channel = `notifications-${Number(body.dataset.userId)}`;
    const anotherLiveStream = Boolean(document.querySelector('[data-live-module]:not([data-live-local="1"]), [data-rota-card]'));
    let revision = 0;
    let stream = null;
    const checkRevision = async () => {
      try {
        const response = await api(`/api/live/revision?channel=${encodeURIComponent(channel)}`);
        const nextRevision = Number(response.revision) || 0;
        if (nextRevision > revision) {
          revision = nextRevision;
          refreshNotifications();
        }
      } catch {
        // The full refresh below remains a fallback if revision checks fail.
      }
    };
    const openStream = () => {
      if (document.hidden || stream || anotherLiveStream || !('EventSource' in window)) return;
      stream = new EventSource(url(`/api/live/stream?channel=${encodeURIComponent(channel)}&since=${revision}`));
      const current = stream;
      watchSessionStream(current, () => {
        if (stream !== current) return;
        stream = null;
        openStream();
        refreshNotifications();
      });
      stream.addEventListener('module', (event) => {
        try {
          const update = JSON.parse(event.data);
          if (update.channel !== channel) return;
          revision = Math.max(revision, Number(update.revision) || 0);
          refreshNotifications();
        } catch {
          // The next event or safety refresh will retry an unreadable update.
        }
      });
    };
    openStream();
    if (anotherLiveStream || !('EventSource' in window)) {
      checkRevision();
      window.setInterval(() => {
        if (!document.hidden) checkRevision();
      }, 3000);
    }
    refreshNotifications();
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) {
        stream?.close();
        stream = null;
      } else {
        openStream();
        if (anotherLiveStream || !('EventSource' in window)) checkRevision();
        refreshNotifications();
      }
    });
    window.addEventListener('pageshow', (event) => {
      if (!event.persisted) return;
      stream?.close();
      stream = null;
      openStream();
      if (anotherLiveStream || !('EventSource' in window)) checkRevision();
      refreshNotifications();
    });
    window.setInterval(() => {
      if (!document.hidden) refreshNotifications();
    }, 30000);
  }

  async function markPageNotificationsRead(ids = null) {
    if (notificationPageBusy || (ids !== null && !ids.length)) return;
    notificationPageBusy = true;
    syncNotificationSelection();
    try {
      const response = await api(notificationEndpoint('/api/notifications/read', notificationPageInbox, 100), {
        method: 'POST', body: ids === null ? { all: true } : { ids },
      });
      notificationRequestId++;
      renderNotifications(response.data);
      renderNotificationPage(response.data);
      if (ids !== null) toast('Notifications updated', 'The selected notifications are marked as read.');
    } catch (error) {
      toast('Could not update notifications', error.message, 'error');
    } finally {
      notificationPageBusy = false;
      syncNotificationSelection();
    }
  }

  async function deletePageNotifications(ids = null) {
    if (notificationPageBusy || (ids !== null && !ids.length)) return;
    notificationPageBusy = true;
    syncNotificationSelection();
    try {
      const confirmed = await confirmOverlay({
        title: ids === null ? 'Delete all notifications?' : `Delete ${ids.length} selected ${ids.length === 1 ? 'notification' : 'notifications'}?`,
        message: ids === null
          ? `Permanently delete all read and unread notifications in ${notificationPageInbox === 'messages' ? 'the message inbox' : 'the activity inbox'}, including older alerts?`
          : 'Only the selected notifications will be removed from your inbox. Related messages, reminders, notices and records will not be deleted.',
        confirmLabel: ids === null ? 'Delete all notifications' : 'Delete selected',
        danger: true,
      });
      if (!confirmed) return;
      const response = await api(notificationEndpoint('/api/notifications', notificationPageInbox), {
        method: 'DELETE', ...(ids === null ? {} : { body: { ids } }),
      });
      // Supersede any inbox refresh started before the deletion completed.
      notificationRequestId++;
      renderNotifications(response.data);
      renderNotificationPage(response.data);
      const count = Number(response.deleted_count) || 0;
      toast('Notifications deleted', count > 0 ? `${count} ${count === 1 ? 'notification has' : 'notifications have'} been removed from your inbox.`
        : ids === null ? 'Your inbox was already empty.' : 'Those notifications have already been removed.');
    } catch (error) {
      toast('Notifications not deleted', error.message, 'error', 5000);
    } finally {
      notificationPageBusy = false;
      syncNotificationSelection();
    }
  }

  notificationPageMarkAll?.addEventListener('click', () => markPageNotificationsRead());
  notificationPageDeleteAll?.addEventListener('click', () => deletePageNotifications());
  notificationSelectedRead?.addEventListener('click', () => markPageNotificationsRead([...notificationSelectedIds]));
  notificationSelectedDelete?.addEventListener('click', () => deletePageNotifications([...notificationSelectedIds]));
  notificationSelectionClear?.addEventListener('click', () => {
    notificationSelectedIds.clear();
    syncNotificationSelection({ animate: true });
  });
  notificationSelectAll?.addEventListener('change', () => {
    notificationSelectedIds.clear();
    if (notificationSelectAll.checked) for (const id of notificationPageItems.keys()) notificationSelectedIds.add(id);
    syncNotificationSelection({ animate: true });
  });
  notificationPageList?.addEventListener('change', (event) => {
    const checkbox = event.target.closest('[data-notification-select]');
    if (!checkbox) return;
    const id = Number(checkbox.dataset.notificationSelect);
    if (checkbox.checked && notificationPageItems.has(id)) notificationSelectedIds.add(id);
    else notificationSelectedIds.delete(id);
    syncNotificationSelection({ animate: true });
  });
  if (notificationSelectionSize) window.addEventListener('resize', notificationSelectionSize.cancel);
  syncNotificationSelection();
  notificationPageList?.addEventListener('click', async (event) => {
    const remove = event.target.closest('[data-delete-notification]');
    if (remove) {
      event.preventDefault();
      event.stopPropagation();
      await deleteNotification(
        Number(remove.dataset.deleteNotification),
        notificationPageInbox,
        remove.closest('[data-page-notification-row]'),
        remove,
      );
      return;
    }
    const link = event.target.closest('[data-page-notification-id]');
    if (!link?.closest('[data-page-notification-row]')?.classList.contains('unread')) return;
    await openNotification(event, link, Number(link.dataset.pageNotificationId), notificationPageInbox);
  });

  const mainNavigation = document.querySelector('.main-nav:not([hidden])');
  const navSubmenus = [...(mainNavigation?.querySelectorAll('[data-nav-submenu-toggle]') || [])].map((toggle) => {
    const group = toggle.closest('[data-nav-submenu-group]');
    const submenu = document.getElementById(toggle.getAttribute('aria-controls')) || group?.querySelector('[data-nav-submenu]');
    return group && submenu ? { group, toggle, submenu, pinned: group.dataset.navPinned === 'true' } : null;
  }).filter(Boolean);
  const sidebar = document.querySelector('.sidebar');
  const appShell = document.querySelector('.app-shell');
  const mainArea = document.querySelector('.main-area');
  const horizontalNavigationMedia = window.matchMedia('(min-width: 901px)');
  const workspaceNavigationRequests = new Map();
  const workspaceNavigationHosts = new Set();
  let workspaceNavigationHorizontal = false;
  let workspaceNavigationHost = null;
  let activeWorkspaceTransition = null;
  let workspaceNavigationRevision = 0;
  const navigationScrollKey = 'erc-hub:navigation-scroll:v1';
  let savedNavigationScroll = null;
  const adminSectionsToggle = document.querySelector('[data-admin-sections-toggle]');
  const adminReturnKey = `erc-hub:admin-return:${body.dataset.userId}`;
  const exitAdminLinks = document.querySelectorAll('[data-exit-admin-mode]');
  const canReturnToHub = (target) => {
    const hubPath = new URL(url('/'), window.location.href).pathname;
    return target.origin === window.location.origin && target.pathname.startsWith(hubPath)
      && !/^(?:admin|api|internal|login|logout)(?:\/|$)/i.test(decodeURIComponent(target.pathname.slice(hubPath.length)));
  };
  if (exitAdminLinks.length) {
    try {
      const lastPage = new URL(sessionStorage.getItem(adminReturnKey) || url('/dashboard'), window.location.href);
      if (canReturnToHub(lastPage)) exitAdminLinks.forEach((link) => { link.href = lastPage.href; });
    } catch { /* Use the server-rendered return link. */ }
  }
  document.querySelectorAll('[data-enter-admin-mode], [data-exit-admin-mode]').forEach((link) => {
    link.addEventListener('click', (event) => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      try {
        if (link.hasAttribute('data-exit-admin-mode')) sessionStorage.removeItem(adminReturnKey);
        else if (canReturnToHub(new URL(window.location.href))) sessionStorage.setItem(adminReturnKey, window.location.href);
      } catch { /* The switch also works without storage. */ }
    });
  });
  try {
    const saved = JSON.parse(sessionStorage.getItem(navigationScrollKey) || 'null');
    if (saved && Date.now() - Number(saved.savedAt || 0) < 15000) savedNavigationScroll = saved;
    sessionStorage.removeItem(navigationScrollKey);
  } catch { /* Navigation still works when browser storage is unavailable. */ }

  function saveNavigationScroll() {
    try {
      sessionStorage.setItem(navigationScrollKey, JSON.stringify({
        savedAt: Date.now(),
        mainTop: mainNavigation?.scrollTop || 0,
        mainLeft: mainNavigation?.scrollLeft || 0,
        submenus: Object.fromEntries(navSubmenus.map((menu) => [menu.submenu.id, menu.submenu.scrollTop])),
      }));
    } catch { /* The active item reveal is the fallback. */ }
  }

  function scrollElementToReveal(scroller, target, behavior = 'smooth') {
    if (!scroller || !target) return;
    const bounds = scroller.getBoundingClientRect();
    const rect = target.getBoundingClientRect();
    const topEdge = bounds.top + 8;
    const bottomEdge = bounds.bottom - 8;
    const leftEdge = bounds.left + 8;
    const rightEdge = bounds.right - 8;
    let verticalAdjustment = 0;
    let horizontalAdjustment = 0;
    if (rect.bottom > bottomEdge) verticalAdjustment = rect.bottom - bottomEdge;
    if (rect.top < topEdge) verticalAdjustment = rect.top - topEdge;
    if (rect.right > rightEdge) horizontalAdjustment = rect.right - rightEdge;
    if (rect.left < leftEdge) horizontalAdjustment = rect.left - leftEdge;
    if (Math.abs(verticalAdjustment) < 1 && Math.abs(horizontalAdjustment) < 1) return;
    scroller.scrollTo({
      top: scroller.scrollTop + verticalAdjustment,
      left: scroller.scrollLeft + horizontalAdjustment,
      behavior,
    });
  }

  function revealNavSubmenu(menu, behavior = 'smooth') {
    if (!menu || menu.submenu.hidden) return;
    const active = menu.submenu.querySelector('a.active');
    if (body.classList.contains('workspace-nav-horizontal')) {
      const links = [...menu.submenu.querySelectorAll('a')];
      scrollElementToReveal(menu.submenu, active || links.at(-1), behavior);
      return;
    }
    if (window.innerWidth <= 900) {
      const links = [...menu.submenu.querySelectorAll('a')];
      scrollElementToReveal(menu.submenu, active || links.at(-1), behavior);
      return;
    }
    if (!mainNavigation) return;
    const groupFits = menu.group.offsetHeight <= mainNavigation.clientHeight - 16;
    const links = [...menu.submenu.querySelectorAll('a')];
    scrollElementToReveal(mainNavigation, groupFits ? menu.group : active || links.at(-1), behavior);
  }

  function setAdminSections(open) {
    if (!adminSectionsToggle) return;
    adminSectionsToggle.setAttribute('aria-expanded', String(open));
    mainNavigation?.classList.toggle('admin-sections-open', open);
    if (open) {
      const current = mainNavigation?.querySelector('a.active') || mainNavigation?.querySelector('a');
      current?.focus({ preventScroll: true });
      if (document.activeElement !== current) mainNavigation?.querySelector('.admin-mode-overview-link')?.focus({ preventScroll: true });
      scrollElementToReveal(mainNavigation, document.activeElement, 'auto');
    }
  }

  adminSectionsToggle?.addEventListener('click', () => {
    setAdminSections(adminSectionsToggle.getAttribute('aria-expanded') !== 'true');
  });

  function positionNavSubmenu(menu) {
    if (!menu || menu.submenu.hidden) return;
    const horizontal = body.classList.contains('workspace-nav-horizontal');
    if (window.innerWidth <= 900 && !horizontal && menu.submenu.parentElement !== body) body.append(menu.submenu);
    if ((window.innerWidth > 900 || horizontal) && menu.submenu.parentElement !== menu.group) menu.group.append(menu.submenu);
    ['top', 'right', 'bottom', 'left'].forEach((property) => menu.submenu.style.removeProperty(property));
    menu.submenu.style.removeProperty('--nav-pointer-top');
    menu.submenu.style.removeProperty('--nav-pointer-left');
    if (horizontal) return;
    if (window.innerWidth <= 620) {
      const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
      const groupRect = menu.group.getBoundingClientRect();
      const popupWidth = menu.submenu.offsetWidth;
      const groupCenter = groupRect.left + groupRect.width / 2;
      const left = Math.max(10, Math.min(groupCenter - popupWidth / 2, viewportWidth - popupWidth - 10));
      const pointerLeft = Math.max(16, Math.min(groupCenter - left - 5, popupWidth - 18));
      menu.submenu.style.left = `${Math.round(left)}px`;
      menu.submenu.style.bottom = '72px';
      menu.submenu.style.setProperty('--nav-pointer-left', `${Math.round(pointerLeft)}px`);
      return;
    }
    if (window.innerWidth <= 900) {
      const rect = menu.group.getBoundingClientRect();
      const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
      const top = Math.max(10, Math.min(rect.top, window.innerHeight - menu.submenu.offsetHeight - 10));
      const pointerTop = Math.max(16, Math.min(menu.submenu.offsetHeight - 18, rect.top + (rect.height / 2) - top - 6));
      const left = Math.max(10, Math.min(rect.right + 8, viewportWidth - menu.submenu.offsetWidth - 10));
      menu.submenu.style.left = `${Math.round(left)}px`;
      menu.submenu.style.top = `${Math.round(top)}px`;
      menu.submenu.style.setProperty('--nav-pointer-top', `${Math.round(pointerTop)}px`);
    }
  }

  function setNavSubmenu(menu, open, closeOthers = true) {
    if (!menu) return;
    if (open && closeOthers) navSubmenus.forEach((other) => { if (other !== menu) setNavSubmenu(other, false, false); });
    menu.submenu.hidden = !open;
    menu.toggle.setAttribute('aria-expanded', String(open));
    menu.group.classList.toggle('submenu-open', open);
    if (open) {
      window.requestAnimationFrame(() => {
        if (window.innerWidth <= 620) scrollElementToReveal(mainNavigation, menu.group, 'auto');
        positionNavSubmenu(menu);
        window.requestAnimationFrame(() => revealNavSubmenu(menu));
      });
    }
  }

  let compactNavigation = window.innerWidth <= 900;
  if (compactNavigation) navSubmenus.forEach((menu) => setNavSubmenu(menu, false, false));

  const navSectionLists = [...document.querySelectorAll('.nav-menu-submenu[data-site-nav-list]')];

  function syncNavSections(list) {
    let heading = null;
    let sectionItems = [];
    const finishSection = () => {
      if (!heading) return;
      const expanded = heading.dataset.navSectionOpen === 'true';
      const toggle = heading.querySelector(':scope > [data-nav-section-toggle]');
      toggle.disabled = sectionItems.length === 0;
      toggle.setAttribute('aria-expanded', String(expanded));
      heading.classList.toggle('nav-section-current', sectionItems.some((item) => item.matches('a.active')));
      sectionItems.forEach((item) => item.classList.toggle('nav-section-collapsed', !expanded));
    };

    [...list.children].forEach((item) => {
      item.classList.remove('nav-section-collapsed');
      if (item.matches('span[data-site-nav-id]')) {
        if (item.dataset.navDivider === 'true' || item.dataset.navSectionBreak === 'true') {
          item.classList.add('nav-section-break');
          item.classList.remove('nav-section-heading', 'nav-section-current');
          item.querySelector(':scope > [data-nav-section-toggle]')?.remove();
          if (item.dataset.navSectionBreak === 'true') {
            finishSection();
            heading = null;
            sectionItems = [];
          } else if (heading) {
            sectionItems.push(item);
          }
          return;
        }
        finishSection();
        heading = item;
        sectionItems = [];
        heading.classList.add('nav-section-heading');
        if (!heading.dataset.navSectionOpen) heading.dataset.navSectionOpen = String(list.dataset.siteNavList === 'admin');
        const label = heading.querySelector('[data-site-edit-key]');
        if (label && !label.id) label.id = `nav-section-label-${heading.dataset.siteNavId}`;
        if (!heading.querySelector(':scope > [data-nav-section-toggle]')) {
          const toggle = document.createElement('button');
          toggle.type = 'button';
          toggle.className = 'nav-section-toggle';
          toggle.dataset.navSectionToggle = '';
          if (label) toggle.setAttribute('aria-labelledby', label.id);
          const chevron = document.createElement('span');
          chevron.className = 'ui-chevron';
          chevron.setAttribute('aria-hidden', 'true');
          toggle.append(chevron);
          heading.append(toggle);
        }
      } else if (heading && item.matches('[data-site-nav-id]')) {
        sectionItems.push(item);
      }
    });
    finishSection();
  }

  navSectionLists.forEach((list) => {
    syncNavSections(list);
    new MutationObserver(() => syncNavSections(list)).observe(list, {
      childList: true, subtree: true, attributes: true,
      attributeFilter: ['data-nav-divider', 'data-nav-section-break'],
    });
    list.addEventListener('click', (event) => {
      if (body.classList.contains('site-edit-mode') || !(event.target instanceof Element)) return;
      const heading = event.target.closest('.nav-section-heading');
      if (!heading || heading.parentElement !== list || event.target.closest('.site-nav-handle')) return;
      const toggle = heading.querySelector(':scope > [data-nav-section-toggle]');
      if (toggle?.disabled) return;
      event.preventDefault();
      event.stopPropagation();
      heading.dataset.navSectionOpen = String(heading.dataset.navSectionOpen !== 'true');
      syncNavSections(list);
      const menu = navSubmenus.find((candidate) => candidate.submenu === list);
      if (menu) window.requestAnimationFrame(() => positionNavSubmenu(menu));
    });
  });

  navSubmenus.forEach((menu) => {
    menu.toggle.addEventListener('click', (event) => {
      event.stopPropagation();
      setNavSubmenu(menu, menu.submenu.hidden);
    });
    menu.submenu.addEventListener('click', (event) => {
      const link = event.target.closest('a[href]');
      if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      saveNavigationScroll();
    });
  });
  mainNavigation?.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    saveNavigationScroll();
  });
  mainNavigation?.addEventListener('scroll', () => {
    if (window.innerWidth <= 620) navSubmenus.forEach(positionNavSubmenu);
  }, { passive: true });
  document.addEventListener('click', (event) => {
    if (adminSectionsToggle?.getAttribute('aria-expanded') === 'true'
        && !adminSectionsToggle.contains(event.target) && !mainNavigation?.contains(event.target)) setAdminSections(false);
    navSubmenus.forEach((menu) => {
      const dismissible = !menu.pinned || window.innerWidth <= 900 || body.classList.contains('workspace-nav-horizontal');
      if (dismissible && !menu.submenu.hidden && !menu.group.contains(event.target) && !menu.submenu.contains(event.target)) setNavSubmenu(menu, false, false);
    });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    if (adminSectionsToggle?.getAttribute('aria-expanded') === 'true') {
      setAdminSections(false);
      adminSectionsToggle.focus();
      return;
    }
    const openMenu = navSubmenus.find((menu) => !menu.submenu.hidden);
    if (!openMenu) return;
    setNavSubmenu(openMenu, false, false);
    openMenu.toggle.focus();
  });
  window.addEventListener('resize', () => {
    const compact = window.innerWidth <= 900;
    if (compact !== compactNavigation) {
      setAdminSections(false);
      navSubmenus.forEach((menu) => setNavSubmenu(menu, !compact && !body.classList.contains('workspace-nav-horizontal') && menu.pinned, false));
      compactNavigation = compact;
    }
    if (window.innerWidth > 900 || body.classList.contains('workspace-nav-horizontal')) navSubmenus.forEach((menu) => { if (menu.submenu.parentElement !== menu.group) menu.group.append(menu.submenu); });
    navSubmenus.forEach((menu) => positionNavSubmenu(menu));
    window.requestAnimationFrame(() => {
      if (window.innerWidth <= 620 && mainNavigation) {
        const openMenu = navSubmenus.find((menu) => !menu.submenu.hidden);
        const activeItem = mainNavigation.querySelector(':scope > a.active, :scope > .main-nav-group.section-active');
        scrollElementToReveal(mainNavigation, openMenu?.group || activeItem, 'auto');
      }
      navSubmenus.forEach(positionNavSubmenu);
    });
  });
  window.requestAnimationFrame(() => {
    const openMenus = navSubmenus.filter((menu) => !menu.submenu.hidden);
    openMenus.forEach(positionNavSubmenu);
    window.requestAnimationFrame(() => {
       if (savedNavigationScroll) {
        if (mainNavigation) {
          mainNavigation.scrollTop = Number(savedNavigationScroll.mainTop) || 0;
          mainNavigation.scrollLeft = Number(savedNavigationScroll.mainLeft) || 0;
        }
         navSubmenus.forEach((menu) => { menu.submenu.scrollTop = Number(savedNavigationScroll.submenus?.[menu.submenu.id]) || 0; });
       }
       if (window.innerWidth <= 620 && mainNavigation) {
         const activeItem = mainNavigation.querySelector(':scope > a.active, :scope > .main-nav-group.section-active');
         scrollElementToReveal(mainNavigation, activeItem, 'auto');
       }
       openMenus.forEach((menu) => revealNavSubmenu(menu, 'auto'));
    });
  });

  function resolvedWorkspaceNavigationRequest() {
    return [...workspaceNavigationRequests.values()].reverse().find((request) => request.mode === 'horizontal' && request.host?.isConnected) || null;
  }

  function dispatchWorkspaceNavigationChange(phase) {
    window.dispatchEvent(new CustomEvent('erc:workspace-navigation-change', {
      detail: {
        phase,
        mode: workspaceNavigationHorizontal ? 'horizontal' : 'sidebar',
        host: workspaceNavigationHost,
      },
    }));
  }

  function applyWorkspaceNavigation(request) {
    const horizontal = Boolean(request) && horizontalNavigationMedia.matches;
    const host = horizontal ? request.host : null;

    navSubmenus.forEach((menu) => setNavSubmenu(menu, false, false));
    workspaceNavigationHosts.forEach((candidate) => {
      if (candidate === host) return;
      candidate.hidden = true;
      candidate.setAttribute('aria-hidden', 'true');
    });

    if (horizontal && sidebar && host) {
      host.hidden = false;
      host.setAttribute('aria-hidden', 'false');
      host.append(sidebar);
      body.classList.add('workspace-nav-horizontal');
      body.dataset.workspaceNavigation = 'horizontal';
    } else {
      if (sidebar && appShell && mainArea && sidebar.parentElement !== appShell) appShell.insertBefore(sidebar, mainArea);
      body.classList.remove('workspace-nav-horizontal');
      body.dataset.workspaceNavigation = 'sidebar';
      navSubmenus.forEach((menu) => setNavSubmenu(menu, window.innerWidth > 900 && menu.pinned, false));
    }

    workspaceNavigationHorizontal = horizontal;
    workspaceNavigationHost = host;
    navSubmenus.forEach(positionNavSubmenu);
    dispatchWorkspaceNavigationChange('layout');
  }

  function renderWorkspaceNavigation({ animate = true } = {}) {
    if (!sidebar || !appShell || !mainArea) return Promise.resolve();
    const request = resolvedWorkspaceNavigationRequest();
    const nextHorizontal = Boolean(request) && horizontalNavigationMedia.matches;
    const nextHost = nextHorizontal ? request.host : null;
    if (workspaceNavigationHorizontal === nextHorizontal && workspaceNavigationHost === nextHost) return Promise.resolve();

    const revision = ++workspaceNavigationRevision;
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const shouldAnimate = animate && !reduceMotion;
    activeWorkspaceTransition?.skipTransition?.();
    body.classList.toggle('workspace-nav-transitioning', shouldAnimate);

    const finish = () => {
      if (revision !== workspaceNavigationRevision) return;
      body.classList.remove('workspace-nav-transitioning');
      activeWorkspaceTransition = null;
      dispatchWorkspaceNavigationChange('complete');
    };

    if (shouldAnimate && typeof document.startViewTransition === 'function') {
      const transition = document.startViewTransition(() => applyWorkspaceNavigation(request));
      activeWorkspaceTransition = transition;
      return transition.finished.catch(() => {}).finally(finish);
    }

    const first = sidebar.getBoundingClientRect();
    applyWorkspaceNavigation(request);
    if (!shouldAnimate || typeof sidebar.animate !== 'function') {
      finish();
      return Promise.resolve();
    }

    const last = sidebar.getBoundingClientRect();
    const scaleX = last.width ? first.width / last.width : 1;
    const scaleY = last.height ? first.height / last.height : 1;
    const animation = sidebar.animate([
      { transformOrigin: 'top left', transform: `translate(${first.left - last.left}px, ${first.top - last.top}px) scale(${scaleX}, ${scaleY})`, opacity: .72 },
      { transformOrigin: 'top left', transform: 'translate(0, 0) scale(1, 1)', opacity: 1 },
    ], { duration: 280, easing: 'cubic-bezier(.2,.78,.25,1)' });
    return animation.finished.catch(() => {}).finally(finish);
  }

  function requestWorkspaceNavigation(source, { mode = 'horizontal', host = null, animate = true } = {}) {
    const key = String(source || '').trim();
    if (!key || !host || !(host instanceof Element)) return Promise.resolve();
    workspaceNavigationRequests.delete(key);
    workspaceNavigationRequests.set(key, { mode, host });
    workspaceNavigationHosts.add(host);
    return renderWorkspaceNavigation({ animate });
  }

  function releaseWorkspaceNavigation(source, { animate = true } = {}) {
    workspaceNavigationRequests.delete(String(source || '').trim());
    return renderWorkspaceNavigation({ animate });
  }

  const workspaceNavigation = Object.freeze({
    request: requestWorkspaceNavigation,
    release: releaseWorkspaceNavigation,
    current: () => workspaceNavigationHorizontal ? 'horizontal' : 'sidebar',
  });
  horizontalNavigationMedia.addEventListener?.('change', () => renderWorkspaceNavigation({ animate: true }));

  const commandDialog = document.querySelector('[data-command-dialog]');
  const commandInput = commandDialog?.querySelector('[data-command-input]');
  const commandContent = commandDialog?.querySelector('[data-command-content]');
  const commandSections = commandDialog?.querySelector('[data-command-sections]');
  const commandSectionList = commandDialog?.querySelector('[data-command-section-list]');
  const commandStatus = commandDialog?.querySelector('[data-command-status]');
  const commandGroups = new Map();
  const commandRequests = new Set();
  let commandSequence = 0;
  let commandTimer = null;
  let commandLoading = false;
  let commandAnimation = null;
  let commandUpdater = null;
  let selectedCommand = 0;
  const commandItems = () => [...(commandDialog?.querySelectorAll('[data-command-item]') || [])];
  function visibleCommands() {
    return commandItems().filter(item => !item.hidden && !item.closest('[hidden]'));
  }
  function selectCommand(index) {
    const items = visibleCommands();
    commandItems().forEach(item => { item.classList.remove('selected'); item.setAttribute('aria-selected', 'false'); });
    if (!items.length) { selectedCommand = 0; commandInput?.removeAttribute('aria-activedescendant'); return; }
    selectedCommand = (index + items.length) % items.length;
    items[selectedCommand].classList.add('selected');
    items[selectedCommand].setAttribute('aria-selected', 'true');
    items.forEach((item, position) => { item.id = `hub-search-option-${position}`; });
    commandInput.setAttribute('aria-activedescendant', items[selectedCommand].id);
    items[selectedCommand].scrollIntoView({ block: 'nearest' });
  }

  function commandElement(tag, className = '', text = '') {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text) element.textContent = text;
    return element;
  }

  function commandLink(item, section = false) {
    if (typeof item.url !== 'string') return null;
    const target = new URL(section ? item.url : url(item.url), window.location.href);
    if (!['http:', 'https:'].includes(target.protocol) || !section && (target.origin !== window.location.origin || !item.url.startsWith('/') || item.url.startsWith('//'))) return null;
    const link = commandElement('a');
    link.href = target.href;
    link.dataset.commandItem = '';
    link.dataset.liveKey = item.key || target.href;
    link.dataset.keywords = item.keywords || '';
    link.setAttribute('role', 'option');
    const copy = commandElement('span');
    copy.append(commandElement('strong', '', item.title), commandElement('small', '', item.excerpt));
    const mark = commandElement('span', 'command-glyph');
    mark.setAttribute('aria-hidden', 'true');
    if (item.customIcon) mark.textContent = item.customIcon;
    else mark.append(icon(item.icon || 'magnifying-glass'));
    link.append(mark, copy);
    return link;
  }

  function buildCommandSections() {
    const disabled = new Set(JSON.parse(commandDialog.dataset.commandDisabled || '[]'));
    const seen = new Set();
    const links = [];
    // Reuse the actual permission-filtered navigation and its edited labels.
    for (const anchor of document.querySelectorAll('.main-nav:not([hidden]) a[href], body > .nav-menu-submenu a[href]')) {
      let wrapper = anchor.closest('[data-site-nav-id]');
      let unavailable = false;
      while (wrapper) {
        if (disabled.has(wrapper.dataset.siteNavId) || getComputedStyle(wrapper).display === 'none') { unavailable = true; break; }
        wrapper = wrapper.parentElement?.closest('[data-site-nav-id]');
      }
      if (unavailable || seen.has(anchor.href)) continue;
      seen.add(anchor.href);
      const label = anchor.querySelector('[data-site-edit-key], span:not(.nav-icon)')?.textContent.trim()
        || anchor.dataset.siteNavLabel || anchor.textContent.trim();
      const iconName = anchor.querySelector('[data-hub-icon]')?.dataset.hubIcon;
      const customIcon = anchor.matches('[data-site-nav-custom]') ? anchor.querySelector('.nav-icon, i')?.textContent.trim() : '';
      const link = commandLink({ title: label, excerpt: 'Open this section', url: anchor.href, icon: iconName, customIcon,
        keywords: `${label} ${new URL(anchor.href).pathname.replace(/[\/_-]/g, ' ')}` }, true);
      if (link) links.push(link);
    }
    commandSectionList.replaceChildren(...links);
  }

  function cancelCommandRequests() {
    ++commandSequence;
    window.clearTimeout(commandTimer);
    commandRequests.forEach(controller => controller.abort());
    commandRequests.clear();
    commandAnimation?.cancel();
    commandAnimation = null;
    commandLoading = false;
  }

  function renderCommandContent() {
    const cards = [];
    for (const group of commandGroups.values()) {
      const section = commandElement('section', 'command-group');
      section.dataset.liveKey = `search-group:${group.key}`;
      section.setAttribute('role', 'group');
      section.setAttribute('aria-label', group.label);
      section.append(commandElement('h3', '', group.label));
      group.items.forEach(item => { const link = commandLink(item); if (link) section.append(link); });
      if (group.more) {
        const more = commandElement('button', 'command-more', 'More results');
        more.type = 'button';
        more.dataset.commandMore = group.key;
        section.append(more);
      }
      cards.push(section);
    }
    commandUpdater ??= createDOMUpdater();
    commandUpdater.children(commandContent, cards);
  }

  async function searchCommands(query, sequence, group = null, button = null) {
    const controller = new AbortController();
    commandRequests.add(controller);
    if (button) { button.disabled = true; button.textContent = 'Loading…'; }
    else {
      commandLoading = true;
      commandStatus.textContent = 'Searching Hub content…';
      if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) commandAnimation = commandDialog.querySelector('[data-command-loader]').animate(
        [{ opacity: .35 }, { opacity: 1 }, { opacity: .35 }], { duration: 900, iterations: Infinity });
    }
    const parameters = new URLSearchParams({ q: query });
    if (group) { parameters.set('group', group.key); parameters.set('before', group.before); }
    try {
      const response = await api(`/api/search?${parameters}`, { signal: controller.signal });
      if (!syncSessionIdentity(response.data)) return;
      if (controller.signal.aborted || sequence !== commandSequence || !commandDialog.open || query !== commandInput.value.trim()) return;
      if (group) {
        const page = response.data.groups.find(item => item.key === group.key);
        if (page) {
          const unique = new Map([...group.items, ...page.items].map(item => [item.key, item]));
          commandGroups.set(group.key, { ...page, items: [...unique.values()] });
        } else commandGroups.delete(group.key);
      } else response.data.groups.forEach(item => commandGroups.set(item.key, item));
      const previous = group ? visibleCommands()[selectedCommand]?.dataset.liveKey : null;
      renderCommandContent();
      const count = [...commandGroups.values()].reduce((total, item) => total + item.items.length, 0);
      commandStatus.textContent = count ? `${count} content ${count === 1 ? 'match' : 'matches'}${[...commandGroups.values()].some(item => item.more) ? ' · More available' : ''}`
        : visibleCommands().length ? 'No content matches. Sections are listed below.' : 'No matching content or sections.';
      const selected = visibleCommands().findIndex(item => item.dataset.liveKey === previous);
      selectCommand(selected >= 0 ? selected : 0);
      if (!group && commandContent.childElementCount && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        commandContent.animate([{ opacity: .6, transform: 'translateY(3px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 160, easing: 'ease-out' });
      }
    } catch (error) {
      if (controller.signal.aborted || sequence !== commandSequence || !commandDialog.open) return;
      commandStatus.textContent = error.status === 422 ? error.message : 'Content search could not load. Try again.';
      if (!group && error.status !== 422) {
        const retry = commandElement('button', 'command-more', 'Retry content search');
        retry.type = 'button'; retry.dataset.commandRetry = '';
        commandContent.replaceChildren(retry);
      }
    } finally {
      commandRequests.delete(controller);
      if (sequence === commandSequence) {
        if (!group) { commandLoading = false; commandAnimation?.cancel(); commandAnimation = null; }
        if (button?.isConnected) { button.disabled = false; button.textContent = 'More results'; }
      }
    }
  }

  function filterCommands() {
    cancelCommandRequests();
    commandGroups.clear();
    commandContent.replaceChildren();
    const query = commandInput.value.trim();
    const tokens = query.toLocaleLowerCase().split(/\s+/).filter(Boolean);
    commandSectionList.querySelectorAll('[data-command-item]').forEach(item => {
      item.hidden = !tokens.every(token => `${item.textContent} ${item.dataset.keywords}`.toLocaleLowerCase().includes(token));
    });
    commandSections.hidden = ![...commandSectionList.children].some(item => !item.hidden);
    selectCommand(0);
    if (query.length < 2) {
      commandStatus.textContent = query ? 'Type at least two characters to search content.' : 'Search content or choose a section.';
      return;
    }
    commandLoading = true;
    commandStatus.textContent = 'Searching Hub content…';
    const sequence = commandSequence;
    commandTimer = window.setTimeout(() => searchCommands(query, sequence), 220);
  }

  function openCommand() {
    if (!commandDialog) return;
    cancelCommandRequests();
    showDialog(commandDialog);
    commandInput.value = '';
    commandInput.setAttribute('aria-expanded', 'true');
    buildCommandSections();
    filterCommands();
    window.setTimeout(() => commandInput.focus(), 20);
  }
  document.querySelectorAll('[data-open-command]').forEach((button) => button.addEventListener('click', openCommand));
  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      commandDialog?.open ? closeDialog(commandDialog) : openCommand();
    }
  });
  commandInput?.addEventListener('input', filterCommands);
  commandDialog?.addEventListener('close', () => { cancelCommandRequests(); commandGroups.clear(); commandContent.replaceChildren(); commandInput.setAttribute('aria-expanded', 'false'); });
  commandDialog?.addEventListener('click', event => {
    const more = event.target.closest('[data-command-more]');
    if (more && !more.disabled) searchCommands(commandInput.value.trim(), commandSequence, commandGroups.get(more.dataset.commandMore), more);
    if (event.target.closest('[data-command-retry]')) filterCommands();
  });
  commandDialog?.addEventListener('pointerover', event => {
    const item = event.target.closest('[data-command-item]');
    if (item) { const index = visibleCommands().indexOf(item); if (index >= 0 && index !== selectedCommand) selectCommand(index); }
  });
  commandInput?.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown') { event.preventDefault(); selectCommand(selectedCommand + 1); }
    if (event.key === 'ArrowUp') { event.preventDefault(); selectCommand(selectedCommand - 1); }
    if (event.key === 'Enter') {
      event.preventDefault();
      if (commandLoading) return;
      const selected = visibleCommands()[selectedCommand];
      if (selected) window.location.assign(selected.href);
    }
  });

  function searchTarget() {
    const value = new URL(window.location.href).searchParams.get('_find') || '';
    const match = /^([a-z_]+):([1-9]\d{0,18}|\d{4}-\d{2}-\d{2}(?::[1-9]\d{0,18})?)$/.exec(value);
    return match ? { source: match[1], key: match[2] } : null;
  }

  function revealSearchTarget() {
    const target = searchTarget();
    if (!target) return false;
    const id = target.key;
    const selectors = {
      reading: `[data-training-row='${id}']`, reading_catalogue: `[data-live-key='training-item:${id}']`,
      countries: `[data-country-row='${id}']`, tests: `[data-live-key='assignment-${id}'],[data-live-key='result-${id}']`,
      people: `[data-directory-id='${id}']`, leave: `[data-leave-request='${id}'],[data-leave-review-id='${id}']`,
      brew_fund: `[data-brew-ledger-entry][data-entry-id='${id}']`, hours: `[data-hours-entry-id='${id}']`,
      hours_audit: `[data-hours-audit-key='rota:${id}']`, notices: `#notice-${id},[data-notice-id='${id}']`,
      messages: `[data-message-id='${id}']`, questions: `[data-question-id='${id}']`,
    };
    const selector = selectors[target.source];
    const element = selector && document.querySelector(selector);
    if (!element || element.closest('[hidden]')) return false;
    for (let parent = element.parentElement; parent; parent = parent.parentElement) {
      if (parent instanceof HTMLDetailsElement) parent.open = true;
    }
    if (!element.getClientRects().length) return false;
    element.scrollIntoView({ block: 'center', behavior: 'instant' });
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) element.animate([
      { boxShadow: '0 0 0 3px rgba(22,139,122,.65)' }, { boxShadow: getComputedStyle(element).boxShadow },
    ], { duration: 1800, easing: 'ease-out' });
    return true;
  }

  document.querySelectorAll('[data-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => closeDialog(button.closest('dialog')));
  });
  // A drag-selection may finish on the backdrop. Only a pointer gesture that
  // both begins and ends outside the dialog should dismiss it. Delegation also
  // covers dialogs created after this script runs (such as confirmations).
  const outsideDialog = (dialog, event) => {
    const bounds = dialog.getBoundingClientRect();
    return event.clientX < bounds.left || event.clientX > bounds.right
      || event.clientY < bounds.top || event.clientY > bounds.bottom;
  };
  let backdropPointerStart = null;
  document.addEventListener('pointerdown', (event) => {
    const dialog = event.target instanceof HTMLDialogElement ? event.target : null;
    backdropPointerStart = event.button === 0 && dialog?.open && outsideDialog(dialog, event)
      ? { dialog, pointerId: event.pointerId }
      : null;
  }, true);
  document.addEventListener('pointercancel', () => { backdropPointerStart = null; }, true);
  document.addEventListener('click', (event) => {
    const start = backdropPointerStart;
    backdropPointerStart = null;
    if (!start || !(event.target instanceof HTMLDialogElement)) return;
    if (event.target === start.dialog && start.dialog.open && outsideDialog(start.dialog, event)) {
      closeDialog(start.dialog);
    }
  }, true);

  document.querySelector('[data-toggle-password]')?.addEventListener('click', (event) => {
    const input = document.querySelector('#password');
    const reveal = input.type === 'password';
    input.type = reveal ? 'text' : 'password';
    event.currentTarget.textContent = reveal ? 'Hide' : 'Show';
    event.currentTarget.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
  });
  document.querySelector('.login-form')?.addEventListener('submit', (event) => {
    const button = event.currentTarget.querySelector('[type="submit"] span');
    if (button) button.textContent = 'Signing in…';
  });

  document.querySelectorAll('[data-auto-dismiss]').forEach((banner) => {
    const remove = () => banner.remove();
    banner.querySelector('button')?.addEventListener('click', remove);
    window.setTimeout(remove, 5000);
  });
  document.querySelectorAll('[data-relative-time]').forEach((time) => {
    const formatted = formatRelative(time.dateTime || time.textContent);
    if (formatted) time.textContent = formatted;
  });

  const directorySearch = document.querySelector('[data-directory-search]');
  const directoryFilters = [...document.querySelectorAll('[data-directory-filter] button')];
  const directoryCards = [...document.querySelectorAll('[data-directory-card]')];
  const directoryEmpty = document.querySelector('[data-directory-empty]');
  let directoryRole = 'all';
  function filterDirectory() {
    const query = (directorySearch?.value || '').trim().toLowerCase();
    let visible = 0;
    directoryCards.forEach((card) => {
      const matchesText = !query || (card.dataset.search || '').includes(query);
      const matchesRole = directoryRole === 'all' || card.dataset.role === directoryRole;
      card.hidden = !(matchesText && matchesRole);
      if (!card.hidden) visible += 1;
    });
    if (directoryEmpty) directoryEmpty.hidden = visible !== 0;
  }
  directorySearch?.addEventListener('input', filterDirectory);
  directoryFilters.forEach((button) => button.addEventListener('click', () => {
    directoryRole = button.dataset.role;
    directoryFilters.forEach((item) => item.classList.toggle('active', item === button));
    filterDirectory();
  }));

  const avatarPalette = ['#F5DFCF', '#D9F0EA', '#DCEAFA', '#E8E1F8', '#F8DFE5', '#E1EDF7', '#F6E8BB', '#D9ECE8'];

  function avatarColour(person = {}) {
    const source = person && typeof person === 'object' ? person : { display_name: String(person || '') };
    const custom = ['avatar_colour', 'author_avatar_colour', 'sender_avatar_colour', 'other_avatar_colour', 'subject_avatar_colour']
      .map((field) => String(source[field] || '').trim().toUpperCase())
      .find((value) => /^#[0-9A-F]{6}$/.test(value));
    if (custom) return custom;

    const numericId = ['user_id', 'author_user_id', 'sender_user_id', 'other_user_id', 'subject_user_id', 'id']
      .map((field) => Number(source[field]) || 0)
      .find((value) => value > 0);
    const identity = numericId
      ? `user:${numericId}`
      : String(source.username || source.display_name || source.name || 'erc-user').trim().toLowerCase();
    const bytes = new TextEncoder().encode(identity || 'erc-user');
    let hash = 2166136261;
    bytes.forEach((byte) => {
      hash ^= byte;
      hash = Math.imul(hash, 16777619) >>> 0;
    });
    return avatarPalette[hash % avatarPalette.length];
  }

  function avatarTextColour(background) {
    const hex = String(background || '').replace('#', '');
    if (!/^[0-9A-F]{6}$/i.test(hex)) return '#17354A';
    const red = parseInt(hex.slice(0, 2), 16);
    const green = parseInt(hex.slice(2, 4), 16);
    const blue = parseInt(hex.slice(4, 6), 16);
    return (((red * 299) + (green * 587) + (blue * 114)) / 255000) > 0.58 ? '#17354A' : '#FFFFFF';
  }

  function applyAvatar(element, person = {}) {
    if (!element) return element;
    const background = avatarColour(person);
    element.style.setProperty('--avatar-colour', background);
    element.style.setProperty('--avatar-text', avatarTextColour(background));
    return element;
  }

  // Measure content in its natural layout, then animate from the current size.
  // Cancellation removes the fixed-size effect so responsive layouts stay fluid.
  function createSizeTransition(element, { duration = 240 } = {}) {
    let motion = null;
    const cancel = () => { const previous = motion; motion = null; previous?.cancel(); };
    const change = (update, { animate = true } = {}) => {
      const before = element.getBoundingClientRect();
      cancel();
      update();
      if (!animate || !element.animate || !before.height || !element.isConnected
          || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
      const after = element.getBoundingClientRect();
      if (!after.height || (Math.abs(before.height - after.height) < 1 && Math.abs(before.width - after.width) < 1)) return;
      const animation = element.animate([
        { height: `${before.height}px`, width: `${before.width}px` },
        { height: `${after.height}px`, width: `${after.width}px` },
      ], { duration, easing: 'cubic-bezier(.22, 1, .36, 1)', fill: 'both' });
      motion = animation;
      // Content may grow during the transition (for example, a nested card
      // opening). Re-measure before settling rather than jumping at the end.
      animation.addEventListener('finish', () => { if (motion === animation) change(() => {}); }, { once: true });
    };
    return { change, cancel };
  }

  function updateStatValues(container, values = {}) {
    container?.querySelectorAll('[data-stat-value-key]').forEach((value) => {
      const text = String(values[value.dataset.statValueKey] ?? 0);
      if (value.textContent !== text) value.textContent = text;
    });
  }

  // Temporary assignments are cover periods for one identity, not changes of
  // occupant. Share this rule between the live rota and its layout playground.
  function rotaPositionChangeForDate(member, date) {
    if (member?.is_temporary) return null;
    const timeline = Array.isArray(member?.assignments) ? member.assignments : [];
    const index = timeline.findIndex(assignment => assignment.starts_on === date);
    return index > 0 ? { previous: timeline[index - 1], current: timeline[index], date } : null;
  }

  // Measure wrapped labels in one read pass, then keep both grid panes aligned.
  function rotaNoteRowHeight(data, rowId = 0) {
    const value = Number(rowId) ? data?.day_note_rows?.find(row => Number(row.id) === Number(rowId))?.height_px : data?.month_record?.day_note_height_px;
    return value === null || value === undefined ? null : Number(value);
  }

  function applyRotaNoteRowHeight(node, height, scale = 1) {
    if (!Number.isFinite(height) || height <= 0) {
      ['height', 'min-height', 'max-height'].forEach(property => node.style.removeProperty(property));
      delete node.dataset.noteRowHeight;
      return;
    }
    const size = `${Math.max(32, height * scale).toFixed(2)}px`;
    node.style.height = size;
    node.style.minHeight = size;
    node.style.maxHeight = size;
    node.dataset.noteRowHeight = String(height);
  }

  function updateRotaDayHeaders(root) {
    if (!root) return;
    const minimum = Number.parseFloat(getComputedStyle(root).getPropertyValue('--rota-day-header-min-height')) || 58;
    let height = minimum;
    const clearances = [];
    root.querySelectorAll('.date-head').forEach((header) => {
      if (!header.offsetHeight) return;
      const box = header.getBoundingClientRect();
      const style = getComputedStyle(header);
      const scale = box.height / (Number.parseFloat(style.height) || header.offsetHeight) || 1;
      const markers = [...header.querySelectorAll('.day-header-markers > *,:scope > .position-change-day-badge')]
        .filter((marker) => marker.offsetHeight && getComputedStyle(marker).visibility === 'visible');
      const clearance = markers.length ? Math.ceil(Math.max(...markers.map((marker) => (marker.getBoundingClientRect().bottom - box.top) / scale)) + 1 - .001) : 0;
      const labels = [...header.querySelectorAll(':scope > strong,:scope > span,:scope > small')];
      const contentHeight = labels.reduce((total, label) => {
        const labelStyle = getComputedStyle(label);
        return total + label.getBoundingClientRect().height / scale
          + (Number.parseFloat(labelStyle.marginTop) || 0) + (Number.parseFloat(labelStyle.marginBottom) || 0);
      }, 0);
      const border = (Number.parseFloat(style.borderTopWidth) || 0) + (Number.parseFloat(style.borderBottomWidth) || 0);
      // Keep the weekday clear of the three-pixel bottom highlight, without
      // shrinking either label or reserving a larger, unused badge size.
      height = Math.max(height, Math.ceil(clearance + contentHeight + border + 3 - .001));
      clearances.push({ header, clearance });
    });
    const value = height > minimum + .01 ? `${height}px` : '';
    if (root.style.getPropertyValue('--rota-day-header-height') !== value) {
      if (value) root.style.setProperty('--rota-day-header-height', value);
      else root.style.removeProperty('--rota-day-header-height');
    }
    clearances.forEach(({ header, clearance }) => {
      const value = `${clearance}px`;
      if (header.style.getPropertyValue('--rota-day-header-clearance') !== value) header.style.setProperty('--rota-day-header-clearance', value);
    });
  }

  let wrappedGridTextContext;
  function wrappedGridInkRects(text, range, fallback, metricsCache) {
    const node = text.firstChild;
    if (text.childNodes.length !== 1 || node?.nodeType !== Node.TEXT_NODE) return fallback;
    wrappedGridTextContext ||= document.createElement('canvas').getContext('2d');
    const context = wrappedGridTextContext;
    if (!context) return fallback;
    const style = getComputedStyle(text);
    context.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
    const font = context.font;
    const characters = typeof Intl.Segmenter === 'function'
      ? [...new Intl.Segmenter(undefined, { granularity: 'grapheme' }).segment(node.data)].map((item) => item.segment)
      : [...node.data];
    const ink = [];
    let offset = 0;
    for (const character of characters) {
      range.setStart(node, offset);
      offset += character.length;
      range.setEnd(node, offset);
      const key = `${font}\n${character}`;
      if (!metricsCache.has(key)) metricsCache.set(key, context.measureText(character));
      const metrics = metricsCache.get(key);
      const fontHeight = metrics.fontBoundingBoxAscent + metrics.fontBoundingBoxDescent;
      if (!Number.isFinite(fontHeight) || fontHeight <= 0) return fallback;
      if (!metrics.width || (!metrics.actualBoundingBoxAscent && !metrics.actualBoundingBoxDescent)) continue;
      for (const bounds of range.getClientRects()) {
        if (!bounds.width || !bounds.height) continue;
        // Range rectangles include invisible ascender/descender space. Canvas
        // supplies the ink bounds; the DOM scale also honours browser text sizing.
        const xScale = bounds.width / metrics.width;
        const yScale = bounds.height / fontHeight;
        const baseline = bounds.top + metrics.fontBoundingBoxAscent * yScale;
        ink.push({
          left: bounds.left - metrics.actualBoundingBoxLeft * xScale,
          right: bounds.left + metrics.actualBoundingBoxRight * xScale,
          top: baseline - metrics.actualBoundingBoxAscent * yScale,
          bottom: baseline + metrics.actualBoundingBoxDescent * yScale,
        });
      }
    }
    return ink.length ? ink : fallback;
  }

  function updateWrappedGridRows(elements, { minimumHeight, textSelector, sizes, topSelector, bottomSelector }) {
    const cells = [...elements];
    const heights = new Map(cells.map((cell) => [cell.dataset.staffRow, minimumHeight]));
    const range = document.createRange();
    const measurements = [];
    const metricsCache = new Map();
    cells.forEach((cell) => {
      const text = cell.querySelector(textSelector);
      if (!text || !cell.offsetHeight || !text.clientWidth || text.dataset.wrapText === 'off') return;
      range.selectNodeContents(text);
      const fontRects = [...range.getClientRects()];
      if (!fontRects.length) return;
      const wrapped = fontRects.length > 1;
      const lines = wrapped ? wrappedGridInkRects(text, range, fontRects, metricsCache) : fontRects;
      const textTop = Math.min(...lines.map((line) => line.top));
      const textBottom = Math.max(...lines.map((line) => line.bottom));
      const textHeight = textBottom - textTop;
      const cellBounds = cell.getBoundingClientRect();
      const textBounds = text.getBoundingClientRect();
      const layoutHeight = Number.parseFloat(getComputedStyle(cell).height) || cell.offsetHeight;
      const scale = cellBounds.height / layoutHeight || 1;
      const overlapSpace = (selector, edge) => {
        const obstacles = selector ? [...cell.querySelectorAll(selector)].filter((item) => item.offsetHeight
          && getComputedStyle(item).visibility === 'visible') : [];
        if (!obstacles.length) return 0;
        return Math.max(0, ...obstacles.flatMap((item) => {
          const bounds = item.getBoundingClientRect();
          const inset = edge === 'top' ? bounds.bottom - textBounds.top : textBounds.bottom - bounds.top;
          return lines.filter((line) => line.right > bounds.left - scale && line.left < bounds.right + scale).map((line) => {
            const distance = edge === 'top' ? line.top - textTop : textBottom - line.bottom;
            return (inset - distance) / scale + 1;
          });
        }));
      };
      // Each edge uses only the visible badges in this cell. Do not mirror a
      // larger confirmation badge's clearance onto a smaller note dot.
      const textStyle = getComputedStyle(text);
      const topPadding = Number.parseFloat(textStyle.paddingTop) || 0;
      const bottomPadding = Number.parseFloat(textStyle.paddingBottom) || 0;
      const trackHeight = Number.parseFloat(textStyle.gridTemplateRows)
        || textBounds.height / scale - topPadding - bottomPadding;
      const inkOffset = (textTop + textBottom - textBounds.top * 2) / (2 * scale) - topPadding - trackHeight / 2;
      // A one-pixel tile-edge guard also keeps antialiased glyphs from clipping
      // when a short last line can sit beside, rather than above, a badge.
      const top = wrapped ? Math.max(1, overlapSpace(topSelector, 'top')) : 0;
      const bottom = wrapped ? Math.max(1, overlapSpace(bottomSelector, 'bottom')) : 0;
      const outerHeight = (cellBounds.height - textBounds.height) / scale;
      const inkHeight = textHeight / scale;
      measurements.push({ text, row: cell.dataset.staffRow, wrapped, top, bottom, outerHeight, inkHeight, inkOffset });
      // Computed-style rounding must not add a whole pixel on the next refresh.
      const needed = Math.ceil(inkHeight + outerHeight + top + bottom - .001);
      heights.set(cell.dataset.staffRow, Math.max(heights.get(cell.dataset.staffRow), needed));
    });
    sizes.clear();
    heights.forEach((height, id) => { if (height > minimumHeight + .01) sizes.set(id, `${height}px`); });
    measurements.forEach(({ text, row, wrapped, top, bottom, outerHeight, inkHeight, inkOffset }) => {
      const height = (Number.parseFloat(sizes.get(row)) || minimumHeight) - outerHeight;
      const centredTop = (height - inkHeight) / 2 + inkOffset;
      // Keep normal centring when it fits; move just this label only as far as
      // necessary to clear its own upper/lower badges in the shared-height row.
      const fittedTop = Math.min(height - bottom - inkHeight, Math.max(top, centredTop));
      const shift = wrapped ? 2 * (fittedTop - centredTop) : 0;
      for (const [name, value] of [['top', Math.max(0, shift)], ['bottom', Math.max(0, -shift)]]) {
        const property = `--wrapped-grid-text-${name}`;
        const amount = value > .01 ? `${value.toFixed(3)}px` : '';
        const current = text.style.getPropertyValue(property);
        if (current === amount || (amount && current && Math.abs(Number.parseFloat(current) - value) < .05)) continue;
        if (amount) text.style.setProperty(property, amount);
        else text.style.removeProperty(property);
      }
    });
    cells.forEach((cell) => {
      const height = sizes.get(cell.dataset.staffRow) || '';
      if (cell.style.getPropertyValue('--rota-row-height') === height) return;
      if (height) cell.style.setProperty('--rota-row-height', height);
      else cell.style.removeProperty('--rota-row-height');
    });
  }

  function updateStatFilters(container, activeKey, subject = 'items') {
    container?.querySelectorAll('[data-stat-filter]').forEach((button) => {
      const active = button.dataset.statFilter === activeKey;
      const label = button.dataset.statLabel || button.dataset.statFilter;
      const action = active ? `Show all ${subject}` : `Show ${label.toLowerCase()} ${subject}`;
      button.setAttribute('aria-pressed', String(active));
      button.setAttribute('aria-label', `${action} (${button.querySelector('[data-stat-value-key]')?.textContent || '0'})`);
      button.title = action;
    });
  }

  // Shared colour coding keeps native select values, form submission and keys.
  const colourSelectStates = new WeakMap();
  function colourSelect(select, choices) {
    if (!select) return;
    let state = colourSelectStates.get(select);
    if (!state) {
      state = { choices: [] };
      state.refresh = () => {
        const chosen = state.choices.find((choice) => String(choice.value) === select.value);
        select.classList.toggle('colour-coded-select', Boolean(chosen));
        for (const [property, value] of [
          ['--select-colour-background', chosen?.background], ['--select-colour-text', chosen?.text],
          ['--select-colour-accent', chosen?.accent || chosen?.text],
        ]) {
          if (value) select.style.setProperty(property, value);
          else select.style.removeProperty(property);
        }
        if (chosen) {
          const ink = getComputedStyle(select).color;
          const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="12" height="8" viewBox="0 0 12 8"><path d="M1 1.25 6 6.25 11 1.25" fill="none" stroke="${ink}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
          select.style.setProperty('--select-colour-chevron', `url("data:image/svg+xml,${encodeURIComponent(svg)}")`);
        } else select.style.removeProperty('--select-colour-chevron');
      };
      select.addEventListener('change', state.refresh);
      select.addEventListener('input', state.refresh);
      select.form?.addEventListener('reset', () => queueMicrotask(state.refresh));
      colourSelectStates.set(select, state);
    }
    if (choices !== undefined) {
      state.choices = Array.isArray(choices) ? choices : [];
      [...select.options].forEach((option) => {
        const choice = state.choices.find((item) => String(item.value) === option.value);
        option.style.backgroundColor = choice?.option_background || choice?.background || '';
        option.style.color = choice?.option_text || choice?.text || '';
        option.style.fontWeight = choice ? '700' : '';
      });
    }
    state.refresh();
  }

  // Shared preset swatches with an explicit native-picker escape hatch.
  const colourPaletteStates = new WeakMap();
  const textColourInputStates = new WeakMap();
  const activeColourPalettes = new Set();
  const fallbackColourPalettes = new Set();
  let textColourPaletteId = 0;
  function colourPalette(control, { beforeOpen = () => {}, onChange = () => {}, onReset = () => {} } = {}) {
    if (colourPaletteStates.has(control)) return colourPaletteStates.get(control);
    const trigger = control.querySelector('[data-colour-palette-trigger]');
    const panel = control.querySelector('[data-colour-palette-panel]');
    const input = panel.querySelector('[data-colour-palette-input]');
    const custom = panel.querySelector('[data-colour-palette-custom]');
    const reset = panel.querySelector('[data-colour-palette-reset]');
    const swatches = [...panel.querySelectorAll('[data-colour-palette-value]')];
    const nativePopover = typeof panel.showPopover === 'function';
    let value = input.value.toUpperCase();
    let session;
    if (!nativePopover) {
      if (input.form && input.name) {
        const form = input.form;
        if (!form.id) form.id = `colour-palette-form-${++textColourPaletteId}`;
        input.setAttribute('form', form.id);
      }
      panel.removeAttribute('popover');
      panel.hidden = true;
      (control.closest('dialog') || document.body).append(panel);
    }
    const isOpen = () => nativePopover ? panel.matches(':popover-open') : !panel.hidden;
    const close = () => {
      if (nativePopover && isOpen()) panel.hidePopover();
      if (!nativePopover) panel.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
      activeColourPalettes.delete(session);
    };
    const position = () => {
      if (!isOpen()) return;
      const anchor = trigger.getBoundingClientRect();
      const bounds = panel.getBoundingClientRect();
      const left = Math.max(8, Math.min(anchor.left, innerWidth - bounds.width - 8));
      const below = anchor.bottom + 6;
      const top = below + bounds.height <= innerHeight - 8 ? below : Math.max(8, anchor.top - bounds.height - 6);
      panel.style.left = `${left}px`;
      panel.style.top = `${top}px`;
    };
    const set = next => {
      if (!/^#[0-9a-f]{6}$/i.test(next || '')) return;
      value = next.toUpperCase();
      input.value = value;
      control.style.setProperty('--colour-palette-colour', value);
      const selected = swatches.find(swatch => swatch.dataset.colourPaletteValue.toUpperCase() === value);
      for (const swatch of swatches) {
        swatch.setAttribute('aria-pressed', String(swatch === selected));
        swatch.tabIndex = swatch === (selected || swatches[0]) ? 0 : -1;
      }
    };
    trigger.addEventListener('click', () => {
      if (isOpen()) { close(); return; }
      beforeOpen();
      if (nativePopover) panel.showPopover();
      else panel.hidden = false;
      trigger.setAttribute('aria-expanded', 'true');
      activeColourPalettes.add(session);
      position();
      (swatches.find(swatch => swatch.getAttribute('aria-pressed') === 'true') || swatches[0]).focus({ preventScroll: true });
    });
    swatches.forEach(swatch => swatch.addEventListener('click', () => {
      set(swatch.dataset.colourPaletteValue);
      close();
      onChange(value);
    }));
    reset?.addEventListener('click', () => {
      close();
      trigger.focus({ preventScroll: true });
      onReset();
    });
    custom.addEventListener('click', () => {
      beforeOpen();
      try {
        if (typeof input.showPicker === 'function') input.showPicker();
        else input.click();
      } catch { input.click(); }
    });
    input.addEventListener('input', event => { set(input.value); onChange(value, event); });
    input.addEventListener('change', close);
    panel.addEventListener('toggle', () => {
      const opened = isOpen();
      trigger.setAttribute('aria-expanded', String(opened));
      if (opened) activeColourPalettes.add(session);
      else activeColourPalettes.delete(session);
    });
    panel.addEventListener('keydown', event => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        close();
        trigger.focus({ preventScroll: true });
        return;
      }
      const index = swatches.indexOf(event.target);
      const columns = getComputedStyle(panel.querySelector('.colour-palette-swatches')).gridTemplateColumns.split(/\s+/).length;
      const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -columns, ArrowDown: columns }[event.key];
      if (index < 0 || !step) return;
      event.preventDefault();
      const target = swatches[(index + step + swatches.length) % swatches.length];
      swatches.forEach(swatch => { swatch.tabIndex = swatch === target ? 0 : -1; });
      target.focus({ preventScroll: true });
    });
    session = { control, panel, nativePopover, close, position };
    if (!nativePopover) fallbackColourPalettes.add(session);
    set(value);
    const api = { set, get: () => value, close };
    colourPaletteStates.set(control, api);
    return api;
  }

  // Enhance existing text-colour fields without changing their names, values or events.
  function textColourInput(input, options = {}) {
    if (!input) return null;
    const existing = textColourInputStates.get(input);
    if (existing) {
      Object.assign(existing.options, options);
      return existing;
    }
    const template = document.querySelector('template[data-text-colour-palette-template]');
    if (!template) return null;
    const control = template.content.firstElementChild.cloneNode(true);
    const trigger = control.querySelector('[data-colour-palette-trigger]');
    const panel = control.querySelector('[data-colour-palette-panel]');
    const picker = panel.querySelector('[data-colour-palette-input]');
    const label = input.getAttribute('aria-label') || 'Text colour';
    panel.id = `text-colour-palette-${++textColourPaletteId}`;
    panel.setAttribute('aria-label', label + ' palette');
    trigger.setAttribute('aria-label', label);
    trigger.setAttribute('title', label);
    trigger.setAttribute('aria-controls', panel.id);
    input.before(control);
    // Keep the real field in its form/module, including in the non-popover fallback.
    // The unnamed picker is only UI; saved values and delegated events stay here.
    control.append(input);
    input.hidden = true;
    input.tabIndex = -1;
    const state = { options: { ...options }, refresh: null };
    const defaultColour = () => input.dataset.textColourDefault || input.defaultValue;
    const change = (value, event) => {
      if (input.disabled) return;
      input.value = value ?? defaultColour();
      if (input.hasAttribute('data-text-colour-inherited')) input.dataset.textColourInherited = String(value === null);
      state.options.selection?.restoreColourSelection();
      input.dispatchEvent(new Event('input', { bubbles: true }));
      if (!event) input.dispatchEvent(new Event('change', { bubbles: true }));
    };
    trigger.addEventListener('pointerdown', () => state.options.selection?.rememberColourSelection());
    const palette = colourPalette(control, {
      beforeOpen: () => {
        state.options.selection?.rememberColourSelection();
        const selected = state.options.selection?.colour();
        palette.set(selected || input.value);
      },
      onChange: change,
      onReset: () => {
        if (input.disabled) return;
        const { selection, onReset } = state.options;
        selection?.restoreColourSelection();
        if (onReset) onReset();
        else if (selection) selection.command('foreColor');
        else change(null);
        if (selection) palette.set(selection.colour() || defaultColour());
      },
    });
    picker.addEventListener('change', () => {
      if (!input.disabled) input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    state.refresh = () => {
      palette.set(input.value);
      trigger.disabled = input.disabled;
      if (input.disabled) palette.close();
    };
    input.addEventListener('input', state.refresh);
    input.addEventListener('change', state.refresh);
    new MutationObserver(state.refresh).observe(input, { attributes: true, attributeFilter: ['disabled'] });
    textColourInputStates.set(input, state);
    state.refresh();
    return state;
  }

  function refreshColourPalettes(scope = document) {
    for (const session of fallbackColourPalettes) if (!session.control.isConnected) {
      session.close();
      session.panel.remove();
      fallbackColourPalettes.delete(session);
    }
    for (const session of activeColourPalettes) if (!session.panel.isConnected) session.close();
    const selector = 'input[type="color"][data-text-colour]';
    const inputs = scope instanceof HTMLFormElement
      ? [...scope.elements].filter(field => field.matches(selector)) : [...scope.querySelectorAll(selector)];
    if (scope.matches?.('input[type="color"][data-text-colour]')) inputs.unshift(scope);
    inputs.forEach(input => textColourInput(input)?.refresh());
  }

  // One set of viewport handlers for all editors; closed/replaced controls can be collected.
  window.addEventListener('resize', () => {
    for (const session of activeColourPalettes) {
      if (session.panel.isConnected) session.position();
      else session.close();
    }
  });
  window.addEventListener('scroll', event => {
    // Dialogs can finish scrolling a focused control into view after its click.
    // Follow the anchor instead of immediately dismissing the newly opened palette.
    for (const session of activeColourPalettes) {
      if (!session.panel.isConnected) session.close();
      else if (!session.panel.contains(event.target)) session.position();
    }
  }, true);
  document.addEventListener('pointerdown', event => {
    for (const session of activeColourPalettes) {
      if (!session.nativePopover && !session.control.contains(event.target) && !session.panel.contains(event.target)) session.close();
    }
  });
  document.addEventListener('close', event => {
    for (const session of activeColourPalettes) if (session.control.closest('dialog') === event.target) session.close();
  }, true);
  document.addEventListener('reset', event => queueMicrotask(() => refreshColourPalettes(event.target)), true);

  // Native input clearing, shared by fields that opt in. Only edits the draft.
  function createInputClearControl(input, button) {
    if (!input || !button) return null;
    let motion = null;
    let feedback = null;
    let revision = 0;
    const canAnimate = () => button.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const refresh = ({ animate = true } = {}) => {
      if (!animate) { feedback?.cancel(); feedback = null; }
      const visible = input.value.length > 0 && !input.readOnly && !input.disabled;
      const wasVisible = !button.hidden;
      const token = ++revision;
      motion?.cancel();
      motion = null;
      button.disabled = !visible;
      if (visible === wasVisible) return;
      if (!animate || !canAnimate() || !input.isConnected) { button.hidden = !visible; return; }
      button.hidden = false;
      motion = button.animate(visible
        ? [{ opacity: 0, transform: 'scale(.75)' }, { opacity: 1, transform: 'scale(1)' }]
        : [{ opacity: 1, transform: 'scale(1)' }, { opacity: 0, transform: 'scale(.75)' }],
      { duration: 150, easing: 'ease-out' });
      motion.finished.then(() => {
        if (token === revision) { button.hidden = !visible; motion = null; }
      }).catch(() => { /* A new value or dialog reset superseded this animation. */ });
    };
    const changed = () => refresh();
    const reset = () => queueMicrotask(() => refresh({ animate: false }));
    const clear = () => {
      if (input.readOnly || input.disabled || !input.value) return;
      feedback?.cancel();
      input.value = '';
      input.focus({ preventScroll: true });
      input.dispatchEvent(new Event('input', { bubbles: true }));
      if (canAnimate()) feedback = input.animate([{ opacity: .55 }, { opacity: 1 }], { duration: 180, easing: 'ease-out' });
    };
    input.addEventListener('input', changed);
    input.addEventListener('change', changed);
    input.form?.addEventListener('reset', reset);
    button.addEventListener('click', clear);
    refresh({ animate: false });
    return { refresh, destroy: () => {
      ++revision; motion?.cancel(); feedback?.cancel();
      input.removeEventListener('input', changed);
      input.removeEventListener('change', changed);
      input.form?.removeEventListener('reset', reset);
      button.removeEventListener('click', clear);
    } };
  }

  // Shared button tabs use manual activation so moving focus never loads a view.
  document.addEventListener('keydown', (event) => {
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey
      || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    const tab = event.target.closest?.('.section-tabs[role="tablist"] > button[role="tab"]:enabled');
    if (!tab) return;
    const tabs = [...tab.parentElement.querySelectorAll(':scope > button[role="tab"]:enabled')];
    const index = tabs.indexOf(tab);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
      : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    event.preventDefault();
    tabs.forEach((item, position) => { item.tabIndex = position === next ? 0 : -1; });
    tabs[next].focus();
  });

  // Reusable native disclosures: one cancellable height animation, with
  // keyboard access and a reduced-motion path shared by any module.
  function createDisclosure(details, { body = details.querySelector(':scope > div'), onChange = () => {} } = {}) {
    const summary = details.querySelector(':scope > summary');
    let expanded = details.open;
    let motion = null;
    const originalOverflow = body.style.overflow;
    const settle = () => {
      details.open = expanded;
      body.inert = !expanded;
      body.style.overflow = originalOverflow;
      const previous = motion;
      motion = null;
      previous?.cancel();
    };
    const sync = () => {
      summary.setAttribute('aria-expanded', String(expanded));
      if (body.id) summary.setAttribute('aria-controls', body.id);
      body.inert = !expanded;
    };
    const setOpen = (next, { animate = true } = {}) => {
      next = Boolean(next);
      if (expanded === next) return;
      const startHeight = details.open ? body.getBoundingClientRect().height : 0;
      const startOpacity = details.open ? getComputedStyle(body).opacity : 0;
      motion?.cancel();
      motion = null;
      expanded = next;
      if (!expanded && body.contains(document.activeElement)) summary.focus({ preventScroll: true });
      sync();
      onChange(expanded);
      if (!animate || !body.animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        settle();
        return;
      }
      details.open = true;
      const endHeight = expanded ? body.getBoundingClientRect().height : 0;
      body.style.overflow = 'hidden';
      const animation = body.animate([
        { height: `${startHeight}px`, opacity: startOpacity },
        { height: `${endHeight}px`, opacity: expanded ? 1 : 0 },
      ], { duration: 200, easing: 'cubic-bezier(.22, 1, .36, 1)', fill: 'both' });
      motion = animation;
      animation.addEventListener('finish', () => { if (motion === animation) settle(); }, { once: true });
    };
    const click = (event) => {
      if (event.defaultPrevented || event.target.closest('a, button, input, select, textarea')) return;
      event.preventDefault();
      setOpen(!expanded);
    };
    summary.addEventListener('click', click);
    sync();
    return { setOpen, destroy: () => { settle(); summary.removeEventListener('click', click); } };
  }

  // Shared lifecycle for repeatable form lines. Each module supplies its own
  // row fields and payload; add/remove limits, focus and motion stay consistent.
  function createLineEditor({ container, selector, createRow, addButton = null, removeSelector = null,
    min = 0, max = Infinity, focusSelector = 'input, textarea, select', newValue = () => ({}),
    onChange = () => {}, scrollOnFocus = false }) {
    const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const rows = () => [...container.querySelectorAll(selector)].filter((row) => !row.hasAttribute('data-line-removing'));
    const refresh = () => {
      const active = rows();
      if (addButton) addButton.disabled = active.length >= max;
      if (removeSelector) active.forEach((row) => {
        const remove = row.querySelector(removeSelector);
        if (remove) remove.disabled = active.length <= min;
      });
      onChange(active);
      return active;
    };
    const add = (value = {}, focus = false) => {
      if (rows().length >= max) return null;
      const row = createRow(value, rows().length);
      container.append(row);
      refresh();
      if (focus && !reducedMotion && row.animate) row.animate([
        { opacity: 0, transform: 'translateY(-8px)' },
        { opacity: 1, transform: 'translateY(0)' },
      ], { duration: 190, easing: 'ease-out' });
      if (focus) {
        if (scrollOnFocus) row.scrollIntoView({ behavior: reducedMotion ? 'instant' : 'smooth', block: 'nearest' });
        row.querySelector(focusSelector)?.focus({ preventScroll: scrollOnFocus });
      }
      return row;
    };
    const remove = (row, immediate = false) => {
      if (!row || !container.contains(row) || row.hasAttribute('data-line-removing') || rows().length <= min) return false;
      row.dataset.lineRemoving = '';
      row.querySelectorAll('input, select, textarea, button').forEach((control) => { control.disabled = true; });
      refresh();
      const finish = () => { row.remove(); refresh(); };
      if (immediate || reducedMotion || !row.animate) { finish(); return true; }
      row.style.overflow = 'hidden';
      const motion = row.animate([
        { opacity: 1, transform: 'translateY(0)', maxHeight: `${row.offsetHeight}px` },
        { opacity: 0, transform: 'translateY(-6px)', maxHeight: '0px' },
      ], { duration: 170, easing: 'ease-in', fill: 'forwards' });
      motion.addEventListener('finish', finish, { once: true });
      motion.addEventListener('cancel', finish, { once: true });
      return true;
    };
    const clear = () => { container.replaceChildren(); refresh(); };
    addButton?.addEventListener('click', () => add(newValue(), true));
    if (removeSelector) container.addEventListener('click', (event) => {
      const button = event.target.closest(removeSelector);
      if (button && container.contains(button)) remove(button.closest(selector));
    });
    return { rows, add, remove, clear, refresh };
  }

  function createChoiceEditor({ container, addButton, typeSelect, marked = false }) {
    const makeRow = (value = {}) => {
      const row = document.createElement('div');
      row.className = 'question-answer-row';
      row.dataset.choiceRow = '';
      row.innerHTML = '<b data-choice-number></b><input type="text" maxlength="1000" placeholder="Write an answer" data-choice-text>'
        + (marked ? '<label class="question-answer-correct"><input type="checkbox" data-choice-correct><span>Correct</span></label>' : '')
        + '<button type="button" data-choice-remove title="Remove answer">×</button>';
      row.querySelector('[data-choice-text]').value = value.text || '';
      if (marked) row.querySelector('[data-choice-correct]').checked = Boolean(value.correct);
      return row;
    };
    const syncMode = () => {
      if (!marked) return;
      const rows = editor.rows();
      const checked = rows.filter((row) => row.querySelector('[data-choice-correct]').checked);
      const multiple = typeSelect.value === 'multiple';
      rows.forEach((row, index) => {
        const control = row.querySelector('[data-choice-correct]');
        control.type = multiple ? 'checkbox' : 'radio';
        control.name = multiple ? `choice_correct_${index}` : 'choice_correct_answer';
        control.checked = checked.includes(row) && (multiple || row === checked[0]);
      });
      const hint = container.parentElement.querySelector('[data-choice-mode-hint]');
      if (hint) hint.textContent = multiple ? 'Choose every correct answer' : 'Choose one correct answer';
    };
    const update = (rows) => {
      rows.forEach((row, index) => {
        row.querySelector('[data-choice-number]').textContent = String(index + 1);
        row.querySelector('[data-choice-text]').setAttribute('aria-label', `Answer ${index + 1}`);
        row.querySelector('[data-choice-remove]').setAttribute('aria-label', `Remove answer ${index + 1}`);
        row.querySelector('[data-choice-correct]')?.setAttribute('aria-label', `Mark answer ${index + 1} correct`);
      });
      addButton.title = rows.length >= 12 ? 'Maximum of 12 answers' : '';
      syncMode();
    };
    const editor = createLineEditor({ container, selector: '[data-choice-row]', createRow: makeRow,
      addButton, removeSelector: '[data-choice-remove]', min: 2, max: 12,
      focusSelector: '[data-choice-text]', onChange: update });
    container.addEventListener('input', (event) => {
      if (event.target.matches('[data-choice-text]')) event.target.setCustomValidity('');
    });
    container.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || !event.target.matches('[data-choice-text]')) return;
      event.preventDefault();
      const rows = editor.rows();
      const next = rows[rows.indexOf(event.target.closest('[data-choice-row]')) + 1];
      if (next) next.querySelector('[data-choice-text]').focus();
      else editor.add({}, true);
    });
    const load = (options = [], correctKeys = []) => {
      editor.clear();
      const correct = new Set(correctKeys.map(String));
      options.slice(0, 12).forEach((option, index) => editor.add({
        text: typeof option === 'string' ? option : option.text,
        correct: marked && correct.has(String(option.key ?? index)),
      }));
      while (editor.rows().length < 2) editor.add();
      syncMode();
    };
    const setActive = (active) => {
      editor.rows().forEach((row) => row.querySelectorAll('input').forEach((input) => {
        input.disabled = !active;
        if (!active && input.matches('[data-choice-text]')) input.setCustomValidity('');
      }));
      if (active) syncMode();
    };
    const validate = () => {
      const rows = editor.rows();
      const blank = rows.find((row) => !row.querySelector('[data-choice-text]').value.trim());
      if (blank) {
        const input = blank.querySelector('[data-choice-text]');
        input.setCustomValidity('Write an answer or remove this row.');
        input.reportValidity();
        input.focus();
        return false;
      }
      const seen = new Set();
      for (const row of rows) {
        const input = row.querySelector('[data-choice-text]');
        const value = input.value.trim().toLocaleLowerCase();
        if (seen.has(value)) {
          input.setCustomValidity('Each answer must be different.');
          input.reportValidity();
          input.focus();
          return false;
        }
        seen.add(value);
      }
      if (marked && !rows.some((row) => row.querySelector('[data-choice-correct]').checked)) {
        toast('Choose a correct answer', typeSelect.value === 'multiple'
          ? 'Mark at least one answer as correct.' : 'Mark one answer as correct.', 'error', 4500);
        rows[0]?.querySelector('[data-choice-correct]').focus();
        return false;
      }
      return true;
    };
    const values = () => ({
      options: editor.rows().map((row) => row.querySelector('[data-choice-text]').value.trim()),
      correct_answers: marked ? editor.rows().flatMap((row, index) =>
        row.querySelector('[data-choice-correct]').checked ? [String(index)] : []) : [],
    });
    return { ...editor, load, setActive, syncMode, validate, values };
  }

  // Compare successive *source* renders, not the enhanced browser DOM. This
  // keeps unchanged media, text formatting, disclosures and drafts in place.
  // Shared by server-rendered modules and JSON-driven boards/the rota.
  const initialDOMSources = new WeakMap();
  function createDOMUpdater({ key: customKey, preserve, preserveDetails = true, onChange, onAdd, sourceCache } = {}) {
    const sources = sourceCache || new WeakMap();
    const identities = ['data-live-key', 'data-notice-id', 'data-call-id', 'data-fault-id',
      'data-appraisal-id', 'data-leave-request', 'data-threat-check', 'data-entry-id',
      'data-template-id', 'data-country-row', 'data-country-group', 'data-country-component',
      'data-training-row', 'data-training-mine-category', 'data-training-person-group',
      'data-training-person-category', 'data-training-category', 'data-training-reading-history',
      'data-training-assignment-detail', 'data-training-item-detail', 'data-training-link',
      'data-country-staff-row', 'data-country-set-card', 'data-country-set-row'];
    const key = (node) => {
      if (node.nodeType !== Node.ELEMENT_NODE) return '';
      const supplied = customKey?.(node);
      if (supplied) return supplied;
      if (node.id) return `id:${node.id}`;
      for (const name of identities) {
        if (node.getAttribute(name)) return `${name}:${node.getAttribute(name)}`;
      }
      if (node.matches('input[name], select[name], textarea[name]')) {
        return `field:${node.tagName}:${node.name}:${node.matches('[type=checkbox], [type=radio]') ? node.value : ''}`;
      }
      return '';
    };
    const snapshot = (node) => node.nodeType === Node.ELEMENT_NODE ? {
      attrs: new Map([...node.attributes].map((attribute) => [attribute.name, attribute.value])),
      markup: node.innerHTML,
      value: 'value' in node ? node.value : undefined,
      checked: 'checked' in node ? node.checked : undefined,
    } : { text: node.nodeValue };
    function seed(node) {
      if (!sources.has(node)) sources.set(node, initialDOMSources.get(node) || snapshot(node));
      node.childNodes.forEach(seed);
      if (node.tagName === 'TEMPLATE') node.content.childNodes.forEach(seed);
      return node;
    }
    const sameType = (left, right) => left.nodeType === right.nodeType && left.nodeName === right.nodeName;
    const owns = (node, next) => node.matches?.('[data-live-runtime]') || preserve?.(node, next);

    function attributes(current, next, previous) {
      const names = new Set([...previous.attrs.keys(), ...[...next.attributes].map((attribute) => attribute.name)]);
      names.forEach((name) => {
        const oldValue = previous.attrs.get(name) ?? null;
        const newValue = next.getAttribute(name);
        if (oldValue === newValue || (preserveDetails && name === 'open' && current.tagName === 'DETAILS')) return;
        // Client-generated editor bookkeeping must never be erased by HTML.
        if (/^data-site-(size|bold)/.test(name)) return;
        if (name === 'class') {
          const before = new Set((oldValue || '').split(/\s+/).filter(Boolean));
          const after = new Set((newValue || '').split(/\s+/).filter(Boolean));
          before.forEach((value) => { if (!after.has(value)) current.classList.remove(value); });
          after.forEach((value) => { if (!before.has(value)) current.classList.add(value); });
        } else if (name === 'style' && current.style && next.style) {
          const oldStyle = document.createElement('span').style;
          oldStyle.cssText = oldValue || '';
          const properties = new Set([...oldStyle, ...next.style]);
          properties.forEach((property) => {
            const value = next.style.getPropertyValue(property);
            const priority = next.style.getPropertyPriority(property);
            if (value === oldStyle.getPropertyValue(property) && priority === oldStyle.getPropertyPriority(property)) return;
            if (value) current.style.setProperty(property, value, priority);
            else current.style.removeProperty(property);
          });
        } else if (newValue === null) current.removeAttribute(name);
        else current.setAttribute(name, newValue);
        onChange?.(current);
      });
    }

    function children(current, incoming) {
      const focused = current.contains(document.activeElement) ? document.activeElement : null;
      const freshChildren = [...incoming];
      const oldChildren = [...current.childNodes].filter((node) => !owns(node));
      const keyed = new Map(oldChildren.filter((node) => key(node)).map((node) => [key(node), node]));
      const unkeyed = oldChildren.filter((node) => !key(node));
      const used = new Set();
      let unkeyedIndex = 0;
      const wanted = freshChildren.map((fresh) => {
        if (fresh.parentNode === current) { used.add(fresh); return fresh; }
        const identity = key(fresh);
        let existing = identity ? keyed.get(identity) : null;
        if (!identity) {
          while (unkeyedIndex < unkeyed.length) {
            const candidate = unkeyed[unkeyedIndex++];
            if (sameType(candidate, fresh)) { existing = candidate; break; }
          }
        }
        if (existing && !used.has(existing) && sameType(existing, fresh)) {
          used.add(existing);
          patch(existing, fresh);
          return existing;
        }
        const added = seed(fresh);
        onAdd?.(added);
        return added;
      });
      let cursor = current.firstChild;
      wanted.forEach((node) => {
        while (cursor && owns(cursor)) cursor = cursor.nextSibling;
        if (cursor === node) cursor = cursor.nextSibling;
        else if (current.moveBefore && node.isConnected && node.ownerDocument === current.ownerDocument
          && !(node instanceof HTMLDetailsElement)) {
          current.moveBefore(node, cursor); // Preserve iframe/player/focus state on reordering.
        } else {
          // Details need native slot reassignment. Atomic moves can leave
          // Chromium's open body hidden despite the open attribute.
          current.insertBefore(node, cursor);
        }
      });
      oldChildren.forEach((node) => {
        if (!used.has(node) && !wanted.includes(node)) {
          node.remove();
        }
      });
      if (focused?.isConnected && !focused.disabled && document.activeElement !== focused) focused.focus({ preventScroll: true });
    }

    function patch(current, next) {
      if (current === next || owns(current, next) || !sameType(current, next)) return current;
      const previous = sources.get(current) || initialDOMSources.get(current) || snapshot(current);
      const fresh = snapshot(next);
      sources.set(current, fresh);
      if (current.nodeType === Node.TEXT_NODE || current.nodeType === Node.COMMENT_NODE) {
        if (previous.text !== fresh.text && current.nodeValue !== fresh.text) {
          current.nodeValue = fresh.text;
          onChange?.(current);
        }
        return current;
      }
      if (current.nodeType !== Node.ELEMENT_NODE) return current;
      const field = current.matches('input, textarea, select');
      const keepValue = field && (current === document.activeElement || current.matches('[data-live-preserve]')
        || current.closest('[data-live-draft]') || current.value !== previous.value
        || ('checked' in current && current.checked !== previous.checked));
      const value = keepValue ? current.value : fresh.value;
      const checked = keepValue ? current.checked : fresh.checked;
      const selectionStart = current === document.activeElement ? current.selectionStart : null;
      const selectionEnd = current === document.activeElement ? current.selectionEnd : null;
      attributes(current, next, previous);
      if (previous.markup !== fresh.markup) {
        if (current.tagName === 'TEMPLATE') current.innerHTML = next.innerHTML;
        else if (!(current.isContentEditable && current.contains(document.activeElement))) children(current, next.childNodes);
      }
      if (field) {
        if (value !== undefined && current.value !== value) current.value = value;
        if (checked !== undefined && current.checked !== checked) current.checked = checked;
        if (typeof selectionStart === 'number') {
          try { current.setSelectionRange(selectionStart, selectionEnd); } catch { /* Non-text inputs. */ }
        }
      }
      return current;
    }

    function html(current, markup) {
      const shell = current.cloneNode(false);
      shell.innerHTML = markup;
      return patch(current, shell);
    }
    return { seed, patch, children, html };
  }

  const textSelections = new WeakMap();
  const richTextEditors = new WeakMap();
  function textSelection(surface) {
    if (textSelections.has(surface)) return textSelections.get(surface);
    let saved = null;
    let paletteTypingMarks = null;
    const current = () => {
      const selection = window.getSelection();
      const range = selection?.rangeCount ? selection.getRangeAt(0) : null;
      return range && surface.contains(range.commonAncestorContainer) ? range : null;
    };
    const remember = () => { const range = current(); if (range) saved = range.cloneRange(); };
    const end = () => {
      const range = document.createRange();
      range.selectNodeContents(surface);
      range.collapse(false);
      const selection = window.getSelection();
      selection?.removeAllRanges();
      selection?.addRange(range);
      remember();
    };
    const restore = () => {
      surface.focus({ preventScroll: true });
      if (!saved || !surface.contains(saved.commonAncestorContainer)) { end(); return; }
      const active = current();
      // Reinstalling an identical caret range discards the browser's pending typing styles.
      if (active && active.startContainer === saved.startContainer && active.startOffset === saved.startOffset
          && active.endContainer === saved.endContainer && active.endOffset === saved.endOffset) return;
      const selection = window.getSelection();
      selection?.removeAllRanges();
      selection?.addRange(saved);
    };
    const api = { remember, restore, end, current, clear: () => { saved = null; paletteTypingMarks = null; },
      command(command, value = null) {
        restore();
        const resetColour = command === 'foreColor' && value === null;
        const typing = resetColour && current()?.collapsed;
        // A CSS reset lets the editor split tinted runs and keep the other marks and undo history.
        if (command === 'foreColor') document.execCommand('styleWithCSS', false, resetColour);
        try { document.execCommand(command, false, resetColour ? 'revert-layer' : value); }
        finally { if (resetColour && !typing) document.execCommand('styleWithCSS', false, false); }
        remember();
      },
      rememberColourSelection() {
        remember();
        if (document.activeElement === surface) {
          paletteTypingMarks = current()?.collapsed
            ? ['bold', 'italic', 'underline'].map(command => [command, document.queryCommandState(command)]) : null;
        }
      },
      restoreColourSelection() {
        if (!paletteTypingMarks) return;
        restore();
        if (current()?.collapsed) for (const [command, active] of paletteTypingMarks) {
          if (document.queryCommandState(command) !== active) api.command(command);
        }
      },
      colour() {
        const range = current();
        if (!range) return null;
        const target = range.startContainer.nodeType === Node.ELEMENT_NODE ? range.startContainer : range.startContainer.parentElement;
        let value = getComputedStyle(target).color;
        if (document.activeElement === surface) {
          try { value = document.queryCommandValue('foreColor') || value; } catch { /* Use the computed colour. */ }
        }
        if (value === 'revert-layer') value = getComputedStyle(surface).color;
        if (/^#[0-9a-f]{6}$/i.test(value)) return value;
        const rgb = value.match(/^rgb\((\d+),\s*(\d+),\s*(\d+)\)$/);
        return rgb ? '#' + rgb.slice(1).map(value => Number(value).toString(16).padStart(2, '0')).join('') : null;
      },
    };
    textSelections.set(surface, api);
    return api;
  }

  function richTextValue(surface) {
    const copy = surface.cloneNode(true);
    copy.querySelectorAll('br').forEach(node => node.replaceWith(document.createTextNode('\n')));
    copy.querySelectorAll('p, div, h3, h4, li, blockquote').forEach(node => node.append(document.createTextNode('\n')));
    return copy.textContent.replace(/\u00a0/g, ' ').replace(/\r\n?/g, '\n').replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
  }

  // Shared whole-field and selection-based formatting; neither accepts arbitrary CSS.
  const textFormatting = Object.freeze({
    selection: textSelection,
    read(form, names) {
      const field = key => form.elements.namedItem(names[key]);
      const colour = field('colour');
      return { text_color: colour?.dataset.textColourInherited === 'true' ? '' : colour?.value || '',
        font_size_px: !field('size')?.value ? null : Number(field('size').value),
        is_bold: Boolean(field('bold')?.checked), is_italic: Boolean(field('italic')?.checked),
        is_underline: Boolean(field('underline')?.checked), text_align: field('align')?.value || 'left' };
    },
    apply(node, record, { boldWeight = '800', normalWeight = '500' } = {}) {
      if (!node || !record) return node;
      node.style.color = /^#[0-9a-f]{6}$/i.test(record.text_color || '') ? record.text_color : '';
      const size = Number(record.font_size_px);
      node.style.fontSize = Number.isFinite(size) && size > 0 ? `${size}px` : '';
      node.style.fontWeight = record.is_bold ? boldWeight : normalWeight;
      node.style.fontStyle = record.is_italic ? 'italic' : 'normal';
      node.style.textDecoration = record.is_underline ? 'underline' : 'none';
      node.style.textAlign = ['left','center','right'].includes(record.text_align) ? record.text_align : 'left';
      return node;
    },
    bind({ form, panel, source, names, defaults, placeholder = 'Text Preview', colour = () => '#174F49', inheritedColourLabel = 'Category Colour', ...style }) {
      // Without a separate preview, the source input displays its own formatting.
      const preview = panel.querySelector('[data-text-format-preview]') || source;
      const inherit = panel.querySelector('[data-format-inherit-colour]');
      const field = key => form.elements.namedItem(names[key]);
      const palette = textColourInput(field('colour'), {
        onReset: inherit ? () => {
          inherit.checked = true;
          inherit.dispatchEvent(new Event('change', { bubbles: true }));
        } : undefined,
      });
      const read = () => ({ ...textFormatting.read(form, names), text_color: inherit?.checked ? '' : field('colour').value });
      const refresh = () => {
        const record = read();
        if (preview !== source) preview.textContent = source.value.trim() || placeholder;
        textFormatting.apply(preview, record, style);
        if (!record.text_color) preview.style.color = colour();
        const output = panel.querySelector('[data-text-format-colour]');
        if (output) output.textContent = record.text_color ? record.text_color.toUpperCase() : inheritedColourLabel;
        if (inherit?.checked) field('colour').value = colour();
        field('colour').disabled = Boolean(inherit?.checked);
        palette?.refresh();
      };
      const set = (value = defaults) => {
        const record = { ...defaults, ...value };
        field('colour').value = record.text_color || colour();
        if (field('size')) field('size').value = record.font_size_px ?? '';
        for (const key of ['bold','italic','underline']) field(key).checked = Boolean(record[`is_${key}`]);
        field('align').value = record.text_align || 'left';
        if (inherit) inherit.checked = !record.text_color;
        refresh();
      };
      panel.addEventListener('input', refresh); panel.addEventListener('change', refresh);
      source.addEventListener('input', refresh);
      panel.querySelector('[data-text-format-reset]')?.addEventListener('click', () => set());
      set();
      return { read, set, refresh };
    },
    renderRich(node, text = '', format = {}) {
      node.classList.add('rich-text-content');
      node.replaceChildren();
      if (typeof format?.html === 'string') {
        // HTML returned by repositories is allowlisted by FormattedText on the server.
        node.innerHTML = format.html;
      } else if (text) {
        for (const line of text.split('\n')) {
          const paragraph = document.createElement('p');
          let copy = document.createTextNode(line);
          for (const [enabled, tag] of [[format.is_bold, 'strong'], [format.is_italic, 'em'], [format.is_underline, 'u']]) {
            if (!enabled) continue;
            const mark = document.createElement(tag);
            mark.append(copy);
            copy = mark;
          }
          if (/^#[0-9a-f]{6}$/i.test(format.text_color || '')) {
            const tint = document.createElement('font');
            tint.setAttribute('color', format.text_color);
            tint.append(copy);
            copy = tint;
          }
          paragraph.append(line ? copy : document.createElement('br'));
          paragraph.style.textAlign = ['center', 'right'].includes(format.text_align) ? format.text_align : 'left';
          node.append(paragraph);
        }
      }
      return node;
    },
    bindRich({ field, source, colour = '#586B7D', maxLength = source.maxLength }) {
      if (richTextEditors.has(field)) return richTextEditors.get(field);
      const surface = field.querySelector('[data-rich-text-surface]');
      const toolbar = field.querySelector('.rich-text-toolbar');
      const error = field.querySelector('[data-rich-text-error]');
      let palette;
      const alignment = toolbar.querySelector('[data-rich-align]');
      const selection = textSelection(surface);
      const buttons = [...toolbar.querySelectorAll('[data-rich-command]')];
      let lastValid = '';
      const refresh = () => {
        const range = selection.current();
        if (!range || document.activeElement !== surface) return;
        const target = range.startContainer.nodeType === Node.ELEMENT_NODE ? range.startContainer : range.startContainer.parentElement;
        const style = getComputedStyle(target);
        for (const button of buttons) {
          let active = false;
          try { active = document.queryCommandState(button.dataset.richCommand); } catch { /* Use the computed style. */ }
          if (button.dataset.richCommand === 'bold') active ||= Number.parseInt(style.fontWeight, 10) >= 600;
          button.setAttribute('aria-pressed', String(active));
        }
        alignment.value = ['center', 'right'].includes(style.textAlign) ? style.textAlign : 'left';
        palette?.set(selection.colour() || colour);
      };
      const sync = (enforceLimit = true) => {
        let text = richTextValue(surface);
        const tooLong = maxLength > 0 && Array.from(text).length > maxLength;
        if (tooLong && enforceLimit) {
          surface.innerHTML = lastValid;
          selection.end();
          text = richTextValue(surface);
        } else lastValid = surface.innerHTML;
        source.value = text;
        error.textContent = tooLong ? `Use up to ${maxLength.toLocaleString()} characters.` : '';
        error.hidden = !tooLong;
        return text;
      };
      const run = (command, value = null) => {
        try { selection.command(command, value); }
        catch { toast('Formatting unavailable', 'This browser could not apply that formatting.', 'error'); }
        sync();
        refresh();
      };
      palette = colourPalette(toolbar.querySelector('[data-colour-palette]'), {
        beforeOpen: selection.rememberColourSelection,
        onChange: value => {
          selection.restoreColourSelection();
          run('foreColor', value);
        },
        onReset: () => {
          selection.restoreColourSelection();
          run('foreColor');
        },
      });
      toolbar.addEventListener('pointerdown', event => {
        selection.remember();
        if (event.target.closest('button')) event.preventDefault();
      });
      buttons.forEach(button => button.addEventListener('click', () => run(button.dataset.richCommand)));
      alignment.addEventListener('change', () => run({ left: 'justifyLeft', center: 'justifyCenter', right: 'justifyRight' }[alignment.value]));
      toolbar.querySelector('[data-rich-clear]').addEventListener('click', () => {
        run('removeFormat');
        run('foreColor', colour);
      });
      surface.addEventListener('focus', () => {
        try { document.execCommand('defaultParagraphSeparator', false, 'p'); document.execCommand('styleWithCSS', false, false); } catch { /* Keep browser defaults. */ }
      });
      surface.addEventListener('input', () => { sync(); selection.remember(); refresh(); });
      for (const type of ['keyup', 'mouseup']) surface.addEventListener(type, () => { selection.remember(); refresh(); });
      document.addEventListener('selectionchange', () => { if (selection.current()) { selection.remember(); refresh(); } });
      for (const type of ['paste', 'drop']) surface.addEventListener(type, event => {
        event.preventDefault();
        const text = (event.clipboardData || event.dataTransfer)?.getData('text/plain');
        if (text) run('insertText', text);
      });
      const set = (text = '', format = {}) => {
        textFormatting.renderRich(surface, text, format);
        selection.clear();
        sync(false);
        buttons.forEach(button => button.setAttribute('aria-pressed', 'false'));
        alignment.value = 'left';
        palette.close();
        palette.set(colour);
      };
      set(source.value);
      const api = { set, read: () => { sync(); return { html: surface.innerHTML }; }, refresh };
      richTextEditors.set(field, api);
      return api;
    },
  });

  // app.js runs before site-editor/link preview enhancements. Capture the
  // actual server baseline now so even the first refresh preserves them.
  const initialLiveRoot = document.querySelector('[data-live-module]');
  if (initialLiveRoot) createDOMUpdater({ sourceCache: initialDOMSources }).seed(initialLiveRoot);

  window.ERCHub = {
    api,
    icon,
    thumbsUpIcon,
    watchSessionStream,
    url,
    toast,
    showDialog,
    closeDialog,
    confirm: confirmOverlay,
    formatRelative,
    workspaceNavigation,
    avatarColour,
    avatarTextColour,
    applyAvatar,
    createSizeTransition,
    createInputClearControl,
    colourSelect,
    colourPalette,
    textColourInput,
    refreshColourPalettes,
    updateStatValues,
    updateWrappedGridRows,
    updateRotaDayHeaders,
    rotaPositionChangeForDate,
    rotaNoteRowHeight,
    applyRotaNoteRowHeight,
    updateStatFilters,
    createDisclosure,
    createLineEditor,
    createChoiceEditor,
    createDOMUpdater,
    textFormatting,
    hoursBalanceLabel,
    searchTarget,
    revealSearchTarget,
    updateHoursReviewBadges,
    consumeNotificationArrival,
    highlightNotificationEntry,
  };
  refreshColourPalettes();
  document.addEventListener('erc:live-rendered', event => {
    queueMicrotask(() => refreshColourPalettes(event.target instanceof Element ? event.target : document));
  }, true);
  if (searchTarget()) {
    let revealed = false;
    const observer = new MutationObserver(() => {
      if (!revealed && revealSearchTarget()) { revealed = true; observer.disconnect(); }
    });
    observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['open', 'hidden'] });
    window.requestAnimationFrame(() => { if (revealSearchTarget()) { revealed = true; observer.disconnect(); } });
    window.setTimeout(() => observer.disconnect(), 15000);
  }
})();

(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-live-module]');
  if (!hub || !root) return;

  const channel = root.dataset.liveModule || '';
  const localMode = root.dataset.liveLocal === '1';
  const connectedLabel = localMode ? 'Playground only · no live updates' : 'Live updates on';
  const mode = root.dataset.liveMode === 'event' ? 'event' : 'patch';
  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');
  const animatedItem = '.notice-card, .notice-letterhead-title, .call-row, .fault-row, .appraisal-row, .leave-request-row, .brew-ledger-entry, .assignment-card, .threat-slot, [data-live-animate]';
  let revision = Number(root.dataset.liveRevision || 0);
  let pendingRevision = revision;
  let source = null;
  let pollTimer = null;
  let errorTimer = null;
  let refreshTimer = null;
  let renderPromise = null;
  let queuedForce = false;
  let retryDelay = 1000;
  const status = root.querySelector('[data-live-status]');
  const changes = new Set();
  const arrivals = new Set();
  const updater = hub.createDOMUpdater({
    preserve: (current, fresh) => current === status || (fresh
      && current.matches?.('[data-relative-time], [data-notice-posted-time], [data-notice-classic-relative], [data-notice-expires-at]')
      && current.getAttribute('datetime') === fresh.getAttribute('datetime')
      && current.dataset.noticeExpiresAt === fresh.dataset.noticeExpiresAt),
    onChange: (node) => markChanged(node, changes),
    onAdd: (node) => {
      if (node.matches?.(animatedItem)) arrivals.add(node);
      else node.querySelectorAll?.(animatedItem).forEach((item) => arrivals.add(item));
    },
  });
  updater.seed(root);

  function setStatus(label, state = 'connecting') {
    if (!status) return;
    const text = status.querySelector('span');
    if (status.classList.contains(state) && (!text || text.textContent === label)) return;
    status.classList.remove('connected', 'connecting', 'reconnecting');
    status.classList.add(state);
    if (text) text.textContent = label;
  }

  function stop() {
    source?.close();
    source = null;
    window.clearInterval(pollTimer);
    pollTimer = null;
    window.clearTimeout(errorTimer);
    errorTimer = null;
  }

  function animateArrival(node) {
    if (reducedMotion?.matches || !node.animate || !node.matches?.(animatedItem) || !node.isConnected) return;
    node.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 180, easing: 'ease-out' });
  }

  function animateChange(node) {
    if (reducedMotion?.matches || !node.animate || !node.isConnected) return;
    // Highlight actual changes without blurring, moving or rescaling text.
    node.animate([
      { boxShadow: 'inset 0 0 0 2px rgba(24, 139, 122, .28)' },
      { boxShadow: 'inset 0 0 0 2px transparent' },
    ], { duration: 350, easing: 'ease-out' });
  }

  function markChanged(node, changes) {
    if (node.nodeType !== Node.ELEMENT_NODE) node = node.parentElement;
    if (!node) return;
    const title = node.closest('.notice-letterhead-title');
    if (title) changes.add(title);
    else {
      const item = node.closest(animatedItem);
      if (item) changes.add(item);
    }
  }

  async function renderLatest(force = false) {
    if (mode === 'event') {
      revision = Math.max(revision, pendingRevision);
      root.dataset.liveRevision = String(revision);
      root.dispatchEvent(new CustomEvent('erc:live-update', { detail: { channel, revision, force } }));
      setStatus(connectedLabel, 'connected');
      return;
    }
    if (renderPromise) { queuedForce ||= force; return renderPromise; }
    if (!force && pendingRevision <= revision) return;
    if (document.querySelector('dialog[open], [data-live-editing]')) {
      queuedForce ||= force;
      return;
    }
    queuedForce = false;
    renderPromise = (async () => {
      let failed = false;
      try {
        const response = await fetch(`${window.location.pathname}${window.location.search}`, {
          credentials: 'same-origin',
          headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store',
        });
        if (response.status === 401 || response.redirected && new URL(response.url).pathname.endsWith('/login')) {
          window.location.assign(hub.url('/login'));
          return;
        }
        if (!response.ok) throw new Error(`The server returned ${response.status}.`);
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const freshRoot = page.querySelector(`[data-live-module="${CSS.escape(channel)}"]`);
        if (!freshRoot) throw new Error('The updated page could not be read.');
        if (document.querySelector('dialog[open], [data-live-editing]')) {
          queuedForce ||= force;
          return;
        }
        changes.clear();
        arrivals.clear();
        const y = window.scrollY;
        const x = window.scrollX;
        const scrolls = [...root.querySelectorAll('*')].filter((node) => node.scrollTop || node.scrollLeft)
          .map((node) => [node, node.scrollTop, node.scrollLeft]);
        const revisionFromPage = Number(freshRoot.dataset.liveRevision || 0);
        // An edit or another revision can arrive while this page is fetched.
        // Do not briefly restore the older render over the newer browser state.
        if (queuedForce || revisionFromPage < revision || revisionFromPage < pendingRevision) return;
        updater.patch(root, freshRoot);
        revision = Math.max(revision, revisionFromPage);
        root.dataset.liveRevision = String(revision);
        root.dispatchEvent(new CustomEvent('erc:live-rendered', { detail: { channel, revision, freshRoot } }));
        root.querySelectorAll('[data-relative-time]').forEach((time) => {
          const relative = hub.formatRelative(time.dateTime || time.textContent);
          if (relative) time.textContent = relative;
        });
        arrivals.forEach(animateArrival);
        changes.forEach(animateChange);
        scrolls.forEach(([node, top, left]) => {
          if (node.isConnected) { node.scrollTop = top; node.scrollLeft = left; }
        });
        window.scrollTo({ top: y, left: x, behavior: 'instant' });
        retryDelay = 1000;
        setStatus(connectedLabel, 'connected');
      } catch {
        failed = true;
        setStatus(localMode ? 'Practice board retrying…' : 'Live reconnecting…', 'reconnecting');
        window.setTimeout(() => renderLatest(true), retryDelay);
        retryDelay = Math.min(retryDelay * 2, 15000);
      } finally {
        renderPromise = null;
        if (!failed && (queuedForce || pendingRevision > revision) && !document.querySelector('dialog[open], [data-live-editing]')) {
          window.setTimeout(() => renderLatest(queuedForce), 130);
        }
      }
    })();
    return renderPromise;
  }

  function scheduleRefresh(nextRevision) {
    const next = Number(nextRevision) || 0;
    if (next <= revision) return;
    const advanced = next > pendingRevision;
    pendingRevision = Math.max(pendingRevision, next);
    // Popups can refresh their own small data sets while the page patch waits
    // for the dialog to close. Reuse this channel instead of a second stream.
    if (advanced) root.dispatchEvent(new CustomEvent('erc:live-revision', { detail: { channel, revision: next } }));
    if (refreshTimer) return;
    refreshTimer = window.setTimeout(() => {
      refreshTimer = null;
      renderLatest();
    }, 130);
  }

  async function checkRevision() {
    if (localMode) return;
    try {
      const response = await hub.api(`/api/live/revision?channel=${encodeURIComponent(channel)}`);
      scheduleRefresh(response.revision);
      if (pendingRevision <= revision) setStatus('Live updates on', 'connected');
    } catch {
      setStatus('Live reconnecting…', 'reconnecting');
    }
  }

  function start() {
    stop();
    if (localMode) {
      setStatus(connectedLabel, 'connected');
      return;
    }
    if (document.visibilityState === 'hidden') {
      setStatus('Live updates paused', 'connecting');
      return;
    }
    setStatus('Connecting live…', 'connecting');
    if (!('EventSource' in window)) {
      setStatus('Live checks every 3 seconds', 'connected');
      pollTimer = window.setInterval(checkRevision, 3000);
      return;
    }
    const stream = new EventSource(hub.url(`/api/live/stream?channel=${encodeURIComponent(channel)}&since=${revision}`));
    hub.watchSessionStream?.(stream, () => {
      if (source !== stream) return;
      start();
      if (!document.hidden) checkRevision();
    });
    source = stream;
    stream.addEventListener('open', () => {
      if (source !== stream) return;
      window.clearTimeout(errorTimer);
      setStatus('Live updates on', 'connected');
    });
    stream.addEventListener('module', (event) => {
      if (source !== stream) return;
      try { scheduleRefresh(JSON.parse(event.data).revision); }
      catch { scheduleRefresh(Number(event.lastEventId)); }
    });
    stream.addEventListener('error', () => {
      if (source !== stream) return;
      window.clearTimeout(errorTimer);
      errorTimer = window.setTimeout(() => {
        if (source === stream && stream.readyState !== EventSource.OPEN) setStatus('Live reconnecting…', 'reconnecting');
      }, 1200);
    });
  }

  window.ERCHubLive = { refresh: () => renderLatest(true), channel };
  document.addEventListener('close', () => {
    if (queuedForce || pendingRevision > revision) window.setTimeout(() => renderLatest(queuedForce), 0);
  }, true);
  document.addEventListener('erc:live-edit-finished', () => {
    if (queuedForce || pendingRevision > revision) window.setTimeout(() => renderLatest(queuedForce), 0);
  });
  document.addEventListener('visibilitychange', () => {
    if (localMode) return;
    if (document.visibilityState === 'hidden') {
      stop();
      setStatus('Live updates paused', 'connecting');
      return;
    }
    start();
    checkRevision();
  });
  window.addEventListener('popstate', () => renderLatest(true));
  window.addEventListener('beforeunload', stop);
  document.addEventListener('DOMContentLoaded', start, { once: true });
})();

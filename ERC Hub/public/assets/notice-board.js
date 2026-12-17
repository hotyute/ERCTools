(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-notice-board]');
  if (!hub || !root) return;
  const playground = root.dataset.noticePlayground === '1';
  let combinedLayout = false;
  let compactHeaderLayout = false;
  let countdownLayout = false;
  function syncLayoutFlags() {
    combinedLayout = ['combined-v1', 'combined-v2', 'combined-v3', 'columns-v1'].includes(root.dataset.noticeLayout);
    compactHeaderLayout = ['combined-v2', 'combined-v3', 'columns-v1'].includes(root.dataset.noticeLayout);
    countdownLayout = ['combined-v3', 'columns-v1'].includes(root.dataset.noticeLayout);
  }
  syncLayoutFlags();
  const boardPath = playground ? '/admin/playground/notice-board-lab' : '/tools/notice-board';
  const noticeApi = (path, options) => hub.api(
    playground ? path.replace(/^\/api\/notices(?=\/|$)/, '/api/admin/playground/notices') : path,
    options,
  );
  const defaultAudience = root.dataset.defaultAudience === 'none' ? 'none' : 'all';
  const linkPreviewsEnabled = root.dataset.linkPreviews !== '0';
  const attachmentsEnabled = () => root.dataset.attachmentsEnabled !== '0';
  const attachmentMaxMb = () => Math.max(0.5, Math.min(30, Number(root.dataset.attachmentMaxMb) || 5));

  const dialog = document.querySelector('[data-notice-dialog]');
  const form = dialog?.querySelector('[data-notice-form]');
  const readersDialog = document.querySelector('[data-notice-readers-dialog]');
  const readersBody = readersDialog?.querySelector('[data-notice-readers-body]');
  const readersSubtitle = readersDialog?.querySelector('[data-notice-readers-subtitle]');
  const repliesDialog = document.querySelector('[data-notice-replies-dialog]');
  const repliesBody = repliesDialog?.querySelector('[data-notice-replies-body]');
  const repliesSubtitle = repliesDialog?.querySelector('[data-notice-replies-subtitle]');
  const replyComposer = repliesDialog?.querySelector('[data-notice-reply-composer]');
  const replyRestricted = repliesDialog?.querySelector('[data-notice-reply-restricted]');
  const replyForm = repliesDialog?.querySelector('[data-notice-reply-form]');
  const replyCharacters = repliesDialog?.querySelector('[data-notice-reply-characters]');
  const replyLabel = repliesDialog?.querySelector('[data-notice-reply-label]');
  const replyCancelEdit = repliesDialog?.querySelector('[data-notice-reply-cancel-edit]');
  const replySize = replyComposer ? hub.createSizeTransition?.(replyComposer) : null;
  const replyUpdater = hub.createDOMUpdater?.();
  const replyItems = new Map();
  let replyDiscussion = null;
  let editingReplyId = 0;
  let editingReplyOriginal = '';
  let replyNewDraft = '';
  let replyRequestRevision = 0;
  let replySubmitting = false;
  let replyRefreshQueued = false;
  let replyInitialScroll = null;
  const replySeenDelay = 700;
  let replySeenSession = null;
  let replySeenFrame = 0;
  let replySeenTimer = 0;
  const replySeenResize = typeof ResizeObserver === 'function' ? new ResizeObserver(scheduleReplySeen) : null;
  const replyReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const replyPulses = new Map();
  const replyPulseObserver = typeof IntersectionObserver === 'function' ? new IntersectionObserver((entries) => {
    for (const { target, isIntersecting } of entries) {
      if (!replyPulses.has(target)) continue;
      const animation = replyPulses.get(target);
      if (!isIntersecting) {
        animation?.cancel();
        replyPulses.set(target, null);
      } else if (!animation) {
        replyPulses.set(target, target.animate?.([
          { backgroundColor: '#e6f6f0', boxShadow: '0 0 0 0 rgb(13 141 116 / 0%)' },
          { backgroundColor: '#bfe9dc', boxShadow: '0 0 0 2px rgb(13 141 116 / 40%)', offset: .25 },
          { backgroundColor: '#e6f6f0', boxShadow: '0 0 0 5px rgb(13 141 116 / 0%)', offset: .65 },
          { backgroundColor: '#e6f6f0', boxShadow: '0 0 0 0 rgb(13 141 116 / 0%)' },
        ], { id: 'notice-reply-pulse', duration: 1800, iterations: Infinity, easing: 'ease-in-out' }));
      }
    }
  }) : null;
  const authorLinkDialog = document.querySelector('[data-notice-author-link-dialog]');
  const authorLinkForm = authorLinkDialog?.querySelector('[data-notice-author-link-form]');
  const importedAuthorLabel = authorLinkDialog?.querySelector('[data-imported-author-label]');
  const importedAuthorAvatar = authorLinkDialog?.querySelector('.notice-author-link-source .person-avatar');
  const template = root.querySelector('[data-notice-state]');
  let state = { notices: [] };
  try {
    state = JSON.parse(template?.content?.textContent || '{"notices":[]}');
  } catch {
    state = { notices: [] };
  }
  const byId = new Map([...(state.notices || []), ...(state.sticky_notices || [])]
    .map((notice) => [Number(notice.id), notice]));
  const openAttachmentIds = new Set();
  let people = Array.isArray(state.people) ? state.people : [];
  function syncTaxonomyOptions() {
    if (!form || !state.taxonomy) return;
    for (const [select, definitions, key] of [
      [form.elements.category, state.taxonomy.categories, 'name'],
      [form.elements.priority, state.taxonomy.priorities, 'code'],
    ]) {
      if (!select || !Array.isArray(definitions)) continue;
      const chosen = select.value;
      select.replaceChildren(...definitions.map((definition) => {
        const option = document.createElement('option');
        option.value = definition[key];
        option.textContent = definition.name;
        return option;
      }));
      if ([...select.options].some((option) => option.value === chosen)) select.value = chosen;
      hub.colourSelect?.(select, definitions.map((definition) => ({
        value: definition[key], background: definition.background, text: definition.text,
        accent: definition.accent || definition.text,
      })));
    }
  }
  syncTaxonomyOptions();
  let cards = [...root.querySelectorAll('[data-notice-card]')];
  const search = root.querySelector('[data-notice-search]');
  const category = root.querySelector('[data-notice-category]');
  const priority = root.querySelector('[data-notice-priority]');
  const displayPeriod = root.querySelector('[data-notice-display-period]');
  const arrivalId = playground ? null : hub.consumeNotificationArrival('notice');
  const arrivingNotice = arrivalId ? root.querySelector('#notice-' + arrivalId) : null;
  const searchNotice = hub.searchTarget?.();
  const noticeAnchorId = /^#notice-([1-9]\d*)$/.exec(window.location.hash)?.[1];
  const replyParameter = new URLSearchParams(window.location.search).get('reply') || '';
  const linkedReplyId = !playground && noticeAnchorId && /^[1-9]\d*$/.test(replyParameter) ? replyParameter : '';
  const searchNoticeId = ['notices', 'notice_replies'].includes(searchNotice?.source)
    ? Number(noticeAnchorId || (searchNotice.source === 'notices' ? searchNotice.key : 0)) : 0;
  const focusedNoticeId = Number((linkedReplyId && noticeAnchorId) || searchNoticeId || arrivalId || 0);
  if (!playground && (linkedReplyId || ['notices', 'notice_replies'].includes(searchNotice?.source))) {
    if (displayPeriod) displayPeriod.value = 'all'; // A transient search view, not a saved preference change.
  }
  const favouritesFilter = root.querySelector('[data-notice-favourites-filter]');
  const filterEmpty = root.querySelector('[data-notice-filter-empty]');
  const monthInput = root.querySelector('[data-notice-month]');
  const audienceSearch = form?.querySelector('[data-notice-audience-search]');
  const audienceCount = form?.querySelector('[data-notice-audience-count]');
  const audienceFooter = form?.querySelector('[data-notice-audience-footer]');
  const audiencePeople = [...(form?.querySelectorAll('[data-audience-person]') || [])];
  const audienceInputs = audiencePeople.map((row) => row.querySelector('input[type="checkbox"]')).filter(Boolean);
  const stickyPreview = form?.querySelector('[data-sticky-preview]');
  const stickyBackground = form?.elements.namedItem('sticky_background');
  const stickyTextColor = form?.elements.namedItem('sticky_text_color');
  const richEditor = form?.querySelector('[data-notice-rich-editor]');
  const richSurface = form?.querySelector('[data-notice-rich-surface]');
  const bodyInput = form?.querySelector('input[name="body"]');
  const bodyHtmlInput = form?.querySelector('input[name="body_html"]');
  const bodyCount = form?.querySelector('[data-notice-body-count]');
  const attachmentInput = form?.querySelector('[data-notice-attachment-input]');
  const addAttachmentButton = form?.querySelector('[data-notice-add-attachments]');
  const attachmentEditorList = form?.querySelector('[data-notice-attachment-editor-list]');
  const attachmentHint = form?.querySelector('[data-notice-attachment-hint]');
  let existingAttachments = [];
  let pendingAttachments = [];
  let removedAttachmentIds = new Set();
  const blockFormat = form?.querySelector('[data-notice-block-format]');
  const fontSize = form?.querySelector('[data-notice-font-size]');
  const textColour = form?.querySelector('[data-notice-colour]');
  const formatButtons = [...(form?.querySelectorAll('[data-notice-format]') || [])];
  const editorSelection = richSurface ? hub.textFormatting.selection(richSurface) : null;
  if (textColour && editorSelection) hub.textColourInput?.(textColour, {
    selection: editorSelection, onReset: () => runEditorCommand('foreColor'),
  });
  let lastValidEditorHtml = '';
  let editorLimitNotified = false;
  let activeReplyNoticeId = 0;
  const statFilters = {
    pinned: { active: false, label: 'Pinned', description: 'pinned notices', emptyTitle: 'No matching pinned notices',
      matches: (card) => card.classList.contains('pinned') },
    awaiting: { active: false, label: 'Awaiting your tick', description: 'notices awaiting your acknowledgement', emptyTitle: 'No matching notices awaiting your tick',
      matches: (card) => card.classList.contains('unread') },
    yours: { active: false, label: 'Posted by you', description: 'notices posted by you', emptyTitle: 'No matching notices posted by you',
      matches: (card) => Number(byId.get(Number(card.dataset.noticeId))?.author_user_id || 0) === Number(root.dataset.userId || 0) },
  };
  const favouritesFilterKey = `erc:${playground ? 'notice-board-lab' : 'notice-board'}:favourites-only:${root.dataset.userId || 'guest'}`;
  let favouritesOnly = false;
  try { favouritesOnly = window.sessionStorage.getItem(favouritesFilterKey) === '1'; }
  catch { /* The filter still works for this page when storage is unavailable. */ }
  const focusedNotice = focusedNoticeId ? root.querySelector('#notice-' + focusedNoticeId) : null;
  if (focusedNotice?.matches('[data-notice-card]')) {
    if (!focusedNotice.classList.contains('favourite')) favouritesOnly = false;
    if (displayPeriod && !matchesDisplayPeriod(focusedNotice)) displayPeriod.value = 'all';
  }
  if (playground) root.addEventListener('erc:notice-lab-reset', () => {
    favouritesOnly = false;
    try { window.sessionStorage.removeItem(favouritesFilterKey); }
    catch { /* Reset the in-memory filter even if storage is unavailable. */ }
    updateFavouritesFilter();
  });
  const hiddenStickyStorageKey = `erc:${playground ? 'notice-board-lab' : 'notice-board'}:hidden-stickies:${root.dataset.userId || 'guest'}`;
  let hiddenStickyIds = new Set();
  const stickyReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const stickyAnimations = new Set();
  let stickyVisibilityBusy = false;
  let stickyVisibilityRevision = 0;
  try {
    const stored = JSON.parse(window.localStorage.getItem(hiddenStickyStorageKey) || '[]');
    if (Array.isArray(stored)) hiddenStickyIds = new Set(stored.map(String));
  } catch { /* The hide/show controls still work when browser storage is unavailable. */ }
  if (arrivingNotice?.matches('[data-notice-sticky]')) hiddenStickyIds.delete(arrivingNotice.dataset.noticeId);

  function saveHiddenStickies() {
    try { window.localStorage.setItem(hiddenStickyStorageKey, JSON.stringify([...hiddenStickyIds])); }
    catch { /* Keep this session's selection even if storage is unavailable. */ }
  }
  if (playground) root.addEventListener('erc:notice-lab-reset', () => {
    hiddenStickyIds.clear();
    saveHiddenStickies();
  });

  function applyStickyVisibility() {
    const stickies = [...root.querySelectorAll('[data-notice-sticky]')];
    const activeIds = new Set(stickies.map((article) => article.dataset.noticeId));
    let changed = false;
    hiddenStickyIds.forEach((id) => {
      if (!activeIds.has(id)) { hiddenStickyIds.delete(id); changed = true; }
    });
    if (changed) saveHiddenStickies();
    let hiddenCount = 0;
    stickies.forEach((article) => {
      const hidden = hiddenStickyIds.has(article.dataset.noticeId);
      article.hidden = hidden;
      if (hidden) hiddenCount += 1;
    });
    const dock = root.querySelector('[data-notice-sticky-list]')?.closest('.notice-sticky-dock');
    if (dock) dock.hidden = stickies.length === hiddenCount;
    const showAll = root.querySelector('[data-sticky-show-all]');
    if (showAll) {
      showAll.hidden = hiddenCount === 0;
      const count = showAll.querySelector('[data-sticky-hidden-count]');
      if (count) count.textContent = String(hiddenCount);
    }
  }

  function cancelStickyAnimations() {
    stickyAnimations.forEach((animation) => animation.cancel());
    stickyAnimations.clear();
  }

  async function animateStickyVisibility(article, show, delay = 0) {
    if (!article?.isConnected) return;
    if (show) article.hidden = false;
    if (stickyReducedMotion.matches || typeof article.animate !== 'function') {
      article.hidden = !show;
      return;
    }
    const height = article.getBoundingClientRect().height;
    if (!height) {
      article.hidden = !show;
      return;
    }
    const computed = window.getComputedStyle(article);
    const expanded = {
      height: `${height}px`, minHeight: '0px', paddingTop: computed.paddingTop,
      paddingBottom: computed.paddingBottom, opacity: 1, transform: 'translateY(0)', overflow: 'hidden',
    };
    const collapsed = {
      height: '0px', minHeight: '0px', paddingTop: '0px', paddingBottom: '0px',
      opacity: 0, transform: 'translateY(-6px)', overflow: 'hidden',
    };
    let animation;
    try {
      animation = article.animate(show ? [collapsed, expanded] : [expanded, collapsed], {
        duration: 300,
        delay,
        easing: show ? 'cubic-bezier(.2,.75,.2,1)' : 'cubic-bezier(.45,0,.2,1)',
        fill: 'both',
      });
    } catch {
      article.hidden = !show;
      return;
    }
    stickyAnimations.add(animation);
    try {
      await animation.finished;
      if (!show && article.isConnected) article.hidden = true;
    } catch { /* A live update replaced the strip during the animation. */ }
    finally {
      animation.cancel();
      stickyAnimations.delete(animation);
    }
  }

  async function hideStickyWithAnimation(article) {
    if (stickyVisibilityBusy || !article?.dataset.noticeId) return;
    stickyVisibilityBusy = true;
    const revision = ++stickyVisibilityRevision;
    hiddenStickyIds.add(article.dataset.noticeId);
    saveHiddenStickies();
    try {
      await animateStickyVisibility(article, false);
    } finally {
      if (revision === stickyVisibilityRevision) {
        applyStickyVisibility();
        stickyVisibilityBusy = false;
        const next = [...root.querySelectorAll('[data-notice-sticky]:not([hidden])')]
          .find((candidate) => article.compareDocumentPosition(candidate) & Node.DOCUMENT_POSITION_FOLLOWING);
        const focusTarget = next?.querySelector('[data-sticky-collapse]')
          || root.querySelector('[data-sticky-show-all]');
        focusTarget?.focus({ preventScroll: true });
      }
    }
  }

  async function showAllStickiesWithAnimation() {
    if (stickyVisibilityBusy) return;
    stickyVisibilityBusy = true;
    const revision = ++stickyVisibilityRevision;
    const hiddenArticles = [...root.querySelectorAll('[data-notice-sticky][hidden]')];
    hiddenStickyIds.clear();
    saveHiddenStickies();
    const dock = root.querySelector('.notice-sticky-dock');
    if (dock) dock.hidden = false;
    try {
      await Promise.all(hiddenArticles.map((article, index) =>
        animateStickyVisibility(article, true, Math.min(index, 8) * 40)));
    } finally {
      if (revision === stickyVisibilityRevision) {
        applyStickyVisibility();
        stickyVisibilityBusy = false;
        dock?.scrollIntoView({ block: 'start', behavior: stickyReducedMotion.matches ? 'auto' : 'smooth' });
        hiddenArticles[0]?.querySelector('[data-sticky-collapse]')?.focus({ preventScroll: true });
      }
    }
  }

  applyStickyVisibility();

  function element(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  }

  function updateTextSizeControl(surface, control) {
    if (!surface || !control || document.activeElement === control) return;
    const selection = window.getSelection();
    if (!selection?.rangeCount) return;
    const node = selection.getRangeAt(0).startContainer;
    const element = node.nodeType === Node.ELEMENT_NODE ? node : node.parentElement;
    if (!element || !surface.contains(element)) return;
    const pixels = Math.round(Number.parseFloat(window.getComputedStyle(element).fontSize));
    if (Number.isFinite(pixels)) control.value = String(Math.max(12, Math.min(24, pixels)));
  }

  function applyTextSize(surface, control, restoreSelection, afterChange) {
    if (!surface || !control) return;
    const entered = Number.parseInt(control.value, 10);
    const pixels = Math.max(12, Math.min(24, Number.isFinite(entered) ? entered : 14));
    control.value = String(pixels);
    restoreSelection();
    const selection = window.getSelection();
    if (!selection) return;
    const selectedRange = selection.rangeCount ? selection.getRangeAt(0) : null;
    if (selectedRange?.collapsed && surface.textContent.trim()) {
      const wholeMessage = document.createRange();
      wholeMessage.selectNodeContents(surface);
      selection.removeAllRanges();
      selection.addRange(wholeMessage);
    }
    try {
      document.execCommand('styleWithCSS', false, false);
      document.execCommand('fontSize', false, '7');
    } catch {
      hub.toast('Text size unavailable', 'Your browser could not apply this text size.', 'error');
      return;
    }
    let lastSizedSpan = null;
    surface.querySelectorAll('font[size="7"]').forEach((font) => {
      const span = document.createElement('span');
      span.style.fontSize = `${pixels}px`;
      const colour = font.getAttribute('color');
      if (/^#[0-9a-f]{6}$/i.test(colour || '')) span.style.color = colour;
      while (font.firstChild) span.append(font.firstChild);
      font.replaceWith(span);
      lastSizedSpan = span;
    });
    if (lastSizedSpan) {
      const caret = document.createRange();
      caret.selectNodeContents(lastSizedSpan);
      caret.collapse(false);
      selection.removeAllRanges();
      selection.addRange(caret);
    }
    afterChange();
  }

  function timeLeft(expiryTime, now) {
    let seconds = Math.ceil((expiryTime - now) / 1000);
    if (seconds <= 0) return 'Expired';
    const days = Math.floor(seconds / 86400);
    seconds %= 86400;
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remainder = seconds % 60;
    const clock = [hours, minutes, remainder].map((part) => String(part).padStart(2, '0')).join(':');
    return `${days ? `${days}d ` : ''}${clock} left`;
  }

  function refreshNoticePostedTimes() {
    root.querySelectorAll('[data-notice-posted-time]').forEach((time) => {
      if (countdownLayout && time.dataset.noticeExpiresAt) return;
      const hardDate = time.dataset.hardDate || time.textContent.trim();
      const relative = hub.formatRelative(time.dateTime);
      time.textContent = relative ? `${hardDate} (${relative})` : hardDate;
    });
  }

  const expiryRefreshes = new Set();
  function refreshExpiryCountdowns() {
    const now = Date.now();
    let newlyExpired = false;
    root.querySelectorAll('[data-notice-expires-at]').forEach((target) => {
      const expiryTime = Date.parse(target.dataset.noticeExpiresAt);
      if (!Number.isFinite(expiryTime)) return;
      const remaining = timeLeft(expiryTime, now);
      const hardDate = target.dataset.hardDate;
      const label = hardDate ? `${hardDate} (${remaining})` : remaining;
      if (target.textContent !== label) target.textContent = label;
      if (expiryTime <= now) {
        const card = target.closest('[data-notice-card]');
        if (card && !card.classList.contains('expired')) {
          card.classList.add('expired');
          const key = `${card.dataset.noticeId}:${target.dataset.noticeExpiresAt}`;
          if (!expiryRefreshes.has(key)) {
            expiryRefreshes.add(key);
            newlyExpired = true;
          }
        }
      }
    });
    if (newlyExpired) window.ERCHubLive?.refresh();
  }

  refreshNoticePostedTimes();
  refreshExpiryCountdowns();
  window.setInterval(refreshNoticePostedTimes, 60000);
  window.setInterval(refreshExpiryCountdowns, 1000);

  const linkPreviews = window.ERCHubLinkPreviews.create({ warm: true });
  const composingIndicator = root.querySelector('[data-notice-composing]');
  const composingLabel = composingIndicator?.querySelector('[data-notice-composing-label]');
  const composingDots = [...(composingIndicator?.querySelectorAll('.notice-composing-dots i') || [])];
  const composingReducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');
  let composingActive = false;
  let composingIdleTimer = 0;
  let composingHeartbeatTimer = 0;
  let composingIndicatorAnimation = null;
  let composingDotAnimations = [];
  let composingNamesKey = '';

  function publishComposing(active) {
    if (playground) return;
    hub.api('/api/notices/composing', { method: 'POST', body: { active } }).catch(() => {
      // Presence is best-effort and expires automatically if the browser leaves.
    });
  }

  function stopLocalComposing() {
    window.clearTimeout(composingIdleTimer);
    window.clearInterval(composingHeartbeatTimer);
    composingIdleTimer = 0;
    composingHeartbeatTimer = 0;
    if (composingActive) publishComposing(false);
    composingActive = false;
  }

  function updateLocalComposing() {
    if (playground || !dialog?.open || form?.elements.notice_id?.value || document.visibilityState !== 'visible') return;
    window.clearTimeout(composingIdleTimer);
    if (!composingActive) {
      composingActive = true;
      publishComposing(true);
      composingHeartbeatTimer = window.setInterval(() => {
        if (composingActive && document.visibilityState === 'visible') publishComposing(true);
      }, 4000);
    }
    composingIdleTimer = window.setTimeout(stopLocalComposing, 4500);
  }

  function renderComposingUsers(users) {
    if (!composingIndicator || !composingLabel) return;
    const names = (Array.isArray(users) ? users : []).map((user) => String(user.name || '').trim()).filter(Boolean);
    const key = names.join('\u0000');
    if (key === composingNamesKey && composingIndicator.hidden === (names.length === 0)) return;
    composingNamesKey = key;
    composingIndicatorAnimation?.cancel();
    if (names.length === 0) {
      composingDotAnimations.forEach((animation) => animation.cancel());
      composingDotAnimations = [];
      if (composingIndicator.hidden) return;
      if (composingReducedMotion?.matches || !composingIndicator.animate) {
        composingIndicator.hidden = true;
      } else {
        const animation = composingIndicator.animate([
          { opacity: 1, transform: 'translateY(0)', maxHeight: '52px' },
          { opacity: 0, transform: 'translateY(-5px)', maxHeight: '0px' },
        ], { duration: 190, easing: 'ease-in', fill: 'forwards' });
        composingIndicatorAnimation = animation;
        animation.finished.catch(() => {}).finally(() => {
          if (composingIndicatorAnimation === animation && composingNamesKey === '') {
            composingIndicator.hidden = true;
            composingIndicatorAnimation = null;
          }
        });
      }
      return;
    }
    composingLabel.textContent = names.length === 1 ? `${names[0]} is writing a notice`
      : names.length === 2 ? `${names[0]} and ${names[1]} are writing notices`
        : `${names[0]}, ${names[1]} and ${names.length - 2} others are writing notices`;
    const wasHidden = composingIndicator.hidden;
    composingIndicator.hidden = false;
    if (wasHidden && !composingReducedMotion?.matches && composingIndicator.animate) {
      composingIndicatorAnimation = composingIndicator.animate([
        { opacity: 0, transform: 'translateY(-5px)', maxHeight: '0px' },
        { opacity: 1, transform: 'translateY(0)', maxHeight: '52px' },
      ], { duration: 260, easing: 'cubic-bezier(.2,.75,.25,1)' });
    }
    if (!composingDotAnimations.length && !composingReducedMotion?.matches) {
      composingDotAnimations = composingDots.map((dot, index) => dot.animate([
        { opacity: .35, transform: 'translateY(0) scale(.78)' },
        { opacity: 1, transform: 'translateY(-4px) scale(1)' },
        { opacity: .35, transform: 'translateY(0) scale(.78)' },
      ], { duration: 920, delay: index * 130, iterations: Infinity, easing: 'ease-in-out' }));
    }
  }

  async function refreshComposingUsers() {
    if (playground || !composingIndicator || document.visibilityState !== 'visible') return;
    try {
      const response = await hub.api('/api/notices/composing');
      renderComposingUsers(response.data || []);
    } catch { renderComposingUsers([]); }
  }

  if (!playground && composingIndicator) {
    refreshComposingUsers();
    window.setInterval(refreshComposingUsers, 3000);
    form?.addEventListener('input', (event) => {
      if (event.target === form.elements.title || richSurface?.contains(event.target)) updateLocalComposing();
    });
    dialog?.addEventListener('close', stopLocalComposing);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState !== 'visible') stopLocalComposing();
      else refreshComposingUsers();
    });
    window.addEventListener('pagehide', stopLocalComposing);
  }

  function prepareNoticeLinks(scope = root) {
    scope.querySelectorAll('.notice-rich-content').forEach((surface) => {
      window.ERCHubLinkPreviews.linkifyRichSurface(surface, 'notice-auto-link');
      let mediaHost = surface.nextElementSibling?.matches('.notice-link-previews') ? surface.nextElementSibling : null;
      const mediaLinks = linkPreviewsEnabled && surface.classList.contains('notice-copy')
        ? [...surface.querySelectorAll('a[href]')].filter((link) => window.ERCHubLinkPreviews.mediaDescriptor(link.href)).slice(0, 3) : [];
      const mediaKey = JSON.stringify(mediaLinks.map((link) => link.href));
      const unchangedMedia = mediaHost?.dataset.mediaLinks === mediaKey;
      if (mediaHost && !unchangedMedia) { mediaHost.remove(); mediaHost = null; }
      let mediaCount = 0;
      surface.querySelectorAll('a[href]').forEach((link) => {
        try {
          if (!['http:', 'https:'].includes(new URL(link.href).protocol)) return;
          link.target = '_blank';
          link.rel = 'noopener noreferrer';
          if (!linkPreviewsEnabled) return;
          if (surface.classList.contains('notice-copy') && mediaCount < 3 && window.ERCHubLinkPreviews.mediaDescriptor(link.href)) {
            if (!mediaHost) {
              mediaHost = element('div', 'notice-link-previews');
              mediaHost.dataset.liveRuntime = '1';
              mediaHost.dataset.mediaLinks = mediaKey;
              surface.after(mediaHost);
            }
            if (!unchangedMedia) linkPreviews.inline(mediaHost, link);
            mediaCount += 1;
          } else linkPreviews.bind(link);
        } catch { /* Ignore malformed links in historical notices. */ }
      });
    });
  }
  prepareNoticeLinks();

  root.addEventListener('erc:live-rendered', () => {
    syncAttachmentControls();
    syncLayoutFlags();
    stickyVisibilityRevision += 1;
    stickyVisibilityBusy = false;
    cancelStickyAnimations();
    try {
      state = JSON.parse(root.querySelector('[data-notice-state]')?.content?.textContent || '{}');
      byId.clear();
      [...(state.notices || []), ...(state.sticky_notices || [])]
        .forEach((notice) => byId.set(Number(notice.id), notice));
      // An open discussion can update its buttons before the board is refreshed.
      root.querySelectorAll('[data-notice-replies]').forEach((summary) => {
        const notice = byId.get(Number(summary.dataset.noticeReplies));
        if (notice) renderReplySummary(summary, notice.reply_count, notice.unread_reply_count);
      });
      people = Array.isArray(state.people) ? state.people : [];
      syncTaxonomyOptions();
    } catch { /* The rendered board still works without its optional state cache. */ }
    cards = [...root.querySelectorAll('[data-notice-card]:not([data-live-exiting])')];
    root.querySelectorAll('[data-notice-attachments]').forEach((section) => {
      const id = Number(section.closest('[data-notice-card]')?.dataset.noticeId || 0);
      if (!openAttachmentIds.has(id)) return;
      const panel = section.querySelector('[data-notice-attachment-panel]');
      const trigger = section.querySelector('[data-notice-attachments-toggle]');
      if (panel && trigger) { panel.hidden = false; trigger.setAttribute('aria-expanded', 'true'); }
    });
    prepareNoticeLinks();
    refreshComposingUsers();
    applyStickyVisibility();
    refreshNoticePostedTimes();
    refreshExpiryCountdowns();
    updateStatFilters();
    updateFavouritesFilter();
    filterNotices();
    syncReplyPulses();
    refreshOpenReplies();
  });
  root.addEventListener('erc:live-revision', refreshOpenReplies);

  monthInput?.addEventListener('change', () => {
    if (!/^\d{4}-\d{2}$/.test(monthInput.value)) return;
    window.location.assign(hub.url(`${boardPath}?month=${encodeURIComponent(monthInput.value)}`));
  });

  function matchesDisplayPeriod(card, chosenPeriod = displayPeriod?.value || state.display_period || 'week') {
    return String(card.dataset.displayPeriods || 'all').split(/\s+/).includes(chosenPeriod);
  }

  function updatePeriodStats() {
    const chosenPeriod = displayPeriod?.value || state.display_period || 'week';
    const counters = { active: 0, pinned: 0, unread: 0, yours: 0 };
    cards.forEach((card) => {
      if (!matchesDisplayPeriod(card, chosenPeriod)) return;
      const notice = byId.get(Number(card.dataset.noticeId));
      counters.active += 1;
      counters.pinned += card.classList.contains('pinned') ? 1 : 0;
      counters.unread += card.classList.contains('unread') ? 1 : 0;
      counters.yours += Number(notice?.author_user_id || 0) === Number(root.dataset.userId || 0) ? 1 : 0;
    });
    Object.entries(counters).forEach(([name, value]) => {
      const counter = root.querySelector(`[data-notice-stat="${name}"]`);
      if (counter) counter.textContent = String(value);
    });
    const label = root.querySelector('[data-notice-stat-period]');
    const selected = displayPeriod?.selectedOptions?.[0];
    if (label && selected) label.textContent = selected.dataset.statLabel || selected.textContent.trim();
  }

  function filterNotices({ animate = false } = {}) {
    const query = (search?.value || '').trim().toLowerCase();
    const chosenCategory = category?.value || '';
    const chosenPriority = priority?.value || '';
    const activeStatFilters = Object.values(statFilters).filter((filter) => filter.active);
    const previousRects = animate && !stickyReducedMotion.matches
      ? new Map(cards.filter((card) => !card.hidden).map((card) => [card, card.getBoundingClientRect()])) : null;
    let visible = 0;
    cards.forEach((card) => {
      const matches = (!query || (card.dataset.search || '').includes(query))
        && (!chosenCategory || card.dataset.category === chosenCategory)
        && (!chosenPriority || card.dataset.priority === chosenPriority)
        && activeStatFilters.every((filter) => filter.matches(card))
        && (!favouritesOnly || card.classList.contains('favourite'))
        && !(root.classList.contains('notice-view-classic') && card.classList.contains('expired')
          && Number(card.dataset.noticeId) !== focusedNoticeId)
        && matchesDisplayPeriod(card);
      card.hidden = !matches;
      if (matches) visible += 1;
    });
    if (previousRects) cards.filter((card) => !card.hidden).forEach((card) => {
      const previous = previousRects.get(card);
      const current = card.getBoundingClientRect();
      const offset = previous ? previous.top - current.top : 6;
      if (previous && Math.abs(offset) < 1) return;
      card.animate([
        { opacity: previous ? 1 : 0, transform: `translateY(${offset}px)` },
        { opacity: 1, transform: 'translateY(0)' },
      ], { duration: 200, easing: 'cubic-bezier(.22, 1, .36, 1)' });
    });
    if (filterEmpty) {
      filterEmpty.hidden = visible !== 0 || cards.length === 0;
      const emptyTitle = filterEmpty.querySelector('[data-notice-filter-empty-title]');
      const emptyCopy = filterEmpty.querySelector('[data-notice-filter-empty-copy]');
      if (emptyTitle) emptyTitle.textContent = favouritesOnly ? 'No matching favourites in this month'
        : activeStatFilters.length === 1 ? activeStatFilters[0].emptyTitle
        : activeStatFilters.length > 1 ? 'No notices match these filters'
        : root.classList.contains('notice-view-classic') && !query && !chosenCategory && !chosenPriority
          ? 'No active notices in Classic view' : 'No matching notices';
      if (emptyCopy) emptyCopy.textContent = favouritesOnly ? 'Star a notice to keep it here, or switch off Favourites to see the full board.'
        : activeStatFilters.length ? 'Change the search or filters, or click an active summary again to remove its filter.' : 'Try changing the search or filters.';
    }
    updatePeriodStats();
  }

  function updateStatFilters() {
    root.querySelectorAll('[data-notice-stat-filter]').forEach((button) => {
      const filter = statFilters[button.dataset.noticeStatFilter];
      if (!filter) return;
      const description = filter.active ? `Remove the ${filter.label} filter` : `Show only ${filter.description}`;
      button.setAttribute('aria-pressed', String(filter.active));
      button.setAttribute('aria-label', description);
      button.title = description;
    });
  }

  function updateFavouritesFilter() {
    if (!favouritesFilter) return;
    favouritesFilter.setAttribute('aria-pressed', String(favouritesOnly));
    favouritesFilter.title = favouritesOnly ? 'Show all notices in this month' : 'Show your favourite notices in this month';
    const icon = favouritesFilter.querySelector('span');
    icon?.replaceChildren(hub.icon(favouritesOnly ? 'star-fill' : 'star'));
  }

  search?.addEventListener('input', filterNotices);
  category?.addEventListener('change', filterNotices);
  priority?.addEventListener('change', filterNotices);
  favouritesFilter?.addEventListener('click', () => {
    favouritesOnly = !favouritesOnly;
    try { window.sessionStorage.setItem(favouritesFilterKey, favouritesOnly ? '1' : '0'); }
    catch { /* Keep this page's selection in memory. */ }
    updateFavouritesFilter();
    filterNotices();
  });
  displayPeriod?.addEventListener('change', async () => {
    const previous = String(state.display_period || 'week');
    const selected = displayPeriod.value;
    filterNotices();
    if (selected === previous) return;
    displayPeriod.disabled = true;
    try {
      const response = await noticeApi('/api/notices/preferences', {
        method: 'POST',
        body: { display_period: selected },
      });
      state.display_period = String(response.data?.display_period || selected);
    } catch (error) {
      displayPeriod.value = previous;
      filterNotices();
      hub.toast('Display period not saved', error.message, 'error', 5000);
    } finally {
      displayPeriod.disabled = false;
    }
  });

  updateStatFilters();
  updateFavouritesFilter();
  filterNotices();
  syncReplyPulses();
  replyReducedMotion.addEventListener('change', syncReplyPulses);
  root.addEventListener('erc:notice-view-changed', filterNotices);

  function chosenAudienceIds() {
    return audienceInputs.filter((input) => input.checked).map((input) => Number(input.value));
  }

  function updateAudienceUi() {
    audiencePeople.forEach((row) => {
      row.classList.toggle('selected', Boolean(row.querySelector('input[type="checkbox"]')?.checked));
    });
    const selected = chosenAudienceIds().length;
    const label = selected === 0
      ? 'No receipt required'
      : `${selected} ${selected === 1 ? 'person' : 'people'} required`;
    if (audienceCount) audienceCount.textContent = label;
    if (audienceFooter) audienceFooter.textContent = label;
  }

  function setAudience(requiredIds = null) {
    const allIds = people.map((person) => Number(person.id));
    const supplied = Array.isArray(requiredIds)
      ? requiredIds.map(Number)
      : (defaultAudience === 'none' ? [] : allIds);
    const selected = new Set(supplied);
    audienceInputs.forEach((input) => { input.checked = selected.has(Number(input.value)); });
    if (audienceSearch) audienceSearch.value = '';
    audiencePeople.forEach((row) => { row.hidden = false; });
    form?.querySelector('[data-notice-audience-empty]')?.toggleAttribute('hidden', true);
    updateAudienceUi();
  }

  audienceInputs.forEach((input) => input.addEventListener('change', updateAudienceUi));
  form?.querySelector('[data-notice-audience-all]')?.addEventListener('click', () => {
    audienceInputs.forEach((input) => { input.checked = true; });
    updateAudienceUi();
  });
  form?.querySelector('[data-notice-audience-clear]')?.addEventListener('click', () => {
    audienceInputs.forEach((input) => { input.checked = false; });
    updateAudienceUi();
  });
  audienceSearch?.addEventListener('input', () => {
    const query = audienceSearch.value.trim().toLowerCase();
    let visible = 0;
    audiencePeople.forEach((row) => {
      const matches = !query || (row.dataset.search || '').includes(query);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    form?.querySelector('[data-notice-audience-empty]')?.toggleAttribute('hidden', visible !== 0);
  });

  function updateStickyPreview() {
    if (!stickyPreview) return;
    stickyPreview.style.setProperty('--sticky-bg', stickyBackground?.value || '#fff4a3');
    stickyPreview.style.setProperty('--sticky-fg', stickyTextColor?.value || '#172b3d');
    const previewText = editorText();
    stickyPreview.textContent = previewText
      ? `${previewText.slice(0, 240)}${previewText.length > 240 ? '…' : ''}`
      : 'Sticky notice preview';
  }

  function setEditorKind(kind) {
    if (!form || !dialog) return;
    const sticky = kind === 'sticky';
    dialog.dataset.noticeKind = sticky ? 'sticky' : 'standard';
    form.querySelectorAll('[data-standard-only]').forEach((field) => { field.hidden = sticky; });
    form.querySelectorAll('[data-sticky-only]').forEach((field) => { field.hidden = !sticky; });
    const picker = form.querySelector('[data-notice-kind-picker]');
    const editing = Boolean(form.elements.notice_id.value);
    if (picker) picker.hidden = editing;
    dialog.querySelector('[data-notice-kicker]').textContent = editing
      ? (sticky ? 'EDIT STICKY NOTICE' : 'EDIT ANNOUNCEMENT')
      : (sticky ? 'NEW STICKY NOTICE' : 'NEW ANNOUNCEMENT');
    dialog.querySelector('[data-notice-title]').textContent = editing
      ? (sticky ? 'Update sticky notice' : 'Update this notice')
      : (sticky ? 'Post a sticky notice' : 'Post a workplace notice');
    dialog.querySelector('[data-notice-submit]').textContent = editing
      ? 'Save changes' : (sticky ? 'Post sticky notice' : 'Publish notice');
    const description = dialog.querySelector('[data-notice-dialog-description]');
    if (description) description.textContent = sticky
      ? (playground ? 'Try a coloured strip. Only your practice board will change.' : 'A slim coloured message that stays in view as the board scrolls.')
      : (playground ? 'Test who would need to acknowledge it. Nobody will be notified.' : 'Choose who must acknowledge it, or leave the audience empty.');
    const bodyLabel = form.querySelector('[data-notice-body-label]');
    if (bodyLabel) bodyLabel.textContent = sticky ? 'Sticky message' : 'Announcement';
    if (sticky) {
      if (audienceFooter) audienceFooter.textContent = 'No read receipts';
    } else {
      updateAudienceUi();
    }
    updateStickyPreview();
  }

  form?.querySelectorAll('input[name="kind"]').forEach((input) => {
    input.addEventListener('change', () => { if (input.checked) setEditorKind(input.value); });
  });
  stickyBackground?.addEventListener('input', updateStickyPreview);
  stickyTextColor?.addEventListener('input', updateStickyPreview);

  function editorText() {
    return String(richSurface?.innerText || '')
      .replace(/\u00a0/g, ' ')
      .replace(/\r\n?/g, '\n')
      .trim();
  }

  function moveEditorCaretToEnd() {
    editorSelection?.end();
  }

  function rememberEditorSelection() {
    editorSelection?.remember();
  }

  function restoreEditorSelection() {
    editorSelection?.restore();
  }

  function updateFormatButtonStates() {
    formatButtons.forEach((button) => {
      let active = false;
      const command = button.dataset.noticeFormat;
      try {
        active = document.queryCommandState(command);
      } catch {
        active = false;
      }
      if (!active && command === 'bold' && richSurface) {
        const selection = window.getSelection();
        const selectionNode = selection?.rangeCount
          ? selection.getRangeAt(0).startContainer
          : richSurface;
        const selectionElement = selectionNode?.nodeType === Node.ELEMENT_NODE
          ? selectionNode
          : selectionNode?.parentElement;
        const styleTarget = selectionElement && richSurface.contains(selectionElement)
          ? selectionElement
          : richSurface;
        const computedWeight = Number.parseInt(window.getComputedStyle(styleTarget).fontWeight, 10);
        active = Number.isFinite(computedWeight) && computedWeight >= 600;
      }
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', String(active));
    });
    updateTextSizeControl(richSurface, fontSize);
  }

  function syncRichEditor(enforceLimit = true) {
    if (!richSurface || !bodyInput || !bodyHtmlInput) return '';
    let text = editorText();
    if (enforceLimit && text.length > 5000) {
      richSurface.innerHTML = lastValidEditorHtml;
      moveEditorCaretToEnd();
      text = editorText();
      if (!editorLimitNotified) {
        hub.toast('Announcement is too long', 'Notices can contain up to 5,000 characters.', 'error', 4500);
        editorLimitNotified = true;
      }
    } else {
      lastValidEditorHtml = text === '' ? '' : richSurface.innerHTML;
      if (text.length < 5000) editorLimitNotified = false;
    }
    bodyInput.value = text;
    bodyHtmlInput.value = text === '' ? '' : richSurface.innerHTML;
    richSurface.dataset.empty = String(text === '');
    if (bodyCount) {
      bodyCount.textContent = String(text.length);
      bodyCount.closest('.notice-rich-field-head')?.classList.toggle('near-limit', text.length >= 4500);
    }
    updateStickyPreview();
    return text;
  }

  function setRichEditorContent(notice = null) {
    if (!richSurface) return;
    const html = String(notice?.body_html || '').trim();
    richSurface.replaceChildren();
    if (html) {
      richSurface.innerHTML = html;
    } else if (notice?.body) {
      const paragraphs = String(notice.body).split(/\n{2,}/);
      paragraphs.forEach((copy) => {
        const paragraph = document.createElement('p');
        paragraph.textContent = copy;
        richSurface.append(paragraph);
      });
    }
    editorSelection?.clear();
    if (fontSize) fontSize.value = String(Math.max(12, Math.min(24, Number.parseInt(root.style.getPropertyValue('--notice-body-font-size'), 10) || 15)));
    lastValidEditorHtml = richSurface.innerHTML;
    syncRichEditor(false);
    updateFormatButtonStates();
  }

  function runEditorCommand(command, value = null) {
    if (!richSurface) return;
    try {
      editorSelection.command(command, value);
    } catch {
      hub.toast('Formatting unavailable', 'That formatting action is not supported by this browser.', 'error');
      return;
    }
    rememberEditorSelection();
    syncRichEditor();
    updateFormatButtonStates();
  }

  richEditor?.querySelectorAll('button').forEach((button) => {
    button.addEventListener('mousedown', (event) => {
      event.preventDefault();
      rememberEditorSelection();
    });
  });
  richSurface?.addEventListener('focus', () => {
    try {
      document.execCommand('defaultParagraphSeparator', false, 'p');
      document.execCommand('styleWithCSS', false, false);
    } catch { /* Browser defaults remain usable. */ }
  });
  richSurface?.addEventListener('input', () => {
    syncRichEditor();
    rememberEditorSelection();
    updateFormatButtonStates();
  });
  richSurface?.addEventListener('keyup', () => {
    rememberEditorSelection();
    updateFormatButtonStates();
  });
  richSurface?.addEventListener('mouseup', () => {
    rememberEditorSelection();
    updateFormatButtonStates();
  });
  richSurface?.addEventListener('paste', (event) => {
    const plainText = event.clipboardData?.getData('text/plain');
    if (plainText === undefined) return;
    event.preventDefault();
    restoreEditorSelection();
    document.execCommand('insertText', false, plainText);
    syncRichEditor();
  });
  formatButtons.forEach((button) => button.addEventListener('click', () => {
    runEditorCommand(button.dataset.noticeFormat);
  }));
  blockFormat?.addEventListener('mousedown', rememberEditorSelection);
  blockFormat?.addEventListener('change', () => {
    runEditorCommand('formatBlock', `<${blockFormat.value}>`);
    blockFormat.value = 'p';
  });
  fontSize?.addEventListener('mousedown', rememberEditorSelection);
  fontSize?.addEventListener('change', () => {
    applyTextSize(richSurface, fontSize, restoreEditorSelection, () => {
      rememberEditorSelection();
      syncRichEditor();
      updateFormatButtonStates();
    });
  });
  textColour?.addEventListener('mousedown', rememberEditorSelection);
  textColour?.addEventListener('input', () => runEditorCommand('foreColor', textColour.value));
  form?.querySelector('[data-notice-link]')?.addEventListener('click', () => {
    restoreEditorSelection();
    const selectedText = window.getSelection()?.toString().trim() || '';
    if (!selectedText) {
      hub.toast('Select some text first', 'Highlight the words you want to turn into a link.', 'error', 4000);
      return;
    }
    const entered = window.prompt('Link address', 'https://');
    if (entered === null) return;
    let href = entered.trim();
    if (href && !/^(https?:\/\/|mailto:)/i.test(href)) href = `https://${href}`;
    if (!/^(https?:\/\/|mailto:)[^\s]+$/i.test(href)) {
      hub.toast('Link not added', 'Enter a valid web or email address.', 'error', 4000);
      return;
    }
    runEditorCommand('createLink', href);
  });
  form?.querySelector('[data-notice-clear-format]')?.addEventListener('click', () => {
    runEditorCommand('removeFormat');
    runEditorCommand('unlink');
  });
  document.addEventListener('selectionchange', () => {
    const selection = window.getSelection();
    if (!selection?.rangeCount || !richSurface) return;
    const node = selection.getRangeAt(0).commonAncestorContainer;
    if (richSurface.contains(node.nodeType === Node.ELEMENT_NODE ? node : node.parentElement)) {
      rememberEditorSelection();
      updateFormatButtonStates();
    }
  });

  function openEditor(notice = null, requestedKind = 'standard') {
    if (!dialog || !form) return;
    stopLocalComposing();
    clearPendingAttachments();
    form.reset();
    form.elements.notice_id.value = notice?.id || '';
    const kind = notice?.kind === 'sticky' || (!notice && requestedKind === 'sticky') ? 'sticky' : 'standard';
    form.elements.namedItem('kind').value = kind;
    form.elements.title.value = notice?.title || '';
    setRichEditorContent(notice);
    form.elements.category.value = notice?.category || form.elements.category.options[0]?.value || '';
    form.elements.priority.value = notice?.priority || 'normal';
    hub.colourSelect?.(form.elements.category);
    hub.colourSelect?.(form.elements.priority);
    form.elements.expires_on.value = notice?.expires_on || '';
    form.elements.expires_time.value = notice?.expires_time || '';
    form.elements.expires_time.disabled = !form.elements.expires_on.value;
    if (form.elements.pinned) form.elements.pinned.checked = Boolean(notice?.pinned);
    if (stickyBackground) stickyBackground.value = notice?.sticky_background || '#fff4a3';
    if (stickyTextColor) stickyTextColor.value = notice?.sticky_text_color || '#172b3d';
    setAudience(kind === 'sticky' ? [] : (notice?.required_user_ids ?? null));
    existingAttachments = Array.isArray(notice?.attachments) ? notice.attachments : [];
    removedAttachmentIds = new Set();
    renderAttachmentEditor();
    setEditorKind(kind);
    hub.showDialog(dialog);
    window.setTimeout(() => (kind === 'sticky' ? richSurface : form.elements.title)?.focus(), 50);
  }

  root.querySelectorAll('[data-new-notice]').forEach((button) => button.addEventListener('click', () => openEditor()));
  root.querySelectorAll('[data-new-sticky-notice]').forEach((button) => button.addEventListener('click', () => openEditor(null, 'sticky')));
  form?.elements.expires_on?.addEventListener('change', () => {
    const hasDate = Boolean(form.elements.expires_on.value);
    form.elements.expires_time.disabled = !hasDate;
    if (!hasDate) form.elements.expires_time.value = '';
  });
  dialog?.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(dialog)));
  dialog?.addEventListener('close', clearPendingAttachments);

  function syncAttachmentControls() {
    const enabled = attachmentsEnabled();
    if (addAttachmentButton) addAttachmentButton.hidden = !enabled;
    if (attachmentInput) attachmentInput.disabled = !enabled;
    if (attachmentHint) attachmentHint.textContent = enabled
      ? `Select multiple files at once · Up to 5 photos, audio, videos or files · ${attachmentMaxMb()} MB each · 30 MB total · removed after ${root.dataset.attachmentExpiryHours || '720'} hours`
      : 'New attachments are currently disabled. Existing files can still be removed.';
    if (!enabled) clearPendingAttachments();
  }
  syncAttachmentControls();

  function clearPendingAttachments() {
    pendingAttachments.forEach((entry) => { if (entry.previewUrl) URL.revokeObjectURL(entry.previewUrl); });
    pendingAttachments = [];
    if (attachmentInput) attachmentInput.value = '';
  }

  function renderAttachmentEditor() {
    if (!attachmentEditorList) return;
    attachmentEditorList.replaceChildren();
    existingAttachments.forEach((attachment) => {
      const row = document.createElement('div');
      row.className = 'notice-attachment-edit-row';
      if (removedAttachmentIds.has(Number(attachment.id))) row.classList.add('is-removed');
      const name = document.createElement('span');
      const attachmentIcon = { audio: 'music-notes', video: 'film-strip', photo: 'image' };
      name.append(hub.icon(attachmentIcon[attachment.kind] || 'file-text'), ` ${attachment.name}`);
      name.title = attachment.name;
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = removedAttachmentIds.has(Number(attachment.id)) ? 'Undo' : 'Remove';
      button.addEventListener('click', () => {
        const id = Number(attachment.id);
        if (removedAttachmentIds.has(id)) removedAttachmentIds.delete(id);
        else removedAttachmentIds.add(id);
        renderAttachmentEditor();
      });
      row.append(name, button);
      attachmentEditorList.append(row);
    });
    pendingAttachments.forEach((entry) => {
      const row = document.createElement('div');
      row.className = 'notice-attachment-edit-row';
      if (entry.previewUrl && entry.file.type.startsWith('image/')) {
        const image = document.createElement('img');
        image.src = entry.previewUrl;
        image.alt = '';
        row.append(image);
      }
      const name = document.createElement('span');
      const attachmentIcon = { audio: 'music-notes', video: 'film-strip', image: 'image' };
      name.append(hub.icon(attachmentIcon[entry.file.type.split('/')[0]] || 'file-text'), ` ${entry.file.name}`);
      name.title = entry.file.name;
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = 'Remove';
      button.addEventListener('click', () => {
        if (entry.previewUrl) URL.revokeObjectURL(entry.previewUrl);
        pendingAttachments = pendingAttachments.filter((item) => item !== entry);
        renderAttachmentEditor();
      });
      row.append(name, button);
      attachmentEditorList.append(row);
    });
  }

  attachmentInput?.addEventListener('change', () => {
    const chosen = [...(attachmentInput.files || [])];
    if (!attachmentsEnabled()) {
      hub.toast('Attachments disabled', 'An Administrator has disabled Notice Board attachments.', 'error', 4500);
      attachmentInput.value = '';
      return;
    }
    if (chosen.some((file) => file.size > Math.round(attachmentMaxMb() * 1024 * 1024))) {
      hub.toast('File is too large', `Notice Board attachments can be no larger than ${attachmentMaxMb()} MB each.`, 'error', 4500);
      attachmentInput.value = '';
      return;
    }
    const kept = existingAttachments.filter((item) => !removedAttachmentIds.has(Number(item.id)));
    const size = kept.reduce((sum, item) => sum + Number(item.byte_size || 0), 0)
      + pendingAttachments.reduce((sum, item) => sum + item.file.size, 0)
      + chosen.reduce((sum, file) => sum + file.size, 0);
    if (kept.length + pendingAttachments.length + chosen.length > 5 || size > 30 * 1024 * 1024) {
      hub.toast('Too many attachments', 'Use up to 5 attachments totalling no more than 30 MB.', 'error', 4500);
      attachmentInput.value = '';
      return;
    }
    chosen.forEach((file) => pendingAttachments.push({
      file,
      previewUrl: file.type.startsWith('image/') ? URL.createObjectURL(file) : '',
    }));
    attachmentInput.value = '';
    renderAttachmentEditor();
  });
  addAttachmentButton?.addEventListener('click', () => attachmentInput?.click());

  function openAuthorLink(button) {
    if (!authorLinkDialog || !authorLinkForm) return;
    authorLinkForm.reset();
    authorLinkForm.elements.legacy_author_id.value = button.dataset.linkNoticeAuthor || '';
    const importedName = String(button.dataset.importedAuthorName || 'Unidentified spreadsheet author').trim();
    if (importedAuthorLabel) importedAuthorLabel.textContent = importedName;
    if (importedAuthorAvatar) {
      importedAuthorAvatar.textContent = String(button.querySelector('.person-avatar')?.textContent || '?').trim() || '?';
    }
    hub.showDialog(authorLinkDialog);
    window.setTimeout(() => authorLinkForm.elements.user_id?.focus(), 50);
  }

  authorLinkDialog?.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => {
    hub.closeDialog(authorLinkDialog);
  }));

  authorLinkForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const legacyAuthorId = Number(authorLinkForm.elements.legacy_author_id.value || 0);
    const userId = Number(authorLinkForm.elements.user_id.value || 0);
    if (legacyAuthorId < 1 || userId < 1) {
      hub.toast('Choose a Hub account', 'Select the person who wrote these imported notices.', 'error', 4500);
      authorLinkForm.elements.user_id?.focus();
      return;
    }
    const submit = authorLinkForm.querySelector('[type="submit"]');
    submit.disabled = true;
    stopLocalComposing();
    try {
      const response = await noticeApi(`/api/notices/imported-authors/${legacyAuthorId}/link`, {
        method: 'POST',
        body: { user_id: userId },
      });
      const count = Number(response.data?.notice_count || 0);
      const displayName = response.data?.display_name || 'the selected account';
      hub.closeDialog(authorLinkDialog);
      hub.toast(
        'Imported author linked',
        `${count} ${count === 1 ? 'notice now shows' : 'notices now show'} ${displayName}.`,
      );
      window.ERCHubLive?.refresh();
    } catch (error) {
      submit.disabled = false;
      hub.toast('Author not linked', error.message, 'error', 5000);
    }
  });

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const body = syncRichEditor();
    if (!body) {
      hub.toast('Write the announcement', 'Add the notice text before publishing.', 'error', 4500);
      richSurface?.focus();
      richEditor?.scrollIntoView({ block: 'center', behavior: 'smooth' });
      return;
    }
    const submit = form.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(form).entries());
    const noticeId = Number(values.notice_id || 0);
    const kind = form.elements.namedItem('kind').value === 'sticky' ? 'sticky' : 'standard';
    const requiredUserIds = kind === 'sticky' ? [] : chosenAudienceIds();
    const payload = {
      kind,
      title: kind === 'sticky' ? '' : values.title,
      body,
      body_html: bodyHtmlInput?.value || '',
      category: kind === 'sticky' ? (form.elements.category.options[0]?.value || 'General') : values.category,
      priority: kind === 'sticky' ? 'normal' : values.priority,
      expires_on: kind === 'sticky' ? '' : values.expires_on,
      expires_time: kind === 'sticky' ? '' : (values.expires_time || ''),
      pinned: kind !== 'sticky' && Boolean(form.elements.pinned?.checked),
      sticky_background: stickyBackground?.value || '#fff4a3',
      sticky_text_color: stickyTextColor?.value || '#172b3d',
      required_user_ids: requiredUserIds,
      remove_attachment_ids: [...removedAttachmentIds],
    };
    let requestBody = payload;
    if (!playground && kind === 'standard' && (pendingAttachments.length || removedAttachmentIds.size)) {
      requestBody = new FormData();
      requestBody.append('notice_payload', JSON.stringify(payload));
      pendingAttachments.forEach(({ file }) => requestBody.append('attachments[]', file, file.name));
    }
    submit.disabled = true;
    try {
      const response = await noticeApi(noticeId ? `/api/notices/${noticeId}` : '/api/notices', { method: 'POST', body: requestBody });
      hub.toast(
        playground ? (noticeId ? 'Practice notice updated' : 'Practice notice posted') : (noticeId ? 'Notice updated' : (kind === 'sticky' ? 'Sticky notice posted' : 'Notice published')),
        playground ? 'Only your playground has changed. The live Notice Board and notifications are untouched.' : kind === 'sticky'
          ? 'The coloured strip is visible above the Notice Board without read receipts.'
          : (noticeId
            ? 'The notice and its acknowledgement audience are up to date.'
            : (requiredUserIds.length > 0 ? 'The required readers have been notified.' : 'No read acknowledgement was requested.')),
      );
      hub.closeDialog(dialog);
      submit.disabled = false;
      const createdMonth = String(response.notice?.month || '');
      if (kind !== 'sticky' && !noticeId && createdMonth && createdMonth !== state.month) {
        window.history.pushState({}, '', hub.url(`${boardPath}?month=${encodeURIComponent(createdMonth)}`));
      }
      await window.ERCHubLive?.refresh();
      const target = root.querySelector(`#notice-${noticeId || Number(response.notice?.id || 0)}`);
      target?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } catch (error) {
      submit.disabled = false;
      hub.toast('Notice not saved', error.message, 'error', 5000);
    }
  });

  const stickyMenuAnimations = new WeakMap();
  const stickyPanelAnimations = new WeakMap();
  const reducedStickyMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');

  function setStickyMenuOpen(article, open) {
    const options = article?.querySelector('[data-sticky-edit-options]');
    const trigger = article?.querySelector('[data-sticky-edit-toggle]');
    if (!options || !trigger || article.classList.contains('is-edit-open') === open) return;
    stickyMenuAnimations.get(options)?.cancel();
    options.hidden = false;
    article.classList.toggle('is-edit-open', open);
    trigger.setAttribute('aria-expanded', String(open));
    if (reducedStickyMotion?.matches || !options.animate) {
      options.hidden = !open;
      return;
    }
    const animation = options.animate(open
      ? [{ opacity: 0, transform: 'translateX(10px) scale(.84)' }, { opacity: 1, transform: 'translateX(0) scale(1)' }]
      : [{ opacity: 1, transform: 'translateX(0) scale(1)' }, { opacity: 0, transform: 'translateX(8px) scale(.86)' }], {
      duration: open ? 180 : 130,
      easing: open ? 'cubic-bezier(.2,.8,.2,1)' : 'ease-in',
      fill: 'both',
    });
    stickyMenuAnimations.set(options, animation);
    animation.finished.then(() => {
      if (stickyMenuAnimations.get(options) !== animation) return;
      options.hidden = !article.classList.contains('is-edit-open');
      animation.cancel();
      stickyMenuAnimations.delete(options);
    }).catch(() => {});
  }

  function closeStickyMenus(except = null) {
    root.querySelectorAll('[data-notice-sticky].is-edit-open').forEach((article) => {
      if (article !== except && !article.hasAttribute('data-live-editing')) setStickyMenuOpen(article, false);
    });
  }

  function stickyNotice(article) {
    return byId.get(Number(article?.dataset.noticeId || 0));
  }

  function restoreStickyColours(article) {
    const notice = stickyNotice(article);
    if (!notice) return;
    article.style.setProperty('--sticky-bg', notice.sticky_background || '#FFF4A3');
    article.style.setProperty('--sticky-fg', notice.sticky_text_color || '#172B3D');
  }

  function updateStickyTextCount(article) {
    const text = String(article.querySelector('[data-sticky-text-input]')?.innerText || '').trim();
    const count = article.querySelector('[data-sticky-text-count]');
    if (count) count.textContent = String(text.length);
    article.querySelector('[data-sticky-save-text]')?.toggleAttribute('disabled', !text || text.length > 5000);
  }

  function rememberStickySelection(article) {
    const editable = article?.querySelector('[data-sticky-text-input]');
    if (editable?.isContentEditable) hub.textFormatting.selection(editable).remember();
  }

  function restoreStickySelection(article) {
    const editable = article?.querySelector('[data-sticky-text-input]');
    if (!editable?.isContentEditable) return;
    hub.textFormatting.selection(editable).restore();
  }

  function updateStickyFormatStates(article) {
    article.querySelectorAll('[data-sticky-format]').forEach((button) => {
      let active = false;
      try { active = document.queryCommandState(button.dataset.stickyFormat); } catch { /* Unsupported command. */ }
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', String(active));
    });
    updateTextSizeControl(article.querySelector('[data-sticky-text-input]'), article.querySelector('[data-sticky-font-size]'));
  }

  function runStickyFormat(article, command, value = null) {
    const editable = article?.querySelector('[data-sticky-text-input]');
    if (!editable?.isContentEditable) return;
    try { hub.textFormatting.selection(editable).command(command, value); }
    catch {
      hub.toast('Formatting unavailable', 'That formatting action is not supported by this browser.', 'error');
      return;
    }
    updateStickyTextCount(article);
    updateStickyFormatStates(article);
  }

  function finishStickyTextEdit(article, restore = true) {
    const editable = article?.querySelector('[data-sticky-text-input]');
    if (!editable?.isContentEditable) return;
    editable.contentEditable = 'false';
    editable.removeAttribute('role');
    editable.removeAttribute('aria-label');
    editable.removeAttribute('aria-multiline');
    editable.removeAttribute('spellcheck');
    if (restore) editable.innerHTML = stickyNotice(article)?.body_html || '';
    hub.textFormatting.selection(editable).clear();
    if (restore) prepareNoticeLinks(article);
  }

  async function setStickyInlineMode(article, mode, immediate = false) {
    const panel = article?.querySelector('[data-sticky-inline-panel]');
    if (!panel) return;
    stickyPanelAnimations.get(panel)?.cancel();
    const oldHeight = panel.hidden ? 0 : panel.getBoundingClientRect().height;
    const textPanel = panel.querySelector('[data-sticky-text-panel]');
    const colourPanel = panel.querySelector('[data-sticky-colour-panel]');
    if (mode) {
      article.dataset.liveEditing = 'sticky';
      panel.hidden = false;
      textPanel.hidden = mode !== 'text';
      colourPanel.hidden = mode !== 'colours';
      panel.dataset.mode = mode;
    }
    const newHeight = mode ? panel.scrollHeight : 0;
    if (immediate || reducedStickyMotion?.matches || !panel.animate) {
      if (!mode) {
        panel.hidden = true;
        panel.dataset.mode = '';
        article.removeAttribute('data-live-editing');
        document.dispatchEvent(new Event('erc:live-edit-finished'));
      }
      return;
    }
    const animation = panel.animate([
      { height: `${oldHeight}px`, opacity: mode ? (oldHeight ? 1 : 0) : 1, transform: mode ? 'translateY(-4px)' : 'translateY(0)' },
      { height: `${newHeight}px`, opacity: mode ? 1 : 0, transform: mode ? 'translateY(0)' : 'translateY(-4px)' },
    ], { duration: mode ? 190 : 140, easing: 'cubic-bezier(.2,.8,.2,1)' });
    stickyPanelAnimations.set(panel, animation);
    try { await animation.finished; } catch { return; }
    if (stickyPanelAnimations.get(panel) !== animation) return;
    stickyPanelAnimations.delete(panel);
    if (!mode) {
      panel.hidden = true;
      panel.dataset.mode = '';
      article.removeAttribute('data-live-editing');
      document.dispatchEvent(new Event('erc:live-edit-finished'));
    }
  }

  async function closeStickyInline(article, immediate = false) {
    if (!article) return;
    finishStickyTextEdit(article);
    restoreStickyColours(article);
    if (article.querySelector('[data-sticky-inline-panel]')?.hidden) return;
    await setStickyInlineMode(article, '', immediate);
  }

  async function openStickyInline(article, mode) {
    const notice = stickyNotice(article);
    const panel = article?.querySelector('[data-sticky-inline-panel]');
    if (!notice || !panel) return;
    if (!panel.hidden && panel.dataset.mode === mode) {
      await closeStickyInline(article);
      return;
    }
    if (!panel.hidden && panel.dataset.mode !== mode) {
      hub.toast('Finish this edit first', 'Save or cancel before switching to the other control.');
      return;
    }
    root.querySelectorAll('[data-notice-sticky][data-live-editing]').forEach((other) => {
      if (other !== article) closeStickyInline(other, true);
    });
    closeStickyMenus(article);
    setStickyMenuOpen(article, true);
    if (mode === 'text') {
      const editable = article.querySelector('[data-sticky-text-input]');
      editable.contentEditable = 'true';
      editable.setAttribute('role', 'textbox');
      editable.setAttribute('aria-label', 'Sticky notice text');
      editable.setAttribute('aria-multiline', 'true');
      editable.setAttribute('spellcheck', 'true');
      updateStickyTextCount(article);
    } else {
      panel.querySelector('[data-sticky-background]').value = notice.sticky_background || '#FFF4A3';
      panel.querySelector('[data-sticky-text-colour]').value = notice.sticky_text_color || '#172B3D';
    }
    hub.refreshColourPalettes?.(panel);
    if (mode === 'text') {
      const input = panel.querySelector('[data-sticky-format-colour]');
      const editable = article.querySelector('[data-sticky-text-input]');
      hub.textColourInput?.(input, {
        selection: hub.textFormatting.selection(editable), onReset: () => runStickyFormat(article, 'foreColor'),
      });
    }
    await setStickyInlineMode(article, mode);
    if (mode === 'text' && !panel.hidden) article.querySelector('[data-sticky-text-input]').focus();
    if (mode === 'colours' && !panel.hidden) panel.querySelector('[data-sticky-background]').focus();
    panel.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  async function saveStickyInline(article, mode) {
    const notice = stickyNotice(article);
    const panel = article?.querySelector('[data-sticky-inline-panel]');
    if (!notice || !panel) return;
    const editable = article.querySelector('[data-sticky-text-input]');
    const text = mode === 'text' ? String(editable.innerText || '').trim() : String(notice.body || '');
    if (!text || text.length > 5000) {
      hub.toast('Sticky notice not saved', 'Enter 1 to 5,000 characters.', 'error', 4500);
      editable.focus();
      return;
    }
    const save = panel.querySelector(mode === 'text' ? '[data-sticky-save-text]' : '[data-sticky-save-colours]');
    const payload = {
      kind: 'sticky',
      body: text,
      body_html: mode === 'text' ? editable.innerHTML : notice.body_html,
      sticky_background: mode === 'colours' ? panel.querySelector('[data-sticky-background]').value : notice.sticky_background,
      sticky_text_color: mode === 'colours' ? panel.querySelector('[data-sticky-text-colour]').value : notice.sticky_text_color,
    };
    save.disabled = true;
    try {
      const response = await noticeApi(`/api/notices/${notice.id}`, { method: 'POST', body: payload });
      const updated = response.notice;
      byId.set(Number(updated.id), updated);
      const copy = article.querySelector('.notice-sticky-copy');
      finishStickyTextEdit(article, false);
      copy.innerHTML = updated.body_html || '';
      prepareNoticeLinks(article);
      article.style.setProperty('--sticky-bg', updated.sticky_background);
      article.style.setProperty('--sticky-fg', updated.sticky_text_color);
      await setStickyInlineMode(article, '');
      setStickyMenuOpen(article, false);
      if (!reducedStickyMotion?.matches) article.animate?.([
        { filter: 'brightness(1.13)', transform: 'scale(1.006)' },
        { filter: 'brightness(1)', transform: 'scale(1)' },
      ], { duration: 360, easing: 'ease-out' });
      hub.toast('Sticky notice updated', mode === 'text' ? 'The message was saved.' : 'The colours were saved.');
      await window.ERCHubLive?.refresh();
    } catch (error) {
      hub.toast('Sticky notice not saved', error.message, 'error', 5000);
    } finally {
      save.disabled = false;
    }
  }

  async function archiveNotice(button) {
    const id = Number(button.dataset.archiveNotice);
    const notice = byId.get(id);
    const confirmed = await hub.confirm({
      title: 'Archive this notice?',
      message: playground
        ? `“${notice?.title || 'This notice'}” will leave your practice board only. The live board is untouched.`
        : `“${notice?.title || 'This notice'}” will leave the active board. Its record remains in the database.`,
      confirmLabel: 'Archive notice',
      danger: true,
    });
    if (!confirmed) return;
    button.disabled = true;
    try {
      await noticeApi(`/api/notices/${id}/archive`, { method: 'POST', body: {} });
      const article = button.closest('[data-notice-sticky]');
      if (article) await closeStickyInline(article, true);
      hub.toast('Notice archived', 'It has been removed from the active board.');
      await window.ERCHubLive?.refresh();
    } catch (error) {
      button.disabled = false;
      hub.toast('Notice not archived', error.message, 'error', 5000);
    }
  }

  function refreshUnreadCounter() {
    filterNotices();
  }

  function updateReaderSummary(button, readership) {
    if (!button || !readership) return;
    const readCount = Math.max(0, Number(readership.read_count || 0));
    const audienceCount = Math.max(readCount, Number(readership.audience_count || 0));
    button.dataset.readCount = String(readCount);
    button.dataset.audienceCount = String(audienceCount);
    const count = button.querySelector('[data-notice-reader-count]');
    const label = audienceCount === 0 ? 'No readers required' : `${readCount} of ${audienceCount} read`;
    const displayLabel = button.classList.contains('notice-classic-readers')
      ? `${readCount}/${audienceCount}`
      : combinedLayout && audienceCount > 0
      ? `${readCount}/${audienceCount} read`
      : label;
    if (count && count.textContent !== displayLabel) {
      count.textContent = displayLabel;
      if (combinedLayout && !stickyReducedMotion.matches) {
        count.animate?.([
          { opacity: .2, transform: 'translateY(3px)' },
          { opacity: 1, transform: 'translateY(0)' },
        ], { duration: 240, easing: 'ease-out' });
      }
    }
    button.setAttribute('aria-label', audienceCount === 0 ? label : `View required readers: ${label}`);
  }

  function syncReaderAccess(button, canView) {
    if (!button) return;
    const audienceCount = Number(button.dataset.audienceCount || 0);
    button.hidden = combinedLayout ? audienceCount === 0 : !canView;
    button.disabled = combinedLayout && !canView;
    button.title = canView ? 'View required readers' : 'Mark as read to view required readers';
    const count = `${Number(button.dataset.readCount || 0)} of ${audienceCount} read`;
    button.setAttribute('aria-label', canView
      ? `View required readers: ${count}`
      : `${count}. Mark as read to view required readers`);
  }

  function animateReadControl(card) {
    if (!combinedLayout || stickyReducedMotion.matches) return;
    const control = card?.querySelector('.notice-reading-control');
    control?.animate?.([
      { transform: 'scale(.97)', boxShadow: '0 0 0 0 rgba(20,142,119,.24)' },
      { transform: 'scale(1.025)', boxShadow: '0 0 0 5px rgba(20,142,119,.12)', offset: .55 },
      { transform: 'scale(1)', boxShadow: '0 0 0 0 rgba(20,142,119,0)' },
    ], { duration: 370, easing: 'cubic-bezier(.2,.75,.25,1)' });
    control?.querySelector(compactHeaderLayout ? '.notice-read-box' : '[data-notice-read-label]')?.animate?.([
      { opacity: .3, transform: 'translateY(2px)' },
      { opacity: 1, transform: 'translateY(0)' },
    ], { duration: 250, easing: 'ease-out' });
  }

  function initials(person) {
    const custom = String(person.initials || '').trim();
    if (custom) return custom.slice(0, 6).toUpperCase();
    const words = String(person.display_name || person.username || '—').trim().split(/\s+/).filter(Boolean);
    return (words.length > 1 ? `${words[0][0]}${words.at(-1)[0]}` : String(words[0] || '—').slice(0, 2)).toUpperCase();
  }

  function syncReplyPulses() {
    if (!replyPulseObserver) return;
    const unread = replyReducedMotion.matches ? new Set()
      : new Set(root.querySelectorAll('[data-notice-replies][data-unread-replies]:not([data-live-exiting] *)'));
    for (const [button, animation] of replyPulses) {
      if (unread.has(button)) continue;
      animation?.cancel();
      replyPulseObserver.unobserve(button);
      replyPulses.delete(button);
    }
    for (const button of unread) {
      if (replyPulses.has(button)) continue;
      replyPulses.set(button, null);
      replyPulseObserver.observe(button);
    }
  }

  function isUnseenReply(reply) {
    return reply.seen_by_viewer === false && !reply.is_viewer;
  }

  function renderReplySummary(summary, count, unreadCount = 0) {
    const replyCount = Math.max(0, Number(count || 0));
    const replyLabel = `${replyCount} ${replyCount === 1 ? 'reply' : 'replies'}`;
    const unreadLabel = unreadCount ? `, ${unreadCount} unread` : '';
    summary.dataset.replyCount = String(replyCount);
    if (unreadCount) summary.dataset.unreadReplies = String(unreadCount);
    else delete summary.dataset.unreadReplies;
    const label = summary.querySelector('strong');
    const visibleText = summary.classList.contains('notice-classic-reply') ? String(replyCount) : replyLabel;
    if (label && label.textContent !== visibleText) label.textContent = visibleText;
    const canReply = summary.dataset.canReply === '1';
    summary.setAttribute('aria-label', `${canReply ? 'Open discussion and reply' : 'View discussion'}: ${replyLabel}${unreadLabel}`);
  }

  function updateReplySummary(noticeId, count, unreadCount) {
    root.querySelectorAll(`[data-notice-replies="${noticeId}"]`).forEach((summary) => renderReplySummary(summary, count, unreadCount));
    const notice = byId.get(noticeId);
    if (notice) {
      notice.reply_count = count;
      notice.unread_reply_count = unreadCount;
    }
    syncReplyPulses();
  }

  function syncReplyComposer({ animate = false } = {}) {
    if (!replyComposer || !replyForm) return;
    const canPost = Boolean(replyDiscussion?.can_reply) && repliesDialog.dataset.noticeRepliesReadonly !== '1';
    const editing = editingReplyId > 0;
    const update = () => {
      replyComposer.hidden = !canPost && !editing;
      if (replyRestricted) replyRestricted.hidden = canPost || editing;
      if (replyLabel) replyLabel.textContent = editing ? 'Editing your reply' : 'Reply to this notice';
      if (replyCancelEdit) { replyCancelEdit.hidden = !editing; replyCancelEdit.disabled = replySubmitting; }
      const submit = replyForm.querySelector('[type="submit"]');
      replyForm.elements.reply.readOnly = replySubmitting;
      submit.textContent = editing ? 'Save changes' : 'Post reply';
      submit.disabled = replySubmitting || (editing ? !replyItems.get(editingReplyId)?.can_edit : !canPost);
      if (replyCharacters) replyCharacters.textContent = String(replyForm.elements.reply.value.length);
      repliesBody.querySelectorAll('[data-notice-reply-id]').forEach((row) => {
        row.classList.toggle('is-editing', Number(row.dataset.noticeReplyId) === editingReplyId);
        row.querySelectorAll('[data-notice-reply-edit], [data-notice-reply-delete]').forEach((button) => {
          button.disabled = replySubmitting || editing;
        });
        row.querySelector('[data-notice-reply-like]')?.setAttribute('aria-disabled', String(replySubmitting));
      });
    };
    if (replySize) replySize.change(update, { animate });
    else update();
  }

  function stopReplyEditing() {
    if (!editingReplyId) return;
    editingReplyId = 0;
    editingReplyOriginal = '';
    replyForm.elements.reply.value = replyNewDraft;
    replyNewDraft = '';
    syncReplyComposer({ animate: true });
  }

  function replyEngagement(reply) {
    const engagement = element('div', 'notice-reply-engagement');
    const canLike = repliesDialog.dataset.noticeRepliesReadonly !== '1';
    const count = Number(reply.like_count || 0);
    if (canLike || count > 0) {
      const like = element(canLike ? 'button' : 'span', 'notice-reply-like');
      like.classList.toggle('has-likes', count > 0);
      const countLabel = `${count} ${count === 1 ? 'like' : 'likes'}`;
      if (canLike) {
        like.type = 'button';
        like.dataset.noticeReplyLike = String(reply.id);
        like.setAttribute('aria-pressed', String(Boolean(reply.liked_by_me)));
        like.setAttribute('aria-label', `Like this reply, ${countLabel}`);
        like.title = reply.liked_by_me ? 'Remove your like' : 'Like this reply';
      } else {
        like.setAttribute('role', 'img');
        like.setAttribute('aria-label', countLabel);
      }
      like.append(hub.thumbsUpIcon('notice-reply-like-icon'), element('span', '', count > 0 ? String(count) : 'Like'));
      engagement.append(like);
    }
    if (Array.isArray(reply.seen_by)) engagement.append(replySeenList(reply.seen_by));
    return engagement;
  }

  function replySeenList(people) {
    const details = element('details', 'notice-reply-seen');
    const summary = element('summary');
    summary.append(hub.icon('users-three'), element('span', '', `Seen by ${people.length}`), element('span', 'ui-chevron'));
    details.append(summary);
    if (!people.length) {
      details.append(element('span', 'notice-reply-seen-empty', 'No views recorded yet.'));
      return details;
    }
    const list = element('ul', 'notice-reply-seen-list');
    people.forEach((person) => {
      const item = element('li');
      const time = element('time', '', hub.formatRelative(person.seen_at));
      time.dateTime = person.seen_at;
      item.append(element('span', '', person.display_name), time);
      list.append(item);
    });
    details.append(list);
    return details;
  }

  function stopReplySeenTracking() {
    replySeenResize?.disconnect();
    window.cancelAnimationFrame(replySeenFrame);
    window.clearTimeout(replySeenTimer);
    replySeenFrame = 0;
    replySeenSession = null;
  }

  function scheduleReplySeen() {
    if (!replySeenSession || replySeenFrame) return;
    replySeenFrame = window.requestAnimationFrame(() => {
      replySeenFrame = 0;
      measureReplyVisibility();
    });
  }

  function measureReplyVisibility() {
    window.clearTimeout(replySeenTimer);
    const session = replySeenSession;
    if (!session || !repliesDialog.open || document.hidden) {
      session?.since.clear();
      return;
    }

    const viewport = repliesBody.getBoundingClientRect();
    const now = performance.now();
    const visibleSince = new Map();
    const ready = [];
    let nextCheck = Infinity;
    for (const [id, body] of session.targets) {
      if (session.sent.has(id) || !body.isConnected) continue;
      const bounds = body.getBoundingClientRect();
      const top = Math.max(0, bounds.top, viewport.top);
      const bottom = Math.min(window.innerHeight, bounds.bottom, viewport.bottom);
      const height = bottom - top;
      // Measure the text itself and allow a readable portion of a long reply to count.
      if (height <= 0 || height < Math.min(bounds.height * .6, 72)
        || !body.contains(document.elementFromPoint((bounds.left + bounds.right) / 2, (top + bottom) / 2))) continue;
      const since = session.since.get(id) ?? now;
      visibleSince.set(id, since);
      const due = Math.max(since + replySeenDelay, session.retryAt);
      if (now >= due) ready.push(id);
      else nextCheck = Math.min(nextCheck, due);
    }
    session.since = visibleSince;
    if (!session.saving && ready.length) void saveSeenReplies(session, ready.slice(0, 100));
    if (Number.isFinite(nextCheck)) replySeenTimer = window.setTimeout(scheduleReplySeen, nextCheck - now);
  }

  async function saveSeenReplies(session, ids) {
    session.saving = true;
    try {
      await noticeApi(`/api/notices/${session.noticeId}/replies/seen`, { method: 'POST', body: { ids } });
      ids.forEach((id) => session.sent.add(id));
      if (session === replySeenSession) refreshOpenReplies();
      else void window.ERCHubLive?.refresh();
    } catch (error) {
      if (error.status >= 400 && error.status < 500) ids.forEach((id) => session.sent.add(id));
      else session.retryAt = performance.now() + 3000;
    } finally {
      session.saving = false;
      if (session === replySeenSession) scheduleReplySeen();
    }
  }

  function renderReplies(data, { scrollToEnd = false, targetReplyId = '', highlightReply = false } = {}) {
    if (!repliesBody) return;
    replyDiscussion = data;
    const items = Array.isArray(data.replies) ? data.replies : [];
    replyItems.clear();
    items.forEach((reply) => replyItems.set(Number(reply.id), reply));
    const priorScroll = repliesBody.scrollTop;
    const list = repliesBody.querySelector('.notice-reply-list') || element('div', 'notice-reply-list');
    const rows = [];
    items.forEach((reply) => {
      const item = element('article', `notice-reply-item${reply.is_viewer ? ' own' : ''}`);
      item.dataset.liveKey = `notice-reply:${reply.id}`;
      item.dataset.noticeReplyId = String(reply.id);
      item.append(hub.applyAvatar(element('span', 'person-avatar', initials({
        initials: reply.author_initials,
        display_name: reply.author_name,
      })), reply));
      const content = element('div', 'notice-reply-content');
      const header = document.createElement('header');
      const author = element('strong', '', reply.author_name || 'Former user');
      if (reply.is_viewer) author.append(element('em', '', 'You'));
      const detail = element('small', '', `${reply.author_position || 'ERC Hub user'} · ${hub.formatRelative(reply.created_at)}`);
      if (Date.parse(reply.updated_at) > Date.parse(reply.created_at)) {
        detail.append(element('span', '', ' · Edited'));
        detail.title = `Edited ${new Date(reply.updated_at).toLocaleString('en-GB')}`;
      }
      header.append(author, detail);
      if (reply.can_edit && repliesDialog.dataset.noticeRepliesReadonly !== '1') {
        const actions = element('span', 'notice-reply-row-actions');
        const edit = element('button', 'button ghost small notice-reply-edit', 'Edit');
        edit.type = 'button';
        edit.dataset.noticeReplyEdit = String(reply.id);
        edit.setAttribute('aria-label', 'Edit your reply');
        const remove = element('button', 'button ghost small danger-text', 'Delete');
        remove.type = 'button';
        remove.dataset.noticeReplyDelete = String(reply.id);
        remove.setAttribute('aria-label', 'Delete your reply');
        actions.append(edit, remove);
        header.append(actions);
      }
      const body = element('p', '', reply.body || '');
      if (isUnseenReply(reply)) body.dataset.noticeReplyUnseen = String(reply.id);
      if (linkPreviewsEnabled) {
        window.ERCHubLinkPreviews.linkifyPlainText(body, reply.body || '', 'notice-auto-link');
      }
      content.append(header, body);
      if (linkPreviewsEnabled) {
        let mediaCount = 0;
        body.querySelectorAll('a[href]').forEach((link) => {
          if (mediaCount < 3 && window.ERCHubLinkPreviews.mediaDescriptor(link.href)) {
            linkPreviews.inline(content, link);
            mediaCount += 1;
          } else linkPreviews.bind(link);
        });
      }
      const engagement = replyEngagement(reply);
      if (engagement.childElementCount) content.append(engagement);
      item.append(content);
      rows.push(item);
    });
    if (items.length === 0) {
      const empty = element('div', 'empty-state notice-replies-empty');
      empty.append(
        element('span', '', '↳'),
        element('strong', '', 'No replies yet'),
        element('p', '', data.can_reply ? 'You can start the discussion below.' : 'The author and required readers can start the discussion.'),
      );
      repliesBody.replaceChildren(empty);
    } else {
      if (replyUpdater) replyUpdater.children(list, rows);
      else list.replaceChildren(...rows);
      if (!list.isConnected) repliesBody.replaceChildren(list);
      if (scrollToEnd) {
        window.requestAnimationFrame(() => {
          if (!repliesDialog.open || activeReplyNoticeId !== Number(data.notice_id)) return;
          const target = targetReplyId && repliesBody.querySelector(`[data-notice-reply-id="${targetReplyId}"]`);
          if (target && highlightReply) hub.highlightNotificationEntry(target);
          else if (target) target.scrollIntoView({ block: 'center', behavior: 'instant' });
          else repliesBody.scrollTop = repliesBody.scrollHeight;
          scheduleReplySeen();
        });
      } else repliesBody.scrollTop = priorScroll;
    }

    if (replyRestricted) {
      replyRestricted.hidden = Boolean(data.can_reply);
      const message = replyRestricted.querySelector('p');
      if (message) {
        message.textContent = data.expired
          ? 'This notice has expired and is no longer accepting replies.'
          : 'Only the author and people selected as required readers can reply to this notice.';
      }
    }
    updateReplySummary(activeReplyNoticeId, data.reply_count ?? items.length, items.filter(isUnseenReply).length);
    syncReplyComposer();
    if (replySeenSession) {
      replySeenSession.targets = [...repliesBody.querySelectorAll('[data-notice-reply-unseen]')]
        .map((body) => [Number(body.dataset.noticeReplyUnseen), body]);
      replySeenResize?.disconnect();
      if (replySeenSession.targets.length) {
        replySeenResize?.observe(repliesBody);
        if (list.isConnected) replySeenResize?.observe(list);
      }
      scheduleReplySeen();
    }
  }

  async function refreshReplies({ silent = false } = {}) {
    const id = activeReplyNoticeId;
    const revision = ++replyRequestRevision;
    try {
      const response = await noticeApi(`/api/notices/${id}/replies`);
      if (revision !== replyRequestRevision || id !== activeReplyNoticeId || !repliesDialog.open) return;
      if (repliesSubtitle) repliesSubtitle.textContent = response.data.title || 'Notice discussion';
      renderReplies(response.data, replyInitialScroll || {});
      replyInitialScroll = null;
    } catch (error) {
      if (silent || revision !== replyRequestRevision || id !== activeReplyNoticeId || !repliesDialog.open) return;
      const failed = element('div', 'empty-state notice-replies-error');
      failed.append(element('span', '', '!'), element('strong', '', 'Replies unavailable'), element('p', '', error.message));
      repliesBody.replaceChildren(failed);
    }
  }

  function refreshOpenReplies() {
    if (!repliesDialog?.open || !activeReplyNoticeId) return;
    if (replySubmitting) replyRefreshQueued = true;
    else void refreshReplies({ silent: true });
  }

  function finishReplySubmission() {
    replySubmitting = false;
    syncReplyComposer();
    if (replyRefreshQueued) {
      replyRefreshQueued = false;
      refreshOpenReplies();
    }
  }

  async function changeReplyLike(reply) {
    const noticeId = activeReplyNoticeId;
    replySubmitting = true;
    replyRequestRevision++;
    syncReplyComposer();
    try {
      const { data } = await noticeApi(`/api/notices/${noticeId}/replies/${reply.id}/like`, {
        method: 'POST', body: { liked: !reply.liked_by_me },
      });
      if (activeReplyNoticeId === noticeId && repliesDialog.open) {
        replyRequestRevision++;
        renderReplies(data);
      }
    } catch (error) {
      hub.toast('Like not updated', error.message, 'error', 5000);
    } finally {
      finishReplySubmission();
    }
  }

  async function deleteNoticeReply(replyId, button) {
    const noticeId = activeReplyNoticeId;
    replySubmitting = true;
    syncReplyComposer();
    try {
      const confirmed = await hub.confirm({
        title: 'Delete this reply?',
        message: 'Your reply will be permanently removed from the discussion.',
        confirmLabel: 'Delete reply',
        danger: true,
      });
      if (!confirmed || activeReplyNoticeId !== noticeId || !repliesDialog.open) return;
      replyRequestRevision++;
      const { data } = await noticeApi(`/api/notices/${noticeId}/replies/${replyId}`, { method: 'DELETE' });
      replyRequestRevision++;
      if (activeReplyNoticeId === noticeId && repliesDialog.open) renderReplies(data);
      else void window.ERCHubLive?.refresh();
      hub.toast('Reply deleted');
    } catch (error) {
      hub.toast('Reply not deleted', error.message, 'error', 5000);
    } finally {
      finishReplySubmission();
      if (activeReplyNoticeId === noticeId && repliesDialog.open) {
        const focusTarget = button.isConnected ? button : replyComposer.hidden
          ? repliesDialog.querySelector('[data-dialog-close]') : replyForm.elements.reply;
        focusTarget?.focus({ preventScroll: true });
      }
    }
  }

  async function openReplies(id, button, { targetReplyId = '', highlightReply = false } = {}) {
    if (!repliesDialog || !repliesBody) return;
    activeReplyNoticeId = id;
    editingReplyId = 0;
    editingReplyOriginal = '';
    replyNewDraft = '';
    replyDiscussion = null;
    replyInitialScroll = { scrollToEnd: true, targetReplyId, highlightReply };
    replyItems.clear();
    stopReplySeenTracking();
    if (!playground) replySeenSession = { noticeId: id, targets: [], since: new Map(), sent: new Set(), saving: false, retryAt: 0 };
    replyForm?.reset();
    if (replyCharacters) replyCharacters.textContent = '0';
    if (replyComposer) replyComposer.hidden = true;
    if (replyRestricted) replyRestricted.hidden = true;
    const loading = element('div', 'notice-replies-loading');
    loading.append(element('span'), element('strong', '', 'Loading replies'));
    repliesBody.replaceChildren(loading);
    if (repliesSubtitle) repliesSubtitle.textContent = 'Loading the discussion…';
    hub.showDialog(repliesDialog);
    button.disabled = true;
    try {
      await refreshReplies();
    } finally {
      button.disabled = false;
    }
  }


  replyForm?.elements.reply?.addEventListener('input', () => {
    if (replyCharacters) replyCharacters.textContent = String(replyForm.elements.reply.value.length);
  });
  repliesBody?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-notice-reply-edit], [data-notice-reply-delete], [data-notice-reply-like]');
    if (!button || replySubmitting || repliesDialog.dataset.noticeRepliesReadonly === '1') return;
    const likeId = Number(button.dataset.noticeReplyLike);
    if (likeId) {
      const reply = replyItems.get(likeId);
      if (reply) void changeReplyLike(reply);
      return;
    }
    const reply = replyItems.get(Number(button.dataset.noticeReplyDelete || button.dataset.noticeReplyEdit));
    if (editingReplyId || !reply?.can_edit) return;
    if (button.hasAttribute('data-notice-reply-delete')) {
      void deleteNoticeReply(reply.id, button);
      return;
    }
    replyNewDraft = replyForm.elements.reply.value;
    editingReplyId = Number(reply.id);
    editingReplyOriginal = String(reply.body || '');
    replyForm.elements.reply.value = editingReplyOriginal;
    syncReplyComposer({ animate: true });
    replyForm.elements.reply.focus({ preventScroll: true });
  });
  replyCancelEdit?.addEventListener('click', stopReplyEditing);

  replyForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (replySubmitting) return;
    const reply = String(replyForm.elements.reply.value || '').trim();
    if (!reply) {
      hub.toast('Write a reply', 'Enter your message before posting.', 'error');
      return;
    }
    const noticeId = activeReplyNoticeId;
    const editId = editingReplyId;
    replySubmitting = true;
    replyRequestRevision++;
    syncReplyComposer();
    try {
      const response = await noticeApi(`/api/notices/${noticeId}/replies${editId ? `/${editId}` : ''}`, {
        method: 'POST',
        body: { reply, ...(editId ? { previous_reply: editingReplyOriginal } : {}) },
      });
      replyRequestRevision++;
      if (activeReplyNoticeId === noticeId && repliesDialog.open) {
        if (editId) stopReplyEditing();
        else replyForm.reset();
        renderReplies(response.data, { scrollToEnd: !editId });
      }
      hub.toast(editId ? 'Reply updated' : 'Reply posted', editId ? 'Your changes have been saved.' : 'Your reply is now part of the notice discussion.');
    } catch (error) {
      hub.toast(editId ? 'Reply not updated' : 'Reply not posted', error.message, 'error', 5000);
    } finally {
      finishReplySubmission();
    }
  });

  repliesDialog?.addEventListener('close', () => {
    replyRequestRevision++;
    replyRefreshQueued = false;
    replyInitialScroll = null;
    replySize?.cancel();
    stopReplySeenTracking();
    activeReplyNoticeId = 0;
  });
  repliesBody?.addEventListener('scroll', scheduleReplySeen, { passive: true });
  document.addEventListener('visibilitychange', () => {
    replySeenSession?.since.clear();
    scheduleReplySeen();
  });

  function readershipGroup(title, people, acknowledged) {
    const section = element('section', 'notice-reader-group');
    const header = document.createElement('header');
    header.append(element('strong', '', title), element('span', '', String(people.length)));
    const list = element('div', 'notice-reader-list');
    people.forEach((person, index) => {
      const row = element('article', 'notice-reader-row');
      row.append(hub.applyAvatar(element('span', 'person-avatar', initials(person)), person));
      const copy = element('span');
      const name = element('strong', '', person.display_name || person.username || 'ERC user');
      if (person.is_viewer) name.append(element('em', '', 'You'));
      const detail = acknowledged
        ? `${person.position || 'ERC Hub user'} · Read ${hub.formatRelative(person.read_at)}`
        : `${person.position || 'ERC Hub user'} · Awaiting acknowledgement`;
      copy.append(name, element('small', '', detail));
      row.append(copy, element('i', acknowledged ? 'acknowledged' : 'awaiting', acknowledged ? '✓' : '…'));
      list.append(row);
    });
    if (people.length === 0) {
      list.append(element('p', 'notice-reader-empty', acknowledged ? 'Nobody has acknowledged this notice yet.' : 'Everyone has acknowledged this notice.'));
    }
    section.append(header, list);
    return section;
  }

  function renderReadership(data) {
    if (!readersBody) return;
    const readCount = Math.max(0, Number(data.read_count || 0));
    const audienceCount = Math.max(readCount, Number(data.audience_count || 0));
    const percentage = audienceCount > 0 ? Math.round((readCount / audienceCount) * 100) : 0;
    const summary = element('section', 'notice-readership-overview');
    const copy = element('div');
    copy.append(element('strong', '', `${readCount} of ${audienceCount} people`), element('small', '', 'have confirmed that they have read this notice'));
    const progress = element('span', 'notice-readership-progress');
    const progressValue = document.createElement('i');
    progressValue.style.width = `${percentage}%`;
    progress.append(progressValue);
    summary.append(copy, element('b', '', `${percentage}%`), progress);
    const groups = element('div', 'notice-readers-grid');
    groups.append(
      readershipGroup('Acknowledged', data.readers || [], true),
      readershipGroup('Awaiting', data.awaiting || [], false),
    );
    readersBody.replaceChildren(summary, groups);
  }

  async function openReadership(id, button) {
    if (!readersDialog || !readersBody) return;
    readersBody.replaceChildren();
    const loading = element('div', 'notice-readers-loading');
    loading.append(element('span'), element('strong', '', 'Loading acknowledgements'));
    readersBody.append(loading);
    if (readersSubtitle) readersSubtitle.textContent = 'Loading the latest read confirmations…';
    hub.showDialog(readersDialog);
    button.disabled = true;
    try {
      const response = await noticeApi(`/api/notices/${id}/readers`);
      if (readersSubtitle) readersSubtitle.textContent = response.data.title || 'Read confirmation details';
      const summaries = button.closest('[data-notice-card]')?.querySelectorAll('[data-notice-readers]') || [button];
      summaries.forEach((summary) => updateReaderSummary(summary, response.data));
      renderReadership(response.data);
    } catch (error) {
      readersBody.replaceChildren();
      const failed = element('div', 'empty-state notice-readers-error');
      failed.append(element('span', '', '!'), element('strong', '', 'Acknowledgements unavailable'), element('p', '', error.message));
      readersBody.append(failed);
    } finally {
      button.disabled = false;
    }
  }

  async function changeReadStatus(checkbox) {
    const id = Number(checkbox.dataset.noticeRead);
    const read = checkbox.checked;
    const card = checkbox.closest('[data-notice-card]');
    const checkboxes = [...(card?.querySelectorAll('[data-notice-read]') || [checkbox])];
    const readerButtons = [...(card?.querySelectorAll('[data-notice-readers]') || [])];
    const readerButton = readerButtons[0];
    checkboxes.forEach((control) => { control.disabled = true; });
    readerButtons.forEach((control) => { control.disabled = true; });
    try {
      const response = await noticeApi(`/api/notices/${id}/read`, { method: 'POST', body: { read } });
      card?.classList.toggle('unread', !read);
      checkboxes.forEach((control) => {
        control.checked = read;
        control.setAttribute('aria-label', read ? 'Mark this notice as unread' : 'Mark this notice as read');
        const copy = control.closest('label');
        if (copy) copy.title = read ? 'Click to mark this notice as unread' : 'Confirm that you have read this notice';
        const readLabel = copy?.querySelector('[data-notice-read-label]');
        if (readLabel) readLabel.textContent = read ? 'Read confirmed' : 'Mark as read';
      });
      let nextReadership = response.data?.readership;
      if (readerButton) {
        if (!nextReadership) {
          nextReadership = {
            read_count: Math.max(0, Number(readerButton.dataset.readCount || 0) + (read ? 1 : -1)),
            audience_count: Number(readerButton.dataset.audienceCount || 0),
          };
        }
        readerButtons.forEach((control) => updateReaderSummary(control, nextReadership));
      }
      if (!countdownLayout) {
        const labels = card?.querySelector('.notice-labels');
        const newBadge = labels?.querySelector('.notice-new');
        if (read) newBadge?.remove();
        else if (labels && !newBadge) {
          const badge = document.createElement('span');
          badge.className = 'notice-new';
          badge.textContent = 'Needs reading';
          labels.append(badge);
        }
      }
      const notice = byId.get(id);
      if (notice) {
        notice.is_read = read;
        if (nextReadership) {
          notice.read_count = nextReadership.read_count;
          notice.audience_count = nextReadership.audience_count;
        } else if (readerButton) {
          notice.read_count = Number(readerButton.dataset.readCount || 0);
          notice.audience_count = Number(readerButton.dataset.audienceCount || 0);
        }
      }
      refreshUnreadCounter();
      animateReadControl(card);
      hub.toast(read ? 'Marked as read' : 'Read mark removed', read ? 'You can now view the required readers’ acknowledgement status.' : 'This notice needs your attention again.');
    } catch (error) {
      checkboxes.forEach((control) => { control.checked = !read; });
      hub.toast('Read status not saved', error.message, 'error', 5000);
    } finally {
      checkboxes.forEach((control) => { control.disabled = false; });
      readerButtons.forEach((control) => syncReaderAccess(control, checkbox.checked || control.dataset.ownerView === '1'));
    }
  }

  async function changeFavourite(button) {
    const card = button.closest('[data-notice-card]');
    const id = Number(card?.dataset.noticeId || 0);
    if (!id) return;
    const desired = !card.classList.contains('favourite');
    const buttons = [...card.querySelectorAll('[data-notice-favourite]')];
    buttons.forEach((control) => { control.disabled = true; });
    try {
      const response = await noticeApi(`/api/notices/${id}/favourite`, {
        method: 'POST', body: { favourite: desired },
      });
      const saved = Boolean(response.favourite);
      card.classList.toggle('favourite', saved);
      const notice = byId.get(id);
      if (notice) notice.is_favourite = saved;
      buttons.forEach((control) => {
        control.replaceChildren(hub.icon(saved ? 'star-fill' : 'star'));
        control.setAttribute('aria-pressed', String(saved));
        control.setAttribute('aria-label', saved ? 'Remove from favourites' : 'Add to favourites');
        control.title = saved ? 'Remove from favourites' : 'Add to favourites';
      });
      filterNotices();
      hub.toast(saved ? 'Added to favourites' : 'Removed from favourites', 'Only your account sees this bookmark.');
    } catch (error) {
      hub.toast('Favourite not saved', error.message, 'error', 5000);
    } finally {
      buttons.forEach((control) => { control.disabled = false; });
    }
  }

  root.addEventListener('click', (event) => {
    const statButton = event.target.closest('[data-notice-stat-filter]');
    if (statButton) {
      const filter = statFilters[statButton.dataset.noticeStatFilter];
      if (!filter) return;
      filter.active = !filter.active;
      updateStatFilters();
      filterNotices({ animate: true });
      return;
    }
    const attachmentToggle = event.target.closest('[data-notice-attachments-toggle]');
    if (attachmentToggle) {
      const card = attachmentToggle.closest('[data-notice-card]');
      const panel = card?.querySelector('[data-notice-attachment-panel]');
      if (!panel) return;
      const id = Number(card.dataset.noticeId || 0);
      const opening = attachmentToggle.getAttribute('aria-expanded') !== 'true';
      panel.getAnimations().forEach((animation) => animation.cancel());
      attachmentToggle.setAttribute('aria-expanded', String(opening));
      if (opening) {
        openAttachmentIds.add(id);
        panel.hidden = false;
        if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
          panel.animate([{ opacity: 0, transform: 'translateY(-5px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, easing: 'ease-out' });
        }
      } else {
        openAttachmentIds.delete(id);
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) panel.hidden = true;
        else {
          const animation = panel.animate([{ opacity: 1, transform: 'translateY(0)' }, { opacity: 0, transform: 'translateY(-5px)' }], { duration: 140, easing: 'ease-in' });
          animation.onfinish = () => { if (attachmentToggle.getAttribute('aria-expanded') === 'false') panel.hidden = true; };
        }
      }
      return;
    }
    const collapseSticky = event.target.closest('[data-sticky-collapse]');
    if (collapseSticky) {
      const article = collapseSticky.closest('[data-notice-sticky]');
      if (article?.hasAttribute('data-live-editing')) {
        hub.toast('Finish editing first', 'Save or cancel the sticky notice before hiding it.');
        return;
      }
      if (article?.dataset.noticeId) void hideStickyWithAnimation(article);
      return;
    }
    if (event.target.closest('[data-sticky-show-all]')) {
      void showAllStickiesWithAnimation();
      return;
    }
    const stickyArticle = event.target.closest('[data-notice-sticky]');
    if (stickyArticle?.querySelector('[data-sticky-text-input]')?.isContentEditable && event.target.closest('.notice-sticky-copy a')) {
      event.preventDefault();
      return;
    }
    const stickyFormat = event.target.closest('[data-sticky-format]');
    if (stickyFormat) return runStickyFormat(stickyFormat.closest('[data-notice-sticky]'), stickyFormat.dataset.stickyFormat);
    const stickyClear = event.target.closest('[data-sticky-clear-format]');
    if (stickyClear) {
      const article = stickyClear.closest('[data-notice-sticky]');
      runStickyFormat(article, 'removeFormat');
      runStickyFormat(article, 'unlink');
      return;
    }
    const stickyLink = event.target.closest('[data-sticky-link]');
    if (stickyLink) {
      const article = stickyLink.closest('[data-notice-sticky]');
      restoreStickySelection(article);
      if (!window.getSelection()?.toString().trim()) {
        hub.toast('Select some text first', 'Highlight the words you want to turn into a link.', 'error', 4000);
        return;
      }
      const entered = window.prompt('Link address', 'https://');
      if (entered === null) return;
      let href = entered.trim();
      if (href && !/^(https?:\/\/|mailto:)/i.test(href)) href = `https://${href}`;
      if (!/^(https?:\/\/|mailto:)[^\s]+$/i.test(href)) {
        hub.toast('Link not added', 'Enter a valid web or email address.', 'error', 4000);
        return;
      }
      runStickyFormat(article, 'createLink', href);
      return;
    }
    const stickyToggle = event.target.closest('[data-sticky-edit-toggle]');
    if (stickyToggle) {
      const article = stickyToggle.closest('[data-notice-sticky]');
      closeStickyMenus(article);
      if (article.hasAttribute('data-live-editing')) return closeStickyInline(article);
      setStickyMenuOpen(article, !article.classList.contains('is-edit-open'));
      return;
    }
    const stickyText = event.target.closest('[data-sticky-edit-text]');
    if (stickyText) return openStickyInline(stickyText.closest('[data-notice-sticky]'), 'text');
    const stickyColours = event.target.closest('[data-sticky-edit-colours]');
    if (stickyColours) return openStickyInline(stickyColours.closest('[data-notice-sticky]'), 'colours');
    const stickyCancel = event.target.closest('[data-sticky-cancel]');
    if (stickyCancel) return closeStickyInline(stickyCancel.closest('[data-notice-sticky]'));
    const stickySaveText = event.target.closest('[data-sticky-save-text]');
    if (stickySaveText) return saveStickyInline(stickySaveText.closest('[data-notice-sticky]'), 'text');
    const stickySaveColours = event.target.closest('[data-sticky-save-colours]');
    if (stickySaveColours) return saveStickyInline(stickySaveColours.closest('[data-notice-sticky]'), 'colours');
    const favourite = event.target.closest('[data-notice-favourite]');
    if (favourite) return void changeFavourite(favourite);
    const edit = event.target.closest('[data-edit-notice]');
    if (edit) return openEditor(byId.get(Number(edit.dataset.editNotice)) || null);
    const linkAuthor = event.target.closest('[data-link-notice-author]');
    if (linkAuthor) return openAuthorLink(linkAuthor);
    const archive = event.target.closest('[data-archive-notice]');
    if (archive) return archiveNotice(archive);
    const replies = event.target.closest('[data-notice-replies]');
    if (replies) return openReplies(Number(replies.dataset.noticeReplies), replies);
    const readers = event.target.closest('[data-notice-readers]');
    if (readers && !readers.disabled) openReadership(Number(readers.dataset.noticeReaders), readers);
  });
  root.addEventListener('change', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (article && event.target.matches('[data-sticky-block-format]')) {
      runStickyFormat(article, 'formatBlock', `<${event.target.value}>`);
      event.target.value = 'p';
      return;
    }
    if (article && event.target.matches('[data-sticky-font-size]')) {
      applyTextSize(article.querySelector('[data-sticky-text-input]'), event.target, () => restoreStickySelection(article), () => {
        rememberStickySelection(article);
        updateStickyTextCount(article);
        updateStickyFormatStates(article);
      });
      return;
    }
    const checkbox = event.target.closest('[data-notice-read]');
    if (checkbox) changeReadStatus(checkbox);
  });
  root.addEventListener('input', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (!article) return;
    if (event.target.matches('[data-sticky-text-input]') || event.target.closest('[data-sticky-text-input]')) {
      updateStickyTextCount(article);
      rememberStickySelection(article);
      updateStickyFormatStates(article);
      return;
    }
    if (event.target.matches('[data-sticky-format-colour]')) {
      runStickyFormat(article, 'foreColor', event.target.value);
      return;
    }
    if (event.target.matches('[data-sticky-background]')) article.style.setProperty('--sticky-bg', event.target.value);
    if (event.target.matches('[data-sticky-text-colour]')) article.style.setProperty('--sticky-fg', event.target.value);
  });
  root.addEventListener('keydown', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (!article || !article.hasAttribute('data-live-editing')) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      closeStickyInline(article);
    } else if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && event.target.closest('[data-sticky-text-input]')) {
      event.preventDefault();
      saveStickyInline(article, 'text');
    }
  });
  root.addEventListener('mousedown', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (!article?.querySelector('[data-sticky-text-input]')?.isContentEditable) return;
    if (event.target.closest('[data-sticky-toolbar] button')) {
      event.preventDefault();
      rememberStickySelection(article);
    } else if (event.target.closest('[data-sticky-toolbar] select,[data-sticky-toolbar] input,[data-sticky-format-colour]')) {
      rememberStickySelection(article);
    }
  });
  root.addEventListener('keyup', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (article && event.target.closest('[data-sticky-text-input]')) {
      rememberStickySelection(article);
      updateStickyFormatStates(article);
    }
  });
  root.addEventListener('mouseup', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (article && event.target.closest('[data-sticky-text-input]')) {
      rememberStickySelection(article);
      updateStickyFormatStates(article);
    }
  });
  root.addEventListener('paste', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    if (!article || !event.target.closest('[data-sticky-text-input]')) return;
    const plainText = event.clipboardData?.getData('text/plain');
    if (plainText === undefined) return;
    event.preventDefault();
    document.execCommand('insertText', false, plainText);
    updateStickyTextCount(article);
  });
  document.addEventListener('pointerdown', (event) => {
    const article = event.target.closest('[data-notice-sticky]');
    closeStickyMenus(article);
  });

  function highlightNotificationNotice(card) {
    if (!card.isConnected || card.closest('[hidden]')) return;
    if (root.classList.contains('notice-view-classic')) {
      card.querySelector('[data-notice-classic-expand][aria-expanded="false"]')?.click();
    }
    hub.highlightNotificationEntry(card);
  }

  if (arrivingNotice && !linkedReplyId) {
    const showArrival = () => window.requestAnimationFrame(() => highlightNotificationNotice(arrivingNotice));
    const whenVisible = () => {
      if (document.hidden) document.addEventListener('visibilitychange', showArrival, { once: true });
      else showArrival();
    };
    if (document.readyState === 'complete') whenVisible();
    else document.addEventListener('DOMContentLoaded', whenVisible, { once: true });
  }
  if (!playground && focusedNoticeId && (linkedReplyId || searchNotice?.source === 'notice_replies')) {
    const button = focusedNotice?.querySelector('[data-notice-replies]');
    const targetReplyId = linkedReplyId || searchNotice.key;
    if (button) openReplies(focusedNoticeId, button, { targetReplyId, highlightReply: Boolean(linkedReplyId && arrivingNotice) });
  }
})();

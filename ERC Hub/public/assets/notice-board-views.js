(() => {
  'use strict';

  // One view controller powers the Playground and a published Classic live board.
  const hub = window.ERCHub;
  const root = document.querySelector('[data-notice-board]');
  if (!hub || !root) return;

  const playground = root.dataset.noticePlayground === '1';
  const bannerTitle = root.querySelector('[data-notice-lab-banner-title]');
  const bannerCopy = root.querySelector('[data-notice-lab-banner-copy]');
  const publishButton = root.querySelector('[data-notice-lab-publish]');
  const viewKey = playground
    ? `erc:notice-board-lab:view:${root.dataset.userId || 'guest'}`
    : `erc:notice-board:live:view:${root.dataset.userId || 'guest'}`;
  let expandedId = null;
  const expansionAnimations = new WeakMap();
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const standardCopy = bannerCopy?.textContent || '';
  let lastLayout = root.dataset.noticeLayout;
  let currentView = playground || lastLayout !== 'columns-v1' ? 'standard' : 'classic';
  try {
    const savedView = window.sessionStorage.getItem(viewKey);
    if (savedView === 'classic' || savedView === 'standard') currentView = savedView;
  }
  catch { /* The view still works without session storage. */ }

  function publishTarget() {
    return currentView === 'classic' ? 'columns-v1' : root.dataset.noticeLayout;
  }

  function layoutName(layout) {
    return layout === 'columns-v1' ? 'Classic column view' : 'Compact header + countdown';
  }

  function closeMenus(except = null) {
    root.querySelectorAll('[data-notice-classic-more][aria-expanded="true"]').forEach((button) => {
      if (button === except) return;
      button.setAttribute('aria-expanded', 'false');
      button.nextElementSibling.hidden = true;
      button.closest('[data-notice-card]')?.classList.remove('is-classic-menu-open');
    });
  }

  function refreshRelativeTimes() {
    root.querySelectorAll('.notice-classic-posted').forEach((time) => {
      const relative = time.querySelector('[data-notice-classic-relative]');
      if (relative) relative.textContent = hub.formatRelative(time.dateTime) || 'Just now';
    });
  }

  function syncExpandedRows() {
    root.querySelectorAll('[data-notice-card]').forEach((card) => {
      setExpanded(card, card.dataset.noticeId === expandedId);
    });
  }

  function applyView(view, animate = false) {
    const viewPicker = root.querySelector('[data-notice-lab-view]');
    currentView = viewPicker && view === 'classic' ? 'classic' : 'standard';
    const classic = currentView === 'classic';
    root.classList.toggle('notice-view-classic', classic);
    if (viewPicker) viewPicker.value = currentView;
    if (bannerTitle) bannerTitle.textContent = root.dataset.noticeLiveLayout === publishTarget()
      ? 'This Notice Board design is live'
      : classic ? 'Preview the Classic column view' : 'Preview the next Notice Board design';
    if (bannerCopy) bannerCopy.textContent = classic
      ? 'Open a row to see and use the full notice. Publishing changes the design only; practice notices and replies stay here.'
      : standardCopy;
    if (publishButton) {
      publishButton.disabled = root.dataset.noticeLiveLayout === publishTarget();
      publishButton.textContent = publishButton.disabled ? 'Design is live' : 'Publish design to live';
    }
    closeMenus();
    root.dispatchEvent(new Event('erc:notice-view-changed'));
    if (animate && !reducedMotion.matches) {
      root.querySelectorAll('[data-notice-card]:not([hidden])').forEach((card, index) => {
        card.animate?.([
          { opacity: .35, transform: 'translateY(7px)' },
          { opacity: 1, transform: 'translateY(0)' },
        ], { duration: 230, delay: Math.min(index, 8) * 24, easing: 'ease-out' });
      });
    }
  }

  function setExpanded(card, expanded, animate = false) {
    const previousAnimation = expansionAnimations.get(card);
    expansionAnimations.delete(card);
    previousAnimation?.cancel();
    card.querySelector('[data-notice-classic-expand][aria-controls]')?.setAttribute('aria-expanded', String(expanded));
    const details = card.querySelector('.notice-card-main');
    if (!animate || reducedMotion.matches || !details?.animate) {
      card.classList.toggle('is-classic-expanded', expanded);
      return;
    }
    if (expanded) card.classList.add('is-classic-expanded');
    const animation = details.animate(expanded ? [
        { opacity: 0, transform: 'translateY(-5px)' },
        { opacity: 1, transform: 'translateY(0)' },
      ] : [
        { opacity: 1, transform: 'translateY(0)' },
        { opacity: 0, transform: 'translateY(-5px)' },
      ], { duration: expanded ? 190 : 150, easing: expanded ? 'ease-out' : 'ease-in' });
    expansionAnimations.set(card, animation);
    const finish = () => {
      if (expansionAnimations.get(card) !== animation) return;
      expansionAnimations.delete(card);
      card.classList.toggle('is-classic-expanded', card.dataset.noticeId === expandedId);
    };
    animation.finished.then(finish, finish);
  }

  function toggleExpanded(card) {
    const id = card?.dataset.noticeId;
    if (!id) return;
    const previousId = expandedId;
    const opening = previousId !== id;
    expandedId = opening ? id : null;
    if (opening && previousId) {
      root.querySelectorAll('[data-notice-card]').forEach((previousCard) => {
        if (previousCard.dataset.noticeId === previousId) setExpanded(previousCard, false, true);
      });
    }
    setExpanded(card, opening, true);
  }

  root.addEventListener('change', (event) => {
    if (!event.target.matches('[data-notice-lab-view]')) return;
    applyView(event.target.value, true);
    try { window.sessionStorage.setItem(viewKey, currentView); }
    catch { /* Keep the view for this page when storage is unavailable. */ }
  });
  root.addEventListener('erc:live-rendered', () => {
    if (!playground && lastLayout !== root.dataset.noticeLayout) {
      lastLayout = root.dataset.noticeLayout;
      currentView = lastLayout === 'columns-v1' ? 'classic' : 'standard';
    }
    syncExpandedRows();
    refreshRelativeTimes();
    applyView(currentView);
  });
  if (playground) root.addEventListener('erc:notice-lab-reset', () => {
    expandedId = null;
    syncExpandedRows();
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('.notice-classic-actions')) closeMenus();
  });
  refreshRelativeTimes();
  window.setInterval(refreshRelativeTimes, 60000);
  applyView(currentView);

  root.addEventListener('click', async (event) => {
    const more = event.target.closest('[data-notice-classic-more]');
    if (more && root.contains(more)) {
      const opening = more.getAttribute('aria-expanded') !== 'true';
      closeMenus();
      more.setAttribute('aria-expanded', String(opening));
      more.nextElementSibling.hidden = !opening;
      more.closest('[data-notice-card]')?.classList.toggle('is-classic-menu-open', opening);
      return;
    }
    const expand = event.target.closest('[data-notice-classic-expand]');
    if (expand && root.contains(expand)) {
      closeMenus();
      toggleExpanded(expand.closest('[data-notice-card]'));
      return;
    }
    const classicRow = event.target.closest('[data-notice-classic-row]');
    if (currentView === 'classic' && classicRow && !event.target.closest('button, a, input, select, label')) {
      const selection = window.getSelection();
      if (selection && !selection.isCollapsed && classicRow.contains(selection.anchorNode)) return;
      closeMenus();
      toggleExpanded(classicRow.closest('[data-notice-card]'));
      return;
    }
    if (event.target.closest('.notice-classic-menu')) closeMenus();
    const publish = event.target.closest('[data-notice-lab-publish]');
    if (publish && root.contains(publish)) {
      const targetLayout = publishTarget();
      if (publish.disabled || root.dataset.noticeLiveLayout === targetLayout) return;
      const designName = layoutName(targetLayout);
      const confirmed = await hub.confirm({
        title: `Publish the ${designName}?`,
        message: `The ${designName} will appear on the live Notice Board for everyone. No playground notices, sticky strips, replies or read marks will be copied to live.`,
        confirmLabel: 'Publish design',
      });
      if (!confirmed) return;
      publish.disabled = true;
      publish.setAttribute('aria-busy', 'true');
      const previousLabel = publish.textContent;
      publish.textContent = 'Publishing design…';
      const status = root.querySelector('[data-notice-lab-publish-status]');
      if (status) status.textContent = 'Publishing the Notice Board design.';
      try {
        const response = await hub.api('/api/admin/notice-board-lab/publish-design', {
          method: 'POST',
          body: {
            expected_live_layout: root.dataset.noticeLiveLayout,
            expected_candidate_layout: targetLayout,
          },
        });
        root.dataset.noticeLiveLayout = response.layout.live_layout;
        applyView(currentView);
        const liveLabel = root.querySelector('.notice-lab-live-design strong');
        if (liveLabel) {
          liveLabel.textContent = designName;
          if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            liveLabel.animate?.([
              { opacity: .3, filter: 'blur(3px)', transform: 'translateY(3px)' },
              { opacity: 1, filter: 'blur(0)', transform: 'translateY(0)' },
            ], { duration: 360, easing: 'ease-out' });
          }
        }
        if (status) status.textContent = `The ${designName} is now live. Practice content was not published.`;
        void window.ERCHubLive?.refresh();
        hub.toast('Notice Board design published', `The ${designName} is live. Practice notices stayed in the Playground.`);
      } catch (error) {
        publish.disabled = false;
        publish.textContent = previousLabel;
        if (status) status.textContent = `The design was not published: ${error.message}`;
        hub.toast('Design not published', error.message, 'error', 5000);
      } finally {
        publish.removeAttribute('aria-busy');
      }
      return;
    }
    const button = event.target.closest('[data-notice-lab-reset]');
    if (!button || !root.contains(button)) return;
    const confirmed = await hub.confirm({
      title: 'Reset the Notice Board Lab?',
      message: 'Your practice notices, replies, read marks and favourites will be replaced with the starting samples. The live Notice Board is not affected.',
      confirmLabel: 'Reset playground',
      danger: true,
    });
    if (!confirmed) return;
    button.disabled = true;
    try {
      await hub.api('/api/admin/playground/notices/reset', { method: 'POST', body: {} });
      root.dispatchEvent(new Event('erc:notice-lab-reset'));
      window.history.replaceState({}, '', hub.url('/admin/playground/notice-board-lab'));
      await window.ERCHubLive?.refresh();
      hub.toast('Playground reset', 'The starting samples are back. The live board is unchanged.');
    } catch (error) {
      hub.toast('Playground not reset', error.message, 'error', 5000);
    } finally {
      button.disabled = false;
    }
  });
})();

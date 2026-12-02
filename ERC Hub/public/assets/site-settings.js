(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-site-settings-page]');
  if (!hub || !root) return;

  const identityForm = root.querySelector('[data-site-identity-form]');
  const sessionForm = root.querySelector('[data-site-session-form]');
  const rotaForm = root.querySelector('[data-site-rota-form]');
  const noticeForm = root.querySelector('[data-site-notice-form]');
  const messageForm = root.querySelector('[data-site-message-form]');
  const brewForm = root.querySelector('[data-site-brew-form]');
  const menuDialog = document.querySelector('[data-site-settings-menu-dialog]');
  const menuForm = menuDialog?.querySelector('[data-site-settings-menu-form]');
  const menuIconField = menuForm?.querySelector('[data-site-menu-icon]');
  if (menuIconField && hub.createIconPicker) menuIconField.append(hub.createIconPicker());
  const navigationCard = root.querySelector('.site-navigation-card');
  const navigationVisibilityStyle = document.querySelector('[data-site-navigation-visibility]');
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  let navigationColours = {};
  try {
    navigationColours = JSON.parse(document.querySelector('[data-site-editor-state]')?.content?.textContent || '{}').navigation_colours || {};
  } catch { /* The controls still work with their default colours. */ }
  let activeRename = null;
  let savingNavigationOrder = false;
  let navigationDrag = null;

  function animateSettingsUI(element, frames, duration = 240, delay = 0) {
    if (!element || reducedMotion.matches || typeof element.animate !== 'function') return Promise.resolve();
    return element.animate(frames, { duration, delay, easing: 'cubic-bezier(.2,.8,.2,1)' }).finished.catch(() => {});
  }

  function updateNavigationStyle(disabledIds) {
    if (!navigationVisibilityStyle) return;
    navigationVisibilityStyle.textContent = (Array.isArray(disabledIds) ? disabledIds : [])
      .filter((id) => /^[a-z0-9-]+$/.test(id))
      .map((id) => `[data-site-nav-id="${id}"] { display: none !important; }`)
      .join('\n');
  }

  function updateNavigationCounts() {
    navigationCard?.querySelectorAll('.site-navigation-groups article').forEach((group) => {
      const items = [...group.querySelectorAll('[data-site-navigation-item][data-nav-toggleable="true"]')];
      const visible = items.filter((item) => item.dataset.navEffectiveEnabled === 'true').length;
      const count = group.querySelector('[data-site-navigation-count]');
      if (count) count.textContent = `${visible} / ${items.length} visible`;
    });
  }

  function updateNavigationItems(disabledIds, effectiveIds) {
    const disabled = new Set(Array.isArray(disabledIds) ? disabledIds : []);
    const effective = new Set(Array.isArray(effectiveIds) ? effectiveIds : []);
    const changed = [];
    navigationCard?.querySelectorAll('[data-site-navigation-item]').forEach((item) => {
      if (item.dataset.navToggleable !== 'true') return;
      const id = item.dataset.navId;
      const enabled = !disabled.has(id);
      const visible = !effective.has(id);
      const wasVisible = item.dataset.navEffectiveEnabled === 'true';
      if (wasVisible !== visible) changed.push({ id, item, visible });
      item.dataset.navEnabled = String(enabled);
      item.dataset.navEffectiveEnabled = String(visible);
      item.classList.toggle('is-disabled', !enabled);
      item.classList.toggle('is-inherited-disabled', enabled && !visible);
      item.querySelector('[data-site-navigation-toggle]')?.setAttribute('aria-pressed', String(enabled));
      const state = item.querySelector('[data-site-navigation-state]');
      if (state) state.textContent = enabled ? (visible ? 'On' : 'Hidden') : 'Off';
    });
    updateNavigationCounts();
    return changed;
  }

  function broadcastNavigationChange() {
    try {
      const channel = new BroadcastChannel('erc-hub-site-editor-v1');
      channel.postMessage({ type: 'navigation-structure' });
      channel.close();
    } catch { /* The current page is still updated without cross-tab support. */ }
  }

  function broadcastEditorUpdate(update) {
    try {
      const channel = new BroadcastChannel('erc-hub-site-editor-v1');
      channel.postMessage(update);
      channel.close();
    } catch { /* Saved settings still apply on the next page load. */ }
  }

  function dividerEndsSection(item) {
    return item.querySelector('[data-site-navigation-break-mode]')?.getAttribute('aria-pressed') !== 'false';
  }

  function applyDividerMode(item, endsSection) {
    const button = item?.querySelector('[data-site-navigation-break-mode]');
    if (!button) return;
    button.setAttribute('aria-pressed', String(endsSection));
    button.querySelector('[data-site-divider-mode-label]').textContent = endsSection ? 'Ends section' : 'Inside section';
    button.title = endsSection
      ? 'Ends section — click to keep the divider and following links inside the preceding section'
      : 'Inside section — click to end the preceding section at this divider';
    const sidebar = document.querySelector(`[data-site-nav-id="${item.dataset.navId}"]`);
    if (sidebar) {
      sidebar.dataset.navDivider = 'true';
      sidebar.dataset.navSectionBreak = String(endsSection);
    }
  }

  document.addEventListener('site-navigation-divider-changed', (event) => {
    const update = event.detail;
    applyDividerMode(navigationCard?.querySelector(`[data-nav-id="${update.id}"]`), update.ends_section);
    updateNavigationItems(update.disabled_navigation, update.effective_disabled_navigation);
    updateNavigationStyle(update.effective_disabled_navigation);
  });

  async function changeDividerMode(item) {
    if (!item || item.dataset.savingDivider === 'true') return;
    const controls = [...item.querySelectorAll('[data-site-navigation-break-mode], [data-site-navigation-toggle], [data-site-navigation-delete]')];
    const endsSection = !dividerEndsSection(item);
    const disabledBefore = controls.map(control => control.disabled);
    item.dataset.savingDivider = 'true';
    controls.forEach(control => { control.disabled = true; });
    try {
      const response = await hub.api(`/api/site-editor/menu/${encodeURIComponent(item.dataset.navId)}/break-mode`, {
        method: 'POST', body: { ends_section: endsSection },
      });
      const saved = response.data.item.ends_section === true;
      applyDividerMode(item, saved);
      updateNavigationItems(response.data.disabled_navigation, response.data.effective_disabled_navigation);
      updateNavigationStyle(response.data.effective_disabled_navigation);
      await animateSettingsUI(item, [
        { opacity: 0.65, transform: 'scale(.96)' }, { opacity: 1, transform: 'scale(1)' },
      ], 220);
      broadcastEditorUpdate({
        type: 'navigation-divider', id: item.dataset.navId, ends_section: saved,
        disabled_navigation: response.data.disabled_navigation,
        effective_disabled_navigation: response.data.effective_disabled_navigation,
      });
      hub.toast('Divider updated', saved
        ? 'This divider ends the preceding section; following links are outside it.'
        : 'This divider and following links stay inside the preceding section and collapse with it.');
    } catch (error) {
      hub.toast('Divider not updated', error.message, 'error', 5000);
    } finally {
      delete item.dataset.savingDivider;
      controls.forEach((control, index) => { control.disabled = disabledBefore[index]; });
    }
  }

  function applyNavigationLabel(item, label) {
    const divider = item.dataset.navKind === 'break';
    const displayLabel = label || (divider ? 'Divider' : '');
    item.dataset.navRawLabel = label;
    item.dataset.navLabel = displayLabel;
    const chipLabel = item.querySelector('[data-site-navigation-label]');
    if (chipLabel) {
      chipLabel.textContent = divider ? label : displayLabel;
      chipLabel.hidden = divider && !label;
    }
    const icon = item.querySelector('[data-site-navigation-divider-icon]');
    icon?.toggleAttribute('hidden', Boolean(label));
    if (divider) {
      const toggle = item.querySelector('[data-site-navigation-toggle]');
      toggle?.setAttribute('aria-label', `Toggle ${displayLabel} break`);
      toggle?.setAttribute('title', displayLabel);
      item.querySelector('[data-site-navigation-break-mode]')?.setAttribute('aria-label', `End preceding section for ${displayLabel}`);
    }
  }

  function syncNavigationLabels() {
    navigationCard?.querySelectorAll('[data-site-navigation-item]').forEach((item) => {
      const sidebar = document.querySelector(`[data-site-nav-id="${item.dataset.navId}"]`);
      const text = sidebar?.querySelector('[data-site-edit-key]');
      if (!text) return;
      item.dataset.navKey = text.dataset.siteEditKey;
      applyNavigationLabel(item, text.textContent.trim());
    });
  }

  function applyNavigationColourToChip(item) {
    const colour = String(navigationColours[item.dataset.navId] || '');
    const valid = /^#[0-9a-f]{6}$/i.test(colour);
    item.classList.toggle('has-custom-nav-colour', valid);
    if (valid) item.style.setProperty('--site-nav-accent', colour);
    else item.style.removeProperty('--site-nav-accent');
    const input = item.querySelector('[data-site-navigation-colour-input]');
    if (input) input.value = valid ? colour : '#168B7A';
    const reset = item.querySelector('[data-site-navigation-colour-reset]');
    if (reset) reset.disabled = !valid;
  }

  syncNavigationLabels();
  navigationCard?.querySelectorAll('[data-site-navigation-item]').forEach(applyNavigationColourToChip);

  function setNavigationEditOpen(edit, open) {
    if (!edit || edit.closest('.is-renaming')) return;
    const wasOpen = edit.classList.contains('is-open');
    if (wasOpen === open) return;
    const options = edit.querySelector('[data-site-navigation-edit-options]');
    options?.getAnimations().forEach((animation) => animation.cancel());
    if (open && options) options.hidden = false;
    if (options) options.inert = !open;
    edit.classList.toggle('is-open', open);
    edit.querySelector('[data-site-navigation-pencil]')?.setAttribute('aria-expanded', String(open));
    if (!open) {
      edit.classList.remove('is-colour-open');
      const tools = edit.querySelector('[data-site-navigation-colour-tools]');
      if (tools) tools.hidden = true;
      edit.dataset.pinned = 'false';
    }
    void animateSettingsUI(options, open
      ? [{ opacity: 0, transform: 'translateY(6px) scale(.94)' }, { opacity: 1, transform: 'translateY(0) scale(1)' }]
      : [{ opacity: 1, transform: 'translateY(0) scale(1)' }, { opacity: 0, transform: 'translateY(6px) scale(.94)' }], 170).then(() => {
      if (!open && options && !edit.classList.contains('is-open')) options.hidden = true;
    });
  }

  function finishNavigationRename(item) {
    if (!item) return;
    const form = item.querySelector('[data-site-navigation-rename]');
    item.classList.remove('is-renaming');
    if (form) form.hidden = true;
    if (activeRename === item) activeRename = null;
  }

  function startNavigationRename(item) {
    if (!item?.dataset.navKey) {
      hub.toast('Text cannot be edited here', 'This menu item has no editable label.', 'error');
      return;
    }
    finishNavigationRename(activeRename);
    navigationCard.querySelectorAll('[data-site-navigation-edit]').forEach((edit) => setNavigationEditOpen(edit, false));
    const form = item.querySelector('[data-site-navigation-rename]');
    const input = form?.querySelector('input');
    if (!form || !input) return;
    activeRename = item;
    input.value = item.dataset.navRawLabel ?? item.dataset.navLabel ?? '';
    input.required = item.dataset.navKind !== 'break';
    input.placeholder = item.dataset.navKind === 'break' ? 'Optional name for this divider' : '';
    form.hidden = false;
    item.classList.add('is-renaming');
    void animateSettingsUI(form, [
      { opacity: 0, transform: 'scaleX(.88)' },
      { opacity: 1, transform: 'scaleX(1)' },
    ], 190);
    input.focus();
    input.select();
  }

  async function saveNavigationColour(item, reset = false) {
    if (!item || item.dataset.savingColour === 'true') return;
    const id = item.dataset.navId;
    const input = item.querySelector('[data-site-navigation-colour-input]');
    if (!id || !input) return;
    item.dataset.savingColour = 'true';
    input.disabled = true;
    try {
      const response = await hub.api('/api/site-editor/navigation/colour', {
        method: 'POST', body: { id, colour: input.value, reset },
      });
      navigationColours = response.data.navigation_colours || {};
      navigationCard.querySelectorAll('[data-site-navigation-item]').forEach(applyNavigationColourToChip);
      hub.siteEditor?.applyNavigationColours(navigationColours);
      broadcastEditorUpdate({ type: 'navigation-colour', navigation_colours: navigationColours });
      void animateSettingsUI(item, [
        { filter: 'brightness(1.13)', transform: 'scale(.95)' },
        { filter: 'brightness(1)', transform: 'scale(1)' },
      ], 230);
      hub.toast(reset ? 'Menu colour reset' : 'Menu colour saved', `${item.dataset.navLabel} has been updated for everyone.`);
    } catch (error) {
      applyNavigationColourToChip(item);
      hub.toast('Menu colour not saved', error.message, 'error', 5000);
    } finally {
      item.dataset.savingColour = 'false';
      input.disabled = false;
    }
  }

  navigationCard?.addEventListener('pointerover', (event) => {
    const edit = event.target.closest('[data-site-navigation-edit]');
    if (edit && !edit.contains(event.relatedTarget)) setNavigationEditOpen(edit, true);
  });
  navigationCard?.addEventListener('pointerout', (event) => {
    const edit = event.target.closest('[data-site-navigation-edit]');
    if (edit && !edit.contains(event.relatedTarget) && (edit.dataset.pinned !== 'true' || event.pointerType !== 'touch') && !edit.classList.contains('is-colour-open')) setNavigationEditOpen(edit, false);
  });
  navigationCard?.addEventListener('focusin', (event) => {
    const edit = event.target.closest('[data-site-navigation-edit]');
    if (edit) setNavigationEditOpen(edit, true);
  });
  navigationCard?.addEventListener('focusout', (event) => {
    const edit = event.target.closest('[data-site-navigation-edit]');
    if (edit && !edit.contains(event.relatedTarget) && edit.dataset.pinned !== 'true' && !edit.matches(':hover')) setNavigationEditOpen(edit, false);
  });
  document.addEventListener('click', (event) => {
    navigationCard?.querySelectorAll('[data-site-navigation-edit][data-pinned="true"]').forEach((edit) => {
      if (!edit.contains(event.target)) setNavigationEditOpen(edit, false);
    });
  });
  navigationCard?.addEventListener('click', (event) => {
    const pencil = event.target.closest('[data-site-navigation-pencil]');
    if (pencil) {
      const edit = pencil.closest('[data-site-navigation-edit]');
      const touch = event.pointerType === 'touch' || window.matchMedia('(hover: none)').matches;
      if (touch) {
        const pin = edit.dataset.pinned !== 'true';
        edit.dataset.pinned = String(pin);
        setNavigationEditOpen(edit, pin);
      } else {
        edit.dataset.pinned = 'false';
        setNavigationEditOpen(edit, true);
      }
      return;
    }
    const text = event.target.closest('[data-site-navigation-text]');
    if (text) return startNavigationRename(text.closest('[data-site-navigation-item]'));
    const colour = event.target.closest('[data-site-navigation-colour-open]');
    if (colour) {
      const edit = colour.closest('[data-site-navigation-edit]');
      const tools = edit.querySelector('[data-site-navigation-colour-tools]');
      edit.dataset.pinned = 'true';
      edit.classList.add('is-open', 'is-colour-open');
      tools.hidden = false;
      void animateSettingsUI(tools, [
        { opacity: 0, transform: 'translateX(-6px)' },
        { opacity: 1, transform: 'translateX(0)' },
      ], 180);
      tools.querySelector('input')?.click();
      return;
    }
    const resetColour = event.target.closest('[data-site-navigation-colour-reset]');
    if (resetColour) void saveNavigationColour(resetColour.closest('[data-site-navigation-item]'), true);
    const cancelRename = event.target.closest('[data-site-navigation-rename-cancel]');
    if (cancelRename) finishNavigationRename(cancelRename.closest('[data-site-navigation-item]'));
  });
  navigationCard?.addEventListener('change', (event) => {
    const input = event.target.closest('[data-site-navigation-colour-input]');
    if (input) void saveNavigationColour(input.closest('[data-site-navigation-item]'));
  });
  navigationCard?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && event.target.closest('[data-site-navigation-rename]')) {
      event.preventDefault();
      finishNavigationRename(event.target.closest('[data-site-navigation-item]'));
    } else if (event.key === 'Escape') {
      const edit = event.target.closest('[data-site-navigation-edit]');
      if (edit) {
        event.preventDefault();
        setNavigationEditOpen(edit, false);
        edit.querySelector('[data-site-navigation-pencil]')?.focus();
      }
    }
  });
  navigationCard?.addEventListener('submit', async (event) => {
    const form = event.target.closest('[data-site-navigation-rename]');
    if (!form) return;
    event.preventDefault();
    const item = form.closest('[data-site-navigation-item]');
    const input = form.querySelector('input');
    const label = input.value.trim().replace(/\s+/g, ' ');
    if (!label && item.dataset.navKind !== 'break') return input.focus();
    if (label === item.dataset.navRawLabel) return finishNavigationRename(item);
    const key = item.dataset.navKey;
    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      const response = await hub.api('/api/site-editor/content', {
        method: 'POST', body: { key, value: label, reset: false },
      });
      const saved = String(response.data.value ?? label);
      hub.siteEditor?.applyContent(key, saved, true);
      applyNavigationLabel(item, saved);
      broadcastEditorUpdate({ type: 'content', key, value: saved, has_override: true });
      finishNavigationRename(item);
      void animateSettingsUI(item, [
        { opacity: .55, filter: 'blur(2px)' }, { opacity: 1, filter: 'blur(0)' },
      ], 230);
      hub.toast('Menu text saved', saved ? `${saved} is now visible across the Hub.` : 'The break is now a plain divider line.');
    } catch (error) {
      hub.toast('Menu text not saved', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  function collectNavigationOrder() {
    return Object.fromEntries([...navigationCard.querySelectorAll('[data-site-navigation-group]')].map((group) => [
      group.dataset.siteNavigationGroup,
      [...group.querySelectorAll(':scope > [data-site-navigation-list] > [data-site-navigation-item]')]
        .map((item) => item.dataset.navId),
    ]));
  }

  function snapshotNavigationLists() {
    return new Map([...navigationCard.querySelectorAll('[data-site-navigation-list]')]
      .map((list) => [list, [...list.children]]));
  }

  function restoreNavigationLists(snapshot) {
    animateNavigationReflow(() => snapshot.forEach((items, list) => list.replaceChildren(...items)));
    updateNavigationCounts();
  }

  function canMoveNavigationInto(item, list) {
    // Use the same portability flags as Interactive Editing, not another list
    // of protected menus. Containers and section headings stay in their group.
    return item.parentElement === list || Boolean(document.querySelector(
      `[data-site-nav-id="${item.dataset.navId}"][data-site-nav-portable="true"]`
    ));
  }

  navigationCard?.querySelectorAll('[data-site-navigation-drag]').forEach((handle) => {
    const item = handle.closest('[data-site-navigation-item]');
    const portable = document.querySelector(`[data-site-nav-id="${item.dataset.navId}"][data-site-nav-portable="true"]`);
    handle.title = portable
      ? 'Drag within or between menus · arrow keys reorder · Alt+arrow keys change menus'
      : 'Drag within this menu · arrow keys reorder';
  });

  async function persistNavigationOrder(restore) {
    if (savingNavigationOrder) return;
    savingNavigationOrder = true;
    try {
      const response = await hub.api('/api/site-editor/navigation', {
        method: 'POST', body: { orders: collectNavigationOrder(), reset: false },
      });
      const navigation = response.data.navigation || {};
      hub.siteEditor?.updateNavigation(navigation);
      updateNavigationItems(response.data.disabled_navigation, response.data.effective_disabled_navigation);
      updateNavigationStyle(response.data.effective_disabled_navigation);
      broadcastEditorUpdate({ type: 'navigation', navigation, effective_disabled_navigation: response.data.effective_disabled_navigation });
      hub.toast('Menu layout saved', 'The new locations and order are now in the navigation.');
    } catch (error) {
      restore();
      hub.toast('Navigation order not saved', error.message, 'error', 5000);
    } finally {
      savingNavigationOrder = false;
    }
  }

  function animateNavigationReflow(change) {
    const items = [...navigationCard.querySelectorAll('[data-site-navigation-item]')];
    const before = new Map(items.map((item) => [item, item.getBoundingClientRect()]));
    items.forEach((item) => item.getAnimations().forEach((animation) => animation.cancel()));
    change();
    if (reducedMotion.matches) return;
    items.forEach((item) => {
      if (item.classList.contains('is-dragging')) return;
      const previous = before.get(item);
      const current = item.getBoundingClientRect();
      const dx = previous.left - current.left;
      const dy = previous.top - current.top;
      if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
      void animateSettingsUI(item, [
        { transform: `translate(${dx}px,${dy}px)` },
        { transform: 'translate(0,0)' },
      ], 180);
    });
  }

  function clearNavigationDropTarget(drag) {
    drag.target?.classList.remove('is-drop-before', 'is-drop-after');
    drag.dropList?.closest('[data-site-navigation-group]')?.classList.remove('is-drop-active');
    drag.target = null;
    drag.dropList = null;
  }

  function positionNavigationDrag(drag) {
    drag.ghost.style.left = `${drag.x - drag.offsetX}px`;
    drag.ghost.style.top = `${drag.y - drag.offsetY}px`;
    clearNavigationDropTarget(drag);
    const beneath = document.elementFromPoint(drag.x, drag.y);
    const group = beneath?.closest('[data-site-navigation-group]');
    const list = group?.querySelector('[data-site-navigation-list]');
    const allowed = list && canMoveNavigationInto(drag.item, list);
    drag.ghost.classList.toggle('is-invalid-drop', !allowed);
    if (!allowed) return;
    drag.dropList = list;
    group.classList.add('is-drop-active');
    const target = beneath.closest('[data-site-navigation-item]');
    if (target === drag.item) return;
    const itemBox = drag.item.getBoundingClientRect();
    if (list === drag.item.parentElement && drag.x >= itemBox.left && drag.x <= itemBox.right
      && drag.y >= itemBox.top && drag.y <= itemBox.bottom) return;
    if (target?.parentElement === list) {
      const rect = target.getBoundingClientRect();
      const vertical = Math.abs(drag.y - (rect.top + rect.height / 2)) > rect.height / 3;
      const after = vertical ? drag.y > rect.top + rect.height / 2 : drag.x > rect.left + rect.width / 2;
      target.classList.add(after ? 'is-drop-after' : 'is-drop-before');
      drag.target = target;
      if ((after && target.nextElementSibling === drag.item) || (!after && target.previousElementSibling === drag.item)) return;
      animateNavigationReflow(() => target[after ? 'after' : 'before'](drag.item));
    } else {
      if (list.lastElementChild === drag.item) return;
      animateNavigationReflow(() => list.append(drag.item));
    }
    updateNavigationCounts();
  }

  function scrollNavigationDrag() {
    const drag = navigationDrag;
    if (!drag?.active) return;
    if (drag.x >= 0 && drag.x <= window.innerWidth && drag.y >= 0 && drag.y <= window.innerHeight) {
      const edge = 55;
      const speed = drag.y < edge ? -Math.ceil((edge - drag.y) / 3)
        : drag.y > window.innerHeight - edge ? Math.ceil((drag.y - window.innerHeight + edge) / 3) : 0;
      if (speed) {
        const before = window.scrollY;
        window.scrollBy(0, speed);
        if (window.scrollY !== before) positionNavigationDrag(drag);
      }
    }
    drag.scrollFrame = requestAnimationFrame(scrollNavigationDrag);
  }

  navigationCard?.addEventListener('pointerdown', (event) => {
    const handle = event.target.closest('[data-site-navigation-drag]');
    if (!handle || handle.disabled || savingNavigationOrder || navigationDrag || (event.pointerType === 'mouse' && event.button !== 0)) return;
    const item = handle.closest('[data-site-navigation-item]');
    const list = item?.parentElement;
    if (!item || !list?.matches('[data-site-navigation-list]')) return;
    event.preventDefault();
    navigationDrag = {
      pointerId: event.pointerId, item, original: snapshotNavigationLists(),
      startX: event.clientX, startY: event.clientY, x: event.clientX, y: event.clientY,
      active: false, ghost: null, target: null, dropList: null, scrollFrame: 0,
    };
    navigationCard.setPointerCapture(event.pointerId);
  });

  document.addEventListener('pointermove', (event) => {
    const drag = navigationDrag;
    if (!drag || drag.pointerId !== event.pointerId) return;
    const dx = event.clientX - drag.startX;
    const dy = event.clientY - drag.startY;
    if (!drag.active && Math.hypot(dx, dy) < 6) return;
    event.preventDefault();
    drag.x = event.clientX;
    drag.y = event.clientY;
    if (!drag.active) {
      drag.active = true;
      const rect = drag.item.getBoundingClientRect();
      drag.offsetX = drag.startX - rect.left;
      drag.offsetY = drag.startY - rect.top;
      drag.ghost = drag.item.cloneNode(true);
      drag.ghost.removeAttribute('data-site-navigation-item');
      drag.ghost.removeAttribute('data-nav-id');
      drag.ghost.classList.add('site-navigation-drag-ghost');
      drag.ghost.setAttribute('aria-hidden', 'true');
      drag.ghost.style.width = `${rect.width}px`;
      drag.ghost.style.height = `${rect.height}px`;
      document.body.append(drag.ghost);
      // Hover controls must not resize chips or shift a neighbouring menu under
      // the pointer midway through a drag, particularly on narrow screens.
      drag.controls = [...navigationCard.querySelectorAll('.site-navigation-edit,.site-navigation-delete')]
        .map((control) => ({ control, width: control.getBoundingClientRect().width, previous: control.style.width }));
      drag.controls.forEach(({ control, width }) => { control.style.width = `${width}px`; });
      drag.item.classList.add('is-dragging');
      navigationCard.classList.add('is-sorting');
      drag.original.forEach((items, list) => {
        list.closest('[data-site-navigation-group]').classList.toggle('is-drop-zone', canMoveNavigationInto(drag.item, list));
      });
      drag.scrollFrame = requestAnimationFrame(scrollNavigationDrag);
    }
    positionNavigationDrag(drag);
  }, { passive: false });

  async function finishNavigationDrag(event, cancelled = false) {
    const drag = navigationDrag;
    if (!drag || drag.pointerId !== event.pointerId) return;
    navigationDrag = null;
    cancelAnimationFrame(drag.scrollFrame);
    if (navigationCard.hasPointerCapture(drag.pointerId)) navigationCard.releasePointerCapture(drag.pointerId);
    drag.ghost?.remove();
    const validDrop = Boolean(drag.dropList);
    clearNavigationDropTarget(drag);
    drag.item.classList.remove('is-dragging');
    navigationCard.classList.remove('is-sorting');
    drag.controls?.forEach(({ control, previous }) => {
      if (previous) control.style.width = previous;
      else control.style.removeProperty('width');
    });
    navigationCard.querySelectorAll('.is-drop-zone').forEach((group) => group.classList.remove('is-drop-zone'));
    if (cancelled || (drag.active && !validDrop)) {
      restoreNavigationLists(drag.original);
      return;
    }
    const changed = [...drag.original].some(([list, items]) => items.length !== list.children.length
      || items.some((item, index) => item !== list.children[index]));
    if (drag.active && changed) {
      await persistNavigationOrder(() => restoreNavigationLists(drag.original));
    }
  }
  document.addEventListener('pointerup', (event) => { void finishNavigationDrag(event); });
  document.addEventListener('pointercancel', (event) => { void finishNavigationDrag(event, true); });
  navigationCard?.addEventListener('lostpointercapture', (event) => { void finishNavigationDrag(event, true); });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !navigationDrag) return;
    event.preventDefault();
    void finishNavigationDrag(navigationDrag, true);
  });
  window.addEventListener('blur', () => {
    if (navigationDrag) void finishNavigationDrag(navigationDrag, true);
  });
  navigationCard?.addEventListener('keydown', (event) => {
    const handle = event.target.closest('[data-site-navigation-drag]');
    if (!handle || handle.disabled || savingNavigationOrder || navigationDrag || !['ArrowLeft', 'ArrowUp', 'ArrowRight', 'ArrowDown'].includes(event.key)) return;
    event.preventDefault();
    const item = handle.closest('[data-site-navigation-item]');
    const list = item.parentElement;
    const before = snapshotNavigationLists();
    const items = [...list.children];
    const index = items.indexOf(item);
    const direction = ['ArrowLeft', 'ArrowUp'].includes(event.key) ? -1 : 1;
    if (event.altKey) {
      const lists = [...before.keys()];
      const destination = lists[lists.indexOf(list) + direction];
      if (!destination || !canMoveNavigationInto(item, destination)) return;
      animateNavigationReflow(() => destination.append(item));
    } else {
      const adjacent = items[index + direction];
      if (!adjacent) return;
      animateNavigationReflow(() => adjacent[direction < 0 ? 'before' : 'after'](item));
    }
    updateNavigationCounts();
    void persistNavigationOrder(() => restoreNavigationLists(before));
    handle.focus({ preventScroll: true });
  });

  navigationCard?.addEventListener('pointerover', (event) => {
    const item = event.target.closest('[data-site-navigation-item]');
    if (!item || item.contains(event.relatedTarget)) return;
    animateSettingsUI(item.querySelector('[data-site-navigation-delete]'), [
      { opacity: 0, transform: 'translateX(-6px)' },
      { opacity: 1, transform: 'translateX(0)' },
    ], 180);
  });
  navigationCard?.addEventListener('focusin', (event) => {
    const remove = event.target.closest('[data-site-navigation-delete]');
    if (remove) animateSettingsUI(remove, [
      { opacity: 0, transform: 'translateX(-6px)' },
      { opacity: 1, transform: 'translateX(0)' },
    ], 180);
  });

  navigationCard?.addEventListener('click', async (event) => {
    const dividerMode = event.target.closest('[data-site-navigation-break-mode]');
    if (dividerMode) {
      await changeDividerMode(dividerMode.closest('[data-site-navigation-item]'));
      return;
    }
    const toggle = event.target.closest('[data-site-navigation-toggle]');
    const remove = event.target.closest('[data-site-navigation-delete]');
    if (!toggle && !remove) return;
    const item = (toggle || remove).closest('[data-site-navigation-item]');
    if (!item) return;
    const id = item.dataset.navId;
    const label = item.dataset.navLabel || id;
    const sidebarItem = document.querySelector(`[data-site-nav-id="${id}"]`);
    const toggleButton = item.querySelector('[data-site-navigation-toggle]');
    const deleteButton = item.querySelector('[data-site-navigation-delete]');

    if (remove) {
      const custom = item.dataset.navCustom === 'true';
      const heading = item.dataset.navKind === 'heading';
      const sectionBreak = item.dataset.navKind === 'break';
      const accepted = await hub.confirm({
        title: `Delete ${label} from navigation?`,
        message: custom
          ? (sectionBreak
            ? (dividerEndsSection(item)
              ? 'This divider will be permanently deleted. Links after it may become part of the preceding section.'
              : 'This divider line will be permanently deleted. Its surrounding links stay in the same section.')
            : (heading
              ? 'This section heading will be permanently deleted. Its menu links will remain in the submenu.'
              : 'This custom menu link will be permanently deleted. The page it points to will not be deleted.'))
          : (heading
            ? 'Only this built-in section heading will be removed. Its menu links will remain in the submenu. Restore default layout brings the heading back.'
            : 'This built-in menu link will be removed. Restore default layout brings it back; the page itself is not deleted.'),
        confirmLabel: sectionBreak ? 'Delete break' : (heading ? 'Delete heading' : 'Delete link'),
        danger: true,
      });
      if (!accepted) return;
      if (toggleButton) toggleButton.disabled = true;
      deleteButton.disabled = true;
      try {
        const response = await hub.api(`/api/site-editor/menu/${encodeURIComponent(id)}/delete`, { method: 'POST', body: {} });
        const width = item.getBoundingClientRect().width;
        await animateSettingsUI(item, [
          { width: `${width}px`, opacity: 1, transform: 'scale(1)' },
          { width: '0px', opacity: 0, transform: 'scale(.82)' },
        ], 260);
        item.remove();
        sidebarItem?.remove();
        updateNavigationStyle(response.data?.effective_disabled_navigation);
        updateNavigationItems(response.data?.disabled_navigation, response.data?.effective_disabled_navigation);
        broadcastNavigationChange();
        hub.toast(sectionBreak ? 'Break deleted' : (heading ? 'Section heading deleted' : 'Menu link deleted'), custom ? `${label} has been removed.` : `${label} has been removed; Restore default layout can bring it back.`);
      } catch (error) {
        if (toggleButton) toggleButton.disabled = false;
        deleteButton.disabled = false;
        hub.toast('Menu item not deleted', error.message, 'error', 5000);
      }
      return;
    }

    const enabled = item.dataset.navEnabled !== 'true';
    toggleButton.disabled = true;
    if (deleteButton) deleteButton.disabled = true;
    try {
      const response = await hub.api(`/api/site-editor/menu/${encodeURIComponent(id)}/enabled`, {
        method: 'POST',
        body: { enabled },
      });
      const changed = updateNavigationItems(response.data?.disabled_navigation, response.data?.effective_disabled_navigation);
      if (changed.some((entry) => entry.visible)) updateNavigationStyle(response.data?.effective_disabled_navigation);
      const animatedChips = new Set([item, ...changed.map((entry) => entry.item)]);
      await Promise.all([
        ...[...animatedChips].map((chip, index) => animateSettingsUI(chip, [
          { opacity: .6, transform: 'scale(.9)' },
          { opacity: 1, transform: 'scale(1)' },
        ], 240, index * 25)),
        ...changed.map((entry, index) => animateSettingsUI(
          document.querySelector(`[data-site-nav-id="${entry.id}"]`),
          entry.visible
            ? [{ opacity: 0, transform: 'translateY(-8px)' }, { opacity: 1, transform: 'translateY(0)' }]
            : [{ opacity: 1, transform: 'translateY(0)' }, { opacity: 0, transform: 'translateY(-8px)' }],
          220,
          index * 25
        )),
      ]);
      updateNavigationStyle(response.data?.effective_disabled_navigation);
      broadcastNavigationChange();
      const section = item.classList.contains('is-heading');
      const sectionBreak = item.dataset.navKind === 'break';
      hub.toast(sectionBreak ? (enabled ? 'Break enabled' : 'Break disabled') : (section ? (enabled ? 'Section enabled' : 'Section disabled') : (enabled ? 'Menu link enabled' : 'Menu link disabled')),
        sectionBreak
          ? `${label} is ${enabled ? 'on' : 'off'}; ${dividerEndsSection(item)
            ? 'links after it stay outside the preceding section.'
            : 'the divider and following links stay inside their section.'}`
          : section
          ? (enabled ? `${label} is visible again; individually disabled links stay off.` : `${label} and its links are hidden from navigation for everyone.`)
          : (enabled && item.dataset.navEffectiveEnabled !== 'true'
            ? `${label} is on, but remains hidden until its section is enabled.`
            : `${label} is ${enabled ? 'visible' : 'hidden'} in navigation for everyone.`));
    } catch (error) {
      hub.toast('Menu link not updated', error.message, 'error', 5000);
    } finally {
      toggleButton.disabled = false;
      if (deleteButton) deleteButton.disabled = false;
    }
  });

  identityForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = identityForm.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      await hub.api('/api/admin/site-settings', {
        method: 'POST',
        body: Object.fromEntries(new FormData(identityForm).entries()),
      });
      hub.toast('Site settings saved', 'The shared workspace wording has been updated.');
      window.setTimeout(() => window.location.reload(), 240);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Settings not saved', error.message, 'error', 5000);
    }
  });

  sessionForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = sessionForm.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      await hub.api('/api/admin/site-settings/session', {
        method: 'POST',
        body: Object.fromEntries(new FormData(sessionForm).entries()),
      });
      hub.toast('Session settings saved', 'The inactivity limit now applies to all accounts.');
      window.setTimeout(() => window.location.reload(), 240);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Session settings not saved', error.message, 'error', 5000);
    }
  });

  rotaForm?.querySelectorAll('[data-rota-size-group]').forEach((group) => {
    const disclosure = hub.createDisclosure?.(group);
    const setOpen = (open) => {
      if (disclosure) disclosure.setOpen(open, { animate: false });
      else group.open = open;
    };
    if (group.dataset.rotaSizeGroup === 'badges' && window.matchMedia('(max-width: 720px)').matches) setOpen(false);
    // A validation failure should reveal its field before the browser focuses it.
    group.addEventListener('invalid', () => setOpen(true), true);
  });

  rotaForm?.querySelectorAll('[data-rota-text-limit-pair]').forEach((pair) => {
    const minimum = pair.querySelector('[data-limit-bound="min"]');
    const maximum = pair.querySelector('[data-limit-bound="max"]');
    const validate = () => maximum.setCustomValidity(
      minimum.value !== '' && maximum.value !== '' && Number(minimum.value) > Number(maximum.value)
        ? 'The maximum must be at least the minimum.' : ''
    );
    pair.addEventListener('input', validate);
    validate();
  });

  rotaForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!rotaForm.reportValidity()) return;
    const submit = rotaForm.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(rotaForm).entries());
    values.rota_temporary_staff_enabled = Boolean(rotaForm.elements.rota_temporary_staff_enabled?.checked);
    values.rota_custom_text_scaling_enabled = Boolean(rotaForm.elements.rota_custom_text_scaling_enabled?.checked);
    submit.disabled = true;
    try {
      await hub.api('/api/admin/site-settings/rota', {
        method: 'POST',
        body: values,
      });
      hub.toast('Rota settings saved', 'Text scaling and limits will update on the next rota live refresh.');
      submit.disabled = false;
    } catch (error) {
      submit.disabled = false;
      hub.toast('Rota settings not saved', error.message, 'error', 5000);
    }
  });

  const calendarForm = root.querySelector('[data-site-event-calendar-form]');
  const strippedCalendar = calendarForm?.elements.namedItem('event_calendar_allow_stripped_access');
  const calendarBadges = calendarForm?.elements.namedItem('event_calendar_show_rota_badges_without_access');
  if (strippedCalendar && calendarBadges) {
    const syncCalendarSwitches = () => {
      calendarBadges.disabled = strippedCalendar.checked;
      if (strippedCalendar.checked) calendarBadges.checked = false;
    };
    strippedCalendar.addEventListener('change', syncCalendarSwitches);
    syncCalendarSwitches();
  }

  const switchForms = [
    ['event-calendar', 'Event Calendar', 'Calendar access and Rota linking settings have been updated.'],
    ['hours-tracker', 'Hours Tracker', 'Peer balances have been recalculated.'],
  ];
  for (const [section, title, savedMessage] of switchForms) {
    const form = root.querySelector(`[data-site-${section}-form]`);
    form?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const submit = form.querySelector('[type="submit"]');
      const values = Object.fromEntries([...form.querySelectorAll('input[type="checkbox"]')]
        .map(input => [input.name, input.checked]));
      submit.disabled = true;
      try {
        await hub.api(`/api/admin/site-settings/${section}`, {method: 'POST', body: values});
        hub.toast(`${title} Settings Saved`, savedMessage);
      } catch (error) {
        hub.toast(`${title} Settings Could Not Be Saved`, error.message, 'error', 5000);
      } finally {
        submit.disabled = false;
      }
    });
  }

  noticeForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = noticeForm.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(noticeForm).entries());
    values.notice_posts_bold = Boolean(noticeForm.elements.notice_posts_bold?.checked);
    values.notice_link_previews = Boolean(noticeForm.elements.notice_link_previews?.checked);
    values.notice_priority_ordering = Boolean(noticeForm.elements.notice_priority_ordering?.checked);
    values.notice_attachments_enabled = !noticeForm.elements.notice_attachments_disabled?.checked;
    delete values.notice_attachments_disabled;
    submit.disabled = true;
    try {
      await hub.api('/api/admin/site-settings/notice-board', {
        method: 'POST',
        body: values,
      });
      hub.toast('Notice Board settings saved', 'The new display and posting defaults are now live.');
      window.setTimeout(() => window.location.reload(), 240);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Notice Board settings not saved', error.message, 'error', 5000);
    }
  });

  messageForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = messageForm.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(messageForm).entries());
    values.message_allow_delete = Boolean(messageForm.elements.message_allow_delete?.checked);
    values.message_allow_edit = Boolean(messageForm.elements.message_allow_edit?.checked);
    values.message_groups_on_approval = Boolean(messageForm.elements.message_groups_on_approval?.checked);
    values.message_image_uploads_enabled = !messageForm.elements.message_image_uploads_disabled?.checked;
    values.message_link_previews = Boolean(messageForm.elements.message_link_previews?.checked);
    delete values.message_image_uploads_disabled;
    submit.disabled = true;
    try {
      await hub.api('/api/admin/site-settings/private-messages', {
        method: 'POST',
        body: values,
      });
      hub.toast('Private Message settings saved', 'The message permissions, link and attachment settings are now live.');
      window.setTimeout(() => window.location.reload(), 240);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Private Message settings not saved', error.message, 'error', 5000);
    }
  });

  brewForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = brewForm.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(brewForm).entries());
    values.brew_quick_entry_model_enabled = Boolean(brewForm.elements.brew_quick_entry_model_enabled?.checked);
    submit.disabled = true;
    try {
      await hub.api('/api/admin/site-settings/brew-fund', {
        method: 'POST',
        body: values,
      });
      hub.toast('Brew Fund settings saved', 'The guide and count preview settings are now live.');
      window.setTimeout(() => window.location.reload(), 240);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Brew Fund settings not saved', error.message, 'error', 5000);
    }
  });

  const attachmentStores = {
    'notice-board': {
      endpoint: '/api/admin/site-settings/notice-board/attachments/delete-all',
      label: 'Notice Board',
      message: 'This permanently removes every currently stored photo, audio, video and file attachment from the Notice Board, including archived notices. Notice text, replies and read receipts remain. Private-message attachments are not affected. This cannot be undone.',
      success: 'Notice Board attachments deleted',
    },
    'private-messages': {
      endpoint: '/api/admin/site-settings/private-messages/images/delete-all',
      label: 'private-message',
      message: 'This removes every currently stored private-message attachment for both people in each chat. Message text and expired-attachment placeholders remain. Notice Board attachments are not affected. This cannot be undone.',
      success: 'Private attachments deleted',
    },
  };
  const storageSizeLabel = (bytes) => bytes >= 1048576
    ? `${(bytes / 1048576).toFixed(1)} MB`
    : bytes >= 1024 ? `${(bytes / 1024).toFixed(1)} KB` : `${bytes} B`;

  root.querySelectorAll('[data-delete-attachments]').forEach((button) => {
    const config = attachmentStores[button.dataset.deleteAttachments];
    const storage = button.closest('form')?.querySelector('[data-attachment-storage]');
    if (!config || !storage) return;
    let deleting = false;
    button.addEventListener('click', async () => {
      if (deleting || button.disabled) return;
      deleting = true;
      button.disabled = true;
      const attachmentCount = Number(storage.dataset.attachmentCount || 0);
      try {
        const accepted = await hub.confirm({
          title: `Permanently delete ${attachmentCount || 'all'} ${config.label} attachment${attachmentCount === 1 ? '' : 's'}?`,
          message: config.message,
          confirmLabel: 'Delete All Attachments',
          danger: true,
        });
        if (!accepted) return;
        const response = await hub.api(config.endpoint, { method: 'POST', body: {} });
        const result = response.data;
        const remaining = Number(result.remaining.attachment_count ?? result.remaining.image_count ?? 0);
        storage.dataset.attachmentCount = String(remaining);
        storage.querySelector('[data-attachment-storage-count]').textContent = `${remaining} attachment${remaining === 1 ? '' : 's'}`;
        storage.querySelector('[data-attachment-storage-size]').textContent = `${storageSizeLabel(Number(result.remaining.byte_size || 0))} currently stored`;
        const deleted = Number(result.purged || 0);
        const releasedLabel = storageSizeLabel(Number(result.bytes_released || 0));
        const message = `${deleted} attachment${deleted === 1 ? '' : 's'} removed · ${releasedLabel} released.`;
        hub.toast(remaining ? 'Attachment cleanup completed' : config.success,
          remaining ? `${message} ${remaining} attachment${remaining === 1 ? '' : 's'} remain stored.` : message,
          remaining ? 'warning' : 'success');
        await animateSettingsUI(storage, [{ opacity: 0.5 }, { opacity: 1 }]);
      } catch (error) {
        hub.toast('Attachments not deleted', error.message, 'error', 5000);
      } finally {
        deleting = false;
        button.disabled = Number(storage.dataset.attachmentCount || 0) === 0;
      }
    });
  });

  function updateNavigationCreateLabels() {
    if (!menuForm || !menuDialog) return;
    const heading = menuForm.dataset.kind === 'heading';
    const sectionBreak = heading && menuForm.elements.break.checked;
    const endsSection = menuForm.elements.ends_section.checked;
    const modeOption = menuDialog.querySelector('[data-site-menu-ends-section]');
    modeOption.hidden = !sectionBreak;
    menuForm.elements.ends_section.disabled = !sectionBreak;
    menuDialog.querySelector('[data-site-menu-title]').textContent = sectionBreak ? 'Add a divider' : (heading ? 'Add a section heading' : 'Add a menu link');
    menuDialog.querySelector('[data-site-menu-description]').textContent = sectionBreak
      ? (endsSection
        ? 'End the preceding collapsible section, leaving the following links ungrouped until another heading.'
        : 'Add a visual divider without ending the preceding collapsible section. It collapses with that section.')
      : (heading
        ? 'Group links within a submenu. Drag the new heading into place after adding it.'
        : 'Add it to the top level or directly inside an existing submenu.');
    menuDialog.querySelector('[data-site-menu-name-label]').textContent = sectionBreak ? 'Divider name (optional)' : (heading ? 'Heading name' : 'Menu name');
    menuForm.elements.label.required = !sectionBreak;
    menuForm.elements.label.placeholder = sectionBreak ? 'Leave blank for a plain divider line' : (heading ? 'For example: Other tools' : 'For example: Policies');
    menuDialog.querySelector('[data-site-menu-submit]').textContent = sectionBreak ? 'Add divider' : (heading ? 'Add Heading' : 'Add Menu Link');
  }

  function openNavigationCreate(kind) {
    if (!menuForm || !menuDialog) return;
    menuForm.reset();
    const heading = kind === 'heading';
    menuForm.dataset.kind = heading ? 'heading' : 'link';
    const destination = menuDialog.querySelector('[data-site-menu-destination]');
    menuDialog.querySelector('[data-site-menu-break]').hidden = !heading;
    destination.hidden = heading;
    menuIconField.hidden = heading;
    menuForm.elements.url.disabled = heading;
    menuForm.elements.url.required = !heading;
    const icon = menuForm.elements.namedItem('icon_name');
    if (icon) icon.disabled = heading;
    const mainOption = menuForm.elements.list.querySelector('option[value="main"]');
    if (mainOption) mainOption.disabled = heading;
    menuForm.elements.list.value = heading ? 'tools' : 'main';
    updateNavigationCreateLabels();
    hub.showDialog(menuDialog);
    window.setTimeout(() => menuForm.elements.label.focus(), 40);
  }

  root.querySelector('[data-add-site-menu]')?.addEventListener('click', () => openNavigationCreate('link'));
  root.querySelector('[data-add-site-heading]')?.addEventListener('click', () => openNavigationCreate('heading'));
  menuForm?.elements.break.addEventListener('change', updateNavigationCreateLabels);
  menuForm?.elements.ends_section.addEventListener('change', updateNavigationCreateLabels);

  menuForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = menuForm.querySelector('[type="submit"]');
    submit.disabled = true;
    const values = Object.fromEntries(new FormData(menuForm).entries());
    values.kind = menuForm.dataset.kind || 'link';
    values.break = values.kind === 'heading' && menuForm.elements.break.checked;
    values.ends_section = menuForm.elements.ends_section.checked;
    try {
      await hub.api('/api/site-editor/menu', { method: 'POST', body: values });
      hub.closeDialog(menuDialog);
      hub.toast(values.break ? (String(values.label).trim() ? 'Named break added' : 'Divider added') : (values.kind === 'heading' ? 'Section heading added' : 'Menu link added'), `${String(values.label).trim() || 'Divider'} is now in the ${values.list === 'main' ? 'main sidebar' : `${values.list} submenu`}.`);
      window.setTimeout(() => window.location.reload(), 260);
    } catch (error) {
      submit.disabled = false;
      hub.toast(values.break ? 'Break not added' : (values.kind === 'heading' ? 'Heading not added' : 'Menu not added'), error.message, 'error', 5000);
    }
  });

  root.querySelector('[data-open-interactive-edit]')?.addEventListener('click', () => {
    try { sessionStorage.setItem('erc-hub:site-edit-mode', '1'); } catch { /* navigation still works */ }
    window.location.assign(hub.url('/dashboard'));
  });

  root.querySelector('[data-reset-site-navigation]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    if (!window.confirm('Restore the default menu locations, order, sizes and enabled links? Custom links and section headings will remain available.')) return;
    button.disabled = true;
    try {
      await hub.api('/api/site-editor/navigation', { method: 'POST', body: { reset: true } });
      hub.toast('Menu layout restored', 'The default sidebar structure is active again.');
      window.setTimeout(() => window.location.reload(), 240);
    } catch (error) {
      button.disabled = false;
      hub.toast('Layout not restored', error.message, 'error', 5000);
    }
  });
})();

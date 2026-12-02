(() => {
  'use strict';

  const hub = window.ERCHub;
  const body = document.body;
  const stateTemplate = document.querySelector('[data-site-editor-state]');
  if (!hub || !stateTemplate) return;

  let state = {
    can_edit: false,
    content: {},
    navigation: {},
    navigation_defaults: {},
    custom_navigation: [],
    hidden_navigation: [],
    disabled_navigation: [],
    effective_disabled_navigation: [],
    navigation_sizes: {},
    navigation_colours: {},
    text_sizes: {},
    text_bold: {},
  };
  try {
    state = { ...state, ...JSON.parse(stateTemplate.content?.textContent || '{}') };
  } catch {
    // Source wording and navigation remain the safe fallback.
  }
  if (!state.navigation_sizes || typeof state.navigation_sizes !== 'object' || Array.isArray(state.navigation_sizes)) {
    state.navigation_sizes = {};
  }
  if (!state.navigation_colours || typeof state.navigation_colours !== 'object' || Array.isArray(state.navigation_colours)) {
    state.navigation_colours = {};
  }
  if (!state.text_sizes || typeof state.text_sizes !== 'object' || Array.isArray(state.text_sizes)) {
    state.text_sizes = {};
  }
  if (!state.text_bold || typeof state.text_bold !== 'object' || Array.isArray(state.text_bold)) {
    state.text_bold = {};
  }
  function stableTextStyleKey(key) {
    const stable = key.replace(/\.button-rota-cell-button(?:-[^.]+)?(?=\.|$)/g, part =>
      part.replace(/-(?:has-shift-note|cell-saving|cell-error|is-selected|is-copy-source|selection-(?:top|right|bottom|left))(?=-|$)/g, ''))
      .replace(/(\.span-cell-shift)-pending(?=\.|$)/g, '$1');
    if (!stable.startsWith('generated.rota.') || !stable.endsWith('.span-cell-shift')) return stable;
    return stable.replace(/\.div-shift-cell(?:-[^.]+)?(?=\.|$)/g, part =>
      part.replace(/-(?:bank-holiday|weekend|today|custom-day-colour|position-change-date-column|position-change-cell|position-outside-period|filtered)(?=-|$)/g, ''));
  }
  // Day highlighting, notes, save/selection feedback and Awaiting Reply do not
  // change a shift label's text role. Holiday badges and text notes keep theirs.
  // Keep legacy settings usable; an explicit normal-shift style takes precedence.
  for (const styles of [state.text_sizes, state.text_bold]) {
    Object.entries(styles).forEach(([key, value]) => {
      const stableKey = stableTextStyleKey(key);
      if (stableKey !== key && !Object.prototype.hasOwnProperty.call(styles, stableKey)) styles[stableKey] = value;
    });
  }

  const canEdit = body.dataset.canEditSite === '1' && Boolean(state.can_edit);
  const navigationSizeSteps = [80, 90, 100, 110, 120, 130, 140];
  const textSizeSteps = [80, 90, 100, 110, 125, 140, 160, 180, 200];
  const toggle = document.querySelector('[data-site-editor-toggle]');
  const editableByKey = new Map();
  const defaultByKey = new Map();
  const editableElementsSeen = new WeakSet();
  let editMode = false;
  let activeEditable = null;
  let editStartValue = '';
  let selectedNavigationItem = null;
  let draggedNavigationItem = null;
  let draggedNavigationList = null;
  let savingNavigation = false;
  let savingNavigationSize = false;
  let editorDock = null;
  let editorStatus = null;
  let moveUpButton = null;
  let moveDownButton = null;
  let deleteMenuButton = null;
  let menuDialog = null;
  let menuForm = null;
  let inlineToolbar = null;
  let inlineSizeControls = null;
  let inlineSizeDownButton = null;
  let inlineSizeValueButton = null;
  let inlineSizeUpButton = null;
  let inlineBoldButton = null;
  let activeNavigationSizeItem = null;
  let generatedSizeToolbar = null;
  let generatedSizeDownButton = null;
  let generatedSizeValueButton = null;
  let generatedSizeUpButton = null;
  let generatedBoldButton = null;
  let activeGeneratedSizeItem = null;
  let savingGeneratedSize = false;
  let savingTextBold = false;
  let activeEditorDialog = null;
  const generatedSizeElements = new Map();
  const generatedSizeDefaults = new WeakMap();
  const textBoldDefaults = new WeakMap();
  let broadcast = null;

  function make(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  }

  function rememberTextBoldDefault(element) {
    if (!(element instanceof HTMLElement) || textBoldDefaults.has(element)) return;
    const computedWeight = Number.parseInt(getComputedStyle(element).fontWeight, 10);
    textBoldDefaults.set(element, {
      computedWeight: Number.isFinite(computedWeight) ? computedWeight : 400,
      inlineValue: element.style.getPropertyValue('font-weight'),
      inlinePriority: element.style.getPropertyPriority('font-weight'),
    });
  }

  function textElementsForBoldKey(key) {
    const elements = new Set(generatedSizeElements.get(key) || []);
    (editableByKey.get(key) || []).forEach((element) => elements.add(element));
    return elements;
  }

  function restoreTextBold(element) {
    const original = textBoldDefaults.get(element);
    if (!original) return;
    if (original.inlineValue) {
      element.style.setProperty('font-weight', original.inlineValue, original.inlinePriority);
    } else {
      element.style.removeProperty('font-weight');
    }
    element.style.removeProperty('-webkit-text-stroke-width');
    delete element.dataset.siteBoldApplied;
  }

  function applyTextBold(key, enabled = state.text_bold[key] === true) {
    textElementsForBoldKey(key).forEach((element) => {
      const original = textBoldDefaults.get(element);
      if (!original) return;
      if (!enabled) {
        restoreTextBold(element);
        return;
      }
      if (element.style.getPropertyValue('font-weight') !== '900' || element.style.getPropertyPriority('font-weight') !== 'important') {
        element.style.setProperty('font-weight', '900', 'important');
      }
      element.style.removeProperty('-webkit-text-stroke-width');
      if (element.dataset.siteBoldApplied !== '1') element.dataset.siteBoldApplied = '1';
    });
  }

  function applyAllTextBold() {
    const keys = new Set([
      ...generatedSizeElements.keys(),
      ...editableByKey.keys(),
      ...Object.keys(state.text_bold || {}),
    ]);
    keys.forEach((key) => applyTextBold(key));
  }

  function rememberEditableElements() {
    document.querySelectorAll('[data-site-edit-key]').forEach((element) => {
      if (editableElementsSeen.has(element)) return;
      const key = element.dataset.siteEditKey;
      if (!key) return;
      editableElementsSeen.add(element);
      if (!editableByKey.has(key)) editableByKey.set(key, []);
      editableByKey.get(key).push(element);
      if (!defaultByKey.has(key)) defaultByKey.set(key, element.textContent.trim());
      rememberTextBoldDefault(element);
      if (Object.prototype.hasOwnProperty.call(state.content || {}, key)) {
        element.textContent = String(state.content[key]);
        element.classList.add('site-content-overridden');
      }
      applyTextBold(key);
    });
  }

  function applyContent(key, value, hasOverride = value !== null && value !== undefined) {
    const elements = editableByKey.get(key) || [];
    const copy = hasOverride ? String(value) : String(defaultByKey.get(key) || '');
    elements.forEach((element) => {
      if (element === activeEditable) return;
      element.textContent = copy;
      element.classList.toggle('site-content-overridden', hasOverride);
      const navigationItem = element.closest('[data-site-nav-id]');
      if (navigationItem) navigationItem.dataset.siteNavLabel = copy;
    });
    if (hasOverride) state.content[key] = copy;
    else delete state.content[key];
  }

  function applyAllContent() {
    editableByKey.forEach((_elements, key) => {
      if (Object.prototype.hasOwnProperty.call(state.content || {}, key)) applyContent(key, state.content[key], true);
    });
  }

  function stableSizePart(element) {
    const ignored = /^(active|ready|selected|unread|pinned|favourite|favorite|open|closed|loading|hidden|is-|template-(?:card|lane)-arriving|template-message-open|priority-|status-|avatar-)/;
    const classes = [...element.classList]
      .filter((name) => !ignored.test(name) && !['has-shift-note', 'cell-saving', 'cell-error'].includes(name)
        && !name.startsWith('selection-')
        && !(name === 'pending' && element.classList.contains('cell-shift')) && !name.startsWith('site-'))
      .slice(0, 3);
    return [element.tagName.toLowerCase(), ...classes].join('-');
  }

  function generatedSizeKey(element) {
    if (element.dataset.siteSizeKey) return stableTextStyleKey(element.dataset.siteSizeKey);
    const parts = [];
    let current = element;
    for (let depth = 0; current && depth < 3; depth += 1) {
      parts.unshift(stableSizePart(current));
      const parent = current.parentElement;
      current = !parent || parent.matches('.page-content,dialog') ? null : parent;
    }
    const page = String(body.dataset.page || 'page').toLowerCase().replace(/[^a-z0-9_-]+/g, '-');
    const signature = parts.join('.').toLowerCase().replace(/[^a-z0-9._-]+/g, '-');
    return stableTextStyleKey(`generated.${page}.${signature}`.slice(0, 160).replace(/[.-]+$/, ''));
  }

  function eligibleGeneratedText(element) {
    if (!(element instanceof HTMLElement)) return false;
    if (element.closest('[data-site-edit-key],.main-nav,.topbar,.sidebar,.site-editor-dock,.site-inline-toolbar,.site-generated-size-toolbar,.site-editor-dialog-toggle,.site-menu-dialog')) return false;
    if (element.matches('.sr-only,[aria-hidden="true"],.person-avatar,.nav-icon,.command-glyph,.ui-chevron')) return false;
    return [...element.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '');
  }

  function restoreGeneratedTextSize(element) {
    const original = generatedSizeDefaults.get(element);
    if (!original) return;
    if (original.inlineValue) {
      element.style.setProperty('font-size', original.inlineValue, original.inlinePriority);
    } else {
      element.style.removeProperty('font-size');
    }
    delete element.dataset.siteSizeApplied;
  }

  function applyGeneratedTextSize(key, size = state.text_sizes[key] ?? null) {
    const elements = generatedSizeElements.get(key) || new Set();
    elements.forEach((element) => {
      if (!element.isConnected) {
        elements.delete(element);
        return;
      }
      const original = generatedSizeDefaults.get(element);
      if (!original) return;
      if (size === null || size === undefined || Number(size) === 100) {
        restoreGeneratedTextSize(element);
        return;
      }
      const pixels = `${Math.max(12, original.computedPixels * Number(size) / 100).toFixed(2)}px`;
      if (element.style.getPropertyValue('font-size') !== pixels || element.style.getPropertyPriority('font-size') !== 'important') {
        element.style.setProperty('font-size', pixels, 'important');
      }
      if (element.dataset.siteSizeApplied !== String(size)) element.dataset.siteSizeApplied = String(size);
    });
    if (elements.size === 0) generatedSizeElements.delete(key);
  }

  function applyAllGeneratedTextSizes() {
    generatedSizeElements.forEach((_elements, key) => applyGeneratedTextSize(key));
  }

  function rememberGeneratedTextElements(root = document) {
    const scopes = root instanceof Element
      ? [root]
      : [...document.querySelectorAll('.page-content,dialog')];
    scopes.forEach((scope) => {
      const candidates = [];
      if (scope.matches?.('h1,h2,h3,h4,p,small,strong,em,time,dt,dd,label,button,a,span')) candidates.push(scope);
      candidates.push(...scope.querySelectorAll('h1,h2,h3,h4,p,small,strong,em,time,dt,dd,label,button,a,span'));
      candidates.forEach((element) => {
        if (!eligibleGeneratedText(element) || element.dataset.siteSizeReady === '1') return;
        const key = generatedSizeKey(element);
        if (!key) return;
        element.dataset.siteSizeKey = key;
        element.dataset.siteSizeReady = '1';
        if (!generatedSizeDefaults.has(element)) {
          generatedSizeDefaults.set(element, {
            computedPixels: Number.parseFloat(getComputedStyle(element).fontSize) || 12,
            inlineValue: element.style.getPropertyValue('font-size'),
            inlinePriority: element.style.getPropertyPriority('font-size'),
          });
        }
        rememberTextBoldDefault(element);
        if (!generatedSizeElements.has(key)) generatedSizeElements.set(key, new Set());
        generatedSizeElements.get(key).add(element);
        applyGeneratedTextSize(key);
        applyTextBold(key);
      });
    });
  }

  function navLists() {
    return [...document.querySelectorAll('[data-site-nav-list]')];
  }

  function directNavigationItems(list) {
    return [...list.children].filter((child) => child.matches('[data-site-nav-id]'));
  }

  function applyNavigation(navigation = state.navigation) {
    const lists = navLists();
    const listsByName = new Map(lists.map((list) => [list.dataset.siteNavList, list]));
    const itemsById = new Map();
    lists.forEach((list) => {
      directNavigationItems(list).forEach((item) => itemsById.set(item.dataset.siteNavId, item));
    });
    const placed = new Set();

    Object.entries(navigation || {}).forEach(([listName, order]) => {
      if (!Array.isArray(order)) return;
      const list = listsByName.get(listName);
      order.forEach((id) => {
        const itemId = String(id);
        if (placed.has(itemId)) return;
        const item = itemsById.get(itemId);
        if (!item) return;
        placed.add(itemId);
        if (list) {
          item.hidden = false;
          list.append(item);
        } else if (item.dataset.siteNavPortable === 'true') {
          // Moving a public link into Admin also removes it from the sidebar for
          // people who do not have an Admin destination list.
          item.hidden = true;
        }
      });
    });

    itemsById.forEach((item, id) => {
      if (!placed.has(id)) item.hidden = false;
    });
  }

  function applyNavigationVisibility(ids = state.effective_disabled_navigation) {
    const style = document.querySelector('[data-site-navigation-visibility]');
    if (!style) return;
    style.textContent = (Array.isArray(ids) ? ids : [])
      .filter((id) => /^[a-z0-9-]+$/.test(id))
      .map((id) => `[data-site-nav-id="${id}"] { display: none !important; }`)
      .join('\n');
  }

  function applyNavigationColours(colours = state.navigation_colours) {
    state.navigation_colours = colours && typeof colours === 'object' ? colours : {};
    document.querySelectorAll('[data-site-nav-id]').forEach((item) => {
      const colour = String(state.navigation_colours[item.dataset.siteNavId] || '');
      const valid = /^#[0-9a-f]{6}$/i.test(colour);
      item.classList.toggle('has-custom-nav-colour', valid);
      if (valid) item.style.setProperty('--site-nav-accent', colour);
      else item.style.removeProperty('--site-nav-accent');
    });
  }

  function updateNavigation(navigation) {
    state.navigation = navigation;
    applyNavigation(state.navigation);
    prepareNavigationHandles();
  }

  function collectNavigation() {
    return Object.fromEntries(navLists().map((list) => [
      list.dataset.siteNavList,
      directNavigationItems(list)
        .map((child) => child.dataset.siteNavId),
    ]));
  }

  function clearNavigationDropState() {
    document.querySelectorAll('.site-nav-drop-target').forEach((target) => target.classList.remove('site-nav-drop-target'));
    document.querySelectorAll('.site-nav-list-drop').forEach((list) => list.classList.remove('site-nav-list-drop'));
  }

  function directDropTarget(eventTarget, list) {
    const target = eventTarget instanceof Element ? eventTarget.closest('[data-site-nav-id]') : null;
    return target?.parentElement === list ? target : null;
  }

  function canDropNavigationInto(list) {
    return Boolean(
      draggedNavigationItem
      && (draggedNavigationList === list || draggedNavigationItem.dataset.siteNavPortable === 'true')
    );
  }

  function normaliseNavigationSize(value) {
    const size = Number(value);
    return navigationSizeSteps.includes(size) ? size : 100;
  }

  function applyNavigationSizes(sizes = state.navigation_sizes) {
    document.querySelectorAll('[data-site-nav-id]').forEach((item) => {
      delete item.dataset.siteNavSize;
    });
    document.querySelectorAll('[data-nav-submenu]').forEach((submenu) => {
      delete submenu.dataset.siteNavSize;
      delete submenu.dataset.siteNavSizeOwner;
    });

    const itemsById = new Map(
      [...document.querySelectorAll('[data-site-nav-id]')]
        .map((item) => [item.dataset.siteNavId, item])
    );
    Object.entries(sizes || {}).forEach(([id, rawSize]) => {
      const size = normaliseNavigationSize(rawSize);
      const item = itemsById.get(String(id));
      if (!item) return;
      item.dataset.siteNavSize = String(size);
      if (item.matches('[data-nav-submenu-group]')) {
        const toggleButton = item.querySelector('[data-nav-submenu-toggle]');
        const submenu = toggleButton
          ? document.getElementById(toggleButton.getAttribute('aria-controls'))
          : null;
        if (submenu) {
          submenu.dataset.siteNavSize = String(size);
          submenu.dataset.siteNavSizeOwner = String(id);
        }
      }
    });
    refreshInlineSizeControls();
  }

  function effectiveNavigationSize(item) {
    if (!item) return 100;
    const ownSize = item.dataset.siteNavSize;
    if (ownSize) return normaliseNavigationSize(ownSize);
    const list = item.parentElement?.closest('[data-site-nav-list]');
    if (list?.dataset.siteNavSize) return normaliseNavigationSize(list.dataset.siteNavSize);
    const group = list?.closest('[data-site-nav-id]');
    return group?.dataset.siteNavSize ? normaliseNavigationSize(group.dataset.siteNavSize) : 100;
  }

  function refreshInlineSizeControls() {
    if (!inlineSizeControls) return;
    const item = activeNavigationSizeItem;
    inlineSizeControls.hidden = !item;
    refreshInlineBoldControl();
    if (!item) return;
    const size = effectiveNavigationSize(item);
    const explicit = Object.prototype.hasOwnProperty.call(state.navigation_sizes || {}, item.dataset.siteNavId || '');
    inlineSizeValueButton.textContent = `${size}%`;
    inlineSizeValueButton.disabled = savingNavigationSize || !explicit;
    inlineSizeValueButton.title = explicit ? 'Restore the inherited menu size' : 'This item is using the inherited menu size';
    inlineSizeDownButton.disabled = savingNavigationSize || size <= navigationSizeSteps[0];
    inlineSizeUpButton.disabled = savingNavigationSize || size >= navigationSizeSteps[navigationSizeSteps.length - 1];
  }

  function refreshInlineBoldControl() {
    if (!inlineBoldButton) return;
    const key = activeEditable?.dataset.siteEditKey || '';
    const enabled = Boolean(key && state.text_bold[key] === true);
    inlineBoldButton.disabled = savingTextBold || !key;
    inlineBoldButton.classList.toggle('active', enabled);
    inlineBoldButton.setAttribute('aria-pressed', String(enabled));
    inlineBoldButton.title = enabled ? 'Remove custom bold formatting' : 'Make this text bold';
  }

  async function changeActiveNavigationSize(direction) {
    const item = activeNavigationSizeItem;
    const id = item?.dataset.siteNavId || '';
    if (!item || !id || savingNavigationSize) return;
    const current = effectiveNavigationSize(item);
    const currentIndex = navigationSizeSteps.indexOf(current);
    const next = navigationSizeSteps[Math.max(0, Math.min(navigationSizeSteps.length - 1, currentIndex + direction))];
    if (!next || next === current) return;
    await saveActiveNavigationSize(id, next, false);
  }

  async function resetActiveNavigationSize() {
    const id = activeNavigationSizeItem?.dataset.siteNavId || '';
    if (!id || savingNavigationSize || !Object.prototype.hasOwnProperty.call(state.navigation_sizes || {}, id)) return;
    await saveActiveNavigationSize(id, 100, true);
  }

  async function saveActiveNavigationSize(id, size, reset) {
    const previous = { ...(state.navigation_sizes || {}) };
    savingNavigationSize = true;
    if (reset) delete state.navigation_sizes[id];
    else state.navigation_sizes[id] = size;
    applyNavigationSizes(state.navigation_sizes);
    setEditorStatus(reset ? 'Restoring the inherited menu size…' : `Saving menu size at ${size}%…`, 'saving');
    try {
      const response = await hub.api('/api/site-editor/navigation/size', {
        method: 'POST',
        body: { id, size, reset },
      });
      state.navigation_sizes = response.data.navigation_sizes || {};
      applyNavigationSizes(state.navigation_sizes);
      broadcast?.postMessage({ type: 'navigation-size', navigation_sizes: state.navigation_sizes });
      setEditorStatus(reset ? 'Inherited menu size restored.' : `Menu size saved at ${size}% for everyone.`, 'success');
    } catch (error) {
      state.navigation_sizes = previous;
      applyNavigationSizes(state.navigation_sizes);
      setEditorStatus('The menu size returned to its last saved setting.', 'error');
      hub.toast('Menu size not saved', error.message, 'error', 5000);
    } finally {
      savingNavigationSize = false;
      refreshInlineSizeControls();
      positionInlineToolbar();
    }
  }

  function setEditorStatus(message, tone = '') {
    if (!editorStatus) return;
    editorStatus.textContent = message;
    editorStatus.dataset.tone = tone;
  }

  function isEditableDialog(dialog) {
    return dialog instanceof HTMLDialogElement
      && dialog.open
      && dialog.matches('.overlay-dialog')
      && dialog !== menuDialog
      && !dialog.classList.contains('site-menu-dialog');
  }

  function updateDialogEditToggle(button) {
    if (!button) return;
    button.setAttribute('aria-pressed', String(editMode));
    button.classList.toggle('active', editMode);
    const label = button.querySelector('strong');
    if (label) label.textContent = editMode ? 'Editing popup' : 'Edit popup';
    button.title = editMode ? 'Turn off popup editing' : 'Edit or resize text in this popup';
  }

  function ensureDialogEditToggle(dialog) {
    if (!isEditableDialog(dialog)) return;
    let button = dialog.querySelector('[data-site-editor-dialog-toggle]');
    if (!button) {
      button = make('button', 'site-editor-dialog-toggle');
      button.type = 'button';
      button.dataset.siteEditorDialogToggle = '1';
      button.setAttribute('aria-label', 'Toggle interactive editing for this popup');
      button.append(make('span', '', '✎'), make('strong', '', 'Edit popup'));
      button.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        setEditMode(!editMode);
      });
      const head = dialog.querySelector('.dialog-head');
      const closeButton = head?.querySelector('.dialog-close');
      if (head && closeButton) closeButton.before(button);
      else if (head) head.append(button);
      else dialog.append(button);
    }
    updateDialogEditToggle(button);
  }

  function hostEditorControls(dialog) {
    const host = dialog || body;
    [editorDock, inlineToolbar, generatedSizeToolbar].forEach((control) => {
      if (control && control.parentElement !== host) host.append(control);
    });
  }

  function syncModalEditorControls(records = []) {
    const allOpenDialogs = [...document.querySelectorAll('dialog[open]')];
    const editableDialogs = allOpenDialogs.filter(isEditableDialog);
    let nextDialog = isEditableDialog(activeEditorDialog) ? activeEditorDialog : null;

    records.forEach((record) => {
      const dialog = record.target;
      if (!(dialog instanceof HTMLDialogElement) || dialog === menuDialog || dialog.classList.contains('site-menu-dialog')) return;
      if (dialog.open) nextDialog = dialog;
      else if (dialog === nextDialog) nextDialog = null;
    });
    if (!nextDialog) nextDialog = editableDialogs.at(-1) || null;

    body.classList.toggle('site-editor-modal-open', allOpenDialogs.length > 0);
    editableDialogs.forEach(ensureDialogEditToggle);

    if (nextDialog !== activeEditorDialog) {
      if (activeEditable && (!nextDialog || !nextDialog.contains(activeEditable))) cancelTextEdit();
      if (activeGeneratedSizeItem && (!nextDialog || !nextDialog.contains(activeGeneratedSizeItem))) finishGeneratedSizeEdit();
      activeEditorDialog?.classList.remove('site-editor-dialog-host');
      activeEditorDialog = nextDialog;
      activeEditorDialog?.classList.add('site-editor-dialog-host');
      hostEditorControls(activeEditorDialog);
      if (activeEditorDialog) rememberGeneratedTextElements(activeEditorDialog);
    }

    document.querySelectorAll('[data-site-editor-dialog-toggle]').forEach(updateDialogEditToggle);
  }

  function buildEditorControls() {
    editorDock = make('aside', 'site-editor-dock');
    editorDock.hidden = true;
    editorDock.setAttribute('aria-label', 'Interactive site edit controls');

    const mark = make('span', 'site-editor-mark', '✦');
    const copy = make('span', 'site-editor-dock-copy');
    copy.append(make('strong', '', 'Site edit mode'));
    editorStatus = make('small', '', 'Edit wording, format module text or manage the sidebar.');
    copy.append(editorStatus);

    const movement = make('span', 'site-editor-move-controls');
    moveUpButton = make('button', '', '↑');
    moveUpButton.type = 'button';
    moveUpButton.title = 'Move selected menu item up';
    moveUpButton.setAttribute('aria-label', 'Move selected menu item up');
    moveUpButton.disabled = true;
    moveDownButton = make('button', '', '↓');
    moveDownButton.type = 'button';
    moveDownButton.title = 'Move selected menu item down';
    moveDownButton.setAttribute('aria-label', 'Move selected menu item down');
    moveDownButton.disabled = true;
    movement.append(moveUpButton, moveDownButton);

    const menuActions = make('span', 'site-editor-menu-controls');
    const addMenuButton = make('button', 'site-editor-menu-button add', 'Add menu');
    addMenuButton.type = 'button';
    addMenuButton.title = 'Add a menu item';
    addMenuButton.setAttribute('aria-label', 'Add a menu item');
    addMenuButton.addEventListener('click', openMenuDialog);
    deleteMenuButton = make('button', 'site-editor-menu-button delete', 'Delete');
    deleteMenuButton.type = 'button';
    deleteMenuButton.title = 'Select a removable menu item first';
    deleteMenuButton.setAttribute('aria-label', 'Delete selected menu item');
    deleteMenuButton.disabled = true;
    deleteMenuButton.addEventListener('click', deleteSelectedNavigation);
    menuActions.append(addMenuButton, deleteMenuButton);

    const resetNavigation = make('button', 'site-editor-dock-button', 'Reset menu layout');
    resetNavigation.type = 'button';
    resetNavigation.addEventListener('click', resetNavigationLayout);
    const done = make('button', 'site-editor-done', 'Done');
    done.type = 'button';
    done.addEventListener('click', () => setEditMode(false));
    editorDock.append(mark, copy, movement, menuActions, resetNavigation, done);
    document.body.append(editorDock);

    buildMenuDialog();

    inlineToolbar = make('div', 'site-inline-toolbar');
    inlineToolbar.hidden = true;
    inlineToolbar.setAttribute('role', 'toolbar');
    inlineToolbar.setAttribute('aria-label', 'Edit selected page text');
    const label = make('span', '', 'EDITING TEXT');
    inlineSizeControls = make('span', 'site-inline-size-controls');
    inlineSizeControls.hidden = true;
    inlineSizeControls.setAttribute('role', 'group');
    inlineSizeControls.setAttribute('aria-label', 'Menu item size');
    inlineSizeDownButton = make('button', 'site-inline-size-step', 'A−');
    inlineSizeDownButton.type = 'button';
    inlineSizeDownButton.title = 'Make this menu item smaller';
    inlineSizeDownButton.setAttribute('aria-label', 'Make this menu item smaller');
    inlineSizeDownButton.addEventListener('click', () => changeActiveNavigationSize(-1));
    inlineSizeValueButton = make('button', 'site-inline-size-value', '100%');
    inlineSizeValueButton.type = 'button';
    inlineSizeValueButton.setAttribute('aria-label', 'Restore inherited menu item size');
    inlineSizeValueButton.addEventListener('click', resetActiveNavigationSize);
    inlineSizeUpButton = make('button', 'site-inline-size-step', 'A+');
    inlineSizeUpButton.type = 'button';
    inlineSizeUpButton.title = 'Make this menu item larger';
    inlineSizeUpButton.setAttribute('aria-label', 'Make this menu item larger');
    inlineSizeUpButton.addEventListener('click', () => changeActiveNavigationSize(1));
    inlineSizeControls.append(inlineSizeDownButton, inlineSizeValueButton, inlineSizeUpButton);
    inlineBoldButton = make('button', 'site-text-bold-toggle', 'B');
    inlineBoldButton.type = 'button';
    inlineBoldButton.title = 'Make this text bold';
    inlineBoldButton.setAttribute('aria-label', 'Toggle bold text');
    inlineBoldButton.setAttribute('aria-pressed', 'false');
    inlineBoldButton.addEventListener('click', toggleInlineTextBold);
    const reset = make('button', '', 'Reset');
    reset.type = 'button';
    reset.addEventListener('click', resetActiveText);
    const cancel = make('button', '', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', cancelTextEdit);
    const save = make('button', 'primary', 'Save');
    save.type = 'button';
    save.addEventListener('click', saveActiveText);
    inlineToolbar.append(label, inlineSizeControls, inlineBoldButton, reset, cancel, save);
    document.body.append(inlineToolbar);

    generatedSizeToolbar = make('div', 'site-generated-size-toolbar');
    generatedSizeToolbar.hidden = true;
    generatedSizeToolbar.setAttribute('role', 'toolbar');
    generatedSizeToolbar.setAttribute('aria-label', 'Format generated module text');
    generatedSizeToolbar.append(make('span', '', 'MODULE TEXT'));
    generatedSizeDownButton = make('button', 'site-generated-size-step', 'A−');
    generatedSizeDownButton.type = 'button';
    generatedSizeDownButton.title = 'Make this kind of text smaller';
    generatedSizeDownButton.addEventListener('click', () => changeGeneratedSize(-1));
    generatedSizeValueButton = make('button', 'site-generated-size-value', '100%');
    generatedSizeValueButton.type = 'button';
    generatedSizeValueButton.title = 'Restore the original size';
    generatedSizeValueButton.addEventListener('click', resetGeneratedSize);
    generatedSizeUpButton = make('button', 'site-generated-size-step', 'A+');
    generatedSizeUpButton.type = 'button';
    generatedSizeUpButton.title = 'Make this kind of text larger';
    generatedSizeUpButton.addEventListener('click', () => changeGeneratedSize(1));
    generatedBoldButton = make('button', 'site-text-bold-toggle', 'B');
    generatedBoldButton.type = 'button';
    generatedBoldButton.title = 'Make this kind of text bold';
    generatedBoldButton.setAttribute('aria-label', 'Toggle bold module text');
    generatedBoldButton.setAttribute('aria-pressed', 'false');
    generatedBoldButton.addEventListener('click', toggleGeneratedTextBold);
    const generatedDone = make('button', 'primary', 'Done');
    generatedDone.type = 'button';
    generatedDone.addEventListener('click', finishGeneratedSizeEdit);
    generatedSizeToolbar.append(generatedSizeDownButton, generatedSizeValueButton, generatedSizeUpButton, generatedBoldButton, generatedDone);
    document.body.append(generatedSizeToolbar);

    moveUpButton.addEventListener('click', () => moveSelectedNavigation(-1));
    moveDownButton.addEventListener('click', () => moveSelectedNavigation(1));
  }

  function buildMenuDialog() {
    menuDialog = make('dialog', 'overlay-dialog site-menu-dialog');
    menuDialog.setAttribute('aria-labelledby', 'site-menu-dialog-title');
    menuForm = make('form', 'site-menu-dialog-shell');
    menuForm.noValidate = true;

    const head = make('header', 'dialog-head');
    const heading = make('div');
    heading.append(make('span', 'dialog-kicker', 'INTERACTIVE NAVIGATION'));
    const title = make('h2', '', 'Add a menu item');
    title.id = 'site-menu-dialog-title';
    heading.append(title, make('p', '', 'Create a link directly in the sidebar without leaving this page.'));
    const close = make('button', 'dialog-close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', 'Close add menu');
    close.addEventListener('click', () => menuDialog.close());
    head.append(heading, close);

    const dialogBody = make('div', 'dialog-body site-menu-dialog-body');
    const nameField = make('label', 'stacked-field');
    nameField.append(document.createTextNode('Menu name'));
    const nameInput = document.createElement('input');
    nameInput.name = 'label';
    nameInput.maxLength = 60;
    nameInput.required = true;
    nameInput.autocomplete = 'off';
    nameInput.placeholder = 'For example: Policies';
    nameField.append(nameInput);

    const destinationField = make('label', 'stacked-field');
    destinationField.append(document.createTextNode('Destination'));
    const destinationInput = document.createElement('input');
    destinationInput.name = 'url';
    destinationInput.maxLength = 255;
    destinationInput.required = true;
    destinationInput.autocomplete = 'off';
    destinationInput.placeholder = '/tools/policies';
    destinationField.append(destinationInput, make('small', '', 'Use an ERC Hub address beginning with /'));

    const row = make('div', 'site-menu-field-row');
    const locationField = make('label', 'stacked-field');
    locationField.append(document.createTextNode('Location'));
    const locationSelect = document.createElement('select');
    locationSelect.name = 'list';
    [
      ['main', 'Main sidebar'],
      ['resources', 'Resources submenu'],
      ['training-menu', 'Training submenu'],
      ['tools', 'Tools submenu'],
      ['logs', 'Logs submenu'],
      ['admin', 'Admin submenu'],
    ].filter(([value]) => document.querySelector(`[data-site-nav-list="${value}"]`)).forEach(([value, label]) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = label;
      locationSelect.append(option);
    });
    locationField.append(locationSelect);

    const iconField = make('label', 'stacked-field');
    iconField.append(document.createTextNode('Icon'));
    const iconInput = document.createElement('input');
    iconInput.name = 'icon';
    iconInput.maxLength = 4;
    iconInput.autocomplete = 'off';
    iconInput.value = '◇';
    iconInput.defaultValue = '◇';
    iconInput.placeholder = '◇';
    iconField.append(iconInput);
    row.append(locationField, iconField);
    dialogBody.append(nameField, destinationField, row);

    const foot = make('footer', 'dialog-foot');
    foot.append(make('span'));
    const spacer = make('span');
    const cancel = make('button', 'button ghost', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', () => menuDialog.close());
    const save = make('button', 'button primary', 'Add menu');
    save.type = 'submit';
    foot.append(spacer, cancel, save);

    menuForm.append(head, dialogBody, foot);
    menuForm.addEventListener('submit', createMenuItem);
    menuDialog.addEventListener('close', () => menuForm.reset());
    menuDialog.append(menuForm);
    document.body.append(menuDialog);
  }

  function openMenuDialog() {
    if (!editMode || !menuDialog || !menuForm) return;
    if (activeEditable) cancelTextEdit();
    finishGeneratedSizeEdit();
    const selectedList = selectedNavigationItem?.parentElement?.closest('[data-site-nav-list]')?.dataset.siteNavList;
    const location = menuForm.elements.namedItem('list');
    if (location instanceof HTMLSelectElement && ['main', 'resources', 'training-menu', 'tools', 'logs', 'admin'].includes(selectedList)) {
      location.value = selectedList;
    }
    hub.showDialog(menuDialog);
    window.requestAnimationFrame(() => menuForm.elements.namedItem('label')?.focus());
  }

  function rememberStructureNotice(message) {
    try {
      sessionStorage.setItem('erc-hub:site-editor-notice', message);
    } catch {
      // The refreshed navigation is the confirmation fallback.
    }
  }

  async function createMenuItem(event) {
    event.preventDefault();
    if (!menuForm || savingNavigation) return;
    const formData = new FormData(menuForm);
    const label = String(formData.get('label') || '').trim();
    const url = String(formData.get('url') || '').trim();
    if (!label || !url) {
      hub.toast('Menu not added', 'Enter both a menu name and destination.', 'error', 5000);
      return;
    }
    const submit = menuForm.querySelector('[type="submit"]');
    if (submit) submit.disabled = true;
    savingNavigation = true;
    setEditorStatus('Adding the new menu…', 'saving');
    try {
      await hub.api('/api/site-editor/menu', {
        method: 'POST',
        body: {
          label,
          url,
          list: String(formData.get('list') || ''),
          icon: String(formData.get('icon') || ''),
        },
      });
      rememberStructureNotice(`${label} was added to the navigation.`);
      broadcast?.postMessage({ type: 'navigation-structure' });
      window.location.reload();
    } catch (error) {
      savingNavigation = false;
      if (submit) submit.disabled = false;
      setEditorStatus('The menu could not be added.', 'error');
      hub.toast('Menu not added', error.message, 'error', 5000);
    }
  }

  function positionInlineToolbar() {
    if (!activeEditable || !inlineToolbar || inlineToolbar.hidden) return;
    const rect = activeEditable.getBoundingClientRect();
    const toolbarRect = inlineToolbar.getBoundingClientRect();
    const left = Math.max(8, Math.min(window.innerWidth - toolbarRect.width - 8, rect.left));
    const below = rect.bottom + 9;
    const top = below + toolbarRect.height <= window.innerHeight - 8
      ? below
      : Math.max(8, rect.top - toolbarRect.height - 9);
    inlineToolbar.style.left = `${Math.round(left)}px`;
    inlineToolbar.style.top = `${Math.round(top)}px`;
  }

  function normaliseTextSize(value) {
    const size = Number(value);
    return textSizeSteps.includes(size) ? size : 100;
  }

  function positionGeneratedSizeToolbar() {
    if (!activeGeneratedSizeItem || !generatedSizeToolbar || generatedSizeToolbar.hidden) return;
    const rect = activeGeneratedSizeItem.getBoundingClientRect();
    const toolbarRect = generatedSizeToolbar.getBoundingClientRect();
    const left = Math.max(8, Math.min(window.innerWidth - toolbarRect.width - 8, rect.left));
    const below = rect.bottom + 9;
    const top = below + toolbarRect.height <= window.innerHeight - 8
      ? below
      : Math.max(8, rect.top - toolbarRect.height - 9);
    generatedSizeToolbar.style.left = `${Math.round(left)}px`;
    generatedSizeToolbar.style.top = `${Math.round(top)}px`;
  }

  function refreshGeneratedSizeToolbar() {
    const key = activeGeneratedSizeItem?.dataset.siteSizeKey || '';
    const size = normaliseTextSize(state.text_sizes[key] ?? 100);
    const explicit = Boolean(key && Object.prototype.hasOwnProperty.call(state.text_sizes, key));
    if (generatedSizeValueButton) {
      generatedSizeValueButton.textContent = `${size}%`;
      generatedSizeValueButton.disabled = savingGeneratedSize || !explicit;
      generatedSizeValueButton.title = explicit ? 'Restore the original size' : 'This text uses its original size';
    }
    if (generatedSizeDownButton) generatedSizeDownButton.disabled = savingGeneratedSize || size <= textSizeSteps[0];
    if (generatedSizeUpButton) generatedSizeUpButton.disabled = savingGeneratedSize || size >= textSizeSteps[textSizeSteps.length - 1];
    if (generatedBoldButton) {
      const enabled = Boolean(key && state.text_bold[key] === true);
      generatedBoldButton.disabled = savingTextBold || !key;
      generatedBoldButton.classList.toggle('active', enabled);
      generatedBoldButton.setAttribute('aria-pressed', String(enabled));
      generatedBoldButton.title = enabled ? 'Remove custom bold formatting' : 'Make this kind of text bold';
    }
  }

  function beginGeneratedSizeEdit(element) {
    if (!editMode || !element?.dataset.siteSizeKey) return;
    if (activeEditable) cancelTextEdit();
    activeGeneratedSizeItem?.classList.remove('site-generated-size-active');
    activeGeneratedSizeItem = element;
    activeGeneratedSizeItem.classList.add('site-generated-size-active');
    generatedSizeToolbar.hidden = false;
    refreshGeneratedSizeToolbar();
    positionGeneratedSizeToolbar();
    setEditorStatus('Resize this generated text or make it bold.', 'active');
  }

  function finishGeneratedSizeEdit() {
    activeGeneratedSizeItem?.classList.remove('site-generated-size-active');
    activeGeneratedSizeItem = null;
    if (generatedSizeToolbar) generatedSizeToolbar.hidden = true;
    if (editMode) setEditorStatus('Edit wording or select generated text to format it.');
  }

  async function changeGeneratedSize(direction) {
    const key = activeGeneratedSizeItem?.dataset.siteSizeKey || '';
    if (!key || savingGeneratedSize) return;
    const current = normaliseTextSize(state.text_sizes[key] ?? 100);
    const index = textSizeSteps.indexOf(current);
    const next = textSizeSteps[Math.max(0, Math.min(textSizeSteps.length - 1, index + direction))];
    if (!next || next === current) return;
    await saveGeneratedSize(key, next, false);
  }

  async function resetGeneratedSize() {
    const key = activeGeneratedSizeItem?.dataset.siteSizeKey || '';
    if (!key || savingGeneratedSize || !Object.prototype.hasOwnProperty.call(state.text_sizes, key)) return;
    await saveGeneratedSize(key, 100, true);
  }

  async function saveGeneratedSize(key, size, reset) {
    const previous = { ...state.text_sizes };
    savingGeneratedSize = true;
    if (reset) delete state.text_sizes[key];
    else state.text_sizes[key] = size;
    applyGeneratedTextSize(key);
    refreshGeneratedSizeToolbar();
    setEditorStatus(reset ? 'Restoring the original text size…' : `Saving this text style at ${size}%…`, 'saving');
    try {
      const response = await hub.api('/api/site-editor/text/size', {
        method: 'POST',
        body: { key, size, reset },
      });
      state.text_sizes = response.data.text_sizes || {};
      applyGeneratedTextSize(key);
      broadcast?.postMessage({ type: 'generated-text-size', text_sizes: state.text_sizes });
      setEditorStatus(reset ? 'Original text size restored.' : `Text size saved at ${size}% for everyone.`, 'success');
    } catch (error) {
      state.text_sizes = previous;
      applyGeneratedTextSize(key);
      setEditorStatus('The text returned to its last saved size.', 'error');
      hub.toast('Text size not saved', error.message, 'error', 5000);
    } finally {
      savingGeneratedSize = false;
      refreshGeneratedSizeToolbar();
      positionGeneratedSizeToolbar();
    }
  }

  async function toggleInlineTextBold() {
    const key = activeEditable?.dataset.siteEditKey || '';
    if (!key || savingTextBold) return;
    await saveTextBold(key, state.text_bold[key] !== true);
  }

  async function toggleGeneratedTextBold() {
    const key = activeGeneratedSizeItem?.dataset.siteSizeKey || '';
    if (!key || savingTextBold) return;
    await saveTextBold(key, state.text_bold[key] !== true);
  }

  async function saveTextBold(key, enabled) {
    const previous = { ...(state.text_bold || {}) };
    savingTextBold = true;
    if (enabled) state.text_bold[key] = true;
    else delete state.text_bold[key];
    applyTextBold(key);
    refreshInlineBoldControl();
    refreshGeneratedSizeToolbar();
    setEditorStatus(enabled ? 'Saving bold formatting…' : 'Restoring the original font weight…', 'saving');
    try {
      const response = await hub.api('/api/site-editor/text/bold', {
        method: 'POST',
        body: { key, bold: enabled, reset: !enabled },
      });
      state.text_bold = response.data.text_bold || {};
      applyTextBold(key);
      broadcast?.postMessage({ type: 'text-bold', text_bold: state.text_bold });
      setEditorStatus(enabled ? 'Bold formatting saved for everyone.' : 'Original font weight restored.', 'success');
    } catch (error) {
      state.text_bold = previous;
      applyTextBold(key);
      setEditorStatus('The text returned to its last saved formatting.', 'error');
      hub.toast('Bold formatting not saved', error.message, 'error', 5000);
    } finally {
      savingTextBold = false;
      refreshInlineBoldControl();
      refreshGeneratedSizeToolbar();
      positionInlineToolbar();
      positionGeneratedSizeToolbar();
    }
  }

  function selectAllText(element) {
    const range = document.createRange();
    range.selectNodeContents(element);
    const selection = window.getSelection();
    if (!selection) return;
    selection.removeAllRanges();
    selection.addRange(range);
  }

  function beginTextEdit(element) {
    if (!editMode || !element?.dataset.siteEditKey) return;
    if (activeEditable === element) return;
    if (activeEditable) cancelTextEdit();
    finishGeneratedSizeEdit();
    activeEditable = element;
    editStartValue = element.textContent.trim();
    element.contentEditable = 'plaintext-only';
    if (element.contentEditable !== 'plaintext-only') element.contentEditable = 'true';
    element.spellcheck = true;
    element.classList.add('site-inline-editing');
    element.setAttribute('role', 'textbox');
    element.setAttribute('aria-label', 'Editable site text');
    activeNavigationSizeItem = element.closest('[data-site-nav-id]');
    inlineToolbar.hidden = false;
    refreshInlineSizeControls();
    element.focus({ preventScroll: true });
    selectAllText(element);
    positionInlineToolbar();
    setEditorStatus('Edit the text, then press Enter or Save.', 'active');
  }

  function finishTextEdit() {
    if (!activeEditable) return;
    activeEditable.contentEditable = 'false';
    activeEditable.spellcheck = false;
    activeEditable.classList.remove('site-inline-editing', 'site-edit-saving');
    activeEditable.removeAttribute('role');
    activeEditable.removeAttribute('aria-label');
    activeEditable = null;
    activeNavigationSizeItem = null;
    editStartValue = '';
    if (inlineToolbar) inlineToolbar.hidden = true;
    setEditorStatus('Edit text or manage the sidebar directly.');
  }

  function cancelTextEdit() {
    if (!activeEditable) return;
    activeEditable.textContent = editStartValue;
    finishTextEdit();
  }

  async function saveActiveText() {
    if (!activeEditable) return;
    const element = activeEditable;
    const key = element.dataset.siteEditKey;
    const value = element.innerText.replace(/\s*\n\s*/g, ' ').trim();
    if (!value) {
      hub.toast('Text not saved', 'Text cannot be blank. Use Reset to restore the original wording.', 'error', 5000);
      return;
    }
    if (value.length > 2000) {
      hub.toast('Text not saved', 'Keep editable text under 2,000 characters.', 'error', 5000);
      return;
    }
    element.textContent = value;
    element.classList.add('site-edit-saving');
    setEditorStatus('Saving this text…', 'saving');
    try {
      const response = await hub.api('/api/site-editor/content', {
        method: 'POST',
        body: { key, value, reset: false },
      });
      finishTextEdit();
      applyContent(key, response.data.value, true);
      broadcast?.postMessage({ type: 'content', key, value: response.data.value, has_override: true });
      hub.toast('Page text updated', 'Everyone will see the new wording.');
    } catch (error) {
      element.classList.remove('site-edit-saving');
      setEditorStatus('The change was not saved.', 'error');
      hub.toast('Text not saved', error.message, 'error', 5000);
    }
  }

  async function resetActiveText() {
    if (!activeEditable) return;
    const element = activeEditable;
    const key = element.dataset.siteEditKey;
    element.classList.add('site-edit-saving');
    setEditorStatus('Restoring the original wording…', 'saving');
    try {
      await hub.api('/api/site-editor/content', {
        method: 'POST',
        body: { key, value: '', reset: true },
      });
      const original = defaultByKey.get(key) || '';
      element.textContent = original;
      finishTextEdit();
      applyContent(key, null, false);
      broadcast?.postMessage({ type: 'content', key, value: null, has_override: false });
      hub.toast('Original text restored', 'The custom wording has been removed.');
    } catch (error) {
      element.classList.remove('site-edit-saving');
      setEditorStatus('The original text could not be restored.', 'error');
      hub.toast('Text not reset', error.message, 'error', 5000);
    }
  }

  function prepareNavigationHandles() {
    document.querySelectorAll('[data-site-nav-id]').forEach((item) => {
      if ([...item.children].some((child) => child.classList.contains('site-nav-handle'))) return;
      const handle = make('span', 'site-nav-handle', '⠿');
      handle.setAttribute('role', 'button');
      handle.setAttribute('tabindex', '0');
      handle.setAttribute('aria-label', `Move ${item.dataset.siteNavId} menu item`);
      handle.title = item.dataset.siteNavPortable === 'true'
        ? 'Drag within or between menu groups · click for arrow controls'
        : 'Drag within this menu group · click for arrow controls';
      handle.draggable = editMode;
      handle.addEventListener('click', (event) => {
        if (!editMode) return;
        event.preventDefault();
        event.stopPropagation();
        selectNavigationItem(item);
      });
      handle.addEventListener('keydown', (event) => {
        if (!editMode || !['Enter', ' '].includes(event.key)) return;
        event.preventDefault();
        selectNavigationItem(item);
      });
      handle.addEventListener('dragstart', (event) => {
        if (!editMode) {
          event.preventDefault();
          return;
        }
        const list = item.parentElement?.closest('[data-site-nav-list]');
        if (!list || item.parentElement !== list) {
          event.preventDefault();
          return;
        }
        draggedNavigationItem = item;
        draggedNavigationList = list;
        item.classList.add('site-nav-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', item.dataset.siteNavId || 'menu-item');
      });
      handle.addEventListener('dragend', () => {
        item.classList.remove('site-nav-dragging');
        draggedNavigationItem = null;
        draggedNavigationList = null;
        clearNavigationDropState();
      });
      item.append(handle);
    });

    navLists().forEach((list) => {
      if (list.dataset.siteDragReady === '1') return;
      list.dataset.siteDragReady = '1';
      list.addEventListener('dragover', (event) => {
        if (!editMode || !canDropNavigationInto(list)) return;
        event.preventDefault();
        event.stopPropagation();
        event.dataTransfer.dropEffect = 'move';
        clearNavigationDropState();
        list.classList.add('site-nav-list-drop');
        const target = directDropTarget(event.target, list);
        if (target && target !== draggedNavigationItem) target.classList.add('site-nav-drop-target');
      });
      list.addEventListener('drop', async (event) => {
        if (!editMode || !canDropNavigationInto(list)) return;
        event.preventDefault();
        event.stopPropagation();
        const item = draggedNavigationItem;
        const target = directDropTarget(event.target, list);
        if (target === item) {
          clearNavigationDropState();
          return;
        }
        if (target) {
          const rect = target.getBoundingClientRect();
          const horizontal = ['flex', 'inline-flex'].includes(getComputedStyle(list).display)
            && getComputedStyle(list).flexDirection.startsWith('row');
          const after = horizontal
            ? event.clientX > rect.left + (rect.width / 2)
            : event.clientY > rect.top + (rect.height / 2);
          target[after ? 'after' : 'before'](item);
        } else {
          list.append(item);
        }
        draggedNavigationList = list;
        clearNavigationDropState();
        selectNavigationItem(item);
        await persistNavigation();
      });
    });
  }

  function selectNavigationItem(item) {
    selectedNavigationItem?.classList.remove('site-nav-selected');
    selectedNavigationItem = item;
    selectedNavigationItem?.classList.add('site-nav-selected');
    const siblings = selectedNavigationItem
      ? [...selectedNavigationItem.parentElement.children].filter((child) => child.matches('[data-site-nav-id]'))
      : [];
    const index = selectedNavigationItem ? siblings.indexOf(selectedNavigationItem) : -1;
    if (moveUpButton) moveUpButton.disabled = index <= 0;
    if (moveDownButton) moveDownButton.disabled = index < 0 || index >= siblings.length - 1;
    const deletable = selectedNavigationItem?.dataset.siteNavDeletable === 'true';
    if (deleteMenuButton) {
      deleteMenuButton.disabled = !deletable;
      deleteMenuButton.title = deletable
        ? `Delete ${selectedNavigationItem?.dataset.siteNavLabel || 'selected menu item'}`
        : 'This essential navigation item is protected';
    }
    if (selectedNavigationItem) {
      setEditorStatus(
        deletable
          ? 'Menu selected. Drag it between groups, edit its text or delete it.'
          : 'Menu selected. Move it or edit its text; this item is protected.',
        'active'
      );
    }
  }

  async function deleteSelectedNavigation() {
    if (!selectedNavigationItem || savingNavigation || selectedNavigationItem.dataset.siteNavDeletable !== 'true') return;
    const id = selectedNavigationItem.dataset.siteNavId || '';
    const label = selectedNavigationItem.dataset.siteNavLabel || 'this menu item';
    const custom = selectedNavigationItem.dataset.siteNavCustom === 'true';
    const confirmed = await hub.confirm({
      title: custom ? `Delete ${label}?` : `Remove ${label} from the menu?`,
      message: custom
        ? 'This custom menu link will be deleted for everyone. Its destination page will not be changed.'
        : 'This built-in link will be hidden for everyone. Reset menu layout can restore it later.',
      confirmLabel: custom ? 'Delete menu' : 'Remove menu',
      danger: true,
    });
    if (!confirmed) return;
    savingNavigation = true;
    setEditorStatus(custom ? 'Deleting the menu…' : 'Removing the menu…', 'saving');
    try {
      await hub.api(`/api/site-editor/menu/${encodeURIComponent(id)}/delete`, { method: 'POST', body: {} });
      rememberStructureNotice(custom ? `${label} was deleted.` : `${label} was removed from the navigation.`);
      broadcast?.postMessage({ type: 'navigation-structure' });
      window.location.reload();
    } catch (error) {
      savingNavigation = false;
      setEditorStatus('The menu could not be changed.', 'error');
      hub.toast('Menu not deleted', error.message, 'error', 5000);
    }
  }

  async function moveSelectedNavigation(direction) {
    if (!selectedNavigationItem || savingNavigation) return;
    const siblings = [...selectedNavigationItem.parentElement.children].filter((child) => child.matches('[data-site-nav-id]'));
    const index = siblings.indexOf(selectedNavigationItem);
    const other = siblings[index + direction];
    if (!other) return;
    if (direction < 0) other.before(selectedNavigationItem);
    else other.after(selectedNavigationItem);
    selectNavigationItem(selectedNavigationItem);
    await persistNavigation();
  }

  async function persistNavigation() {
    if (savingNavigation) return;
    savingNavigation = true;
    const orders = collectNavigation();
    setEditorStatus('Saving menu layout…', 'saving');
    try {
      const response = await hub.api('/api/site-editor/navigation', {
        method: 'POST',
        body: { orders, reset: false },
      });
      state.navigation = response.data.navigation;
      state.effective_disabled_navigation = response.data.effective_disabled_navigation || [];
      applyNavigation(state.navigation);
      applyNavigationVisibility();
      prepareNavigationHandles();
      broadcast?.postMessage({
        type: 'navigation',
        navigation: state.navigation,
        effective_disabled_navigation: state.effective_disabled_navigation,
      });
      setEditorStatus('Menu layout saved for everyone.', 'success');
      if (['resources', 'training-menu', 'tools', 'logs'].includes(body.dataset.page)) {
        rememberStructureNotice('The page modules now match the saved submenu.');
        window.location.reload();
      }
    } catch (error) {
      applyNavigation(state.navigation);
      prepareNavigationHandles();
      hub.toast('Menu layout not saved', error.message, 'error', 5000);
      setEditorStatus('The menu returned to its last saved order.', 'error');
    } finally {
      savingNavigation = false;
      selectNavigationItem(selectedNavigationItem?.isConnected ? selectedNavigationItem : null);
    }
  }

  async function resetNavigationLayout() {
    if (savingNavigation) return;
    const confirmed = await hub.confirm({
      title: 'Reset the menu layout?',
      message: 'All sidebar groups, item sizes, disabled links and removed built-in links will return to their original settings. Custom links will remain.',
      confirmLabel: 'Reset layout',
    });
    if (!confirmed) return;
    savingNavigation = true;
    setEditorStatus('Resetting menu layout…', 'saving');
    try {
      const response = await hub.api('/api/site-editor/navigation', {
        method: 'POST',
        body: { orders: {}, reset: true },
      });
      state.navigation = response.data.navigation;
      state.hidden_navigation = response.data.hidden_navigation || [];
      state.navigation_sizes = response.data.navigation_sizes || {};
      broadcast?.postMessage({ type: 'navigation', navigation: state.navigation });
      broadcast?.postMessage({ type: 'navigation-structure' });
      rememberStructureNotice('The original menu layout and built-in links were restored.');
      window.location.reload();
    } catch (error) {
      hub.toast('Menu layout not reset', error.message, 'error', 5000);
      setEditorStatus('The menu layout could not be reset.', 'error');
    } finally {
      savingNavigation = false;
    }
  }

  function setEditMode(enabled) {
    if (!canEdit) return;
    if (activeEditable) cancelTextEdit();
    finishGeneratedSizeEdit();
    editMode = Boolean(enabled);
    body.classList.toggle('site-edit-mode', editMode);
    toggle?.setAttribute('aria-pressed', String(editMode));
    toggle?.classList.toggle('active', editMode);
    const toggleStrong = toggle?.querySelector('strong');
    if (toggleStrong) toggleStrong.textContent = editMode ? 'Editing site' : 'Edit site';
    if (editorDock) editorDock.hidden = !editMode;
    document.querySelectorAll('[data-site-editor-dialog-toggle]').forEach(updateDialogEditToggle);
    prepareNavigationHandles();
    document.querySelectorAll('.site-nav-handle').forEach((handle) => { handle.draggable = editMode; });
    if (!editMode) {
      if (menuDialog?.open) menuDialog.close();
      selectNavigationItem(null);
    } else if (activeEditorDialog) {
      setEditorStatus('Select popup wording or generated text to edit it.');
    } else {
      setEditorStatus('Edit wording, format generated text, or drag links between sidebar groups.');
    }
    try {
      if (editMode) sessionStorage.setItem('erc-hub:site-edit-mode', '1');
      else sessionStorage.removeItem('erc-hub:site-edit-mode');
    } catch {
      // Mode persistence is a convenience only.
    }
  }

  rememberEditableElements();
  applyAllContent();
  applyNavigation();
  applyNavigationColours();
  applyNavigationSizes();
  rememberGeneratedTextElements();
  applyAllGeneratedTextSizes();
  applyAllTextBold();
  hub.siteEditor = {
    applyNavigationColours, updateNavigation, applyContent,
    refreshText: (scope = document) => {
      rememberEditableElements();
      rememberGeneratedTextElements(scope);
    },
  };

  let generatedSizeScanFrame = 0;
  const generatedSizeObserver = new MutationObserver((records) => {
    if (!records.some((record) => record.addedNodes.length > 0)) return;
    window.cancelAnimationFrame(generatedSizeScanFrame);
    generatedSizeScanFrame = window.requestAnimationFrame(() => {
      rememberEditableElements();
      rememberGeneratedTextElements();
      applyAllTextBold();
    });
  });
  generatedSizeObserver.observe(document.body, { childList: true, subtree: true });

  document.querySelector('[data-live-module]')?.addEventListener('erc:live-rendered', () => {
    rememberEditableElements();
    rememberGeneratedTextElements();
    applyAllGeneratedTextSizes();
    applyAllTextBold();
  });

  if (!canEdit) return;

  buildEditorControls();
  prepareNavigationHandles();
  const modalEditorObserver = new MutationObserver(syncModalEditorControls);
  modalEditorObserver.observe(document.body, {
    attributes: true,
    attributeFilter: ['open'],
    subtree: true,
  });
  syncModalEditorControls();
  try {
    const notice = sessionStorage.getItem('erc-hub:site-editor-notice');
    if (notice) {
      sessionStorage.removeItem('erc-hub:site-editor-notice');
      hub.toast('Navigation updated', notice);
    }
  } catch {
    // The visible navigation is the fallback confirmation.
  }
  toggle?.addEventListener('click', () => setEditMode(!editMode));

  document.addEventListener('click', (event) => {
    if (!editMode || event.target.closest('.site-editor-dock,.site-inline-toolbar,.site-generated-size-toolbar,.site-editor-dialog-toggle,.site-nav-handle')) return;
    if (body.classList.contains('site-editor-modal-open')
      && (!activeEditorDialog || !activeEditorDialog.contains(event.target))) return;
    const editable = event.target.closest('[data-site-edit-key]');
    if (editable) {
      event.preventDefault();
      event.stopPropagation();
      beginTextEdit(editable);
      return;
    }
    const generated = event.target.closest('[data-site-size-key]');
    if (generated) {
      event.preventDefault();
      event.stopPropagation();
      beginGeneratedSizeEdit(generated);
    }
  }, true);

  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === 'e') {
      event.preventDefault();
      if (activeEditable) cancelTextEdit();
      setEditMode(!editMode);
      return;
    }
    if (!activeEditable && !activeGeneratedSizeItem) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (activeEditable) cancelTextEdit();
      else finishGeneratedSizeEdit();
    } else if (activeEditable && event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      event.stopImmediatePropagation();
      saveActiveText();
    }
  }, true);

  document.addEventListener('paste', (event) => {
    if (!activeEditable) return;
    event.preventDefault();
    const plainText = (event.clipboardData?.getData('text/plain') || '').replace(/\s*\n\s*/g, ' ');
    document.execCommand('insertText', false, plainText);
  }, true);
  window.addEventListener('scroll', positionInlineToolbar, true);
  window.addEventListener('scroll', positionGeneratedSizeToolbar, true);
  window.addEventListener('resize', positionInlineToolbar);
  window.addEventListener('resize', positionGeneratedSizeToolbar);

  try {
    broadcast = new BroadcastChannel('erc-hub-site-editor-v1');
    broadcast.addEventListener('message', (event) => {
      const update = event.data || {};
      if (update.type === 'content' && typeof update.key === 'string') {
        applyContent(update.key, update.value, Boolean(update.has_override));
      }
      if (update.type === 'navigation' && update.navigation) {
        state.navigation = update.navigation;
        applyNavigation(state.navigation);
        if (Array.isArray(update.effective_disabled_navigation)) {
          state.effective_disabled_navigation = update.effective_disabled_navigation;
          applyNavigationVisibility();
        }
        prepareNavigationHandles();
        if (['resources', 'training-menu', 'tools', 'logs'].includes(body.dataset.page)) {
          window.location.reload();
          return;
        }
      }
      if (update.type === 'navigation-divider' && /^custom-[a-f0-9]{16}$/.test(update.id)
          && typeof update.ends_section === 'boolean') {
        const divider = state.custom_navigation.find(item => item.id === update.id && item.kind === 'break');
        if (divider) divider.ends_section = update.ends_section;
        const sidebar = document.querySelector(`[data-site-nav-id="${update.id}"]`);
        if (sidebar) {
          sidebar.dataset.navDivider = 'true';
          sidebar.dataset.navSectionBreak = String(update.ends_section);
        }
        if (Array.isArray(update.disabled_navigation)) state.disabled_navigation = update.disabled_navigation;
        if (Array.isArray(update.effective_disabled_navigation)) {
          state.effective_disabled_navigation = update.effective_disabled_navigation;
          applyNavigationVisibility();
        }
        document.dispatchEvent(new CustomEvent('site-navigation-divider-changed', { detail: update }));
        if (['resources', 'training-menu', 'tools', 'logs'].includes(body.dataset.page)) window.location.reload();
      }
      if (update.type === 'navigation-size' && update.navigation_sizes) {
        state.navigation_sizes = update.navigation_sizes;
        applyNavigationSizes(state.navigation_sizes);
      }
      if (update.type === 'navigation-colour' && update.navigation_colours) {
        applyNavigationColours(update.navigation_colours);
      }
      if (update.type === 'generated-text-size' && update.text_sizes) {
        state.text_sizes = update.text_sizes;
        applyAllGeneratedTextSizes();
        refreshGeneratedSizeToolbar();
      }
      if (update.type === 'text-bold' && update.text_bold) {
        state.text_bold = update.text_bold;
        applyAllTextBold();
        refreshInlineBoldControl();
        refreshGeneratedSizeToolbar();
      }
      if (update.type === 'navigation-structure') {
        window.location.reload();
      }
    });
  } catch {
    broadcast = null;
  }

  let restoreMode = false;
  try {
    restoreMode = sessionStorage.getItem('erc-hub:site-edit-mode') === '1';
  } catch {
    restoreMode = false;
  }
  if (restoreMode) setEditMode(true);
})();

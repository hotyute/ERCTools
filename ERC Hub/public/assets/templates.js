(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-template-library]');
  if (!hub || !root) return;

  const workspaceNavigationHost = root.querySelector('[data-workspace-navigation-host]');
  if (workspaceNavigationHost) {
    hub.workspaceNavigation?.request('templates-page', { mode: 'horizontal', host: workspaceNavigationHost, animate: true });
    window.addEventListener('pagehide', () => hub.workspaceNavigation?.release('templates-page', { animate: false }), { once: true });
  }

  let state = { templates: [], categories: [], view: 'active', can_manage: false };
  try {
    state = { ...state, ...JSON.parse(root.querySelector('[data-template-state]')?.content?.textContent || '{}') };
  } catch {
    // The server-rendered board remains usable if optional hydration fails.
  }

  const editorDialog = document.querySelector('[data-template-editor-dialog]');
  const editorForm = editorDialog?.querySelector('[data-template-editor-form]');
  const detailDialog = document.querySelector('[data-template-detail-dialog]');
  const detailBody = detailDialog?.querySelector('[data-template-detail-body]');
  const detailActions = detailDialog?.querySelector('[data-template-detail-actions]');
  const useDialog = document.querySelector('[data-template-use-dialog]');
  const useForm = useDialog?.querySelector('[data-template-use-form]');
  const categoryDeleteDialog = document.querySelector('[data-template-category-delete-dialog]');
  const categoryDeleteForm = categoryDeleteDialog?.querySelector('[data-template-category-delete-form]');
  const categoryColourDialog = document.querySelector('[data-template-category-colour-dialog]');
  const categoryColourForm = categoryColourDialog?.querySelector('[data-template-category-colour-form]');
  const placeholderFields = useDialog?.querySelector('[data-template-placeholder-fields]');
  const output = useDialog?.querySelector('[data-template-output]');
  const search = root.querySelector('[data-template-search]');
  const categoryFilter = root.querySelector('[data-template-category]');
  const favouriteFilter = root.querySelector('[data-template-favourites]');
  const lanes = root.querySelector('[data-template-lanes]');
  const orderStatus = root.querySelector('[data-template-order-status]');
  let currentDetail = null;
  let activeUseTemplate = null;
  let activeDrag = null;
  let activeCategoryDrag = null;
  let activeBoardPan = null;
  let suppressBoardClick = false;
  let orderSaving = false;
  let boardSyncPending = false;
  let boardSyncRunning = false;
  let boardSyncFailures = 0;
  let boardPointerDown = false;
  let boardMutationPending = 0;
  const layoutAnimations = new WeakMap();
  const ghostShakeAnimations = new WeakMap();
  const messageHeightAnimations = new WeakMap();
  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');

  function defaultCategoryName() {
    return state.categories.find((category) => category.is_default)?.name || 'General';
  }

  function el(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  }

  function insertionUnchanged(node, parent, reference) {
    if (node.parentElement !== parent) return false;
    if (reference === node) return true;
    return reference ? node.nextElementSibling === reference : node === parent.lastElementChild;
  }

  function animateLayoutShift(rawNodes, mutate, duration = 185) {
    const nodes = [...new Set(rawNodes)].filter((node) => node?.isConnected);
    const before = new Map();
    nodes.forEach((node) => {
      before.set(node, node.getBoundingClientRect());
      layoutAnimations.get(node)?.cancel();
    });
    mutate();
    const effectiveDuration = reducedMotion?.matches ? Math.min(125, duration) : duration;
    nodes.forEach((node) => {
      if (!node.isConnected) return;
      const first = before.get(node);
      const last = node.getBoundingClientRect();
      const x = first.left - last.left;
      const y = first.top - last.top;
      if (Math.abs(x) < 0.5 && Math.abs(y) < 0.5) return;
      node.classList.add('template-layout-sliding');
      let frame = 0;
      let startedAt = null;
      let cancelled = false;
      const job = {
        cancel() {
          cancelled = true;
          if (frame) window.cancelAnimationFrame(frame);
          if (layoutAnimations.get(node) !== job) return;
          node.style.removeProperty('transform');
          node.classList.remove('template-layout-sliding');
          layoutAnimations.delete(node);
        },
      };
      layoutAnimations.set(node, job);
      node.style.transform = `translate3d(${x}px, ${y}px, 0)`;
      const step = (time) => {
        if (cancelled || layoutAnimations.get(node) !== job) return;
        if (startedAt === null) startedAt = time;
        const progress = Math.min(1, (time - startedAt) / effectiveDuration);
        const eased = 1 - ((1 - progress) ** 3);
        const remaining = 1 - eased;
        node.style.transform = `translate3d(${x * remaining}px, ${y * remaining}px, 0)`;
        if (progress < 1) {
          frame = window.requestAnimationFrame(step);
          return;
        }
        node.style.removeProperty('transform');
        layoutAnimations.delete(node);
        node.classList.remove('template-layout-sliding');
      };
      frame = window.requestAnimationFrame(step);
    });
  }

  function updateDragDirection(drag, clientX, clientY) {
    const x = clientX - drag.directionAnchorX;
    const y = clientY - drag.directionAnchorY;
    if (Math.hypot(x, y) < 4) return;
    drag.primaryAxis = Math.abs(x) >= Math.abs(y) ? 'x' : 'y';
    if (Math.abs(x) >= 2) drag.directionX = Math.sign(x);
    if (Math.abs(y) >= 2) drag.directionY = Math.sign(y);
    drag.directionAnchorX = clientX;
    drag.directionAnchorY = clientY;
  }

  function dragProbe(drag, clientX, clientY) {
    const left = clientX - drag.offsetX;
    const top = clientY - drag.offsetY;
    let xRatio = 0.5;
    let yRatio = 0.5;
    if (drag.primaryAxis === 'x') xRatio = drag.directionX > 0 ? 0.68 : 0.32;
    if (drag.primaryAxis === 'y') yRatio = drag.directionY > 0 ? 0.72 : 0.28;
    return {
      x: left + drag.width * xRatio,
      y: top + drag.height * yRatio,
    };
  }

  function visibleCategoryLanes() {
    return [...lanes.querySelectorAll('[data-template-lane]:not([hidden])')];
  }

  function categoryLaneAt(clientX) {
    const boardRect = lanes.getBoundingClientRect();
    if (clientX < boardRect.left || clientX > boardRect.right) return null;
    const available = visibleCategoryLanes();
    const exact = available.find((lane) => {
      const rect = lane.getBoundingClientRect();
      return clientX >= rect.left && clientX <= rect.right;
    });
    if (exact) return exact;
    return available.reduce((nearest, lane) => {
      const rect = lane.getBoundingClientRect();
      const distance = Math.abs(clientX - (rect.left + rect.width / 2));
      return !nearest || distance < nearest.distance ? { lane, distance } : nearest;
    }, null)?.lane || null;
  }

  function autoScrollBoard(clientX) {
    if (!lanes || lanes.scrollWidth <= lanes.clientWidth) return;
    const rect = lanes.getBoundingClientRect();
    const edge = Math.min(86, Math.max(48, rect.width * 0.09));
    let velocity = 0;
    if (clientX < rect.left + edge) {
      velocity = -Math.ceil(24 * Math.min(1, (rect.left + edge - clientX) / edge));
    } else if (clientX > rect.right - edge) {
      velocity = Math.ceil(24 * Math.min(1, (clientX - (rect.right - edge)) / edge));
    }
    if (velocity) lanes.scrollLeft += velocity;
  }

  lanes?.addEventListener('pointerdown', (event) => {
    if (
      event.button !== 0
      || event.pointerType === 'touch'
      || activeDrag
      || activeCategoryDrag
      || event.target.closest('button,a,input,textarea,select,label,form,[contenteditable="true"]')
    ) return;
    activeBoardPan = {
      pointerId: event.pointerId,
      startX: event.clientX,
      startScrollLeft: lanes.scrollLeft,
      moved: false,
    };
    document.body.classList.add('template-board-pan-active');
    event.preventDefault();
  });

  document.addEventListener('selectstart', (event) => {
    if (activeBoardPan || activeDrag || activeCategoryDrag) event.preventDefault();
  });

  window.addEventListener('pointermove', (event) => {
    if (!activeBoardPan || event.pointerId !== activeBoardPan.pointerId) return;
    const movement = event.clientX - activeBoardPan.startX;
    if (Math.abs(movement) > 3) {
      if (!activeBoardPan.moved) lanes.setPointerCapture?.(event.pointerId);
      activeBoardPan.moved = true;
      lanes.classList.add('template-board-panning');
    }
    if (activeBoardPan.moved) {
      lanes.scrollLeft = activeBoardPan.startScrollLeft - movement;
      event.preventDefault();
    }
  }, { passive: false });

  function finishBoardPan(event) {
    if (!activeBoardPan || (event && event.pointerId !== activeBoardPan.pointerId)) return;
    suppressBoardClick = activeBoardPan.moved;
    try {
      lanes.releasePointerCapture?.(activeBoardPan.pointerId);
    } catch {
      // Pointer capture may already have ended outside the board.
    }
    activeBoardPan = null;
    document.body.classList.remove('template-board-pan-active');
    lanes.classList.remove('template-board-panning');
    if (suppressBoardClick) window.setTimeout(() => { suppressBoardClick = false; }, 0);
  }

  window.addEventListener('pointerup', finishBoardPan);
  window.addEventListener('pointercancel', finishBoardPan);
  window.addEventListener('blur', () => finishBoardPan());
  lanes?.addEventListener('click', (event) => {
    if (!suppressBoardClick) return;
    event.preventDefault();
    event.stopPropagation();
  }, true);

  function shakeHeldItem(ghost, category = false) {
    if (!ghost || typeof Element.prototype.animate !== 'function') return;
    ghostShakeAnimations.get(ghost)?.cancel();
    const base = category ? 1 : 1.5;
    const animation = ghost.animate([
      { rotate: `${base}deg` },
      { rotate: `${base - 1.15}deg`, offset: 0.32 },
      { rotate: `${base + 0.85}deg`, offset: 0.68 },
      { rotate: `${base}deg` },
    ], {
      duration: reducedMotion?.matches ? 110 : 190,
      easing: 'ease-in-out',
    });
    ghostShakeAnimations.set(ghost, animation);
    const cleanUp = () => {
      if (ghostShakeAnimations.get(ghost) === animation) ghostShakeAnimations.delete(ghost);
    };
    animation.addEventListener('finish', cleanUp, { once: true });
    animation.addEventListener('cancel', cleanUp, { once: true });
  }

  function cardReflowNodes(rawStacks) {
    const nodes = [];
    [...new Set(rawStacks)].filter((stack) => stack?.matches?.('[data-template-card-stack]')).forEach((stack) => {
      nodes.push(...stack.querySelectorAll('[data-template-card]:not([hidden])'));
      const composer = stack.closest('[data-template-lane]')?.querySelector('[data-template-inline-create]');
      if (composer) nodes.push(composer);
    });
    return nodes;
  }

  function categoryReflowNodes() {
    return [...lanes.querySelectorAll('[data-template-lane], [data-template-add-lane]')];
  }

  function templateById(id) {
    return state.templates.find((item) => Number(item.id) === Number(id));
  }

  function dragHandle(title) {
    const button = el('button', 'template-drag-handle');
    button.type = 'button';
    button.dataset.templateDragHandle = '';
    button.setAttribute('aria-label', `Move ${title}`);
    button.setAttribute('aria-describedby', 'template-reorder-help');
    button.title = 'Drag to reorder';
    for (let index = 0; index < 6; index += 1) button.append(el('i'));
    return button;
  }

  function categoryDragHandle(name) {
    const button = el('button', 'template-category-drag-handle');
    button.type = 'button';
    button.dataset.templateCategoryDragHandle = '';
    button.setAttribute('aria-label', `Move ${name} category`);
    button.setAttribute('aria-describedby', 'template-category-reorder-help');
    button.title = 'Drag category';
    for (let index = 0; index < 6; index += 1) button.append(el('i'));
    return button;
  }

  function categoryDeleteButton(name) {
    const button = el('button', 'template-category-delete', '×');
    button.type = 'button';
    button.dataset.templateDeleteCategory = '';
    button.setAttribute('aria-label', `Delete ${name} category`);
    button.title = 'Delete category';
    return button;
  }

  function categoryColourButton(name) {
    const button = el('button', 'template-category-colour', '◉');
    button.type = 'button';
    button.dataset.templateColourCategory = '';
    button.setAttribute('aria-label', `Set colour for all cards in ${name}`);
    button.title = 'Colour all cards';
    return button;
  }

  function categoryRenameButton(name) {
    const button = el('button', 'template-category-rename', '✎');
    button.type = 'button';
    button.dataset.templateRenameCategory = '';
    button.setAttribute('aria-label', `Edit ${name} category`);
    button.title = 'Edit category';
    return button;
  }

  function categoryEditControl(name, trigger = categoryRenameButton(name)) {
    const wrapper = el('div', 'template-category-edit');
    wrapper.dataset.templateCategoryEdit = '';
    trigger.setAttribute('aria-label', `Edit ${name} category`);
    trigger.setAttribute('aria-expanded', 'false');
    trigger.title = 'Edit category';
    const options = el('div', 'template-category-edit-options');
    options.dataset.templateCategoryEditOptions = '';
    options.hidden = true;
    const textButton = el('button', 'template-category-text', 'T');
    textButton.type = 'button';
    textButton.dataset.templateRenameText = '';
    textButton.setAttribute('aria-label', `Rename ${name} category`);
    textButton.title = 'Rename category';
    options.append(textButton, categoryColourButton(name));
    wrapper.append(trigger, options);
    return wrapper;
  }

  if (state.view === 'active' && state.can_manage) {
    lanes?.querySelectorAll('[data-template-lane]').forEach((lane) => {
      const trigger = lane.querySelector('[data-template-rename-category]');
      if (!trigger) return;
      const header = trigger.parentElement;
      const next = trigger.nextSibling;
      header.insertBefore(categoryEditControl(lane.dataset.categoryName, trigger), next);
    });
  }

  function categoryRenameForm(category) {
    const form = document.createElement('form');
    form.className = 'template-category-rename-form';
    form.dataset.templateCategoryRenameForm = '';
    form.hidden = true;
    const label = el('label', 'sr-only', 'Category name');
    const input = document.createElement('input');
    input.name = 'name'; input.maxLength = 60; input.required = true; input.value = category.name;
    input.id = `template-category-rename-${category.id}`;
    label.htmlFor = input.id;
    const save = el('button', '', '✓');
    save.type = 'submit'; save.setAttribute('aria-label', 'Save category name'); save.title = 'Save';
    const cancel = el('button', '', '×');
    cancel.type = 'button'; cancel.dataset.templateCancelRename = '';
    cancel.setAttribute('aria-label', 'Cancel category rename'); cancel.title = 'Cancel';
    form.append(label, input, save, cancel);
    return form;
  }

  function cardSearchText(template) {
    return [template.title, template.purpose, template.content, template.category, ...(template.tags || []), template.owner_name]
      .filter(Boolean).join(' ').toLowerCase();
  }

  function buildCard(template) {
    const manageable = state.view === 'active' && Boolean(state.can_manage);
    const card = el('article', `template-card${manageable ? ' reorderable' : ''}${template.is_favourite ? ' favourite' : ''}`);
    card.id = `template-${template.id}`;
    card.style.setProperty('--template-accent', template.colour || '#168B7A');
    card.style.setProperty('--template-button-ink', template.button_ink || '#FFFFFF');
    card.dataset.templateCard = '';
    card.dataset.templateId = String(template.id);
    card.dataset.category = String(template.category).toLowerCase();
    card.dataset.search = cardSearchText(template);
    card.dataset.favourite = template.is_favourite ? '1' : '0';

    const header = el('header');
    const colour = el('span', 'template-card-colour');
    colour.setAttribute('aria-hidden', 'true');
    const heading = el('div');
    heading.className = 'template-card-heading';
    const category = el('span', '', template.category);
    category.dataset.templateCardCategory = '';
    heading.append(category);
    if (template.title) heading.append(el('h4', '', template.title));
    const favourite = el('button', 'template-favourite', '★');
    favourite.type = 'button';
    favourite.dataset.templateFavourite = '';
    favourite.setAttribute('aria-label', template.is_favourite ? 'Remove from favourites' : 'Add to favourites');
    favourite.title = favourite.getAttribute('aria-label');
    const actions = el('div', 'template-card-header-actions');
    actions.append(favourite);
    if (template.can_edit) {
      const edit = el('button', 'template-card-action', '✎');
      edit.type = 'button'; edit.dataset.templateEditCard = '';
      edit.setAttribute('aria-label', `Edit ${template.title || 'wording card'}`); edit.title = 'Edit card';
      const remove = el('button', 'template-card-action danger-text', '×');
      remove.type = 'button'; remove.dataset.templateDeleteCard = '';
      remove.setAttribute('aria-label', `Delete ${template.title || 'wording card'}`); remove.title = 'Delete card';
      actions.append(edit, remove);
    }
    if (manageable) header.append(dragHandle(template.title || 'wording card'));
    header.append(colour, heading, actions);
    card.append(header);

    if (template.purpose) card.append(el('p', 'template-purpose', template.purpose));
    const message = el('p', 'template-excerpt', String(template.content || '').trim());
    message.dataset.templateMessage = '';
    card.append(message);
    if (template.tags?.length) {
      const tags = el('div', 'template-tags');
      template.tags.forEach((tag) => tags.append(el('span', '', tag)));
      card.append(tags);
    }
    const footer = el('footer');
    const open = el('button', 'button ghost', 'Open card');
    open.type = 'button'; open.dataset.openTemplate = '';
    if (template.status === 'active') {
      const use = el('button', 'button primary', 'Use & copy');
      use.type = 'button'; use.dataset.useTemplate = '';
      footer.append(use);
    } else {
      footer.classList.add('template-card-footer-single');
    }
    footer.append(open);
    card.append(footer);
    return card;
  }

  function inlineCardCreator() {
    const shell = el('div', 'template-inline-create');
    shell.dataset.templateInlineCreate = '';
    const add = el('button', 'template-add-card');
    add.type = 'button'; add.dataset.templateAddCard = '';
    add.append(el('span', '', '+'), document.createTextNode(' Add card'));
    const form = document.createElement('form');
    form.dataset.templateQuickForm = '';
    form.hidden = true;
    const titleLabel = el('label');
    const title = document.createElement('input');
    title.type = 'text'; title.name = 'title'; title.maxLength = 120; title.placeholder = 'Add a title if useful';
    titleLabel.append(el('span', '', 'Card title (optional)'), title);
    const wordingLabel = el('label');
    const wording = document.createElement('textarea');
    wording.name = 'content'; wording.maxLength = 20000; wording.required = true; wording.placeholder = 'Write the reusable wording…';
    wordingLabel.append(el('span', '', 'Template wording'), wording);
    const footer = el('footer');
    const submit = el('button', 'button primary small', 'Add card');
    submit.type = 'submit';
    const cancel = el('button', 'template-inline-cancel', '×');
    cancel.type = 'button'; cancel.dataset.templateQuickCancel = ''; cancel.setAttribute('aria-label', 'Cancel');
    footer.append(submit, cancel);
    form.append(titleLabel, wordingLabel, footer);
    shell.append(add, form);
    return shell;
  }

  function buildLane(category, animate = true) {
    const manageable = state.view === 'active' && Boolean(state.can_manage);
    const lane = el('section', `template-lane${animate ? ' template-lane-arriving' : ''}`);
    lane.dataset.templateLane = '';
    lane.dataset.categoryId = String(category.id);
    lane.dataset.category = category.name.toLowerCase();
    lane.dataset.categoryName = category.name;
    const header = el('header');
    const heading = el('div', 'template-lane-heading');
    const count = el('b', '', '0'); count.dataset.templateLaneCount = '';
    const small = el('small'); small.append(count, document.createTextNode(' cards'));
    const title = el('h3', '', category.name);
    title.dataset.templateCategoryHeading = '';
    heading.append(title);
    if (manageable && category.can_rename) heading.append(categoryRenameForm(category));
    heading.append(small);
    header.append(el('span', 'template-lane-mark', 'T'), heading);
    if (manageable && category.can_rename) header.append(categoryEditControl(category.name));
    if (manageable && category.can_delete) header.append(categoryDeleteButton(category.name));
    if (manageable) header.append(categoryDragHandle(category.name));
    const stack = el('div', 'template-card-stack is-empty');
    stack.dataset.templateCardStack = '';
    lane.append(header, stack);
    if (manageable) lane.append(inlineCardCreator());
    if (animate) window.setTimeout(() => lane.classList.remove('template-lane-arriving'), 420);
    return lane;
  }

  function boardIsBusy() {
    return Boolean(activeDrag || activeCategoryDrag || orderSaving || boardPointerDown || boardMutationPending
      || document.querySelector('dialog[open]')
      || root.querySelector('[data-template-quick-form]:not([hidden]), [data-template-category-form]:not([hidden]), [data-template-category-rename-form]:not([hidden])'));
  }

  root.addEventListener('pointerdown', () => { boardPointerDown = true; }, true);
  const finishBoardPointer = () => {
    if (!boardPointerDown) return;
    window.setTimeout(() => {
      boardPointerDown = false;
      syncBoard();
    }, 100);
  };
  window.addEventListener('pointerup', finishBoardPointer);
  window.addEventListener('pointercancel', finishBoardPointer);

  function renderBoard(data) {
    const previousScroll = lanes.scrollLeft;
    const selectedCategory = categoryFilter?.value || '';
    const previousTemplates = new Map(state.templates.map((template) => [Number(template.id), template]));
    state = { ...state, ...data };
    const categories = [...state.categories];
    const known = new Set(categories.map((category) => category.name.toLowerCase()));
    state.templates.forEach((template) => {
      if (known.has(template.category.toLowerCase())) return;
      known.add(template.category.toLowerCase());
      categories.push({ id: 0, name: template.category, can_delete: false });
    });
    const existingLanes = [...lanes.querySelectorAll('[data-template-lane]')];
    const existingCards = [...lanes.querySelectorAll('[data-template-card]')];
    const lanesById = new Map(existingLanes.map((lane) => [Number(lane.dataset.categoryId), lane]));
    const cardsById = new Map(existingCards.map((card) => [Number(card.dataset.templateId), card]));
    const arriving = [];
    const changed = [];
    const addLane = lanes.querySelector('[data-template-add-lane]');
    const newLaneIds = new Set(categories.map((category) => Number(category.id)));
    const newCardIds = new Set(state.templates.map((template) => Number(template.id)));
    const visualSignature = (template) => JSON.stringify([
      template.title, template.purpose, template.content, template.tags, template.colour,
      template.button_ink, template.is_favourite, template.can_edit, template.status, template.category,
    ]);
    animateLayoutShift([...existingLanes, ...existingCards], () => {
      categories.forEach((category) => {
        let lane = lanesById.get(Number(category.id));
        if (!lane) {
          lane = buildLane(category, false);
          arriving.push(lane);
        } else if (lane.dataset.categoryName !== category.name) {
          const freshHeader = buildLane(category, false).querySelector('header');
          lane.querySelector('header')?.replaceWith(freshHeader);
          lane.dataset.categoryName = category.name;
          lane.dataset.category = category.name.toLowerCase();
          changed.push(freshHeader.querySelector('[data-template-category-heading]'));
        }
        lanes.append(lane);
        const stack = lane.querySelector('[data-template-card-stack]');
        state.templates.filter((template) => template.category.toLowerCase() === category.name.toLowerCase())
          .forEach((template) => {
            const oldCard = cardsById.get(Number(template.id));
            const oldTemplate = previousTemplates.get(Number(template.id));
            let card = oldCard;
            if (!card || !oldTemplate || visualSignature(oldTemplate) !== visualSignature(template)) {
              card = buildCard(template);
              if (oldCard) {
                oldCard.replaceWith(card);
                changed.push(oldTemplate?.title !== template.title ? (card.querySelector('h4') || card) : card);
              } else arriving.push(card);
            }
            stack.append(card);
          });
      });
      existingCards.forEach((card) => {
        if (!newCardIds.has(Number(card.dataset.templateId))) card.remove();
      });
      existingLanes.forEach((lane) => {
        if (!newLaneIds.has(Number(lane.dataset.categoryId))) lane.remove();
      });
      if (addLane) lanes.append(addLane);
    }, 260);
    lanes.scrollLeft = previousScroll;
    if (!reducedMotion?.matches) {
      arriving.forEach((item) => {
        const height = item.getBoundingClientRect().height;
        if (!height) return;
        const priorOverflow = item.style.overflow;
        item.style.overflow = 'hidden';
        item.animate([
          { opacity: 0, height: '0px', transform: 'translateY(-8px) scale(.96)' },
          { opacity: 1, height: `${height}px`, transform: 'translateY(0) scale(1)' },
        ], { duration: 340, easing: 'cubic-bezier(.2,.7,.2,1)' }).finished.catch(() => {}).finally(() => {
          item.style.overflow = priorOverflow;
        });
      });
      changed.forEach((item) => item?.animate?.([
        { boxShadow: 'inset 0 0 0 2px rgba(22, 139, 122, .24)' },
        { boxShadow: 'inset 0 0 0 2px transparent' },
      ], { duration: 420, easing: 'ease-out' }));
    }

    if (categoryFilter) {
      categoryFilter.replaceChildren(new Option('All categories', ''));
      categories.forEach((category) => categoryFilter.add(new Option(category.name, category.name.toLowerCase())));
      categoryFilter.value = selectedCategory;
    }
    const categoryOptions = document.querySelector('#template-category-options');
    if (categoryOptions) {
      categoryOptions.replaceChildren();
      categories.forEach((category) => {
        const option = document.createElement('option');
        option.value = category.name;
        categoryOptions.append(option);
      });
    }
    Object.entries({
      active: data.stats?.active,
      categories: data.stats?.categories,
      favourites: data.stats?.favourites,
      uses: data.stats?.uses,
    }).forEach(([key, value]) => {
      const counter = root.querySelector(`[data-template-stat="${key}"]`);
      if (counter && value !== undefined) counter.textContent = String(value);
    });
    updateLaneCounts();
    filterCards();
    refreshExpandableMessages(lanes);
    root.dispatchEvent(new Event('erc:live-rendered'));
  }

  async function syncBoard() {
    if (!boardSyncPending || boardSyncRunning || boardIsBusy()) return;
    boardSyncPending = false;
    boardSyncRunning = true;
    try {
      const archived = state.view === 'archived' ? '?archived=1' : '';
      const response = await hub.api(`/api/templates${archived}`);
      if (boardIsBusy()) {
        boardSyncPending = true;
        return;
      }
      if (!lanes) throw new Error('The wording board is not available.');
      renderBoard(response.data);
      boardSyncFailures = 0;
    } catch (error) {
      boardSyncPending = true;
      boardSyncFailures += 1;
      if (boardSyncFailures === 1) hub.toast('Templates could not refresh', error.message, 'error', 4500);
    } finally {
      boardSyncRunning = false;
      if (boardSyncPending && !boardIsBusy()) {
        window.setTimeout(syncBoard, Math.min(10000, 200 * (2 ** Math.min(boardSyncFailures, 6))));
      }
    }
  }

  function requestBoardSync() {
    boardSyncPending = true;
    syncBoard();
  }

  root.addEventListener('erc:live-update', requestBoardSync);
  document.addEventListener('close', () => window.setTimeout(syncBoard, 0), true);

  function reloadSoon() {
    requestBoardSync();
  }

  function filterCards() {
    const query = String(search?.value || '').trim().toLowerCase();
    const category = String(categoryFilter?.value || '').toLowerCase();
    const favouritesOnly = Boolean(favouriteFilter?.checked);
    const filtering = Boolean(query || category || favouritesOnly);
    root.classList.toggle('template-board-filtered', filtering);
    let visible = 0;
    root.querySelectorAll('[data-template-lane]').forEach((lane) => {
      let laneCount = 0;
      lane.querySelectorAll('[data-template-card]').forEach((card) => {
        const matches = (!query || String(card.dataset.search || '').includes(query))
          && (!category || card.dataset.category === category)
          && (!favouritesOnly || card.dataset.favourite === '1');
        card.hidden = !matches;
        if (matches) {
          visible += 1;
          laneCount += 1;
        }
      });
      lane.hidden = filtering && laneCount === 0;
      const count = lane.querySelector('[data-template-lane-count]');
      if (count) count.textContent = String(laneCount);
    });
    const empty = root.querySelector('[data-template-filter-empty]');
    if (empty) empty.hidden = !filtering || visible !== 0;
  }

  search?.addEventListener('input', filterCards);
  categoryFilter?.addEventListener('change', filterCards);
  favouriteFilter?.addEventListener('change', filterCards);

  function refreshExpandableMessages(scope = root) {
    window.requestAnimationFrame(() => {
      scope.querySelectorAll?.('[data-template-message]').forEach((message) => {
        if (message.classList.contains('is-expanded')) return;
        const overflowing = message.scrollHeight > message.clientHeight + 2;
        message.classList.toggle('is-overflowing', overflowing);
        if (overflowing) {
          message.tabIndex = 0;
          message.setAttribute('role', 'button');
          message.setAttribute('aria-expanded', 'false');
        } else {
          message.removeAttribute('tabindex');
          message.removeAttribute('role');
          message.removeAttribute('aria-expanded');
        }
        message.title = overflowing ? 'Click to read the full template' : '';
      });
    });
  }

  function animateMessageHeight(message, startHeight, endHeight, expanded) {
    const distance = Math.abs(endHeight - startHeight);
    const duration = (reducedMotion?.matches ? 190 : Math.min(480, 310 + distance * 0.16));
    const card = message.closest('[data-template-card]');
    let frame = 0;
    let startedAt = null;
    let cancelled = false;
    const job = {
      expanded,
      cancel() {
        cancelled = true;
        if (frame) window.cancelAnimationFrame(frame);
        if (messageHeightAnimations.get(message) === job) messageHeightAnimations.delete(message);
        message.classList.remove('is-animating');
        message.style.removeProperty('will-change');
      },
    };

    messageHeightAnimations.set(message, job);
    message.classList.add('is-animating');
    message.style.height = `${startHeight}px`;
    message.style.willChange = 'height';

    const step = (time) => {
      if (cancelled || messageHeightAnimations.get(message) !== job) return;
      if (startedAt === null) startedAt = time;
      const progress = Math.min(1, (time - startedAt) / duration);
      const eased = expanded
        ? 1 - ((1 - progress) ** 4)
        : progress < 0.5
          ? 4 * progress * progress * progress
          : 1 - (((-2 * progress + 2) ** 3) / 2);
      message.style.height = `${startHeight + ((endHeight - startHeight) * eased)}px`;

      if (progress < 1) {
        frame = window.requestAnimationFrame(step);
        return;
      }

      messageHeightAnimations.delete(message);
      message.classList.remove('is-animating');
      message.style.removeProperty('height');
      message.style.removeProperty('will-change');
      if (!expanded) {
        message.classList.remove('is-expanded');
        card?.classList.remove('template-message-open');
      }
    };
    frame = window.requestAnimationFrame(step);
  }

  function setMessageExpanded(message, expanded) {
    if (!message || (expanded && !message.classList.contains('is-overflowing'))) return;
    const running = messageHeightAnimations.get(message);
    if (running?.expanded === expanded || (!running && message.classList.contains('is-expanded') === expanded)) return;
    running?.cancel();
    const startHeight = message.getBoundingClientRect().height;
    if (expanded) {
      root.querySelectorAll('[data-template-message].is-expanded').forEach((other) => {
        if (other !== message) setMessageExpanded(other, false);
      });
      if (!message.classList.contains('is-expanded')) {
        message.dataset.templateCollapsedHeight = String(startHeight);
      }
      message.classList.add('is-expanded');
      message.closest('[data-template-card]')?.classList.add('template-message-open');
      message.setAttribute('aria-expanded', 'true');
      message.title = 'Click again to collapse the template';
      message.style.height = `${startHeight}px`;
      const endHeight = message.scrollHeight;
      animateMessageHeight(message, startHeight, endHeight, true);
      return;
    }

    const endHeight = Number(message.dataset.templateCollapsedHeight || 0);
    message.setAttribute('aria-expanded', 'false');
    message.title = 'Click to read the full template';
    if (endHeight <= 0) {
      message.classList.remove('is-expanded');
      message.closest('[data-template-card]')?.classList.remove('template-message-open');
      message.style.removeProperty('height');
      return;
    }
    animateMessageHeight(message, startHeight, endHeight, false);
  }

  function activateTemplateMessage(message) {
    if (!message?.classList.contains('is-overflowing')) return;
    const expanded = messageHeightAnimations.get(message)?.expanded ?? message.classList.contains('is-expanded');
    setMessageExpanded(message, !expanded);
  }

  root.addEventListener('click', (event) => {
    const message = event.target.closest('[data-template-message]');
    if (message && !event.target.closest('button,a,input,textarea,select')) activateTemplateMessage(message);
  });
  root.addEventListener('keydown', (event) => {
    const message = event.target.closest('[data-template-message]');
    if (!message || !['Enter', ' '].includes(event.key)) return;
    event.preventDefault();
    activateTemplateMessage(message);
  });
  document.addEventListener('pointerdown', (event) => {
    if (event.target.closest('[data-template-message]')) return;
    root.querySelectorAll('[data-template-message].is-expanded').forEach((message) => setMessageExpanded(message, false));
  });

  function updateCharacterCount() {
    const count = editorDialog?.querySelector('[data-template-character-count]');
    if (count) count.textContent = String(editorForm?.elements.content?.value.length || 0);
  }

  function openEditor(template = null) {
    if (!editorDialog || !editorForm) return;
    editorForm.reset();
    editorForm.querySelector('[data-template-save]').disabled = false;
    editorForm.elements.id.value = template?.id || '';
    editorForm.elements.expected_version.value = template?.version || '';
    editorForm.elements.title.value = template?.title || '';
    editorForm.elements.category.value = template?.category || defaultCategoryName();
    editorForm.elements.purpose.value = template?.purpose || '';
    editorForm.elements.content.value = template?.content || '';
    editorForm.elements.tags.value = (template?.tags || []).join(', ');
    editorForm.elements.colour.value = template?.colour || '#168B7A';
    editorDialog.querySelector('[data-template-editor-kicker]').textContent = template ? 'EDIT WORDING CARD' : 'NEW WORDING CARD';
    editorDialog.querySelector('[data-template-editor-title]').textContent = template ? `Edit ${template.title || 'wording card'}` : 'Create a reusable template';
    editorDialog.querySelector('[data-template-editor-meta]').textContent = template ? `Version ${template.version} · owned by ${template.owner_name}` : 'Shared with every Hub user';
    editorDialog.querySelector('[data-template-save]').textContent = template ? 'Save new version' : 'Save template';
    updateCharacterCount();
    hub.showDialog(editorDialog);
    window.setTimeout(() => (template?.title ? editorForm.elements.title : editorForm.elements.content).focus(), 60);
  }

  editorForm?.elements.content?.addEventListener('input', updateCharacterCount);
  editorDialog?.querySelectorAll('[data-template-colour]').forEach((button) => {
    button.addEventListener('click', () => { editorForm.elements.colour.value = button.dataset.templateColour; });
  });

  editorForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const values = Object.fromEntries(new FormData(editorForm).entries());
    values.tags = String(values.tags || '').split(',').map((tag) => tag.trim()).filter(Boolean);
    const id = Number(values.id || 0);
    const save = editorForm.querySelector('[data-template-save]');
    save.disabled = true;
    try {
      await hub.api(id ? `/api/templates/${id}` : '/api/templates', { method: 'POST', body: values });
      hub.closeDialog(editorDialog);
      hub.toast(id ? 'Template updated' : 'Template created', id ? 'The earlier wording is still available in version history.' : 'The wording card is ready for the team.');
      reloadSoon();
    } catch (error) {
      hub.toast('Template not saved', error.message, 'error', 5000);
    } finally {
      save.disabled = false;
    }
  });

  function placeholderNames(content) {
    const names = [];
    const seen = new Set();
    for (const match of String(content).matchAll(/{{\s*([^{}]{1,40}?)\s*}}/g)) {
      const name = match[1].trim();
      const key = name.toLowerCase();
      if (name && !seen.has(key)) {
        seen.add(key);
        names.push({ key, name });
      }
    }
    return names;
  }

  function renderUseOutput() {
    if (!activeUseTemplate || !output) return;
    const values = new Map();
    placeholderFields?.querySelectorAll('input').forEach((input) => values.set(input.dataset.placeholderKey, input.value));
    output.textContent = String(activeUseTemplate.content).replace(/{{\s*([^{}]{1,40}?)\s*}}/g, (whole, rawName) => {
      const value = values.get(String(rawName).trim().toLowerCase());
      return value?.trim() ? value : whole;
    });
  }

  function openUse(template) {
    if (!useDialog || !useForm || !placeholderFields || !output) return;
    activeUseTemplate = template;
    useDialog.querySelector('[data-template-use-title]').textContent = template.title || 'Use this wording';
    useDialog.querySelector('[data-template-use-meta]').textContent = `Version ${template.version} · ${template.use_count} previous use${template.use_count === 1 ? '' : 's'}`;
    placeholderFields.replaceChildren();
    const placeholders = placeholderNames(template.content);
    if (placeholders.length === 0) {
      const notice = el('div', 'template-no-placeholders');
      notice.append(el('span', '', '✓'), el('p', '', 'This wording has no placeholders. Check the preview and copy it as written.'));
      placeholderFields.append(notice);
    } else {
      const heading = el('header');
      heading.append(el('strong', '', 'Fill the wording'), el('small', '', `${placeholders.length} placeholder${placeholders.length === 1 ? '' : 's'} found`));
      placeholderFields.append(heading);
      const grid = el('div', 'template-placeholder-grid');
      placeholders.forEach(({ key, name }) => {
        const label = el('label');
        label.append(el('span', '', name));
        const input = document.createElement('input');
        input.type = 'text';
        input.dataset.placeholderKey = key;
        input.placeholder = `Enter ${name.toLowerCase()}`;
        input.autocomplete = 'off';
        input.addEventListener('input', renderUseOutput);
        label.append(input);
        grid.append(label);
      });
      placeholderFields.append(grid);
    }
    renderUseOutput();
    hub.showDialog(useDialog);
    window.setTimeout(() => placeholderFields.querySelector('input')?.focus(), 60);
  }

  useDialog?.querySelector('[data-reset-template-values]')?.addEventListener('click', () => {
    placeholderFields?.querySelectorAll('input').forEach((input) => { input.value = ''; });
    renderUseOutput();
  });

  async function copyText(value) {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(value);
      return;
    }
    const fallback = document.createElement('textarea');
    fallback.value = value;
    fallback.setAttribute('readonly', '');
    fallback.style.position = 'fixed';
    fallback.style.opacity = '0';
    document.body.append(fallback);
    fallback.select();
    const copied = document.execCommand('copy');
    fallback.remove();
    if (!copied) throw new Error('Your browser did not allow the wording to be copied.');
  }

  useForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!activeUseTemplate) return;
    const submit = useForm.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      await copyText(output.textContent || '');
      await hub.api(`/api/templates/${activeUseTemplate.id}/use`, { method: 'POST', body: {} });
      hub.closeDialog(useDialog);
      hub.toast('Wording copied', 'The finished text is ready to paste.');
      activeUseTemplate.use_count += 1;
    } catch (error) {
      hub.toast('Wording not copied', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  function detailDefinition(label, value) {
    const item = el('div');
    item.append(el('dt', '', label), el('dd', '', value || '—'));
    return item;
  }

  function actionButton(label, className, action) {
    const button = el('button', className, label);
    button.type = 'button';
    button.dataset.templateAction = action;
    return button;
  }

  function renderDetail(detail) {
    currentDetail = detail;
    const template = detail.template;
    detailDialog.style.setProperty('--template-accent', template.colour || '#168B7A');
    detailDialog.style.setProperty('--template-button-ink', template.button_ink || '#FFFFFF');
    detailDialog.querySelector('[data-template-detail-title]').textContent = template.title || 'Untitled card';
    detailDialog.querySelector('[data-template-detail-purpose]').textContent = template.purpose || 'Reusable team wording';
    detailBody.replaceChildren();

    const top = el('section', 'template-detail-top');
    top.style.setProperty('--template-accent', template.colour);
    const wording = el('div', 'template-detail-wording');
    wording.append(el('span', '', 'CURRENT WORDING'), el('pre', '', template.content));
    const facts = el('dl', 'template-detail-facts');
    facts.append(
      detailDefinition('Category', template.category),
      detailDefinition('Owner', template.owner_name),
      detailDefinition('Version', String(template.version)),
      detailDefinition('Copied', `${template.use_count} time${template.use_count === 1 ? '' : 's'}`)
    );
    top.append(wording, facts);
    detailBody.append(top);

    if (template.tags.length) {
      const tags = el('div', 'template-tags template-detail-tags');
      template.tags.forEach((tag) => tags.append(el('span', '', tag)));
      detailBody.append(tags);
    }

    const history = el('section', 'template-history');
    const historyHead = el('header');
    historyHead.append(el('div', '', ''), el('strong', '', 'Version history'));
    historyHead.firstChild.append(el('span', '', 'RECOVERY'), el('small', '', 'Earlier wording remains available after every edit.'));
    history.append(historyHead);
    const list = el('div', 'template-version-list');
    detail.versions.forEach((version) => {
      const item = document.createElement('details');
      item.className = 'template-version';
      const summary = document.createElement('summary');
      const copy = el('span');
      copy.append(el('strong', '', `Version ${version.version_no}`), el('small', '', `${version.change_summary} · ${version.editor_name}`));
      summary.append(copy, el('time', '', hub.formatRelative(version.created_at)));
      item.append(summary, el('pre', '', version.content));
      if (template.can_edit && version.version_no !== template.version) {
        const restore = actionButton(`Restore version ${version.version_no}`, 'button ghost small', 'restore-version');
        restore.dataset.version = String(version.version_no);
        item.append(restore);
      }
      list.append(item);
    });
    history.append(list);
    detailBody.append(history);

    detailActions.replaceChildren();
    const meta = el('span', 'template-detail-action-meta', `${template.status === 'archived' ? 'Archived' : 'Active'} · updated ${hub.formatRelative(template.updated_at)}`);
    detailActions.append(meta);
    if (template.status === 'active') detailActions.append(actionButton('Use & copy', 'button primary', 'use'));
    if (template.can_edit) {
      detailActions.append(actionButton('Duplicate', 'button ghost', 'duplicate'));
      detailActions.append(actionButton('Edit', 'button ghost', 'edit'));
      detailActions.append(actionButton(template.status === 'archived' ? 'Restore' : 'Archive', 'button ghost', 'archive'));
      detailActions.append(actionButton('Delete', 'button danger', 'delete'));
    }
  }

  async function openDetail(id) {
    try {
      const response = await hub.api(`/api/templates/${id}`);
      renderDetail(response.data);
      hub.showDialog(detailDialog);
    } catch (error) {
      hub.toast('Template not opened', error.message, 'error', 5000);
    }
  }

  async function toggleFavourite(card) {
    const id = Number(card.dataset.templateId);
    const favourite = card.dataset.favourite !== '1';
    const button = card.querySelector('[data-template-favourite]');
    button.disabled = true;
    try {
      await hub.api(`/api/templates/${id}/favourite`, { method: 'POST', body: { favourite } });
      card.dataset.favourite = favourite ? '1' : '0';
      card.classList.toggle('favourite', favourite);
      button.setAttribute('aria-label', favourite ? 'Remove from favourites' : 'Add to favourites');
      button.title = favourite ? 'Remove from favourites' : 'Add to favourites';
      filterCards();
    } catch (error) {
      hub.toast('Favourite not changed', error.message, 'error', 4500);
    } finally {
      button.disabled = false;
    }
  }

  function updateLaneCounts() {
    root.querySelectorAll('[data-template-lane]').forEach((lane) => {
      const stack = lane.querySelector('[data-template-card-stack]');
      const total = stack?.querySelectorAll('[data-template-card]').length || 0;
      stack?.classList.toggle('is-empty', total === 0);
      const count = lane.querySelector('[data-template-lane-count]');
      if (count) {
        count.textContent = String(total);
        if (count.nextSibling?.nodeType === Node.TEXT_NODE) count.nextSibling.textContent = total === 1 ? ' card' : ' cards';
      }
    });
  }

  function bumpSummary(stat, amount) {
    const value = root.querySelector(`[data-template-stat="${stat}"]`);
    if (value) value.textContent = String(Math.max(0, Number(value.textContent) + amount));
  }

  function openQuickComposer(lane) {
    const form = lane.querySelector('[data-template-quick-form]');
    const add = lane.querySelector('[data-template-add-card]');
    if (!form || !add) return;
    add.hidden = true;
    form.hidden = false;
    root.querySelectorAll('[data-template-quick-form]:not([hidden])').forEach((other) => {
      if (other !== form) closeQuickComposer(other);
    });
    form.classList.add('template-composer-arriving');
    window.setTimeout(() => form.classList.remove('template-composer-arriving'), 280);
    form.elements.title.focus();
  }

  function closeQuickComposer(form, reset = true) {
    if (!form) return;
    if (reset) form.reset();
    form.hidden = true;
    form.closest('[data-template-inline-create]')?.querySelector('[data-template-add-card]')?.removeAttribute('hidden');
    syncBoard();
  }

  function openCategoryComposer() {
    const shell = root.querySelector('[data-template-add-lane]');
    const form = shell?.querySelector('[data-template-category-form]');
    const add = shell?.querySelector('[data-template-add-category]');
    if (!shell || !form || !add) return;
    add.hidden = true;
    form.hidden = false;
    form.classList.add('template-composer-arriving');
    window.setTimeout(() => form.classList.remove('template-composer-arriving'), 280);
    shell.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
    window.setTimeout(() => form.elements.name.focus(), 140);
  }

  function closeCategoryComposer(reset = true) {
    const shell = root.querySelector('[data-template-add-lane]');
    const form = shell?.querySelector('[data-template-category-form]');
    if (!form) return;
    if (reset) form.reset();
    form.hidden = true;
    shell.querySelector('[data-template-add-category]')?.removeAttribute('hidden');
    syncBoard();
  }

  function openCategoryRename(lane) {
    const form = lane?.querySelector('[data-template-category-rename-form]');
    if (!form) return;
    root.querySelectorAll('[data-template-category-rename-form]:not([hidden])').forEach((open) => {
      if (open !== form) closeCategoryRename(open);
    });
    form.elements.name.value = lane.dataset.categoryName;
    lane.querySelector('[data-template-category-heading]').hidden = true;
    form.hidden = false;
    lane.querySelector('[data-template-rename-category]').hidden = true;
    form.elements.name.focus();
    form.elements.name.select();
  }

  function closeCategoryRename(form) {
    if (!form) return;
    const lane = form.closest('[data-template-lane]');
    form.hidden = true;
    form.elements.name.value = lane.dataset.categoryName;
    lane.querySelector('[data-template-category-heading]').hidden = false;
    lane.querySelector('[data-template-rename-category]').hidden = false;
    syncBoard();
  }

  const categoryEditAnimations = new WeakMap();

  function setCategoryEditOpen(wrapper, open) {
    if (!wrapper || wrapper.classList.contains('is-open') === open) return;
    const options = wrapper.querySelector('[data-template-category-edit-options]');
    const trigger = wrapper.querySelector('[data-template-rename-category]');
    categoryEditAnimations.get(options)?.cancel();
    options.hidden = false;
    wrapper.classList.toggle('is-open', open);
    trigger.setAttribute('aria-expanded', String(open));
    if (reducedMotion?.matches || !options.animate) {
      options.hidden = !open;
      return;
    }
    const frames = open
      ? [{ opacity: 0, transform: 'translateX(10px) scale(.84)' }, { opacity: 1, transform: 'translateX(0) scale(1)' }]
      : [{ opacity: 1, transform: 'translateX(0) scale(1)' }, { opacity: 0, transform: 'translateX(8px) scale(.86)' }];
    const animation = options.animate(frames, {
      duration: open ? 180 : 130,
      easing: open ? 'cubic-bezier(.2,.8,.2,1)' : 'ease-in',
      fill: 'both',
    });
    categoryEditAnimations.set(options, animation);
    animation.finished.then(() => {
      if (categoryEditAnimations.get(options) !== animation) return;
      options.hidden = !wrapper.classList.contains('is-open');
      animation.cancel();
      categoryEditAnimations.delete(options);
    }).catch(() => {});
  }

  function closeCategoryEditOptions(except = null) {
    root.querySelectorAll('[data-template-category-edit].is-open').forEach((wrapper) => {
      if (wrapper !== except) setCategoryEditOpen(wrapper, false);
    });
  }

  document.addEventListener('pointerdown', (event) => {
    if (!event.target.closest('[data-template-category-edit]')) closeCategoryEditOptions();
  });

  root.addEventListener('submit', async (event) => {
    const renameForm = event.target.closest('[data-template-category-rename-form]');
    if (renameForm) {
      event.preventDefault();
      const lane = renameForm.closest('[data-template-lane]');
      const id = Number(lane.dataset.categoryId);
      const name = String(renameForm.elements.name.value || '').trim();
      const save = renameForm.querySelector('[type="submit"]');
      if (!name || !id) return;
      if (name === lane.dataset.categoryName) {
        closeCategoryRename(renameForm);
        return;
      }
      save.disabled = true;
      try {
        const response = await hub.api(`/api/templates/categories/${id}`, { method: 'POST', body: { name } });
        const previousName = lane.dataset.categoryName;
        const category = state.categories.find((item) => Number(item.id) === id);
        if (category) category.name = response.category.name;
        lane.dataset.categoryName = response.category.name;
        lane.dataset.category = response.category.name.toLowerCase();
        lane.querySelector('[data-template-category-heading]').textContent = response.category.name;
        lane.querySelector('[data-template-rename-category]').setAttribute('aria-label', `Edit ${response.category.name} category`);
        lane.querySelector('[data-template-rename-text]')?.setAttribute('aria-label', `Rename ${response.category.name} category`);
        lane.querySelector('[data-template-colour-category]')?.setAttribute('aria-label', `Set colour for all cards in ${response.category.name}`);
        lane.querySelector('[data-template-delete-category]')?.setAttribute('aria-label', `Delete ${response.category.name} category`);
        lane.querySelector('[data-template-category-drag-handle]').setAttribute('aria-label', `Move ${response.category.name} category`);
        lane.querySelectorAll('[data-template-card]').forEach((card) => applyCategoryToCard(card, response.category.name));
        const filterOption = [...categoryFilter.options].find((option) => option.value === previousName.toLowerCase());
        if (filterOption) {
          filterOption.value = response.category.name.toLowerCase();
          filterOption.textContent = response.category.name;
        }
        document.querySelectorAll('#template-category-options option').forEach((option) => {
          if (option.value === previousName) option.value = response.category.name;
        });
        closeCategoryRename(renameForm);
        filterCards();
        hub.toast('Category renamed', 'All its cards now use the new name.');
      } catch (error) {
        hub.toast('Category not renamed', error.message, 'error', 5000);
      } finally {
        save.disabled = false;
      }
      return;
    }

    const quickForm = event.target.closest('[data-template-quick-form]');
    if (quickForm) {
      event.preventDefault();
      const lane = quickForm.closest('[data-template-lane]');
      const submit = quickForm.querySelector('[type="submit"]');
      submit.disabled = true;
      try {
        const values = Object.fromEntries(new FormData(quickForm).entries());
        const response = await hub.api('/api/templates', {
          method: 'POST',
          body: {
            title: values.title,
            content: values.content,
            category: lane.dataset.categoryName,
            purpose: '',
            tags: [],
            colour: '#168B7A',
          },
        });
        const template = response.template;
        state.templates.push(template);
        const card = buildCard(template);
        card.classList.add('template-card-arriving');
        lane.querySelector('[data-template-card-stack]').append(card);
        refreshExpandableMessages(card);
        window.setTimeout(() => card.classList.remove('template-card-arriving'), 420);
        closeQuickComposer(quickForm);
        updateLaneCounts();
        bumpSummary('active', 1);
        requestBoardSync();
        hub.toast('Template added', 'The new card is ready to use or drag into position.');
      } catch (error) {
        hub.toast('Template not added', error.message, 'error', 5000);
      } finally {
        submit.disabled = false;
      }
      return;
    }

    const categoryForm = event.target.closest('[data-template-category-form]');
    if (categoryForm) {
      event.preventDefault();
      const submit = categoryForm.querySelector('[type="submit"]');
      submit.disabled = true;
      try {
        const name = String(new FormData(categoryForm).get('name') || '').trim();
        const response = await hub.api('/api/templates/categories', { method: 'POST', body: { name } });
        const category = response.category;
        state.categories.push(category);
        const lane = buildLane(category);
        root.querySelector('[data-template-add-lane]').before(lane);
        const option = document.createElement('option'); option.value = category.name.toLowerCase(); option.textContent = category.name;
        categoryFilter?.append(option);
        const listOption = document.createElement('option'); listOption.value = category.name;
        document.querySelector('#template-category-options')?.append(listOption);
        openQuickComposer(lane);
        closeCategoryComposer();
        bumpSummary('categories', 1);
        updateLaneCounts();
        lane.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
        hub.toast('Category added', 'Add the first wording card when you are ready.');
      } catch (error) {
        hub.toast('Category not added', error.message, 'error', 5000);
      } finally {
        submit.disabled = false;
      }
    }
  });

  function captureBoardOrder() {
    return [...root.querySelectorAll('[data-template-card-stack]')].map((stack) => ({
      stack,
      cards: [...stack.querySelectorAll('[data-template-card]')],
    }));
  }

  function applyCategoryToCard(card, category) {
    card.dataset.category = category.toLowerCase();
    const label = card.querySelector('[data-template-card-category]');
    if (label) label.textContent = category;
    const template = templateById(card.dataset.templateId);
    if (template) {
      template.category = category;
      card.dataset.search = cardSearchText(template);
    }
  }

  function restoreBoardOrder(snapshot) {
    snapshot.forEach(({ stack, cards }) => {
      cards.forEach((card) => stack.append(card));
      const category = stack.closest('[data-template-lane]')?.dataset.categoryName || defaultCategoryName();
      cards.forEach((card) => applyCategoryToCard(card, category));
    });
    updateLaneCounts();
  }

  function currentBoardGroups() {
    return [...root.querySelectorAll('[data-template-lane]')].map((lane) => ({
      category: lane.dataset.categoryName,
      ids: [...lane.querySelectorAll('[data-template-card]')].map((card) => Number(card.dataset.templateId)),
    }));
  }

  function announceOrder(message) {
    if (orderStatus) orderStatus.textContent = message;
  }

  function orderingAvailable(showMessage = true) {
    if (orderSaving) return false;
    if (root.classList.contains('template-board-filtered')) {
      if (showMessage) hub.toast('Clear the filters first', 'Reordering is paused while some cards are hidden.');
      return false;
    }
    return state.view === 'active' && Boolean(state.can_manage);
  }

  async function saveBoardOrder(snapshot, movedCard, previousCategory) {
    orderSaving = true;
    root.classList.add('template-order-saving');
    const category = movedCard.closest('[data-template-lane]')?.dataset.categoryName || previousCategory;
    applyCategoryToCard(movedCard, category);
    updateLaneCounts();
    announceOrder(`${movedCard.querySelector('h4')?.textContent || 'Card'} moved to ${category}. Saving order.`);
    try {
      const response = await hub.api('/api/templates/reorder', { method: 'POST', body: { groups: currentBoardGroups() } });
      state = { ...state, ...response.data };
      announceOrder(`${movedCard.querySelector('h4')?.textContent || 'Card'} is now saved in ${category}.`);
      hub.toast('Card order saved', category === previousCategory ? 'The cards have been reordered.' : `The card now belongs to ${category}.`);
    } catch (error) {
      restoreBoardOrder(snapshot);
      announceOrder('The card returned to its previous position because the order could not be saved.');
      hub.toast('Order not saved', error.message, 'error', 5000);
    } finally {
      orderSaving = false;
      root.classList.remove('template-order-saving');
      syncBoard();
    }
  }

  function markerPosition(stack, clientY) {
    const cards = [...stack.querySelectorAll('[data-template-card]:not([hidden])')];
    return cards.reduce((closest, card) => {
      const box = card.getBoundingClientRect();
      const offset = clientY - box.top - box.height / 2;
      return offset < 0 && offset > closest.offset ? { offset, card } : closest;
    }, { offset: Number.NEGATIVE_INFINITY, card: null }).card;
  }

  function clearDragVisuals() {
    activeDrag?.ghost.remove();
    activeDrag?.marker.remove();
    root.querySelectorAll('.template-lane-drop-target').forEach((lane) => lane.classList.remove('template-lane-drop-target'));
    document.body.classList.remove('template-card-drag-active');
  }

  function cancelDrag() {
    if (!activeDrag) return;
    const snapshot = activeDrag.snapshot;
    clearDragVisuals();
    restoreBoardOrder(snapshot);
    activeDrag = null;
    syncBoard();
  }

  root.addEventListener('pointerdown', (event) => {
    const handle = event.target.closest('[data-template-drag-handle]');
    if (!handle || event.button !== 0 || !orderingAvailable()) return;
    const card = handle.closest('[data-template-card]');
    const rect = card.getBoundingClientRect();
    const marker = el('div', 'template-drop-marker');
    marker.style.height = `${rect.height}px`;
    const ghost = card.cloneNode(true);
    ghost.removeAttribute('id');
    ghost.classList.add('template-drag-ghost');
    ghost.setAttribute('aria-hidden', 'true');
    ghost.style.width = `${rect.width}px`;
    ghost.style.height = `${rect.height}px`;
    document.body.append(ghost);
    const snapshot = captureBoardOrder();
    const previousCategory = card.closest('[data-template-lane]').dataset.categoryName;
    card.replaceWith(marker);
    activeDrag = {
      pointerId: event.pointerId,
      card, marker, ghost, snapshot, previousCategory,
      startX: event.clientX, startY: event.clientY,
      offsetX: event.clientX - rect.left, offsetY: event.clientY - rect.top,
      width: rect.width, height: rect.height,
      directionAnchorX: event.clientX, directionAnchorY: event.clientY,
      directionX: 0, directionY: 0, primaryAxis: null,
      moved: false,
    };
    ghost.style.transform = `translate3d(${event.clientX - activeDrag.offsetX}px,${event.clientY - activeDrag.offsetY}px,0)`;
    document.body.classList.add('template-card-drag-active');
    event.preventDefault();
  });

  window.addEventListener('pointermove', (event) => {
    if (!activeDrag || event.pointerId !== activeDrag.pointerId) return;
    const distance = Math.hypot(event.clientX - activeDrag.startX, event.clientY - activeDrag.startY);
    if (distance > 4) activeDrag.moved = true;
    updateDragDirection(activeDrag, event.clientX, event.clientY);
    activeDrag.ghost.style.transform = `translate3d(${event.clientX - activeDrag.offsetX}px,${event.clientY - activeDrag.offsetY}px,0)`;
    if (!activeDrag.moved) return;
    autoScrollBoard(event.clientX);
    const probe = dragProbe(activeDrag, event.clientX, event.clientY);
    const probeTarget = document.elementFromPoint(probe.x, probe.y);
    const pointerTarget = document.elementFromPoint(event.clientX, event.clientY);
    const pointerLane = pointerTarget?.closest?.('[data-template-lane]') || categoryLaneAt(event.clientX);
    const stack = pointerTarget?.closest?.('[data-template-card-stack]')
      || pointerTarget?.closest?.('[data-template-lane]')?.querySelector('[data-template-card-stack]')
      || pointerLane?.querySelector('[data-template-card-stack]')
      || probeTarget?.closest?.('[data-template-card-stack]')
      || probeTarget?.closest?.('[data-template-lane]')?.querySelector('[data-template-card-stack]');
    if (!stack) return;
    const before = markerPosition(stack, event.clientY);
    const reference = before || null;
    if (!insertionUnchanged(activeDrag.marker, stack, reference)) {
      const currentStack = activeDrag.marker.parentElement;
      animateLayoutShift(cardReflowNodes([currentStack, stack]), () => {
        stack.insertBefore(activeDrag.marker, reference);
      }, 250);
      shakeHeldItem(activeDrag.ghost);
    }
    root.querySelectorAll('.template-lane-drop-target').forEach((lane) => lane.classList.remove('template-lane-drop-target'));
    stack.closest('[data-template-lane]')?.classList.add('template-lane-drop-target');
    event.preventDefault();
  }, { passive: false });

  window.addEventListener('pointerup', (event) => {
    if (!activeDrag || event.pointerId !== activeDrag.pointerId) return;
    if (!activeDrag.moved) {
      cancelDrag();
      return;
    }
    const drag = activeDrag;
    drag.marker.replaceWith(drag.card);
    clearDragVisuals();
    activeDrag = null;
    saveBoardOrder(drag.snapshot, drag.card, drag.previousCategory);
  });
  window.addEventListener('pointercancel', cancelDrag);

  root.addEventListener('keydown', (event) => {
    const handle = event.target.closest('[data-template-drag-handle]');
    if (!handle || !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
    event.preventDefault();
    if (!orderingAvailable()) return;
    const card = handle.closest('[data-template-card]');
    const lane = card.closest('[data-template-lane]');
    const stack = card.closest('[data-template-card-stack]');
    const snapshot = captureBoardOrder();
    const previousCategory = lane.dataset.categoryName;
    let moved = false;
    if (event.key === 'ArrowUp' && card.previousElementSibling) {
      const reference = card.previousElementSibling;
      animateLayoutShift(cardReflowNodes([stack]), () => stack.insertBefore(card, reference));
      moved = true;
    } else if (event.key === 'ArrowDown' && card.nextElementSibling) {
      const reference = card.nextElementSibling.nextElementSibling;
      animateLayoutShift(cardReflowNodes([stack]), () => stack.insertBefore(card, reference));
      moved = true;
    } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      const categoryLanes = [...root.querySelectorAll('[data-template-lane]:not([hidden])')];
      const targetIndex = categoryLanes.indexOf(lane) + (event.key === 'ArrowLeft' ? -1 : 1);
      const targetLane = categoryLanes[targetIndex];
      if (targetLane) {
        const targetStack = targetLane.querySelector('[data-template-card-stack]');
        animateLayoutShift(cardReflowNodes([stack, targetStack]), () => targetStack.append(card));
        applyCategoryToCard(card, targetLane.dataset.categoryName);
        moved = true;
      }
    }
    if (moved) saveBoardOrder(snapshot, card, previousCategory);
  });

  function captureCategoryOrder() {
    return [...root.querySelectorAll('[data-template-lane]')];
  }

  function restoreCategoryOrder(snapshot) {
    const addLane = root.querySelector('[data-template-add-lane]');
    snapshot.forEach((lane) => lanes.insertBefore(lane, addLane));
  }

  function currentCategoryIds() {
    return [...root.querySelectorAll('[data-template-lane]')].map((lane) => Number(lane.dataset.categoryId));
  }

  async function saveCategoryOrder(snapshot, movedLane) {
    orderSaving = true;
    root.classList.add('template-order-saving');
    const name = movedLane.dataset.categoryName;
    announceOrder(`${name} category moved. Saving order.`);
    try {
      const response = await hub.api('/api/templates/categories/reorder', {
        method: 'POST',
        body: { ids: currentCategoryIds() },
      });
      state = { ...state, ...response.data };
      announceOrder(`${name} category order saved.`);
      hub.toast('Category order saved', `${name} is now in its new position.`);
    } catch (error) {
      restoreCategoryOrder(snapshot);
      announceOrder('The category returned to its previous position because the order could not be saved.');
      hub.toast('Category order not saved', error.message, 'error', 5000);
    } finally {
      orderSaving = false;
      root.classList.remove('template-order-saving');
      syncBoard();
    }
  }

  function clearCategoryDragVisuals() {
    activeCategoryDrag?.ghost.remove();
    activeCategoryDrag?.marker.remove();
    root.querySelectorAll('.template-category-drop-target').forEach((lane) => lane.classList.remove('template-category-drop-target'));
    document.body.classList.remove('template-category-drag-active');
  }

  function cancelCategoryDrag() {
    if (!activeCategoryDrag) return;
    const snapshot = activeCategoryDrag.snapshot;
    clearCategoryDragVisuals();
    restoreCategoryOrder(snapshot);
    activeCategoryDrag = null;
    syncBoard();
  }

  root.addEventListener('pointerdown', (event) => {
    const handle = event.target.closest('[data-template-category-drag-handle]');
    if (!handle || event.button !== 0 || !orderingAvailable()) return;
    const lane = handle.closest('[data-template-lane]');
    const rect = lane.getBoundingClientRect();
    const marker = el('div', 'template-category-drop-marker');
    marker.style.minHeight = `${Math.max(132, rect.height)}px`;
    const ghost = lane.cloneNode(true);
    ghost.classList.add('template-category-drag-ghost');
    ghost.removeAttribute('data-template-lane');
    ghost.querySelectorAll('[id]').forEach((node) => node.removeAttribute('id'));
    ghost.querySelectorAll('button,input,textarea').forEach((control) => { control.tabIndex = -1; });
    ghost.setAttribute('aria-hidden', 'true');
    ghost.style.width = `${rect.width}px`;
    ghost.style.height = `${Math.min(rect.height, 460)}px`;
    document.body.append(ghost);
    const snapshot = captureCategoryOrder();
    lane.replaceWith(marker);
    activeCategoryDrag = {
      pointerId: event.pointerId,
      lane, marker, ghost, snapshot,
      startX: event.clientX, startY: event.clientY,
      offsetX: event.clientX - rect.left, offsetY: event.clientY - rect.top,
      width: rect.width, height: rect.height,
      directionAnchorX: event.clientX, directionAnchorY: event.clientY,
      directionX: 0, directionY: 0, primaryAxis: null,
      moved: false,
    };
    ghost.style.transform = `translate3d(${event.clientX - activeCategoryDrag.offsetX}px,${event.clientY - activeCategoryDrag.offsetY}px,0)`;
    document.body.classList.add('template-category-drag-active');
    event.preventDefault();
  });

  window.addEventListener('pointermove', (event) => {
    if (!activeCategoryDrag || event.pointerId !== activeCategoryDrag.pointerId) return;
    const drag = activeCategoryDrag;
    if (Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY) > 4) drag.moved = true;
    updateDragDirection(drag, event.clientX, event.clientY);
    drag.ghost.style.transform = `translate3d(${event.clientX - drag.offsetX}px,${event.clientY - drag.offsetY}px,0)`;
    if (!drag.moved) return;
    autoScrollBoard(event.clientX);
    const pointerTarget = document.elementFromPoint(event.clientX, event.clientY);
    const addLaneElement = lanes.querySelector('[data-template-add-lane]');
    const addRect = addLaneElement?.getBoundingClientRect();
    const addLane = pointerTarget?.closest?.('[data-template-add-lane]')
      || (addRect && event.clientX >= addRect.left && event.clientX <= addRect.right ? addLaneElement : null);
    const targetLane = addLane ? null : (pointerTarget?.closest?.('[data-template-lane]') || categoryLaneAt(event.clientX));
    if (targetLane) {
      const rect = targetLane.getBoundingClientRect();
      const before = event.clientX < rect.left + rect.width / 2;
      const reference = before ? targetLane : targetLane.nextElementSibling;
      if (!insertionUnchanged(drag.marker, lanes, reference)) {
        animateLayoutShift(categoryReflowNodes(), () => lanes.insertBefore(drag.marker, reference), 300);
        shakeHeldItem(drag.ghost, true);
      }
      root.querySelectorAll('.template-category-drop-target').forEach((item) => item.classList.remove('template-category-drop-target'));
      targetLane.classList.add('template-category-drop-target');
    } else if (addLane) {
      if (!insertionUnchanged(drag.marker, lanes, addLane)) {
        animateLayoutShift(categoryReflowNodes(), () => lanes.insertBefore(drag.marker, addLane), 300);
        shakeHeldItem(drag.ghost, true);
      }
      root.querySelectorAll('.template-category-drop-target').forEach((item) => item.classList.remove('template-category-drop-target'));
    }
    event.preventDefault();
  }, { passive: false });

  window.addEventListener('pointerup', (event) => {
    if (!activeCategoryDrag || event.pointerId !== activeCategoryDrag.pointerId) return;
    if (!activeCategoryDrag.moved) {
      cancelCategoryDrag();
      return;
    }
    const drag = activeCategoryDrag;
    drag.marker.replaceWith(drag.lane);
    clearCategoryDragVisuals();
    activeCategoryDrag = null;
    saveCategoryOrder(drag.snapshot, drag.lane);
  });
  window.addEventListener('pointercancel', cancelCategoryDrag);

  root.addEventListener('keydown', (event) => {
    const handle = event.target.closest('[data-template-category-drag-handle]');
    if (!handle || !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
    event.preventDefault();
    if (!orderingAvailable()) return;
    const lane = handle.closest('[data-template-lane]');
    const snapshot = captureCategoryOrder();
    const categoryLanes = [...root.querySelectorAll('[data-template-lane]')];
    const currentIndex = categoryLanes.indexOf(lane);
    const delta = ['ArrowUp', 'ArrowLeft'].includes(event.key) ? -1 : 1;
    const target = categoryLanes[currentIndex + delta];
    if (!target) return;
    const reference = delta < 0
      ? target
      : target.nextElementSibling || root.querySelector('[data-template-add-lane]');
    animateLayoutShift(categoryReflowNodes(), () => lanes.insertBefore(lane, reference), 210);
    saveCategoryOrder(snapshot, lane);
  });

  async function deleteTemplateCard(card, template) {
    if (!card || !template?.can_edit) return;
    const confirmed = await hub.confirm({
      title: template.title ? `Delete “${template.title}”?` : `Delete untitled card #${template.id}?`,
      message: 'This permanently removes the card and its version history. Check the card before confirming.',
      confirmLabel: 'Delete card',
      danger: true,
      verificationText: `DELETE ${template.id}`,
    });
    if (!confirmed) return;
    const button = card.querySelector('[data-template-delete-card]');
    if (button) button.disabled = true;
    boardMutationPending += 1;
    try {
      await hub.api(`/api/templates/${template.id}`, {
        method: 'DELETE',
        body: { confirmation: `DELETE ${template.id}`, expected_version: template.version },
      });
      const height = card.getBoundingClientRect().height;
      const animation = card.animate?.(
        [{ opacity: 1, transform: 'scale(1)', height: `${height}px` }, { opacity: 0, transform: 'scale(.97)', height: '0px' }],
        { duration: reducedMotion?.matches ? 1 : 240, easing: 'cubic-bezier(.4,0,.2,1)' },
      );
      if (animation) await animation.finished.catch(() => {});
      const lane = card.closest('[data-template-lane]');
      card.remove();
      state.templates = state.templates.filter((item) => Number(item.id) !== Number(template.id));
      updateLaneCounts();
      bumpSummary('active', template.status === 'active' ? -1 : 0);
      if (lane) refreshExpandableMessages(lane);
      hub.toast('Template deleted', 'The card and its version history were removed.');
    } catch (error) {
      if (button) button.disabled = false;
      hub.toast('Template not deleted', error.message, 'error', 5000);
    } finally {
      boardMutationPending -= 1;
      syncBoard();
    }
  }

  function openCategoryDelete(lane) {
    if (!lane) return;
    const category = state.categories.find((item) => Number(item.id) === Number(lane.dataset.categoryId));
    if (!category?.can_delete) return;
    const choices = state.categories.filter((item) => Number(item.id) !== Number(category.id));
    if (!choices.length || !categoryDeleteForm) return;
    const select = categoryDeleteForm.elements.destination_category_id;
    select.replaceChildren(...choices.map((item) => new Option(item.name, String(item.id))));
    const preferred = choices.find((item) => item.is_default) || choices[0];
    select.value = String(preferred.id);
    categoryDeleteForm.dataset.categoryId = String(category.id);
    categoryDeleteDialog.querySelector('[data-template-category-delete-title]').textContent = `Delete “${category.name}”?`;
    categoryDeleteDialog.querySelector('[data-template-category-delete-description]').textContent = category.is_default
      ? 'Choose where its cards should go. This destination will also become the new default category.'
      : 'Choose where its cards should go. No wording will be deleted.';
    hub.showDialog(categoryDeleteDialog);
    select.focus();
  }

  function openCategoryColour(lane) {
    if (!lane || !categoryColourForm || !state.can_manage) return;
    const category = state.categories.find((item) => Number(item.id) === Number(lane.dataset.categoryId));
    if (!category) return;
    categoryColourForm.dataset.categoryId = String(category.id);
    const firstCard = state.templates.find((item) => item.category.toLowerCase() === category.name.toLowerCase());
    categoryColourForm.elements.colour.value = firstCard?.colour || '#168B7A';
    categoryColourForm.querySelector('[data-template-category-colour-submit]').disabled = false;
    categoryColourDialog.querySelector('[data-template-category-colour-title]').textContent = `Colour all cards in ${category.name}`;
    hub.showDialog(categoryColourDialog);
    categoryColourForm.elements.colour.focus();
  }

  categoryColourDialog?.querySelectorAll('[data-template-category-preset]').forEach((button) => {
    button.addEventListener('click', () => {
      categoryColourForm.elements.colour.value = button.dataset.templateCategoryPreset;
    });
  });

  categoryColourForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const categoryId = Number(categoryColourForm.dataset.categoryId);
    if (!categoryId) return;
    const submit = categoryColourForm.querySelector('[data-template-category-colour-submit]');
    submit.disabled = true;
    try {
      const response = await hub.api(`/api/templates/categories/${categoryId}/colour`, {
        method: 'POST',
        body: { colour: categoryColourForm.elements.colour.value },
      });
      hub.closeDialog(categoryColourDialog);
      const changed = Number(response.category?.changed_cards || 0);
      hub.toast('Category colour updated', changed === 0
        ? 'All cards already had this colour.'
        : `${changed} card${changed === 1 ? '' : 's'} updated, including archived cards where applicable.`);
      reloadSoon();
    } catch (error) {
      hub.toast('Category colour not changed', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  categoryDeleteForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const categoryId = Number(categoryDeleteForm.dataset.categoryId);
    const destinationId = Number(categoryDeleteForm.elements.destination_category_id.value);
    if (!categoryId || !destinationId || categoryId === destinationId) return;
    const submit = categoryDeleteForm.querySelector('[data-template-category-delete-submit]');
    submit.disabled = true;
    try {
      const response = await hub.api(`/api/templates/categories/${categoryId}`, {
        method: 'DELETE',
        body: { destination_category_id: destinationId },
      });
      hub.closeDialog(categoryDeleteDialog);
      hub.toast('Category deleted', Number(response.category?.moved_cards || 0) > 0
        ? `Its wording cards were preserved in ${response.category?.destination_category}.`
        : 'The empty category was removed.');
      reloadSoon();
    } catch (error) {
      hub.toast('Category not deleted', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-add-template-category], [data-template-add-category]')) {
      openCategoryComposer();
      return;
    }
    if (event.target.closest('[data-template-category-cancel]')) {
      closeCategoryComposer();
      return;
    }
    const renameCategory = event.target.closest('[data-template-rename-category]');
    if (renameCategory) {
      const wrapper = renameCategory.closest('[data-template-category-edit]');
      const open = !wrapper.classList.contains('is-open');
      closeCategoryEditOptions(wrapper);
      setCategoryEditOpen(wrapper, open);
      return;
    }
    const renameText = event.target.closest('[data-template-rename-text]');
    if (renameText) {
      setCategoryEditOpen(renameText.closest('[data-template-category-edit]'), false);
      openCategoryRename(renameText.closest('[data-template-lane]'));
      return;
    }
    const cancelRename = event.target.closest('[data-template-cancel-rename]');
    if (cancelRename) {
      closeCategoryRename(cancelRename.closest('[data-template-category-rename-form]'));
      return;
    }
    const deleteCategory = event.target.closest('[data-template-delete-category]');
    if (deleteCategory) {
      openCategoryDelete(deleteCategory.closest('[data-template-lane]'));
      return;
    }
    const colourCategory = event.target.closest('[data-template-colour-category]');
    if (colourCategory) {
      setCategoryEditOpen(colourCategory.closest('[data-template-category-edit]'), false);
      openCategoryColour(colourCategory.closest('[data-template-lane]'));
      return;
    }
    const addCard = event.target.closest('[data-template-add-card]');
    if (addCard) {
      openQuickComposer(addCard.closest('[data-template-lane]'));
      return;
    }
    const quickCancel = event.target.closest('[data-template-quick-cancel]');
    if (quickCancel) {
      closeQuickComposer(quickCancel.closest('[data-template-quick-form]'));
      return;
    }
    const card = event.target.closest('[data-template-card]');
    if (!card) return;
    const template = templateById(card.dataset.templateId);
    if (event.target.closest('[data-template-edit-card]') && template) {
      openEditor(template);
      return;
    }
    if (event.target.closest('[data-template-delete-card]') && template) {
      deleteTemplateCard(card, template);
      return;
    }
    if (event.target.closest('[data-template-favourite]')) {
      toggleFavourite(card);
      return;
    }
    if (event.target.closest('[data-use-template]') && template) {
      openUse(template);
      return;
    }
    if (event.target.closest('[data-open-template]')) openDetail(card.dataset.templateId);
  });

  root.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const form = event.target.closest('[data-template-category-rename-form]');
    if (form) {
      event.preventDefault();
      closeCategoryRename(form);
    } else if (root.querySelector('[data-template-category-edit].is-open')) {
      event.preventDefault();
      closeCategoryEditOptions();
    }
  });

  async function mutateDetail(action, button) {
    if (!currentDetail) return;
    const template = currentDetail.template;
    if (action === 'use') {
      hub.closeDialog(detailDialog);
      openUse(template);
      return;
    }
    if (action === 'edit') {
      hub.closeDialog(detailDialog);
      openEditor(template);
      return;
    }
    if (action === 'restore-version') {
      const version = Number(button.dataset.version);
      const confirmed = await hub.confirm({ title: `Restore version ${version}?`, message: 'The restored wording becomes a new version, so nothing currently saved is lost.', confirmLabel: 'Restore version' });
      if (!confirmed) return;
      button.disabled = true;
      try {
        await hub.api(`/api/templates/${template.id}/versions/${version}/restore`, { method: 'POST', body: {} });
        hub.closeDialog(detailDialog);
        hub.toast('Version restored', 'The selected wording is now the current version.');
        reloadSoon();
      } catch (error) {
        button.disabled = false;
        hub.toast('Version not restored', error.message, 'error', 5000);
      }
      return;
    }
    const actions = {
      duplicate: {
        confirm: { title: 'Duplicate this template?', message: 'A new editable copy will be added to the active board under your name.', confirmLabel: 'Create copy' },
        url: `/api/templates/${template.id}/duplicate`, body: {}, success: ['Template duplicated', 'Your copy is ready to edit.'],
      },
      archive: {
        confirm: { title: template.status === 'archived' ? 'Restore this template?' : 'Archive this template?', message: template.status === 'archived' ? 'The card will return to the active wording board.' : 'The card and its complete version history will be retained in the archive.', confirmLabel: template.status === 'archived' ? 'Restore' : 'Archive' },
        url: `/api/templates/${template.id}/archive`, body: { archived: template.status !== 'archived' }, success: [template.status === 'archived' ? 'Template restored' : 'Template archived', 'The wording library has been updated.'],
      },
      delete: {
        confirm: { title: 'Permanently delete this template?', message: 'The card, favourites and every saved version will be permanently removed.', confirmLabel: 'Delete permanently', danger: true, verificationText: `DELETE ${template.id}` },
        url: `/api/templates/${template.id}`, method: 'DELETE', body: { confirmation: `DELETE ${template.id}`, expected_version: template.version }, success: ['Template deleted', 'The wording and its version history were removed.'],
      },
    };
    const settings = actions[action];
    if (!settings || !await hub.confirm(settings.confirm)) return;
    button.disabled = true;
    try {
      await hub.api(settings.url, { method: settings.method || 'POST', body: settings.body });
      hub.closeDialog(detailDialog);
      hub.toast(...settings.success);
      reloadSoon();
    } catch (error) {
      button.disabled = false;
      hub.toast('Template not changed', error.message, 'error', 5000);
    }
  }

  detailActions?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-template-action]');
    if (button) mutateDetail(button.dataset.templateAction, button);
  });
  detailBody?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-template-action]');
    if (button) mutateDetail(button.dataset.templateAction, button);
  });
  updateLaneCounts();
  filterCards();
  refreshExpandableMessages();
  window.addEventListener('resize', () => refreshExpandableMessages(), { passive: true });
  const searchTarget = hub.searchTarget?.();
  if (searchTarget?.source === 'templates') openDetail(Number(searchTarget.key));
})();

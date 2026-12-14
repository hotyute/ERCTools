(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-schematic-viewer]');
  if (!hub || !root) return;

  const navigationHost = root.querySelector('[data-workspace-navigation-host]');
  if (navigationHost) {
    hub.workspaceNavigation?.request('schematic-viewer', { host: navigationHost, animate: false });
  }

  const libraryUrl = new URL(root.dataset.libraryUrl, window.location.href);
  const setId = Number(root.dataset.setId);
  const version = Number(root.dataset.setVersion);
  const stage = root.querySelector('[data-schematic-stage]');

  root.querySelector('[data-schematic-set]')?.addEventListener('change', (event) => event.target.form.requestSubmit());
  root.querySelectorAll('[data-schematic-dialog]').forEach((button) => {
    button.addEventListener('click', () => {
      const dialog = root.querySelector(`[data-schematic-form-dialog="${button.dataset.schematicDialog}"]`);
      if (dialog) hub.showDialog(dialog);
    });
  });

  root.querySelectorAll('[data-schematic-form]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const submit = form.querySelector('[type="submit"]');
      if (submit.disabled) return;
      const importing = form.dataset.schematicForm === 'import';
      const message = form.querySelector('[data-schematic-form-status]');
      const data = new FormData(form);
      submit.disabled = true;
      message.classList.remove('is-error');
      message.textContent = importing ? 'Uploading and checking drawings…' : 'Saving…';
      message.hidden = false;
      try {
        if (importing) {
          const { set } = await hub.api('/api/schematics/sets', { method: 'POST', body: data });
          const destination = new URL(libraryUrl);
          destination.searchParams.set('set', set.id);
          window.location.assign(destination);
        } else {
          await hub.api(`/api/schematics/sets/${setId}/rename`, { method: 'POST', body: { name: data.get('name'), version } });
          window.location.reload();
        }
      } catch (error) {
        message.textContent = error.message;
        message.classList.add('is-error');
        submit.disabled = false;
      }
    });
  });

  root.querySelector('[data-schematic-set-action]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const action = button.dataset.schematicSetAction;
    button.disabled = true;
    try {
      if (action === 'archive' && !await hub.confirm({
        title: 'Archive this schematic set?',
        message: 'The set will move to Archived sets, where a manager can restore it.',
        confirmLabel: 'Archive set',
      })) return;
      await hub.api(`/api/schematics/sets/${setId}/${action}`, { method: 'POST', body: { version } });
      const destination = new URL(libraryUrl);
      if (action === 'restore') destination.searchParams.set('set', setId);
      window.location.assign(destination);
    } catch (error) {
      hub.toast('Set could not be updated', error.message, 'error');
    } finally {
      button.disabled = false;
    }
  });

  setupCameraRegister();
  const openDrawingUpload = setupDrawingUploads();

  const demo = root.querySelector('[data-schematic-demo]');
  if (demo) {
    root.querySelector('[data-schematic-open-demo]').addEventListener('click', () => hub.showDialog(demo));
    const fields = demo.querySelector('[data-demo-camera-details]');
    demo.querySelectorAll('[data-demo-camera]').forEach((button) => {
      button.addEventListener('click', () => {
        demo.querySelector('[data-demo-camera][aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
        button.setAttribute('aria-pressed', 'true');
        fields.querySelector('[data-demo-camera-label]').textContent = `Camera ${button.dataset.demoCamera}`;
        fields.querySelector('[data-demo-direction]').textContent = button.dataset.direction;
        fields.querySelector('[data-demo-location]').textContent = button.dataset.location;
        fields.querySelector('[data-demo-target]').textContent = button.dataset.target;
      });
    });
  }

  if (!stage) return;
  const browser = root.querySelector('[data-schematic-browser]');
  const links = [...browser.querySelectorAll('[data-schematic-sheet]')];
  const loadedLink = links.find((link) => link.hasAttribute('aria-current')) || links[0];
  const panel = root.querySelector('[data-schematic-panel]');
  const workspace = root.querySelector('[data-schematic-workspace]');
  const expanded = root.querySelector('[data-schematic-expanded]');
  const expandButton = panel.querySelector('[data-schematic-expand]');
  const title = panel.querySelector('[data-schematic-title]');
  const counter = panel.querySelector('[data-schematic-counter]');
  const status = panel.querySelector('[data-schematic-drawing-status]');
  const previous = panel.querySelector('[data-schematic-step="-1"]');
  const next = panel.querySelector('[data-schematic-step="1"]');
  const zoomOut = panel.querySelector('[data-schematic-zoom="-1"]');
  const zoomIn = panel.querySelector('[data-schematic-zoom="1"]');
  const fitButton = panel.querySelector('[data-schematic-fit]');
  const percentage = panel.querySelector('[data-schematic-percent]');
  const filter = browser.querySelector('[data-schematic-filter]');
  const mobile = window.matchMedia('(max-width: 680px)');
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const pointers = new Map();
  const view = { zoom: 1, x: 0, y: 0, fit: 1, width: 0, height: 0, ready: false };
  const canvas = stage.querySelector('[data-schematic-canvas]');
  let annotations = null;
  let drawing = stage.querySelector('[data-schematic-image]');
  let selection = loadedLink;
  panel.querySelector('[data-schematic-replace-drawing]')?.addEventListener('click', () => openDrawingUpload?.(selection));
  let drawingFailed = false;
  if (mobile.matches) browser.open = false;

  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  const maximumZoom = () => Math.max(2, Math.min(24, 2 / view.fit));

  function paint() {
    if (!view.width || !view.height) return;
    const frameWidth = stage.clientWidth;
    const frameHeight = stage.clientHeight;
    const margin = 14;
    view.fit = Math.max(.01, Math.min(1, (frameWidth - 2 * margin) / view.width, (frameHeight - 2 * margin) / view.height));
    view.zoom = clamp(view.zoom, 1, maximumZoom());
    const scale = view.fit * view.zoom;
    const xLimit = Math.max(0, (view.width * scale - frameWidth) / 2 + margin);
    const yLimit = Math.max(0, (view.height * scale - frameHeight) / 2 + margin);
    view.x = clamp(view.x, -xLimit, xLimit);
    view.y = clamp(view.y, -yLimit, yLimit);
    stage.style.setProperty('--sheet-width', `${view.width}px`);
    stage.style.setProperty('--sheet-height', `${view.height}px`);
    stage.style.setProperty('--sheet-x', `${view.x}px`);
    stage.style.setProperty('--sheet-y', `${view.y}px`);
    stage.style.setProperty('--sheet-scale', String(scale));
    const label = `${Math.round(view.zoom * 100)}%`;
    if (percentage.value !== label) percentage.value = label;
    zoomOut.disabled = !view.ready || view.zoom === 1;
    zoomIn.disabled = !view.ready || view.zoom >= maximumZoom();
    fitButton.disabled = !view.ready;
    annotations?.paint();
  }

  function fitDrawing() {
    view.zoom = 1;
    view.x = 0;
    view.y = 0;
    paint();
  }

  function zoomDrawing(factor, anchor) {
    if (!view.ready) return;
    const zoom = clamp(view.zoom * factor, 1, maximumZoom());
    const ratio = zoom / view.zoom;
    const bounds = anchor && stage.getBoundingClientRect();
    const x = anchor ? anchor.x - bounds.left - bounds.width / 2 : 0;
    const y = anchor ? anchor.y - bounds.top - bounds.height / 2 : 0;
    view.x = x - (x - view.x) * ratio;
    view.y = y - (y - view.y) * ratio;
    view.zoom = zoom;
    paint();
  }

  function watchImage(image, link) {
    const complete = (loaded) => {
      if (image !== drawing) return;
      view.ready = loaded;
      drawingFailed = !loaded;
      image.hidden = !loaded;
      status.hidden = loaded;
      status.textContent = loaded ? '' : 'The drawing could not load. Select the drawing again to retry.';
      stage.setAttribute('aria-busy', 'false');
      fitDrawing();
      if (loaded && !reducedMotion.matches) image.animate?.([{ opacity: .65 }, { opacity: 1 }], { duration: 140 });
    };
    view.width = Number(link.dataset.width);
    view.height = Number(link.dataset.height);
    view.ready = false;
    drawingFailed = false;
    image.hidden = true;
    status.hidden = false;
    status.textContent = 'Loading drawing…';
    stage.setAttribute('aria-busy', 'true');
    fitDrawing();
    image.addEventListener('load', () => complete(true), { once: true });
    image.addEventListener('error', () => complete(false), { once: true });
    if (image.hasAttribute('src') && image.complete) complete(image.naturalWidth > 0);
  }

  function selectSheet(link, push = true) {
    if (!link || (link === selection && !drawingFailed)) return;
    selection.removeAttribute('aria-current');
    selection = link;
    selection.setAttribute('aria-current', 'true');
    const order = links.indexOf(link);
    counter.textContent = `Drawing ${order + 1} of ${links.length}`;
    title.textContent = link.dataset.name;
    previous.disabled = order === 0;
    next.disabled = order === links.length - 1;
    if (push && link.href !== window.location.href) window.history.pushState(null, '', link.href);
    const image = new Image();
    image.alt = link.dataset.name;
    image.draggable = false;
    image.decoding = 'async';
    image.dataset.schematicImage = '';
    drawing.replaceWith(image);
    drawing = image;
    watchImage(image, link);
    annotations?.load(Number(link.dataset.schematicSheet));
    image.src = link.dataset.image;
  }

  const changeSheet = (offset) => selectSheet(links[links.indexOf(selection) + offset]);
  const applyFilter = () => {
    const query = filter.value.trim().toLocaleLowerCase();
    links.forEach((link) => { link.hidden = !link.dataset.name.toLocaleLowerCase().includes(query); });
    browser.querySelector('[data-schematic-no-match]').hidden = links.some((link) => !link.hidden);
  };

  filter.addEventListener('input', applyFilter);
  filter.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') links.find((link) => !link.hidden)?.click();
  });
  browser.addEventListener('click', (event) => {
    const link = event.target.closest('[data-schematic-sheet]');
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    event.preventDefault();
    selectSheet(link);
    if (mobile.matches) browser.open = false;
  });
  window.addEventListener('popstate', () => {
    const id = new URLSearchParams(window.location.search).get('sheet');
    selectSheet(links.find((link) => link.dataset.schematicSheet === id) || loadedLink, false);
  });
  previous.addEventListener('click', () => changeSheet(-1));
  next.addEventListener('click', () => changeSheet(1));
  zoomOut.addEventListener('click', () => zoomDrawing(1 / 1.35));
  zoomIn.addEventListener('click', () => zoomDrawing(1.35));
  fitButton.addEventListener('click', fitDrawing);

  stage.addEventListener('wheel', (event) => {
    if (!view.ready || (!event.ctrlKey && document.activeElement !== stage)) return;
    event.preventDefault();
    zoomDrawing(Math.exp(clamp(-event.deltaY * .003, -.38, .38)), { x: event.clientX, y: event.clientY });
  }, { passive: false });
  const step = { ArrowLeft: [36, 0], ArrowRight: [-36, 0], ArrowUp: [0, 36], ArrowDown: [0, -36] };
  stage.addEventListener('keydown', (event) => {
    if (event.ctrlKey || event.metaKey || event.altKey) return;
    if (event.key === '+' || event.key === '=') zoomDrawing(1.35);
    else if (event.key === '-') zoomDrawing(1 / 1.35);
    else if (event.key === '0' || event.key === 'Home') fitDrawing();
    else if (event.key === 'PageUp') changeSheet(-1);
    else if (event.key === 'PageDown') changeSheet(1);
    else if (Object.hasOwn(step, event.key)) {
      view.x += step[event.key][0];
      view.y += step[event.key][1];
      paint();
    } else return;
    event.preventDefault();
  });

  function gesture() {
    const [one, two] = pointers.values();
    if (!two) return one && { x: one.x, y: one.y, distance: 0 };
    return { x: (one.x + two.x) / 2, y: (one.y + two.y) / 2, distance: Math.hypot(one.x - two.x, one.y - two.y) };
  }
  stage.addEventListener('pointerdown', (event) => {
    if (annotations?.pointerDown(event)) return;
    if (!view.ready || event.button !== 0 || pointers.size >= 2) return;
    stage.focus({ preventScroll: true });
    stage.setPointerCapture(event.pointerId);
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    stage.classList.add('is-dragging');
  });
  stage.addEventListener('pointermove', (event) => {
    if (annotations?.pointerMove(event)) return;
    if (!view.ready || !pointers.has(event.pointerId)) return;
    const before = gesture();
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    const after = gesture();
    view.x += after.x - before.x;
    view.y += after.y - before.y;
    if (before.distance > 0 && after.distance > 0) zoomDrawing(after.distance / before.distance, after);
    else paint();
  });
  for (const event of ['pointerup', 'pointercancel', 'lostpointercapture']) stage.addEventListener(event, (pointerEvent) => {
    const { pointerId } = pointerEvent;
    annotations?.pointerEnd(pointerEvent);
    pointers.delete(pointerId);
    if (!pointers.size) stage.classList.remove('is-dragging');
  });

  expandButton.addEventListener('click', () => {
    if (expanded.open) {
      hub.closeDialog(expanded);
      return;
    }
    expanded.append(panel);
    expandButton.setAttribute('aria-pressed', 'true');
    expandButton.setAttribute('aria-label', 'Close expanded viewer');
    expandButton.title = 'Close expanded viewer';
    expandButton.replaceChildren(hub.icon('corners-in'));
    hub.showDialog(expanded);
    expandButton.focus({ preventScroll: true });
    paint();
  });
  expanded.addEventListener('close', () => {
    workspace.append(panel);
    expandButton.setAttribute('aria-pressed', 'false');
    expandButton.setAttribute('aria-label', 'Expand drawing');
    expandButton.title = 'Expand drawing';
    expandButton.replaceChildren(hub.icon('corners-out'));
    expandButton.focus({ preventScroll: true });
    paint();
  });
  new ResizeObserver(paint).observe(stage);
  stage.classList.add('is-interactive');
  annotations = createAnnotationEditor();
  annotations?.initialise();
  watchImage(drawing, loadedLink);

  function createAnnotationEditor() {
    const layer = stage.querySelector('[data-annotation-layer]');
    const stateTemplate = panel.querySelector('[data-schematic-annotation-state]');
    if (!layer || !stateTemplate) return null;
    const canEdit = root.dataset.canAnnotate === '1';
    const toolButtons = panel.querySelectorAll('[data-annotation-tool]');
    const draftActions = panel.querySelector('[data-annotation-draft-actions]');
    const selectionActions = panel.querySelector('[data-annotation-selection-actions]');
    const finishButton = panel.querySelector('[data-annotation-finish]');
    const help = panel.querySelector('[data-schematic-help]');
    const dialog = root.querySelector('[data-schematic-annotation-dialog]');
    const form = dialog?.querySelector('[data-schematic-annotation-form]');
    const formError = dialog?.querySelector('[data-schematic-annotation-error]');
    const categoryControls = panel.querySelector('[data-annotation-category-controls]');
    const categoryFilter = panel.querySelector('[data-annotation-category-filter]');
    const manageCategories = panel.querySelector('[data-annotation-categories-open]');
    const annotationInfo = stage.querySelector('[data-schematic-annotation-info]');
    const infoOverlay = annotationInfo.parentElement;
    const infoFields = annotationInfo.querySelectorAll('[data-annotation-info-field]');
    const lastSeenBadge = stage.querySelector('[data-annotation-last-seen-badge]');
    const annotationMenu = panel.querySelector('[data-annotation-menu]');
    const annotationMenuButton = panel.querySelector('[data-annotation-menu-open]');
    const annotationMenuLabel = annotationMenu?.querySelector('[data-annotation-menu-label]');
    const annotationMenuItems = [...(annotationMenu?.querySelectorAll('[role="menuitem"]') ?? [])];
    const lastSeenAction = annotationMenu?.querySelector('[data-last-seen-action]');
    const lastSeenTime = new Intl.DateTimeFormat('en-GB', { dateStyle: 'medium', timeStyle: 'short' });
    const badgeGap = 5;
    const svgNS = 'http://www.w3.org/2000/svg';
    const records = new Map();
    const categories = new Map();
    const writesBySheet = new Map();
    const defaults = { label: '', area: '', secondary_area: '', colour: '#d97706', opacity: .65, border_width: 3 };
    const toolHelp = {
      pan: 'Drag to pan. Use +, − and 0 when the drawing is focused.',
      select: 'Drag an annotation to move it. Drag a handle to resize; drag polygon vertices to edit them.',
      info: 'Hover to preview details. Click or tap an annotation to keep its details visible. Click or tap again to clear.',
      polygon: 'Click to add polygon points. Double-click or press Enter to finish; Escape cancels.',
    };
    let tool = 'pan';
    let sheetId = Number(loadedLink.dataset.schematicSheet);
    let selectedId = null;
    let hoveredId = null;
    let lastSeen = null;
    let lastSeenWrite = null;
    let categoryWrite = null;
    let menuTarget = null;
    let draft = null;
    let cursor = null;
    let operation = null;
    let loadSequence = 0;
    let loading = false;
    let editorSession = 0;
    let editorAnnotationId = null;

    const svg = (name, attributes = {}) => {
      const element = document.createElementNS(svgNS, name);
      Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, value));
      return element;
    };
    const clone = (value) => JSON.parse(JSON.stringify(value));
    const clampPoint = (point) => ({ x: clamp(point.x, 0, 1), y: clamp(point.y, 0, 1) });
    const box = (geometry) => {
      if (geometry.points) {
        const xs = geometry.points.map((point) => point.x);
        const ys = geometry.points.map((point) => point.y);
        return { left: Math.min(...xs), top: Math.min(...ys), right: Math.max(...xs), bottom: Math.max(...ys) };
      }
      return { left: geometry.x, top: geometry.y, right: geometry.x + geometry.width, bottom: geometry.y + geometry.height };
    };
    const centre = (geometry) => {
      const bounds = box(geometry);
      return { x: (bounds.left + bounds.right) / 2, y: bounds.top };
    };
    const sameGeometry = (one, two) => JSON.stringify(one) === JSON.stringify(two);
    const endpoint = (id = null) => `/api/schematics/sets/${setId}/sheets/${sheetId}/annotations${id === null ? '' : `/${id}`}`;
    const isBusy = () => loading || writesBySheet.has(sheetId) || categoryWrite !== null;
    const activeInfoId = () => hoveredId ?? selectedId;
    const activeCategoryId = () => Number(categoryFilter.value) || null;
    const categoryIdFor = (annotation) => categories.has(annotation.category_id) ? annotation.category_id : null;
    const matchesCategory = (annotation) => annotation && (!categoryFilter.value || categoryIdFor(annotation) === activeCategoryId());
    const categoryOptions = () => [...categories.values()]
      .sort((first, second) => first.name.localeCompare(second.name))
      .map(({ id, name }) => new Option(name, String(id)));

    function updateCategoryControls() {
      const filterValue = categoryFilter.value;
      categoryFilter.replaceChildren(new Option('All categories', ''), new Option('Uncategorised', 'uncategorised'), ...categoryOptions());
      if (categories.size && (filterValue === 'uncategorised' || categories.has(Number(filterValue)))) {
        categoryFilter.value = filterValue;
      }
      categoryFilter.hidden = categories.size === 0;
      categoryControls.hidden = categoryFilter.hidden && !manageCategories;
    }

    function setCategories(list) {
      categories.clear();
      list.forEach((category) => categories.set(category.id, category));
      updateCategoryControls();
    }

    function pointFromEvent(event, requireInside = false) {
      const bounds = canvas.getBoundingClientRect();
      if (!bounds.width || !bounds.height) return requireInside ? null : { x: 0, y: 0 };
      const point = { x: (event.clientX - bounds.left) / bounds.width, y: (event.clientY - bounds.top) / bounds.height };
      if (requireInside && (point.x < 0 || point.x > 1 || point.y < 0 || point.y > 1)) return null;
      return clampPoint(point);
    }

    function select(id) {
      selectedId = id;
      render();
    }

    function updateActions() {
      const busy = isBusy();
      toolButtons.forEach((button) => {
        button.setAttribute('aria-pressed', String(button.dataset.annotationTool === tool));
        button.disabled = busy && button.dataset.annotationTool !== 'pan';
      });
      stage.classList.toggle('is-drawing-annotation', ['crosshair', 'oval', 'polygon'].includes(tool));
      stage.classList.toggle('is-selecting-annotation', tool === 'select');
      layer.dataset.mode = tool;
      const canSelectAnnotation = tool === 'select' || tool === 'info';
      const menuHint = annotationMenu && (canSelectAnnotation || tool === 'pan') ? ' Right-click an annotation for actions.' : '';
      const toolHint = (toolHelp[tool] ?? `Drag on the drawing to place a ${tool}. Press Escape to cancel.`) + menuHint;
      const noMatches = !busy && categoryFilter.value && !layer.querySelector('[data-annotation-id]');
      help.textContent = noMatches ? `No matching annotations on this drawing. ${toolHint}` : toolHint;
      categoryFilter.disabled = busy;
      if (manageCategories) manageCategories.disabled = busy;
      if (annotationMenuButton) {
        annotationMenuButton.hidden = !canSelectAnnotation || !records.has(selectedId);
        annotationMenuButton.disabled = busy || lastSeenWrite !== null;
      }
      if (!canEdit) return;
      draftActions.hidden = tool !== 'polygon' || !draft;
      finishButton.disabled = busy || !draft || draft.kind !== 'polygon' || draft.geometry.points.length < 3;
      selectionActions.hidden = tool !== 'select' || selectedId === null || !records.has(selectedId);
      selectionActions.querySelectorAll('button').forEach((button) => { button.disabled = busy; });
    }

    function setTool(nextTool) {
      if (nextTool !== 'pan' && (isBusy() || (!canEdit && nextTool !== 'info'))) return;
      closeAnnotationMenu();
      if (operation) cancelOperation();
      draft = null;
      cursor = null;
      selectedId = null;
      hoveredId = null;
      annotationInfo.hidden = true;
      tool = nextTool;
      render();
    }

    function shapeElements(annotation, preview = false) {
      const group = svg('g', {
        class: `schematic-annotation${preview ? ' schematic-annotation-preview' : ''}`,
        opacity: annotation.opacity,
      });
      if (!preview) group.dataset.annotationId = annotation.id;
      if (!preview && (canEdit || tool === 'info')) {
        group.setAttribute('role', 'button');
        group.setAttribute('tabindex', '0');
        if (tool === 'info') group.setAttribute('aria-pressed', String(annotation.id === selectedId));
        group.setAttribute('aria-label', `${annotation.kind} annotation${annotation.label ? `: ${annotation.label}` : ''}`);
      }
      const geometry = annotation.geometry;
      const bounds = box(geometry);
      const common = {
        class: 'schematic-annotation-shape', stroke: annotation.colour, 'stroke-width': annotation.border_width,
      };
      if (annotation.kind === 'crosshair') {
        group.append(svg('rect', {
          class: 'schematic-annotation-hit', x: bounds.left * 1000, y: bounds.top * 1000,
          width: (bounds.right - bounds.left) * 1000, height: (bounds.bottom - bounds.top) * 1000,
        }));
        const middleX = (bounds.left + bounds.right) * 500;
        const middleY = (bounds.top + bounds.bottom) * 500;
        group.append(
          svg('line', { ...common, x1: bounds.left * 1000, y1: middleY, x2: bounds.right * 1000, y2: middleY }),
          svg('line', { ...common, x1: middleX, y1: bounds.top * 1000, x2: middleX, y2: bounds.bottom * 1000 }),
        );
      } else if (annotation.kind === 'oval') {
        group.append(svg('ellipse', {
          ...common, cx: (bounds.left + bounds.right) * 500, cy: (bounds.top + bounds.bottom) * 500,
          rx: (bounds.right - bounds.left) * 500, ry: (bounds.bottom - bounds.top) * 500,
          fill: annotation.colour, 'fill-opacity': .18,
        }));
      } else {
        const points = geometry.points.map((point) => `${point.x * 1000},${point.y * 1000}`).join(' ');
        group.append(svg('polygon', { ...common, points, fill: annotation.colour, 'fill-opacity': .18 }));
      }
      if (annotation.label) {
        const labelPosition = centre(geometry);
        const text = svg('text', {
          class: 'schematic-annotation-label', x: labelPosition.x * 1000, y: labelPosition.y * 1000 - 10,
          'font-size': 22,
        });
        text.textContent = annotation.label;
        group.append(text);
      }
      return group;
    }

    function addHandle(group, annotation, x, y, handle, vertex = null) {
      const element = svg('circle', {
        class: `schematic-annotation-handle${vertex === null ? '' : ' schematic-annotation-vertex'}`,
        cx: x * 1000, cy: y * 1000, r: 8, 'data-annotation-interactive': '',
      });
      if (vertex === null) element.dataset.handle = handle;
      else element.dataset.vertex = vertex;
      element.setAttribute('aria-label', vertex === null ? `Resize ${handle}` : `Edit polygon point ${vertex + 1}`);
      group.append(element);
    }

    function addSelectionHandles(group, annotation) {
      const bounds = box(annotation.geometry);
      group.append(svg('rect', {
        class: 'schematic-annotation-selection', x: bounds.left * 1000, y: bounds.top * 1000,
        width: (bounds.right - bounds.left) * 1000, height: (bounds.bottom - bounds.top) * 1000,
      }));
      const xs = [bounds.left, (bounds.left + bounds.right) / 2, bounds.right];
      const ys = [bounds.top, (bounds.top + bounds.bottom) / 2, bounds.bottom];
      const names = [['nw', 'n', 'ne'], ['w', null, 'e'], ['sw', 's', 'se']];
      ys.forEach((y, row) => xs.forEach((x, column) => {
        if (names[row][column]) addHandle(group, annotation, x, y, names[row][column]);
      }));
      if (annotation.kind === 'polygon') annotation.geometry.points.forEach((point, index) => addHandle(group, annotation, point.x, point.y, null, index));
    }

    function render() {
      const previousInfo = activeInfoId();
      if (!matchesCategory(records.get(selectedId))) selectedId = null;
      if (!matchesCategory(records.get(hoveredId))) hoveredId = null;
      const children = [];
      records.forEach((annotation) => {
        if (!matchesCategory(annotation)) return;
        const group = shapeElements(annotation);
        if (canEdit && tool === 'select' && annotation.id === selectedId) addSelectionHandles(group, annotation);
        children.push(group);
      });
      if (draft) {
        const preview = clone(draft);
        if (preview.kind === 'polygon' && cursor) preview.geometry.points.push(cursor);
        if (preview.kind !== 'polygon' || preview.geometry.points.length >= 2) children.push(shapeElements(preview, true));
      }
      layer.replaceChildren(...children);
      updateActions();
      if (tool === 'info') updateInfo(previousInfo);
      paintAnnotations();
    }

    function paintAnnotations() {
      positionLastSeen();
      positionInfo();
      const bounds = canvas.getBoundingClientRect();
      if (!bounds.width) return;
      const radius = 7 * 1000 / bounds.width;
      layer.querySelectorAll('[data-handle], [data-vertex]').forEach((handle) => handle.setAttribute('r', radius));
      const fontSize = clamp(15 * 1000 / bounds.height, 10, 80);
      layer.querySelectorAll('[data-annotation-label], .schematic-annotation-label').forEach((label) => label.setAttribute('font-size', fontSize));
    }

    function visibleAnnotationBounds(annotation) {
      if (!view.ready || !matchesCategory(annotation)) return null;
      const frameWidth = stage.clientWidth;
      const frameHeight = stage.clientHeight;
      const bounds = box(annotation.geometry);
      const scale = view.fit * view.zoom;
      const canvasWidth = view.width * scale;
      const canvasHeight = view.height * scale;
      const canvasLeft = (frameWidth - canvasWidth) / 2 + view.x;
      const canvasTop = (frameHeight - canvasHeight) / 2 + view.y;
      const halfStroke = annotation.border_width * scale / 2;
      const left = Math.max(0, canvasLeft + bounds.left * canvasWidth - halfStroke);
      const right = Math.min(frameWidth, canvasLeft + bounds.right * canvasWidth + halfStroke);
      const top = Math.max(0, canvasTop + bounds.top * canvasHeight - halfStroke);
      const bottom = Math.min(frameHeight, canvasTop + bounds.bottom * canvasHeight + halfStroke);
      return right <= left || bottom <= top ? null : { frameWidth, frameHeight, left, right, top, bottom };
    }

    function positionLastSeen() {
      const bounds = visibleAnnotationBounds(records.get(lastSeen?.annotation_id));
      lastSeenBadge.hidden = !bounds;
      if (!bounds) return;
      const { frameWidth, frameHeight, left, right, bottom } = bounds;
      const width = lastSeenBadge.offsetWidth;
      const height = lastSeenBadge.offsetHeight;
      const x = clamp((left + right - width) / 2, 8, frameWidth - width - 8);
      const y = clamp(bottom + badgeGap, 8, frameHeight - height - 8);
      lastSeenBadge.style.transform = `translate(${x}px, ${y}px)`;
    }

    function positionInfo() {
      const annotation = tool === 'info' ? records.get(activeInfoId()) : null;
      if (!annotation) return;
      const bounds = visibleAnnotationBounds(annotation);
      annotationInfo.hidden = !bounds;
      if (annotationInfo.hidden) return;

      const { frameWidth, frameHeight, left, right, top, bottom } = bounds;
      const width = infoOverlay.offsetWidth;
      const height = infoOverlay.offsetHeight;
      const inset = 12;
      const gap = 10;
      const centreX = (left + right - width) / 2;
      const centreY = (top + bottom - height) / 2;
      const below = bottom + gap + (lastSeen?.annotation_id === annotation.id ? lastSeenBadge.offsetHeight + badgeGap : 0);
      const positions = [
        { x: right + gap, y: centreY, room: (frameWidth - right - gap - inset) / width },
        { x: left - width - gap, y: centreY, room: (left - gap - inset) / width },
        { x: centreX, y: below, room: (frameHeight - below - inset) / height },
        { x: centreX, y: top - height - gap, room: (top - gap - inset) / height },
      ];
      const position = positions.find(({ room }) => room >= 1)
        ?? positions.reduce((best, candidate) => candidate.room > best.room ? candidate : best);
      const x = clamp(position.x, inset, frameWidth - width - inset);
      const y = clamp(position.y, inset, frameHeight - height - inset);
      infoOverlay.style.transform = `translate(${x}px, ${y}px)`;
    }

    async function load(nextSheetId, initial = null, reselectId = null) {
      const sequence = ++loadSequence;
      closeAnnotationMenu();
      if (nextSheetId !== sheetId && dialog?.open) {
        editorSession++;
        editorAnnotationId = null;
        hub.closeDialog(dialog);
      }
      sheetId = nextSheetId;
      loading = initial === null;
      operation = null;
      selectedId = null;
      hoveredId = null;
      annotationInfo.hidden = true;
      draft = null;
      cursor = null;
      records.clear();
      if (initial) {
        initial.annotations.forEach((annotation) => records.set(annotation.id, annotation));
        lastSeen = initial.last_seen;
        setCategories(initial.categories ?? []);
      }
      render();
      layer.setAttribute('aria-busy', String(loading));
      if (!loading) return;
      try {
        // Read the drawing after pending annotation, marker or category changes.
        await Promise.allSettled([writesBySheet.get(nextSheetId), lastSeenWrite, categoryWrite]);
        if (sequence !== loadSequence) return;
        const payload = await hub.api(endpoint());
        if (sequence !== loadSequence) return;
        records.clear();
        payload.annotations.forEach((annotation) => records.set(annotation.id, annotation));
        lastSeen = payload.last_seen ?? null;
        setCategories(payload.categories ?? []);
        if (records.has(reselectId)) selectedId = reselectId;
        render();
        if (tool === 'info') updateInfo();
      } catch (error) {
        if (sequence === loadSequence) hub.toast('Annotations could not be loaded', error.message, 'error');
      } finally {
        if (sequence === loadSequence) {
          loading = false;
          layer.setAttribute('aria-busy', 'false');
          updateActions();
        }
      }
    }

    function capture(event) {
      stage.setPointerCapture(event.pointerId);
      event.preventDefault();
    }

    function pointerDown(event) {
      if (!view.ready || event.button !== 0 || tool === 'pan') return false;
      const group = event.target.closest('[data-annotation-id]');
      if (tool === 'info') return group !== null;
      if (!canEdit) return false;
      if (isBusy() || operation) return true;
      if (tool === 'select') {
        const id = group ? Number(group.dataset.annotationId) : null;
        if (id === null || !records.has(id)) {
          selectedId = null;
          render();
          return true;
        }
        select(id);
        const handle = event.target.closest('[data-handle]');
        const vertex = event.target.closest('[data-vertex]');
        operation = {
          type: vertex ? 'vertex' : handle ? 'resize' : 'move', pointerId: event.pointerId,
          id, start: pointFromEvent(event), geometry: clone(records.get(id).geometry),
          handle: handle?.dataset.handle, vertex: vertex ? Number(vertex.dataset.vertex) : null,
        };
        capture(event);
        return true;
      }
      const point = pointFromEvent(event, true);
      if (!point) return true;
      if (tool === 'polygon') {
        if (event.detail > 1) return true;
        if (!draft) draft = { kind: 'polygon', ...defaults, category_id: activeCategoryId(), geometry: { points: [] } };
        if (draft.geometry.points.length < 64) draft.geometry.points.push(point);
        cursor = point;
        render();
        return true;
      }
      draft = { kind: tool, ...defaults, category_id: activeCategoryId(), geometry: { x: point.x, y: point.y, width: .001, height: .001 } };
      operation = { type: 'draw', pointerId: event.pointerId, start: point };
      capture(event);
      render();
      return true;
    }

    function resizedGeometry(original, handle, point) {
      const before = box(original);
      const minimum = .002;
      let { left, top, right, bottom } = before;
      if (handle.includes('w')) left = clamp(point.x, 0, right - minimum);
      if (handle.includes('e')) right = clamp(point.x, left + minimum, 1);
      if (handle.includes('n')) top = clamp(point.y, 0, bottom - minimum);
      if (handle.includes('s')) bottom = clamp(point.y, top + minimum, 1);
      if (!original.points) return { x: left, y: top, width: right - left, height: bottom - top };
      return {
        points: original.points.map((originalPoint) => ({
          x: left + (originalPoint.x - before.left) * (right - left) / (before.right - before.left),
          y: top + (originalPoint.y - before.top) * (bottom - top) / (before.bottom - before.top),
        })),
      };
    }

    function pointerMove(event) {
      if (!canEdit || tool === 'pan' || tool === 'info') return false;
      if (operation?.pointerId === event.pointerId) {
        const point = pointFromEvent(event);
        if (operation.type === 'draw') {
          const start = operation.start;
          draft.geometry = {
            x: Math.min(start.x, point.x), y: Math.min(start.y, point.y),
            width: Math.max(.001, Math.abs(point.x - start.x)), height: Math.max(.001, Math.abs(point.y - start.y)),
          };
        } else {
          const annotation = records.get(operation.id);
          if (!annotation) return true;
          if (operation.type === 'move') {
            const bounds = box(operation.geometry);
            const dx = clamp(point.x - operation.start.x, -bounds.left, 1 - bounds.right);
            const dy = clamp(point.y - operation.start.y, -bounds.top, 1 - bounds.bottom);
            annotation.geometry = operation.geometry.points
              ? { points: operation.geometry.points.map((original) => ({ x: original.x + dx, y: original.y + dy })) }
              : { ...operation.geometry, x: operation.geometry.x + dx, y: operation.geometry.y + dy };
          } else if (operation.type === 'resize') {
            annotation.geometry = resizedGeometry(operation.geometry, operation.handle, point);
          } else if (operation.type === 'vertex') {
            annotation.geometry.points[operation.vertex] = point;
          }
        }
        render();
        return true;
      }
      if (tool === 'polygon' && draft) {
        cursor = pointFromEvent(event);
        render();
      }
      return true;
    }

    function pointerEnd(event) {
      if (!operation || operation.pointerId !== event.pointerId) return;
      const current = operation;
      operation = null;
      if (event.type !== 'pointerup') {
        if (current.type === 'draw') draft = null;
        else if (records.has(current.id)) records.get(current.id).geometry = current.geometry;
        render();
        return;
      }
      if (current.type === 'draw') {
        const bounds = box(draft.geometry);
        if (bounds.right - bounds.left < .008 || bounds.bottom - bounds.top < .008) {
          const size = .16;
          draft.geometry = {
            x: clamp(current.start.x - size / 2, 0, 1 - size), y: clamp(current.start.y - size / 2, 0, 1 - size),
            width: size, height: size,
          };
        }
        persist(draft, true);
      } else {
        const annotation = records.get(current.id);
        if (annotation && !sameGeometry(annotation.geometry, current.geometry)) persist(annotation);
      }
    }

    function cancelOperation() {
      if (!operation) return;
      if (operation.type === 'draw') draft = null;
      else if (records.has(operation.id)) records.get(operation.id).geometry = operation.geometry;
      operation = null;
    }

    function write(path, body) {
      const targetSheet = sheetId;
      const request = hub.api(path, { method: 'POST', body }).finally(() => {
        writesBySheet.delete(targetSheet);
        updateActions();
      });
      writesBySheet.set(targetSheet, request);
      updateActions();
      return request;
    }

    async function persist(annotation, isNew = false) {
      if (isBusy()) return null;
      const sequence = loadSequence;
      const id = isNew ? null : annotation.id;
      const body = {
        kind: annotation.kind, label: annotation.label, area: annotation.area, secondary_area: annotation.secondary_area,
        category_id: annotation.category_id ?? null,
        colour: annotation.colour, opacity: annotation.opacity, border_width: annotation.border_width, geometry: annotation.geometry,
      };
      if (!isNew) body.version = annotation.version;
      try {
        const payload = await write(endpoint(id), body);
        if (sequence !== loadSequence) return null;
        const saved = payload.annotation;
        records.set(saved.id, saved);
        if (isNew && draft === annotation) {
          selectedId = saved.id;
          draft = null;
          tool = 'select';
        }
        render();
        if (tool === 'info') updateInfo();
        return saved;
      } catch (error) {
        hub.toast('Annotation could not be saved', error.message, 'error');
        if (sequence === loadSequence) load(sheetId, null, selectedId);
        return null;
      }
    }

    async function removeSelected() {
      const annotation = records.get(selectedId);
      if (!annotation || isBusy()) return;
      const sequence = loadSequence;
      const confirmed = await hub.confirm({
        title: 'Delete this annotation?',
        message: `${annotation.label || `This ${annotation.kind}`} will be removed from the drawing. The change will be audited.`,
        confirmLabel: 'Delete annotation',
      });
      if (!confirmed || sequence !== loadSequence || isBusy()) return;
      try {
        await write(`${endpoint(annotation.id)}/delete`, { version: annotation.version });
        if (sequence !== loadSequence) return;
        records.delete(annotation.id);
        if (lastSeen?.annotation_id === annotation.id) lastSeen = null;
        selectedId = null;
        render();
        hub.toast('Annotation deleted');
      } catch (error) {
        hub.toast('Annotation could not be deleted', error.message, 'error');
        if (sequence === loadSequence) load(sheetId, null, annotation.id);
      }
    }

    function openEditor() {
      const annotation = records.get(menuTarget?.id);
      if (!annotation || !dialog || isBusy()) return;
      closeAnnotationMenu(true);
      editorSession++;
      editorAnnotationId = annotation.id;
      form.reset();
      form.elements.label.value = annotation.label;
      form.elements.category_id.replaceChildren(new Option('Uncategorised', ''), ...categoryOptions());
      form.elements.category_id.value = categoryIdFor(annotation) ?? '';
      form.elements.area.value = annotation.area ?? '';
      form.elements.secondary_area.value = annotation.secondary_area ?? '';
      form.elements.colour.value = annotation.colour;
      form.elements.opacity.value = Math.round(annotation.opacity * 100);
      form.elements.border_width.value = annotation.border_width;
      formError.hidden = true;
      hub.showDialog(dialog);
    }

    function toggleInfo(group) {
      const id = Number(group.dataset.annotationId);
      if (!records.has(id) || !view.ready || isBusy()) return;
      const previousId = activeInfoId();
      layer.querySelector('[aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
      selectedId = selectedId === id ? null : id;
      hoveredId = null;
      if (selectedId !== null) group.setAttribute('aria-pressed', 'true');
      updateActions();
      updateInfo(previousId);
    }

    function trackInfoHover(event) {
      if (tool !== 'info' || event.pointerType === 'touch' || !view.ready || isBusy()) return;
      const group = event.target.closest('[data-annotation-id]');
      if (group && group === event.relatedTarget?.closest?.('[data-annotation-id]')) return;
      const id = group ? Number(group.dataset.annotationId) : null;
      if (hoveredId === id) return;
      const previousId = activeInfoId();
      hoveredId = id;
      updateInfo(previousId);
    }

    function updateInfo(previousId) {
      const id = activeInfoId();
      if (id === previousId) return;
      const annotation = records.get(id);
      if (!annotation) {
        annotationInfo.hidden = true;
        return;
      }
      const markedAt = lastSeen?.annotation_id === id ? lastSeenTime.format(new Date(lastSeen.marked_at)) : '';
      const details = { ...annotation, last_seen: markedAt, category: categories.get(annotation.category_id)?.name };
      infoFields.forEach((field) => {
        const value = details[field.dataset.annotationInfoField] ?? '';
        field.hidden = value === '';
        field.querySelector('dd').textContent = value;
      });
      positionInfo();
    }

    function openAnnotationMenu(group, point = null, trigger = group) {
      if (!annotationMenu || !group || isBusy() || lastSeenWrite || !view.ready || operation || draft) return false;
      const annotation = records.get(Number(group.dataset.annotationId));
      if (!annotation) return false;
      closeAnnotationMenu();
      const marked = lastSeen?.annotation_id !== annotation.id;
      menuTarget = { id: annotation.id, marked, trigger };
      annotationMenuLabel.textContent = annotation.label || 'Annotation';
      if (lastSeenAction) lastSeenAction.textContent = marked ? 'Set as Last Seen' : 'Clear Last Seen';
      annotationMenu.hidden = false;
      if (trigger === annotationMenuButton) trigger.setAttribute('aria-expanded', 'true');
      const anchor = trigger.getBoundingClientRect();
      const left = clamp(point?.clientX ?? anchor.left, 8, Math.max(8, window.innerWidth - annotationMenu.offsetWidth - 8));
      const top = clamp(point?.clientY ?? anchor.bottom + 4, 8, Math.max(8, window.innerHeight - annotationMenu.offsetHeight - 8));
      annotationMenu.style.left = `${left}px`;
      annotationMenu.style.top = `${top}px`;
      annotationMenuItems[0].focus({ preventScroll: true });
      return true;
    }

    function closeAnnotationMenu(restoreFocus = false) {
      if (!menuTarget) return;
      const { trigger } = menuTarget;
      menuTarget = null;
      annotationMenu.hidden = true;
      annotationMenuButton.setAttribute('aria-expanded', 'false');
      if (restoreFocus && trigger.isConnected) trigger.focus({ preventScroll: true });
    }

    async function saveLastSeen() {
      if (!menuTarget || isBusy() || lastSeenWrite) return;
      const { id, marked, trigger } = menuTarget;
      lastSeenWrite = hub.api(`${endpoint(id)}/last-seen`, { method: 'POST', body: { marked } });
      closeAnnotationMenu();
      updateActions();
      try {
        const payload = await lastSeenWrite;
        lastSeen = payload.last_seen;
        positionLastSeen();
        if (tool === 'info') updateInfo();
      } catch (error) {
        hub.toast('Last Seen could not be saved', error.message, 'error');
      } finally {
        lastSeenWrite = null;
        updateActions();
        if (trigger.isConnected && document.activeElement === document.body) trigger.focus({ preventScroll: true });
      }
    }

    function setupAnnotationMenu() {
      if (!annotationMenu) return;
      layer.addEventListener('contextmenu', (event) => {
        const group = event.target.closest('[data-annotation-id]');
        const point = event.clientX || event.clientY ? event : null;
        if (openAnnotationMenu(group, point)) event.preventDefault();
      });
      annotationMenuButton.addEventListener('click', () => {
        const group = layer.querySelector(`[data-annotation-id="${selectedId}"]`);
        openAnnotationMenu(group, null, annotationMenuButton);
      });
      annotationMenu.querySelector('[data-annotation-edit]')?.addEventListener('click', openEditor);
      lastSeenAction?.addEventListener('click', saveLastSeen);
      annotationMenu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
          event.preventDefault();
          closeAnnotationMenu(true);
          return;
        }
        const direction = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0;
        if (!direction) return;
        event.preventDefault();
        const index = annotationMenuItems.indexOf(document.activeElement);
        annotationMenuItems[(index + direction + annotationMenuItems.length) % annotationMenuItems.length].focus({ preventScroll: true });
      });
      annotationMenu.addEventListener('focusout', (event) => {
        if (!annotationMenu.contains(event.relatedTarget)) closeAnnotationMenu();
      });
      document.addEventListener('pointerdown', (event) => {
        if (menuTarget && !annotationMenu.contains(event.target)) closeAnnotationMenu();
      });
      window.addEventListener('resize', () => closeAnnotationMenu());
    }

    async function finishPolygon() {
      if (tool !== 'polygon' || !draft || draft.geometry.points.length < 3 || isBusy()) return;
      cursor = null;
      await persist(draft, true);
    }

    function setupCategoryManager() {
      const manager = root.querySelector('[data-schematic-category-dialog]');
      const editor = manager.querySelector('[data-schematic-category-form]');
      const selection = editor.elements.category_id;
      const name = editor.elements.name;
      const message = editor.querySelector('[data-schematic-category-error]');
      const remove = editor.querySelector('[data-schematic-category-delete]');
      const submit = editor.querySelector('[type="submit"]');
      const endpoint = `/api/schematics/sets/${setId}/annotation-categories`;
      const selectedCategory = () => categories.get(Number(selection.value));

      function editSelection() {
        const category = selectedCategory();
        name.value = category?.name ?? '';
        remove.hidden = !category;
        message.hidden = true;
      }

      function refreshSelection(id = '') {
        selection.replaceChildren(new Option('New category', ''), ...categoryOptions());
        selection.value = id;
        editSelection();
      }

      async function changeCategory(deleting = false) {
        if (isBusy()) return;
        const category = selectedCategory();
        if (deleting) {
          if (!category || !await hub.confirm({
            title: 'Delete this category?',
            message: `Annotations in “${category.name}” will become uncategorised.`,
            confirmLabel: 'Delete category', danger: true,
          }) || isBusy()) return;
        }
        const url = category ? `${endpoint}/${category.id}${deleting ? '/delete' : ''}` : endpoint;
        const body = deleting ? {} : { name: name.value };
        if (category) body.version = category.version;
        const inputs = [selection, name, remove, submit];
        inputs.forEach((input) => { input.disabled = true; });
        message.hidden = true;
        categoryWrite = hub.api(url, { method: 'POST', body });
        updateActions();
        try {
          const { category: saved } = await categoryWrite;
          if (deleting) categories.delete(category.id);
          else categories.set(saved.id, saved);
          updateCategoryControls();
          refreshSelection(saved?.id ?? '');
          if (deleting && !loading) await load(sheetId, null, selectedId);
          if (tool === 'info') updateInfo();
          hub.toast(deleting ? 'Category deleted' : 'Category saved');
        } catch (error) {
          message.textContent = error.message;
          message.hidden = false;
          if (!manager.open) hub.toast('Category could not be updated', error.message, 'error');
        } finally {
          categoryWrite = null;
          inputs.forEach((input) => { input.disabled = false; });
          updateActions();
        }
      }

      manageCategories.addEventListener('click', () => {
        refreshSelection();
        hub.showDialog(manager);
      });
      selection.addEventListener('change', editSelection);
      remove.addEventListener('click', () => changeCategory(true));
      editor.addEventListener('submit', (event) => {
        event.preventDefault();
        changeCategory();
      });
    }

    function initialise() {
      let initial = { annotations: [], last_seen: null };
      try { initial = JSON.parse(stateTemplate.content.textContent); } catch { /* Use the empty viewer state. */ }
      load(sheetId, initial);
      setupAnnotationMenu();
      categoryFilter.addEventListener('change', () => {
        closeAnnotationMenu();
        if (operation) cancelOperation();
        if (draft) draft.category_id = activeCategoryId();
        render();
      });
      toolButtons.forEach((button) => button.addEventListener('click', () => setTool(button.dataset.annotationTool)));
      stage.addEventListener('pointerover', trackInfoHover);
      stage.addEventListener('pointerleave', trackInfoHover);
      layer.addEventListener('click', (event) => {
        if (tool !== 'info') return;
        const group = event.target.closest('[data-annotation-id]');
        if (group) toggleInfo(group);
      });
      layer.addEventListener('keydown', (event) => {
        if (isBusy()) return;
        const group = event.target.closest('[data-annotation-id]');
        if (!group) return;
        if ((event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) && openAnnotationMenu(group)) {
          event.preventDefault();
          return;
        }
        if (event.key !== 'Enter' && event.key !== ' ') return;
        if (tool === 'info') {
          event.preventDefault();
          toggleInfo(group);
        } else if (canEdit) {
          event.preventDefault();
          setTool('select');
          select(Number(group.dataset.annotationId));
        }
      });
      stage.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && (draft || operation || tool !== 'pan')) {
          cancelOperation();
          draft = null;
          cursor = null;
          setTool('pan');
          event.preventDefault();
        } else if (event.key === 'Enter' && tool === 'polygon') {
          finishPolygon();
          event.preventDefault();
        } else if (event.key === 'Delete' && tool === 'select' && selectedId !== null) {
          removeSelected();
          event.preventDefault();
        }
      });
      if (!canEdit) return;
      setupCategoryManager();
      finishButton.addEventListener('click', finishPolygon);
      panel.querySelector('[data-annotation-cancel]').addEventListener('click', () => { draft = null; cursor = null; render(); });
      panel.querySelector('[data-annotation-delete]').addEventListener('click', removeSelected);
      stage.addEventListener('dblclick', (event) => {
        if (tool !== 'polygon') return;
        event.preventDefault();
        finishPolygon();
      });
      form?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const annotation = records.get(editorAnnotationId);
        if (!annotation || isBusy()) return;
        const session = editorSession;
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        formError.hidden = true;
        const updated = {
          ...annotation, label: form.elements.label.value, area: form.elements.area.value,
          category_id: Number(form.elements.category_id.value) || null,
          secondary_area: form.elements.secondary_area.value, colour: form.elements.colour.value,
          opacity: Number(form.elements.opacity.value) / 100, border_width: Number(form.elements.border_width.value),
        };
        const saved = await persist(updated);
        if (session !== editorSession) return;
        submit.disabled = false;
        if (saved) hub.closeDialog(dialog);
        else {
          formError.textContent = 'The annotation could not be saved. Review the drawing and try again.';
          formError.hidden = false;
        }
      });
    }

    return { initialise, load, pointerDown, pointerMove, pointerEnd, paint: paintAnnotations };
  }

  function setupDrawingUploads() {
    const dialog = root.querySelector('[data-schematic-drawing-dialog]');
    if (!dialog) return null;
    const form = dialog.querySelector('[data-schematic-drawing-form]');
    const title = form.querySelector('[data-schematic-drawing-upload-title]');
    const destination = form.querySelector('[data-schematic-drawing-destination]');
    const target = form.querySelector('[data-schematic-drawing-target]');
    const setName = form.querySelector('[data-schematic-drawing-set-name]');
    const replaceNote = form.querySelector('[data-schematic-drawing-replace-note]');
    const message = form.querySelector('[data-schematic-drawing-upload-status]');
    const submit = form.querySelector('[type="submit"]');
    let replacing = null;
    let uploading = false;

    function showSetName() {
      const newSet = !replacing && target.value === 'new';
      setName.hidden = !newSet;
      form.elements.set_name.required = newSet;
      form.elements.set_name.disabled = !newSet;
    }

    function openUpload(drawing = null) {
      if (uploading) return;
      replacing = drawing?.dataset ?? null;
      form.reset();
      const label = replacing ? 'Replace drawing' : 'Add drawing';
      title.textContent = label;
      submit.textContent = label;
      form.elements.name.value = replacing?.name ?? '';
      destination.hidden = !setId || Boolean(replacing);
      replaceNote.hidden = !replacing;
      message.hidden = true;
      showSetName();
      hub.showDialog(dialog);
    }

    root.querySelector('[data-schematic-add-drawing]').addEventListener('click', () => openUpload());
    target.addEventListener('change', showSetName);
    form.elements.drawing.addEventListener('change', () => {
      const file = form.elements.drawing.files[0];
      if (file && !form.elements.name.value.trim()) {
        form.elements.name.value = file.name.replace(/\.(?:png|dxf)$/i, '').slice(0, 180);
      }
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (uploading) return;
      const body = new FormData(form);
      const base = '/api/schematics';
      const setPath = `${base}/sets/${setId}/sheets`;
      const path = replacing ? `${setPath}/${replacing.schematicSheet}` : (target.value === 'new' ? `${base}/sheets` : setPath);
      if (replacing) body.set('version', replacing.version);
      uploading = true;
      submit.disabled = true;
      message.classList.remove('is-error');
      message.textContent = /\.dxf$/i.test(body.get('drawing').name) ? 'Uploading and rendering DXF…' : 'Uploading drawing…';
      message.hidden = false;
      try {
        const { drawing } = await hub.api(path, { method: 'POST', body });
        const drawingUrl = new URL(libraryUrl);
        drawingUrl.searchParams.set('set', drawing.set_id);
        drawingUrl.searchParams.set('sheet', drawing.id);
        window.location.assign(drawingUrl);
      } catch (error) {
        uploading = false;
        submit.disabled = false;
        message.textContent = error.message;
        message.classList.add('is-error');
        if (!dialog.open) hub.toast('Drawing could not be saved', error.message, 'error');
      }
    });
    return openUpload;
  }

  function setupCameraRegister() {
    const register = root.querySelector('[data-schematic-camera-register]');
    if (!register) return;
    const { cameras, statuses } = JSON.parse(register.querySelector('[data-schematic-camera-state]').content.textContent);
    const records = new Map(cameras.map((camera) => [camera.id, camera]));
    const filter = register.querySelector('[data-schematic-camera-filter]');
    const list = register.querySelector('[data-schematic-camera-list]');
    const empty = register.querySelector('[data-schematic-camera-empty]');
    const count = register.querySelector('[data-schematic-camera-count]');
    const template = register.querySelector('[data-schematic-camera-row]');
    const order = new Intl.Collator(undefined, { numeric: true });
    const query = () => filter.value.trim().replace(/^camera\s+/i, '').toUpperCase();
    const matches = (camera, term) => camera.camera_number.includes(term) || camera.asset_id.toUpperCase().includes(term);

    function render() {
      const term = query();
      const visible = [...records.values()].filter((camera) => matches(camera, term));
      visible.sort((a, b) => order.compare(a.camera_number, b.camera_number));
      list.replaceChildren(...visible.map((camera) => {
        const row = template.content.firstElementChild.cloneNode(true);
        row.querySelector('[data-schematic-camera-number]').textContent = `Camera ${camera.camera_number}`;
        const asset = row.querySelector('[data-schematic-camera-asset]');
        asset.hidden = camera.asset_id === '';
        asset.textContent = `Asset ID ${camera.asset_id}`;
        const status = row.querySelector('[data-schematic-camera-status]');
        status.dataset.status = camera.maintenance_status;
        status.textContent = statuses[camera.maintenance_status] ?? statuses.unrecorded;
        const edit = row.querySelector('[data-schematic-camera-edit]');
        if (edit) {
          edit.dataset.schematicCameraEdit = camera.id;
          edit.setAttribute('aria-label', `Edit camera ${camera.camera_number}`);
        }
        return row;
      }));
      count.textContent = records.size;
      empty.hidden = visible.length > 0;
      empty.textContent = records.size ? 'No matching cameras.' : 'No camera records in this set.';
    }

    filter.addEventListener('input', render);
    render();

    const dialog = root.querySelector('[data-schematic-camera-dialog]');
    if (!dialog) return;
    const form = dialog.querySelector('[data-schematic-camera-form]');
    const message = dialog.querySelector('[data-schematic-camera-error]');
    const submit = form.querySelector('[type="submit"]');
    const endpoint = `/api/schematics/sets/${setId}/cameras`;
    let editing = null;
    let saving = false;

    function openEditor(camera = null) {
      if (saving) return;
      editing = camera;
      form.reset();
      if (camera) {
        form.elements.camera_number.value = camera.camera_number;
        form.elements.asset_id.value = camera.asset_id;
        form.elements.maintenance_status.value = camera.maintenance_status;
      }
      dialog.querySelector('[data-schematic-camera-title]').textContent = camera ? 'Edit camera' : 'Add camera';
      message.hidden = true;
      hub.showDialog(dialog);
    }

    register.querySelector('[data-schematic-camera-add]').addEventListener('click', () => openEditor());
    list.addEventListener('click', (event) => {
      const edit = event.target.closest('[data-schematic-camera-edit]');
      if (edit) openEditor(records.get(Number(edit.dataset.schematicCameraEdit)));
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (saving) return;
      const body = Object.fromEntries(new FormData(form));
      const url = editing ? `${endpoint}/${editing.id}` : endpoint;
      if (editing) body.version = editing.version;
      saving = true;
      submit.disabled = true;
      message.hidden = true;
      try {
        const { camera } = await hub.api(url, { method: 'POST', body });
        records.set(camera.id, camera);
        if (!matches(camera, query())) filter.value = camera.camera_number;
        render();
        if (dialog.open) {
          hub.closeDialog(dialog);
          list.querySelector(`[data-schematic-camera-edit="${camera.id}"]`)?.focus({ preventScroll: true });
        }
        hub.toast('Camera record saved');
      } catch (error) {
        message.textContent = error.message;
        message.hidden = false;
        if (!dialog.open) hub.toast('Camera record could not be saved', error.message, 'error');
      } finally {
        saving = false;
        submit.disabled = false;
      }
    });
  }
})();

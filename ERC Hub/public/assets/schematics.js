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
  let drawing = stage.querySelector('[data-schematic-image]');
  let selection = loadedLink;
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
    if (!view.ready || event.button !== 0 || pointers.size >= 2) return;
    stage.focus({ preventScroll: true });
    stage.setPointerCapture(event.pointerId);
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    stage.classList.add('is-dragging');
  });
  stage.addEventListener('pointermove', (event) => {
    if (!view.ready || !pointers.has(event.pointerId)) return;
    const before = gesture();
    pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    const after = gesture();
    view.x += after.x - before.x;
    view.y += after.y - before.y;
    if (before.distance > 0 && after.distance > 0) zoomDrawing(after.distance / before.distance, after);
    else paint();
  });
  for (const event of ['pointerup', 'pointercancel', 'lostpointercapture']) stage.addEventListener(event, ({ pointerId }) => {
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
  watchImage(drawing, loadedLink);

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

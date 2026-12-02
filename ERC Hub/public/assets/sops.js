(() => {
  'use strict';

  const library = document.querySelector('[data-sop-library]');
  if (!library) return;

  const find = (name) => library.querySelector(`[data-sop-${name}]`);
  const search = find('search');
  const count = find('count');
  const empty = find('empty');
  const dialog = find('dialog');
  const stage = find('stage');
  const previous = find('previous');
  const next = find('next');
  const filters = [...library.querySelectorAll('[data-sop-filter]')];
  const motion = matchMedia('(prefers-reduced-motion: reduce)');
  const animations = new WeakMap();
  const cards = [...library.querySelectorAll('[data-sop-card]')].map((element) => {
    const title = element.querySelector('[data-sop-title]').textContent;
    const topic = element.querySelector('[data-sop-topic]').textContent;
    const summary = element.querySelector('[data-sop-summary]').textContent;
    return {
      element, title, topic, summary,
      preview: element.querySelector('[data-sop-preview]'),
      original: element.querySelector('[data-sop-original]').href,
      searchable: `${title} ${topic} ${summary}`.toLowerCase(),
    };
  });
  let visible = cards;
  let selectedTopic = '';
  let activeIndex = 0;
  let opener;
  let loadTimer;

  function animate(element, keyframes, duration, delay = 0) {
    animations.get(element)?.cancel();
    if (motion.matches || typeof element.animate !== 'function') return;
    animations.set(element, element.animate(keyframes, {
      duration, delay, easing: 'cubic-bezier(.2,.75,.22,1)', fill: 'backwards',
    }));
  }

  function reveal(element, delay = 0) {
    animate(element, [
      { opacity: 0, transform: 'translateY(9px)' },
      { opacity: 1, transform: 'translateY(0)' },
    ], 270, delay);
  }

  function updateFilters() {
    const terms = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const oldPositions = new Map(visible.map(({ element }) => [element, element.getBoundingClientRect()]));
    visible = cards.filter(({ element, searchable }) =>
      (!selectedTopic || element.dataset.topic === selectedTopic) &&
      terms.every((term) => searchable.includes(term))
    );
    const matching = new Set(visible);
    cards.forEach((card) => {
      animations.get(card.element)?.cancel();
      card.element.hidden = !matching.has(card);
    });
    filters.forEach((button) => {
      button.setAttribute('aria-pressed', String(button.dataset.sopFilter === selectedTopic));
    });
    const label = `${visible.length} ${visible.length === 1 ? 'procedure' : 'procedures'}`;
    if (count.textContent !== label) count.textContent = label;
    empty.hidden = visible.length !== 0;

    const positions = visible.map(({ element }) => element.getBoundingClientRect());
    visible.forEach(({ element }, index) => {
      const old = oldPositions.get(element);
      if (!old) {
        reveal(element, Math.min(index, 5) * 22);
        return;
      }
      const current = positions[index];
      const x = old.left - current.left;
      const y = old.top - current.top;
      if (Math.abs(x) + Math.abs(y) > 1) {
        animate(element, [
          { transform: `translate(${x}px, ${y}px)` },
          { transform: 'translate(0, 0)' },
        ], 320);
      }
    });
  }

  function loadPreview(direction = 0) {
    clearTimeout(loadTimer);
    const card = visible[activeIndex];
    find('preview-title').textContent = card.title;
    find('preview-topic').textContent = card.topic;
    find('preview-summary').textContent = card.summary;
    find('open-original').href = card.original;
    find('popout').href = card.preview.href;
    find('position').textContent = `${activeIndex + 1} of ${visible.length}`;
    previous.disabled = next.disabled = visible.length < 2;
    if (!dialog.open) window.ERCHub.showDialog(dialog);

    const status = document.createElement('span');
    status.className = 'sop-slide-status';
    status.setAttribute('role', 'status');
    status.textContent = 'Loading Google Slides…';

    const frame = document.createElement('iframe');
    frame.title = `${card.title} slide preview`;
    frame.referrerPolicy = 'no-referrer';
    frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
    frame.allowFullscreen = true;
    frame.addEventListener('load', () => {
      if (!frame.isConnected) return;
      clearTimeout(loadTimer);
      status.remove();
    }, { once: true });
    frame.src = card.preview.href;
    stage.replaceChildren(frame, status);
    loadTimer = setTimeout(() => {
      status.textContent = 'Still waiting for Google Slides. You can open the preview in a new tab.';
    }, 8500);

    if (direction) {
      animate(stage, [
        { opacity: .4, transform: `translateX(${direction * 12}px)` },
        { opacity: 1, transform: 'translateX(0)' },
      ], 240);
    }
  }

  function changePreview(direction) {
    activeIndex = (activeIndex + direction + visible.length) % visible.length;
    loadPreview(direction);
  }

  library.querySelectorAll('[data-sop-controls]').forEach((control) => { control.hidden = false; });
  search.addEventListener('input', updateFilters);
  filters.forEach((button) => button.addEventListener('click', () => {
    if (selectedTopic === button.dataset.sopFilter) return;
    selectedTopic = button.dataset.sopFilter;
    updateFilters();
  }));
  find('reset').addEventListener('click', () => {
    search.value = '';
    selectedTopic = '';
    search.focus();
    updateFilters();
  });

  if (typeof dialog.showModal === 'function' && window.ERCHub?.showDialog) {
    cards.forEach((card) => {
      card.preview.setAttribute('aria-haspopup', 'dialog');
      card.preview.addEventListener('click', (event) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        opener = card.preview;
        activeIndex = visible.indexOf(card);
        loadPreview();
        animate(dialog, [
          { opacity: 0, transform: 'translateY(12px) scale(.975)' },
          { opacity: 1, transform: 'translateY(0) scale(1)' },
        ], 270);
      });
    });
    previous.addEventListener('click', () => changePreview(-1));
    next.addEventListener('click', () => changePreview(1));
    dialog.addEventListener('close', () => {
      clearTimeout(loadTimer);
      stage.replaceChildren();
      opener?.focus({ preventScroll: true });
      opener = null;
    });
  }

  library.querySelectorAll('[data-sop-intro]').forEach((element, index) => reveal(element, index * 65));
  library.querySelectorAll('[data-sop-sheet]').forEach((element, index) => {
    animate(element, [
      { opacity: 0, transform: `translateY(${index ? 12 : -9}px)` },
      { opacity: 1, transform: 'translateY(0)' },
    ], 430, 110 + index * 90);
  });
  cards.forEach(({ element }, index) => reveal(element, Math.min(index, 6) * 30));
})();

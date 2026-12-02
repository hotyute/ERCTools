(() => {
  'use strict';

  const hub = window.ERCHub;
  const catalogue = document.querySelector('[data-hub-icon-catalogue]');
  if (!hub || !catalogue) return;

  const labels = {
    'book-open-text': 'Open book',
    'calendar-dots': 'Calendar',
    'calendar-star': 'Calendar event',
    'chats-circle': 'Conversations',
    'file-text': 'Document',
    'globe-hemisphere-west': 'Globe',
    'house-line': 'Home',
    'identification-badge': 'ID badge',
    'list-checks': 'Checklist',
    'magnifying-glass': 'Search',
    'map-pin-line': 'Map pin',
    'phone-incoming': 'Incoming call',
    'suitcase-rolling': 'Suitcase',
    'text-aa': 'Typography',
    'users-three': 'Team',
    'x': 'Close',
  };
  const keywords = {
    'book-open-text': 'policy policies manual guide reading handbook SOP',
    'calendar-dots': 'rota schedule dates appointments',
    'calendar-star': 'diary meeting appointment dates',
    'chart-bar': 'report statistics graphs',
    'chats-circle': 'messages chat speech bubble',
    'custom-coach': 'bus motorcoach passenger transport travel tour trip',
    'custom-envelope': 'mail email message letter post correspondence',
    'desktop-tower': 'IT computer hardware',
    'file-text': 'forms policy policies file paperwork',
    'folder-lock': 'private security personnel P-file',
    'globe-hemisphere-west': 'world countries travel',
    'identification-badge': 'staff account user',
    'list-checks': 'task todo assignments',
    'megaphone': 'notice board announcement',
    'timer': 'hours time clock stopwatch',
    'toolbox': 'tools equipment maintenance',
    'users-three': 'people group staff colleagues',
  };
  const suggested = [
    'link', 'file-text', 'folder-open', 'book-open-text', 'calendar-star', 'list-checks',
    'users-three', 'toolbox', 'globe-hemisphere-west', 'chart-bar', 'map-pin-line', 'megaphone',
    'graduation-cap', 'chats-circle', 'folder-lock', 'timer', 'desktop-tower', 'compass-rose',
  ];
  const defaultName = catalogue.dataset.default;
  const sourceLabels = { phosphor: 'Phosphor', custom: 'Custom' };
  // Custom symbols share the sprite and use a reserved ID prefix.
  const icons = new Map(JSON.parse(catalogue.content.textContent).map((name) => {
    const source = name.startsWith('custom-') ? 'custom' : 'phosphor';
    const words = (source === 'custom' ? name.slice('custom-'.length) : name).replaceAll('-', ' ');
    const label = labels[name] || words.charAt(0).toUpperCase() + words.slice(1);
    return [name, { source, label, terms: `${words} ${label} ${keywords[name] || ''}`.toLowerCase().replaceAll('-', ' ') }];
  }));
  if (!icons.has(defaultName)) return;
  const orderedNames = [...new Set([...suggested.filter((name) => icons.has(name)), ...icons.keys()])];
  const dialogId = 'hub-icon-picker-dialog';
  const previews = new WeakMap();
  let pickerDialog;
  let nextFieldId = 0;

  function createDialog() {
    const dialog = document.createElement('dialog');
    dialog.className = 'overlay-dialog hub-icon-picker-dialog';
    dialog.id = dialogId;
    dialog.dataset.siteEditorIgnore = '';
    dialog.setAttribute('aria-labelledby', 'hub-icon-picker-title');
    dialog.innerHTML = `
      <header class="dialog-head">
        <div><h2 id="hub-icon-picker-title">Choose an icon</h2></div>
        <button class="dialog-close" type="button" aria-label="Close icon picker" data-icon-picker-close></button>
      </header>
      <div class="hub-icon-picker-toolbar">
        <label class="hub-icon-picker-search">
          <span class="sr-only">Search icons</span>
          <input type="search" placeholder="Search icons" autocomplete="off" spellcheck="false">
        </label>
        <span class="hub-icon-picker-count" role="status"></span>
        <div class="hub-icon-picker-sources" role="group" aria-label="Icon source"></div>
      </div>
      <div class="hub-icon-picker-scroll">
        <p class="hub-icon-picker-empty" hidden>No icons match your search.</p>
      </div>
      <footer class="dialog-foot">
        <span class="hub-icon-picker-current"></span>
        <button class="button ghost" type="button" data-icon-picker-close>Cancel</button>
      </footer>`;

    const search = dialog.querySelector('input');
    const scroll = dialog.querySelector('.hub-icon-picker-scroll');
    const filters = dialog.querySelector('.hub-icon-picker-sources');
    const count = dialog.querySelector('.hub-icon-picker-count');
    const empty = dialog.querySelector('.hub-icon-picker-empty');
    const current = dialog.querySelector('.hub-icon-picker-current');
    dialog.querySelector('.dialog-close').append(hub.icon('x'));
    search.before(hub.icon('magnifying-glass'));
    let active;
    let sourceFilter = 'all';
    let visible = [];
    const filterButtons = Object.entries({ all: 'All icons', ...sourceLabels }).map(([source, title]) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.iconSource = source;
      button.textContent = title;
      button.addEventListener('click', () => {
        sourceFilter = source;
        renderResults();
      });
      return button;
    });
    filters.append(...filterButtons);

    const groups = Object.entries(sourceLabels).map(([source, title]) => {
      const section = document.createElement('section');
      section.className = 'hub-icon-picker-group';
      const heading = document.createElement('h3');
      heading.id = `hub-icon-picker-source-${source}`;
      heading.textContent = title;
      section.setAttribute('aria-labelledby', heading.id);
      const grid = document.createElement('div');
      grid.className = 'hub-icon-picker-grid';
      const tiles = orderedNames.filter((name) => icons.get(name).source === source).map((name) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'hub-icon-picker-option';
        button.dataset.iconName = name;
        const label = document.createElement('span');
        label.textContent = icons.get(name).label;
        button.append(hub.icon(name), label);
        return button;
      });
      grid.append(...tiles);
      section.append(heading, grid);
      empty.before(section);
      return { source, section, tiles };
    });

    function renderResults() {
      if (!active) return;
      const query = search.value.trim().toLowerCase().split(/[\s-]+/).filter(Boolean);
      filterButtons.forEach((button) => {
        button.setAttribute('aria-pressed', String(button.dataset.iconSource === sourceFilter));
      });
      visible = groups.flatMap(({ source, section, tiles }) => {
        const showSource = sourceFilter === 'all' || sourceFilter === source;
        const matches = tiles.filter((button) => {
          const name = button.dataset.iconName;
          button.hidden = !showSource || !query.every((word) => icons.get(name).terms.includes(word));
          button.tabIndex = -1;
          button.setAttribute('aria-pressed', String(name === active.input.value));
          return !button.hidden;
        });
        section.hidden = matches.length === 0;
        const first = matches.find((button) => button.dataset.iconName === active.input.value) || matches[0];
        if (first) first.tabIndex = 0;
        return matches;
      });
      count.textContent = `${visible.length} ${visible.length === 1 ? 'icon' : 'icons'}`;
      empty.hidden = visible.length > 0;
      scroll.scrollTop = 0;
    }

    search.addEventListener('input', renderResults);
    search.addEventListener('keydown', (event) => {
      if (event.key !== 'ArrowDown' || !visible.length) return;
      event.preventDefault();
      visible[0].focus();
    });
    scroll.addEventListener('focusin', (event) => {
      if (!visible.includes(event.target)) return;
      const previous = event.target.parentElement.querySelector('[tabindex="0"]');
      if (previous) previous.tabIndex = -1;
      event.target.tabIndex = 0;
    });
    scroll.addEventListener('keydown', (event) => {
      if (!visible.includes(event.target)) return;
      const grid = event.target.parentElement;
      const options = visible.filter((button) => button.parentElement === grid);
      const index = options.indexOf(event.target);
      const columns = getComputedStyle(grid).gridTemplateColumns.split(' ').length;
      const positions = {
        ArrowLeft: index - 1,
        ArrowRight: index + 1,
        ArrowUp: index - columns,
        ArrowDown: index + columns,
        Home: 0,
        End: options.length - 1,
      };
      if (!Object.hasOwn(positions, event.key)) return;
      event.preventDefault();
      if (event.key === 'ArrowUp' && index < columns) search.focus();
      else options[Math.max(0, Math.min(options.length - 1, positions[event.key]))].focus();
    });

    const close = () => hub.closeDialog(dialog);
    scroll.addEventListener('click', (event) => {
      const option = event.target.closest('[data-icon-name]');
      if (!option || !active) return;
      active.input.value = option.dataset.iconName;
      active.input.dispatchEvent(new Event('change', { bubbles: true }));
      close();
    });
    dialog.querySelectorAll('[data-icon-picker-close]').forEach((button) => button.addEventListener('click', close));
    dialog.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') event.stopPropagation();
    });
    dialog.addEventListener('close', () => {
      const field = active;
      active = null;
      if (!field) return;
      field.parent?.removeEventListener('close', close);
      field.trigger.setAttribute('aria-expanded', 'false');
      if (field.trigger.isConnected && (!field.parent || field.parent.open)) field.trigger.focus({ preventScroll: true });
    });
    document.body.append(dialog);

    return function open(input, trigger, keyboard) {
      if (dialog.open) return;
      const parent = trigger.closest('dialog');
      active = { input, trigger, parent };
      search.value = '';
      sourceFilter = icons.get(input.value).source === 'custom' ? 'custom' : 'all';
      current.replaceChildren(hub.icon(input.value), `Selected · ${icons.get(input.value).label}`);
      renderResults();
      parent?.addEventListener('close', close, { once: true });
      trigger.setAttribute('aria-expanded', 'true');
      hub.showDialog(dialog);
      if (keyboard || !matchMedia('(pointer: coarse)').matches) search.focus();
    };
  }

  hub.createIconPicker = ({ name = 'icon_name', label = 'Icon', value = defaultName } = {}) => {
    const field = document.createElement('div');
    field.className = 'hub-icon-picker-field';
    field.dataset.siteEditorIgnore = '';
    const id = `hub-icon-field-${++nextFieldId}`;
    const caption = document.createElement('span');
    caption.id = id;
    caption.textContent = label;
    const input = document.createElement('select');
    input.name = name;
    input.hidden = true;
    input.dataset.iconPickerValue = '';
    const initial = icons.has(value) ? value : defaultName;
    for (const [key, option] of icons) input.add(new Option(option.label, key, key === initial, key === initial));

    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'hub-icon-picker-trigger';
    trigger.setAttribute('aria-labelledby', `${id} ${id}-value`);
    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.setAttribute('aria-expanded', 'false');
    const mark = document.createElement('span');
    const text = document.createElement('span');
    text.id = `${id}-value`;
    trigger.append(mark, text, hub.icon('caret-down'));
    field.append(caption, trigger, input);

    const update = () => {
      const key = icons.has(input.value) ? input.value : initial;
      mark.replaceChildren(hub.icon(key));
      text.textContent = icons.get(key).label;
      trigger.title = `Change ${label.toLowerCase()} · ${text.textContent}`;
    };
    previews.set(input, update);
    input.addEventListener('change', update);
    trigger.addEventListener('click', (event) => {
      pickerDialog ??= createDialog();
      trigger.setAttribute('aria-controls', dialogId);
      pickerDialog(input, trigger, event.detail === 0);
    });
    update();
    return field;
  };

  document.addEventListener('reset', (event) => {
    const inputs = event.target.querySelectorAll('[data-icon-picker-value]');
    if (inputs.length) requestAnimationFrame(() => inputs.forEach((input) => previews.get(input)?.()));
  });
})();

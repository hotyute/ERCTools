(() => {
  'use strict';

  const root = document.querySelector('[data-rota-lab-root]');
  const hub = window.ERCHub;
  if (!root || !hub) return;
  window.ERCHubRotaColours?.applyToRoot(root);

  const ui = {
    frame: root.querySelector('[data-rota-lab-frame]'),
    label: root.querySelector('[data-rota-lab-label]'),
    status: root.querySelector('[data-rota-lab-status]'),
    loading: root.querySelector('[data-rota-lab-loading]'),
    grid: root.querySelector('[data-rota-lab-grid]'),
    names: root.querySelector('[data-rota-lab-names]'),
    clip: root.querySelector('[data-rota-lab-clip]'),
    track: root.querySelector('[data-rota-lab-track]'),
    totals: root.querySelector('[data-rota-lab-totals]'),
    totalSlot: root.querySelector('[data-rota-lab-total-slot]'),
    legend: root.querySelector('[data-rota-lab-legend]'),
    search: root.querySelector('[data-rota-lab-search]'),
    range: root.querySelector('[data-rota-lab-range]'),
    panButtons: [...root.querySelectorAll('[data-rota-lab-pan]')],
    monthButtons: [...root.querySelectorAll('[data-rota-lab-month]')],
    today: root.querySelector('[data-rota-lab-today]'),
    refresh: root.querySelector('[data-rota-lab-refresh]'),
    swap: root.querySelector('[data-rota-lab-swap]'),
    swapLabel: root.querySelector('[data-rota-lab-swap-label]'),
    swapStatus: root.querySelector('[data-rota-lab-swap-status]'),
  };

  const state = {
    month: root.dataset.month,
    data: null,
    filter: '',
    offset: 0,
    maximumOffset: 0,
    loaded: false,
    loading: false,
    sequence: 0,
    drag: null,
    liveLayout: root.dataset.liveLayout === 'sticky' ? 'sticky' : 'classic',
    previewLayout: root.dataset.previewLayout === 'classic' ? 'classic' : 'sticky',
  };
  const wrappedRowSizes = new Map();
  const measureTextRows = () => {
    hub.updateRotaDayHeaders(root);
    hub.updateWrappedGridRows(root.querySelectorAll('[data-staff-row]'), {
      minimumHeight: Number.parseFloat(getComputedStyle(ui.frame).getPropertyValue('--lab-row-height')) || 54,
      textSelector: '.rota-lab-shift-cell > span:not(.rota-lab-cell-text)', sizes: wrappedRowSizes,
      topSelector: '.rota-lab-note-dot,.rota-lab-position-change-marker', bottomSelector: '.rota-lab-confirmed',
    });
  };

  const dayWidth = () => Number.parseFloat(getComputedStyle(ui.frame).getPropertyValue('--lab-day-width')) || 68;
  const create = (tag, className = '', text = undefined) => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };
  const cellKey = (staffId, date) => `${staffId}:${date}`;
  const entryFor = (staffId, date) => state.data?.entries?.[cellKey(staffId, date)] || null;
  const cellNoteFor = (staffId, date) => state.data?.cell_notes?.[cellKey(staffId, date)] || null;
  const assignmentForDate = (member, date) => {
    const timeline = Array.isArray(member?.assignments) ? member.assignments : [];
    if (timeline.length === 0) return member || null;
    return timeline.find((assignment) => assignment.starts_on <= date && (!assignment.ends_on || assignment.ends_on >= date)) || null;
  };
  const memberForDate = (member, date) => {
    const assignment = assignmentForDate(member, date);
    if (!assignment) return { ...member, display_name: 'Position not active', is_vacant: true };
    return { ...member, ...assignment, id: member.id, assignment_id: assignment.id, assignments: member.assignments };
  };
  const positionChangeForDate = hub.rotaPositionChangeForDate;
  const changesForDate = (staff, date) => staff.map((member) => positionChangeForDate(member, date)).filter(Boolean);
  const effectFor = (entry) => entry?.rota_effect || state.data?.shift_types?.find((type) => type.code === entry?.type_code)?.rota_effect || 'none';
  const typeDisplayCode = (code) => code === 'XXN' ? 'XX' : code;
  const dayColourFor = (date) => {
    const colour = String(state.data?.day_notes?.[date]?.background_color || '').trim().toUpperCase();
    return /^#[0-9A-F]{6}$/.test(colour) ? colour : '';
  };
  const dayNoteEnd = (settings) => {
    const start = String(settings?.shift_date || '');
    const end = String(settings?.note_ends_on || '');
    return /^\d{4}-\d{2}-\d{2}$/.test(end) && end >= start ? end : start;
  };
  const dayNoteBlockForDate = (date, notes = state.data?.day_notes || {}) => Object.values(notes).find((settings) => {
    if (!String(settings?.note || '').trim() || !settings?.shift_date) return false;
    return settings.shift_date <= date && dayNoteEnd(settings) >= date;
  }) || null;

  function mixHex(colour, target, targetWeight) {
    const sourceValue = Number.parseInt(colour.slice(1), 16);
    const targetValue = Number.parseInt(target.slice(1), 16);
    const channel = (value, shift) => (value >> shift) & 255;
    const mixed = [16, 8, 0].map((shift) => Math.round(channel(sourceValue, shift) * (1 - targetWeight) + channel(targetValue, shift) * targetWeight));
    return `#${mixed.map((value) => value.toString(16).padStart(2, '0')).join('').toUpperCase()}`;
  }

  function applyDayColour(element, date, colour = dayColourFor(date)) {
    if (!colour) return element;
    element.classList.add('custom-day-colour');
    element.style.setProperty('--day-custom-colour', colour);
    element.style.setProperty('--day-custom-header', mixHex(colour, '#FFFFFF', 0.38));
    element.style.setProperty('--day-custom-soft', mixHex(colour, '#FFFFFF', 0.88));
    element.style.setProperty('--day-custom-line', mixHex(colour, '#FFFFFF', 0.48));
    element.style.setProperty('--day-custom-ink', mixHex(colour, '#102A43', 0.7));
    return element;
  }

  function applyTextFormatting(element, record, prefix = '') {
    if (!element || !record) return element;
    const value = (name, fallback = null) => record[`${prefix}${name}`] ?? fallback;
    const colour = String(value('text_color', '') || '').trim();
    const size = Number(value('font_size_px', 0));
    const align = String(value('align', value('text_align', 'center')) || 'center');
    if (/^#[0-9A-F]{6}$/i.test(colour)) element.style.color = colour;
    if (Number.isFinite(size) && size > 0) element.style.fontSize = `${size}px`;
    element.style.fontWeight = value('bold', value('is_bold', false)) ? '800' : '500';
    element.style.fontStyle = value('italic', value('is_italic', false)) ? 'italic' : 'normal';
    element.style.textDecoration = value('underline', value('is_underline', false)) ? 'underline' : 'none';
    element.style.textAlign = ['left', 'center', 'right'].includes(align) ? align : 'center';
    return element;
  }

  function initials(member) {
    const custom = String(member.initials || '').trim();
    if (custom) return custom.slice(0, 6).toUpperCase();
    const words = String(member.display_name || '').trim().split(/\s+/).filter(Boolean);
    return (words.length > 1 ? `${words[0][0]}${words.at(-1)[0]}` : words[0]?.slice(0, 2) || '—').toUpperCase();
  }

  function formatDate(date, options = {}) {
    return new Intl.DateTimeFormat('en-GB', options).format(new Date(`${date}T12:00:00`));
  }

  function changeKind(change) {
    if (change.current.is_vacant) return 'out';
    if (change.previous.is_vacant) return 'in';
    return 'move';
  }

  function changeSummary(change) {
    const previous = change.previous.is_vacant ? 'Vacant' : change.previous.display_name;
    const current = change.current.is_vacant ? 'Vacant' : change.current.display_name;
    return `${previous} → ${current} from ${formatDate(change.date, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}`;
  }

  function appendChangeRail(element) {
    const rail = create('u', 'rota-lab-position-change-rail');
    rail.setAttribute('aria-hidden', 'true');
    element.append(rail);
  }

  function shiftMonth(month, amount) {
    const date = new Date(`${month}-01T12:00:00`);
    date.setMonth(date.getMonth() + amount);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
  }

  function setControlsDisabled(disabled) {
    [...ui.monthButtons, ui.today, ui.refresh].filter(Boolean).forEach((button) => { button.disabled = disabled; });
  }

  function showLoading() {
    ui.loading.hidden = false;
    ui.grid.hidden = true;
    ui.totalSlot.hidden = true;
    ui.legend.hidden = true;
    ui.loading.replaceChildren();
    const mark = create('span', 'loading-mark');
    mark.append(create('i'), create('i'), create('i'), create('i'));
    ui.loading.append(mark, create('strong', '', 'Preparing the layout lab'), create('small', '', 'Taking a read-only snapshot of the rota…'));
  }

  function showFailure(error) {
    ui.loading.hidden = false;
    ui.grid.hidden = true;
    ui.totalSlot.hidden = true;
    ui.legend.hidden = true;
    const retry = create('button', 'button ghost small', 'Try again');
    retry.type = 'button';
    retry.addEventListener('click', () => loadMonth(state.month, { updateUrl: false }));
    ui.loading.replaceChildren(
      create('span', 'rota-lab-error-mark', '!'),
      create('strong', '', 'The snapshot could not be loaded'),
      create('small', '', error.message),
      retry
    );
    ui.status.textContent = 'Snapshot unavailable · production rota unchanged';
  }

  async function loadMonth(month, { updateUrl = true, jumpToCurrentDay = false } = {}) {
    if (state.loading) return;
    state.loading = true;
    const sequence = ++state.sequence;
    setControlsDisabled(true);
    showLoading();
    ui.label.textContent = 'Loading rota snapshot…';
    ui.status.textContent = 'No live connection · no editing';
    try {
      const response = await hub.api(`/api/rota/month?month=${encodeURIComponent(month)}`);
      if (sequence !== state.sequence) return;
      state.month = response.data.month;
      state.data = response.data;
      state.loaded = true;
      state.offset = 0;
      render();
      ui.label.textContent = `${state.data.label} · ${state.previewLayout === 'sticky' ? 'sticky frame' : 'classic frame'}`;
      ui.status.textContent = `Snapshot taken ${new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date())} · live updates off`;
      ui.loading.hidden = true;
      ui.grid.hidden = false;
      ui.totalSlot.hidden = false;
      ui.legend.hidden = false;
      if (updateUrl) {
        const next = new URL(window.location.href);
        next.searchParams.set('month', state.month);
        history.replaceState({}, '', next);
      }
      window.requestAnimationFrame(() => {
        measurePan();
        if (jumpToCurrentDay || state.data.days.some((day) => day.today)) jumpToToday();
      });
    } catch (error) {
      if (sequence === state.sequence) showFailure(error);
    } finally {
      if (sequence === state.sequence) {
        state.loading = false;
        setControlsDisabled(false);
      }
    }
  }

  function filteredStaff() {
    if (!state.data) return [];
    if (!state.filter) return state.data.staff;
    return state.data.staff.filter((member) => {
      const history = (member.assignments || []).map((assignment) => `${assignment.display_name} ${assignment.team_label} ${assignment.initials || ''}`).join(' ');
      return `${member.display_name} ${member.team_label} ${member.initials || ''} ${history}`.toLowerCase().includes(state.filter);
    });
  }

  function render() {
    const days = state.data.days;
    const staff = filteredStaff();
    ui.frame.style.setProperty('--lab-staff-count', String(Math.max(1, staff.length)));
    ui.frame.style.setProperty('--lab-day-count', String(days.length));
    ui.frame.style.setProperty('--lab-note-count', String(1 + (state.data.day_note_rows || []).length));
    renderNames(staff);
    renderDays(days, staff);
    const noteHeights = [0, ...(state.data.day_note_rows || []).map(row => row.id)].map(id => hub.rotaNoteRowHeight(state.data, id));
    const customNoteTracks = noteHeights.some(height => Number.isFinite(height) && height > 0)
      ? `var(--rota-day-header-height,var(--lab-head-height)) ${noteHeights.map(height => Number.isFinite(height) && height > 0 ? `${Math.max(32, height)}px` : 'var(--lab-note-height)').join(' ')} repeat(var(--lab-staff-count),minmax(var(--lab-row-height),auto))` : '';
    [ui.names, ui.track].forEach(node => {
      if (customNoteTracks) node.style.gridTemplateRows = customNoteTracks;
      else node.style.removeProperty('grid-template-rows');
    });
    renderTotals(days, staff);
    renderLegend();
    window.requestAnimationFrame(measureTextRows);
  }

  function renderNames(staff) {
    ui.names.replaceChildren();
    ui.names.append(create('div', 'rota-lab-name-head', 'TEAM MEMBER'));
    const primaryNotes = create('div', 'rota-lab-info-label', 'INFO');
    primaryNotes.dataset.noteRowId = '0';
    hub.applyRotaNoteRowHeight(primaryNotes, hub.rotaNoteRowHeight(state.data, 0));
    ui.names.append(primaryNotes);
    (state.data.day_note_rows || []).forEach((row) => {
      const label = create('div', 'rota-lab-info-label', row.display_name);
      label.dataset.noteRowId = String(row.id);
      hub.applyRotaNoteRowHeight(label, hub.rotaNoteRowHeight(state.data, row.id));
      ui.names.append(label);
    });
    staff.forEach((member, index) => {
      const row = create('div', `rota-lab-person${member.is_vacant ? ' vacant-position' : ''}`);
      row.dataset.staffRow = String(member.id);
      if (wrappedRowSizes.has(String(member.id))) row.style.setProperty('--rota-row-height', wrappedRowSizes.get(String(member.id)));
      const avatar = hub.applyAvatar(create('span', 'person-avatar', initials(member)), member);
      const copy = create('span');
      const monthChanges = (member.assignments || [])
        .map((assignment) => positionChangeForDate(member, assignment.starts_on))
        .filter((change) => change && change.date.startsWith(`${state.month}-`));
      const latestChange = monthChanges.at(-1);
      copy.append(
        create('strong', '', member.display_name),
        create('small', latestChange ? 'staff-position-change-copy' : '', latestChange
          ? `${latestChange.current.is_vacant ? 'Vacant' : latestChange.current.display_name} from ${formatDate(latestChange.date, { day: 'numeric', month: 'short' })}`
          : member.team_label),
      );
      if (monthChanges.length) {
        row.classList.add('has-position-change');
        row.title = monthChanges.map(changeSummary).join('\n');
      }
      row.append(avatar, copy);
      ui.names.append(row);
    });
    if (staff.length === 0) {
      const empty = create('div', 'rota-lab-no-people');
      empty.append(create('strong', '', 'No matching people'), create('small', '', 'Clear the search to restore the team.'));
      ui.names.append(empty);
    }
  }

  function renderNoteRow(days, staff, notes, rowId = 0) {
    for (let dayIndex = 0; dayIndex < days.length;) {
      const day = days[dayIndex];
      const block = dayNoteBlockForDate(day.date, notes);
      const settings = block || notes[day.date] || {};
      const note = block?.note || settings.note || '';
      const blockEnd = block ? dayNoteEnd(block) : day.date;
      let visibleSpan = 1;
      while (
        block
        && dayIndex + visibleSpan < days.length
        && days[dayIndex + visibleSpan].date <= blockEnd
        && dayNoteBlockForDate(days[dayIndex + visibleSpan].date, notes)?.shift_date === block.shift_date
      ) visibleSpan += 1;
      const spannedDays = days.slice(dayIndex, dayIndex + visibleSpan);
      const changeOffsets = spannedDays
        .map((spannedDay, offset) => ({ offset, hasChange: changesForDate(staff, spannedDay.date).length > 0 }))
        .filter((item) => item.hasChange);
      const blockDayCount = block
        ? Math.round((new Date(`${blockEnd}T12:00:00`) - new Date(`${block.shift_date}T12:00:00`)) / 86400000) + 1
        : 1;
      const hasHoliday = !rowId && spannedDays.some((spannedDay) => spannedDay.bank_holiday);
      const cell = create('div', `rota-lab-note-cell${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${hasHoliday ? ' bank-holiday' : ''}${blockDayCount > 1 ? ' day-note-block' : ''}${changeOffsets.length ? ' position-change-date-column' : ''}`);
      if (visibleSpan > 1) cell.style.gridColumn = `span ${visibleSpan}`;
      applyDayColour(cell, day.date, rowId && settings.background_color ? settings.background_color : dayColourFor(day.date));
      cell.dataset.noteRowId = String(rowId);
      hub.applyRotaNoteRowHeight(cell, hub.rotaNoteRowHeight(state.data, rowId));
      if (!rowId && blockDayCount > 1) cell.append(create('small', 'day-note-block-label', `${blockDayCount} days`));
      if (note) {
        const noteText = applyTextFormatting(create('span', '', note), settings, 'note_');
        noteText.title = note;
        cell.append(noteText);
      }
      changeOffsets.forEach(({ offset }) => {
        const rail = create('u', 'rota-lab-position-change-rail');
        rail.setAttribute('aria-hidden', 'true');
        if (offset > 0) rail.style.left = `calc(${(offset * 100) / visibleSpan}% - 2px)`;
        cell.append(rail);
      });
      ui.track.append(cell);
      dayIndex += visibleSpan;
    }
  }

  function renderDays(days, staff) {
    ui.track.replaceChildren();
    days.forEach((day) => {
      const changes = changesForDate(staff, day.date);
      const header = create('div', `rota-lab-day-head${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${day.bank_holiday ? ' bank-holiday' : ''}${changes.length ? ' position-change-date-column' : ''}`);
      applyDayColour(header, day.date);
      header.append(create('strong', '', String(day.day)), create('small', '', day.weekday));
      const markers = day.bank_holiday ? create('div', 'day-header-markers') : header;
      if (day.bank_holiday) markers.append(create('i', 'bank-holiday-badge', 'BH'));
      if (changes.length) {
        appendChangeRail(header);
        markers.append(create('b', 'rota-lab-position-change-day', '↔'));
      }
      if (day.bank_holiday) header.append(markers);
      header.title = [day.bank_holiday_title || formatDate(day.date, { weekday: 'long', day: 'numeric', month: 'long' }), changes.length ? `${changes.length} position change${changes.length === 1 ? '' : 's'}` : ''].filter(Boolean).join(' · ');
      ui.track.append(header);
    });
    renderNoteRow(days, staff, state.data.day_notes || {});
    (state.data.day_note_rows || []).forEach((row) => renderNoteRow(days, staff, row.notes || {}, row.id));
    staff.forEach((member) => {
      days.forEach((day) => {
        const occupant = memberForDate(member, day.date);
        const change = positionChangeForDate(member, day.date);
        const hasChange = changesForDate(staff, day.date).length > 0;
        const entry = entryFor(member.id, day.date);
        const cellNote = cellNoteFor(member.id, day.date);
        const cell = create('div', `rota-lab-shift-cell${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${day.bank_holiday ? ' bank-holiday' : ''}${hasChange ? ' position-change-date-column' : ''}${change ? ' position-change-cell' : ''}`);
        cell.dataset.staffRow = String(member.id);
        if (wrappedRowSizes.has(String(member.id))) cell.style.setProperty('--rota-row-height', wrappedRowSizes.get(String(member.id)));
        applyDayColour(cell, day.date);
        if (cellNote) {
          const note = applyTextFormatting(create('span', 'rota-lab-cell-text', cellNote.content), cellNote);
          cell.append(note);
          cell.title = `${occupant.display_name} · ${formatDate(day.date, { day: 'numeric', month: 'short' })} · Text note: ${cellNote.content}`;
        } else if (entry) {
          const shift = create('span', '', entry.display_code);
          shift.dataset.wrapText = entry.wrap_text === false ? 'off' : 'on';
          shift.style.setProperty('--lab-shift-bg', entry.color);
          shift.style.setProperty('--lab-shift-fg', entry.text_color);
          if (entry.text_size_px) shift.style.setProperty('--lab-shift-font-size', `${entry.text_size_px}px`);
          cell.append(shift);
          if (entry.note) cell.append(create('i', 'rota-lab-note-dot'));
          if (entry.confirmed) cell.append(create('b', 'rota-lab-confirmed', '✓'));
          cell.title = `${occupant.display_name} · ${formatDate(day.date, { day: 'numeric', month: 'short' })} · ${entry.type_name}${entry.note ? ` · ${entry.note}` : ''}`;
        }
        if (change) {
          const kind = changeKind(change);
          const marker = create('i', `rota-lab-position-change-marker ${kind}`, kind === 'out' ? 'OUT' : (kind === 'in' ? 'IN' : 'MOVE'));
          marker.setAttribute('aria-hidden', 'true');
          cell.append(marker);
          cell.title = `${changeSummary(change)}${cell.title ? ` · ${cell.title}` : ''}`;
        }
        if (hasChange) appendChangeRail(cell);
        ui.track.append(cell);
      });
    });
    if (staff.length === 0) {
      days.forEach((day) => ui.track.append(create('div', `rota-lab-shift-cell empty-result${day.weekend ? ' weekend' : ''}`)));
    }
  }

  function renderTotals(days, staff) {
    ui.totals.replaceChildren();
    ['day', 'night'].forEach((effect) => {
      days.forEach((day) => {
        const count = staff.reduce((total, member) => total + (!memberForDate(member, day.date).is_vacant && effectFor(entryFor(member.id, day.date)) === effect ? 1 : 0), 0);
        const hasChange = changesForDate(staff, day.date).length > 0;
        const cell = create('span', `${effect}${hasChange ? ' position-change-date-column' : ''}`, String(count));
        applyDayColour(cell, day.date);
        cell.title = `${count} ${effect === 'day' ? 'days' : 'nights'} on duty · ${formatDate(day.date, { day: 'numeric', month: 'short' })}`;
        if (hasChange) appendChangeRail(cell);
        ui.totals.append(cell);
      });
    });
  }

  function renderLegend() {
    ui.legend.replaceChildren();
    state.data.shift_types.forEach((type) => {
      const item = create('span');
      const key = create('i');
      key.style.background = type.color;
      item.append(key, document.createTextNode(`${type.name} · ${typeDisplayCode(type.code)}`));
      ui.legend.append(item);
    });
    const confirmed = create('span');
    confirmed.append(create('i', 'confirmed', '✓'), document.createTextNode('Confirmed'));
    const positionChange = create('span');
    positionChange.append(create('i', 'position-change-legend-key', '↔'), document.createTextNode('Position change'));
    ui.legend.append(confirmed, positionChange);
  }

  function applyPan() {
    const transform = `translate3d(${-state.offset}px, 0, 0)`;
    ui.track.style.transform = transform;
    ui.totals.style.transform = transform;
    ui.range.value = String(Math.round(state.offset));
    ui.panButtons.forEach((button) => {
      button.disabled = Number(button.dataset.rotaLabPan) < 0 ? state.offset <= 0 : state.offset >= state.maximumOffset;
    });
  }

  function setOffset(value) {
    state.offset = Math.max(0, Math.min(state.maximumOffset, Number(value) || 0));
    applyPan();
  }

  function measurePan() {
    if (!state.data || ui.grid.hidden) return;
    state.maximumOffset = Math.max(0, ui.track.scrollWidth - ui.clip.clientWidth);
    ui.range.max = String(Math.ceil(state.maximumOffset));
    ui.range.disabled = state.maximumOffset === 0;
    setOffset(state.offset);
  }

  function jumpToToday() {
    const index = state.data?.days?.findIndex((day) => day.today) ?? -1;
    if (index < 0) {
      setOffset(0);
      return;
    }
    const width = dayWidth();
    setOffset((index * width) - (ui.clip.clientWidth / 2) + (width / 2));
  }

  async function swapLayouts() {
    if (!ui.swap || ui.swap.disabled) return;
    const candidateName = state.previewLayout === 'sticky' ? 'sticky no-inner-scroll' : 'classic inner-scroll';
    const replacedName = state.liveLayout === 'sticky' ? 'sticky no-inner-scroll' : 'classic inner-scroll';
    const confirmed = await hub.confirm({
      title: `Make the ${candidateName} layout live?`,
      message: `Everyone opening the rota will receive the ${candidateName} layout. The ${replacedName} layout will move into Playground so you can swap it back at any time. Rota entries and live editing are not changed.`,
      confirmLabel: 'Swap layouts',
    });
    if (!confirmed) return;

    const originalLabel = ui.swapLabel?.textContent || 'Swap layouts';
    ui.swap.disabled = true;
    ui.swap.setAttribute('aria-busy', 'true');
    if (ui.swapLabel) ui.swapLabel.textContent = 'Swapping layouts…';
    if (ui.swapStatus) ui.swapStatus.textContent = 'Swapping the live and Playground rota layouts.';
    try {
      const response = await hub.api('/api/admin/rota-layout/swap', {
        method: 'POST',
        body: { expected_live_layout: state.liveLayout },
      });
      const live = response.layout.live_layout === 'sticky' ? 'Sticky no-inner-scroll' : 'Classic inner-scroll';
      hub.toast('Rota layouts swapped', `${live} is now live for everyone.`);
      if (ui.swapStatus) ui.swapStatus.textContent = `${live} is now live. Reloading Playground.`;
      window.setTimeout(() => window.location.reload(), 450);
    } catch (error) {
      hub.toast('Layouts were not swapped', error.message, 'error', 5000);
      if (ui.swapStatus) ui.swapStatus.textContent = `The layouts were not swapped: ${error.message}`;
      ui.swap.disabled = false;
      ui.swap.removeAttribute('aria-busy');
      if (ui.swapLabel) ui.swapLabel.textContent = originalLabel;
    }
  }

  ui.monthButtons.forEach((button) => button.addEventListener('click', () => loadMonth(shiftMonth(state.month, Number(button.dataset.rotaLabMonth)))));
  ui.today?.addEventListener('click', () => {
    const today = new Date();
    const month = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}`;
    loadMonth(month, { jumpToCurrentDay: true });
  });
  ui.refresh?.addEventListener('click', () => loadMonth(state.month, { updateUrl: false }));
  ui.search?.addEventListener('input', () => {
    state.filter = ui.search.value.trim().toLowerCase();
    render();
    window.requestAnimationFrame(() => {
      measurePan();
    });
  });
  ui.panButtons.forEach((button) => button.addEventListener('click', () => {
    const direction = Number(button.dataset.rotaLabPan);
    setOffset(state.offset + (direction * Math.max(dayWidth() * 3, ui.clip.clientWidth * 0.72)));
  }));
  ui.range?.addEventListener('input', () => setOffset(ui.range.value));
  ui.clip?.addEventListener('wheel', (event) => {
    if (state.maximumOffset === 0 || (!event.shiftKey && Math.abs(event.deltaX) <= Math.abs(event.deltaY))) return;
    event.preventDefault();
    setOffset(state.offset + (event.shiftKey ? event.deltaY : event.deltaX));
  }, { passive: false });
  ui.clip?.addEventListener('keydown', (event) => {
    if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
    event.preventDefault();
    setOffset(state.offset + (event.key === 'ArrowLeft' ? -dayWidth() : dayWidth()));
  });
  ui.clip?.addEventListener('pointerdown', (event) => {
    if (event.button !== 0 || state.maximumOffset === 0) return;
    state.drag = { pointerId: event.pointerId, x: event.clientX, offset: state.offset };
    ui.clip.setPointerCapture(event.pointerId);
    ui.clip.classList.add('dragging');
  });
  ui.clip?.addEventListener('pointermove', (event) => {
    if (!state.drag || state.drag.pointerId !== event.pointerId) return;
    setOffset(state.drag.offset - (event.clientX - state.drag.x));
  });
  const finishDrag = (event) => {
    if (!state.drag || (event.pointerId !== undefined && state.drag.pointerId !== event.pointerId)) return;
    state.drag = null;
    ui.clip.classList.remove('dragging');
  };
  ui.clip?.addEventListener('pointerup', finishDrag);
  ui.clip?.addEventListener('pointercancel', finishDrag);
  ui.swap?.addEventListener('click', swapLayouts);
  window.addEventListener('resize', measurePan);
  window.addEventListener('resize', measureTextRows);

  if (!root.hidden) loadMonth(state.month, { updateUrl: false });
})();

(() => {
  'use strict';

  const app = document.querySelector('#rotaApp');
  if (!app || !window.ERCHub) return;

  const hub = window.ERCHub;
  window.ERCHubRotaColours?.applyToRoot(app);
  const canEdit = app.dataset.canEdit === 'true';
  const canManage = (app.dataset.canManage ?? app.dataset.canEdit) === 'true';
  const initialTextSizeLimits = JSON.parse(app.dataset.rotaTextLimits || '{}');
  const currentUserId = Number(app.dataset.userId) || 0;
  const calendarDaySettings = hub.events?.daySettings(app.querySelector('[data-rota-calendar-settings]'), {
    onChange: () => loadMonth(state.month, { preserveScroll: true, liveUpdate: true }),
  });
  const reminderFocusParams = new URL(window.location.href).searchParams;
  const reminderFocusDate = /^\d{4}-\d{2}-\d{2}$/.test(reminderFocusParams.get('focus_date') || '')
    ? reminderFocusParams.get('focus_date') : null;
  const reminderFocusStaff = /^\d+$/.test(reminderFocusParams.get('focus_staff') || '')
    ? Number(reminderFocusParams.get('focus_staff')) : null;
  const privateNoteFocusId = /^[1-9]\d*$/.test(reminderFocusParams.get('private_note') || '')
    ? Number(reminderFocusParams.get('private_note')) : null;
  const focusLinkKind = reminderFocusParams.has('do_entry') ? 'do' : 'swap';
  const focusEntry = reminderFocusParams.get(`${focusLinkKind}_entry`) || '';
  const linkedFocusEntryId = /^[1-9]\d*$/.test(focusEntry) ? Number(focusEntry) : null;
  const stickyLayout = app.dataset.rotaLayout === 'sticky';
  const ui = {
    label: app.querySelector('[data-month-label]'),
    subtitle: app.querySelector('[data-month-subtitle]'),
    status: app.querySelector('[data-month-status]'),
    previous: app.querySelector('[data-month-previous]'),
    next: app.querySelector('[data-month-next]'),
    today: app.querySelector('[data-month-today]'),
    jumpToday: app.querySelector('[data-jump-today]'),
    toggleEdit: app.querySelector('[data-toggle-edit]'),
    finishEdit: app.querySelector('[data-finish-edit]'),
    editConsole: app.querySelector('[data-edit-console]'),
    paintPalette: app.querySelector('[data-paint-palette]'),
    paintCurrent: app.querySelector('[data-paint-current]'),
    staffFilter: app.querySelector('[data-staff-filter]'),
    card: app.querySelector('[data-rota-card]'),
    head: app.querySelector('.interactive-head'),
    loading: app.querySelector('[data-rota-loading]'),
    scroll: app.querySelector('[data-rota-scroll]'),
    grid: app.querySelector('[data-rota-grid]'),
    fixedGrid: app.querySelector('[data-rota-fixed-grid]'),
    dayClip: app.querySelector('[data-rota-day-clip]'),
    dayHeadClip: app.querySelector('[data-rota-day-head-clip]'),
    dayHead: app.querySelector('[data-rota-day-head]'),
    legend: app.querySelector('[data-rota-legend]'),
    guidance: app.querySelector('[data-rota-guidance]'),
    scheduleTitle: app.querySelector('[data-schedule-title]'),
    viewButtons: [...app.querySelectorAll('[data-rota-view]')],
    legendShell: app.querySelector('[data-rota-legend-shell]'),
    liveStatus: app.querySelector('[data-live-status]'),
    dayCount: app.querySelector('[data-count-day]'),
    nightCount: app.querySelector('[data-count-night]'),
    leaveCount: app.querySelector('[data-count-leave]'),
    openCount: app.querySelector('[data-count-open]'),
    entryDialog: app.querySelector('[data-entry-dialog]'),
    entryForm: app.querySelector('[data-entry-form]'),
    shiftChooser: app.querySelector('[data-shift-chooser]'),
    dayNoteDialog: app.querySelector('[data-day-note-dialog]'),
    dayNoteForm: app.querySelector('[data-day-note-form]'),
    dayColourPicker: app.querySelector('[data-day-colour-picker]'),
    dayColourSwatch: app.querySelector('[data-day-colour-swatch]'),
    dayColourValue: app.querySelector('[data-day-colour-value]'),
    clearDayColour: app.querySelector('[data-clear-day-colour]'),
    dayNotePreview: app.querySelector('[data-day-note-preview]'),
    dayNoteRangeSummary: app.querySelector('[data-day-note-range-summary]'),
    dayNoteSingle: app.querySelector('[data-day-note-single]'),
    entryModeButtons: [...app.querySelectorAll('[data-entry-mode]')],
    entryShiftPanel: app.querySelector('[data-entry-shift-panel]'),
    entryTextPanel: app.querySelector('[data-entry-text-panel]'),
    entryPrivatePanel: app.querySelector('[data-entry-private-note-panel]'),
    entryPrivateSummary: app.querySelector('[data-entry-private-note-summary]'),
    privateNoteDialog: app.querySelector('[data-private-note-dialog]'),
    privateNoteForm: app.querySelector('[data-private-note-form]'),
    privateReplies: app.querySelector('[data-private-note-replies]'),
    privateReplyList: app.querySelector('[data-private-note-reply-list]'),
    privateReplyStatus: app.querySelector('[data-private-note-reply-status]'),
    privateReplyInput: app.querySelector('[data-private-note-reply-input]'),
    privateReplySend: app.querySelector('[data-send-private-note-reply]'),
    privateReplyRetry: app.querySelector('[data-private-note-reply-retry]'),
    cellTextPreview: app.querySelector('[data-cell-text-preview]'),
    publishDialog: app.querySelector('[data-publish-dialog]'),
    publishForm: app.querySelector('[data-publish-form]'),
    shiftTypeDialog: app.querySelector('[data-shift-type-dialog]'),
    shiftTypeList: app.querySelector('[data-shift-type-list]'),
    shiftTypeForm: app.querySelector('[data-shift-type-form]'),
    shiftTypePreview: app.querySelector('[data-shift-type-preview]'),
    shiftEffectHelp: app.querySelector('[data-shift-effect-help]'),
    staffDialog: app.querySelector('[data-staff-dialog]'),
    staffList: app.querySelector('[data-sortable-staff]'),
    addStaffForm: app.querySelector('[data-add-staff-form]'),
    vacantPositionCreator: app.querySelector('[data-vacant-position-creator]'),
    addVacantPositionForm: app.querySelector('[data-add-vacant-position-form]'),
    temporaryReuse: app.querySelector('[data-temporary-reuse]'),
    temporaryReuseCard: app.querySelector('[data-temporary-reuse-card]'),
    temporaryFields: app.querySelector('[data-temporary-fields]'),
    vacatePositionDialog: app.querySelector('[data-vacate-position-dialog]'),
    vacatePositionForm: app.querySelector('[data-vacate-position-form]'),
    fillPositionDialog: app.querySelector('[data-fill-position-dialog]'),
    fillPositionForm: app.querySelector('[data-fill-position-form]'),
    context: app.querySelector('[data-rota-context]'),
    contextHeading: app.querySelector('[data-context-heading]'),
    contextShifts: app.querySelector('[data-context-shifts]'),
    noteResizeMenu: app.querySelector('[data-note-resize-menu]'),
    noteResizeHeading: app.querySelector('[data-note-resize-heading]'),
    noteResizeForAll: app.querySelector('[data-note-resize-for-all]'),
    hoverCard: app.querySelector('[data-hover-card]'),
    moreButton: app.querySelector('[data-rota-more]'),
    fullscreenButton: app.querySelector('[data-rota-fullscreen]'),
    fullscreenLabel: app.querySelector('[data-fullscreen-label]'),
    fullscreenIcon: app.querySelector('.fullscreen-icon'),
    fitMonthButton: app.querySelector('[data-fit-month]'),
    fitMonthLabel: app.querySelector('[data-fit-month-label]'),
    copyStatus: app.querySelector('[data-copy-status]'),
    selectButton: app.querySelector('[data-rota-select]'),
    copySelectionButton: app.querySelector('[data-rota-copy-selection]'),
    pasteSelectionButton: app.querySelector('[data-rota-paste-selection]'),
    selectionCount: app.querySelector('[data-rota-selection-count]'),
    undoButton: app.querySelector('[data-rota-undo]'),
    redoButton: app.querySelector('[data-rota-redo]'),
  };

  const storedView = window.localStorage.getItem('erc-hub-rota-view');
  const initialView = ['day', 'week', 'month'].includes(storedView)
    ? storedView
    : (window.matchMedia('(max-width: 720px)').matches ? 'week' : 'month');
  const noteRowLayoutQuery = window.matchMedia('(max-width: 720px), (hover: none) and (pointer: coarse)');
  const noteRowLayout = () => noteRowLayoutQuery.matches ? 'mobile' : 'desktop';

  const dayRepeatRoot = ui.dayNoteForm?.querySelector('[data-repeat-schedule]');
  const dayRepeat = hub.repeatSchedule?.create(dayRepeatRoot, () => ui.dayNoteForm.elements.namedItem('date').value);
  const dayRepeatScope = hub.repeatSchedule?.editScope(ui.dayNoteForm);
  const dayNoteDraftFields = ['note', 'note_ends_on', 'note_text_color', 'note_font_size_px', 'note_bold', 'note_italic',
    'note_underline', 'note_align', 'bank_holiday', 'bank_holiday_title'];
  let dayNoteEdit = null;

  const state = {
    month: app.dataset.rotaMonth,
    data: null,
    temporaryStaff: null,
    temporaryStaffRequest: null,
    temporaryPersonId: null,
    newTemporaryDraft: null,
    controller: null,
    editing: canEdit && app.dataset.startEdit === 'true',
    paintCode: 'D',
    painting: false,
    pointerPainted: false,
    lastPointerType: '',
    contextCell: null,
    filter: '',
    hoverTimer: null,
    hoverHideTimer: null,
    loadSequence: 0,
    saving: new Map(),
    firstRender: true,
    liveStream: null,
    liveMonth: null,
    loadingMonth: false,
    noteRowsBusy: false,
    noteRowResizing: false,
    livePollTimer: null,
    liveErrorTimer: null,
    liveReloadTimer: null,
    pendingRevision: 0,
    viewMode: initialView,
    anchorDate: null,
    copiedEntry: null,
    copiedFrom: '',
    copiedRange: null,
    copySourceKeys: new Set(),
    selectionMode: false,
    selecting: false,
    selectionAnchor: null,
    selectionFocus: null,
    selection: null,
    selectionAwaitingDestination: false,
    undoStack: [],
    redoStack: [],
    historyBusy: false,
    shiftTypeSelectionId: null,
    panOffset: 0,
    maximumPan: 0,
    panMeasureFrame: 0,
    panPaintFrame: 0,
    fullscreenActive: false,
    dragPan: null,
    suppressRotaClick: false,
    fitMonth: window.localStorage.getItem('erc-hub-rota-fit-month') === 'true',
    fitWorkspaceMode: null,
  };

  const HISTORY_LIMIT = 100;
  const gridUpdater = hub.createDOMUpdater({
    // A note and a shift are different text roles, even though both use spans.
    // Keep their Site Editor font defaults separate when the cell changes kind.
    key: (node) => node.matches('.cell-shift') ? 'cell-shift'
      : node.matches('.cell-text-note') ? 'cell-text-note' : '',
  });
  const wrappedRowSizes = new Map();
  const entrySizeTransition = ui.entryForm ? hub.createSizeTransition(ui.entryForm) : null;
  const vacantPositionDisclosure = ui.vacantPositionCreator ? hub.createDisclosure(ui.vacantPositionCreator, {
    onChange(expanded) {
      const summary = ui.vacantPositionCreator.querySelector('summary');
      summary.setAttribute('aria-label', expanded ? 'Close Vacancy Form' : 'Add Vacant Position');
      summary.querySelector('[title]').title = expanded ? 'Close Vacancy Form' : 'Add Vacant Position';
      if (expanded) {
        const startInput = ui.addVacantPositionForm.elements.namedItem('position_starts_on');
        if (!startInput.value) startInput.value = defaultNewPositionDate();
        window.requestAnimationFrame(() => {
          if (summary.getAttribute('aria-expanded') === 'true') ui.addVacantPositionForm.elements.namedItem('team_label').focus({ preventScroll: true });
        });
      }
    },
  }) : null;
  const shiftNoteClearControl = hub.createInputClearControl(ui.entryForm?.elements.namedItem('note'), app.querySelector('[data-clear-shift-note]'));
  const trackedHoursGroup = ui.entryForm?.querySelector('[data-rota-hours-disclosure]');
  const trackedHoursDisclosure = trackedHoursGroup ? hub.createDisclosure(trackedHoursGroup) : null;
  const trackedHoursField = (name) => trackedHoursGroup?.querySelector(`[data-rota-hours-${name}]`);
  const trackedHours = {
    data: null, available: new Set(), sequence: 0, serial: 0, loading: false, busy: false, error: '',
    columns: trackedHoursField('columns'), container: trackedHoursField('lines'), template: trackedHoursField('template'), status: trackedHoursField('status'),
    approvals: trackedHoursField('approvals'),
    projection: trackedHoursField('projection'), projectionLabel: trackedHoursField('projection-label'), balances: trackedHoursField('balances'),
    add: trackedHoursField('add'), save: trackedHoursField('save'), reload: trackedHoursField('reload'), help: trackedHoursField('help'),
  };
  const trackedHoursModes = Array.from(trackedHours.template?.content.querySelectorAll('option') ?? [], (option) => ({
    kind: option.value, flag: option.dataset.flag, codes: option.dataset.codes.split(','),
  }));
  const trackedHoursEditor = trackedHoursGroup ? hub.createLineEditor({
    container: trackedHours.container, selector: '[data-rota-hours-line]', createRow: createTrackedHoursLine,
    addButton: trackedHours.add, removeSelector: '[data-rota-hours-remove]',
    focusSelector: '[data-rota-hours-mode]:not(:disabled), [data-rota-hours-hours]',
    newValue: () => {
      const lastKind = trackedHoursEditor.rows().at(-1)?.querySelector('[data-rota-hours-mode]').value;
      return trackedHours.available.has(lastKind) ? { kind: lastKind } : {};
    },
    onChange: updateTrackedHoursControls,
  }) : null;
  const privateThread = { staffId: 0, date: '', noteId: 0, sequence: 0, controller: null, signature: null, stale: false, busy: false, savingNote: false };
  const privateReadCursors = new Map();
  const privateReadRequests = new Map();
  const privateRepliesDisclosure = ui.privateReplies ? hub.createDisclosure(ui.privateReplies, {
    onChange: (open) => { if (open) loadPrivateReplies(); },
  }) : null;
  const ROTA_EFFECTS = {
    none: {
      label: 'No coverage total',
      help: 'Visible on the rota without changing duty, leave or vacancy totals.',
    },
    day: {
      label: 'Days on duty',
      help: 'Every cell using this type counts towards Days on duty and Day shifts.',
    },
    night: {
      label: 'Nights on duty',
      help: 'Every cell using this type counts towards Nights on duty and Night shifts.',
    },
    leave: {
      label: 'Approved leave',
      help: 'Counts as leave and is used when an approved leave request updates the rota.',
    },
    vacancy: {
      label: 'Vacant',
      help: 'Counts as a position still needing cover.',
    },
  };

  const cellKey = (staffId, date) => `${staffId}:${date}`;
  const entryFor = (staffId, date) => state.data?.entries?.[cellKey(staffId, date)] || null;
  const cellNoteFor = (staffId, date) => state.data?.cell_notes?.[cellKey(staffId, date)] || null;
  const privateNoteFor = (staffId, date) => state.data?.private_notes?.[cellKey(staffId, date)] || null;
  const cellContentFor = (staffId, date) => cellNoteFor(staffId, date) || entryFor(staffId, date);
  const staffFor = (staffId) => state.data?.staff?.find((member) => member.id === Number(staffId));
  const assignmentForDate = (member, date) => {
    if (!member || !date) return null;
    const timeline = Array.isArray(member.assignments) ? member.assignments : [];
    if (timeline.length === 0) return member;
    return timeline.find((assignment) => assignment.starts_on <= date && (!assignment.ends_on || assignment.ends_on >= date)) || null;
  };
  const staffForDate = (staffId, date) => {
    const member = typeof staffId === 'object' ? staffId : staffFor(staffId);
    const assignment = assignmentForDate(member, date);
    if (!member) return null;
    if (!assignment) {
      if (member.is_temporary) {
        return { ...member, team_label: 'Outside temporary period', is_outside_period: true };
      }
      return { ...member, display_name: 'Position not active', team_label: 'No occupant on this date', initials: '—', is_vacant: true, is_outside_period: true };
    }
    return { ...member, ...assignment, id: member.id, assignment_id: assignment.id, assignments: member.assignments };
  };
  const canUsePrivateNote = (staffId, date) => {
    if (app.dataset.observer === 'true') return false;
    if (canManage) return true;
    const assignment = assignmentForDate(staffFor(staffId), date);
    return currentUserId > 0 && Number(assignment?.user_id || 0) === currentUserId;
  };
  const vacantOn = (member, date) => Boolean(staffForDate(member, date)?.is_vacant);
  const positionChangeForDate = hub.rotaPositionChangeForDate;
  const positionChangesForDate = (date) => (state.data?.staff || [])
    .map((member) => ({ member, change: positionChangeForDate(member, date) }))
    .filter((item) => item.change);
  const positionChangesInMonth = (member) => (member?.assignments || [])
    .map((assignment) => positionChangeForDate(member, assignment.starts_on))
    .filter((change) => change && change.date.startsWith(`${state.month}-`));
  const positionChangeIsMove = (change) => Boolean(change)
    && Boolean(change.previous?.is_vacant) !== Boolean(change.current?.is_vacant);
  const assignmentHasSameOccupant = (left, right) => {
    if (!left || !right || left.is_vacant || right.is_vacant) return false;
    if (left.user_id && right.user_id) return Number(left.user_id) === Number(right.user_id);
    return String(left.display_name || '').trim().toLocaleLowerCase() === String(right.display_name || '').trim().toLocaleLowerCase()
      && String(left.team_label || '').trim().toLocaleLowerCase() === String(right.team_label || '').trim().toLocaleLowerCase();
  };
  const positionChangesAreCounterparts = (left, right) => {
    if (!positionChangeIsMove(left) || !positionChangeIsMove(right)) return false;
    if (!left.previous.is_vacant && left.current.is_vacant && right.previous.is_vacant && !right.current.is_vacant) {
      return assignmentHasSameOccupant(left.previous, right.current);
    }
    if (left.previous.is_vacant && !left.current.is_vacant && !right.previous.is_vacant && right.current.is_vacant) {
      return assignmentHasSameOccupant(left.current, right.previous);
    }
    return false;
  };
  const inversePositionMove = (sourceStaffId, targetStaffId, date) => {
    const sourceChange = positionChangeForDate(staffFor(sourceStaffId), date);
    const targetChange = positionChangeForDate(staffFor(targetStaffId), date);
    return positionChangesAreCounterparts(sourceChange, targetChange);
  };
  const latestCancelablePositionChange = (member) => positionChangesInMonth(member)
    .filter((change) => change.date >= earliestPositionDate() && positionChangeIsMove(change))
    .sort((left, right) => left.date.localeCompare(right.date))
    .at(-1) || null;
  const typeFor = (code) => state.data?.shift_types?.find((type) => type.code === code);
  const entryEffect = (entry) => entry?.rota_effect || typeFor(entry?.type_code)?.rota_effect || 'none';
  const isCountedLeave = (status) => ['request', 'charged', 'historical'].includes(status);
  const typeDisplayCode = (code) => code === 'XXN' ? 'XX' : code;
  const holidayFor = (date) => state.data?.bank_holidays?.[date] || null;
  const noteRowFor = (rowId) => (state.data?.day_note_rows || []).find((row) => row.id === Number(rowId)) || null;
  const noteRowHeightLimits = () => ({ min: 32, max: 640, ...state.data?.note_row_height_limits });
  const noteRowDisplayName = (row) => row.display_name.replace(/^Additional notes (\d+)$/, 'Notes $1');
  let noteRowDrag = null;
  let noteRowNameEdit = null;
  let noteRowTap = null;
  let armedNoteRow = null;
  let noteResizeMenuGrip = null;
  let noteResizeControlHeld = false;

  function restoreNoteRowName(edit, focus = false) {
    if (edit.input.isConnected) edit.input.replaceWith(edit.label);
    if (state.month !== edit.month) return;
    const row = noteRowFor(edit.rowId);
    if (!row) return;
    app.querySelectorAll(`[data-rename-note-row="${edit.rowId}"]`).forEach(name => {
      name.textContent = noteRowDisplayName(row);
      name.setAttribute('aria-label', `Rename ${row.display_name}`);
      name.closest('.note-label').title = row.display_name;
      if (focus) name.focus({ preventScroll: true });
    });
    if (state.pendingRevision) scheduleLiveReload(state.pendingRevision);
  }

  async function finishNoteRowNameEdit(save, focus = false) {
    const edit = noteRowNameEdit;
    if (!edit || edit.saving) return;
    const name = edit.input.value.replace(/\s+/gu, ' ').trim();
    if (!save || name === edit.initialName) {
      noteRowNameEdit = null;
      restoreNoteRowName(edit, focus);
      return;
    }
    if (!name || [...name].length > 80 || /[\u0000-\u001f\u007f]/u.test(name)) {
      edit.input.setCustomValidity('Enter a row name between 1 and 80 characters.');
      edit.input.reportValidity();
      edit.input.focus({ preventScroll: true });
      return;
    }
    edit.saving = true;
    edit.input.readOnly = true;
    edit.input.setAttribute('aria-busy', 'true');
    setNoteRowsBusy(true);
    try {
      const response = await hub.api(`/api/rota/day-note-rows/${edit.rowId}/rename`, {
        method: 'POST', body: { month: edit.month, display_name: name, previous_name: edit.previousName },
      });
      if (state.month === edit.month && noteRowFor(edit.rowId)) noteRowFor(edit.rowId).display_name = response.display_name;
      noteRowNameEdit = null;
      restoreNoteRowName(edit, focus);
      if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        app.querySelector(`[data-rename-note-row="${edit.rowId}"]`)?.animate?.(
          [{ backgroundColor: '#d5eee2' }, { backgroundColor: 'transparent' }], { duration: 400, easing: 'ease-out' });
      }
    } catch (error) {
      hub.toast('Could not rename notes row', error.message, 'error', 5000);
      if (edit.input.isConnected && state.month === edit.month) {
        edit.saving = false;
        edit.input.readOnly = false;
        edit.input.removeAttribute('aria-busy');
        edit.input.focus({ preventScroll: true });
      } else noteRowNameEdit = null;
    } finally {
      setNoteRowsBusy(false);
      if (!noteRowNameEdit && state.pendingRevision) scheduleLiveReload(state.pendingRevision);
    }
  }

  function beginNoteRowNameEdit(name) {
    if (!canManage || !canEdit || state.noteRowsBusy || noteRowDrag || noteRowNameEdit) return;
    const row = noteRowFor(name.dataset.renameNoteRow);
    if (!row) return;
    const input = create('input', 'rota-note-row-name-input');
    input.type = 'text';
    input.maxLength = 80;
    input.value = name.textContent;
    input.autocomplete = 'off';
    input.setAttribute('aria-label', 'Notes Row Name');
    input.title = 'Enter to save · Escape to cancel · Click away to save';
    noteRowNameEdit = { rowId: row.id, month: state.month, previousName: row.display_name, initialName: input.value, label: name, input, saving: false };
    input.addEventListener('input', () => input.setCustomValidity(''));
    input.addEventListener('blur', () => finishNoteRowNameEdit(true));
    input.addEventListener('keydown', event => {
      if (event.isComposing || !['Enter', 'Escape'].includes(event.key)) return;
      event.preventDefault();
      event.stopPropagation();
      finishNoteRowNameEdit(event.key === 'Enter', true);
    });
    name.replaceWith(input);
    input.focus({ preventScroll: true });
    input.select();
  }

  function noteRowScale() {
    return fitMonthActive() ? Number.parseFloat(app.style.getPropertyValue('--rota-fit-scale')) || 1 : 1;
  }

  function noteRowHeight(rowId, layout = noteRowLayout()) {
    const personal = state.data?.note_row_heights?.[layout];
    return personal && Object.hasOwn(personal, rowId) ? personal[rowId] : hub.rotaNoteRowHeight(state.data, rowId);
  }

  function applyNoteRowHeights() {
    if (!state.data) return;
    const scale = noteRowScale();
    app.querySelectorAll('.note-label[data-note-row-id],.note-cell[data-note-row-id]').forEach(node => {
      const id = Number(node.dataset.noteRowId);
      const height = noteRowDrag?.rowId === id ? noteRowDrag.height : noteRowHeight(id);
      hub.applyRotaNoteRowHeight(node, height, scale);
      const handle = node.querySelector('[data-resize-note-row]');
      if (handle) handle.setAttribute('aria-valuenow', String(height ?? Math.round(node.getBoundingClientRect().height / scale)));
    });
  }

  function setPersonalNoteRowHeight(layout, rowId, height) {
    const heights = state.data.note_row_heights ??= {};
    const rows = { ...heights[layout] };
    if (height === undefined) delete rows[rowId];
    else rows[rowId] = height;
    heights[layout] = rows;
  }

  function updateNoteResizeGrip(grip) {
    const forAll = noteRowDrag?.handle === grip ? noteRowDrag.forAll : armedNoteRow === Number(grip.dataset.resizeNoteRow);
    grip.classList.toggle('resize-for-all', forAll);
    grip.setAttribute('aria-label', `Resize ${grip.dataset.noteResizeLabel} row ${forAll ? 'for all' : 'in your view'}`);
    grip.title = forAll ? 'Drag or use arrow keys to resize for all · Home resets'
      : 'Drag or use arrow keys to resize your view · Double-click, double-tap or Home to reset';
    if (canManage && !forAll) grip.title += ' · Ctrl-drag, right-click or touch and hold to resize for all';
  }

  function armNoteRowResize(rowId = null) {
    armedNoteRow = rowId;
    noteRowTap = null;
    app.querySelectorAll('[data-resize-note-row]').forEach(updateNoteResizeGrip);
  }

  function updateNoteResizeControl(held = noteResizeControlHeld) {
    noteResizeControlHeld = canManage && held;
    app.classList.toggle('rota-note-resize-control', noteResizeControlHeld && !noteRowDrag);
  }

  function closeNoteResizeMenu(restoreFocus = false) {
    if (!noteResizeMenuGrip) return;
    const grip = noteResizeMenuGrip;
    noteResizeMenuGrip = null;
    ui.noteResizeMenu.hidden = true;
    grip.setAttribute('aria-expanded', 'false');
    if (restoreFocus) grip.focus({ preventScroll: true });
  }

  function openNoteResizeMenu(grip) {
    if (!canManage || !ui.noteResizeMenu || state.noteRowsBusy || !grip.isConnected) return;
    closeNoteResizeMenu();
    hideContextMenu();
    const more = app.querySelector('[data-more-menu]');
    if (more) more.hidden = true;
    noteResizeMenuGrip = grip;
    grip.setAttribute('aria-expanded', 'true');
    ui.noteResizeHeading.textContent = grip.dataset.noteResizeLabel;
    ui.noteResizeForAll.textContent = armedNoteRow === Number(grip.dataset.resizeNoteRow) ? 'Cancel resize for all' : 'Resize for all';
    const menu = ui.noteResizeMenu;
    menu.hidden = false;
    const rect = grip.getBoundingClientRect();
    menu.style.left = `${Math.max(8, Math.min(rect.left, window.innerWidth - menu.offsetWidth - 8))}px`;
    const below = rect.bottom + 6;
    const top = below + menu.offsetHeight <= window.innerHeight - 8 ? below : rect.top - menu.offsetHeight - 6;
    menu.style.top = `${Math.max(8, top)}px`;
    ui.noteResizeForAll.focus({ preventScroll: true });
  }

  async function saveNoteRowHeight(rowId, height, { month = state.month, layout = noteRowLayout(), forAll = false } = {}) {
    if (state.noteRowsBusy || month !== state.month || !state.data || (forAll && !canManage)) return;
    if (!forAll && height === noteRowHeight(rowId, layout)) { applyNoteRowHeights(); return; }
    const data = state.data;
    const previous = data.note_row_heights?.[layout]?.[rowId];
    setNoteRowsBusy(true);
    if (forAll) {
      if (armedNoteRow === rowId) armNoteRowResize();
    } else {
      setPersonalNoteRowHeight(layout, rowId, height);
      applyNoteRowHeights();
      scheduleRotaContentMeasure();
      scheduleStickyMeasure();
    }
    try {
      const body = { month, row_id: rowId, height_px: height };
      if (!forAll) body.layout = layout;
      const endpoint = forAll ? 'shared-height' : 'height';
      const response = await hub.api(`/api/rota/day-note-rows/${endpoint}`, { method: 'POST', body });
      if (month === state.month) {
        if (forAll) {
          if (rowId === 0) state.data.month_record.day_note_height_px = response.height_px;
          else if (noteRowFor(rowId)) noteRowFor(rowId).height_px = response.height_px;
          setPersonalNoteRowHeight('desktop', rowId, undefined);
          setPersonalNoteRowHeight('mobile', rowId, undefined);
        } else setPersonalNoteRowHeight(layout, rowId, response.height_px);
      }
      if (forAll) hub.toast('Row height set for everyone');
    } catch (error) {
      if (!forAll && state.data === data) setPersonalNoteRowHeight(layout, rowId, previous);
      hub.toast('Could not save row height', error.message, 'error', 4500);
    } finally {
      setNoteRowsBusy(false);
      applyNoteRowHeights();
      scheduleRotaContentMeasure();
      scheduleStickyMeasure();
      if (state.pendingRevision > Number(state.data?.revision || 0)) scheduleLiveReload(state.pendingRevision);
    }
  }

  function finishNoteRowDrag(event, cancel = false) {
    if (!noteRowDrag || event && event.pointerId !== noteRowDrag.pointerId) return;
    const drag = noteRowDrag;
    window.clearTimeout(drag.holdTimer);
    noteRowDrag = null;
    state.noteRowResizing = false;
    drag.handle.classList.remove('resizing');
    updateNoteResizeGrip(drag.handle);
    updateNoteResizeControl();
    if (drag.handle.hasPointerCapture(drag.pointerId)) drag.handle.releasePointerCapture(drag.pointerId);
    if (cancel || drag.month !== state.month || (drag.requiresControl && !event?.ctrlKey)) {
      noteRowTap = null;
      applyNoteRowHeights();
      scheduleRotaContentMeasure();
      scheduleStickyMeasure();
      if (state.pendingRevision) scheduleLiveReload(state.pendingRevision);
    } else if (drag.moved) {
      noteRowTap = null;
      if (drag.forAll || drag.height !== Math.round(drag.startHeight)) saveNoteRowHeight(drag.rowId, drag.height, drag);
      else applyNoteRowHeights();
    } else {
      applyNoteRowHeights();
      if (event?.pointerType === 'touch') {
        const now = performance.now();
        const doubleTap = noteRowTap?.handle === drag.handle && now - noteRowTap.time < 350;
        noteRowTap = doubleTap ? null : { handle: drag.handle, time: now };
        if (doubleTap) saveNoteRowHeight(drag.rowId, null, drag);
      }
    }
  }

  noteRowLayoutQuery.addEventListener('change', () => {
    finishNoteRowDrag(null, true);
    closeNoteResizeMenu();
    armNoteRowResize();
    applyNoteRowHeights();
    scheduleFitMonthLayout();
    scheduleRotaContentMeasure();
    scheduleStickyMeasure();
  });
  const dayNotesFor = (rowId = 0) => (rowId ? noteRowFor(rowId)?.notes : state.data?.day_notes) || {};
  const daySettingsFor = (date, rowId = 0) => dayNotesFor(rowId)[date] || null;
  const dayRepeatSource = (key) => state.data?.day_note_repeat_sources?.[key] || null;
  const dayNoteEnd = (settings) => {
    const start = String(settings?.shift_date || '');
    const end = String(settings?.note_ends_on || '');
    return /^\d{4}-\d{2}-\d{2}$/.test(end) && end >= start ? end : start;
  };
  const dayNoteBlockForDate = (date, rowId = 0) => Object.values(dayNotesFor(rowId)).find((settings) => {
    if (!String(settings?.note || '').trim() || !settings?.shift_date) return false;
    return settings.shift_date <= date && dayNoteEnd(settings) >= date;
  }) || null;
  const dayColourFor = (date) => {
    const colour = String(daySettingsFor(date)?.background_color || '').trim().toUpperCase();
    return /^#[0-9A-F]{6}$/.test(colour) ? colour : '';
  };
  const escapeSelector = (value) => window.CSS?.escape ? CSS.escape(String(value)) : String(value).replace(/["\\]/g, '\\$&');
  const currentMonth = () => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
  };
  const earliestPositionDate = () => `${state.month}-01`;
  const lastDateOfMonth = (month) => {
    const value = new Date(`${month}-01T12:00:00`);
    value.setMonth(value.getMonth() + 1, 0);
    return localDateString(value);
  };
  const temporaryPeriods = (member) => (member.assignments || []).filter((period) =>
    period.starts_on <= lastDateOfMonth(state.month) && (!period.ends_on || period.ends_on >= `${state.month}-01`));
  const temporaryPeriodLabel = (member) => {
    const periods = temporaryPeriods(member);
    const period = periods[0];
    return periods.length > 1 ? `Temporary · ${periods.length} cover periods`
      : (period ? `Temporary · ${formatDate(period.starts_on, { day: 'numeric', month: 'short' })}–${period.ends_on ? formatDate(period.ends_on, { day: 'numeric', month: 'short' }) : 'ongoing'}` : 'Temporary cover');
  };
  const managementMember = (member) => member?.is_temporary
    ? staffForDate(member, temporaryPeriods(member)[0]?.starts_on || member.assignments?.at(-1)?.starts_on || `${state.month}-01`)
    : staffForDate(member, lastDateOfMonth(state.month));

  function assignmentDayAfter(date) {
    if (!date) return '';
    const value = new Date(`${date}T12:00:00`);
    value.setDate(value.getDate() + 1);
    return localDateString(value);
  }

  function occupantChainStaffIds(member) {
    const seedId = Number(member?.assignment_id || 0);
    if (!seedId) return new Set([Number(member?.id || 0)]);
    const candidates = (state.data?.staff || []).flatMap((stableMember) =>
      (stableMember.assignments || []).map((assignment) => ({ ...assignment, staff_id: stableMember.id })))
      .filter((assignment) => !assignment.is_vacant
        && assignment.display_name === member.display_name
        && assignment.team_label === member.team_label);
    const chain = new Map();
    const seed = candidates.find((assignment) => Number(assignment.id) === seedId);
    if (!seed) return new Set([Number(member.id)]);
    chain.set(seedId, seed);
    let added;
    do {
      added = false;
      candidates.forEach((candidate) => {
        if (chain.has(Number(candidate.id))) return;
        const adjacent = [...chain.values()].some((linked) =>
          assignmentDayAfter(candidate.ends_on) === linked.starts_on
          || assignmentDayAfter(linked.ends_on) === candidate.starts_on);
        if (adjacent) {
          chain.set(Number(candidate.id), candidate);
          added = true;
        }
      });
    } while (added);
    return new Set([...chain.values()].map((assignment) => Number(assignment.staff_id)));
  }

  function defaultPositionDate(member = null) {
    let date = state.month === currentMonth() ? localDateString() : `${state.month}-01`;
    const startsOn = member?.starts_on || member?.assignment_starts_on;
    if (startsOn?.startsWith(`${state.month}-`) && startsOn > date) {
      date = startsOn;
    }
    return date < earliestPositionDate() ? earliestPositionDate() : date;
  }

  function create(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  }

  function mixHex(colour, target, targetWeight) {
    const sourceValue = Number.parseInt(colour.slice(1), 16);
    const targetValue = Number.parseInt(target.slice(1), 16);
    const channel = (value, shift) => (value >> shift) & 255;
    const mixed = [16, 8, 0].map((shift) => Math.round(
      channel(sourceValue, shift) * (1 - targetWeight) + channel(targetValue, shift) * targetWeight,
    ));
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

  function setDayColourControl(rawColour) {
    if (!ui.dayNoteForm || !ui.dayColourPicker) return;
    const colour = /^#[0-9A-F]{6}$/i.test(String(rawColour || '').trim())
      ? String(rawColour).trim().toUpperCase()
      : '';
    ui.dayNoteForm.elements.namedItem('background_color').value = colour;
    if (colour) ui.dayColourPicker.value = colour;
    if (ui.dayColourSwatch) {
      ui.dayColourSwatch.classList.toggle('empty', !colour);
      ui.dayColourSwatch.style.setProperty('--day-colour-preview', colour || '#F2F5F6');
    }
    if (ui.dayColourValue) ui.dayColourValue.textContent = colour || 'No colour set';
    if (ui.clearDayColour) ui.clearDayColour.hidden = !colour;
  }

  function applyTextFormatting(element, record, prefix = '') {
    if (!element || !record) return element;
    const value = (name, fallback = null) => record[`${prefix}${name}`] ?? fallback;
    const size = Number(value('font_size_px', 0));
    const align = String(value('align', value('text_align', 'center')) || 'center');
    hub.textFormatting.apply(element, {
      text_color: String(value('text_color', '') || '').trim(), font_size_px: size,
      is_bold: value('bold', value('is_bold', false)), is_italic: value('italic', value('is_italic', false)),
      is_underline: value('underline', value('is_underline', false)), text_align: ['left','center','right'].includes(align) ? align : 'center',
    });
    if (Number.isFinite(size) && size > 0) {
      element.dataset.rotaSourceFontSize = String(size);
    }
    return element;
  }

  function formattingFromForm(form, names) {
    return hub.textFormatting.read(form, names);
  }

  function updateTextFormatPreview(scope) {
    const day = scope === 'day';
    const form = day ? ui.dayNoteForm : ui.entryForm;
    const preview = day ? ui.dayNotePreview : ui.cellTextPreview;
    if (!form || !preview) return;
    const names = day
      ? { colour: 'note_text_color', size: 'note_font_size_px', bold: 'note_bold', italic: 'note_italic', underline: 'note_underline', align: 'note_align' }
      : { colour: 'cell_text_color', size: 'cell_text_size_px', bold: 'cell_text_bold', italic: 'cell_text_italic', underline: 'cell_text_underline', align: 'cell_text_align' };
    const formatting = formattingFromForm(form, names);
    const colour = form.elements.namedItem(names.colour);
    const text = day ? form.elements.namedItem('note')?.value : form.elements.namedItem('cell_text')?.value;
    preview.textContent = String(text || '').trim() || (day ? 'Daily note preview' : 'Text note preview');
    preview.removeAttribute('style');
    applyTextFormatting(preview, { ...formatting, text_color: colour.value });
    const output = day ? app.querySelector('[data-day-note-colour-output]') : app.querySelector('[data-cell-text-colour-output]');
    if (output) output.textContent = formatting.text_color.toUpperCase() || 'Default';
    hub.refreshColourPalettes?.(form);
  }

  function positionChangeKind(change) {
    if (change.current.is_vacant) return 'out';
    if (change.previous.is_vacant) return 'in';
    return 'move';
  }

  function positionChangeSummary(change) {
    const previous = change.previous.is_vacant ? 'Vacant' : change.previous.display_name;
    const current = change.current.is_vacant ? 'Vacant' : change.current.display_name;
    return `${previous} → ${current} from ${formatDate(change.date, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}`;
  }

  function appendPositionChangeRail(element) {
    const rail = create('i', 'position-change-rail');
    rail.setAttribute('aria-hidden', 'true');
    element.append(rail);
  }

  function isRotaFullscreen() {
    return document.fullscreenElement === app || app.classList.contains('rota-fullscreen-fallback');
  }

  function updateFullscreenUi() {
    const active = isRotaFullscreen();
    const changed = state.fullscreenActive !== active;
    state.fullscreenActive = active;
    app.classList.toggle('rota-fullscreen-active', active);
    document.body.classList.toggle('rota-fullscreen-open', active);
    if (ui.fullscreenButton) {
      ui.fullscreenButton.setAttribute('aria-pressed', active ? 'true' : 'false');
      ui.fullscreenButton.setAttribute('aria-label', active ? 'Exit rota full screen' : 'Enter rota full screen');
      ui.fullscreenButton.title = active ? 'Exit full screen (Esc)' : 'Enter full screen';
    }
    if (ui.fullscreenLabel) ui.fullscreenLabel.textContent = active ? 'Exit full screen' : 'Full screen';
    ui.fullscreenIcon?.replaceChildren(hub.icon(active ? 'corners-in' : 'corners-out'));
    if (stickyLayout && changed) window.requestAnimationFrame(measureStickyPan);
    if (changed) {
      updateFitMonthUi();
      scheduleFitMonthLayout();
    }
  }

  function closeFallbackFullscreen() {
    if (!app.classList.contains('rota-fullscreen-fallback')) return false;
    app.classList.remove('rota-fullscreen-fallback');
    updateFullscreenUi();
    return true;
  }

  async function toggleFullscreen() {
    if (document.fullscreenElement === app) {
      await document.exitFullscreen();
      return;
    }
    if (closeFallbackFullscreen()) return;
    try {
      if (typeof app.requestFullscreen !== 'function') throw new Error('Fullscreen API unavailable');
      await app.requestFullscreen();
    } catch (error) {
      app.classList.add('rota-fullscreen-fallback');
      updateFullscreenUi();
    }
  }

  function usesStickyFrame() {
    return stickyLayout;
  }

  function layoutPixels(property, fallback) {
    return Number.parseFloat(getComputedStyle(app).getPropertyValue(property)) || fallback;
  }

  function fitMonthActive() {
    return state.fitMonth && state.viewMode === 'month';
  }

  const fitMonthStyleProperties = [
    '--staff-column',
    '--day-column',
    '--rota-fit-scale',
    '--rota-fit-head-height',
    '--rota-fit-note-height',
    '--rota-fit-row-height',
    '--rota-fit-total-height',
    '--rota-fit-cell-inset',
    '--rota-fit-avatar-size',
    '--rota-fit-staff-gap',
    '--rota-fit-staff-padding',
    '--rota-fit-radius',
    '--rota-fit-primary-font',
    '--rota-fit-caption-font',
    '--rota-fit-micro-font',
    '--rota-fit-flag-size',
    '--rota-fit-note-dot-size',
    '--rota-fit-marker-scale',
  ];

  function clearFitMonthLayout() {
    fitMonthStyleProperties.forEach((property) => app.style.removeProperty(property));
    app.querySelectorAll('.rota-scroll [data-rota-source-font-size]').forEach((element) => {
      element.style.removeProperty('--rota-fit-custom-font-size');
    });
    delete app.dataset.fitDensity;
    delete app.dataset.fitOverflow;
    applyNoteRowHeights();
  }

  function scaleCustomRotaText(scale) {
    app.querySelectorAll('.rota-scroll [data-rota-source-font-size]').forEach((element) => {
      const sourceSize = Number(element.dataset.rotaSourceFontSize);
      if (!Number.isFinite(sourceSize) || sourceSize <= 0) return;
      const fittedSize = sourceSize * scale;
      const minimum = Number(state.data?.custom_text_min_px) || 8;
      const value = `${(state.data?.custom_text_scaling_enabled ? fittedSize : Math.max(minimum, fittedSize)).toFixed(2)}px`;
      if (element.style.getPropertyValue('--rota-fit-custom-font-size') !== value) {
        element.style.setProperty('--rota-fit-custom-font-size', value);
      }
    });
  }

  function updateFitMonthUi() {
    const available = state.viewMode === 'month';
    const active = fitMonthActive();
    const workspaceActive = active && !state.fullscreenActive;
    app.classList.toggle('rota-fit-month', active);
    if (state.fitWorkspaceMode !== workspaceActive) {
      const animate = state.fitWorkspaceMode !== null && !state.fullscreenActive;
      state.fitWorkspaceMode = workspaceActive;
      const workspaceHost = app.querySelector('[data-workspace-navigation-host]');
      const transition = workspaceActive
        ? hub.workspaceNavigation?.request('rota-fit-month', { mode: 'horizontal', host: workspaceHost, animate })
        : hub.workspaceNavigation?.release('rota-fit-month', { animate });
      transition?.then(() => {
        scheduleFitMonthLayout();
        scheduleStickyMeasure();
      });
    }
    if (ui.fitMonthButton) {
      ui.fitMonthButton.hidden = !available;
      ui.fitMonthButton.setAttribute('aria-pressed', active ? 'true' : 'false');
      ui.fitMonthButton.setAttribute('aria-label', active ? 'Return to standard rota cell size' : 'Fit the whole month into the rota');
      ui.fitMonthButton.title = active ? 'Return to standard cell size' : 'Fit every day into the available width';
    }
    if (ui.fitMonthLabel) ui.fitMonthLabel.textContent = active ? 'Standard size' : 'Fit month';
    if (!active) clearFitMonthLayout();
  }

  function measureFitMonthLayout() {
    updateFitMonthUi();
    if (!fitMonthActive() || !state.data || ui.scroll.hidden) return;
    const width = Math.max(1, Math.floor(ui.scroll.clientWidth) - 2);
    const count = Math.max(1, visibleDays().length);
    const natural = { staff: 190, day: 70 };
    const naturalWidth = natural.staff + (natural.day * count);
    const minimumReadableScale = 0.58;
    const requestedScale = width / naturalWidth;
    const scale = Math.min(1, Math.max(minimumReadableScale, requestedScale));
    const px = (value, minimum = 0) => `${Math.max(minimum, value * scale).toFixed(2)}px`;
    const staffWidth = natural.staff * scale;
    const dayWidth = natural.day * scale;
    const fittedWidth = staffWidth + (dayWidth * count);

    app.style.setProperty('--staff-column', `${staffWidth.toFixed(3)}px`);
    app.style.setProperty('--day-column', `${dayWidth.toFixed(3)}px`);
    app.style.setProperty('--rota-fit-scale', scale.toFixed(4));
    app.style.setProperty('--rota-fit-head-height', px(58, 36));
    app.style.setProperty('--rota-fit-note-height', px(108, 50));
    app.style.setProperty('--rota-fit-row-height', px(63, 36));
    app.style.setProperty('--rota-fit-total-height', px(31, 23));
    app.style.setProperty('--rota-fit-cell-inset', px(5, 2.5));
    app.style.setProperty('--rota-fit-avatar-size', px(33, 22));
    app.style.setProperty('--rota-fit-staff-gap', px(10, 5));
    app.style.setProperty('--rota-fit-staff-padding', px(14, 7));
    app.style.setProperty('--rota-fit-radius', px(7, 4));
    app.style.setProperty('--rota-fit-primary-font', px(14, 11));
    app.style.setProperty('--rota-fit-caption-font', px(13, 10));
    app.style.setProperty('--rota-fit-micro-font', px(12, 9));
    app.style.setProperty('--rota-fit-flag-size', px(18, 13));
    app.style.setProperty('--rota-fit-note-dot-size', px(10, 8));
    app.style.setProperty('--rota-fit-marker-scale', String(Math.max(0.68, scale).toFixed(3)));
    app.dataset.fitDensity = scale < 0.68 ? 'minimum' : (scale < 0.84 ? 'compact' : 'comfortable');
    app.dataset.fitOverflow = fittedWidth > width + 1 ? 'true' : 'false';
    scaleCustomRotaText(scale);
    applyNoteRowHeights();
    if (usesStickyFrame()) measureStickyPan();
  }

  let fitMonthMeasureFrame = 0;
  function scheduleFitMonthLayout() {
    if (fitMonthMeasureFrame) return;
    fitMonthMeasureFrame = window.requestAnimationFrame(() => {
      fitMonthMeasureFrame = 0;
      measureFitMonthLayout();
      scheduleRotaContentMeasure();
    });
  }

  function toggleFitMonth() {
    if (state.viewMode !== 'month') return;
    state.fitMonth = !state.fitMonth;
    window.localStorage.setItem('erc-hub-rota-fit-month', state.fitMonth ? 'true' : 'false');
    updateFitMonthUi();
    if (state.fitMonth) resetHorizontalPosition();
    scheduleFitMonthLayout();
  }

  function paintStickyPan() {
    if (ui.dayClip) state.panOffset = Math.max(0, Math.min(state.maximumPan, ui.dayClip.scrollLeft));
    if (ui.dayHeadClip && Math.abs(ui.dayHeadClip.scrollLeft - state.panOffset) > 0.5) {
      ui.dayHeadClip.scrollLeft = state.panOffset;
    }
  }

  function queueStickyPan() {
    if (state.panPaintFrame) return;
    state.panPaintFrame = window.requestAnimationFrame(() => {
      state.panPaintFrame = 0;
      paintStickyPan();
    });
  }

  function setPanOffset(value, { animate = false } = {}) {
    const nextOffset = Math.max(0, Math.min(state.maximumPan, Number(value) || 0));
    if (!ui.dayClip) {
      state.panOffset = nextOffset;
      queueStickyPan();
      return;
    }
    if (animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      ui.dayClip.scrollTo({ left: nextOffset, behavior: 'smooth' });
      return;
    }
    ui.dayClip.scrollLeft = nextOffset;
    state.panOffset = ui.dayClip.scrollLeft;
    queueStickyPan();
  }

  function measureStickyPan() {
    if (!stickyLayout || !state.data || ui.scroll.hidden) return;
    const dayWidth = layoutPixels('--day-column', 70);
    const availableWidth = Math.max(dayWidth, ui.dayClip?.clientWidth || (ui.scroll.clientWidth - layoutPixels('--staff-column', 190)));
    state.maximumPan = Math.max(0, (ui.grid?.scrollWidth || (visibleDays().length * dayWidth)) - availableWidth);
    if (ui.head) {
      app.style.setProperty('--rota-sticky-grid-top', state.fullscreenActive ? '0px' : `${Math.ceil(ui.head.offsetHeight + 8)}px`);
    }
    setPanOffset(state.panOffset);
  }

  function scheduleStickyMeasure() {
    if (!stickyLayout) return;
    window.cancelAnimationFrame(state.panMeasureFrame);
    state.panMeasureFrame = window.requestAnimationFrame(measureStickyPan);
  }

  function resetHorizontalPosition() {
    if (usesStickyFrame()) setPanOffset(0);
    else ui.scroll.scrollLeft = 0;
  }

  function horizontalPosition() {
    return usesStickyFrame() ? (ui.dayClip?.scrollLeft ?? state.panOffset) : ui.scroll.scrollLeft;
  }

  function restoreHorizontalPosition(value) {
    if (usesStickyFrame()) {
      state.panOffset = Number(value) || 0;
      if (ui.dayClip) ui.dayClip.scrollLeft = state.panOffset;
      scheduleStickyMeasure();
    } else {
      ui.scroll.scrollLeft = Number(value) || 0;
    }
  }

  function livePanMaximum(surface) {
    if (usesStickyFrame()) {
      const nativeMaximum = Math.max(0, (ui.dayClip?.scrollWidth || 0) - (ui.dayClip?.clientWidth || 0));
      return Math.max(state.maximumPan, nativeMaximum);
    }
    return Math.max(0, surface.scrollWidth - surface.clientWidth);
  }

  function beginLivePan(event) {
    if (event.pointerType === 'touch' || (event.button !== 0 && event.button !== 1)) return;
    const surface = event.currentTarget;
    if (!(surface instanceof Element) || livePanMaximum(surface) < 1) return;
    const target = event.target instanceof Element ? event.target : null;
    if (target?.closest('input,select,textarea,a,[contenteditable="true"]')) return;
    if (state.editing && event.button === 0 && !event.shiftKey && target?.closest('.rota-cell-button,.note-button,button')) return;
    state.dragPan = {
      pointerId: event.pointerId,
      surface,
      startX: event.clientX,
      startY: event.clientY,
      startOffset: horizontalPosition(),
      dragging: false,
    };
    if (event.button === 1) event.preventDefault();
  }

  function moveLivePan(event) {
    const drag = state.dragPan;
    if (!drag || drag.pointerId !== event.pointerId) return;
    const deltaX = event.clientX - drag.startX;
    const deltaY = event.clientY - drag.startY;
    if (!drag.dragging) {
      if (Math.abs(deltaX) < 6 && Math.abs(deltaY) < 6) return;
      if (Math.abs(deltaY) > Math.abs(deltaX)) {
        state.dragPan = null;
        return;
      }
      drag.dragging = true;
      state.painting = false;
      state.suppressRotaClick = true;
      app.classList.add('rota-drag-panning');
      drag.surface.classList.add('rota-drag-active');
      window.clearTimeout(state.hoverTimer);
      hideHoverCard();
      hideContextMenu();
      window.getSelection()?.removeAllRanges();
      try { drag.surface.setPointerCapture(event.pointerId); } catch { /* Pointer may already have ended. */ }
    }
    event.preventDefault();
    const nextOffset = drag.startOffset - deltaX;
    if (usesStickyFrame()) setPanOffset(nextOffset);
    else ui.scroll.scrollLeft = Math.max(0, Math.min(livePanMaximum(ui.scroll), nextOffset));
  }

  function finishLivePan(event) {
    const drag = state.dragPan;
    if (!drag || (event?.pointerId !== undefined && drag.pointerId !== event.pointerId)) return;
    state.dragPan = null;
    app.classList.remove('rota-drag-panning');
    drag.surface.classList.remove('rota-drag-active');
    try {
      if (drag.surface.hasPointerCapture?.(drag.pointerId)) drag.surface.releasePointerCapture(drag.pointerId);
    } catch { /* The browser may release capture before pointercancel. */ }
    if (drag.dragging) window.setTimeout(() => { state.suppressRotaClick = false; }, 250);
  }

  function consumeDragClick(event) {
    if (!state.suppressRotaClick) return false;
    event.preventDefault();
    event.stopPropagation();
    return true;
  }

  function installLiveDragPan() {
    const surfaces = usesStickyFrame() ? [ui.dayClip, ui.dayHeadClip] : [ui.scroll];
    surfaces.filter(Boolean).forEach((surface) => {
      surface.classList.add('rota-drag-ready');
      surface.addEventListener('pointerdown', beginLivePan);
    });
    document.addEventListener('pointermove', moveLivePan, { passive: false });
    document.addEventListener('pointerup', finishLivePan);
    document.addEventListener('pointercancel', finishLivePan);
  }

  function ensureStickyDayVisible(dayIndex) {
    if (!usesStickyFrame()) return;
    const dayWidth = layoutPixels('--day-column', 70);
    const availableWidth = Math.max(dayWidth, ui.dayClip?.clientWidth || (ui.scroll.clientWidth - layoutPixels('--staff-column', 190)));
    const start = dayIndex * dayWidth;
    const end = start + dayWidth;
    if (start < state.panOffset) setPanOffset(start, { animate: true });
    else if (end > state.panOffset + availableWidth) setPanOffset(end - availableWidth, { animate: true });
  }

  function formatDate(date, options = { weekday: 'long', day: 'numeric', month: 'long' }) {
    return new Intl.DateTimeFormat('en-GB', options).format(new Date(`${date}T12:00:00`));
  }

  function shiftMonth(month, amount) {
    const [year, monthNumber] = month.split('-').map(Number);
    const date = new Date(Date.UTC(year, monthNumber - 1 + amount, 1));
    return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`;
  }

  function setLiveStatus(label, mode = 'connecting') {
    if (!ui.liveStatus) return;
    const text = ui.liveStatus.querySelector('span');
    if (ui.liveStatus.classList.contains(mode) && (!text || text.textContent === label)) return;
    ui.liveStatus.classList.remove('connected', 'connecting', 'reconnecting');
    ui.liveStatus.classList.add(mode);
    if (text) text.textContent = label;
  }

  function stopLiveTransport() {
    if (state.liveStream) {
      state.liveStream.close();
      state.liveStream = null;
    }
    window.clearInterval(state.livePollTimer);
    state.livePollTimer = null;
    window.clearTimeout(state.liveErrorTimer);
    state.liveErrorTimer = null;
    state.liveMonth = null;
  }

  function scheduleLiveReload(revision) {
    const nextRevision = Number(revision) || 0;
    if (!state.data || nextRevision <= Number(state.data.revision || 0)) return;
    state.pendingRevision = Math.max(state.pendingRevision, nextRevision);
    if (state.liveReloadTimer) return;
    state.liveReloadTimer = window.setTimeout(async () => {
      state.liveReloadTimer = null;
      if (state.loadingMonth) return; // The in-flight request will drain pending revisions.
      if (state.pendingRevision <= Number(state.data?.revision || 0)) { state.pendingRevision = 0; return; }
      if (state.saving.size > 0 || state.painting || state.selecting || state.historyBusy || state.noteRowsBusy || state.noteRowResizing || noteRowNameEdit || privateThread.busy || privateThread.savingNote) {
        scheduleLiveReload(state.pendingRevision);
        return;
      }
      state.pendingRevision = 0;
      await loadMonth(state.month, { preserveScroll: true, liveUpdate: true });
    }, 250);
  }

  async function checkLiveRevision(month) {
    try {
      const response = await hub.api(`/api/rota/revision?month=${encodeURIComponent(month)}`);
      if (month !== state.month) return;
      setLiveStatus('Live updates on', 'connected');
      scheduleLiveReload(response.revision);
    } catch {
      setLiveStatus('Live reconnecting…', 'reconnecting');
    }
  }

  function startLiveSync() {
    if (!state.data) return;
    const month = state.month;
    if (state.liveMonth === month && (state.liveStream || state.livePollTimer)) return;
    stopLiveTransport();
    state.liveMonth = month;
    const revision = Number(state.data.revision || 0);
    setLiveStatus('Connecting live…', 'connecting');

    if (!('EventSource' in window)) {
      setLiveStatus('Live checks every 3 seconds', 'connected');
      state.livePollTimer = window.setInterval(() => checkLiveRevision(month), 3000);
      return;
    }

    const source = new EventSource(hub.url(`/api/rota/stream?month=${encodeURIComponent(month)}&since=${revision}`));
    hub.watchSessionStream?.(source, () => {
      if (state.liveStream !== source || month !== state.month) return;
      stopLiveTransport();
      if (!document.hidden) {
        startLiveSync();
        checkLiveRevision(month);
      }
    });
    state.liveStream = source;
    source.addEventListener('open', () => {
      if (state.liveStream !== source) return;
      window.clearTimeout(state.liveErrorTimer);
      setLiveStatus('Live updates on', 'connected');
    });
    source.addEventListener('rota', (event) => {
      if (state.liveStream !== source || month !== state.month) return;
      try {
        scheduleLiveReload(JSON.parse(event.data).revision);
      } catch {
        scheduleLiveReload(Number(event.lastEventId));
      }
    });
    source.addEventListener('error', () => {
      if (state.liveStream !== source) return;
      window.clearTimeout(state.liveErrorTimer);
      state.liveErrorTimer = window.setTimeout(() => {
        if (state.liveStream === source && source.readyState !== EventSource.OPEN) {
          setLiveStatus('Live reconnecting…', 'reconnecting');
        }
      }, 1200);
    });
  }

  async function loadMonth(month, { announce = false, preserveScroll = false, liveUpdate = false, anchorDate = null } = {}) {
    const background = liveUpdate && Boolean(state.data) && month === state.month;
    const previousMonth = state.data ? state.month : null;
    if (!background) {
      finishNoteRowDrag(null, true);
      closeNoteResizeMenu();
      armNoteRowResize();
      if (noteRowNameEdit && !noteRowNameEdit.saving) finishNoteRowNameEdit(false);
      stopLiveTransport();
      window.clearTimeout(state.liveReloadTimer);
      state.liveReloadTimer = null;
      state.pendingRevision = 0;
    }
    state.controller?.abort();
    state.controller = new AbortController();
    const sequence = ++state.loadSequence;
    state.loadingMonth = true;
    const previousScroll = preserveScroll ? horizontalPosition() : 0;
    ui.card.setAttribute('aria-busy', 'true');
    if (!background) {
      ui.loading.hidden = false;
      ui.scroll.hidden = true;
      ui.loading.replaceChildren();
      const mark = create('span', 'loading-mark');
      mark.append(create('i'), create('i'), create('i'), create('i'));
      ui.loading.append(mark, create('strong', '', 'Preparing the rota'), create('small', '', 'Loading shifts and team members…'));
    }
    try {
      const response = await hub.api(`/api/rota/month?month=${encodeURIComponent(month)}`, { signal: state.controller.signal });
      if (sequence !== state.loadSequence) return;
      if (background && (state.saving.size || state.painting || state.selecting || state.historyBusy || state.noteRowsBusy || state.noteRowResizing || noteRowNameEdit)) {
        state.pendingRevision = Math.max(state.pendingRevision, Number(response.data.revision || 0));
        return;
      }
      // A month fetch started before a read acknowledgement can finish after
      // it. Refetch rather than briefly restoring an already-cleared badge.
      if (Object.values(response.data.private_notes || {}).some((note) =>
        Number(note.last_read_reply_id || 0) < (privateReadCursors.get(Number(note.id)) || 0))) {
        return loadMonth(month, { announce, preserveScroll, liveUpdate, anchorDate });
      }
      if (previousMonth && previousMonth !== response.data.month) clearHistory();
      const previousData = state.data;
      const previousGeometry = JSON.stringify([visibleDays().map((day) => day.date), visibleStaff().map((member) => member.id)]);
      state.month = response.data.month;
      state.data = response.data;
      if (background) syncWorkingHoursDefaults();
      state.data.day_notes = { ...state.data.day_notes };
      (state.data.day_note_rows || []).forEach((row) => { row.notes = { ...row.notes }; });
      refreshTextSizeControls();
      const editingNoteRow = Number(ui.dayNoteForm.elements.namedItem('row_id').value) || 0;
      if (ui.dayNoteDialog.open && editingNoteRow && !noteRowFor(editingNoteRow)) {
        hub.closeDialog(ui.dayNoteDialog);
        hub.toast('Note row removed', 'This additional day-details row was removed by another rota editor.');
      }
      const temporaryTab = app.querySelector('[data-add-tab="temporary"]');
      if (temporaryTab) {
        temporaryTab.hidden = !state.data.temporary_staff_enabled;
        temporaryTab.parentElement.classList.toggle('no-temporary', !state.data.temporary_staff_enabled);
        if (!state.data.temporary_staff_enabled && temporaryTabSelected()) setAddStaffTab('account');
      }
      if (state.paintCode && !typeFor(state.paintCode)) {
        state.paintCode = state.data.shift_types[0]?.code || '';
      }
      if (anchorDate) state.anchorDate = anchorDate;
      else if (state.firstRender && reminderFocusDate?.startsWith(`${state.month}-`)) state.anchorDate = reminderFocusDate;
      ensureAnchorDate();
      const sameGeometry = previousGeometry === JSON.stringify([visibleDays().map((day) => day.date), visibleStaff().map((member) => member.id)]);
      const rebuiltGrid = renderAll({ live: background, previous: previousData, sameGeometry });
      syncPrivateNoteDialogs();
      refreshPrivateNoteHover();
      ui.loading.hidden = true;
      ui.scroll.hidden = false;
      ui.card.setAttribute('aria-busy', 'false');
      // Force one fitted layout after the grid becomes measurable. On the
      // first visit the earlier animation-frame pass can occur while the grid
      // is still hidden, leaving saved per-cell font sizes unscaled until the
      // next month render.
      if (rebuiltGrid) {
        if (fitMonthActive()) measureFitMonthLayout();
        hub.siteEditor?.refreshText(app);
        scheduleFitMonthLayout();
      }
      const nextUrl = new URL(window.location.href);
      nextUrl.search = '';
      nextUrl.searchParams.set('month', state.month);
      history.replaceState({ month: state.month }, '', nextUrl);
      if (preserveScroll) restoreHorizontalPosition(previousScroll);
      else if (state.firstRender && reminderFocusDate?.startsWith(`${state.month}-`)) {
        window.requestAnimationFrame(() => focusRotaDate(reminderFocusDate, reminderFocusStaff, privateNoteFocusId, linkedFocusEntryId));
      } else if (state.firstRender && state.viewMode === 'month') window.requestAnimationFrame(jumpToToday);
      if (state.firstRender && ui.legendShell && window.matchMedia('(max-width: 620px)').matches) ui.legendShell.open = false;
      state.firstRender = false;
      if (announce) hub.toast('Rota loaded', state.data.label);
      startLiveSync();
      if (canManage && app.dataset.manageTeam === 'true') {
        app.dataset.manageTeam = 'false';
        openStaffDialog();
      }
    } catch (error) {
      if (error.name === 'AbortError') return;
      ui.card.setAttribute('aria-busy', 'false');
      if (background) {
        ui.loading.hidden = true;
        ui.scroll.hidden = false;
        setLiveStatus('Live reconnecting…', 'reconnecting');
        window.setTimeout(() => {
          if (month === state.month && !state.loadingMonth) loadMonth(month, { preserveScroll: true, liveUpdate: true });
        }, 1500);
        return;
      }
      ui.loading.replaceChildren();
      const icon = create('span', 'loading-mark');
      icon.append(create('i'), create('i'), create('i'), create('i'));
      const retry = create('button', 'button ghost', 'Try again');
      retry.type = 'button';
      retry.addEventListener('click', () => loadMonth(state.month));
      ui.loading.append(icon, create('strong', '', 'The rota could not be loaded'), create('small', '', error.message), retry);
      hub.toast('Could not load the rota', error.message, 'error', 5000);
    } finally {
      if (sequence === state.loadSequence) {
        state.loadingMonth = false;
        ui.card.setAttribute('aria-busy', 'false');
        if (state.pendingRevision > Number(state.data?.revision || 0)) scheduleLiveReload(state.pendingRevision);
      }
    }
  }

  function renderAll({ live = false, previous = null, sameGeometry = false } = {}) {
    const changed = (name) => !live || JSON.stringify(previous?.[name]) !== JSON.stringify(state.data[name]);
    if (changed('month_record')) renderHeader();
    if (!live || changed('counts') || changed('entries') || changed('staff')) renderSummary();
    if (!live) renderViewMode();
    if (changed('shift_types')) { renderPalette(); renderLegend(); }
    const noteHeightChanged = previous?.month_record?.day_note_height_px !== state.data.month_record?.day_note_height_px;
    const patchCells = live && sameGeometry && !noteHeightChanged && !['days', 'calendar_days', 'staff', 'shift_types', 'day_notes', 'day_note_rows', 'day_note_repeat_sources', 'note_row_heights', 'bank_holidays', 'calendar_events', 'can_view_event_calendar', 'can_view_stripped_event_calendar'].some(changed);
    if (patchCells) {
      const keys = new Set(['entries', 'cell_notes', 'private_notes'].flatMap((name) => [
        ...Object.keys(previous?.[name] || {}), ...Object.keys(state.data[name] || {}),
      ]));
      keys.forEach((key) => {
        if (['entries', 'cell_notes'].some((name) => JSON.stringify(previous?.[name]?.[key]) !== JSON.stringify(state.data[name]?.[key]))
          || Boolean(previous?.private_notes?.[key]) !== Boolean(state.data.private_notes?.[key])) renderCell(key);
      });
      renderGridGuidance();
    } else renderGrid({ live, sameGeometry });
    if (changed('staff') && (!live || !ui.staffDialog?.open)) renderStaffList();
    if (!live) setEditing(state.editing);
    if (!patchCells) {
      updateFitMonthUi();
      scheduleFitMonthLayout();
      scheduleStickyMeasure();
    } else if (changed('custom_text_scaling_enabled') || changed('custom_text_min_px')) {
      scheduleFitMonthLayout();
    }
    return !patchCells;
  }

  function localDateString(date = new Date()) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
  }

  function addDays(date, amount) {
    const value = new Date(`${date}T12:00:00`);
    value.setDate(value.getDate() + amount);
    return localDateString(value);
  }

  function ensureAnchorDate() {
    if (!state.data?.days?.length) return;
    const calendarDays = state.data.calendar_days || state.data.days;
    const today = state.data.days.find((day) => day.today)?.date;
    if (!state.anchorDate || !calendarDays.some((day) => day.date === state.anchorDate)) {
      state.anchorDate = today || state.data.days[0].date;
    }
  }

  function visibleDays() {
    if (!state.data) return [];
    if (state.viewMode === 'month') return state.data.days;
    ensureAnchorDate();
    const calendarDays = state.data.calendar_days || state.data.days;
    if (state.viewMode === 'day') return calendarDays.filter((day) => day.date === state.anchorDate);
    const weekday = new Date(`${state.anchorDate}T12:00:00`).getDay();
    const monday = addDays(state.anchorDate, -(weekday === 0 ? 6 : weekday - 1));
    const sunday = addDays(monday, 6);
    return calendarDays.filter((day) => day.date >= monday && day.date <= sunday);
  }

  function visibleStaff() {
    const days = visibleDays();
    if (!days.length) return [];
    const first = days[0].date;
    const last = days.at(-1).date;
    return (state.data?.staff || []).filter((member) => (member.assignments || []).some((assignment) => assignment.starts_on <= last
        && (!assignment.ends_on || assignment.ends_on >= first)));
  }

  function renderViewMode() {
    if (!state.data) return;
    app.dataset.view = state.viewMode;
    app.classList.remove('view-day', 'view-week', 'view-month');
    app.classList.add(`view-${state.viewMode}`);
    ui.viewButtons.forEach((button) => {
      const active = button.dataset.rotaView === state.viewMode;
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    const days = visibleDays();
    const labels = { day: 'Daily schedule', week: 'Weekly schedule', month: state.data.label };
    ui.scheduleTitle.textContent = labels[state.viewMode];
    updateFitMonthUi();
    if (state.viewMode === 'month') return;
    const first = days[0]?.date;
    const last = days.at(-1)?.date;
    if (first) {
      ui.guidance.textContent = state.viewMode === 'day'
        ? formatDate(first, { weekday: 'long', day: 'numeric', month: 'long' })
        : `${formatDate(first, { day: 'numeric', month: 'short' })}${last && last !== first ? ` – ${formatDate(last, { day: 'numeric', month: 'short' })}` : ''}`;
    }
  }

  function setViewMode(mode) {
    if (!['day', 'week', 'month'].includes(mode) || mode === state.viewMode) return;
    state.viewMode = mode;
    state.panOffset = 0;
    window.localStorage.setItem('erc-hub-rota-view', mode);
    ensureAnchorDate();
    renderAll();
    resetHorizontalPosition();
  }

  function renderHeader() {
    const record = state.data.month_record || {};
    const published = record.status === 'published';
    ui.label.textContent = state.data.label;
    ui.status.classList.toggle('draft', !published);
    ui.status.querySelector('span').textContent = published ? 'Published' : 'Draft rota';
    ui.subtitle.textContent = published ? 'Published for the whole team.' : 'Prepared by the rota team.';
    app.querySelector('.month-announcement')?.remove();
    if (record.announcement) {
      const banner = create('div', 'month-announcement');
      banner.append(create('span', '', 'i'), create('p', '', record.announcement));
      app.querySelector('.rota-summary').before(banner);
    }
    if (ui.publishForm && !ui.publishDialog?.open) {
      const status = ui.publishForm.elements.namedItem('status');
      [...status].forEach((radio) => { radio.checked = radio.value === record.status; });
      ui.publishForm.elements.namedItem('announcement').value = record.announcement || '';
    }
  }

  function renderSummary() {
    const counts = state.viewMode === 'month' ? state.data.counts : visiblePeriodCounts();
    ui.dayCount.textContent = counts.D || 0;
    ui.nightCount.textContent = counts.N || 0;
    ui.leaveCount.textContent = counts.L || 0;
    ui.openCount.textContent = counts.XX || 0;
  }

  function visiblePeriodCounts() {
    const counts = { D: 0, N: 0, L: 0, XX: 0 };
    const vacantPositions = new Set();
    visibleDays().forEach(({ date }) => {
      state.data.staff.forEach((member) => {
        const assignment = assignmentForDate(member, date);
        if (!assignment) return; // A position that has not started is not vacant.
        if (assignment.is_vacant) {
          if (!member.is_temporary) vacantPositions.add(member.id);
          return;
        }
        const effect = entryEffect(entryFor(member.id, date));
        const key = { day: 'D', night: 'N', leave: 'L' }[effect];
        if (key) counts[key] += 1;
      });
    });
    // Vacant counts positions, not every vacant cell in the selected period.
    counts.XX = vacantPositions.size;
    return counts;
  }

  function createPaintOption(type, extraClass = '') {
    const button = create('button', `paint-option${extraClass ? ` ${extraClass}` : ''}`, typeDisplayCode(type.code));
    button.type = 'button';
    button.dataset.code = type.code;
    button.title = type.name;
    button.setAttribute('aria-label', type.name);
    button.style.setProperty('--paint-bg', type.color);
    button.style.setProperty('--paint-fg', type.text_color);
    button.classList.toggle('selected', state.paintCode === type.code);
    return button;
  }

  function updatePaintCursor() {
    if (!state.editing) {
      app.style.removeProperty('--rota-paint-cursor');
      return;
    }
    const type = typeFor(state.paintCode);
    const canvas = document.createElement('canvas');
    canvas.width = 48;
    canvas.height = 48;
    const context = canvas.getContext('2d');
    if (!context) return;
    const background = /^#[0-9a-f]{6}$/i.test(type?.color || '') ? type.color : '#ffffff';
    const foreground = /^#[0-9a-f]{6}$/i.test(type?.text_color || '') ? type.text_color : '#14263b';
    const label = type ? typeDisplayCode(type.code) : '×';

    // Keep the hotspot on the pointer tip; the shift tile sits beside it so
    // the cursor never hides the precise cell being painted.
    context.shadowColor = 'rgba(20, 38, 59, .3)';
    context.shadowBlur = 3;
    context.shadowOffsetY = 2;
    context.beginPath();
    context.moveTo(20, 15);
    context.lineTo(42, 15);
    context.quadraticCurveTo(46, 15, 46, 19);
    context.lineTo(46, 41);
    context.quadraticCurveTo(46, 45, 42, 45);
    context.lineTo(20, 45);
    context.quadraticCurveTo(16, 45, 16, 41);
    context.lineTo(16, 19);
    context.quadraticCurveTo(16, 15, 20, 15);
    context.closePath();
    context.fillStyle = background;
    context.fill();
    context.shadowColor = 'transparent';
    context.lineWidth = 1.5;
    context.strokeStyle = '#ffffff';
    context.stroke();
    if (!type) {
      context.setLineDash([3, 2]);
      context.strokeStyle = '#8293a4';
      context.stroke();
      context.setLineDash([]);
    }
    context.fillStyle = foreground;
    context.font = `800 ${label.length > 3 ? 9 : label.length > 2 ? 11 : 15}px Arial, sans-serif`;
    context.textAlign = 'center';
    context.textBaseline = 'middle';
    context.fillText(label, 31, 30, 26);

    context.beginPath();
    context.moveTo(2, 2);
    context.lineTo(2, 20);
    context.lineTo(7, 16);
    context.lineTo(11, 25);
    context.lineTo(15, 23);
    context.lineTo(11, 14);
    context.lineTo(19, 14);
    context.closePath();
    context.fillStyle = '#ffffff';
    context.fill();
    context.lineWidth = 2;
    context.strokeStyle = '#17344a';
    context.stroke();
    app.style.setProperty('--rota-paint-cursor', `url("${canvas.toDataURL('image/png')}") 2 2, crosshair`);
  }

  function updatePaintTool() {
    ui.paintPalette?.querySelectorAll('.paint-option').forEach((option) => {
      const selected = option.dataset.code === state.paintCode;
      option.classList.toggle('selected', selected);
      option.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
    if (ui.paintCurrent) ui.paintCurrent.textContent = `${typeFor(state.paintCode)?.name || 'Clear cells'} selected.`;
    updatePaintCursor();
  }

  function setPaintCode(code) {
    if (code && !typeFor(code)) return;
    state.paintCode = code;
    updatePaintTool();
  }

  function cyclePaintCode(direction) {
    const codes = [...ui.paintPalette.querySelectorAll('.paint-option')].map((option) => option.dataset.code);
    if (codes.length < 2) return;
    const index = Math.max(0, codes.indexOf(state.paintCode));
    setPaintCode(codes[(index + direction + codes.length) % codes.length]);
  }

  function renderPalette() {
    if (!ui.paintPalette) return;
    ui.paintPalette.replaceChildren();
    const rendered = new Set();
    for (const type of state.data.shift_types) {
      if (rendered.has(type.code)) continue;
      if (['XX', 'XXN'].includes(type.code) && typeFor('XX') && typeFor('XXN')) {
        const group = create('span', 'paint-option-group');
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', 'Vacant shifts');
        group.append(
          createPaintOption(typeFor('XX')),
          createPaintOption(typeFor('XXN'), 'night-vacancy-option')
        );
        ui.paintPalette.append(group);
        rendered.add('XX');
        rendered.add('XXN');
      } else {
        ui.paintPalette.append(createPaintOption(type));
        rendered.add(type.code);
      }
    }
    const clear = create('button', 'paint-option', '×');
    clear.type = 'button';
    clear.dataset.code = '';
    clear.title = 'Clear cells';
    clear.classList.toggle('selected', state.paintCode === '');
    ui.paintPalette.append(clear);
    updatePaintTool();
  }

  function renderLegend() {
    ui.legend.replaceChildren();
    state.data.shift_types.forEach((type) => {
      const item = create('span');
      const key = create('i', 'key');
      key.style.background = type.color;
      item.append(key, document.createTextNode(`${type.name} · ${typeDisplayCode(type.code)}`));
      ui.legend.append(item);
    });
    const confirmed = create('span');
    confirmed.append(create('i', 'confirmed-key', '✓'), document.createTextNode('Confirmed'));
    const privateNote = create('span');
    privateNote.append(create('i', 'private-note-key', 'P'), document.createTextNode('Private note'));
    const positionChange = create('span');
    positionChange.append(create('i', 'position-change-legend-key', '↔'), document.createTextNode('Position change'));
    ui.legend.append(confirmed, privateNote, positionChange);
  }

  let dayNoteReader = null;
  let dayNoteReaderTrigger = null;
  let dayNoteReaderAnimation = null;
  let rotaContentMeasureFrame = 0;

  function setDayNoteReaderExpanded(trigger, expanded) {
    trigger?.closest('.note-cell')?.querySelectorAll('.day-note-expand-trigger,.rota-calendar-summary')
      .forEach(button => button.setAttribute('aria-expanded', String(expanded)));
  }

  function closeDayNoteReader(restoreFocus = false) {
    if (!dayNoteReader || dayNoteReader.hidden) return;
    const trigger = dayNoteReaderTrigger;
    dayNoteReaderTrigger = null;
    setDayNoteReaderExpanded(trigger, false);
    dayNoteReaderAnimation?.cancel();
    if (restoreFocus && trigger?.isConnected) trigger.focus();
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      dayNoteReader.hidden = true;
      return;
    }
    dayNoteReaderAnimation = dayNoteReader.animate([
      { opacity: 1, transform: 'translateY(0) scale(1)' },
      { opacity: 0, transform: 'translateY(-5px) scale(.97)' },
    ], { duration: 150, easing: 'ease-in', fill: 'forwards' });
    dayNoteReaderAnimation.finished.catch(() => {}).finally(() => {
      if (!dayNoteReaderTrigger) dayNoteReader.hidden = true;
    });
  }

  function ensureDayNoteReader() {
    if (dayNoteReader) return dayNoteReader;
    const reader = create('div', 'day-note-reader');
    reader.id = 'rota-day-note-reader';
    reader.hidden = true;
    reader.setAttribute('role', 'dialog');
    reader.setAttribute('aria-label', 'Full day details');
    const head = create('header', 'day-note-reader-head');
    const heading = create('strong', 'day-note-reader-title');
    const close = create('button', 'day-note-reader-close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', 'Close full day details');
    head.append(heading, close);
    const content = create('div', 'day-note-reader-content');
    const foot = create('footer', 'day-note-reader-foot');
    if (canManage) {
      const edit = create('button', 'day-note-reader-edit', 'Edit day settings');
      edit.type = 'button';
      foot.append(edit);
      edit.addEventListener('click', () => {
        const cell = dayNoteReaderTrigger?.closest('.note-cell');
        const date = cell?.dataset.date;
        const rowId = Number(cell?.dataset.noteRowId) || 0;
        closeDayNoteReader();
        if (date) openDayNote(date, rowId);
      });
    }
    close.addEventListener('click', () => closeDayNoteReader(true));
    reader.append(head, content, foot);
    app.append(reader);
    dayNoteReader = reader;
    return reader;
  }

  function openDayNoteReader(trigger) {
    if (dayNoteReaderTrigger?.closest('.note-cell') === trigger.closest('.note-cell') && dayNoteReader && !dayNoteReader.hidden) {
      closeDayNoteReader(true);
      return;
    }
    const cell = trigger.closest('.note-cell');
    if (!cell) return;
    const reader = ensureDayNoteReader();
    dayNoteReaderAnimation?.cancel();
    setDayNoteReaderExpanded(dayNoteReaderTrigger, false);
    dayNoteReaderTrigger = trigger;
    setDayNoteReaderExpanded(trigger, true);
    reader.hidden = false;
    refreshDayNoteReader();
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      dayNoteReaderAnimation = reader.animate([
        { opacity: 0, transform: 'translateY(-6px) scale(.96)' },
        { opacity: 1, transform: 'translateY(0) scale(1)' },
      ], { duration: 210, easing: 'cubic-bezier(.2,.75,.25,1)' });
    }
    reader.querySelector('.day-note-reader-close').focus({ preventScroll: true });
  }

  function refreshDayNoteReader() {
    const trigger = dayNoteReaderTrigger;
    const cell = trigger?.closest('.note-cell');
    const reader = dayNoteReader;
    if (!cell || !reader || reader.hidden) return;
    setDayNoteReaderExpanded(trigger, true);
    const start = cell.dataset.blockStart || cell.dataset.date;
    const end = cell.dataset.blockEnd || start;
    const rowLabel = noteRowFor(cell.dataset.noteRowId)?.display_name || 'Day details';
    const edit = reader.querySelector('.day-note-reader-edit');
    if (edit) edit.textContent = Number(cell.dataset.noteRowId) ? 'Edit note' : 'Edit day settings';
    const title = end !== start
      ? `${formatDate(start)}–${formatDate(end)} · ${rowLabel}`
      : `${formatDate(start)} · ${rowLabel}`;
    const heading = reader.querySelector('.day-note-reader-title');
    if (heading.textContent !== title) heading.textContent = title;
    gridUpdater.children(reader.querySelector('.day-note-reader-content'),
      [...cell.querySelectorAll('.day-holiday-title, .day-note-text, .rota-calendar-events')].map((item) => item.cloneNode(true)));
    positionDayNoteReader();
  }

  function positionDayNoteReader() {
    const trigger = dayNoteReaderTrigger;
    const reader = dayNoteReader;
    if (!trigger?.isConnected || !reader || reader.hidden) return;
    const rect = trigger.getBoundingClientRect();
    const width = reader.offsetWidth;
    const height = reader.offsetHeight;
    const left = Math.max(8, Math.min(window.innerWidth - width - 8, rect.left + rect.width / 2 - width / 2));
    const below = rect.bottom + 8;
    const top = Math.max(8, Math.min(window.innerHeight - height - 8,
      below + height <= window.innerHeight - 8 ? below : rect.top - height - 8));
    reader.style.left = `${Math.round(left)}px`;
    reader.style.top = `${Math.round(top)}px`;
  }

  function measureRotaContent() {
    rotaContentMeasureFrame = 0;
    hub.updateRotaDayHeaders(app);
    applyNoteRowHeights();
    if (!state.noteRowResizing) hub.updateWrappedGridRows(app.querySelectorAll('.staff-cell[data-staff-row],.shift-cell[data-staff-row]'), {
      minimumHeight: Number.parseFloat(getComputedStyle(app).getPropertyValue(fitMonthActive() ? '--rota-fit-row-height' : '--rota-standard-row-height')) || 63,
      textSelector: '.cell-shift', sizes: wrappedRowSizes,
      topSelector: '.cell-top-flags > *,.cell-note-dot', bottomSelector: '.cell-flags > *',
    });
    ui.grid.querySelectorAll('.note-cell[data-date]').forEach((cell) => {
      const trigger = cell.querySelector('.day-note-expand-trigger');
      if (!trigger) return;
      const content = cell.querySelector('.day-note-content');
      const calendarLinks = cell.querySelector('.rota-calendar-events');
      const hasLinkedEvents = Boolean(calendarLinks?.childElementCount);
      const text = [...(content?.querySelectorAll('.day-note-text,.day-holiday-title') || [])];
      const clipped = Boolean(content && (
        content.scrollHeight > content.clientHeight + 1
        || content.scrollWidth > content.clientWidth + 1
        || calendarLinks && calendarLinks.scrollHeight > calendarLinks.clientHeight + 1
        || text.some((item) => item.scrollHeight > item.clientHeight + 1 || item.scrollWidth > item.clientWidth + 1)
      ));
      // The counted badge stays compact; the shared reader always provides
      // every event title, even when there is no clipped note text.
      const expandable = clipped || hasLinkedEvents;
      trigger.hidden = !expandable;
      cell.classList.toggle('day-note-overflow', clipped);
      if (!expandable && dayNoteReaderTrigger === trigger) closeDayNoteReader();
    });
    const ratio = window.devicePixelRatio || 1;
    const groups = [...ui.grid.querySelectorAll('.cell-top-flags, .cell-flags')];
    const positions = groups.map((group) => {
      const rect = group.getBoundingClientRect();
      const [dx, dy] = group.style.translate.split(' ').map((value) => Number.parseFloat(value) || 0);
      return { group, left: rect.left - dx, top: rect.top - (dy || 0) };
    });
    positions.forEach(({ group, left, top }) => {
      const x = Math.round(left * ratio) / ratio - left;
      const y = Math.round(top * ratio) / ratio - top;
      const translate = `${x.toFixed(3)}px ${y.toFixed(3)}px`;
      if (group.style.translate !== translate) group.style.translate = translate;
    });
  }

  function scheduleRotaContentMeasure() {
    if (rotaContentMeasureFrame) window.cancelAnimationFrame(rotaContentMeasureFrame);
    rotaContentMeasureFrame = window.requestAnimationFrame(measureRotaContent);
  }

  function appendDayNoteRow(fragment, fixedFragment, days, positionChangeDates, rowId = 0) {
    const row = noteRowFor(rowId);
    const label = row?.display_name || 'Day details';
    const noteLabel = create('div', 'note-label note-row-label');
    noteLabel.dataset.liveKey = rowId ? `note-label:${rowId}` : 'note-label';
    noteLabel.dataset.noteRowId = String(rowId);
    noteLabel.setAttribute('role', 'rowheader');
    const canManageRow = canManage && !row?.repeat_only;
    const name = create('span', row && canManageRow ? 'rota-note-row-name' : '', row ? noteRowDisplayName(row) : label);
    if (row && canManageRow) {
      name.dataset.renameNoteRow = String(rowId);
      name.tabIndex = 0;
      name.setAttribute('role', 'button');
      name.setAttribute('aria-label', `Rename ${label}`);
      name.title = 'Double-click or tap to rename · Enter to edit';
    }
    noteLabel.append(name);
    noteLabel.title = label;
    const height = noteRowHeight(rowId);
    const scale = noteRowScale();
    hub.applyRotaNoteRowHeight(noteLabel, height, scale);
    if (canManageRow) {
      const action = create('button', 'rota-note-row-action', rowId ? '×' : '+');
      action.type = 'button';
      action.disabled = state.noteRowsBusy;
      action.setAttribute('aria-label', rowId ? `Remove ${label}` : 'Add day details row');
      action.title = rowId ? `Remove ${label}` : 'Add day details row';
      if (rowId) action.dataset.removeDayNoteRow = String(rowId);
      else action.dataset.addDayNoteRow = '';
      noteLabel.append(action);
    }
    const resize = create('div', 'rota-note-row-resize');
    resize.dataset.resizeNoteRow = String(rowId);
    resize.dataset.noteResizeLabel = label;
    resize.tabIndex = 0;
    resize.setAttribute('role', 'separator');
    resize.setAttribute('aria-orientation', 'horizontal');
    updateNoteResizeGrip(resize);
    resize.setAttribute('aria-valuemin', String(noteRowHeightLimits().min));
    resize.setAttribute('aria-valuemax', String(noteRowHeightLimits().max));
    resize.setAttribute('aria-valuenow', String(height ?? 108));
    resize.setAttribute('aria-disabled', String(state.noteRowsBusy));
    if (canManage) {
      resize.setAttribute('aria-haspopup', 'menu');
      resize.setAttribute('aria-expanded', 'false');
    }
    noteLabel.append(resize);
    (fixedFragment || fragment).append(noteLabel);
    for (let dayIndex = 0; dayIndex < days.length;) {
      const day = days[dayIndex];
      const dayBlock = dayNoteBlockForDate(day.date, rowId);
      const daySettings = dayBlock || daySettingsFor(day.date, rowId);
      const note = dayBlock?.note || daySettings?.note || '';
      const blockEnd = dayBlock ? dayNoteEnd(dayBlock) : day.date;
      let visibleSpan = 1;
      while (
        dayBlock
        && dayIndex + visibleSpan < days.length
        && days[dayIndex + visibleSpan].date <= blockEnd
        && dayNoteBlockForDate(days[dayIndex + visibleSpan].date, rowId)?.shift_date === dayBlock.shift_date
        && (!canManage || !dayRepeatSource(`${rowId}:${days[dayIndex + visibleSpan].date}`))
      ) visibleSpan += 1;
      const spannedDays = days.slice(dayIndex, dayIndex + visibleSpan);
      const holidays = spannedDays
        .map((spannedDay) => ({ day: spannedDay, holiday: holidayFor(spannedDay.date) }))
        .filter((item) => !rowId && item.holiday);
      const changeOffsets = spannedDays
        .map((spannedDay, offset) => ({ offset, changes: positionChangeDates.get(spannedDay.date) || [] }))
        .filter((item) => item.changes.length > 0);
      const blockDayCount = dayBlock
        ? Math.round((new Date(`${blockEnd}T12:00:00`) - new Date(`${dayBlock.shift_date}T12:00:00`)) / 86400000) + 1
        : 1;
      const blockNoteInterruptsPositionRail = blockDayCount > 1 && Boolean(note);
      const settingsDate = dayBlock?.shift_date || day.date;
      const editable = canManage && (!row || daySettings?.repeat_source || day.date.startsWith(row.month_start.slice(0, 7)));
      const noteCell = create('div', `note-cell${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${holidays.length ? ' bank-holiday has-holiday-title' : ''}${note ? ' has-day-note' : ''}${blockDayCount > 1 ? ' day-note-block' : ''}${dayBlock && dayBlock.shift_date !== day.date ? ' day-note-continuation' : ''}${changeOffsets.length && !blockNoteInterruptsPositionRail ? ' position-change-date-column' : ''}${blockNoteInterruptsPositionRail && changeOffsets.length ? ' position-change-rail-interrupted' : ''}${editable ? ' note-button' : ''}`);
      if (visibleSpan > 1) noteCell.style.gridColumn = `span ${visibleSpan}`;
      applyDayColour(noteCell, day.date, rowId && daySettings?.background_color ? daySettings.background_color : dayColourFor(day.date));
      noteCell.dataset.noteRowId = String(rowId);
      hub.applyRotaNoteRowHeight(noteCell, height, scale);
      noteCell.dataset.date = settingsDate;
      noteCell.dataset.liveKey = rowId ? `note:${rowId}:${day.date}` : `note:${day.date}`;
      if (dayBlock) {
        noteCell.dataset.blockStart = dayBlock.shift_date;
        noteCell.dataset.blockEnd = blockEnd;
      }
      if (!rowId && blockDayCount > 1) noteCell.append(create('small', 'day-note-block-label', `${blockDayCount} days`));
      const button = create('button', 'day-note-content');
      button.type = 'button';
      button.tabIndex = editable ? 0 : -1;
      if (holidays.length) {
        const holidayText = holidays.map(({ day: holidayDay, holiday }) => blockDayCount > 1
          ? `${formatDate(holidayDay.date, { day: 'numeric', month: 'short' })}: ${holiday.title}`
          : holiday.title).join(' · ');
        button.append(create('strong', 'day-holiday-title', holidayText));
      }
      if (note) button.append(applyTextFormatting(create('span', 'day-note-text', note), daySettings, 'note_'));
      const holidayDetails = holidays.map(({ holiday }) => holiday.title);
      const linkedEvents = !rowId && hub.events ? spannedDays.flatMap(({date: eventDate}) => (state.data.calendar_events?.[eventDate] || []).map(event => ({event,eventDate}))) : [];
      const details = [...holidayDetails, note, ...new Set(linkedEvents.map(({event})=>event.title))].filter(Boolean).join('. ');
      const rangeLabel = blockDayCount > 1
        ? `${formatDate(dayBlock.shift_date)} through ${formatDate(blockEnd)}`
        : formatDate(day.date);
      button.setAttribute('aria-label', `${label} · ${rangeLabel}${details ? `: ${details}` : ': none'}`);
      button.title = details || `${rangeLabel} · No day details`;
      noteCell.append(button);
      const repeatKey = `${rowId}:${day.date}`;
      if (canManage && dayRepeatSource(repeatKey) && daySettings?.repeat_source !== repeatKey) {
        const editRepeat = create('button', 'day-note-repeat-origin');
        editRepeat.type = 'button';
        editRepeat.dataset.editDayRepeat = day.date;
        editRepeat.title = 'Edit repeat schedule starting here';
        editRepeat.setAttribute('aria-label', editRepeat.title);
        editRepeat.append(hub.icon('repeat'));
        noteCell.append(editRepeat);
      }
      if (linkedEvents.length) {
          noteCell.classList.add('has-calendar-events');
          const links = create('div', 'rota-calendar-events');
          const summaryEvents = [];
          const seen = new Set();
          linkedEvents.forEach(({event,eventDate}) => {
            if (seen.has(event.occurrence_key)) return;
            seen.add(event.occurrence_key);
            summaryEvents.push(event);
            links.append(hub.events.rotaLink(event, eventDate,
              state.data.can_view_event_calendar !== false || state.data.can_view_stripped_event_calendar === true));
          });
          noteCell.append(hub.events.rotaSummary(summaryEvents), links);
      }
      if (details) {
        const expand = create('button', 'day-note-expand-trigger');
        expand.type = 'button';
        expand.hidden = true;
        expand.setAttribute('aria-label', `Read full day details for ${rangeLabel}`);
        expand.title = 'Read full day details';
        expand.setAttribute('aria-controls', 'rota-day-note-reader');
        expand.setAttribute('aria-expanded', 'false');
        noteCell.append(expand);
      }
      if (!blockNoteInterruptsPositionRail) {
        changeOffsets.forEach(({ offset }) => {
          const rail = create('i', 'position-change-rail');
          rail.setAttribute('aria-hidden', 'true');
          if (offset > 0) rail.style.left = `calc(${(offset * 100) / visibleSpan}% - 2px)`;
          noteCell.append(rail);
        });
      }
      fragment.append(noteCell);
      dayIndex += visibleSpan;
    }
  }

  function renderGrid({ live = false, sameGeometry = false } = {}) {
    closeNoteResizeMenu();
    if (!live) closeDayNoteReader();
    const fragment = document.createDocumentFragment();
    const fixedFragment = stickyLayout && ui.fixedGrid ? document.createDocumentFragment() : null;
    const headerFragment = stickyLayout && ui.dayHead ? document.createDocumentFragment() : null;
    const appendFixed = (element) => (fixedFragment || fragment).append(element);
    const appendHeader = (element) => (headerFragment || fragment).append(element);
    const days = visibleDays();
    const members = visibleStaff();
    const positionChangeDates = new Map(days.map((day) => [day.date, positionChangesForDate(day.date)]));
    app.style.setProperty('--day-count', String(days.length));
    app.style.setProperty('--rota-staff-count', String(members.length));

    const staffHead = create('div', 'staff-head');
    staffHead.dataset.liveKey = 'staff-head';
    staffHead.setAttribute('role', 'columnheader');
    staffHead.append(create('span', '', 'TEAM MEMBER'));
    appendFixed(staffHead);

    days.forEach((day) => {
      const holiday = holidayFor(day.date);
      const dayChanges = positionChangeDates.get(day.date) || [];
      const hasDayNote = Boolean(dayNoteBlockForDate(day.date)?.note);
      const header = create('div', `date-head${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${holiday ? ' bank-holiday' : ''}${hasDayNote ? ' has-note' : ''}${dayChanges.length ? ' position-change-date-column' : ''}${canManage ? ' note-button' : ''}`);
      applyDayColour(header, day.date);
      header.dataset.date = day.date;
      header.dataset.liveKey = `header:${day.date}`;
      header.setAttribute('role', 'columnheader');
      header.setAttribute('aria-label', `${formatDate(day.date)}${holiday ? `, ${holiday.title}` : ''}${dayChanges.length ? `, ${dayChanges.length} position change${dayChanges.length === 1 ? '' : 's'}` : ''}`);
      header.append(create('strong', '', String(day.day)), create('span', '', day.weekday));
      const markers = holiday ? create('div', 'day-header-markers') : header;
      if (holiday) markers.append(create('em', 'bank-holiday-badge', 'BH'));
      if (dayChanges.length) {
        appendPositionChangeRail(header);
        const badge = create('em', 'position-change-day-badge', '↔');
        badge.setAttribute('aria-hidden', 'true');
        markers.append(badge);
        header.title = `${dayChanges.length} rota position change${dayChanges.length === 1 ? '' : 's'} on this date`;
      }
      if (holiday) header.append(markers);
      if (canManage) {
        header.tabIndex = 0;
        const details = [holiday?.title, dayChanges.length ? `${dayChanges.length} position change${dayChanges.length === 1 ? '' : 's'}` : '', 'Edit day settings'].filter(Boolean);
        header.title = details.join(' · ');
      } else if (holiday) {
        header.title = [holiday.title, dayChanges.length ? `${dayChanges.length} position change${dayChanges.length === 1 ? '' : 's'}` : ''].filter(Boolean).join(' · ');
      }
      appendHeader(header);
    });

    appendDayNoteRow(fragment, fixedFragment, days, positionChangeDates);
    (state.data.day_note_rows || []).forEach((row) => appendDayNoteRow(fragment, fixedFragment, days, positionChangeDates, row.id));

    members.forEach((member, staffIndex) => {
      const filtered = !matchesFilter(member);
      const staffCell = create('div', `staff-cell${member.is_vacant ? ' vacant-position' : ''}${member.is_temporary ? ' temporary-position' : ''}${filtered ? ' filtered' : ''}`);
      staffCell.dataset.staffRow = String(member.id);
      if (wrappedRowSizes.has(String(member.id))) staffCell.style.setProperty('--rota-row-height', wrappedRowSizes.get(String(member.id)));
      staffCell.dataset.liveKey = `staff:${member.id}`;
      staffCell.setAttribute('role', 'rowheader');
      const avatar = hub.applyAvatar(create('span', 'person-avatar', initials(member)), member);
      const copy = create('span', 'staff-cell-copy');
      const monthChanges = positionChangesInMonth(member);
      const latestChange = monthChanges.at(-1);
      const newOccupant = latestChange
        ? (latestChange.current.is_vacant ? 'Vacant' : latestChange.current.display_name)
        : '';
      const firstAssignment = member.assignments?.[0];
      const startsThisMonth = !member.is_temporary && firstAssignment?.starts_on?.startsWith(`${state.month}-`)
        && firstAssignment.starts_on > `${state.month}-01`;
      copy.append(
        create('strong', '', member.is_vacant ? 'Vacant' : member.display_name),
        create('small', latestChange ? 'staff-position-change-copy' : '', member.is_temporary
          ? temporaryPeriodLabel(member)
          : (latestChange ? `${newOccupant} from ${formatDate(latestChange.date, { day: 'numeric', month: 'short' })}`
            : (startsThisMonth ? `Starts ${formatDate(firstAssignment.starts_on, { day: 'numeric', month: 'short' })}` : member.team_label))),
      );
      if (monthChanges.length) {
        staffCell.classList.add('has-position-change');
        staffCell.title = monthChanges.map(positionChangeSummary).join('\n');
      }
      const handle = create('button', 'drag-handle', '⋮⋮');
      handle.type = 'button';
      handle.tabIndex = -1;
      handle.title = 'Reorder in Team overlay';
      staffCell.append(avatar, copy, handle);
      appendFixed(staffCell);

      days.forEach((day, dayIndex) => {
        const occupant = staffForDate(member, day.date);
        const change = positionChangeForDate(member, day.date);
        const hasPositionChange = (positionChangeDates.get(day.date) || []).length > 0;
        const cell = create('div', `shift-cell${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${holidayFor(day.date) ? ' bank-holiday' : ''}${hasPositionChange ? ' position-change-date-column' : ''}${change ? ' position-change-cell' : ''}${occupant?.is_outside_period ? ' position-outside-period' : ''}${filtered ? ' filtered' : ''}`);
        applyDayColour(cell, day.date);
        cell.dataset.staffRow = String(member.id);
        if (wrappedRowSizes.has(String(member.id))) cell.style.setProperty('--rota-row-height', wrappedRowSizes.get(String(member.id)));
        cell.dataset.liveKey = `shift:${cellKey(member.id, day.date)}`;
        const button = create('button', 'rota-cell-button');
        button.type = 'button';
        button.tabIndex = -1;
        button.dataset.staffId = String(member.id);
        button.dataset.date = day.date;
        button.dataset.staffIndex = String(staffIndex);
        button.dataset.dayIndex = String(dayIndex);
        button.dataset.cellKey = cellKey(member.id, day.date);
        button.setAttribute('role', 'gridcell');
        if (occupant?.is_outside_period) {
          button.disabled = true;
          button.setAttribute('aria-label', `${member.display_name}, ${formatDate(day.date)}: ${member.is_temporary ? 'outside temporary rota period' : 'position not yet active'}`);
        } else {
          fillCellButton(button, entryFor(member.id, day.date), cellNoteFor(member.id, day.date), occupant, day);
        }
        if (hasPositionChange) appendPositionChangeRail(cell);
        cell.append(button);
        renderCellTopFlags(cell, button, day, change);
        fragment.append(cell);
      });
    });

    appendCoverageRow(fragment, 'Days on duty', 'day', 'day-total', fixedFragment);
    appendCoverageRow(fragment, 'Nights on duty', 'night', 'night-total', fixedFragment);
    if (fixedFragment) gridUpdater.children(ui.fixedGrid, fixedFragment.childNodes);
    if (headerFragment) gridUpdater.children(ui.dayHead, headerFragment.childNodes);
    gridUpdater.children(ui.grid, fragment.childNodes);
    const firstCell = ui.grid.querySelector('.rota-cell-button:not(:disabled)');
    if (firstCell && !ui.grid.querySelector('.rota-cell-button[tabindex="0"]')) firstCell.tabIndex = 0;
    if (!live || !sameGeometry) {
      state.selecting = false;
      state.selectionAnchor = null;
      state.selectionFocus = null;
      state.selection = null;
      refreshSelectionClasses();
    }
    if (live && !sameGeometry) delete ui.hoverCard.dataset.contentKey;
    if (dayNoteReaderTrigger && !dayNoteReaderTrigger.isConnected) closeDayNoteReader();
    else if (live) refreshDayNoteReader();
    updateCopyUi();
    renderGridGuidance();
    scheduleRotaContentMeasure();
  }

  function renderGridGuidance() {
    const days = visibleDays();
    const members = visibleStaff();
    if (state.viewMode === 'month') {
      const occupied = members.filter((member) => !managementMember(member)?.is_vacant).length;
      const vacancies = members.length - occupied;
      ui.guidance.textContent = members.length
        ? `${occupied} people${vacancies ? ` · ${vacancies} vacant position${vacancies === 1 ? '' : 's'}` : ''} · ${state.data.days.length} days · ${state.data.counts.total} rota entries`
        : 'Add a team member to start planning this month';
    } else {
      const first = days[0]?.date;
      const last = days.at(-1)?.date;
      ui.guidance.textContent = state.viewMode === 'day'
        ? (first ? formatDate(first, { weekday: 'long', day: 'numeric', month: 'long' }) : '')
        : (first ? `${formatDate(first, { day: 'numeric', month: 'short' })}${last && last !== first ? ` – ${formatDate(last, { day: 'numeric', month: 'short' })}` : ''}` : '');
    }
  }

  function appendCoverageRow(fragment, label, effect, className, fixedFragment = null) {
    const labelCell = create('div', `rota-total-label ${className}`, label);
    (fixedFragment || fragment).append(labelCell);
    visibleDays().forEach((day) => {
      const count = state.data.staff.reduce((total, member) => total + (!vacantOn(member, day.date) && entryEffect(entryFor(member.id, day.date)) === effect ? 1 : 0), 0);
      const hasPositionChange = positionChangesForDate(day.date).length > 0;
      const cell = create('div', `rota-total-cell ${className}${day.weekend ? ' weekend' : ''}${day.today ? ' today' : ''}${holidayFor(day.date) ? ' bank-holiday' : ''}${hasPositionChange ? ' position-change-date-column' : ''}`, String(count));
      cell.dataset.liveKey = `total:${effect}:${day.date}`;
      applyDayColour(cell, day.date);
      cell.dataset.coverageEffect = effect;
      cell.dataset.date = day.date;
      cell.title = `${count} ${label.toLowerCase()} on ${formatDate(day.date)}`;
      if (hasPositionChange) appendPositionChangeRail(cell);
      fragment.append(cell);
    });
  }

  function updateCoverageForDate(date) {
    [['day', 'days on duty'], ['night', 'nights on duty']].forEach(([effect, label]) => {
      const count = state.data.staff.reduce((total, member) => total + (!vacantOn(member, date) && entryEffect(entryFor(member.id, date)) === effect ? 1 : 0), 0);
      const cell = ui.grid.querySelector(`.rota-total-cell[data-coverage-effect="${effect}"][data-date="${date}"]`);
      if (!cell) return;
      if (cell.firstChild?.nodeValue !== String(count)) cell.firstChild.nodeValue = String(count);
      if (positionChangesForDate(date).length && !cell.querySelector('.position-change-rail')) appendPositionChangeRail(cell);
      const title = `${count} ${label} on ${formatDate(date)}`;
      if (cell.title !== title) cell.title = title;
    });
  }

  function fillCellButton(button, entry, cellNote, member, day) {
    button.replaceChildren();
    button.classList.toggle('empty', !entry && !cellNote);
    button.classList.toggle('has-cell-text', Boolean(cellNote));
    button.classList.toggle('has-shift-note', Boolean(entry?.note));
    button.classList.remove('cell-error');
    if (cellNote) {
      const text = applyTextFormatting(create('span', 'cell-text-note', cellNote.content), cellNote);
      button.append(text);
      button.setAttribute('aria-label', `${member?.display_name || 'Rota position'}, ${formatDate(day.date)}: text note, ${cellNote.content}${privateNoteFor(button.dataset.staffId, day.date) ? ', private note available' : ''}`);
      return;
    }
    if (!entry) {
      button.setAttribute('aria-label', `${member?.display_name || 'Rota position'}, ${formatDate(day.date)}: no shift${privateNoteFor(button.dataset.staffId, day.date) ? ', private note available' : ''}`);
      return;
    }
    const shift = create('span', `cell-shift${entry.pending_confirmation ? ' pending' : ''}`, entry.display_code);
    shift.dataset.wrapText = entry.wrap_text === false ? 'off' : 'on';
    shift.style.setProperty('--shift-bg', entry.color);
    shift.style.setProperty('--shift-fg', entry.text_color);
    if (entry.pending_confirmation) {
      const stripe = window.ERCHubRotaColours?.pendingStripeFor?.(entry.color, entry.type_code) || { colour: '#ffffff', opacity: 32 };
      shift.style.setProperty('--shift-stripe-ink', stripe.colour);
      shift.style.setProperty('--shift-stripe-opacity', `${stripe.opacity}%`);
    }
    if (entry.text_size_px) {
      shift.style.setProperty('--shift-font-size', `${entry.text_size_px}px`);
      shift.dataset.rotaSourceFontSize = String(entry.text_size_px);
    }
    button.append(shift);
    const flags = create('span', 'cell-flags');
    if (entry.confirmed) flags.append(create('i', 'cell-flag confirmed-flag', '✓'));
    if (entry.extra_duty) flags.append(create('i', 'cell-flag', 'E'));
    if (entry.shift_swap) flags.append(create('i', 'cell-flag', 'SS'));
    if (entry.pattern_changed) flags.append(create('i', 'cell-flag', 'CS'));
    if (entry.pending_confirmation) flags.append(create('i', 'cell-flag', '?'));
    if (flags.childElementCount) button.append(flags);
    const details = [entry.type_name];
    if (entry.confirmed) details.push('confirmed');
    if (entry.note) details.push(entry.note);
    if (privateNoteFor(button.dataset.staffId, day.date)) details.push('private note available');
    button.setAttribute('aria-label', `${member?.display_name || 'Rota position'}, ${formatDate(day.date)}: ${entry.display_code}, ${details.join(', ')}`);
  }

  function renderCellTopFlags(cell, button, day, suppliedChange = undefined) {
    if (!cell) return;
    cell.querySelector('.cell-top-flags')?.remove();
    cell.querySelector(':scope > .cell-note-dot')?.remove();
    const flags = create('span', 'cell-top-flags');
    flags.setAttribute('aria-hidden', 'true');
    const stableMember = staffFor(button.dataset.staffId);
    const change = suppliedChange === undefined
      ? positionChangeForDate(stableMember, day.date)
      : suppliedChange;
    const firstAssignment = stableMember?.assignments?.[0];
    const positionStartsToday = !stableMember?.is_temporary
      && firstAssignment?.starts_on === day.date && day.date > `${state.month}-01`;

    cell.classList.toggle('position-change-cell', Boolean(change));
    if (button.classList.contains('has-shift-note')) {
      cell.append(create('i', 'cell-note-dot'));
    }
    if (change) {
      const kind = positionChangeKind(change);
      const marker = create('span', `position-change-marker ${kind}`, kind === 'out' ? 'OUT' : (kind === 'in' ? 'IN' : 'MOVE'));
      const summary = positionChangeSummary(change);
      flags.append(marker);
      button.dataset.positionChange = summary;
      button.setAttribute('aria-label', `${button.getAttribute('aria-label')}. Position change: ${summary}`);
      cell.title = summary;
    } else if (positionStartsToday) {
      const summary = `New rota position starts ${formatDate(day.date)}`;
      flags.append(create('span', 'position-change-marker in', 'NEW'));
      button.setAttribute('aria-label', `${button.getAttribute('aria-label')}. ${summary}`);
      cell.title = summary;
    } else {
      delete button.dataset.positionChange;
      cell.removeAttribute('title');
    }

    if (privateNoteFor(button.dataset.staffId, day.date)) {
      flags.append(create('i', 'cell-private-note-badge', 'P'));
    }
    if (flags.childElementCount) cell.append(flags);
  }

  function renderCell(key) {
    const button = ui.grid.querySelector(`[data-cell-key="${escapeSelector(key)}"]`);
    if (!button) return;
    const member = staffForDate(button.dataset.staffId, button.dataset.date);
    const day = (state.data.calendar_days || state.data.days).find((item) => item.date === button.dataset.date);
    if (!day) return;
    const cell = button.closest('.shift-cell');
    const freshCell = cell.cloneNode(false);
    const freshButton = button.cloneNode(false);
    freshButton.className = 'rota-cell-button';
    freshButton.tabIndex = -1;
    freshButton.removeAttribute('aria-selected');
    fillCellButton(freshButton, state.data.entries[key] || null, state.data.cell_notes?.[key] || null, member, day);
    freshCell.append(freshButton);
    if (cell.querySelector(':scope > .position-change-rail')) appendPositionChangeRail(freshCell);
    renderCellTopFlags(freshCell, freshButton, day);
    button.classList.remove('cell-error');
    gridUpdater.patch(cell, freshCell);
    if (fitMonthActive()) scaleCustomRotaText(Number(app.style.getPropertyValue('--rota-fit-scale')) || 1);
    hub.siteEditor?.refreshText(cell);
    updateCoverageForDate(button.dataset.date);
    scheduleRotaContentMeasure();
  }

  function applyCellResult(key, cell) {
    state.data.cell_notes ||= {};
    delete state.data.entries[key];
    delete state.data.cell_notes[key];
    if (!cell || cell.deleted || cell.kind === 'clear') return;
    if (cell.kind === 'text') state.data.cell_notes[key] = cell;
    else state.data.entries[key] = cell;
  }

  function initials(person) {
    if (person && typeof person === 'object' && person.initials) return String(person.initials).slice(0, 6).toUpperCase();
    const name = typeof person === 'object' ? person.display_name : person;
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    return (parts.length > 1 ? `${parts[0][0]}${parts.at(-1)[0]}` : String(name || '').slice(0, 2)).toUpperCase();
  }

  function matchesFilter(member) {
    if (!state.filter) return true;
    const history = (member.assignments || []).map((assignment) => `${assignment.display_name} ${assignment.team_label}`).join(' ');
    return `${member.display_name} ${member.team_label} ${history}`.toLowerCase().includes(state.filter);
  }

  function applyFilter() {
    if (!state.data) return;
    state.data.staff.forEach((member) => {
      const hidden = !matchesFilter(member);
      ui.grid.querySelectorAll(`[data-staff-row="${member.id}"]`).forEach((cell) => cell.classList.toggle('filtered', hidden));
      ui.fixedGrid?.querySelectorAll(`[data-staff-row="${member.id}"]`).forEach((cell) => cell.classList.toggle('filtered', hidden));
    });
  }

  function setEditing(editing) {
    state.editing = canEdit && Boolean(editing);
    if (!state.editing) {
      state.selectionMode = false;
      state.selecting = false;
      app.classList.remove('selection-mode');
    }
    app.classList.toggle('editing', state.editing);
    ui.editConsole.hidden = !state.editing;
    if (ui.toggleEdit) {
      ui.toggleEdit.classList.toggle('primary', !state.editing);
      ui.toggleEdit.classList.toggle('dark', state.editing);
      ui.toggleEdit.innerHTML = state.editing ? '<span>●</span> Editing' : '<span>✦</span> Edit Rota';
    }
    renderPalette();
    updateCopyUi();
    updateHistoryUi();
  }

  function updateCopyUi() {
    const clipboard = state.copiedRange;
    const selection = state.selection;
    const message = clipboard
      ? `Copied ${clipboard.height === 1 && clipboard.width === 1 ? snapshotLabel(clipboard.cells[0][0]) : `${clipboard.height} × ${clipboard.width} cells`} from ${state.copiedFrom}. Select a destination and paste.`
      : selection
        ? `${selection.keys.length} cell${selection.keys.length === 1 ? '' : 's'} selected${selection.keys.length > 1 ? ` (${selection.staffIndexes.length} × ${selection.dayIndexes.length})` : ''}. Ctrl+C to copy.`
        : 'Shift-click two corners or use Select to choose a block for copying.';
    if (ui.copyStatus) ui.copyStatus.textContent = message;
    const entryStatus = app.querySelector('[data-entry-copy-status]');
    if (entryStatus) entryStatus.textContent = clipboard
      ? `Ready to paste: ${clipboard.height === 1 && clipboard.width === 1 ? snapshotLabel(clipboard.cells[0][0]) : `${clipboard.height} × ${clipboard.width} cells`}`
      : 'Nothing copied yet';
    const pasteButton = app.querySelector('[data-paste-entry]');
    if (pasteButton) pasteButton.disabled = !clipboard;
    const contextPaste = app.querySelector('[data-context-paste]');
    if (contextPaste) contextPaste.disabled = !clipboard;
    updateSelectionUi();
  }

  function snapshotCell(entry, includeHistoryDetails = false) {
    if (!entry || entry.deleted || entry.kind === 'clear') return null;
    if (entry.kind === 'text' || (!entry.type_code && entry.content !== undefined)) {
      const fontSize = entry.font_size_px === null || entry.font_size_px === undefined || entry.font_size_px === ''
        ? null
        : Number(entry.font_size_px);
      return {
        kind: 'text',
        text: String(entry.text ?? entry.content ?? ''),
        text_color: String(entry.text_color || ''),
        font_size_px: fontSize,
        is_bold: Boolean(entry.is_bold),
        is_italic: Boolean(entry.is_italic),
        is_underline: Boolean(entry.is_underline),
        text_align: ['left', 'center', 'right'].includes(entry.text_align) ? entry.text_align : 'center',
      };
    }
    if (!entry.type_code) return null;
    return {
      kind: 'shift',
      type_code: String(entry.type_code),
      display_code: String(entry.display_code || entry.type_code),
      text_size_px: entry.text_size_px === null || entry.text_size_px === undefined || entry.text_size_px === '' ? null : Number(entry.text_size_px),
      wrap_text: entry.wrap_text !== false,
      work_start_time: entry.work_start_time ?? null,
      work_end_time: entry.work_end_time ?? null,
      work_shift_type: entry.work_shift_type ?? null,
      note: String(entry.note || ''),
      confirmed: Boolean(entry.confirmed),
      extra_duty: Boolean(entry.extra_duty),
      shift_swap: Boolean(entry.shift_swap),
      pattern_changed: Boolean(entry.pattern_changed),
      pending_confirmation: Boolean(entry.pending_confirmation),
      sick_leave_counted: Boolean(entry.sick_leave_counted),
      ...(includeHistoryDetails ? {
        swap_link_id: Number(entry.swap_link?.id ?? entry.swap_link_id) || null,
        do_link_id: Number(entry.do_link?.id ?? entry.do_link_id) || null,
        leave_count_state: entry.leave_count_state ?? null,
      } : {}),
    };
  }

  function snapshotsEqual(first, second, includeHistoryDetails = false) {
    return JSON.stringify(snapshotCell(first, includeHistoryDetails)) === JSON.stringify(snapshotCell(second, includeHistoryDetails));
  }

  function snapshotLabel(cell) {
    const snapshot = snapshotCell(cell);
    if (!snapshot) return 'empty cell';
    return snapshot.kind === 'text' ? `text: ${snapshot.text}` : snapshot.display_code;
  }

  function cellCoordinates(button) {
    if (!button) return null;
    const staffIndex = Number(button.dataset.staffIndex);
    const dayIndex = Number(button.dataset.dayIndex);
    if (!Number.isInteger(staffIndex) || !Number.isInteger(dayIndex)) return null;
    return { staffIndex, dayIndex, key: button.dataset.cellKey };
  }

  function cellButtonAt(staffIndex, dayIndex) {
    return ui.grid.querySelector(`.rota-cell-button[data-staff-index="${staffIndex}"][data-day-index="${dayIndex}"]`);
  }

  function selectableStaffIndexes() {
    return visibleStaff()
      ?.map((member, index) => ({ member, index }))
      .filter(({ member }) => matchesFilter(member))
      .map(({ index }) => index) || [];
  }

  function valuesBetween(values, first, last) {
    const firstPosition = values.indexOf(first);
    const lastPosition = values.indexOf(last);
    if (firstPosition < 0 || lastPosition < 0) return [];
    return values.slice(Math.min(firstPosition, lastPosition), Math.max(firstPosition, lastPosition) + 1);
  }

  function buildSelection(anchor, focus) {
    if (!anchor || !focus) return null;
    const staffIndexes = valuesBetween(selectableStaffIndexes(), anchor.staffIndex, focus.staffIndex);
    if (staffIndexes.length === 0) return null;
    const firstDay = Math.min(anchor.dayIndex, focus.dayIndex);
    const lastDay = Math.max(anchor.dayIndex, focus.dayIndex);
    const dayIndexes = Array.from({ length: lastDay - firstDay + 1 }, (_, index) => firstDay + index)
      .filter((index) => index >= 0 && index < visibleDays().length);
    if (dayIndexes.length === 0) return null;
    if (staffIndexes.some((staffIndex) => dayIndexes.some((dayIndex) => cellButtonAt(staffIndex, dayIndex)?.disabled))) return null;
    const keys = [];
    staffIndexes.forEach((staffIndex) => dayIndexes.forEach((dayIndex) => {
      const button = cellButtonAt(staffIndex, dayIndex);
      if (button) keys.push(button.dataset.cellKey);
    }));
    return { anchor, focus, staffIndexes, dayIndexes, keys };
  }

  function selectionContains(button) {
    return Boolean(button && state.selection?.keys.includes(button.dataset.cellKey));
  }

  function refreshSelectionClasses() {
    const buttons = [...ui.grid.querySelectorAll('.rota-cell-button')];
    buttons.forEach((button) => {
      button.classList.remove('is-selected', 'selection-top', 'selection-right', 'selection-bottom', 'selection-left', 'is-copy-source');
      button.setAttribute('aria-selected', 'false');
      if (state.copySourceKeys.has(button.dataset.cellKey)) button.classList.add('is-copy-source');
    });
    const selection = state.selection;
    if (!selection) return;
    const top = selection.staffIndexes[0];
    const bottom = selection.staffIndexes.at(-1);
    const left = selection.dayIndexes[0];
    const right = selection.dayIndexes.at(-1);
    selection.staffIndexes.forEach((staffIndex) => selection.dayIndexes.forEach((dayIndex) => {
      const button = cellButtonAt(staffIndex, dayIndex);
      if (!button) return;
      button.classList.add('is-selected');
      button.classList.toggle('selection-top', staffIndex === top);
      button.classList.toggle('selection-right', dayIndex === right);
      button.classList.toggle('selection-bottom', staffIndex === bottom);
      button.classList.toggle('selection-left', dayIndex === left);
      button.setAttribute('aria-selected', 'true');
    }));
  }

  function updateSelectionUi() {
    const count = state.selection?.keys.length || 0;
    const clipboardReady = Boolean(state.copiedRange);
    if (ui.selectButton) {
      ui.selectButton.classList.toggle('selected', state.selectionMode);
      ui.selectButton.setAttribute('aria-pressed', state.selectionMode ? 'true' : 'false');
      ui.selectButton.title = state.selectionMode ? 'Return to paint mode' : 'Select cells without painting';
    }
    if (ui.selectionCount) {
      ui.selectionCount.textContent = count === 0
        ? 'No cells selected'
        : `${count} cell${count === 1 ? '' : 's'}${count > 1 ? ` · ${state.selection.staffIndexes.length} × ${state.selection.dayIndexes.length}` : ''}`;
    }
    if (ui.copySelectionButton) ui.copySelectionButton.disabled = !state.editing || count === 0 || state.historyBusy;
    if (ui.pasteSelectionButton) ui.pasteSelectionButton.disabled = !state.editing || !clipboardReady || count === 0 || state.historyBusy;
  }

  function applySelection(anchor, focus = anchor) {
    const selection = buildSelection(anchor, focus);
    if (!selection) return false;
    state.selectionAnchor = anchor;
    state.selectionFocus = focus;
    state.selection = selection;
    refreshSelectionClasses();
    updateCopyUi();
    return true;
  }

  function selectSingle(button) {
    if (button?.disabled) return false;
    const coordinates = cellCoordinates(button);
    if (!coordinates) return false;
    state.selectionAwaitingDestination = false;
    return applySelection(coordinates, coordinates);
  }

  function extendSelection(button) {
    if (button?.disabled) return false;
    const coordinates = cellCoordinates(button);
    if (!coordinates) return false;
    const anchor = state.selectionAnchor || coordinates;
    state.selectionAwaitingDestination = false;
    return applySelection(anchor, coordinates);
  }

  function clearSelection({ keepClipboard = true } = {}) {
    state.selecting = false;
    state.selectionAnchor = null;
    state.selectionFocus = null;
    state.selection = null;
    state.selectionAwaitingDestination = false;
    if (!keepClipboard) {
      state.copiedEntry = null;
      state.copiedRange = null;
      state.copiedFrom = '';
      state.copySourceKeys.clear();
    }
    refreshSelectionClasses();
    updateCopyUi();
  }

  function setSelectionMode(enabled) {
    state.selectionMode = canEdit && state.editing && Boolean(enabled);
    state.selecting = false;
    app.classList.toggle('selection-mode', state.selectionMode);
    if (state.selectionMode && !state.selection) {
      const focused = document.activeElement?.closest?.('.rota-cell-button');
      if (focused) selectSingle(focused);
    }
    updateCopyUi();
  }

  function historyDescription(action) {
    if (!action) return '';
    const changes = action.changes || [action];
    if (changes.length > 1) return `${changes.length} rota cells`;
    const change = changes[0];
    const person = staffForDate(change.staffId, change.date)?.display_name || 'Team member';
    const before = snapshotLabel(change.before);
    const after = snapshotLabel(change.after);
    return `${person}, ${formatDate(change.date, { day: 'numeric', month: 'short' })}: ${before} → ${after}`;
  }

  function updateHistoryUi() {
    const unavailable = !state.editing || state.historyBusy || state.saving.size > 0;
    const undoAction = state.undoStack.at(-1) || null;
    const redoAction = state.redoStack.at(-1) || null;
    if (ui.undoButton) {
      ui.undoButton.disabled = unavailable || !undoAction;
      ui.undoButton.title = undoAction ? `Undo ${historyDescription(undoAction)} (Ctrl+Z)` : 'Nothing to undo (Ctrl+Z)';
      ui.undoButton.setAttribute('aria-label', undoAction ? `Undo ${historyDescription(undoAction)}` : 'Nothing to undo');
    }
    if (ui.redoButton) {
      ui.redoButton.disabled = unavailable || !redoAction;
      ui.redoButton.title = redoAction ? `Redo ${historyDescription(redoAction)} (Ctrl+Shift+Z)` : 'Nothing to redo (Ctrl+Shift+Z)';
      ui.redoButton.setAttribute('aria-label', redoAction ? `Redo ${historyDescription(redoAction)}` : 'Nothing to redo');
    }
  }

  function clearHistory() {
    state.undoStack = [];
    state.redoStack = [];
    updateHistoryUi();
  }

  function recordHistory({ key, staffId, date, before, after }) {
    const previous = snapshotCell(before, true);
    const next = snapshotCell(after, true);
    if (snapshotsEqual(previous, next, true)) return;
    state.undoStack.push({ key, staffId: Number(staffId), date, before: previous, after: next });
    if (state.undoStack.length > HISTORY_LIMIT) state.undoStack.shift();
    state.redoStack = [];
    updateHistoryUi();
  }

  function recordHistoryBatch(changes) {
    const recorded = changes.map((change) => ({
      key: change.key,
      staffId: Number(change.staffId),
      date: change.date,
      before: snapshotCell(change.before, true),
      after: snapshotCell(change.after, true),
    })).filter((change) => !snapshotsEqual(change.before, change.after, true));
    if (recorded.length === 0) return;
    if (recorded.length === 1) {
      recordHistory(recorded[0]);
      return;
    }
    state.undoStack.push({ changes: recorded });
    if (state.undoStack.length > HISTORY_LIMIT) state.undoStack.shift();
    state.redoStack = [];
    updateHistoryUi();
  }

  function historyPayload(action, entry, expected) {
    if (!entry) return { staff_id: action.staffId, date: action.date, kind: 'clear' };
    const { swap_link_id: targetId, do_link_id: doTargetId, leave_count_state: leaveState, ...snapshot } = entry;
    const previousId = expected?.swap_link_id ?? null;
    const previousDoId = expected?.do_link_id ?? null;
    const leaveChoiceChanged = entry.kind === 'shift' && leaveState !== 'request'
      && isCountedLeave(leaveState) !== isCountedLeave(expected?.leave_count_state);
    return {
      ...snapshot, staff_id: action.staffId, date: action.date,
      ...(entry.kind === 'shift' && targetId !== previousId ? { swap_link_id: targetId, previous_swap_link_id: previousId } : {}),
      ...(entry.kind === 'shift' && doTargetId !== previousDoId ? { do_link_id: doTargetId, previous_do_link_id: previousDoId } : {}),
      ...(leaveChoiceChanged ? { leave_counted: isCountedLeave(leaveState) } : {}),
    };
  }

  async function performHistory(direction) {
    if (!canEdit || !state.editing || state.historyBusy) return false;
    if (state.saving.size > 0) {
      hub.toast('Finishing your edit', 'Undo and redo will be ready as soon as the current change is saved.', 'error', 3500);
      return false;
    }

    const undoing = direction === 'undo';
    const source = undoing ? state.undoStack : state.redoStack;
    const destination = undoing ? state.redoStack : state.undoStack;
    const action = source.at(-1);
    if (!action) {
      hub.toast(undoing ? 'Nothing to undo' : 'Nothing to redo', 'There are no saved rota changes in that direction.');
      return false;
    }

    const changes = action.changes || [action];
    const conflict = changes.some((change) => {
      const expected = undoing ? change.after : change.before;
      const current = state.data.cell_notes?.[change.key] || state.data.entries[change.key] || null;
      return !snapshotsEqual(current, expected, true);
    });
    if (conflict) {
      clearHistory();
      hub.toast(
        undoing ? 'This change cannot be undone' : 'This change cannot be redone',
        'One of those cells changed after your edit, so its local history was reset to protect the live rota.',
        'error',
        5500,
      );
      return false;
    }

    state.historyBusy = true;
    const versions = new Map();
    changes.forEach((change) => {
      const version = (state.saving.get(change.key) || 0) + 1;
      versions.set(change.key, version);
      state.saving.set(change.key, version);
      ui.grid.querySelector(`[data-cell-key="${escapeSelector(change.key)}"]`)?.classList.add('cell-saving');
    });
    updateHistoryUi();
    try {
      const payloads = changes.map((change) => historyPayload(change,
        undoing ? change.before : change.after, undoing ? change.after : change.before));
      const response = changes.length === 1
        ? await hub.api('/api/rota/cell', { method: 'POST', body: payloads[0] })
        : await hub.api('/api/rota/cells/batch', { method: 'POST', body: { cells: payloads } });
      const savedCells = changes.length === 1 ? [response.cell] : response.cells;
      if (!Array.isArray(savedCells) || savedCells.length !== changes.length) throw new Error('The rota returned an incomplete update.');
      if (changes.some((change) => state.saving.get(change.key) !== versions.get(change.key))) return false;
      changes.forEach((change, index) => {
        applyCellResult(change.key, savedCells[index]);
      });
      source.pop();
      destination.push(action);
      if (destination.length > HISTORY_LIMIT) destination.shift();
      changes.forEach((change) => renderCell(change.key));
      recalculateCounts();
      hub.toast(
        undoing ? (changes.length > 1 ? 'Paste undone' : 'Change undone') : (changes.length > 1 ? 'Paste restored' : 'Change restored'),
        changes.length > 1
          ? `${changes.length} rota cells updated together.`
          : `${staffForDate(changes[0].staffId, changes[0].date)?.display_name || 'Team member'} · ${formatDate(changes[0].date)} · ${snapshotLabel(undoing ? changes[0].before : changes[0].after)}`,
      );
      return true;
    } catch (error) {
      hub.toast(undoing ? 'Could not undo the change' : 'Could not redo the change', error.message, 'error', 5000);
      return false;
    } finally {
      changes.forEach((change) => {
        if (state.saving.get(change.key) === versions.get(change.key)) state.saving.delete(change.key);
        ui.grid.querySelector(`[data-cell-key="${escapeSelector(change.key)}"]`)?.classList.remove('cell-saving');
      });
      state.historyBusy = false;
      updateHistoryUi();
      updateSelectionUi();
    }
  }

  function copyCell(button, { forceSingle = false } = {}) {
    if (!canEdit || !button || button.disabled) return false;
    if (forceSingle || !selectionContains(button)) selectSingle(button);
    const selection = state.selection;
    if (!selection) return false;
    const cells = selection.staffIndexes.map((staffIndex) => selection.dayIndexes.map((dayIndex) => {
      const source = cellButtonAt(staffIndex, dayIndex);
      return source ? snapshotCell(cellContentFor(source.dataset.staffId, source.dataset.date)) : null;
    }));
    if (selection.keys.length === 1 && !cells[0][0]) {
      hub.toast('Nothing to copy', 'Choose a cell that contains a shift or text note.', 'error', 3500);
      return false;
    }
    state.copiedRange = {
      height: selection.staffIndexes.length,
      width: selection.dayIndexes.length,
      cells,
    };
    state.copiedEntry = selection.keys.length === 1 ? cells[0][0] : null;
    state.copySourceKeys = new Set(selection.keys);
    const first = cellButtonAt(selection.staffIndexes[0], selection.dayIndexes[0]);
    const last = cellButtonAt(selection.staffIndexes.at(-1), selection.dayIndexes.at(-1));
    state.copiedFrom = selection.keys.length === 1
      ? `${staffForDate(first.dataset.staffId, first.dataset.date)?.display_name || 'Rota position'} · ${formatDate(first.dataset.date, { day: 'numeric', month: 'short' })}`
      : `${staffForDate(first.dataset.staffId, first.dataset.date)?.display_name || 'Rota position'} to ${staffForDate(last.dataset.staffId, last.dataset.date)?.display_name || 'Rota position'}, ${formatDate(first.dataset.date, { day: 'numeric', month: 'short' })} to ${formatDate(last.dataset.date, { day: 'numeric', month: 'short' })}`;
    if (state.editing) setSelectionMode(true);
    state.selectionAwaitingDestination = state.editing;
    refreshSelectionClasses();
    updateCopyUi();
    hub.toast(
      selection.keys.length === 1 ? 'Cell copied' : `${selection.keys.length} cells copied`,
      selection.keys.length === 1
        ? `${snapshotLabel(cells[0][0])} · Paste it into any rota cell.`
        : `${selection.staffIndexes.length} rows × ${selection.dayIndexes.length} days · Empty cells are included.`,
    );
    return true;
  }

  async function pasteCell(button) {
    if (!canEdit || !button || button.disabled || state.historyBusy) return false;
    const clipboard = state.copiedRange;
    if (!clipboard) {
      hub.toast('Nothing copied yet', 'Copy one or more rota cells first, then choose a destination.', 'error', 4000);
      return false;
    }
    if (!state.editing) setEditing(true);
    if (!selectionContains(button)) selectSingle(button);
    const selection = state.selection;
    if (!selection) return false;

    let staffIndexes = selection.staffIndexes;
    let dayIndexes = selection.dayIndexes;
    if (selection.keys.length === 1) {
      const anchor = cellCoordinates(button);
      const availableStaff = selectableStaffIndexes();
      const staffPosition = availableStaff.indexOf(anchor.staffIndex);
      staffIndexes = availableStaff.slice(staffPosition, staffPosition + clipboard.height);
      dayIndexes = Array.from({ length: clipboard.width }, (_, index) => anchor.dayIndex + index)
        .filter((index) => index < visibleDays().length);
      if (staffIndexes.length !== clipboard.height || dayIndexes.length !== clipboard.width) {
        hub.toast('The copied block will not fit here', 'Choose a destination with enough rows and dates to the right.', 'error', 5000);
        return false;
      }
    } else if (staffIndexes.length % clipboard.height !== 0 || dayIndexes.length % clipboard.width !== 0) {
      hub.toast(
        'Selection does not match the copied block',
        `Select a ${clipboard.height} × ${clipboard.width} block, or an exact multiple of it.`,
        'error',
        5000,
      );
      return false;
    }

    if (staffIndexes.some((staffIndex) => dayIndexes.some((dayIndex) => cellButtonAt(staffIndex, dayIndex)?.disabled))) {
      hub.toast('Outside temporary period', 'Choose dates when every selected temporary team member is on the rota.', 'error', 5000);
      return false;
    }

    const changes = [];
    staffIndexes.forEach((staffIndex, rowIndex) => dayIndexes.forEach((dayIndex, columnIndex) => {
      const destination = cellButtonAt(staffIndex, dayIndex);
      if (!destination) return;
      const key = destination.dataset.cellKey;
      const before = state.data.cell_notes?.[key] || state.data.entries[key] || null;
      const after = snapshotCell(clipboard.cells[rowIndex % clipboard.height][columnIndex % clipboard.width]);
      if (snapshotsEqual(before, after)) return;
      changes.push({
        key,
        staffId: Number(destination.dataset.staffId),
        date: destination.dataset.date,
        before,
        after,
        payload: after
          ? { ...after, staff_id: Number(destination.dataset.staffId), date: destination.dataset.date }
          : { staff_id: Number(destination.dataset.staffId), date: destination.dataset.date, kind: 'clear' },
      });
    }));

    const firstDestination = cellButtonAt(staffIndexes[0], dayIndexes[0]);
    const lastDestination = cellButtonAt(staffIndexes.at(-1), dayIndexes.at(-1));
    if (firstDestination && lastDestination) applySelection(cellCoordinates(firstDestination), cellCoordinates(lastDestination));
    state.selectionAwaitingDestination = false;
    if (changes.length === 0) {
      hub.toast('Nothing changed', 'The selected cells already match the copied block.');
      return true;
    }

    state.historyBusy = true;
    const versions = new Map();
    changes.forEach((change) => {
      const version = (state.saving.get(change.key) || 0) + 1;
      versions.set(change.key, version);
      state.saving.set(change.key, version);
      ui.grid.querySelector(`[data-cell-key="${escapeSelector(change.key)}"]`)?.classList.add('cell-saving');
    });
    updateHistoryUi();
    updateSelectionUi();
    try {
      const response = await hub.api('/api/rota/cells/batch', {
        method: 'POST',
        body: { cells: changes.map((change) => change.payload) },
      });
      if (!Array.isArray(response.cells) || response.cells.length !== changes.length) throw new Error('The rota returned an incomplete paste.');
      if (changes.some((change) => state.saving.get(change.key) !== versions.get(change.key))) return false;
      changes.forEach((change, index) => {
        const saved = response.cells[index];
        applyCellResult(change.key, saved);
        change.after = saved.deleted ? null : saved;
        renderCell(change.key);
      });
      recordHistoryBatch(changes);
      recalculateCounts();
      refreshSelectionClasses();
      hub.toast(
        changes.length === 1 ? 'Cell pasted' : `${changes.length} cells pasted`,
        changes.length === 1
          ? `${staffForDate(changes[0].staffId, changes[0].date)?.display_name || 'Rota position'} · ${formatDate(changes[0].date)}`
          : 'The complete block was saved as one undoable change.',
      );
      return true;
    } catch (error) {
      hub.toast('Cells were not pasted', error.message, 'error', 5000);
      return false;
    } finally {
      changes.forEach((change) => {
        if (state.saving.get(change.key) === versions.get(change.key)) state.saving.delete(change.key);
        ui.grid.querySelector(`[data-cell-key="${escapeSelector(change.key)}"]`)?.classList.remove('cell-saving');
      });
      state.historyBusy = false;
      updateHistoryUi();
      updateSelectionUi();
    }
  }

  async function paintCell(button, code = state.paintCode) {
    if (!canEdit || !state.editing || !button || button.disabled || state.historyBusy) return;
    const key = button.dataset.cellKey;
    const current = state.data.entries[key] || null;
    const currentCellNote = state.data.cell_notes?.[key] || null;
    if (!currentCellNote && (current?.type_code || '') === code && (!current || current.display_code === quickDisplayCode(code, current))) return;
    if (!current && !currentCellNote && !code) return;
    const previous = currentCellNote ? { ...currentCellNote } : (current ? { ...current } : null);
    const type = typeFor(code);
    state.data.cell_notes ||= {};
    delete state.data.cell_notes[key];
    if (code) {
      const next = {
        ...(current || {}),
        id: current?.id || 0,
        staff_id: Number(button.dataset.staffId),
        shift_date: button.dataset.date,
        type_code: type.code,
        type_name: type.name,
        rota_effect: type.rota_effect,
        color: type.color,
        text_color: type.text_color,
        display_code: quickDisplayCode(type.code, current),
        text_size_px: current?.text_size_px ?? null,
        wrap_text: current?.wrap_text !== false,
        note: current?.note || '',
        confirmed: current?.confirmed || false,
        extra_duty: current?.extra_duty || false,
        shift_swap: current?.shift_swap || false,
        pattern_changed: current?.pattern_changed || false,
        pending_confirmation: current?.pending_confirmation || false,
      };
      state.data.entries[key] = next;
    } else {
      delete state.data.entries[key];
    }
    renderCell(key);
    button.classList.add('cell-saving');
    const version = (state.saving.get(key) || 0) + 1;
    state.saving.set(key, version);
    updateHistoryUi();
    try {
      const payload = code ? {
        staff_id: Number(button.dataset.staffId),
        date: button.dataset.date,
        type_code: code,
        display_code: state.data.entries[key].display_code,
        text_size_px: state.data.entries[key].text_size_px,
        wrap_text: state.data.entries[key].wrap_text !== false,
        note: state.data.entries[key].note,
        confirmed: state.data.entries[key].confirmed,
        extra_duty: state.data.entries[key].extra_duty,
        shift_swap: state.data.entries[key].shift_swap,
        pattern_changed: state.data.entries[key].pattern_changed,
        pending_confirmation: state.data.entries[key].pending_confirmation,
      } : { staff_id: Number(button.dataset.staffId), date: button.dataset.date, type_code: '' };
      const response = await hub.api('/api/rota/entry', { method: 'POST', body: payload });
      if (state.saving.get(key) !== version) return;
      applyCellResult(key, response.entry.deleted ? response.entry : { kind: 'shift', ...response.entry });
      state.saving.delete(key);
      recordHistory({ key, staffId: payload.staff_id, date: payload.date, before: previous, after: response.entry.deleted ? null : { kind: 'shift', ...response.entry } });
      renderCell(key);
      recalculateCounts();
    } catch (error) {
      if (state.saving.get(key) !== version) return;
      delete state.data.entries[key];
      delete state.data.cell_notes[key];
      if (previous?.kind === 'text') state.data.cell_notes[key] = previous;
      else if (previous) state.data.entries[key] = previous;
      state.saving.delete(key);
      renderCell(key);
      const restored = ui.grid.querySelector(`[data-cell-key="${escapeSelector(key)}"]`);
      restored?.classList.add('cell-error');
      hub.toast('Rota cell was not saved', error.message, 'error', 5000);
    } finally {
      ui.grid.querySelector(`[data-cell-key="${escapeSelector(key)}"]`)?.classList.remove('cell-saving');
      updateHistoryUi();
    }
  }

  function quickDisplayCode(baseCode, entry) {
    const displayBase = typeDisplayCode(baseCode);
    if (!entry) return displayBase;
    if (entry.shift_swap) return `${displayBase}/SS`.slice(0, 12);
    if (entry.pattern_changed) return `${displayBase}/CS`.slice(0, 12);
    if (entry.extra_duty) return `${displayBase}/E`.slice(0, 12);
    if (entry.pending_confirmation) return `${displayBase}/?`.slice(0, 12);
    return displayBase;
  }

  function recalculateCounts() {
    const vacantStaffIds = new Set(state.data.staff.filter((member) => managementMember(member)?.is_vacant).map((member) => member.id));
    const counts = { D: 0, N: 0, L: 0, XX: vacantStaffIds.size, total: 0 };
    Object.entries(state.data.entries).forEach(([key, entry]) => {
      const date = entry.shift_date || key.slice(key.indexOf(':') + 1);
      if (!date.startsWith(`${state.month}-`)) return;
      if (vacantOn(staffFor(entry.staff_id), date) || entryEffect(entry) === 'vacancy') return;
      counts.total += 1;
      const countKey = { day: 'D', night: 'N', leave: 'L' }[entryEffect(entry)];
      if (countKey) counts[countKey] += 1;
    });
    state.data.counts = { ...state.data.counts, ...counts };
    renderSummary();
  }

  function renderShiftChooser(selectedCode) {
    ui.shiftChooser.replaceChildren();
    state.data.shift_types.forEach((type) => {
      const button = create('button', `shift-choice${type.code === selectedCode ? ' selected' : ''}`);
      button.type = 'button';
      button.dataset.code = type.code;
      button.style.setProperty('--choice-bg', type.color);
      button.style.setProperty('--choice-fg', type.text_color);
      button.append(create('strong', '', typeDisplayCode(type.code)), create('small', '', type.name));
      button.disabled = !canEdit;
      ui.shiftChooser.append(button);
    });
    const clear = create('button', `shift-choice clear-choice${selectedCode === '' ? ' selected' : ''}`);
    clear.type = 'button';
    clear.dataset.code = '';
    clear.append(create('strong', '', 'CLEAR'), create('small', '', 'No shift'));
    clear.disabled = !canEdit;
    ui.shiftChooser.append(clear);
  }

  function setEntryMode(mode) {
    const nextMode = mode === 'text' ? 'text' : 'shift';
    ui.entryForm.elements.namedItem('entry_mode').value = nextMode;
    ui.entryModeButtons.forEach((button) => {
      const active = button.dataset.entryMode === nextMode;
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    if (ui.entryShiftPanel) ui.entryShiftPanel.hidden = nextMode !== 'shift';
    if (ui.entryTextPanel) ui.entryTextPanel.hidden = nextMode !== 'text';
    if (app.querySelector('[data-save-label]')) app.querySelector('[data-save-label]').textContent = nextMode === 'text' ? 'Save text note' : 'Save shift';
    if (nextMode === 'text') updateTextFormatPreview('cell');
    syncWorkingHoursVisibility();
    syncTrackedHoursVisibility();
    syncSickLeaveVisibility();
    syncAnnualLeaveVisibility();
    syncShiftLinkVisibility();
  }

  const shiftLinks = Array.from(ui.entryForm?.querySelectorAll('[data-rota-shift-link]') || [], (panel) => ({
    panel,
    kind: panel.dataset.rotaShiftLink,
    partner: panel.querySelector('[data-linked-shift]'),
    preview: panel.querySelector('[data-shift-link-preview]'),
    toggle: panel.querySelector('[data-toggle-shift-link]'),
    editor: panel.querySelector('[data-shift-link-editor]'),
    date: panel.querySelector('input[type="date"]'),
    select: panel.querySelector('select'),
    status: panel.querySelector('[role="status"]'),
    unlink: panel.querySelector('[data-unlink-shift]'),
    draft: null,
  }));
  const linkedDosPanel = ui.entryForm?.querySelector('[data-rota-linked-dos]');

  function loadShiftLinks(entry, date) {
    for (const link of shiftLinks) {
      link.draft?.controller?.abort();
      const saved = entry?.[`${link.kind}_link`] ?? null;
      link.draft = { saved, target: saved, options: [], optionsDate: null, controller: null };
      setShiftLinkEditor(link, false);
      if (link.date) link.date.value = saved?.shift_date || date;
    }
    if (linkedDosPanel) {
      linkedDosPanel.querySelector('ul').replaceChildren(...(entry?.linked_dos ?? []).map((shift) => {
        const item = create('li');
        const anchor = create('a', 'rota-shift-link-partner', shiftLinkLabel(shift, true));
        anchor.href = shiftLinkUrl(shift, 'do');
        anchor.title = shiftLinkLabel(shift);
        anchor.setAttribute('aria-label', `Open linked DO for ${shiftLinkLabel(shift)}`);
        item.append(anchor);
        return item;
      }));
    }
  }

  function shiftLinkLabel(shift, compact = false) {
    const date = formatDate(shift.shift_date, { day: 'numeric', month: 'short', year: compact ? '2-digit' : 'numeric' });
    return `${shift.display_name} · ${shift.display_code} · ${date}`;
  }

  function shiftLinkUrl(shift, kind) {
    const url = new URL(hub.url('/rota'), window.location.origin);
    url.search = new URLSearchParams({ month: shift.shift_date.slice(0, 7), focus_date: shift.shift_date,
      focus_staff: shift.staff_id, [`${kind}_entry`]: shift.id });
    return url;
  }

  function syncShiftLinkVisibility() {
    const fields = ui.entryForm.elements;
    const code = fields.namedItem('type_code').value;
    const type = code && (typeFor(code) || entryFor(fields.namedItem('staff_id').value, fields.namedItem('date').value));
    const isShift = fields.namedItem('entry_mode').value === 'shift';
    const working = ['day', 'night'].includes(type?.rota_effect);
    if (linkedDosPanel) linkedDosPanel.hidden = !isShift || !working || code === 'DO' || !linkedDosPanel.querySelector('li');
    for (const link of shiftLinks) {
      if (!link.draft) continue;
      const eligible = link.kind === 'do' ? code === 'DO' : working && fields.namedItem('shift_swap').checked;
      link.panel.hidden = !isShift || !eligible || !(canEdit || link.draft.saved);
      if (link.panel.hidden) continue;
      renderShiftLink(link);
      if (link.date && !link.editor?.hidden && link.draft.optionsDate !== link.date.value) loadShiftOptions(link);
    }
  }

  function setShiftLinkEditor(link, expanded) {
    if (!link.editor) return;
    link.editor.hidden = !expanded;
    link.toggle.setAttribute('aria-expanded', String(expanded));
  }

  function renderShiftLink(link) {
    const { saved, target } = link.draft;
    const showSaved = saved && Number(saved.id) === Number(target?.id);
    link.partner.hidden = !showSaved;
    if (showSaved) {
      link.partner.href = shiftLinkUrl(saved, link.kind);
      link.partner.textContent = shiftLinkLabel(saved, true);
      link.partner.title = shiftLinkLabel(saved);
      link.partner.setAttribute('aria-label', `Open linked shift for ${shiftLinkLabel(saved)}`);
    }
    if (!link.unlink) return;
    link.unlink.hidden = target === null || Boolean(link.editor?.hidden);
    link.select.value = String(target?.id ?? '');
    if (link.select.selectedIndex < 0) link.select.selectedIndex = 0;
    const changed = String(target?.id ?? '') !== String(saved?.id ?? '');
    const changeMessage = target ? `Will link to ${shiftLinkLabel(target)} when saved.` : 'The link will be removed when saved.';
    if (link.toggle) link.toggle.querySelector('[data-shift-link-toggle-label]').textContent = saved || target ? 'Edit link' : 'Link shift';
    if (link.preview) {
      link.preview.hidden = !changed;
      link.preview.textContent = target ? `${shiftLinkLabel(target, true)} · On save` : 'Unlink on save';
      link.preview.title = changeMessage;
      link.status.classList.add('sr-only');
    }
    link.status.textContent = changed ? changeMessage : '';
  }

  async function loadShiftOptions(link) {
    const { draft, select } = link;
    draft.controller?.abort();
    const date = link.date.value;
    draft.optionsDate = date;
    draft.options = [];
    select.replaceChildren(new Option(date ? 'Loading shifts…' : 'Choose a date first', ''));
    select.disabled = true;
    if (!date) return;
    const controller = new AbortController();
    draft.controller = controller;
    const staffId = Number(ui.entryForm.elements.namedItem('staff_id').value);
    const shiftDate = ui.entryForm.elements.namedItem('date').value;
    const source = entryFor(staffId, shiftDate);
    try {
      const response = await hub.api(`/api/rota/shift-swap-options?date=${encodeURIComponent(date)}`, { signal: controller.signal });
      if (controller.signal.aborted || draft !== link.draft) return;
      draft.options = response.shifts.filter((shift) => (date !== shiftDate || Number(shift.staff_id) !== staffId)
        && (link.kind !== 'do' || shift.type_code !== 'DO'));
      const options = draft.options.map((shift) => {
        const unavailable = link.kind === 'swap' && shift.linked_entry_id != null && Number(shift.linked_entry_id) !== Number(source?.id);
        const option = new Option(`${shift.display_name} · ${shift.display_code}${unavailable ? ' (already linked)' : ''}`, String(shift.id));
        option.disabled = unavailable;
        return option;
      });
      const placeholder = new Option(options.length ? 'Choose a shift' : 'No other working shifts', '');
      placeholder.disabled = true;
      select.replaceChildren(placeholder, ...options);
      select.disabled = !options.some((option) => !option.disabled);
      renderShiftLink(link);
    } catch (error) {
      if (controller.signal.aborted || draft !== link.draft) return;
      select.replaceChildren(new Option('Shifts unavailable', ''));
      link.status.classList.remove('sr-only');
      link.status.textContent = error.message;
      draft.optionsDate = null;
    }
  }

  const workHoursPanel = ui.entryForm?.querySelector('[data-rota-working-hours]');
  const workShiftTypeField = workHoursPanel?.querySelector('[data-rota-work-shift-type]');
  const workShiftType = ui.entryForm?.elements.namedItem('work_shift_type');
  const workStartTime = ui.entryForm?.elements.namedItem('work_start_time');
  const workEndTime = ui.entryForm?.elements.namedItem('work_end_time');
  const workHoursSummary = workHoursPanel?.querySelector('[data-rota-working-hours-summary]');
  const resetWorkHours = workHoursPanel?.querySelector('[data-reset-working-hours]');
  let workHoursDraft = null;

  function workingShiftSettings(previousEffect = 'none') {
    const form = ui.entryForm;
    const date = form.elements.namedItem('date').value;
    const member = staffForDate(form.elements.namedItem('staff_id').value, date);
    const effect = typeFor(form.elements.namedItem('type_code').value)?.rota_effect ?? previousEffect;
    const defaultType = effect === 'day' && member?.uses_office_hours ? 'office' : 'shift';
    const weekday = new Date(date + 'T12:00:00Z').getUTCDay();
    const officeDay = effect === 'day' && (workShiftType.value || defaultType) === 'office'
      && weekday >= 1 && weekday <= 5;
    return { effect, defaultType, hours: state.data.working_hours_defaults?.[officeDay ? 'office_weekday' : effect] };
  }

  function labelDefaultShiftType(type) {
    const label = workShiftType.querySelector(`option[value="${type}"]`).textContent;
    workShiftType.options[0].textContent = `${label} (Default)`;
  }

  function loadWorkingHours(entry) {
    if (!workHoursPanel) return;
    workShiftType.value = entry?.work_shift_type ?? '';
    const { effect, defaultType, hours: defaults } = workingShiftSettings(entry?.rota_effect);
    if (effect === 'night') workShiftType.value = defaultType;
    labelDefaultShiftType(defaultType);
    const hasOverride = Boolean(entry?.work_start_time && entry?.work_end_time);
    workHoursDraft = defaults ? { defaults, effect, hasOverride, edited: false, savedType: workShiftType.value } : null;
    workStartTime.value = defaults ? (hasOverride ? entry.work_start_time : defaults.start) : '';
    workEndTime.value = defaults ? (hasOverride ? entry.work_end_time : defaults.end) : '';
    workStartTime.readOnly = workEndTime.readOnly = !canEdit;
  }

  function syncWorkingHoursDefaults() {
    if (!ui.entryDialog.open || !workHoursDraft) return;
    const { defaultType, hours: defaults } = workingShiftSettings(workHoursDraft.effect);
    if (!defaults) return;
    labelDefaultShiftType(defaultType);
    const followsDefault = workHoursDraft.edited ? usesDefaultWorkingHours() : !workHoursDraft.hasOverride;
    workHoursDraft.defaults = defaults;
    if (followsDefault) {
      workStartTime.value = defaults.start;
      workEndTime.value = defaults.end;
    }
    updateWorkingHoursSummary();
  }

  function syncWorkingHoursVisibility() {
    if (!workHoursPanel) return;
    const visible = Boolean(workHoursDraft) && ui.entryForm.elements.namedItem('entry_mode').value === 'shift';
    workHoursPanel.hidden = !visible;
    workHoursPanel.toggleAttribute('data-night-shift', visible && workHoursDraft.effect === 'night');
    workShiftTypeField.hidden = !visible;
    workShiftType.disabled = !visible || workHoursDraft.effect !== 'day' || !canEdit;
    workStartTime.disabled = workEndTime.disabled = !visible;
    workStartTime.required = workEndTime.required = visible && canEdit;
    updateWorkingHoursSummary();
  }

  function usesDefaultWorkingHours() {
    return workStartTime.value.slice(0, 5) === workHoursDraft.defaults.start
      && workEndTime.value.slice(0, 5) === workHoursDraft.defaults.end;
  }

  function updateWorkingHoursSummary() {
    const startValue = workStartTime.value.slice(0, 5);
    const endValue = workEndTime.value.slice(0, 5);
    const ready = !workHoursPanel.hidden && startValue && endValue;
    const equal = ready && startValue === endValue;
    workEndTime.setCustomValidity(equal ? 'The shift start and end times must be different.' : '');
    resetWorkHours.hidden = !canEdit || workHoursPanel.hidden
      || (workHoursDraft.edited ? usesDefaultWorkingHours() : !workHoursDraft.hasOverride);
    if (!ready || equal) {
      workHoursSummary.textContent = equal ? 'Choose a different end' : '';
      return;
    }
    const minutes = (time) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3));
    const start = minutes(startValue);
    const end = minutes(endValue);
    const overnight = end < start;
    const duration = end - start + (overnight ? 24 * 60 : 0);
    const hours = Math.floor(duration / 60);
    const remainder = duration % 60;
    const durationLabel = [hours ? hours + 'h' : '', remainder ? remainder + 'm' : ''].filter(Boolean).join(' ');
    workHoursSummary.textContent = overnight ? durationLabel + ' · Next Day' : durationLabel;
  }

  function workingHoursPayload() {
    const payload = {};
    if (workHoursPanel.hidden) return payload;
    if (!workShiftType.disabled && workShiftType.value !== workHoursDraft.savedType) {
      payload.work_shift_type = workShiftType.value || null;
    }
    if (workHoursDraft.edited) {
      const useDefault = usesDefaultWorkingHours();
      payload.work_start_time = useDefault ? null : workStartTime.value.slice(0, 5);
      payload.work_end_time = useDefault ? null : workEndTime.value.slice(0, 5);
    }
    return payload;
  }

  function syncSickLeaveVisibility() {
    const panel = app.querySelector('[data-rota-sick-leave]');
    if (!panel) return;
    const form = ui.entryForm;
    const date = form.elements.namedItem('date').value;
    const member = staffForDate(form.elements.namedItem('staff_id').value, date);
    const visible = canEdit && app.dataset.observer !== 'true' && form.elements.namedItem('entry_mode').value === 'shift' && form.elements.namedItem('type_code').value === 'S';
    if (panel.hidden === visible) entrySizeTransition.change(() => { panel.hidden = !visible; }, { animate: ui.entryDialog.open });
    const checkbox = form.elements.namedItem('sick_leave_counted');
    const saved = entryFor(form.elements.namedItem('staff_id').value, date);
    checkbox.disabled = !member?.user_id && !saved?.sick_leave_counted;
    const help = panel.querySelector('[data-rota-sick-leave-help]');
    help.textContent = member?.user_id
      ? 'Counts 1 day within this person’s leave renewal period. Annual leave is unchanged.'
      : saved?.sick_leave_counted ? 'This day remains recorded against the originally linked account. Untick to remove it.'
      : 'Link this rota person to a Hub account before counting their sick leave.';
    const future = date > localDateString();
    if (future && !checkbox.disabled) help.textContent += ' Future dates count on the shift date.';
    panel.querySelector('label').title = help.textContent;
    const changed = checkbox.checked !== Boolean(saved?.sick_leave_counted);
    const state = checkbox.disabled ? 'unlinked' : changed ? 'pending' : checkbox.checked ? (future ? 'scheduled' : 'counted') : 'not-counted';
    panel.dataset.sickLeaveState = state;
    const status = panel.querySelector('[data-rota-sick-leave-status]');
    status.textContent = checkbox.disabled ? 'Account not linked' : changed
      ? (checkbox.checked ? '1 day on save' : 'Remove on save')
      : checkbox.checked ? `1 day · ${future ? 'Scheduled' : 'Counted'}` : 'Not counted';
    status.title = help.textContent;
  }

  function syncAnnualLeaveVisibility() {
    const panel = app.querySelector('[data-rota-annual-leave]');
    if (!panel) return;
    const fields = ui.entryForm.elements;
    const staffId = fields.namedItem('staff_id').value;
    const date = fields.namedItem('date').value;
    const saved = entryFor(staffId, date);
    const code = fields.namedItem('type_code').value;
    const effect = typeFor(code)?.rota_effect ?? (code === saved?.type_code ? saved.rota_effect : null);
    const visible = canManage && canEdit && app.dataset.observer !== 'true'
      && fields.namedItem('entry_mode').value === 'shift' && effect === 'leave';
    if (panel.hidden === visible) entrySizeTransition.change(() => { panel.hidden = !visible; }, { animate: ui.entryDialog.open });
    if (!visible) return;

    const checkbox = fields.namedItem('leave_counted');
    const savedState = checkbox.dataset.savedState;
    const fromRequest = savedState === 'request';
    const historical = savedState === 'historical' || savedState === 'historical_excluded';
    const unlinked = !staffForDate(staffId, date)?.user_id && !historical && savedState !== 'charged';
    checkbox.disabled = fromRequest || unlinked;

    let help = 'Adds one day to this person’s annual leave used when saved.';
    let status = checkbox.checked ? '1 day counted' : 'Not counted';
    let state = savedState;
    if (fromRequest) {
      help = 'This day was counted through an approved Leave Request. Manage the approval in Leave.';
      status = 'Approved request';
    } else if (unlinked) {
      help = 'Link this rota person to a Hub account before counting their annual leave.';
      status = 'Account not linked';
    } else if (historical) {
      help = 'This historical tick is for the Rota record only.';
      status = checkbox.checked ? 'Historical record' : 'Not counted';
    }
    if (!checkbox.disabled && checkbox.checked !== isCountedLeave(savedState)) {
      state = 'pending';
      status = historical
        ? (checkbox.checked ? 'Record on save' : 'Clear on save')
        : (checkbox.checked ? 'Count 1 day on save' : 'Return 1 day on save');
    }
    panel.dataset.leaveState = state;
    panel.querySelector('#rota-annual-leave-help').textContent = help;
    panel.querySelector('label').title = help;
    panel.querySelector('[data-rota-annual-leave-status]').textContent = status;
  }

  const trackedHoursApi = '/api/rota/tracked-hours';

  function syncTrackedHoursVisibility() {
    if (!trackedHoursGroup) return;
    const fields = ui.entryForm.elements;
    const saved = entryFor(fields.namedItem('staff_id').value, fields.namedItem('date').value);
    const code = fields.namedItem('type_code').value;
    const savedShift = canEdit && app.dataset.observer !== 'true' && fields.namedItem('entry_mode').value === 'shift' && code && saved;
    trackedHours.available = new Set(savedShift ? trackedHoursModes.filter((mode) => mode.flag
      ? saved?.[mode.flag] && fields.namedItem(mode.flag).checked
      : mode.codes.includes(saved?.type_code) && mode.codes.includes(code)).map((mode) => mode.kind) : []);
    const linkedApprovals = savedShift && trackedHours.data?.linked_approvals?.length;
    const hidden = trackedHours.available.size === 0 && !linkedApprovals;
    if (trackedHoursGroup.hidden !== hidden) {
      entrySizeTransition.change(() => { trackedHoursGroup.hidden = hidden; }, { animate: ui.entryDialog.open });
    }
    updateTrackedHoursControls();
    if (savedShift && !trackedHours.data && !trackedHours.loading && !trackedHours.error) loadTrackedHours();
  }

  function createTrackedHoursLine(line) {
    const row = trackedHours.template.content.firstElementChild.cloneNode(true);
    const field = (name) => row.querySelector(`[data-rota-hours-${name}]`);
    const mode = field('mode');
    for (const option of [...mode.options]) {
      if (!trackedHours.data.kinds.includes(option.value)) option.remove();
    }
    mode.value = line.kind || trackedHours.data.kinds.find((kind) => trackedHours.available.has(kind)) || trackedHours.data.kinds[0];
    row.dataset.entryId = String(line.entry_id ?? 0);
    const radioName = `rota_hours_direction_${++trackedHours.serial}`;
    field('direction').querySelectorAll('input').forEach((input) => {
      input.name = radioName;
      input.checked = input.value === (line.direction ?? 'add');
    });
    const debtor = String(line.debtor_user_id ?? '');
    const source = field('source');
    for (const item of trackedHours.data.options) {
      const value = String(item.debtor_user_id ?? '');
      if (!item.selectable && value !== debtor) continue;
      const option = create('option', '', item.name);
      option.value = value;
      option.disabled = !item.selectable;
      source.append(option);
    }
    source.value = debtor;
    field('hours').value = String(Math.floor((line.minutes ?? 0) / 60));
    field('minutes').value = String((line.minutes ?? 0) % 60);
    return row;
  }

  function readTrackedHoursLine(row) {
    const mode = row.querySelector('[data-rota-hours-mode]');
    const sign = row.querySelector('[data-rota-hours-direction]');
    const source = row.querySelector('[data-rota-hours-source]').value;
    const hours = row.querySelector('[data-rota-hours-hours]').value.trim() || '0';
    const minutes = row.querySelector('[data-rota-hours-minutes]').value.trim() || '0';
    const amount = Number(hours) * 60 + Number(minutes);
    const valid = /^\d{1,2}$/.test(hours) && /^\d{1,2}$/.test(minutes) && Number(minutes) < 60 && amount <= 1440;
    const fixed = mode.selectedOptions[0].dataset.direction;
    return { entry_id: Number(row.dataset.entryId), kind: mode.value, minutes: valid ? amount : NaN,
      direction: fixed === 'choice' ? sign.querySelector('input:checked').value : fixed,
      debtor_user_id: source === '' ? null : Number(source) };
  }

  function sameTrackedHoursLine(line, saved) {
    return saved && ['entry_id', 'kind', 'direction', 'minutes', 'debtor_user_id'].every((key) => line[key] === saved[key]);
  }

  function trackedHoursLineStatus(line, held) {
    if (held) return 'Awaiting reply';
    if (line.status === 'pending') return 'Awaiting approval';
    return line.is_scheduled ? 'Scheduled' : 'Approved';
  }

  function renderTrackedHoursProjection(data, drafts, held) {
    const adjustments = new Map(data?.lines.map((line) => [line.debtor_user_id, 0]));
    for (const line of drafts) {
      const change = Number.isFinite(line.minutes) ? line.minutes : 0;
      const net = adjustments.get(line.debtor_user_id) ?? 0;
      adjustments.set(line.debtor_user_id, net + (line.direction === 'add' ? change : -change));
    }
    const options = data?.can_set ? data.options.filter((option) => adjustments.has(option.debtor_user_id)) : [];
    const balances = options.map((option) => {
      const balance = option.balance_minutes + (held ? 0 : adjustments.get(option.debtor_user_id));
      const hours = Math.floor(Math.abs(balance) / 60);
      const minutes = Math.abs(balance) % 60;
      const duration = [hours ? `${hours}h` : '', minutes ? `${minutes}m` : ''].filter(Boolean).join(' ') || '0h';
      const sign = balance < 0 ? '−' : balance > 0 ? '+' : '';
      const item = create('li');
      const name = create('span', '', option.name);
      const amount = create('strong', '', `${sign}${duration}`);
      const relationship = hub.hoursBalanceLabel(balance, data.person_name, option.name);
      item.title = balance === 0 ? `${option.name} · ${relationship}` : relationship;
      name.setAttribute('aria-hidden', 'true');
      amount.setAttribute('aria-hidden', 'true');
      item.append(name, amount, create('span', 'sr-only', item.title));
      return item;
    });
    trackedHours.projectionLabel.textContent = held ? 'Before these hours' : 'Projected balances';
    trackedHours.balances.replaceChildren(...balances);
    trackedHours.projection.hidden = !balances.length;
  }

  function updateTrackedHoursControls(rows = trackedHoursEditor.rows()) {
    const data = trackedHours.data;
    const saved = data?.lines ?? [];
    const available = data?.kinds.filter((kind) => trackedHours.available.has(kind)) ?? [];
    const drafts = rows.map((row) => {
      const mode = row.querySelector('[data-rota-hours-mode]');
      const line = readTrackedHoursLine(row);
      if (available.length && !line.entry_id && line.minutes === 0 && !available.includes(line.kind)) mode.value = available[0];
      return mode.value === line.kind ? line : readTrackedHoursLine(row);
    });
    const submitted = drafts.filter((line) => line.entry_id || line.minutes !== 0);
    const dirty = submitted.length !== saved.length || submitted.some((line, index) => !sameTrackedHoursLine(line, saved[index]));
    const replyChanged = data && data.awaiting_reply !== ui.entryForm.elements.namedItem('pending_confirmation').checked;
    const unavailableDraft = submitted.some((line) => !available.includes(line.kind)
      && !saved.some((original) => sameTrackedHoursLine(line, original)));
    const editable = Boolean(data?.can_set && data.kinds.length);
    const readOnly = Boolean(trackedHours.busy || trackedHours.loading || replyChanged || !available.length || !editable);
    const held = data?.awaiting_reply || replyChanged;
    const savedStatuses = saved.map((line) => trackedHoursLineStatus(line, data.awaiting_reply));
    const commonStatus = savedStatuses.every((status) => status === savedStatuses[0]) ? savedStatuses[0] : null;
    trackedHours.columns.hidden = !rows.length;
    renderTrackedHoursProjection(data, drafts, held);
    rows.forEach((row, index) => {
      const line = drafts[index];
      const field = (name) => row.querySelector(`[data-rota-hours-${name}]`);
      row.setAttribute('aria-label', `Tracked hours line ${index + 1}`);
      const unavailable = !available.includes(line.kind);
      row.querySelectorAll('button, select, input').forEach((control) => { control.disabled = readOnly || unavailable; });
      field('remove').disabled = readOnly;
      const mode = field('mode');
      for (const option of mode.options) {
        option.disabled = !available.includes(option.value);
        option.hidden = option.disabled && option.value !== line.kind;
      }
      mode.disabled = readOnly || (!unavailable && available.length === 1);
      const sign = field('direction');
      sign.hidden = mode.selectedOptions[0].dataset.direction !== 'choice';
      const fixedSign = field('fixed-sign');
      fixedSign.hidden = !sign.hidden;
      const increase = line.direction === 'add';
      if (sign.hidden) {
        sign.querySelector(`input[value="${line.direction}"]`).checked = true;
        fixedSign.textContent = increase ? '+' : '−';
        fixedSign.title = increase ? 'Increase hours' : 'Deduct hours';
      }
      field('source-label').textContent = increase ? 'Hours owed by' : 'Deduct from';
      const original = commonStatus ? null : saved.find((item) => sameTrackedHoursLine(line, item));
      const badge = field('line-status');
      badge.hidden = !original;
      badge.textContent = original ? trackedHoursLineStatus(original, data.awaiting_reply) : '';
      badge.classList.toggle('amber', original?.status === 'pending');
      badge.classList.toggle('teal', original?.status === 'approved');
    });
    const linkedCount = data?.linked_approvals?.length ?? 0;
    trackedHours.status.hidden = !saved.length && !linkedCount;
    trackedHours.status.textContent = commonStatus || (saved.length ? `${saved.length} lines`
      : `${linkedCount} linked approval${linkedCount === 1 ? '' : 's'}`);
    trackedHours.status.title = commonStatus && saved.length > 1 ? `${saved.length} saved lines` : '';
    trackedHours.status.className = `badge ${data?.awaiting_reply || saved.some((line) => line.status === 'pending') ? 'amber' : 'teal'}`;
    trackedHours.reload.hidden = !trackedHours.error;
    trackedHours.reload.disabled = trackedHours.busy || trackedHours.loading;
    trackedHours.add.hidden = !editable;
    trackedHours.add.disabled = readOnly;
    trackedHours.save.hidden = !editable;
    trackedHours.save.disabled = readOnly || !dirty || unavailableDraft;
    const help = trackedHours.loading ? 'Loading tracked hours…' : trackedHours.error
      || (data?.kinds.length && !data.can_set ? 'Link this rota person to an active Hub account before recording hours.'
        : replyChanged ? 'Save the shift’s reply status before saving tracked hours.'
        : unavailableDraft || (data?.kinds.length && !available.length) ? 'Save the shift details before changing tracked hours.'
        : data?.awaiting_reply && available.length && !commonStatus ? 'Rota hours are on hold until the shift is confirmed.' : '');
    trackedHours.help.textContent = help;
    trackedHours.help.hidden = !help;
  }

  function renderTrackedHours(data) {
    trackedHours.data = data;
    trackedHours.error = '';
    const lines = data.can_set && data.kinds.length ? (data.lines.length ? data.lines : [{}]) : [];
    trackedHours.container.replaceChildren(...lines.map(createTrackedHoursLine));
    const linked = data.linked_approvals ?? [];
    trackedHours.approvals.replaceChildren(...linked.map((approval) => {
      const item = document.createElement('li');
      const amount = document.createElement('strong');
      const hours = Math.floor(approval.minutes / 60);
      const minutes = approval.minutes % 60;
      const duration = [hours ? `${hours}h` : '', minutes ? `${minutes}m` : ''].filter(Boolean).join(' ');
      amount.textContent = (approval.entry_type === 'earned' ? '+' : '−') + duration;
      const detail = document.createElement('span');
      detail.textContent = ['Hours Tracker approval', approval.hours_label, `${approval.debtor_name} to ${approval.creditor_name}`,
        `Effective ${formatDate(approval.occurred_on)}`].filter(Boolean).join(' · ');
      item.append(amount, detail);
      return item;
    }));
    trackedHours.approvals.hidden = linked.length === 0;
    if (trackedHours.available.size) trackedHoursEditor.refresh();
    else syncTrackedHoursVisibility();
  }

  function textSizeRange(kind) {
    return state.data?.text_size_limits?.[kind] || initialTextSizeLimits[kind];
  }

  function refreshTextSizeControls() {
    app.querySelectorAll('[data-rota-text-size]').forEach((input) => {
      const kind = input.dataset.rotaTextSize;
      const range = textSizeRange(kind);
      if (!range) return;
      const current = input.dataset.currentSize ? Number(input.dataset.currentSize) : null;
      // Allow the unchanged saved size, not arbitrary values outside the new
      // limits. This keeps ordinary edits possible after limits are narrowed.
      input.min = String(current === null ? range.min : Math.min(current, range.min));
      input.max = String(current === null ? range.max : Math.max(current, range.max));
      const value = input.value === '' ? null : Number(input.value);
      input.setCustomValidity(value !== null && (value < range.min || value > range.max) && value !== current
        ? `Choose a text size between ${range.min}px and ${range.max}px, or keep the saved size.` : '');
      input.title = `${range.min}–${range.max}px${current !== null && (current < range.min || current > range.max) ? '; the existing size can be kept' : ''}`;
      const hint = app.querySelector(`[data-rota-text-size-hint="${kind}"]`);
      if (hint) hint.textContent = `Set only this cell, from ${range.min}px to ${range.max}px`;
    });
  }

  app.querySelectorAll('[data-rota-text-size]').forEach((input) => input.addEventListener('input', refreshTextSizeControls));

  async function loadTrackedHours() {
    if (trackedHours.busy || trackedHours.loading) return;
    const form = ui.entryForm;
    const key = form.dataset.cellKey;
    const sequence = ++trackedHours.sequence;
    const query = new URLSearchParams({
      staff_id: form.elements.namedItem('staff_id').value, date: form.elements.namedItem('date').value,
    });
    trackedHours.loading = true;
    updateTrackedHoursControls();
    try {
      const response = await hub.api(`${trackedHoursApi}?${query}`);
      if (sequence !== trackedHours.sequence || key !== form.dataset.cellKey) return;
      if (!Array.isArray(response.data?.lines) || !Array.isArray(response.data.kinds)) {
        throw new Error('Tracked hours could not be loaded.');
      }
      trackedHours.loading = false;
      if (trackedHoursGroup.open && ui.entryDialog.open) entrySizeTransition.change(() => renderTrackedHours(response.data));
      else renderTrackedHours(response.data);
    } catch (error) {
      if (sequence !== trackedHours.sequence || key !== form.dataset.cellKey) return;
      trackedHours.loading = false;
      trackedHours.error = error.message;
      updateTrackedHoursControls();
    }
  }

  async function saveTrackedHours() {
    if (trackedHours.save.disabled || trackedHoursGroup.hidden || state.saving.has(ui.entryForm.dataset.cellKey)) return;
    const rows = trackedHoursEditor.rows();
    const lines = rows.map(readTrackedHoursLine);
    const invalid = lines.findIndex((line) => !Number.isFinite(line.minutes) || (line.entry_id && line.minutes === 0));
    if (invalid !== -1) {
      hub.toast(`Check the hours on line ${invalid + 1}`, 'Enter between 1 minute and 24 hours, or use Remove line.', 'error');
      rows[invalid].querySelector('[data-rota-hours-hours]').focus();
      return;
    }
    const { staff_id, date, revision } = trackedHours.data;
    const sequence = trackedHours.sequence;
    trackedHours.error = '';
    trackedHours.busy = true;
    updateTrackedHoursControls();
    try {
      const response = await hub.api(trackedHoursApi, { method: 'POST', body: {
        staff_id, date, revision, lines: lines.filter((line) => line.minutes > 0),
      } });
      if (sequence === trackedHours.sequence) renderTrackedHours(response.data);
      hub.toast('Tracked hours saved', `${formatDate(date)}${response.data.awaiting_reply ? ' · On hold until confirmed' : ''}`);
    } catch (error) {
      if (sequence === trackedHours.sequence) trackedHours.error = error.message;
      hub.toast('Tracked hours were not saved', error.message, 'error', 5500);
    } finally {
      if (sequence === trackedHours.sequence) {
        trackedHours.busy = false;
        updateTrackedHoursControls();
      }
    }
  }

  function resetTrackedHours() {
    if (!trackedHoursGroup) return;
    ++trackedHours.sequence;
    trackedHours.data = null;
    trackedHours.loading = false;
    trackedHours.busy = false;
    trackedHours.error = '';
    trackedHoursDisclosure.setOpen(false, { animate: false });
    trackedHours.approvals.replaceChildren();
    trackedHours.approvals.hidden = true;
    trackedHoursEditor.clear();
  }

  function reminderUrlFor(date, staffId = null) {
    const url = new URL(hub.url('/admin/reminders'), window.location.origin);
    url.searchParams.set('rota_date', date);
    if (staffId) url.searchParams.set('rota_staff', String(staffId));
    return url.toString();
  }

  function openEntryDialog(button) {
    if (!button || button.disabled) return;
    const member = staffForDate(button.dataset.staffId, button.dataset.date);
    const entry = entryFor(button.dataset.staffId, button.dataset.date);
    const cellNote = cellNoteFor(button.dataset.staffId, button.dataset.date);
    const form = ui.entryForm;
    resetTrackedHours();
    form.reset();
    form.dataset.cellKey = button.dataset.cellKey;
    form.elements.namedItem('staff_id').value = member.id;
    form.elements.namedItem('date').value = button.dataset.date;
    form.elements.namedItem('type_code').value = entry?.type_code || '';
    form.elements.namedItem('display_code').value = entry?.display_code || '';
    form.elements.namedItem('display_code').dataset.manual = 'false';
    form.elements.namedItem('text_size_px').value = entry?.text_size_px || '';
    form.elements.namedItem('text_size_px').dataset.currentSize = entry?.text_size_px || '';
    form.elements.namedItem('wrap_text').checked = entry?.wrap_text !== false;
    form.elements.namedItem('wrap_text').disabled = !canEdit;
    form.elements.namedItem('note').value = entry?.note || '';
    if (form.elements.namedItem('sick_leave_counted')) form.elements.namedItem('sick_leave_counted').checked = Boolean(entry?.sick_leave_counted);
    const leaveToggle = form.elements.namedItem('leave_counted');
    if (leaveToggle) {
      leaveToggle.dataset.savedState = entry?.leave_count_state ?? '';
      leaveToggle.checked = isCountedLeave(entry?.leave_count_state);
    }
    form.elements.namedItem('cell_text').value = cellNote?.content || '';
    const cellTextColour = form.elements.namedItem('cell_text_color');
    cellTextColour.dataset.textColourInherited = String(!cellNote?.text_color);
    cellTextColour.value = cellNote?.text_color || cellTextColour.defaultValue;
    form.elements.namedItem('cell_text_size_px').value = cellNote ? (cellNote.font_size_px ?? '') : textSizeRange('cell').default;
    form.elements.namedItem('cell_text_size_px').dataset.currentSize = cellNote?.font_size_px || '';
    refreshTextSizeControls();
    form.elements.namedItem('cell_text_bold').checked = Boolean(cellNote?.is_bold);
    form.elements.namedItem('cell_text_italic').checked = Boolean(cellNote?.is_italic);
    form.elements.namedItem('cell_text_underline').checked = Boolean(cellNote?.is_underline);
    form.elements.namedItem('cell_text_align').value = cellNote?.text_align || 'center';
    app.querySelector('[data-cell-text-count]').textContent = String(form.elements.namedItem('cell_text').value.length);
    ['confirmed', 'extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'].forEach((name) => {
      form.elements.namedItem(name).checked = Boolean(entry?.[name]);
      form.elements.namedItem(name).disabled = !canEdit;
    });
    ['display_code', 'text_size_px', 'note', 'cell_text', 'cell_text_size_px'].forEach((name) => { form.elements.namedItem(name).readOnly = !canEdit; });
    shiftNoteClearControl?.refresh({ animate: false });
    ['cell_text_color', 'cell_text_bold', 'cell_text_italic', 'cell_text_underline', 'cell_text_align'].forEach((name) => { form.elements.namedItem(name).disabled = !canEdit; });
    ui.entryModeButtons.forEach((modeButton) => { modeButton.disabled = !canEdit; });
    app.querySelector('[data-entry-title]').textContent = canEdit ? 'Edit Rota Cell' : 'Rota cell details';
    app.querySelector('[data-entry-subtitle]').textContent = `${member.display_name} · ${formatDate(button.dataset.date)}`;
    const reminderLink = app.querySelector('[data-entry-reminder]');
    if (reminderLink) {
      reminderLink.href = reminderUrlFor(button.dataset.date, member.id);
    }
    app.querySelector('[data-save-label]').closest('button').hidden = !canEdit;
    app.querySelector('[data-clear-entry]').hidden = !canEdit || (!entry && !cellNote);
    app.querySelector('[data-copy-entry]')?.toggleAttribute('disabled', !entry && !cellNote);
    const privateNote = privateNoteFor(button.dataset.staffId, button.dataset.date);
    const privateAvailable = canUsePrivateNote(button.dataset.staffId, button.dataset.date);
    if (ui.entryPrivatePanel) {
      ui.entryPrivatePanel.hidden = !privateAvailable;
      ui.entryPrivatePanel.dataset.staffId = button.dataset.staffId;
      ui.entryPrivatePanel.dataset.date = button.dataset.date;
      if (ui.entryPrivateSummary) {
        ui.entryPrivateSummary.textContent = privateNote
          ? `${privateNote.content.slice(0, 110)}${privateNote.content.length > 110 ? '…' : ''}`
          : 'Only you and rota managers can see this.';
      }
      const privateButton = ui.entryPrivatePanel.querySelector('[data-open-private-note]');
      if (privateButton) privateButton.textContent = privateNote ? 'View / edit' : 'Add private note';
      updatePrivateReplyControl(ui.entryPrivatePanel.querySelector('[data-open-private-note-replies]'), privateNote);
    }
    updateCopyUi();
    renderShiftChooser(entry?.type_code || '');
    loadWorkingHours(entry);
    loadShiftLinks(entry, button.dataset.date);
    setEntryMode(cellNote ? 'text' : 'shift');
    updateTextFormatPreview('cell');
    hub.showDialog(ui.entryDialog);
  }

  function openPrivateNote(staffId, date, { showReplies = false } = {}) {
    if (!ui.privateNoteDialog || !ui.privateNoteForm || !canUsePrivateNote(staffId, date)) return;
    hideHoverCard();
    const member = staffForDate(staffId, date);
    const note = privateNoteFor(staffId, date);
    const form = ui.privateNoteForm;
    form.reset();
    form.elements.namedItem('staff_id').value = String(staffId);
    form.elements.namedItem('date').value = date;
    form.elements.namedItem('content').value = note?.content || '';
    app.querySelector('[data-private-note-subtitle]').textContent = `${member?.display_name || 'Rota position'} · ${formatDate(date)}`;
    app.querySelector('[data-private-note-count]').textContent = String(note?.content?.length || 0);
    const updated = app.querySelector('[data-private-note-updated]');
    if (updated) {
      updated.hidden = !note;
      updated.textContent = note ? `Last updated by ${note.updated_by_name || 'an authorised user'}` : '';
    }
    app.querySelector('[data-delete-private-note]').hidden = !note;
    privateThread.controller?.abort();
    privateThread.sequence += 1;
    Object.assign(privateThread, { staffId: Number(staffId), date, noteId: Number(note?.id || 0), signature: null, stale: false });
    privateRepliesDisclosure?.setOpen(false, { animate: false });
    if (ui.privateReplies) ui.privateReplies.hidden = !note;
    ui.privateReplyList?.replaceChildren();
    if (ui.privateReplyInput) ui.privateReplyInput.value = '';
    setPrivateReplyStatus('');
    if (ui.privateReplyRetry) ui.privateReplyRetry.hidden = true;
    updatePrivateReplyControl(app.querySelector('[data-private-note-replies-toggle]'), note);
    hub.showDialog(ui.privateNoteDialog);
    updatePrivateNoteBusy();
    if (showReplies && note) privateRepliesDisclosure?.setOpen(true);
    window.setTimeout(() => {
      if (!ui.privateNoteDialog.open || privateThread.staffId !== Number(staffId) || privateThread.date !== date) return;
      (showReplies && note ? ui.privateReplyInput : form.elements.namedItem('content'))?.focus();
    }, 30);
  }

  function updatePrivateReplyControl(control, note) {
    if (!control) return;
    const count = Number(note?.reply_count || 0);
    control.hidden = !note;
    control.querySelector('strong').textContent = String(count);
    const unread = Number(note?.unread_reply_count || 0);
    const label = `Private note discussion: ${count} ${count === 1 ? 'reply' : 'replies'}${unread ? `, ${unread} new` : ''}`;
    control.setAttribute('aria-label', label);
    control.title = label;
  }

  function setPrivateReplyStatus(message, error = false) {
    if (!ui.privateReplyStatus) return;
    ui.privateReplyStatus.textContent = message;
    ui.privateReplyStatus.classList.toggle('is-error', error);
  }

  function updatePrivateNoteBusy() {
    const busy = privateThread.busy || privateThread.savingNote;
    ui.privateNoteForm?.querySelector('[type="submit"]')?.toggleAttribute('disabled', busy || privateThread.stale);
    app.querySelector('[data-delete-private-note]')?.toggleAttribute('disabled', busy || privateThread.stale);
    if (ui.privateReplyInput) ui.privateReplyInput.readOnly = busy || privateThread.stale;
    if (ui.privateReplySend) {
      ui.privateReplySend.disabled = busy || privateThread.stale || !privateThread.noteId || !ui.privateReplyInput?.value.trim();
      ui.privateReplySend.textContent = privateThread.busy ? 'Sending…' : 'Send reply';
    }
  }

  function syncPrivateNoteDialogs() {
    if (ui.entryDialog?.open && ui.entryPrivatePanel) {
      const { staffId, date } = ui.entryPrivatePanel.dataset;
      const note = privateNoteFor(staffId, date);
      ui.entryPrivatePanel.hidden = !canUsePrivateNote(staffId, date);
      updatePrivateReplyControl(ui.entryPrivatePanel.querySelector('[data-open-private-note-replies]'), note);
    }
    if (!ui.privateNoteDialog?.open || !privateThread.noteId) return;
    const note = privateNoteFor(privateThread.staffId, privateThread.date);
    privateThread.stale = !note || Number(note.id) !== privateThread.noteId || !canUsePrivateNote(privateThread.staffId, privateThread.date);
    if (privateThread.stale) {
      privateThread.controller?.abort();
      privateThread.sequence += 1;
      ui.privateReplyList?.replaceChildren();
      setPrivateReplyStatus('This note is no longer available. Close it and reopen the current note.', true);
      if (ui.privateReplyRetry) ui.privateReplyRetry.hidden = true;
    } else {
      updatePrivateReplyControl(app.querySelector('[data-private-note-replies-toggle]'), note);
      if (ui.privateReplies?.open && !privateThread.busy) loadPrivateReplies({ refresh: true });
    }
    updatePrivateNoteBusy();
  }

  function applyPrivateDiscussion(data) {
    const note = privateNoteFor(privateThread.staffId, privateThread.date);
    if (!note || Number(note.id) !== Number(data.note_id)) return;
    applyPrivateReplyCounts(note, data);
    updatePrivateReplyControl(app.querySelector('[data-private-note-replies-toggle]'), note);
    if (ui.entryPrivatePanel?.dataset.staffId === String(privateThread.staffId) && ui.entryPrivatePanel.dataset.date === privateThread.date) {
      updatePrivateReplyControl(ui.entryPrivatePanel.querySelector('[data-open-private-note-replies]'), note);
    }
    const replies = Array.isArray(data.replies) ? data.replies : [];
    const signature = JSON.stringify(replies);
    // An unrelated live rota change must not rebuild this discussion or disturb
    // its scroll position, selection or unfinished composer.
    if (signature === privateThread.signature || !ui.privateReplyList) return;
    const list = ui.privateReplyList;
    const scrollTop = list.scrollTop;
    const atEnd = privateThread.signature === null || list.scrollHeight - list.clientHeight - scrollTop < 24;
    const items = replies.map((reply) => {
      const item = create('article', `notice-reply-item${Number(reply.user_id) === currentUserId ? ' own' : ''}`);
      const person = { ...reply, initials: reply.author_initials, display_name: reply.author_name };
      item.append(hub.applyAvatar(create('span', 'person-avatar', initials(person)), person));
      const content = create('div', 'notice-reply-content');
      const header = create('header');
      const timestamp = create('small', '', hub.formatRelative(reply.created_at));
      timestamp.title = new Date(reply.created_at).toLocaleString('en-GB');
      header.append(create('strong', '', reply.author_name || 'Former account'), timestamp);
      content.append(header, create('p', '', reply.content));
      item.append(content);
      return item;
    });
    if (!items.length) items.push(create('small', 'private-note-reply-status', 'No replies yet. Start the discussion below.'));
    list.replaceChildren(...items);
    list.scrollTop = atEnd ? list.scrollHeight : scrollTop;
    privateThread.signature = signature;
  }

  function applyPrivateReplyCounts(note, data) {
    const knownReadId = Math.max(Number(note.last_read_reply_id || 0), privateReadCursors.get(Number(note.id)) || 0);
    const readId = Math.max(knownReadId, Number(data.last_read_reply_id || 0));
    if (Number(data.last_reply_id || 0) < Number(note.last_reply_id || 0)) return false;
    if (Number(data.last_read_reply_id || 0) < knownReadId && !Array.isArray(data.replies)) return false;
    note.reply_count = Number(data.reply_count);
    note.last_reply_id = Number(data.last_reply_id || 0);
    note.last_read_reply_id = readId;
    note.unread_reply_count = Array.isArray(data.replies)
      ? data.replies.filter((reply) => Number(reply.id) > readId && Number(reply.user_id) !== currentUserId).length
      : Number(data.unread_reply_count || 0);
    refreshPrivateNoteHover();
    return true;
  }

  async function acknowledgePrivateReplies(data) {
    if (!ui.privateNoteDialog?.open || !ui.privateReplies?.open || document.hidden || privateThread.stale) return;
    const { staffId, date, noteId } = privateThread;
    const throughId = Number(data.last_reply_id || 0);
    if (Number(data.note_id) !== noteId || !throughId || throughId <= Math.max(
      Number(data.last_read_reply_id || 0), privateReadCursors.get(noteId) || 0, privateReadRequests.get(noteId) || 0)) return;
    privateReadRequests.set(noteId, throughId);
    try {
      const response = await hub.api('/api/rota/private-note/replies/read', {
        method: 'POST', body: { staff_id: staffId, date, note_id: noteId, through_reply_id: throughId },
      });
      privateReadCursors.set(noteId, Math.max(privateReadCursors.get(noteId) || 0, Number(response.data.last_read_reply_id)));
      const note = privateNoteFor(staffId, date);
      if (!note || Number(note.id) !== noteId) return;
      if (!applyPrivateReplyCounts(note, response.data)) {
        // Preserve a newer live count until we can get its matching read state.
        loadMonth(state.month, { liveUpdate: true, preserveScroll: true });
        return;
      }
      if (ui.privateNoteDialog.open && privateThread.noteId === noteId) {
        updatePrivateReplyControl(app.querySelector('[data-private-note-replies-toggle]'), note);
      }
      if (ui.entryPrivatePanel?.dataset.staffId === String(staffId) && ui.entryPrivatePanel.dataset.date === date) {
        updatePrivateReplyControl(ui.entryPrivatePanel.querySelector('[data-open-private-note-replies]'), note);
      }
    } catch (error) {
      if (ui.privateNoteDialog.open && privateThread.noteId === noteId && ui.privateReplies.open
        && (privateReadCursors.get(noteId) || 0) < throughId) {
        setPrivateReplyStatus('Replies loaded, but their read status could not be saved. Reopen the replies to retry.', true);
        if (ui.privateReplyRetry) ui.privateReplyRetry.hidden = false;
      }
    } finally {
      if (privateReadRequests.get(noteId) === throughId) privateReadRequests.delete(noteId);
    }
  }

  async function loadPrivateReplies({ refresh = false } = {}) {
    if (!privateThread.noteId || privateThread.stale || privateThread.busy || privateThread.savingNote || !ui.privateNoteDialog?.open) return;
    privateThread.controller?.abort();
    const controller = new AbortController();
    privateThread.controller = controller;
    const sequence = ++privateThread.sequence;
    const { staffId, date, noteId } = privateThread;
    if (!refresh) setPrivateReplyStatus('Loading replies…');
    if (ui.privateReplyRetry) ui.privateReplyRetry.hidden = true;
    try {
      const query = new URLSearchParams({ staff_id: staffId, date, note_id: noteId });
      const response = await hub.api(`/api/rota/private-note/replies?${query}`, { signal: controller.signal });
      if (sequence !== privateThread.sequence || !ui.privateNoteDialog.open || Number(response.data.note_id) !== privateThread.noteId) return;
      applyPrivateDiscussion(response.data);
      setPrivateReplyStatus('');
      acknowledgePrivateReplies(response.data);
    } catch (error) {
      if (error.name === 'AbortError' || sequence !== privateThread.sequence) return;
      setPrivateReplyStatus(error.message, true);
      if (ui.privateReplyRetry) ui.privateReplyRetry.hidden = false;
    }
  }

  async function sendPrivateReply() {
    if (!privateThread.noteId || privateThread.stale || privateThread.busy || privateThread.savingNote) return;
    const content = ui.privateReplyInput?.value.trim() || '';
    if (!content || !ui.privateReplyInput.reportValidity()) return;
    const { staffId, date, noteId } = privateThread;
    privateThread.controller?.abort();
    const sequence = ++privateThread.sequence;
    privateThread.busy = true;
    updatePrivateNoteBusy();
    setPrivateReplyStatus('');
    try {
      const response = await hub.api('/api/rota/private-note/replies', {
        method: 'POST', body: { staff_id: staffId, date, note_id: noteId, content },
      });
      const note = privateNoteFor(staffId, date);
      if (note && Number(note.id) === Number(response.data.note_id)) applyPrivateReplyCounts(note, response.data);
      if (sequence !== privateThread.sequence || !ui.privateNoteDialog.open || privateThread.noteId !== noteId) return;
      applyPrivateDiscussion(response.data);
      ui.privateReplyInput.value = '';
      if (ui.privateReplyRetry) ui.privateReplyRetry.hidden = true;
      setPrivateReplyStatus('Reply sent.');
      acknowledgePrivateReplies(response.data);
      ui.privateReplyInput.focus();
    } catch (error) {
      if (sequence === privateThread.sequence && ui.privateNoteDialog.open) setPrivateReplyStatus(error.message, true);
    } finally {
      privateThread.busy = false;
      updatePrivateNoteBusy();
      if (sequence !== privateThread.sequence && ui.privateReplies?.open) loadPrivateReplies({ refresh: true });
    }
  }

  async function savePrivateNote({ remove = false } = {}) {
    const form = ui.privateNoteForm;
    if (!form || privateThread.busy || privateThread.savingNote || privateThread.stale) return;
    const staffId = Number(form.elements.namedItem('staff_id').value);
    const date = form.elements.namedItem('date').value;
    const content = remove ? '' : form.elements.namedItem('content').value;
    if (!remove && !form.reportValidity()) return;
    const sequence = privateThread.sequence;
    privateThread.savingNote = true;
    privateThread.controller?.abort();
    updatePrivateNoteBusy();
    try {
      const response = await hub.api('/api/rota/private-note', {
        method: 'POST',
        body: { staff_id: staffId, date, content },
      });
      state.data.private_notes ||= {};
      const key = cellKey(staffId, date);
      if (response.note.deleted) delete state.data.private_notes[key];
      else state.data.private_notes[key] = response.note;
      renderCell(key);
      if (sequence === privateThread.sequence) hub.closeDialog(ui.privateNoteDialog);
      hub.toast(response.note.deleted ? 'Private note deleted' : 'Private note saved', `${staffForDate(staffId, date)?.display_name || 'Rota position'} · ${formatDate(date)}`);
    } catch (error) {
      hub.toast(remove ? 'Private note was not deleted' : 'Private note was not saved', error.message, 'error', 5500);
    } finally {
      privateThread.savingNote = false;
      updatePrivateNoteBusy();
    }
  }

  function updateSuggestedCode() {
    const form = ui.entryForm;
    const codeInput = form.elements.namedItem('display_code');
    if (codeInput.dataset.manual === 'true') return;
    const typeCode = form.elements.namedItem('type_code').value;
    if (!typeCode) { codeInput.value = ''; return; }
    const base = typeDisplayCode(typeCode);
    if (form.elements.namedItem('shift_swap').checked) codeInput.value = `${base}/SS`.slice(0, 12);
    else if (form.elements.namedItem('pattern_changed').checked) codeInput.value = `${base}/CS`.slice(0, 12);
    else if (form.elements.namedItem('extra_duty').checked) codeInput.value = `${base}/E`.slice(0, 12);
    else if (form.elements.namedItem('pending_confirmation').checked) codeInput.value = `${base}/?`.slice(0, 12);
    else codeInput.value = base;
  }

  async function submitEntryForm({ clear = false } = {}) {
    if (!canEdit) return;
    if (trackedHours.busy) return;
    if (state.historyBusy) {
      hub.toast('Please wait', 'The previous undo or redo is still being saved.', 'error', 3500);
      return;
    }
    const form = ui.entryForm;
    const saveButton = form.querySelector('[type="submit"]');
    saveButton.disabled = true;
    const staffId = Number(form.elements.namedItem('staff_id').value);
    const date = form.elements.namedItem('date').value;
    const mode = form.elements.namedItem('entry_mode').value;
    const payload = clear
      ? { staff_id: staffId, date, kind: 'clear' }
      : mode === 'text'
        ? {
          staff_id: staffId,
          date,
          kind: 'text',
          text: form.elements.namedItem('cell_text').value,
          ...formattingFromForm(form, { colour: 'cell_text_color', size: 'cell_text_size_px', bold: 'cell_text_bold', italic: 'cell_text_italic', underline: 'cell_text_underline', align: 'cell_text_align' }),
        }
        : {
          staff_id: staffId,
          date,
          kind: 'shift',
          type_code: form.elements.namedItem('type_code').value,
          ...workingHoursPayload(),
          display_code: form.elements.namedItem('display_code').value,
          text_size_px: form.elements.namedItem('text_size_px').value === '' ? null : Number(form.elements.namedItem('text_size_px').value),
          wrap_text: form.elements.namedItem('wrap_text').checked,
          note: form.elements.namedItem('note').value,
          confirmed: form.elements.namedItem('confirmed').checked,
          extra_duty: form.elements.namedItem('extra_duty').checked,
          shift_swap: form.elements.namedItem('shift_swap').checked,
          pattern_changed: form.elements.namedItem('pattern_changed').checked,
          pending_confirmation: form.elements.namedItem('pending_confirmation').checked,
          ...(app.dataset.observer === 'true' ? {} : { sick_leave_counted: form.elements.namedItem('type_code').value === 'S' && Boolean(form.elements.namedItem('sick_leave_counted')?.checked) }),
        };
    const key = form.dataset.cellKey;
    const previous = state.data.cell_notes?.[key] || state.data.entries[key] || null;
    const leaveToggle = form.elements.namedItem('leave_counted');
    if (payload.kind === 'shift' && leaveToggle && !leaveToggle.disabled && !leaveToggle.closest('[data-rota-annual-leave]').hidden
        && leaveToggle.checked !== isCountedLeave(leaveToggle.dataset.savedState)) {
      payload.leave_counted = leaveToggle.checked;
    }
    if (payload.kind === 'shift') {
      for (const link of shiftLinks) {
        if (link.panel.hidden || !link.draft) continue;
        const savedId = Number(link.draft.saved?.id) || null;
        const targetId = Number(link.draft.target?.id) || null;
        if (savedId !== targetId) {
          payload[`${link.kind}_link_id`] = targetId;
          payload[`previous_${link.kind}_link_id`] = savedId;
        }
      }
    }
    const version = (state.saving.get(key) || 0) + 1;
    state.saving.set(key, version);
    updateHistoryUi();
    ui.grid.querySelector(`[data-cell-key="${escapeSelector(key)}"]`)?.classList.add('cell-saving');
    try {
      const response = await hub.api('/api/rota/cell', { method: 'POST', body: payload });
      if (state.saving.get(key) !== version) return;
      applyCellResult(key, response.cell);
      state.saving.delete(key);
      recordHistory({ key, staffId: payload.staff_id, date: payload.date, before: previous, after: response.cell });
      renderCell(key);
      recalculateCounts();
      hub.closeDialog(ui.entryDialog);
      if (previous?.swap_link?.id !== response.cell.swap_link?.id || previous?.do_link?.id !== response.cell.do_link?.id
          || previous?.linked_dos?.length !== response.cell.linked_dos?.length) {
        loadMonth(state.month, { liveUpdate: true, preserveScroll: true });
      }
      hub.toast(response.cell.deleted ? 'Cell cleared' : (response.cell.kind === 'text' ? 'Text note saved' : 'Shift saved'), `${staffForDate(payload.staff_id, payload.date)?.display_name || 'Rota position'} · ${formatDate(payload.date)}${response.cell.sick_leave_counted ? ' · Counts as 1 sick-leave day' : ''}`);
    } catch (error) {
      hub.toast('Rota cell was not saved', error.message, 'error', 5000);
    } finally {
      if (state.saving.get(key) === version) state.saving.delete(key);
      ui.grid.querySelector(`[data-cell-key="${escapeSelector(key)}"]`)?.classList.remove('cell-saving');
      updateHistoryUi();
      saveButton.disabled = false;
    }
  }

  function setNoteRowsBusy(busy) {
    state.noteRowsBusy = busy;
    app.querySelectorAll('[data-add-day-note-row], [data-remove-day-note-row]').forEach((button) => { button.disabled = busy; });
    ui.dayNoteForm.querySelectorAll('[type="submit"], [data-clear-note]').forEach((button) => { button.disabled = busy; });
    app.querySelectorAll('[data-resize-note-row]').forEach(handle => handle.setAttribute('aria-disabled', String(busy)));
    app.querySelectorAll('[data-rename-note-row]').forEach(name => name.setAttribute('aria-disabled', String(busy)));
  }

  function renderNoteRows() {
    renderGrid({ live: true, sameGeometry: true });
    scheduleFitMonthLayout();
    scheduleStickyMeasure();
  }

  async function animateNoteRow(rowId, opening) {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const elements = [...app.querySelectorAll(`[data-note-row-id="${rowId}"]`)];
    const measurements = elements.map((element) => {
      const style = getComputedStyle(element);
      return { element, height: element.getBoundingClientRect().height, top: style.paddingTop, bottom: style.paddingBottom };
    });
    await Promise.all(measurements.map(({ element, height, top, bottom }) => {
      if (!element.animate) return Promise.resolve();
      const collapsed = { height: '0px', minHeight: '0px', maxHeight: '0px', paddingTop: '0px', paddingBottom: '0px', opacity: 0 };
      const expanded = { height: `${height}px`, minHeight: `${height}px`, maxHeight: `${height}px`, paddingTop: top, paddingBottom: bottom, opacity: 1 };
      return element.animate(opening ? [collapsed, expanded] : [expanded, collapsed], {
        duration: 210, easing: 'cubic-bezier(.22,1,.36,1)', fill: opening ? 'none' : 'forwards',
      }).finished.catch(() => {});
    }));
  }

  async function addDayNoteRow() {
    if (!canEdit || state.noteRowsBusy || !state.data) return;
    const month = state.month;
    setNoteRowsBusy(true);
    try {
      const response = await hub.api('/api/rota/day-note-rows', { method: 'POST', body: { month } });
      if (state.month === month) {
        state.data.day_note_rows ||= [];
        response.row.notes = { ...response.row.notes };
        state.data.day_note_rows.push(response.row);
        renderNoteRows();
        await animateNoteRow(response.row.id, true);
      }
      hub.toast('Day-details row added', 'Select a date in the new row to add a note.');
    } catch (error) {
      hub.toast('Could not add row', error.message, 'error', 5000);
    } finally { setNoteRowsBusy(false); }
  }

  async function removeDayNoteRow(rowId) {
    const row = noteRowFor(rowId);
    if (!canEdit || state.noteRowsBusy || !row) return;
    const hasRepeats = Object.keys(state.data.day_note_repeat_sources || {}).some(key => key.startsWith(`${rowId}:`));
    const confirmed = await hub.confirm({
      title: `Remove ${row.display_name}?`,
      message: hasRepeats ? 'This removes this row and its notes, including their repeat schedules.' : 'This removes this additional row and all its notes for this month.',
      confirmLabel: 'Remove row', danger: true,
    });
    if (!confirmed || state.noteRowsBusy) return;
    setNoteRowsBusy(true);
    try {
      await hub.api(`/api/rota/day-note-rows/${rowId}/remove`, { method: 'POST', body: {} });
      await animateNoteRow(rowId, false);
      state.data.day_note_rows = (state.data.day_note_rows || []).filter((item) => item.id !== rowId);
      for (const key of Object.keys(state.data.day_note_repeat_sources || {})) {
        if (key.startsWith(`${rowId}:`)) delete state.data.day_note_repeat_sources[key];
      }
      renderNoteRows();
      hub.toast('Day-details row removed', 'The remaining rota is unchanged.');
    } catch (error) {
      hub.toast('Could not remove row', error.message, 'error', 5000);
    } finally { setNoteRowsBusy(false); }
  }

  function openDayNote(date, rowId = 0, { dateSettings = false } = {}) {
    if (!canManage) return;
    const row = rowId ? noteRowFor(rowId) : null;
    const visibleSettings = daySettingsFor(date, rowId);
    const origin = dayRepeatSource(`${rowId}:${date}`);
    const series = dateSettings ? origin : dayRepeatSource(visibleSettings?.repeat_source) || origin;
    const anchorDate = series?.shift_date || date;
    if (rowId && (!row || !anchorDate.startsWith(row.month_start.slice(0, 7)))) return;
    const occurrence = !dateSettings && series && visibleSettings?.occurrence_date ? visibleSettings : null;
    dayNoteEdit = { date, rowId, row, series, occurrence, settings: dateSettings && visibleSettings?.repeat_source ? null : visibleSettings,
      occurrenceOnly: false, drafts: new Map() };
    const form = ui.dayNoteForm;
    form.reset();
    dayRepeatScope?.set(Boolean(occurrence), occurrence?.occurrence_changed);
    fillDayNoteEditor();
    hub.showDialog(ui.dayNoteDialog);
    window.setTimeout(() => form.elements.namedItem('note').focus(), 20);
  }

  function rememberDayNoteDraft() {
    const form = ui.dayNoteForm;
    const fields = dayNoteDraftFields.map(name => {
      const input = form.elements.namedItem(name);
      return [name, input.type === 'checkbox' ? input.checked : input.value];
    });
    dayNoteEdit.drafts.set(dayNoteEdit.occurrenceOnly, { fields, colour: form.elements.namedItem('background_color').value,
      textColourInherited: form.elements.namedItem('note_text_color').dataset.textColourInherited, schedule: dayRepeat?.read() });
  }

  function fillDayNoteEditor() {
    const { date, rowId, row, series, occurrence, drafts } = dayNoteEdit;
    const only = Boolean(occurrence && dayRepeatScope?.onlyOccurrence());
    dayNoteEdit.occurrenceOnly = only;
    const draft = drafts.get(only);
    const form = ui.dayNoteForm;
    const settings = (only ? occurrence : series || dayNoteEdit.settings) || {};
    const anchorDate = only ? occurrence.occurrence_start : (series?.shift_date || date);
    const editHoliday = !only && !rowId && anchorDate === date;
    const holiday = editHoliday ? holidayFor(date) : null;
    form.dataset.editingRepeat = String(Boolean(series));
    form.dataset.editHoliday = String(editHoliday);
    form.elements.namedItem('date').value = anchorDate;
    form.elements.namedItem('row_id').value = rowId || '';
    form.querySelector('[type="submit"]').textContent = only ? 'Save occurrence' : (series ? 'Save series' : (rowId ? 'Save note' : 'Save day'));
    ui.dayColourPicker?.setAttribute('aria-label', rowId ? 'Choose a background colour for this note' : 'Choose a custom colour for this day');
    const reminderLink = app.querySelector('[data-day-reminder]');
    if (reminderLink) {
      reminderLink.href = reminderUrlFor(date);
    }
    form.elements.namedItem('note').value = settings.note || '';
    const noteEnd = only ? occurrence.occurrence_end : (dayNoteEnd({ ...settings, shift_date: anchorDate }) || anchorDate);
    const noteEndInput = form.elements.namedItem('note_ends_on');
    noteEndInput.min = anchorDate;
    noteEndInput.value = noteEnd;
    const noteTextColour = form.elements.namedItem('note_text_color');
    noteTextColour.dataset.textColourInherited = String(!settings.note_text_color);
    noteTextColour.value = settings.note_text_color || noteTextColour.defaultValue;
    form.elements.namedItem('note_font_size_px').value = settings.note ? (settings.note_font_size_px ?? '') : textSizeRange('day').default;
    form.elements.namedItem('note_font_size_px').dataset.currentSize = settings.note_font_size_px || '';
    refreshTextSizeControls();
    form.elements.namedItem('note_bold').checked = Boolean(settings.note_bold);
    form.elements.namedItem('note_italic').checked = Boolean(settings.note_italic);
    form.elements.namedItem('note_underline').checked = Boolean(settings.note_underline);
    form.elements.namedItem('note_align').value = settings.note_align || 'center';
    setDayColourControl(draft?.colour ?? ((only ? settings.occurrence_background_color : settings.background_color) || ''));
    form.querySelector('.bank-holiday-switch').hidden = !editHoliday;
    form.elements.namedItem('bank_holiday').checked = Boolean(holiday);
    form.elements.namedItem('bank_holiday_title').value = holiday?.title || 'Bank holiday';
    if (draft) {
      for (const [name, value] of draft.fields) {
        const input = form.elements.namedItem(name);
        if (input.type === 'checkbox') input.checked = value;
        else input.value = value;
      }
      noteTextColour.dataset.textColourInherited = draft.textColourInherited;
    }
    app.querySelector('[data-bank-holiday-title-wrap]').hidden = !editHoliday || !form.elements.namedItem('bank_holiday').checked;
    app.querySelector('[data-day-note-kicker]').textContent = rowId ? 'ADDITIONAL NOTES' : 'DAY SETTINGS';
    app.querySelector('[data-day-note-title]').textContent = rowId ? `${row.display_name} · ${formatDate(date)}` : formatDate(date);
    app.querySelector('[data-day-note-description]').textContent = only
      ? `Editing the occurrence on ${formatDate(anchorDate, { day: 'numeric', month: 'long', year: 'numeric' })}.`
      : series
      ? `Series starts ${formatDate(anchorDate, { day: 'numeric', month: 'long', year: 'numeric' })}. Edits apply to every occurrence.`
      : (rowId ? 'Add information for this row.' : 'Mark a Bank Holiday, colour the date, and add information for the whole team.');
    app.querySelector('[data-day-colour-title]').textContent = rowId ? 'Note background' : 'Custom day colour';
    app.querySelector('[data-day-colour-description]').textContent = rowId
      ? 'Tints only this note or block, without colouring the date or other rows.'
      : 'Tints this date’s header and rota column without covering shift colours.';
    app.querySelector('[data-day-note-range-description]').textContent = rowId
      ? 'Show this note across consecutive dates in this additional row.'
      : 'Show this one note across consecutive dates; each date keeps its own colour and holiday setting.';
    app.querySelector('[data-note-count]').textContent = String(form.elements.namedItem('note').value.length);
    const clearButton = app.querySelector('[data-clear-note]');
    clearButton.hidden = !series && !settings.note;
    clearButton.textContent = only ? 'Delete occurrence' : (series ? 'Delete series' : 'Clear note');
    if (dayRepeatRoot) dayRepeatRoot.hidden = only;
    dayRepeat?.set(only ? null : (draft?.schedule ?? series?.repeat_schedule));
    updateDayNoteRangeControl();
    updateTextFormatPreview('day');
    calendarDaySettings?.open(date, Boolean(rowId) || !editHoliday || state.data.can_view_event_calendar === false);
  }

  function updateDayNoteRangeControl() {
    const form = ui.dayNoteForm;
    const input = form?.elements.namedItem('note_ends_on');
    const start = form?.elements.namedItem('date')?.value || '';
    if (!input || !start) return;
    input.min = start;
    input.max = dayNoteEdit?.occurrenceOnly ? addDays(start, 31) : lastDateOfMonth(start.slice(0, 7));
    if (!input.value || input.value < start) input.value = start;
    if (input.value > input.max) input.value = input.max;
    const dayCount = Math.round((new Date(`${input.value}T12:00:00`) - new Date(`${start}T12:00:00`)) / 86400000) + 1;
    if (ui.dayNoteRangeSummary) {
      ui.dayNoteRangeSummary.textContent = dayCount === 1
        ? 'Single-day entry'
        : `${dayCount}-day block · ${formatDate(start, { day: 'numeric', month: 'short' })}–${formatDate(input.value, { day: 'numeric', month: 'short' })}`;
    }
    if (ui.dayNoteSingle) ui.dayNoteSingle.disabled = dayCount === 1;
  }

  async function saveDayNote(clear = false) {
    if (state.noteRowsBusy) return;
    const form = ui.dayNoteForm;
    const editingRepeat = form.dataset.editingRepeat === 'true';
    const occurrenceOnly = dayNoteEdit?.occurrenceOnly;
    const occurrence = occurrenceOnly ? dayNoteEdit.occurrence : null;
    if (clear && editingRepeat && !await hub.confirm({
      title: occurrenceOnly ? 'Delete this occurrence?' : 'Delete this series?',
      message: occurrenceOnly ? `Remove the entry on ${formatDate(occurrence.occurrence_start)}?` : 'Remove the repeating entry and all its occurrences from the Rota?',
      confirmLabel: occurrenceOnly ? 'Delete occurrence' : 'Delete series', danger: true,
    })) return;
    if (state.noteRowsBusy) return;
    const rowId = Number(form.elements.namedItem('row_id').value) || 0;
    const visibleDate = form.elements.namedItem('date').value;
    const date = occurrenceOnly ? dayNoteEdit.series.shift_date : visibleDate;
    const note = clear ? '' : form.elements.namedItem('note').value;
    const bankHoliday = form.elements.namedItem('bank_holiday').checked;
    const bankHolidayTitle = form.elements.namedItem('bank_holiday_title').value.trim() || 'Bank holiday';
    const backgroundColor = clear && editingRepeat ? '' : form.elements.namedItem('background_color').value;
    const noteEndsOn = form.elements.namedItem('note_ends_on').value || visibleDate;
    const schedule = clear ? { repeat_rule: 'none' } : dayRepeat?.read();
    const formatting = formattingFromForm(form, { colour: 'note_text_color', size: 'note_font_size_px', bold: 'note_bold', italic: 'note_italic', underline: 'note_underline', align: 'note_align' });
    const month = state.month;
    let refresh = false;
    setNoteRowsBusy(true);
    try {
      const response = await hub.api('/api/rota/day', {
        method: 'POST',
        body: {
          date,
          note,
          note_ends_on: noteEndsOn,
          background_color: backgroundColor,
          note_text_color: formatting.text_color,
          note_font_size_px: formatting.font_size_px,
          note_bold: formatting.is_bold,
          note_italic: formatting.is_italic,
          note_underline: formatting.is_underline,
          note_align: formatting.text_align,
          ...(occurrenceOnly ? { occurrence_date: occurrence.occurrence_date, occurrence_start: occurrence.occurrence_start, remove_occurrence: clear }
            : (schedule ? { repeat_schedule: schedule, editing_repeat: editingRepeat } : {})),
          ...(rowId ? { row_id: rowId } : (form.dataset.editHoliday === 'true' && !(clear && editingRepeat)
            ? { bank_holiday: bankHoliday, bank_holiday_title: bankHolidayTitle } : {})),
        },
      });
      if (state.month !== month) return;
      refresh = response.repeat_changed || Object.keys(state.data.day_note_repeat_sources || {}).length > 0;
      if (!refresh) {
        state.data.day_notes ||= {};
        const notes = dayNotesFor(rowId);
        if (response.day_note.deleted) delete notes[date];
        else notes[date] = response.day_note;
        (response.absorbed_day_notes || []).forEach((absorbed) => {
          if (absorbed.deleted) delete notes[absorbed.shift_date];
          else notes[absorbed.shift_date] = absorbed;
        });
        if (!rowId) {
          state.data.bank_holidays ||= {};
          if (response.bank_holiday.deleted) delete state.data.bank_holidays[date];
          else state.data.bank_holidays[date] = response.bank_holiday;
          [state.data.days, state.data.calendar_days || []].forEach((days) => {
            const day = days.find((item) => item.date === date);
            if (day) {
              day.bank_holiday = !response.bank_holiday.deleted;
              day.bank_holiday_title = response.bank_holiday.title || '';
            }
          });
        }
        renderNoteRows();
      }
      hub.closeDialog(ui.dayNoteDialog);
      const savedEnd = response.day_note.note_ends_on || visibleDate;
      const savedRange = note && savedEnd > visibleDate ? `${formatDate(visibleDate)}–${formatDate(savedEnd)}` : formatDate(visibleDate);
      const title = occurrenceOnly ? (clear ? 'Occurrence deleted' : 'Occurrence saved')
        : (clear && editingRepeat ? 'Series deleted' : (response.repeat_changed ? 'Repeat schedule saved' : (rowId ? 'Additional note saved' : 'Day settings saved')));
      const changes = clear && editingRepeat ? savedRange : `${savedRange}${bankHoliday ? ` · ${bankHolidayTitle}` : ''}${backgroundColor ? ` · ${backgroundColor}` : ''}`;
      hub.toast(title, changes);
    } catch (error) {
      hub.toast('Day settings were not saved', error.message, 'error', 5000);
    } finally { setNoteRowsBusy(false); }
    if (refresh && state.month === month) await loadMonth(month, { preserveScroll: true, liveUpdate: true });
  }

  async function saveMonthSettings() {
    const form = ui.publishForm;
    const status = form.elements.namedItem('status').value;
    const announcement = form.elements.namedItem('announcement').value;
    const button = form.querySelector('[type="submit"]');
    button.disabled = true;
    try {
      const response = await hub.api('/api/rota/month', { method: 'POST', body: { month: state.month, status, announcement } });
      state.data.month_record = { ...state.data.month_record, ...response.month_record };
      renderHeader();
      hub.closeDialog(ui.publishDialog);
      hub.toast(status === 'published' ? 'Rota published' : 'Rota returned to draft', state.data.label);
    } catch (error) {
      hub.toast('Month settings were not saved', error.message, 'error', 5000);
    } finally {
      button.disabled = false;
    }
  }

  function renderShiftTypeList(selectedId = state.shiftTypeSelectionId) {
    if (!ui.shiftTypeList || !state.data) return;
    ui.shiftTypeList.replaceChildren();
    state.data.shift_types.forEach((type) => {
      const item = create('button', `shift-type-list-item${Number(selectedId) === type.id ? ' selected' : ''}`);
      item.type = 'button';
      item.dataset.shiftTypeId = String(type.id);
      item.setAttribute('aria-pressed', Number(selectedId) === type.id ? 'true' : 'false');

      const swatch = create('span', 'shift-type-list-swatch');
      swatch.style.setProperty('--type-bg', type.color);
      swatch.style.setProperty('--type-fg', type.text_color);
      swatch.append(create('strong', '', typeDisplayCode(type.code)));

      const copy = create('span', 'shift-type-list-copy');
      copy.append(
        create('strong', '', type.name),
        create('small', '', ROTA_EFFECTS[type.rota_effect]?.label || ROTA_EFFECTS.none.label)
      );
      item.append(swatch, copy, create('span', 'shift-type-list-arrow', '›'));
      ui.shiftTypeList.append(item);
    });

    const clear = create('div', 'shift-type-list-item protected-shift-type');
    const swatch = create('span', 'shift-type-list-swatch clear-swatch');
    swatch.append(create('strong', '', 'CLEAR'));
    const copy = create('span', 'shift-type-list-copy');
    copy.append(create('strong', '', 'No shift'), create('small', '', 'Protected system action'));
    clear.append(swatch, copy, create('span', 'protected-badge', 'LOCKED'));
    ui.shiftTypeList.append(clear);
  }

  function updateShiftTypePreview() {
    if (!ui.shiftTypeForm || !ui.shiftTypePreview) return;
    const code = ui.shiftTypeForm.elements.namedItem('code').value.trim().toUpperCase() || 'CODE';
    const name = ui.shiftTypeForm.elements.namedItem('name').value.trim() || 'Shift type name';
    const color = ui.shiftTypeForm.elements.namedItem('color').value.toUpperCase();
    const textColor = ui.shiftTypeForm.elements.namedItem('text_color').value.toUpperCase();
    const effect = ui.shiftTypeForm.elements.namedItem('rota_effect').value;
    ui.shiftTypePreview.style.setProperty('--preview-bg', color);
    ui.shiftTypePreview.style.setProperty('--preview-fg', textColor);
    ui.shiftTypePreview.replaceChildren(create('strong', '', code === 'XXN' ? 'XX' : code), create('small', '', name));
    if (ui.shiftEffectHelp) ui.shiftEffectHelp.textContent = ROTA_EFFECTS[effect]?.help || ROTA_EFFECTS.none.help;
    app.querySelector('[data-shift-colour-output]').textContent = color;
    app.querySelector('[data-shift-text-colour-output]').textContent = textColor;
  }

  function selectShiftType(type = null) {
    if (!ui.shiftTypeForm) return;
    const form = ui.shiftTypeForm;
    form.reset();
    state.shiftTypeSelectionId = type?.id || null;
    form.elements.namedItem('id').value = type?.id || '';
    form.elements.namedItem('code').value = type?.code || '';
    form.elements.namedItem('code').setCustomValidity('');
    form.elements.namedItem('name').value = type?.name || '';
    form.elements.namedItem('rota_effect').value = type?.rota_effect || 'none';
    form.elements.namedItem('color').value = (type?.color || '#DCE7F4').toLowerCase();
    form.elements.namedItem('text_color').value = (type?.text_color || '#14263B').toLowerCase();
    const nextOrder = Math.min(32000, Math.max(0, ...state.data.shift_types.map((item) => Number(item.sort_order) || 0)) + 10);
    form.elements.namedItem('sort_order').value = type?.sort_order ?? nextOrder;
    app.querySelector('[data-shift-type-form-kicker]').textContent = type ? 'EDIT SHIFT TYPE' : 'ADD SHIFT TYPE';
    app.querySelector('[data-shift-type-form-title]').textContent = type ? `${type.name} · ${typeDisplayCode(type.code)}` : 'Create a new choice';
    app.querySelector('[data-delete-shift-type]').hidden = !type;
    renderShiftTypeList(state.shiftTypeSelectionId);
    updateShiftTypePreview();
    if (!type) window.setTimeout(() => form.elements.namedItem('code').focus(), 30);
  }

  function openShiftTypeManager() {
    if (!canManage || !ui.shiftTypeDialog) return;
    const selected = state.data.shift_types.find((type) => type.id === Number(state.shiftTypeSelectionId))
      || state.data.shift_types[0]
      || null;
    selectShiftType(selected);
    hub.showDialog(ui.shiftTypeDialog);
  }

  async function saveShiftType() {
    const form = ui.shiftTypeForm;
    if (!form?.reportValidity()) return;
    const id = Number(form.elements.namedItem('id').value) || null;
    const payload = {
      code: form.elements.namedItem('code').value.trim().toUpperCase(),
      name: form.elements.namedItem('name').value.trim(),
      rota_effect: form.elements.namedItem('rota_effect').value,
      sort_order: Number(form.elements.namedItem('sort_order').value),
      color: form.elements.namedItem('color').value.toUpperCase(),
      text_color: form.elements.namedItem('text_color').value.toUpperCase(),
    };
    const button = form.querySelector('[data-save-shift-type]');
    const originalLabel = button.textContent;
    button.disabled = true;
    button.textContent = 'Saving…';
    try {
      const response = await hub.api(id ? `/api/rota/shift-types/${id}` : '/api/rota/shift-types', {
        method: 'POST',
        body: payload,
      });
      state.shiftTypeSelectionId = response.shift_type.id;
      clearHistory();
      await loadMonth(state.month, { preserveScroll: true, liveUpdate: true });
      selectShiftType(state.data.shift_types.find((type) => type.id === response.shift_type.id) || null);
      hub.toast(id ? 'Shift type updated' : 'Shift type added', `${response.shift_type.name} · ${typeDisplayCode(response.shift_type.code)}`);
    } catch (error) {
      hub.toast('Shift type was not saved', error.message, 'error', 5000);
    } finally {
      button.disabled = false;
      button.textContent = originalLabel;
    }
  }

  async function deleteShiftType() {
    const id = Number(ui.shiftTypeForm?.elements.namedItem('id').value);
    const type = state.data.shift_types.find((item) => item.id === id);
    if (!type) return;
    const accepted = await hub.confirm({
      title: `Delete ${type.name}?`,
      message: 'It will disappear from the Rota Key and future editing. Existing rota cells keep their colour, meaning and history.',
      confirmLabel: 'Delete shift type',
      danger: true,
    });
    if (!accepted) return;
    const button = app.querySelector('[data-delete-shift-type]');
    button.disabled = true;
    try {
      await hub.api(`/api/rota/shift-types/${id}/archive`, { method: 'POST', body: {} });
      state.shiftTypeSelectionId = null;
      clearHistory();
      await loadMonth(state.month, { preserveScroll: true, liveUpdate: true });
      selectShiftType(state.data.shift_types[0] || null);
      hub.toast('Shift type deleted', `${type.name} was removed from the Rota Key.`);
    } catch (error) {
      hub.toast('Shift type was not deleted', error.message, 'error', 5000);
    } finally {
      button.disabled = false;
    }
  }

  function openStaffDialog() {
    if (!canManage) return;
    renderStaffList();
    setAddStaffTab(app.querySelector('[data-add-tab].active')?.dataset.addTab || 'account');
    hub.showDialog(ui.staffDialog);
    loadTemporaryStaff({ force: true });
  }

  function defaultNewPositionDate() {
    return state.month === currentMonth() ? localDateString() : `${state.month}-01`;
  }

  function temporaryOptionLabel(member) {
    const description = String(member.description || '').replace(/\s+/g, ' ').trim();
    return `${member.display_name} · #${member.id}${description ? ` · ${description.slice(0, 80)}` : ''}`;
  }

  function temporaryHistoryLabel(member) {
    const periods = member.assignments || [];
    const latest = periods.at(-1);
    return latest
      ? `${periods.length} cover period${periods.length === 1 ? '' : 's'} · Latest: ${formatDate(latest.starts_on, { day: 'numeric', month: 'long', year: 'numeric' })}–${latest.ends_on ? formatDate(latest.ends_on, { day: 'numeric', month: 'long', year: 'numeric' }) : 'ongoing'}${member.active === false ? ' · Archived' : ''}`
      : 'No previous cover dates';
  }

  async function loadTemporaryStaff({ force = false } = {}) {
    if (!canManage || !state.data?.temporary_staff_enabled) return false;
    if (state.temporaryStaffRequest) {
      const loaded = await state.temporaryStaffRequest;
      if (!force) return loaded;
    } else if (!force && state.temporaryStaff !== null) return true;
    const status = app.querySelector('[data-temporary-catalog-status]');
    const retry = app.querySelector('[data-refresh-temporary-staff]');
    if (status) status.textContent = 'Loading previous temporary staff…';
    if (retry) retry.hidden = true;
    ui.temporaryReuse.disabled = true;
    state.temporaryStaffRequest = (async () => {
      try {
        const response = await hub.api('/api/rota/staff/temporary');
        state.temporaryStaff = response.staff;
        const selected = ui.temporaryReuse.value;
        ui.temporaryReuse.replaceChildren(new Option('New temporary person', ''));
        state.temporaryStaff.forEach((member) => ui.temporaryReuse.append(new Option(temporaryOptionLabel(member), String(member.id))));
        ui.temporaryReuse.value = state.temporaryStaff.some((member) => String(member.id) === selected) ? selected : '';
        if (status) status.textContent = state.temporaryStaff.length
          ? 'Choose a previous person to keep their existing rota history.' : 'No previous temporary staff yet.';
        if (temporaryTabSelected()) updateTemporaryPerson();
        const edit = app.querySelector('[data-edit-staff-dialog][open] [data-edit-staff-form]');
        if (edit?.dataset.temporary === 'true') populateTemporaryLinkOptions(edit);
        return true;
      } catch (error) {
        if (status) status.textContent = `Previous staff could not be loaded: ${error.message}`;
        if (retry) retry.hidden = false;
        return false;
      } finally {
        ui.temporaryReuse.disabled = false;
        state.temporaryStaffRequest = null;
      }
    })();
    return state.temporaryStaffRequest;
  }

  function updateTemporaryDuplicateHint() {
    const form = ui.addStaffForm;
    const name = form.elements.namedItem('display_name').value.trim().toLocaleLowerCase();
    const duplicate = temporaryTabSelected() && !ui.temporaryReuse.value && Boolean(name)
      && (state.temporaryStaff || []).some((member) => member.display_name.trim().toLocaleLowerCase() === name);
    app.querySelector('[data-temporary-duplicate]').hidden = !duplicate;
    const different = form.elements.namedItem('different_person');
    different.disabled = !duplicate;
    form.elements.namedItem('description').required = duplicate && different.checked;
  }

  function updateTemporaryPerson() {
    const form = ui.addStaffForm;
    const temporary = temporaryTabSelected();
    const id = temporary ? Number(ui.temporaryReuse.value) || null : null;
    const member = (state.temporaryStaff || []).find((candidate) => candidate.id === id);
    const fields = ['display_name', 'team_label', 'description'];
    if (temporary && state.temporaryPersonId !== id) {
      if (!state.temporaryPersonId && id) {
        state.newTemporaryDraft = Object.fromEntries(fields.map((field) => [field, form.elements.namedItem(field).value]));
      }
      fields.forEach((field) => {
        form.elements.namedItem(field).value = member ? member[field] || '' : state.newTemporaryDraft?.[field] || (field === 'team_label' ? 'Temporary cover' : '');
      });
      state.temporaryPersonId = id;
    }
    // Switching tabs does not leak a previously selected identity into a new person.
    if (!temporary && state.temporaryPersonId) {
      fields.forEach((field) => { form.elements.namedItem(field).value = state.newTemporaryDraft?.[field] || (field === 'team_label' ? 'ERC team' : ''); });
      state.temporaryPersonId = null;
      ui.temporaryReuse.value = '';
    }
    app.querySelector('[data-temporary-person-fields]').hidden = !temporary;
    app.querySelector('[data-temporary-description-field]').hidden = !temporary;
    ui.temporaryReuseCard.hidden = !member || !temporary;
    fields.forEach((field) => { form.elements.namedItem(field).readOnly = Boolean(member && temporary); });
    form.elements.namedItem('display_name').required = app.querySelector('[data-account-field]').hidden && !member;
    if (member) {
      fields.forEach((field) => { form.elements.namedItem(field).value = member[field] || ''; });
      app.querySelector('[data-temporary-reuse-name]').textContent = member.display_name;
      app.querySelector('[data-temporary-reuse-periods]').textContent = temporaryHistoryLabel(member);
    }
    app.querySelector('[data-add-staff-label]').textContent = temporary
      ? (member ? 'Add cover for existing staff' : 'Add temporary cover') : 'Add to rota';
    updateTemporaryDuplicateHint();
  }

  function temporaryTabSelected() {
    return Boolean(app.querySelector('[data-add-tab="temporary"]')?.classList.contains('active'));
  }

  function createTemporaryCoverPlanner(fields) {
    const planner = {
      starts: fields.querySelector('[name="starts_on"]'), ends: fields.querySelector('[name="ends_on"]'),
      grid: fields.querySelector('[data-temporary-shift-grid]'), summary: fields.querySelector('[data-temporary-shift-summary]'), shifts: new Map(),
    };
    [planner.starts, planner.ends].forEach((field) => field.addEventListener('change', () => renderTemporaryShiftGrid(planner)));
    planner.grid.addEventListener('click', (event) => {
      const button = event.target.closest('[data-temporary-shift-date]');
      if (!button) return;
      const { temporaryShiftDate: date, effect } = button.dataset;
      if (planner.shifts.get(date) === effect) planner.shifts.delete(date);
      else planner.shifts.set(date, effect);
      button.closest('.temporary-day-tile').querySelectorAll('[data-temporary-shift-date]').forEach((option) =>
        option.setAttribute('aria-pressed', String(planner.shifts.get(date) === option.dataset.effect)));
      renderTemporaryShiftSummary(planner);
    });
    return planner;
  }

  const staffCoverPlanner = ui.temporaryFields ? createTemporaryCoverPlanner(ui.temporaryFields) : null;

  function temporaryCoverPayload(planner) {
    return { starts_on: planner.starts.value, ends_on: planner.ends.value,
      shifts: [...planner.shifts].map(([date, effect]) => ({ date, effect })) };
  }

  function renderTemporaryShiftSummary(planner) {
    const effects = [...planner.shifts.values()];
    const days = effects.filter((effect) => effect === 'day').length;
    const nights = effects.filter((effect) => effect === 'night').length;
    planner.summary.textContent = `${days} day shift${days === 1 ? '' : 's'} · ${nights} night shift${nights === 1 ? '' : 's'} selected`;
  }

  function renderTemporaryShiftGrid(planner) {
    const start = planner.starts.value;
    const end = planner.ends.value;
    planner.grid.replaceChildren();
    if (!start || !end || end < start) {
      planner.summary.textContent = 'Choose a valid period to plan shifts.';
      return;
    }
    if (planner.starts.validity.rangeUnderflow || planner.ends.validity.rangeOverflow) {
      planner.summary.textContent = 'Choose cover dates within the displayed month.';
      return;
    }
    const span = Math.round((new Date(`${end}T12:00:00`) - new Date(`${start}T12:00:00`)) / 86400000) + 1;
    if (!Number.isFinite(span) || span > 366) {
      planner.summary.textContent = 'Choose a period of 366 days or fewer.';
      return;
    }
    for (const date of planner.shifts.keys()) {
      if (date < start || date > end) planner.shifts.delete(date);
    }
    ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].forEach((label) =>
      planner.grid.append(create('span', 'temporary-weekday', label)));
    const weekdayOffset = (new Date(`${start}T12:00:00`).getDay() + 6) % 7;
    for (let index = 0; index < weekdayOffset; index += 1) {
      planner.grid.append(create('span', 'temporary-day-spacer'));
    }
    for (let date = start, index = 0; date <= end && index < 366; date = addDays(date, 1), index += 1) {
      const tile = create('div', 'temporary-day-tile');
      tile.dataset.date = date;
      tile.title = formatDate(date, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
      tile.append(create('span', 'temporary-day-date', new Date(`${date}T12:00:00`).getDate() === 1 || date === start
        ? formatDate(date, { day: 'numeric', month: 'short' })
        : String(new Date(`${date}T12:00:00`).getDate())));
      const choices = create('span', 'temporary-day-choices');
      [['day', 'D'], ['night', 'N']].forEach(([effect, label]) => {
        const button = create('button', `temporary-day-choice ${effect}`, label);
        button.type = 'button';
        button.dataset.temporaryShiftDate = date;
        button.dataset.effect = effect;
        button.setAttribute('aria-label', `${effect === 'day' ? 'Day' : 'Night'} shift on ${tile.title}`);
        button.setAttribute('aria-pressed', String(planner.shifts.get(date) === effect));
        choices.append(button);
      });
      tile.append(choices);
      planner.grid.append(tile);
    }
    renderTemporaryShiftSummary(planner);
  }

  function setAddStaffTab(tab) {
    app.querySelectorAll('[data-add-tab]').forEach((item) => {
      item.classList.toggle('active', item.dataset.addTab === tab);
      item.setAttribute('aria-pressed', String(item.dataset.addTab === tab));
    });
    const accountMode = tab === 'account';
    const temporary = tab === 'temporary';
    const form = ui.addStaffForm;
    app.querySelector('[data-account-field]').hidden = !accountMode;
    app.querySelector('[data-custom-field]').hidden = accountMode;
    app.querySelector('[data-position-start-field]').hidden = temporary;
    ui.temporaryFields.hidden = !temporary;
    form.elements.namedItem('user_id').required = accountMode;
    form.elements.namedItem('user_id').disabled = !accountMode;
    form.elements.namedItem('display_name').disabled = accountMode;
    form.elements.namedItem('position_starts_on').required = !temporary;
    form.elements.namedItem('position_starts_on').disabled = temporary;
    form.elements.namedItem('starts_on').required = temporary;
    form.elements.namedItem('starts_on').disabled = !temporary;
    form.elements.namedItem('ends_on').required = temporary;
    form.elements.namedItem('ends_on').disabled = !temporary;
    app.querySelector('[data-add-staff-tip]').textContent = temporary
      ? 'Temporary staff have no login. Reuse a previous person for more cover; their row appears only within their cover periods and past shifts stay intact.'
      : (accountMode
        ? 'Choose an account that is not already on the rota. Its new position starts on the selected date.'
        : 'Rota-only people do not get a login. Their new position starts on the selected date; earlier dates remain unchanged.');
    const labelInput = form.elements.namedItem('team_label');
    if (temporary && labelInput.value === 'ERC team') labelInput.value = 'Temporary cover';
    if (!temporary && labelInput.value === 'Temporary cover') labelInput.value = 'ERC team';
    if (temporary) {
      const startInput = form.elements.namedItem('starts_on');
      const endInput = form.elements.namedItem('ends_on');
      if (!startInput.value) startInput.value = defaultNewPositionDate();
      if (!endInput.value) endInput.value = addDays(startInput.value, 6);
      renderTemporaryShiftGrid(staffCoverPlanner);
      loadTemporaryStaff();
    } else {
      const startInput = form.elements.namedItem('position_starts_on');
      if (!startInput.value) startInput.value = defaultNewPositionDate();
    }
    updateTemporaryPerson();
  }

  function renderStaffList() {
    if (!ui.staffList || !state.data) return;
    ui.staffList.replaceChildren();
    state.data.staff.forEach((stableMember, index) => {
      const member = managementMember(stableMember);
      const cancelableChange = latestCancelablePositionChange(stableMember);
      const row = create('article', `sortable-staff-item${member.is_vacant ? ' vacant-position' : ''}${member.is_temporary ? ' temporary-position' : ''}`);
      row.draggable = true;
      row.dataset.staffId = String(member.id);
      const handle = create('button', 'sort-handle', '⋮⋮');
      handle.type = 'button';
      handle.tabIndex = -1;
      const avatar = hub.applyAvatar(create('span', 'person-avatar', initials(member)), member);
      const copy = create('span');
      copy.append(
        create('strong', '', member.display_name),
        create('br', '', ''),
        create('small', '', member.is_temporary
          ? temporaryPeriodLabel(member)
          : `${member.team_label} · ${member.user_id ? 'Account linked' : 'Rota only'}`),
      );
      if (member.is_temporary && member.description) {
        const description = create('small', 'temporary-person-description', member.description);
        description.title = member.description;
        copy.append(description);
      }
      const actions = create('span', 'staff-row-actions');
      if (cancelableChange) {
        const cancelMove = create('button', 'position-action cancel-position-action', 'Cancel move');
        cancelMove.type = 'button';
        cancelMove.title = `Cancel the position change from ${formatDate(cancelableChange.date)}`;
        cancelMove.dataset.cancelPositionChange = String(stableMember.id);
        cancelMove.dataset.effectiveDate = cancelableChange.date;
        actions.append(cancelMove);
      }
      if (member.is_vacant) {
        const fill = create('button', 'position-action fill-position-action', 'Fill');
        fill.type = 'button'; fill.title = 'Move a person into this vacant position'; fill.dataset.fillPosition = String(member.id);
        actions.append(fill);
      } else {
        const edit = create('button', '', '✎');
        edit.type = 'button'; edit.title = `Edit ${member.display_name}`; edit.dataset.editStaff = String(member.id);
        actions.append(edit);
        if (!member.is_temporary) {
          const vacate = create('button', 'position-action vacate-position-action', 'Vacate');
          vacate.type = 'button'; vacate.title = `Make ${member.display_name}’s rota position vacant`; vacate.dataset.vacatePosition = String(member.id);
          actions.append(vacate);
        }
      }
      if (!member.is_temporary) {
        const archive = create('button', '', '×');
        archive.type = 'button'; archive.title = 'Remove this rota line'; archive.dataset.archiveStaff = String(member.id);
        actions.append(archive);
      }
      row.append(handle, avatar, copy, actions);
      ui.staffList.append(row);
    });
  }

  async function addStaff(form) {
    const button = form.querySelector('[type="submit"]');
    if (button.disabled || !form.reportValidity()) return;
    const vacant = form === ui.addVacantPositionForm;
    const temporary = !vacant && temporaryTabSelected();
    const accountMode = !vacant && !temporary && !form.querySelector('[data-account-field]').hidden;
    const payload = temporary ? {
      reuse_staff_id: Number(ui.temporaryReuse.value) || null,
      display_name: form.elements.namedItem('display_name').value,
      team_label: form.elements.namedItem('team_label').value,
      description: form.elements.namedItem('description').value,
      different_person: form.elements.namedItem('different_person').checked && !form.elements.namedItem('different_person').disabled,
      ...temporaryCoverPayload(staffCoverPlanner),
    } : {
      user_id: accountMode ? Number(form.elements.namedItem('user_id').value) || null : null,
      display_name: accountMode || vacant ? '' : form.elements.namedItem('display_name').value,
      team_label: form.elements.namedItem('team_label').value,
      starts_on: form.elements.namedItem('position_starts_on').value,
      is_vacant: vacant,
    };
    if (temporary && !payload.shifts.length) {
      hub.toast('Choose shifts', 'Select at least one D or N within the temporary period.', 'error');
      return;
    }
    button.disabled = true;
    try {
      const response = await hub.api(temporary ? '/api/rota/staff/temporary' : '/api/rota/staff', { method: 'POST', body: payload });
      hub.toast(vacant ? 'Vacant Position Created' : temporary ? (response.staff.reused ? 'Temporary staff reused' : 'Temporary cover added') : 'Added to the rota', vacant
        ? `${response.staff.team_label} · From ${formatDate(payload.starts_on)}` : temporary
          ? `${response.staff.display_name} · ${response.staff.shift_count} shifts` : response.staff.display_name);
      form.reset();
      if (!vacant) {
        staffCoverPlanner.shifts.clear();
        state.temporaryPersonId = null;
        state.newTemporaryDraft = null;
        form.elements.namedItem('team_label').value = temporary ? 'Temporary cover' : 'ERC team';
        setAddStaffTab(temporary ? 'temporary' : (accountMode ? 'account' : 'custom'));
      }
      const startMonth = payload.starts_on.slice(0, 7);
      await loadMonth(startMonth, { preserveScroll: startMonth === state.month });
      if (vacant) {
        vacantPositionDisclosure.setOpen(false);
        const row = ui.staffList.querySelector(`[data-staff-id="${response.staff.id}"]`);
        row?.scrollIntoView({ block: 'nearest' });
        if (row?.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) row.animate([
          { opacity: .4, backgroundColor: '#fff0b3', transform: 'translateY(-5px)' },
          { opacity: 1, backgroundColor: getComputedStyle(row).backgroundColor, transform: 'translateY(0)' },
        ], { duration: 340, easing: 'ease-out' });
      }
      if (temporary) await loadTemporaryStaff({ force: true });
    } catch (error) {
      hub.toast(vacant ? 'Position Was Not Created' : 'Person was not added', error.message, 'error', 5000);
    } finally {
      button.disabled = false;
    }
  }

  let staffEditSession = 0;
  const canChangeCoverDates = canManage && app.dataset.observer !== 'true';

  function getStaffEditDialog() {
    let dialog = app.querySelector('[data-edit-staff-dialog]');
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.className = 'overlay-dialog small-dialog';
    dialog.dataset.editStaffDialog = '';
    dialog.innerHTML = `
      <form method="dialog" data-edit-staff-form>
        <header class="dialog-head"><div><span class="dialog-kicker">TEAM MEMBER</span><h2 data-edit-staff-title>Edit Rota Details</h2><p data-edit-staff-intro>Change how this person appears and connect their rota history to a login.</p></div><button class="dialog-close" type="button" data-local-close aria-label="Close">×</button></header>
        <div class="dialog-body"><input type="hidden" name="staff_id"><input type="hidden" name="assignment_id">
          <section class="temporary-cover-editor" data-edit-temporary-cover hidden aria-labelledby="temporary-cover-title">
            <div class="temporary-cover-heading">
              <h3 id="temporary-cover-title">Cover periods</h3>
              <button class="button ghost small" type="button" data-edit-add-cover>Add cover period</button>
              <button class="text-button danger-text temporary-cover-remove" type="button" data-edit-remove-cover hidden></button>
            </div>
            <div class="temporary-cover-columns" data-edit-cover-columns hidden aria-hidden="true"><span>From</span><span>Through</span></div>
            <div data-edit-cover-periods></div>
            <small data-edit-cover-status role="status" hidden></small><button class="text-link" type="button" data-edit-cover-retry hidden>Reload cover dates</button>
          </section>
          <label class="stacked-field" data-edit-temporary-link-field hidden><span>Link to previous temporary staff <em>Optional</em></span><select name="link_temporary_staff_id"><option value="">Keep this staff record</option></select><small>Choose the same person’s existing record to combine their cover history, not an ERC account.</small></label>
          <div class="temporary-reuse-card" data-temporary-link-preview hidden></div>
          <div class="form-grid" data-edit-staff-profile><label><span>Display name</span><input name="display_name" type="text" maxlength="255" required></label><label><span>Team label</span><input name="team_label" type="text" maxlength="100" required></label><label class="stacked-field temporary-description-field" data-edit-temporary-description hidden><span>Description <em>Optional</em></span><textarea name="description" maxlength="1000" rows="3" placeholder="Help identify this person for future cover"></textarea></label><label data-edit-staff-account-field><span>Linked ERC account <em>Optional</em></span><select name="user_id"><option value="">Rota only — no linked account</option></select><small data-staff-account-hint>Linking gives this rota person the selected account identity for connected tools such as Leave.</small></label></div>
          <aside class="form-information"><span>i</span><p data-edit-staff-help>The account follows this person through scheduled position moves. Existing rota entries and earlier position history remain in place.</p></aside>
        </div>
        <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-local-close>Cancel</button><button class="button primary" type="submit">Save changes</button></footer>
      </form>`;
    app.append(dialog);
    const editBody = dialog.querySelector('.dialog-body');
    const sizeTransition = hub.createSizeTransition(editBody);
    dialog.querySelector('[name="link_temporary_staff_id"]').addEventListener('change', () =>
      sizeTransition.change(() => updateTemporaryLinkPreview(dialog.querySelector('form'))));
    dialog.querySelectorAll('[data-local-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(dialog)));
    const editForm = dialog.querySelector('[data-edit-staff-form]');
    const coverPeriods = editForm.querySelector('[data-edit-cover-periods]');
    const onCoverDateChange = (event) => {
      const row = event.target.closest('[data-cover-period-id]');
      if (row) syncCoverDateSave(row);
    };
    coverPeriods.addEventListener('input', onCoverDateChange);
    coverPeriods.addEventListener('change', onCoverDateChange);
    coverPeriods.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && event.target.matches('input[type="date"]')) {
        event.preventDefault();
        event.target.closest('[data-cover-period-id]').querySelector('[data-save-cover-dates]').click();
      }
    });
    coverPeriods.addEventListener('click', (event) => {
      const button = event.target.closest('[data-save-cover-dates], [data-remove-cover-period]');
      if (!button) return;
      const row = button.closest('[data-cover-period-id]');
      if (button.matches('[data-remove-cover-period]')) removeTemporaryCover(editForm, button, row);
      else saveTemporaryCoverDates(editForm, row);
    });
    editForm.querySelector('[data-edit-add-cover]').addEventListener('click', () => openAddCoverPeriod(editForm));
    editForm.querySelector('[data-edit-remove-cover]').addEventListener('click', (event) => removeTemporaryCover(editForm, event.currentTarget));
    editForm.querySelector('[data-edit-cover-retry]').addEventListener('click', () => loadEditableCoverPeriods(editForm));
    dialog.addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = event.currentTarget.querySelector('form');
      const id = Number(form.elements.namedItem('staff_id').value);
      const temporary = form.dataset.temporary === 'true';
      const linkTemporaryId = temporary ? Number(form.elements.namedItem('link_temporary_staff_id').value) || null : null;
      const button = form.querySelector('[type="submit"]');
      const accountSelect = form.elements.namedItem('user_id');
      const linkedElsewhere = accountSelect.selectedOptions[0]?.dataset.linkedStaffName || '';
      let replaceExistingLink = false;
      if (linkTemporaryId) {
        const target = (state.temporaryStaff || []).find((member) => member.id === linkTemporaryId);
        if (!target) {
          hub.toast('Choose previous staff', 'Reload the list and select an existing temporary person.', 'error');
          return;
        }
        const confirmed = await hub.confirm({
          title: 'Link these temporary staff records?',
          message: `Use ${target.display_name} (#${target.id}) as the retained person. Their name and description stay unchanged; this record’s cover periods, shifts and notes join their history. Conflicting dates will prevent the link.`,
          confirmLabel: 'Link temporary staff',
        });
        if (!confirmed) return;
      }
      if (linkedElsewhere) {
        replaceExistingLink = await hub.confirm({
          title: 'Move this account link?',
          message: `This login is currently connected to ${linkedElsewhere}. Moving it here keeps both rota lines and their entries, but ${linkedElsewhere} becomes rota only.`,
          confirmLabel: 'Move account link',
        });
        if (!replaceExistingLink) return;
      }
      button.disabled = true;
      try {
        const response = await hub.api(`/api/rota/staff/${id}`, {
          method: 'POST',
          body: {
            display_name: form.elements.namedItem('display_name').value,
            team_label: form.elements.namedItem('team_label').value,
            ...(temporary ? { description: form.elements.namedItem('description').value, link_temporary_staff_id: linkTemporaryId } : {}),
            assignment_id: Number(form.elements.namedItem('assignment_id').value) || null,
            user_id: Number(form.elements.namedItem('user_id').value) || null,
            replace_existing_link: replaceExistingLink,
            active: true,
          },
        });
        if (linkTemporaryId) clearHistory();
        const refreshSelectedPerson = temporary && Number(ui.temporaryReuse.value) === id;
        hub.closeDialog(dialog);
        hub.toast(linkTemporaryId ? 'Temporary staff linked' : 'Team member updated');
        await loadMonth(state.month, { preserveScroll: true });
        if (temporary) {
          await loadTemporaryStaff({ force: true });
          if (refreshSelectedPerson) {
            ui.temporaryReuse.value = String(response.staff.id);
            updateTemporaryPerson();
          }
        }
      } catch (error) {
        hub.toast('Team member was not updated', error.message, 'error', 5000);
      } finally { button.disabled = false; }
    });
    return dialog;
  }

  function coverEditorIsOpen(form, session) {
    return form.dataset.coverSession === session && form.closest('dialog')?.open;
  }

  function formatCoverMonth(month) {
    return formatDate(`${month}-01`, { month: 'long', year: 'numeric' });
  }

  function formatCoverRange(start, end) {
    const options = { day: 'numeric', month: 'short' };
    const from = formatDate(start, options);
    return start === end ? from : `${from} to ${formatDate(end, options)}`;
  }

  function coverMonthBounds(month) {
    return [`${month}-01`, addDays(`${shiftMonth(month, 1)}-01`, -1)];
  }

  function syncTemporaryMonthAction(form) {
    const { coverMonth } = form.dataset;
    const member = staffFor(form.elements.namedItem('staff_id').value);
    const remove = form.querySelector('[data-edit-remove-cover]');
    remove.hidden = !canChangeCoverDates || form.dataset.temporary !== 'true' || !member?.is_temporary || coverMonth !== state.month;
    if (!remove.hidden) remove.textContent = `Remove from ${formatCoverMonth(coverMonth)}`;
  }

  function syncCoverDateSave(row) {
    const start = row.querySelector('[data-cover-from]').value;
    const end = row.querySelector('[data-cover-through]').value;
    const button = row.querySelector('[data-save-cover-dates]');
    button.hidden = !canChangeCoverDates || (start === row.dataset.startsOn && end === row.dataset.endsOn);
    button.disabled = button.hidden || row.dataset.saving === 'true';
  }

  function setCoverPeriodDates(row, period) {
    row.dataset.startsOn = period.starts_on;
    row.dataset.endsOn = period.ends_on || '';
    row.querySelector('[data-cover-from]').value = row.dataset.startsOn;
    row.querySelector('[data-cover-through]').value = row.dataset.endsOn;
    row.setAttribute('aria-label', `Cover period from ${formatDate(period.starts_on, { day: 'numeric', month: 'long', year: 'numeric' })}`);
    row.querySelector('[data-remove-cover-period]').setAttribute('aria-label', `Remove cover period ${formatCoverRange(period.starts_on, period.ends_on)}`);
    syncCoverDateSave(row);
  }

  function coverPeriodRow(period, [firstDay, lastDay]) {
    const row = create('div', 'temporary-cover-range');
    row.dataset.coverPeriodId = String(period.id);
    row.setAttribute('role', 'group');
    // The row saves separately from the staff profile form.
    row.innerHTML = '<label><span class="sr-only">From</span><input type="date" form="" data-cover-from></label>'
      + '<label><span class="sr-only">Through</span><input type="date" form="" data-cover-through></label>'
      + '<button class="button ghost small temporary-cover-period-remove" type="button" data-remove-cover-period title="Remove cover period"><span aria-hidden="true">×</span></button>'
      + '<button class="button ghost small" type="button" data-save-cover-dates>Save dates</button>';
    row.querySelector('[data-remove-cover-period]').hidden = !canChangeCoverDates;
    row.querySelectorAll('input').forEach((input) => {
      input.readOnly = !canChangeCoverDates;
      input.min = firstDay;
      input.max = lastDay;
    });
    setCoverPeriodDates(row, period);
    return row;
  }

  function placeCoverPeriodRow(list, row) {
    const later = [...list.children].find((candidate) => candidate !== row && candidate.dataset.startsOn > row.dataset.startsOn);
    list.insertBefore(row, later || null);
  }

  async function loadEditableCoverPeriods(form) {
    const session = form.dataset.coverSession;
    const staffId = Number(form.elements.namedItem('staff_id').value);
    const status = form.querySelector('[data-edit-cover-status]');
    const retry = form.querySelector('[data-edit-cover-retry]');
    const add = form.querySelector('[data-edit-add-cover]');
    status.textContent = 'Loading cover dates…';
    status.hidden = false;
    retry.hidden = true;
    add.disabled = true;
    const loaded = await loadTemporaryStaff({ force: true });
    if (!coverEditorIsOpen(form, session)) return;
    const member = (state.temporaryStaff || []).find((candidate) => candidate.id === staffId) || staffFor(staffId);
    const bounds = coverMonthBounds(form.dataset.coverMonth);
    const [firstDay, lastDay] = bounds;
    const periods = (member?.assignments || []).filter((period) =>
      period.starts_on <= lastDay && (!period.ends_on || period.ends_on >= firstDay)).map((period) => ({
      ...period,
      starts_on: period.starts_on < firstDay ? firstDay : period.starts_on,
      ends_on: period.ends_on && period.ends_on < lastDay ? period.ends_on : lastDay,
    }));
    const list = form.querySelector('[data-edit-cover-periods]');
    const existing = new Map([...list.children].map((row) => [Number(row.dataset.coverPeriodId), row]));
    list.replaceChildren(...periods.map((period) => {
      const row = existing.get(period.id);
      if (row?.dataset.startsOn === period.starts_on && row.dataset.endsOn === period.ends_on
        && !row.querySelector('[data-save-cover-dates]').disabled) return row;
      return coverPeriodRow(period, bounds);
    }));
    form.querySelector('[data-edit-cover-columns]').hidden = !periods.length;
    status.textContent = loaded ? 'No cover booked this month.' : 'Cover dates could not be refreshed.';
    status.hidden = loaded && periods.length > 0;
    retry.hidden = loaded;
    add.disabled = false;
  }

  async function saveTemporaryCoverDates(form, row) {
    const button = row.querySelector('[data-save-cover-dates]');
    if (button.disabled || form.dataset.coverRemoving === 'true') return;
    const start = row.querySelector('[data-cover-from]');
    const end = row.querySelector('[data-cover-through]');
    if (!start.value || !end.value || end.value < start.value) {
      hub.toast('Check the cover dates', 'Choose a From and Through date in order.', 'error');
      (!start.value ? start : end).focus();
      return;
    }
    const { coverMonth: month, coverSession: session } = form.dataset;
    if (start.value < start.min || end.value > end.max) {
      hub.toast('Check the cover dates', `Choose dates within ${formatCoverMonth(month)}.`, 'error');
      (start.value < start.min ? start : end).focus();
      return;
    }
    const staffId = form.elements.namedItem('staff_id').value;
    const remove = row.querySelector('[data-remove-cover-period]');
    row.dataset.saving = 'true';
    start.disabled = end.disabled = button.disabled = remove.disabled = true;
    try {
      const response = await hub.api(`/api/rota/staff/${staffId}/temporary-cover/${row.dataset.coverPeriodId}`, {
        method: 'POST', body: { month, starts_on: start.value, ends_on: end.value,
          previous_starts_on: row.dataset.startsOn, previous_ends_on: row.dataset.endsOn || null },
      });
      if (coverEditorIsOpen(form, session)) {
        setCoverPeriodDates(row, response.period);
        placeCoverPeriodRow(form.querySelector('[data-edit-cover-periods]'), row);
      }
      clearHistory();
      hub.toast('Cover dates saved');
      await loadMonth(state.month, { preserveScroll: true });
      if (coverEditorIsOpen(form, session)) syncTemporaryMonthAction(form);
      await loadTemporaryStaff({ force: true });
    } catch (error) {
      hub.toast('Cover dates were not saved', error.message, 'error', 5500);
    } finally {
      row.dataset.saving = 'false';
      start.disabled = end.disabled = remove.disabled = false;
      syncCoverDateSave(row);
    }
  }

  async function removeTemporaryCover(form, remove, row = null) {
    if (remove.disabled || remove.hidden || form.dataset.coverRemoving === 'true') return;
    const { coverMonth: month, coverSession: session } = form.dataset;
    const staffId = form.elements.namedItem('staff_id').value;
    const path = `/api/rota/staff/${staffId}/temporary-cover${row ? `/${row.dataset.coverPeriodId}` : ''}`;
    const monthLabel = formatCoverMonth(month);
    form.dataset.coverRemoving = 'true';
    try {
      const { cover } = await hub.api(`${path}?month=${encodeURIComponent(month)}`);
      if (!coverEditorIsOpen(form, session)) return;
      if (row && (!row.isConnected || cover.starts_on !== row.dataset.startsOn || cover.ends_on !== row.dataset.endsOn)) {
        await loadEditableCoverPeriods(form);
        throw new Error('The saved cover dates changed. Review the current dates and try again.');
      }
      const periodLabel = row ? formatCoverRange(cover.starts_on, cover.ends_on) : monthLabel;
      const entries = [
        [cover.shifts, 'shift', 'shifts'], [cover.text_notes, 'text note', 'text notes'],
        [cover.private_notes, 'private note', 'private notes'], [cover.replies, 'private reply', 'private replies'],
      ].filter(([count]) => count > 0).map(([count, single, plural]) => `${count} ${count === 1 ? single : plural}`);
      const listedEntries = new Intl.ListFormat('en-GB', { type: 'conjunction' }).format(entries);
      const confirmed = await hub.confirm({
        title: row ? `Remove ${cover.display_name}’s cover for ${periodLabel}?` : `Remove ${cover.display_name} from ${monthLabel}?`,
        message: `This removes their cover dates${entries.length ? ` and ${listedEntries}` : ''} ${row ? `for ${periodLabel}` : `in ${monthLabel}`}. You can reuse ${cover.display_name} for future cover.`,
        confirmLabel: row ? 'Remove cover period' : `Remove from ${monthLabel}`,
        danger: true,
      });
      if (!confirmed || !coverEditorIsOpen(form, session)) return;
      await hub.api(`${path}/remove`, { method: 'POST', body: { month, revision: cover.revision } });
      clearHistory();
      if (coverEditorIsOpen(form, session)) {
        if (row) {
          const nextRow = row.nextElementSibling || row.previousElementSibling;
          row.remove();
          if (!form.querySelector('[data-edit-cover-periods]').children.length) {
            form.querySelector('[data-edit-cover-columns]').hidden = true;
            const status = form.querySelector('[data-edit-cover-status]');
            status.textContent = 'No cover booked this month.';
            status.hidden = false;
          }
          (nextRow?.querySelector('[data-cover-from]') || form.querySelector('[data-edit-add-cover]')).focus();
        } else hub.closeDialog(form.closest('dialog'));
      }
      hub.toast('Temporary cover removed', `${cover.display_name} · ${periodLabel}`);
      await loadMonth(state.month, { preserveScroll: true });
      if (row && coverEditorIsOpen(form, session)) syncTemporaryMonthAction(form);
      await loadTemporaryStaff({ force: true });
    } catch (error) {
      hub.toast('Temporary cover was not removed', error.message, 'error', 5500);
    } finally {
      if (form.dataset.coverSession === session) delete form.dataset.coverRemoving;
    }
  }

  function openAddCoverPeriod(editForm) {
    const staffId = Number(editForm.elements.namedItem('staff_id').value);
    const { coverMonth: month, coverSession: session } = editForm.dataset;
    if (!staffId || editForm.dataset.coverRemoving === 'true' || app.querySelector('[data-add-cover-dialog][open]')) return;
    const dialog = create('dialog', 'overlay-dialog small-dialog temporary-cover-dialog');
    dialog.dataset.addCoverDialog = '';
    dialog.setAttribute('aria-labelledby', 'add-cover-period-title');
    dialog.innerHTML = `
      <form method="dialog">
        <header class="dialog-head"><div><span class="dialog-kicker">TEMPORARY COVER</span><h2 id="add-cover-period-title"></h2><p></p></div><button class="dialog-close" type="button" data-close-cover-planner aria-label="Close">×</button></header>
        <div class="dialog-body"></div>
        <footer class="dialog-foot"><button class="button ghost" type="button" data-close-cover-planner>Cancel</button><button class="button primary" type="submit">Add cover period</button></footer>
      </form>`;
    dialog.querySelector('h2').textContent = `Add cover for ${editForm.dataset.staffName}`;
    dialog.querySelector('.dialog-head p').textContent = formatCoverMonth(month);
    const fields = ui.temporaryFields.cloneNode(true);
    fields.hidden = false;
    dialog.querySelector('.dialog-body').append(fields);
    const planner = createTemporaryCoverPlanner(fields);
    const bounds = coverMonthBounds(month);
    const [firstDay, lastDay] = bounds;
    [planner.starts, planner.ends].forEach((input) => {
      input.disabled = false;
      input.required = true;
      input.min = firstDay;
      input.max = lastDay;
    });
    const today = localDateString();
    planner.starts.value = today.startsWith(month) ? today : firstDay;
    const suggestedEnd = addDays(planner.starts.value, 6);
    planner.ends.value = suggestedEnd < lastDay ? suggestedEnd : lastDay;
    renderTemporaryShiftGrid(planner);
    const save = dialog.querySelector('[type="submit"]');
    dialog.querySelectorAll('[data-close-cover-planner]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(dialog)));
    dialog.addEventListener('close', () => dialog.remove(), { once: true });
    dialog.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (save.disabled) return;
      if (!event.target.reportValidity()) return;
      const payload = { reuse_staff_id: staffId, month, ...temporaryCoverPayload(planner) };
      if (payload.ends_on < payload.starts_on || !payload.shifts.length) {
        hub.toast('Check the cover period', 'Choose a valid date range and at least one day or night shift.', 'error');
        return;
      }
      save.disabled = true;
      try {
        const { staff } = await hub.api('/api/rota/staff/temporary', { method: 'POST', body: payload });
        hub.closeDialog(dialog);
        if (coverEditorIsOpen(editForm, session)) {
          placeCoverPeriodRow(editForm.querySelector('[data-edit-cover-periods]'), coverPeriodRow({
            id: staff.period_id, starts_on: staff.starts_on, ends_on: staff.ends_on,
          }, bounds));
          editForm.querySelector('[data-edit-cover-columns]').hidden = false;
          editForm.querySelector('[data-edit-cover-status]').hidden = true;
        }
        hub.toast('Cover period added', staff.display_name);
        await loadMonth(state.month, { preserveScroll: true });
        if (coverEditorIsOpen(editForm, session)) syncTemporaryMonthAction(editForm);
        await loadTemporaryStaff({ force: true });
      } catch (error) {
        hub.toast('Cover period was not added', error.message, 'error', 5500);
      } finally {
        save.disabled = false;
      }
    });
    app.append(dialog);
    hub.showDialog(dialog);
  }

  function populateTemporaryLinkOptions(form) {
    const select = form.elements.namedItem('link_temporary_staff_id');
    const selected = select.value;
    const sourceId = Number(form.elements.namedItem('staff_id').value);
    select.replaceChildren(new Option('Keep this staff record', ''));
    (state.temporaryStaff || []).filter((member) => member.id !== sourceId).forEach((member) =>
      select.append(new Option(temporaryOptionLabel(member), String(member.id))));
    select.value = [...select.options].some((option) => option.value === selected) ? selected : '';
    select.disabled = state.temporaryStaff === null;
    updateTemporaryLinkPreview(form);
  }

  function updateTemporaryLinkPreview(form) {
    const temporary = form.dataset.temporary === 'true';
    const id = Number(form.elements.namedItem('link_temporary_staff_id').value);
    const target = temporary && (state.temporaryStaff || []).find((member) => member.id === id);
    const profile = form.querySelector('[data-edit-staff-profile]');
    profile.hidden = Boolean(target);
    ['display_name', 'team_label', 'description'].forEach((field) => { form.elements.namedItem(field).disabled = Boolean(target); });
    const preview = form.querySelector('[data-temporary-link-preview]');
    preview.hidden = !target;
    preview.replaceChildren();
    if (target) {
      const copy = create('div');
      copy.append(create('strong', '', `${target.display_name} · #${target.id}`), create('small', '', temporaryHistoryLabel(target)));
      if (target.description) copy.append(create('p', 'temporary-person-description', target.description));
      preview.append(copy);
    }
    if (temporary) {
      form.querySelector('[data-edit-staff-help]').textContent = target
        ? 'The selected person’s details will be kept. Both records must have separate cover periods; existing shifts and notes are never overwritten.'
        : 'A short description helps colleagues identify this person when arranging cover.';
    }
  }

  function populateStaffAccountOptions(form, member) {
    const select = form.elements.namedItem('user_id');
    const source = ui.addStaffForm?.elements.namedItem('user_id');
    if (!select || !source) return;
    select.replaceChildren(new Option('Rota only — no linked account', ''));
    const occupantStaffIds = occupantChainStaffIds(member);
    [...source.options].filter((option) => option.value).forEach((sourceOption) => {
      const accountId = Number(sourceOption.value);
      const linkedMember = state.data.staff.find((candidate) => Number(candidate.linked_user_id || 0) === accountId);
      const option = new Option(sourceOption.textContent, sourceOption.value);
      if (linkedMember && !occupantStaffIds.has(Number(linkedMember.id))) {
        const linkedName = staffForDate(linkedMember, localDateString())?.display_name || linkedMember.display_name;
        option.dataset.linkedStaffName = linkedName;
        option.textContent = `${sourceOption.textContent} — currently on ${linkedName}`;
      }
      select.append(option);
    });
    const personUserId = Number(member.user_id || member.linked_user_id || 0);
    select.value = personUserId ? String(personUserId) : '';
    const hint = form.querySelector('[data-staff-account-hint]');
    if (hint) {
      hint.textContent = personUserId
        ? 'This rota person is connected to the selected login across their scheduled position moves. Choose “Rota only” to unlink it.'
        : 'Linking gives this rota person the selected account identity for connected tools such as Leave.';
    }
  }

  function editStaff(member) {
    if (!canManage) return;
    member = managementMember(member);
    if (!member || member.is_vacant) return;
    const dialog = getStaffEditDialog();
    const form = dialog.querySelector('form');
    const catalogMember = member.is_temporary && (state.temporaryStaff || []).find((candidate) => candidate.id === member.id);
    if (catalogMember) member = { ...member, ...catalogMember };
    form.dataset.temporary = member.is_temporary ? 'true' : 'false';
    form.dataset.coverSession = String(++staffEditSession);
    delete form.dataset.coverRemoving;
    form.dataset.coverMonth = state.month;
    form.dataset.staffName = member.display_name;
    form.elements.namedItem('staff_id').value = member.id;
    form.elements.namedItem('assignment_id').value = member.assignment_id || '';
    form.elements.namedItem('display_name').value = member.display_name;
    form.elements.namedItem('team_label').value = member.team_label;
    form.elements.namedItem('description').value = member.description || '';
    form.elements.namedItem('link_temporary_staff_id').value = '';
    form.elements.namedItem('link_temporary_staff_id').disabled = !member.is_temporary;
    dialog.querySelector('[data-edit-temporary-link-field]').hidden = !member.is_temporary;
    dialog.querySelector('[data-edit-temporary-description]').hidden = !member.is_temporary;
    dialog.querySelector('[data-edit-staff-intro]').textContent = member.is_temporary
      ? 'Manage cover periods or update this person’s details.'
      : 'Change how this person appears and connect their rota history to a login.';
    dialog.querySelector('[data-edit-staff-account-field]').hidden = Boolean(member.is_temporary);
    dialog.querySelector('[data-edit-temporary-cover]').hidden = !member.is_temporary;
    if (member.is_temporary) dialog.querySelector('#temporary-cover-title').textContent = `Cover in ${formatCoverMonth(state.month)}`;
    dialog.querySelector('[data-edit-cover-periods]').replaceChildren();
    dialog.querySelector('[data-edit-cover-columns]').hidden = true;
    syncTemporaryMonthAction(form);
    dialog.querySelector('[data-edit-staff-help]').textContent = member.is_temporary
      ? 'A short description helps colleagues identify this person when arranging cover.'
      : 'The account follows this person through scheduled position moves. Existing rota entries and earlier position history remain in place.';
    updateTemporaryLinkPreview(form);
    if (member.is_temporary) {
      form.elements.namedItem('user_id').value = '';
      populateTemporaryLinkOptions(form);
    }
    else populateStaffAccountOptions(form, member);
    dialog.querySelector('[data-edit-staff-title]').textContent = `Edit ${member.display_name}`;
    hub.showDialog(dialog);
    if (member.is_temporary) loadEditableCoverPeriods(form);
  }

  const vacateSize = ui.vacatePositionForm ? hub.createSizeTransition(ui.vacatePositionForm.querySelector('.position-dialog-body')) : null;
  function updateVacateDates({ animate = true } = {}) {
    const form = ui.vacatePositionForm;
    if (!form) return;
    vacateSize.change(() => {
      const start = form.elements.namedItem('effective_date');
      const until = form.elements.namedItem('vacant_until');
      const assignment = assignmentForDate(staffFor(form.elements.namedItem('staff_id').value), start.value);
      dateInputValidity(start, assignment && !assignment.is_vacant ? '' : 'Choose a date when this position is occupied.');
      until.min = start.value;
      until.max = assignment?.ends_on || '';
      dateInputValidity(until, until.value && until.value < start.value ? 'End the vacancy on or after its start date.' : '');
      const preview = app.querySelector('[data-vacate-position-preview]');
      if (preview) preview.textContent = !start.value ? 'Choose when the vacancy starts.' : (until.value
        ? `Only ${formatDate(start.value)}–${formatDate(until.value)} becomes vacant. Later shifts and position changes stay unchanged.`
        : 'Day and night shifts become matching vacancies from this date up to the next scheduled position change, if any.');
    }, { animate });
  }

  function openVacatePosition(member) {
    member = managementMember(member);
    if (!member || member.is_vacant || !ui.vacatePositionForm) return;
    const form = ui.vacatePositionForm;
    form.reset();
    form.elements.namedItem('staff_id').value = member.id;
    const dateInput = form.elements.namedItem('effective_date');
    dateInput.min = earliestPositionDate();
    dateInput.max = lastDateOfMonth(state.month);
    dateInput.value = defaultPositionDate(member);
    updateVacateDates({ animate: false });
    app.querySelector('[data-vacate-position-person]').textContent = `${member.display_name} · ${member.team_label}`;
    hub.showDialog(ui.vacatePositionDialog);
  }

  function populatePositionSources() {
    const form = ui.fillPositionForm;
    if (!form) return;
    const date = form.elements.namedItem('effective_date').value;
    const targetId = Number(form.elements.namedItem('target_staff_id').value);
    const target = staffFor(targetId);
    const targetAssignment = assignmentForDate(target, date);
    const sourceSelect = form.elements.namedItem('source_staff_id');
    const accountSelect = form.elements.namedItem('user_id');
    const accountsMode = form.elements.namedItem('source_type').value === 'account';
    const selected = Number(sourceSelect.value);
    const occupied = state.data.staff
      .filter((candidate) => candidate.id !== targetId && !candidate.is_temporary)
      .map((candidate) => staffForDate(candidate, date))
      .filter((candidate) => candidate && !candidate.is_vacant);
    sourceSelect.replaceChildren(new Option(occupied.length ? 'Choose a person…' : 'Nobody occupies a position on this date', ''));
    occupied.forEach((candidate) => sourceSelect.append(new Option(`${candidate.display_name} · ${candidate.team_label}`, String(candidate.id))));
    if (occupied.some((candidate) => candidate.id === selected)) sourceSelect.value = String(selected);
    sourceSelect.disabled = accountsMode;
    sourceSelect.required = !accountsMode;
    accountSelect.disabled = !accountsMode;
    accountSelect.required = accountsMode;
    form.querySelector('[data-position-rota-field]').hidden = accountsMode;
    form.querySelector('[data-position-account-field]').hidden = !accountsMode;
    if (sourceSelect.setCustomValidity) sourceSelect.setCustomValidity(occupied.length ? '' : 'Nobody occupies another rota position on this date.');
    // Reuse the shared active-account catalogue, but allow accounts already on
    // the rota: the server resolves their existing dated position instead of
    // creating another person or line.
    const selectedAccount = accountSelect.value;
    const catalogue = ui.addStaffForm?.elements.namedItem('user_id');
    const accountOptions = [...(catalogue?.options || [])].filter((option) => option.value);
    accountSelect.replaceChildren(new Option(accountOptions.length ? 'Choose an active account…' : 'No active accounts available', ''));
    accountOptions.forEach((entry) => {
      const linked = occupied.some((person) => Number(person.user_id) === Number(entry.value));
      const label = entry.textContent.replace(/ · Already on rota$/, '');
      const option = new Option(`${label}${linked ? ' · On rota' : ' · New rota link'}`, entry.value);
      option.dataset.accountName = entry.dataset.accountName || label;
      accountSelect.append(option);
    });
    if (accountOptions.some((option) => option.value === selectedAccount)) accountSelect.value = selectedAccount;
    dateInputValidity(accountSelect, accountOptions.length ? '' : 'There are no active accounts to choose.');
    dateInputValidity(form.elements.namedItem('effective_date'), targetAssignment?.is_vacant
      ? ''
      : 'Choose a date when this destination position is vacant.');
    updatePositionMoveSummary();
  }

  function dateInputValidity(input, message) {
    if (input?.setCustomValidity) input.setCustomValidity(message);
  }

  function updatePositionMoveSummary() {
    const form = ui.fillPositionForm;
    if (!form) return;
    const date = form.elements.namedItem('effective_date').value;
    const accountsMode = form.elements.namedItem('source_type').value === 'account';
    const accountSelect = form.elements.namedItem('user_id');
    const accountId = Number(accountSelect.value);
    const source = accountsMode
      ? state.data.staff.filter((member) => !member.is_temporary).map((member) => staffForDate(member, date))
        .find((member) => member && !member.is_vacant && Number(member.user_id) === accountId)
      : staffForDate(form.elements.namedItem('source_staff_id').value, date);
    const target = staffForDate(form.elements.namedItem('target_staff_id').value, date);
    const summary = app.querySelector('[data-position-move-summary]');
    if (!summary) return;
    const help = app.querySelector('[data-position-move-help]');
    const button = form.querySelector('[data-fill-position-submit]');
    button.textContent = accountsMode ? 'Fill position' : 'Move person';
    help.textContent = accountsMode && !source
      ? 'This vacant position becomes the account’s linked Rota Staff record from the selected date. No extra rota line is added.'
      : 'The person moves to this rota line. Their former line becomes one vacant position.';
    if (target && !target.is_vacant) {
      summary.textContent = `${target.display_name} still occupies this position on ${formatDate(date)}.`;
      return;
    }
    if (source && target && inversePositionMove(source.id, target.id, date)) {
      summary.textContent = `Cancel ${source.display_name}’s move · restore both positions from ${formatDate(date)}`;
      return;
    }
    const accountName = accountId ? accountSelect.selectedOptions[0]?.dataset.accountName : '';
    summary.textContent = source && target ? `${source.display_name} → ${target.display_name} · ${formatDate(date)}`
      : accountsMode && accountName && target ? `${accountName} → ${target.display_name} · ${formatDate(date)}`
      : accountsMode ? 'Choose an account to fill this position' : 'Move into this vacant position';
  }

  function openFillPosition(member) {
    member = managementMember(member);
    if (!member || !member.is_vacant || !ui.fillPositionForm) return;
    const form = ui.fillPositionForm;
    form.reset();
    form.elements.namedItem('target_staff_id').value = member.id;
    const dateInput = form.elements.namedItem('effective_date');
    dateInput.min = earliestPositionDate();
    dateInput.max = lastDateOfMonth(state.month);
    dateInput.value = defaultPositionDate(member);
    form.elements.namedItem('make_live').checked = true;
    app.querySelector('#fill-position-title').textContent = `Fill ${member.display_name}`;
    populatePositionSources();
    hub.showDialog(ui.fillPositionDialog);
  }

  async function submitVacatePosition() {
    const form = ui.vacatePositionForm;
    const button = form.querySelector('[type="submit"]');
    if (button.disabled) return;
    const id = Number(form.elements.namedItem('staff_id').value);
    const member = staffFor(id);
    const effectiveDate = form.elements.namedItem('effective_date').value;
    const vacantUntil = form.elements.namedItem('vacant_until').value;
    const assignment = assignmentForDate(member, effectiveDate);
    updateVacateDates({ animate: false });
    if (!form.reportValidity()) return;
    button.disabled = true;
    try {
      const response = await hub.api(`/api/rota/staff/${id}/vacate`, {
        method: 'POST',
        body: { effective_date: effectiveDate, vacant_until: vacantUntil },
      });
      clearHistory();
      hub.closeDialog(ui.vacatePositionDialog);
      hub.closeDialog(ui.staffDialog);
      await loadMonth(state.month, { preserveScroll: true, liveUpdate: true });
      hub.toast(
        'Position made vacant',
        vacantUntil
          ? `${formatDate(effectiveDate)}–${formatDate(vacantUntil)} is now vacant. Later rota history is unchanged.`
          : `${assignment?.display_name || response.position.previous_person} remains visible before ${formatDate(effectiveDate)}.`,
      );
    } catch (error) {
      hub.toast('Position was not changed', error.message, 'error', 5500);
    } finally {
      button.disabled = false;
    }
  }

  async function submitFillPosition() {
    const form = ui.fillPositionForm;
    const button = form.querySelector('[type="submit"]');
    if (button.disabled) return;
    populatePositionSources();
    if (!form.reportValidity()) return;
    const targetId = Number(form.elements.namedItem('target_staff_id').value);
    const sourceType = form.elements.namedItem('source_type').value;
    const sourceId = Number(form.elements.namedItem('source_staff_id').value);
    const effectiveDate = form.elements.namedItem('effective_date').value;
    const source = staffForDate(sourceId, effectiveDate);
    button.disabled = true;
    try {
      const response = await hub.api(`/api/rota/staff/${targetId}/fill`, {
        method: 'POST',
        body: {
          source_type: sourceType,
          ...(sourceType === 'account' ? { user_id: Number(form.elements.namedItem('user_id').value) } : { source_staff_id: sourceId }),
          effective_date: effectiveDate,
          make_live: form.elements.namedItem('make_live').checked,
        },
      });
      clearHistory();
      hub.closeDialog(ui.fillPositionDialog);
      hub.closeDialog(ui.staffDialog);
      await loadMonth(state.month, { preserveScroll: true, liveUpdate: true });
      if (response.position.cancelled) {
        hub.toast(
          'Position move cancelled',
          `${response.position.person || source?.display_name} is back in the original position and the same-day move marker has been removed.`,
        );
      } else if (response.position.account_added) {
        hub.toast('Account added to rota', `${response.position.person} is linked to this position from ${formatDate(effectiveDate)}${response.position.made_live ? ' and the new shifts are live' : ''}.`);
      } else {
        hub.toast(
          'Person moved into position',
          `${response.position.person || source?.display_name} moved; their former rota line is now vacant${response.position.made_live ? ' and the new shifts are live' : ''}.`,
        );
      }
    } catch (error) {
      hub.toast('Position was not filled', error.message, 'error', 5500);
    } finally {
      button.disabled = false;
    }
  }

  async function cancelPositionChange(member, effectiveDate) {
    const change = positionChangeForDate(member, effectiveDate);
    if (!change || !positionChangeIsMove(change)) return;
    const occupied = change.previous.is_vacant ? change.current : change.previous;
    const accepted = await hub.confirm({
      title: `Cancel ${occupied.display_name}’s position move?`,
      message: `The change from ${formatDate(effectiveDate)} will be removed. The original position${positionChangesForDate(effectiveDate).some((item) => item.member.id !== member.id && positionChangesAreCounterparts(change, item.change)) ? 's' : ''} and rota shifts will be restored without changing earlier history.`,
      confirmLabel: 'Cancel move',
      danger: true,
    });
    if (!accepted) return;

    const button = ui.staffList?.querySelector(
      `[data-cancel-position-change="${member.id}"][data-effective-date="${effectiveDate}"]`,
    );
    if (button) button.disabled = true;
    try {
      const response = await hub.api(`/api/rota/staff/${member.id}/position-change/cancel`, {
        method: 'POST',
        body: { effective_date: effectiveDate },
      });
      clearHistory();
      await loadMonth(state.month, { preserveScroll: true, liveUpdate: true });
      hub.toast(
        'Position move cancelled',
        `${response.position.person} and the rota position${response.position.cancelled_staff_ids.length > 1 ? 's are' : ' is'} restored from ${formatDate(effectiveDate)}.`,
      );
    } catch (error) {
      if (button) button.disabled = false;
      hub.toast('Position move was not cancelled', error.message, 'error', 5500);
    }
  }

  async function archiveStaff(member) {
    member = managementMember(member);
    if (!member) return;
    const accepted = await hub.confirm({ title: `Remove ${member.display_name}?`, message: 'Their saved rota history will remain, but they will disappear from current and future month views.', confirmLabel: 'Remove from rota', danger: true });
    if (!accepted) return;
    try {
      await hub.api(`/api/rota/staff/${member.id}`, { method: 'POST', body: { display_name: member.display_name, team_label: member.team_label, active: false } });
      hub.toast('Removed from the rota', member.display_name);
      await loadMonth(state.month, { preserveScroll: true });
    } catch (error) {
      hub.toast('Team member was not removed', error.message, 'error', 5000);
    }
  }

  function staffOrderIds() {
    return [...ui.staffList.querySelectorAll('[data-staff-id]')].map((row) => Number(row.dataset.staffId));
  }

  async function saveStaffOrder() {
    const ids = staffOrderIds();
    try {
      await hub.api('/api/rota/staff/reorder', { method: 'POST', body: { ids } });
      const byId = new Map(state.data.staff.map((member) => [member.id, member]));
      state.data.staff = ids.map((id) => byId.get(id)).filter(Boolean);
      renderGrid();
      hub.toast('Rota order saved');
    } catch (error) {
      hub.toast('Order was not saved', error.message, 'error', 5000);
      renderStaffList();
    }
  }

  function showContextMenu(button, clientX, clientY) {
    if (button?.disabled) return;
    closeNoteResizeMenu();
    if (canEdit && !selectionContains(button)) selectSingle(button);
    state.contextCell = button;
    const member = staffForDate(button.dataset.staffId, button.dataset.date);
    ui.contextHeading.textContent = `${member.display_name} · ${formatDate(button.dataset.date, { weekday: 'short', day: 'numeric', month: 'short' })}`;
    ui.contextShifts.replaceChildren();
    if (canEdit) {
      state.data.shift_types.forEach((type) => {
        const item = create('button', 'context-shift', typeDisplayCode(type.code));
        item.type = 'button'; item.dataset.code = type.code; item.title = type.name;
        item.style.setProperty('--context-bg', type.color);
        item.style.setProperty('--context-fg', type.text_color);
        ui.contextShifts.append(item);
      });
    }
    const hasEntry = Boolean(cellContentFor(button.dataset.staffId, button.dataset.date));
    const selectedCount = state.selection?.keys.length || 0;
    const contextCopy = app.querySelector('[data-context-copy]');
    const contextPaste = app.querySelector('[data-context-paste]');
    contextCopy.hidden = !canEdit || (selectedCount <= 1 && !hasEntry);
    contextCopy.innerHTML = selectedCount > 1 ? '<span>⧉</span>Copy selected cells' : '<span>⧉</span>Copy cell';
    contextPaste.hidden = !canEdit;
    contextPaste.disabled = !state.copiedRange;
    contextPaste.innerHTML = state.copiedRange && (state.copiedRange.height > 1 || state.copiedRange.width > 1)
      ? '<span>▣</span>Paste copied block'
      : '<span>▣</span>Paste copied cell';
    app.querySelector('[data-context-clear]').hidden = !canEdit || !hasEntry;
    app.querySelector('[data-context-private-note]').hidden = !canUsePrivateNote(button.dataset.staffId, button.dataset.date);
    ui.context.hidden = false;
    const width = ui.context.offsetWidth;
    const height = ui.context.offsetHeight;
    ui.context.style.left = `${Math.max(8, Math.min(clientX, window.innerWidth - width - 8))}px`;
    ui.context.style.top = `${Math.max(8, Math.min(clientY, window.innerHeight - height - 8))}px`;
  }

  function hideContextMenu() {
    ui.context.hidden = true;
    state.contextCell = null;
  }

  function hideHoverCard({ keepPending = false } = {}) {
    if (!keepPending) window.clearTimeout(state.hoverTimer);
    window.clearTimeout(state.hoverHideTimer);
    state.hoverHideTimer = null;
    ui.hoverCard.hidden = true;
  }

  function hoverSourceButton() {
    return ui.grid.querySelector(`[data-cell-key="${escapeSelector(ui.hoverCard.dataset.cellKey || '')}"]`);
  }

  function scheduleHoverCardHide() {
    window.clearTimeout(state.hoverHideTimer);
    state.hoverHideTimer = window.setTimeout(() => {
      state.hoverHideTimer = null;
      const source = hoverSourceButton();
      if (!ui.hoverCard.matches(':hover') && !ui.hoverCard.contains(document.activeElement)
        && !source?.matches(':hover') && document.activeElement !== source) hideHoverCard();
    }, 250);
  }

  function showHoverCard(button) {
    const entry = entryFor(button.dataset.staffId, button.dataset.date);
    const cellNote = cellNoteFor(button.dataset.staffId, button.dataset.date);
    const privateNote = canUsePrivateNote(button.dataset.staffId, button.dataset.date)
      ? privateNoteFor(button.dataset.staffId, button.dataset.date) : null;
    const stableMember = staffFor(button.dataset.staffId);
    const change = positionChangeForDate(stableMember, button.dataset.date);
    if (ui.context.hidden === false) return;
    if (!entry && !cellNote && !privateNote && !change) { hideHoverCard(); return; }
    const member = staffForDate(stableMember, button.dataset.date);
    const contentKey = JSON.stringify([button.dataset.cellKey, entry, cellNote, privateNote, change, member]);
    if (!ui.hoverCard.hidden && ui.hoverCard.dataset.contentKey === contentKey) return;
    ui.hoverCard.dataset.contentKey = contentKey;
    ui.hoverCard.dataset.cellKey = button.dataset.cellKey;
    const fragment = document.createDocumentFragment();
    fragment.append(
      create('strong', '', entry ? `${entry.display_code} · ${entry.type_name}` : (cellNote ? 'Text note' : (privateNote ? 'Private note' : 'Position change'))),
      create('span', '', `${member.display_name} · ${formatDate(button.dataset.date)}`),
    );
    if (change) {
      const positionChange = create('div', `hover-card-position-change ${positionChangeKind(change)}`);
      positionChange.append(create('span', '', 'Position change'), create('p', '', positionChangeSummary(change)));
      fragment.append(positionChange);
    }
    if (cellNote) {
      const note = create('div', 'hover-card-cell-text');
      note.append(applyTextFormatting(create('p', '', cellNote.content), cellNote));
      fragment.append(note);
    }
    const flags = create('dl');
    if (entry?.confirmed) flags.append(create('dd', '', 'Confirmed'));
    if (entry?.extra_duty) flags.append(create('dd', '', 'Extra duty'));
    if (entry?.shift_swap) {
      flags.append(create('dd', '', entry.swap_link ? `Swap with ${shiftLinkLabel(entry.swap_link)}` : 'Shift swap'));
    }
    if (entry?.do_link) flags.append(create('dd', '', `DO for ${shiftLinkLabel(entry.do_link)}`));
    if (entry?.pattern_changed) flags.append(create('dd', '', 'Pattern changed'));
    if (entry?.pending_confirmation) flags.append(create('dd', '', 'Awaiting reply'));
    if (flags.childElementCount) fragment.append(flags);
    if (entry?.note) {
      const note = create('div', 'hover-card-note');
      note.append(create('span', '', 'Shift note'), create('p', '', entry.note));
      fragment.append(note);
    }
    if (privateNote) {
      const note = create('div', 'hover-card-private-note');
      note.dataset.liveKey = 'hover-private-note';
      note.append(create('span', '', 'P  Private note'));
      const unread = Number(privateNote.unread_reply_count || 0);
      if (unread > 0) note.append(create('div', 'hover-card-private-unread', `New ${unread === 1 ? 'message' : 'messages'} (${unread})`));
      note.append(create('p', '', privateNote.content));
      const replies = create('button', 'reply-count-control hover-card-private-replies');
      replies.type = 'button';
      replies.dataset.hoverPrivateReplies = '';
      replies.dataset.noteId = String(privateNote.id);
      replies.dataset.liveKey = `hover-private-replies:${privateNote.id}`;
      replies.setAttribute('aria-haspopup', 'dialog');
      const symbol = ui.entryPrivatePanel.querySelector('[data-open-private-note-replies] svg');
      if (symbol) replies.append(symbol.cloneNode(true));
      replies.append(create('strong', '', '0'));
      updatePrivateReplyControl(replies, privateNote);
      note.append(replies);
      fragment.append(note);
    }
    gridUpdater.children(ui.hoverCard, fragment.childNodes);
    ui.hoverCard.classList.toggle('has-private-replies', Boolean(privateNote));
    ui.hoverCard.hidden = false;
    const rect = button.getBoundingClientRect();
    const width = ui.hoverCard.offsetWidth;
    const height = ui.hoverCard.offsetHeight;
    const gap = privateNote ? 0 : 8;
    let left = rect.right + gap;
    if (left + width > window.innerWidth - 8) left = rect.left - width - gap;
    left = Math.max(8, Math.min(left, window.innerWidth - width - 8));
    let top = rect.top + rect.height / 2 - height / 2;
    top = Math.max(8, Math.min(top, window.innerHeight - height - 8));
    ui.hoverCard.style.left = `${left}px`;
    ui.hoverCard.style.top = `${top}px`;
  }

  function refreshPrivateNoteHover() {
    if (ui.hoverCard.hidden || !ui.hoverCard.dataset.cellKey) return;
    const button = ui.grid.querySelector(`[data-cell-key="${escapeSelector(ui.hoverCard.dataset.cellKey)}"]`);
    if (button) showHoverCard(button);
    else hideHoverCard();
  }

  async function showToday() {
    const today = localDateString();
    state.anchorDate = today;
    if (state.month !== today.slice(0, 7)) {
      await loadMonth(today.slice(0, 7), { anchorDate: today });
      return;
    }
    if (state.viewMode !== 'month') {
      renderAll();
      resetHorizontalPosition();
    }
  }

  async function jumpToToday() {
    if (!state.data) return;
    const today = state.data.days.find((day) => day.today);
    if (!today) {
      await showToday();
      return;
    }
    state.anchorDate = today.date;
    if (state.viewMode !== 'month') {
      renderAll();
      resetHorizontalPosition();
      return;
    }
    const header = (ui.dayHead || ui.grid).querySelector(`.date-head[data-date="${today.date}"]`);
    if (!header) return;
    if (usesStickyFrame()) {
      const index = visibleDays().findIndex((day) => day.date === today.date);
      const dayWidth = layoutPixels('--day-column', 70);
      const availableWidth = Math.max(dayWidth, ui.dayClip?.clientWidth || (ui.scroll.clientWidth - layoutPixels('--staff-column', 190)));
      setPanOffset((index * dayWidth) - (availableWidth / 2) + (dayWidth / 2), { animate: true });
    } else {
      ui.scroll.scrollTo({ left: Math.max(0, header.offsetLeft - 280), behavior: 'smooth' });
    }
  }

  function focusRotaDate(date, staffId, privateNoteId = null, shiftEntryId = null) {
    if (!state.data || state.month !== date.slice(0, 7)) return;
    if (shiftEntryId) {
      const entry = entryFor(staffId, date);
      const linked = focusLinkKind === 'do' ? entry?.do_link || entry?.linked_dos?.length : entry?.swap_link;
      if (Number(entry?.id) !== shiftEntryId || !linked) {
        hub.toast('Linked shift unavailable', 'The link is no longer available on this shift.', 'error', 5000);
        return;
      }
    }
    if (privateNoteId) {
      // Resolve the saved identity, including notes moved when temporary staff
      // are linked. A deleted/replaced or no-longer-accessible note never opens
      // a different discussion at the old cell.
      const note = Object.values(state.data.private_notes || {}).find((item) => Number(item.id) === privateNoteId && item.shift_date === date);
      if (!note || !canUsePrivateNote(note.staff_id, date)) {
        hub.toast('Private note unavailable', 'This private note is no longer available to your account.', 'error', 5000);
        return;
      }
      staffId = Number(note.staff_id);
    }
    const dayIndex = visibleDays().findIndex((day) => day.date === date);
    if (dayIndex < 0) return;
    const header = (ui.dayHead || ui.grid).querySelector(`.date-head[data-date="${date}"]`);
    if (usesStickyFrame()) {
      const dayWidth = layoutPixels('--day-column', 70);
      const availableWidth = Math.max(dayWidth, ui.dayClip?.clientWidth || (ui.scroll.clientWidth - layoutPixels('--staff-column', 190)));
      setPanOffset((dayIndex * dayWidth) - (availableWidth / 2) + (dayWidth / 2), { animate: true });
    } else if (header) {
      ui.scroll.scrollTo({ left: Math.max(0, header.offsetLeft - 280), behavior: 'smooth' });
    }
    const button = staffId
      ? ui.grid.querySelector(`[data-cell-key="${escapeSelector(cellKey(staffId, date))}"]`)
      : null;
    const target = button?.closest('.shift-cell') || header;
    if (!target) return;
    target.classList.add('reminder-rota-target');
    target.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'smooth' });
    window.setTimeout(() => target.classList.remove('reminder-rota-target'), 7000);
    if (button && !button.disabled) {
      window.setTimeout(() => {
        if (privateNoteId) {
          const note = privateNoteFor(staffId, date);
          if (Number(note?.id) === privateNoteId && canUsePrivateNote(staffId, date)) openPrivateNote(staffId, date, { showReplies: true });
        } else if (button.isConnected) openEntryDialog(button);
      }, 300);
    }
  }

  async function navigatePeriod(direction) {
    if (state.viewMode === 'month') {
      await loadMonth(shiftMonth(state.month, direction));
      return;
    }
    const days = visibleDays();
    const target = state.viewMode === 'day'
      ? addDays(days[0]?.date || state.anchorDate, direction)
      : (direction > 0 ? addDays(days.at(-1)?.date || state.anchorDate, 1) : addDays(days[0]?.date || state.anchorDate, -7));
    state.anchorDate = target;
    if (target.slice(0, 7) !== state.month) {
      await loadMonth(target.slice(0, 7), { anchorDate: target });
    } else {
      renderAll();
      resetHorizontalPosition();
    }
  }

  function moveCellFocus(button, dayDelta, staffDelta, { extend = false } = {}) {
    const nextStaff = Number(button.dataset.staffIndex) + staffDelta;
    const nextDay = Number(button.dataset.dayIndex) + dayDelta;
    const target = ui.grid.querySelector(`.rota-cell-button[data-staff-index="${nextStaff}"][data-day-index="${nextDay}"]`);
    if (target && !target.disabled && !target.closest('.filtered')) {
      if (canEdit && state.editing) {
        if (extend) {
          if (!state.selectionAnchor) selectSingle(button);
          extendSelection(target);
        } else {
          selectSingle(target);
        }
      }
      button.tabIndex = -1;
      target.tabIndex = 0;
      target.focus({ preventScroll: true });
      ensureStickyDayVisible(nextDay);
      target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  }

  function getMoreMenu() {
    let menu = app.querySelector('[data-more-menu]');
    if (menu) return menu;
    menu = create('div', 'context-menu more-menu');
    menu.dataset.moreMenu = '';
    menu.hidden = true;
    const heading = create('div', '', 'ROTA OPTIONS');
    const monthWrap = create('label', 'more-month-field');
    monthWrap.append(create('span', '', 'Jump to month'));
    const input = document.createElement('input');
    input.type = 'month'; input.min = `${new Date().getFullYear() - 3}-01`; input.max = `${new Date().getFullYear() + 5}-12`;
    monthWrap.append(input);
    const refresh = create('button', '', '↻  Refresh rota'); refresh.type = 'button'; refresh.dataset.moreAction = 'refresh';
    const print = create('button', '', '▤  Print current view'); print.type = 'button'; print.dataset.moreAction = 'print';
    menu.append(heading, monthWrap, refresh, print);
    if (canManage) {
      const shiftTypes = create('button', '');
      shiftTypes.append(hub.icon('calendar-dots'), ' Manage Rota Key');
      shiftTypes.type = 'button';
      shiftTypes.dataset.moreAction = 'shift-types';
      const team = create('button', '', '◎  Manage Rota Team');
      team.type = 'button';
      team.dataset.moreAction = 'team';
      menu.append(shiftTypes, team);
    }
    app.append(menu);
    input.addEventListener('change', () => { if (input.value) loadMonth(input.value); menu.hidden = true; });
    menu.addEventListener('click', (event) => {
      const action = event.target.closest('[data-more-action]')?.dataset.moreAction;
      if (action === 'refresh') loadMonth(state.month, { announce: true, preserveScroll: true });
      if (action === 'print') window.print();
      if (action === 'shift-types') openShiftTypeManager();
      if (action === 'team') openStaffDialog();
      if (action) menu.hidden = true;
    });
    return menu;
  }

  ui.previous?.addEventListener('click', () => navigatePeriod(-1));
  ui.next?.addEventListener('click', () => navigatePeriod(1));
  ui.today?.addEventListener('click', showToday);
  ui.jumpToday?.addEventListener('click', jumpToToday);
  ui.fullscreenButton?.addEventListener('click', toggleFullscreen);
  ui.fitMonthButton?.addEventListener('click', toggleFitMonth);
  ui.viewButtons.forEach((button) => button.addEventListener('click', () => setViewMode(button.dataset.rotaView)));
  ui.toggleEdit?.addEventListener('click', () => setEditing(!state.editing));
  ui.finishEdit?.addEventListener('click', () => setEditing(false));
  ui.selectButton?.addEventListener('click', () => setSelectionMode(!state.selectionMode));
  ui.copySelectionButton?.addEventListener('click', () => {
    const focus = state.selectionFocus
      ? cellButtonAt(state.selectionFocus.staffIndex, state.selectionFocus.dayIndex)
      : null;
    if (focus) copyCell(focus);
  });
  ui.pasteSelectionButton?.addEventListener('click', () => {
    const focus = state.selectionFocus
      ? cellButtonAt(state.selectionFocus.staffIndex, state.selectionFocus.dayIndex)
      : null;
    if (focus) pasteCell(focus);
  });
  ui.undoButton?.addEventListener('click', () => performHistory('undo'));
  ui.redoButton?.addEventListener('click', () => performHistory('redo'));
  app.querySelector('[data-manage-staff]')?.addEventListener('click', openStaffDialog);
  app.querySelector('[data-manage-shift-types]')?.addEventListener('click', openShiftTypeManager);
  app.querySelector('[data-open-publish]')?.addEventListener('click', () => hub.showDialog(ui.publishDialog));
  ui.paintPalette?.addEventListener('click', (event) => {
    const option = event.target.closest('[data-code]');
    if (!option) return;
    setPaintCode(option.dataset.code);
    if (state.selectionMode) setSelectionMode(false);
  });
  ui.staffFilter?.addEventListener('input', () => {
    state.filter = ui.staffFilter.value.trim().toLowerCase();
    applyFilter();
    clearSelection({ keepClipboard: true });
  });

  app.addEventListener('click', (event) => {
    const add = event.target.closest('[data-add-day-note-row]');
    const remove = event.target.closest('[data-remove-day-note-row]');
    if (!add && !remove) return;
    event.preventDefault();
    if (add) addDayNoteRow();
    else removeDayNoteRow(Number(remove.dataset.removeDayNoteRow));
  });

  app.addEventListener('pointerdown', event => {
    const handle = event.target.closest('[data-resize-note-row]');
    if (!handle || state.noteRowsBusy || noteRowDrag || event.button !== 0) return;
    event.preventDefault();
    event.stopPropagation();
    closeNoteResizeMenu();
    const rowId = Number(handle.dataset.resizeNoteRow);
    if (armedNoteRow !== null && armedNoteRow !== rowId) armNoteRowResize();
    const armed = canManage && armedNoteRow === rowId;
    const usingControl = canManage && event.pointerType !== 'touch' && event.ctrlKey;
    const label = handle.closest('.note-label');
    const scale = noteRowScale();
    const startHeight = label.getBoundingClientRect().height / scale;
    const drag = { handle, pointerId: event.pointerId, rowId, month: state.month, layout: noteRowLayout(),
      startX: event.clientX, startY: event.clientY, startHeight, height: Math.round(startHeight), scale,
      moved: false, holdTimer: null, forAll: armed || usingControl, requiresControl: usingControl && !armed };
    noteRowDrag = drag;
    state.noteRowResizing = true;
    handle.focus({ preventScroll: true });
    handle.classList.add('resizing');
    updateNoteResizeGrip(handle);
    updateNoteResizeControl(usingControl);
    handle.setPointerCapture(event.pointerId);
    if (canManage && event.pointerType === 'touch') {
      drag.holdTimer = window.setTimeout(() => {
        if (noteRowDrag !== drag) return;
        finishNoteRowDrag(null, true);
        openNoteResizeMenu(handle);
      }, 500);
    }
  }, true);
  app.addEventListener('pointermove', event => {
    if (!noteRowDrag || event.pointerId !== noteRowDrag.pointerId) return;
    event.preventDefault();
    event.stopPropagation();
    if (noteRowDrag.holdTimer !== null) {
      const distance = Math.hypot(event.clientX - noteRowDrag.startX, event.clientY - noteRowDrag.startY);
      if (distance < 6) return;
      window.clearTimeout(noteRowDrag.holdTimer);
      noteRowDrag.holdTimer = null;
    }
    const limits = noteRowHeightLimits();
    if (Math.abs(event.clientY - noteRowDrag.startY) >= 2) noteRowDrag.moved = true;
    noteRowDrag.height = Math.max(limits.min, Math.min(limits.max, Math.round(noteRowDrag.startHeight + (event.clientY - noteRowDrag.startY) / noteRowDrag.scale)));
    applyNoteRowHeights();
    scheduleRotaContentMeasure();
    scheduleStickyMeasure();
  }, true);
  app.addEventListener('pointerup', event => {
    const name = event.target.closest('[data-rename-note-row]');
    if (name && event.pointerType === 'touch') beginNoteRowNameEdit(name);
    finishNoteRowDrag(event);
  }, true);
  app.addEventListener('pointercancel', event => finishNoteRowDrag(event, true), true);
  app.addEventListener('lostpointercapture', event => finishNoteRowDrag(event, true), true);
  window.addEventListener('blur', () => {
    updateNoteResizeControl(false);
    finishNoteRowDrag(null, true);
    closeNoteResizeMenu();
    armNoteRowResize();
  });
  app.addEventListener('contextmenu', event => {
    const handle = event.target.closest('[data-resize-note-row]');
    if (!handle || !canManage) return;
    event.preventDefault();
    event.stopPropagation();
    if (noteRowDrag?.moved) return;
    finishNoteRowDrag(null, true);
    openNoteResizeMenu(handle);
  }, true);
  ui.noteResizeForAll?.addEventListener('click', () => {
    if (!noteResizeMenuGrip || !canManage || state.noteRowsBusy) return;
    const rowId = Number(noteResizeMenuGrip.dataset.resizeNoteRow);
    armNoteRowResize(armedNoteRow === rowId ? null : rowId);
    closeNoteResizeMenu(true);
  });
  app.addEventListener('dblclick', event => {
    const name = event.target.closest('[data-rename-note-row]');
    if (name) {
      event.preventDefault();
      event.stopPropagation();
      beginNoteRowNameEdit(name);
      return;
    }
    const handle = event.target.closest('[data-resize-note-row]');
    if (!handle) return;
    event.preventDefault();
    event.stopPropagation();
    const rowId = Number(handle.dataset.resizeNoteRow);
    saveNoteRowHeight(rowId, null, { forAll: canManage && (armedNoteRow === rowId || event.ctrlKey) });
  }, true);
  app.addEventListener('keydown', event => {
    const name = event.target.closest('[data-rename-note-row]');
    if (name && ['Enter', 'F2', ' '].includes(event.key)) {
      event.preventDefault();
      event.stopPropagation();
      beginNoteRowNameEdit(name);
      return;
    }
    const handle = event.target.closest('[data-resize-note-row]');
    if (!handle) return;
    if (canManage && (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10'))) {
      event.preventDefault();
      event.stopPropagation();
      openNoteResizeMenu(handle);
      return;
    }
    if (!['ArrowUp', 'ArrowDown', 'Home', 'Escape'].includes(event.key) || (event.key !== 'Escape' && (event.ctrlKey || event.metaKey))) return;
    event.preventDefault();
    event.stopPropagation();
    if (event.key === 'Escape') { finishNoteRowDrag(null, true); armNoteRowResize(); return; }
    if (state.noteRowsBusy || noteRowDrag) return;
    const limits = noteRowHeightLimits();
    const id = Number(handle.dataset.resizeNoteRow);
    const current = noteRowHeight(id) ?? Math.round(handle.closest('.note-label').getBoundingClientRect().height / noteRowScale());
    const height = event.key === 'Home' ? null : Math.max(limits.min, Math.min(limits.max, current + (event.key === 'ArrowDown' ? 1 : -1) * (event.shiftKey ? 32 : 8)));
    saveNoteRowHeight(id, height, { forAll: canManage && armedNoteRow === id });
  }, true);

  ui.grid.addEventListener('click', (event) => {
    if (consumeDragClick(event)) return;
    if (event.target.closest('.rota-calendar-event')) return;
    const repeatOrigin = event.target.closest('[data-edit-day-repeat]');
    if (repeatOrigin) {
      openDayNote(repeatOrigin.dataset.editDayRepeat, Number(repeatOrigin.closest('.note-cell').dataset.noteRowId), { dateSettings: true });
      return;
    }
    const expand = event.target.closest('.day-note-expand-trigger,.rota-calendar-summary');
    if (expand) {
      event.preventDefault();
      openDayNoteReader(expand);
      return;
    }
    const header = event.target.closest('.date-head.note-button, .note-cell.note-button');
    if (header) { openDayNote(header.dataset.date, Number(header.dataset.noteRowId) || 0, { dateSettings: header.classList.contains('date-head') }); return; }
    const button = event.target.closest('.rota-cell-button');
    if (!button) return;
    if (canEdit && state.editing && event.shiftKey) {
      event.preventDefault();
      if (!state.selectionAnchor) selectSingle(button);
      else extendSelection(button);
      button.focus({ preventScroll: true });
      return;
    }
    if (state.selectionMode) {
      event.preventDefault();
      return;
    }
    if (!canEdit || !state.editing || state.lastPointerType === 'touch') openEntryDialog(button);
  });
  document.addEventListener('pointerdown', (event) => {
    if (!dayNoteReaderTrigger || dayNoteReader.hidden) return;
    if (dayNoteReader.contains(event.target) || dayNoteReaderTrigger.contains(event.target)) return;
    if (event.target.closest('.day-note-expand-trigger,.rota-calendar-summary')?.closest('.note-cell')
      === dayNoteReaderTrigger.closest('.note-cell')) return;
    closeDayNoteReader();
  }, true);
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !dayNoteReaderTrigger) return;
    event.preventDefault();
    closeDayNoteReader(true);
  }, true);
  document.addEventListener('scroll', (event) => {
    // The sticky header mirrors grid panning in the next animation frame.
    // Its synthetic follow-up scroll must not dismiss a newly opened reader.
    if (!dayNoteReaderTrigger || event.target === ui.dayHeadClip
      || (event.target instanceof Node && dayNoteReader.contains(event.target))) return;
    positionDayNoteReader();
  }, true);
  ui.dayHead?.addEventListener('click', (event) => {
    if (consumeDragClick(event)) return;
    const header = event.target.closest('.date-head.note-button');
    if (header) openDayNote(header.dataset.date);
  });
  ui.dayHead?.addEventListener('keydown', (event) => {
    const header = event.target.closest('.date-head.note-button');
    if (!header || !['Enter', ' '].includes(event.key)) return;
    event.preventDefault();
    openDayNote(header.dataset.date);
  });
  ui.grid.addEventListener('dblclick', (event) => {
    if (consumeDragClick(event)) return;
    const button = event.target.closest('.rota-cell-button');
    if (!button) return;
    event.preventDefault();
    openEntryDialog(button);
  });
  ui.grid.addEventListener('contextmenu', (event) => {
    const button = event.target.closest('.rota-cell-button');
    if (!button) return;
    event.preventDefault();
    showContextMenu(button, event.clientX, event.clientY);
  });
  ui.grid.addEventListener('pointerdown', (event) => {
    const button = event.target.closest('.rota-cell-button');
    if (!button) return;
    state.lastPointerType = event.pointerType || '';
    if (!state.editing || event.button !== 0) return;
    if (state.selectionMode) {
      event.preventDefault();
      event.stopPropagation();
      state.selecting = true;
      if (state.selectionAwaitingDestination || !state.selectionAnchor || (event.pointerType !== 'touch' && !event.shiftKey)) {
        selectSingle(button);
      } else {
        extendSelection(button);
      }
      state.selectionAwaitingDestination = false;
      button.focus({ preventScroll: true });
      return;
    }
    if (event.shiftKey || event.pointerType === 'touch') return;
    selectSingle(button);
    state.painting = true;
    state.pointerPainted = true;
    button.focus({ preventScroll: true });
    paintCell(button);
  });
  ui.grid.addEventListener('pointerover', (event) => {
    const button = event.target.closest('.rota-cell-button');
    if (!button) return;
    if (event.relatedTarget instanceof Node && button.contains(event.relatedTarget)) return;
    window.clearTimeout(state.hoverHideTimer);
    if (state.dragPan?.dragging) { hideHoverCard(); return; }
    if (state.selectionMode && state.selecting && (event.buttons & 1) === 1) {
      extendSelection(button);
      return;
    }
    if (state.painting && state.editing && (event.buttons & 1) === 1) paintCell(button);
    window.clearTimeout(state.hoverTimer);
    state.hoverTimer = window.setTimeout(() => showHoverCard(button), 420);
  });
  ui.grid.addEventListener('pointerout', (event) => {
    const button = event.target.closest('.rota-cell-button');
    if (!button || (event.relatedTarget instanceof Node && button.contains(event.relatedTarget))) return;
    window.clearTimeout(state.hoverTimer);
    if (!ui.hoverCard.hidden && ui.hoverCard.classList.contains('has-private-replies')) scheduleHoverCardHide();
    else hideHoverCard();
  });
  ui.grid.addEventListener('focusin', (event) => {
    const button = event.target.closest('.rota-cell-button');
    if (!button || document.querySelector('dialog[open]') || !canUsePrivateNote(button.dataset.staffId, button.dataset.date)
      || !privateNoteFor(button.dataset.staffId, button.dataset.date)) return;
    window.clearTimeout(state.hoverHideTimer);
    showHoverCard(button);
  });
  ui.grid.addEventListener('focusout', (event) => {
    if (event.target.closest('.rota-cell-button')) scheduleHoverCardHide();
  });
  ui.hoverCard.addEventListener('pointerenter', () => {
    window.clearTimeout(state.hoverTimer);
    window.clearTimeout(state.hoverHideTimer);
  });
  ui.hoverCard.addEventListener('pointerleave', scheduleHoverCardHide);
  ui.hoverCard.addEventListener('focusin', () => window.clearTimeout(state.hoverHideTimer));
  ui.hoverCard.addEventListener('focusout', scheduleHoverCardHide);
  ui.hoverCard.addEventListener('click', (event) => {
    const control = event.target.closest('[data-hover-private-replies]');
    const button = hoverSourceButton();
    if (!control || !button) return;
    const { staffId, date } = button.dataset;
    const note = privateNoteFor(staffId, date);
    if (Number(note?.id) !== Number(control.dataset.noteId) || !canUsePrivateNote(staffId, date)) return;
    button.focus({ preventScroll: true });
    hideHoverCard();
    openPrivateNote(Number(staffId), date, { showReplies: true });
  });
  ui.hoverCard.addEventListener('keydown', (event) => {
    if (event.key !== 'Tab' || !event.shiftKey) return;
    const button = hoverSourceButton();
    if (button) { event.preventDefault(); button.focus({ preventScroll: true }); }
  });
  document.addEventListener('pointerup', () => {
    state.painting = false;
    state.selecting = false;
    window.setTimeout(() => { state.pointerPainted = false; }, 0);
  });
  document.addEventListener('pointercancel', () => {
    state.painting = false;
    state.selecting = false;
  });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && ui.privateNoteDialog?.open && ui.privateReplies?.open) loadPrivateReplies({ refresh: true });
  });
  ui.grid.addEventListener('keydown', (event) => {
    const button = event.target.closest('.rota-cell-button');
    if (!button) return;
    if (event.key === 'Tab' && !event.shiftKey && !ui.hoverCard.hidden && ui.hoverCard.dataset.cellKey === button.dataset.cellKey) {
      const replies = ui.hoverCard.querySelector('[data-hover-private-replies]');
      if (replies) { event.preventDefault(); replies.focus(); return; }
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'c' && canEdit) { event.preventDefault(); copyCell(button); return; }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'v' && canEdit) { event.preventDefault(); pasteCell(button); return; }
    if (event.key === 'ArrowLeft') { event.preventDefault(); moveCellFocus(button, -1, 0, { extend: event.shiftKey }); }
    if (event.key === 'ArrowRight') { event.preventDefault(); moveCellFocus(button, 1, 0, { extend: event.shiftKey }); }
    if (event.key === 'ArrowUp') { event.preventDefault(); moveCellFocus(button, 0, -1, { extend: event.shiftKey }); }
    if (event.key === 'ArrowDown') { event.preventDefault(); moveCellFocus(button, 0, 1, { extend: event.shiftKey }); }
    if (event.key === 'Enter') { event.preventDefault(); openEntryDialog(button); }
    if (event.key === ' ' && state.editing && !state.selectionMode) { event.preventDefault(); paintCell(button); }
    if ((event.key === 'Delete' || event.key === 'Backspace') && state.editing) { event.preventDefault(); paintCell(button, ''); }
  });

  ui.shiftChooser?.addEventListener('click', (event) => {
    const choice = event.target.closest('[data-code]');
    if (!choice || !canEdit) return;
    const form = ui.entryForm;
    const type = form.elements.namedItem('type_code');
    const changed = type.value !== choice.dataset.code;
    type.value = choice.dataset.code;
    form.elements.namedItem('display_code').dataset.manual = 'false';
    if (changed) {
      const saved = entryFor(form.elements.namedItem('staff_id').value, form.elements.namedItem('date').value);
      loadWorkingHours(saved?.type_code === type.value ? saved : null);
      syncWorkingHoursVisibility();
    }
    renderShiftChooser(choice.dataset.code);
    syncSickLeaveVisibility();
    syncAnnualLeaveVisibility();
    updateSuggestedCode();
    syncTrackedHoursVisibility();
    syncShiftLinkVisibility();
  });
  workShiftType?.addEventListener('change', syncWorkingHoursDefaults);
  workHoursPanel?.addEventListener('input', (event) => {
    if (!workHoursDraft || ![workStartTime, workEndTime].includes(event.target)) return;
    workHoursDraft.edited = true;
    updateWorkingHoursSummary();
  });
  resetWorkHours?.addEventListener('click', () => {
    if (!workHoursDraft || !canEdit) return;
    workHoursDraft.edited = true;
    workStartTime.value = workHoursDraft.defaults.start;
    workEndTime.value = workHoursDraft.defaults.end;
    workStartTime.focus({ preventScroll: true });
    updateWorkingHoursSummary();
  });
  const trackedHoursAmountField = '[data-rota-hours-hours], [data-rota-hours-minutes]';
  trackedHours.save?.addEventListener('click', saveTrackedHours);
  trackedHours.reload?.addEventListener('click', loadTrackedHours);
  trackedHours.container?.addEventListener('change', () => updateTrackedHoursControls());
  trackedHours.container?.addEventListener('input', (event) => {
    if (event.target.matches(trackedHoursAmountField)) updateTrackedHoursControls();
  });
  trackedHours.container?.addEventListener('click', (event) => {
    if (event.target.closest('[data-rota-hours-remove]')) trackedHours.add.focus({ preventScroll: true });
  });
  trackedHours.container?.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || !event.target.matches('input')) return;
    event.preventDefault();
    if (event.target.matches(trackedHoursAmountField)) saveTrackedHours();
  });
  ui.entryModeButtons.forEach((button) => button.addEventListener('click', () => {
    if (canEdit) setEntryMode(button.dataset.entryMode);
  }));
  ui.entryForm?.elements.namedItem('display_code')?.addEventListener('input', (event) => { event.target.dataset.manual = 'true'; });
  ['extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'].forEach((name) => ui.entryForm?.elements.namedItem(name)?.addEventListener('change', updateSuggestedCode));
  ['extra_duty', 'shift_swap', 'pattern_changed', 'pending_confirmation'].forEach((flag) => ui.entryForm?.elements.namedItem(flag)?.addEventListener('change', syncTrackedHoursVisibility));
  ui.entryForm?.elements.namedItem('shift_swap')?.addEventListener('change', syncShiftLinkVisibility);
  for (const link of shiftLinks) {
    link.toggle?.addEventListener('click', () => {
      setShiftLinkEditor(link, link.editor.hidden);
      syncShiftLinkVisibility();
    });
    link.date?.addEventListener('change', () => loadShiftOptions(link));
    link.select?.addEventListener('change', () => {
      link.draft.target = link.draft.options.find((shift) => String(shift.id) === link.select.value) ?? null;
      renderShiftLink(link);
    });
    link.unlink?.addEventListener('click', () => {
      link.draft.target = null;
      renderShiftLink(link);
      (link.select.disabled ? link.date : link.select).focus({ preventScroll: true });
    });
  }
  ui.entryDialog?.addEventListener('close', () => {
    if (ui.entryDialog.open) return;
    shiftLinks.forEach((link) => link.draft?.controller?.abort());
    resetTrackedHours();
  });
  ui.entryForm?.addEventListener('submit', (event) => { event.preventDefault(); submitEntryForm(); });
  ui.entryForm?.elements.namedItem('sick_leave_counted')?.addEventListener('change', syncSickLeaveVisibility);
  ui.entryForm?.elements.namedItem('leave_counted')?.addEventListener('change', syncAnnualLeaveVisibility);
  app.querySelector('[data-clear-entry]')?.addEventListener('click', async () => {
    await submitEntryForm({ clear: true });
  });
  app.querySelector('[data-copy-entry]')?.addEventListener('click', () => {
    const button = ui.grid.querySelector(`[data-cell-key="${escapeSelector(ui.entryForm.dataset.cellKey)}"]`);
    if (copyCell(button, { forceSingle: true })) hub.closeDialog(ui.entryDialog);
  });
  app.querySelector('[data-paste-entry]')?.addEventListener('click', async () => {
    const button = ui.grid.querySelector(`[data-cell-key="${escapeSelector(ui.entryForm.dataset.cellKey)}"]`);
    if (await pasteCell(button)) hub.closeDialog(ui.entryDialog);
  });
  app.querySelector('[data-open-private-note]')?.addEventListener('click', () => {
    const staffId = Number(ui.entryPrivatePanel?.dataset.staffId);
    const date = ui.entryPrivatePanel?.dataset.date;
    if (!staffId || !date) return;
    hub.closeDialog(ui.entryDialog);
    openPrivateNote(staffId, date);
  });
  app.querySelector('[data-open-private-note-replies]')?.addEventListener('click', () => {
    const staffId = Number(ui.entryPrivatePanel?.dataset.staffId);
    const date = ui.entryPrivatePanel?.dataset.date;
    if (!staffId || !date) return;
    hub.closeDialog(ui.entryDialog);
    openPrivateNote(staffId, date, { showReplies: true });
  });
  ui.privateReplyInput?.addEventListener('input', updatePrivateNoteBusy);
  ui.privateReplyInput?.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
      event.preventDefault();
      sendPrivateReply();
    }
  });
  ui.privateReplySend?.addEventListener('click', sendPrivateReply);
  ui.privateReplyRetry?.addEventListener('click', () => loadPrivateReplies());
  ui.privateNoteDialog?.addEventListener('close', () => {
    if (ui.privateNoteDialog.open) return;
    privateThread.controller?.abort();
    privateThread.sequence += 1;
    privateRepliesDisclosure?.setOpen(false, { animate: false });
  });
  ui.privateNoteForm?.elements.namedItem('content')?.addEventListener('input', (event) => {
    const count = app.querySelector('[data-private-note-count]');
    if (count) count.textContent = String(event.target.value.length);
  });
  ui.privateNoteForm?.addEventListener('submit', (event) => {
    event.preventDefault();
    savePrivateNote();
  });
  app.querySelector('[data-delete-private-note]')?.addEventListener('click', async () => {
    const accepted = await hub.confirm({
      title: 'Delete this private note?',
      message: 'The note and its replies will be permanently removed. The shift itself will not be changed.',
      confirmLabel: 'Delete note',
      danger: true,
    });
    if (accepted) savePrivateNote({ remove: true });
  });
  ui.dayNoteForm?.elements.namedItem('bank_holiday')?.addEventListener('change', (event) => {
    const titleWrap = app.querySelector('[data-bank-holiday-title-wrap]');
    titleWrap.hidden = !event.target.checked;
    if (event.target.checked) {
      const title = ui.dayNoteForm.elements.namedItem('bank_holiday_title');
      if (!title.value.trim()) title.value = 'Bank holiday';
      window.setTimeout(() => title.focus(), 20);
    }
  });
  ui.dayNoteForm?.elements.namedItem('note')?.addEventListener('input', (event) => {
    app.querySelector('[data-note-count]').textContent = String(event.target.value.length);
    updateTextFormatPreview('day');
  });
  ui.dayNoteForm?.elements.namedItem('note_ends_on')?.addEventListener('change', updateDayNoteRangeControl);
  ui.dayNoteForm?.querySelector('[data-repeat-schedule]')?.addEventListener('change', () => dayRepeat?.refresh({ animate: true }));
  dayRepeatScope?.select.addEventListener('change', () => {
    if (!dayNoteEdit) return;
    rememberDayNoteDraft();
    fillDayNoteEditor();
  });
  ui.dayNoteSingle?.addEventListener('click', () => {
    const form = ui.dayNoteForm;
    form.elements.namedItem('note_ends_on').value = form.elements.namedItem('date').value;
    updateDayNoteRangeControl();
  });
  ['note_text_color', 'note_font_size_px', 'note_bold', 'note_italic', 'note_underline', 'note_align'].forEach((name) => {
    ['input', 'change'].forEach((eventName) => ui.dayNoteForm?.elements.namedItem(name)?.addEventListener(eventName, () => updateTextFormatPreview('day')));
  });
  ui.entryForm?.elements.namedItem('cell_text')?.addEventListener('input', (event) => {
    app.querySelector('[data-cell-text-count]').textContent = String(event.target.value.length);
    updateTextFormatPreview('cell');
  });
  ['cell_text_color', 'cell_text_size_px', 'cell_text_bold', 'cell_text_italic', 'cell_text_underline', 'cell_text_align'].forEach((name) => {
    ['input', 'change'].forEach((eventName) => ui.entryForm?.elements.namedItem(name)?.addEventListener(eventName, () => updateTextFormatPreview('cell')));
  });
  ui.dayColourPicker?.addEventListener('input', (event) => setDayColourControl(event.target.value));
  ui.clearDayColour?.addEventListener('click', () => setDayColourControl(''));
  ui.dayNoteForm?.addEventListener('submit', (event) => { event.preventDefault(); saveDayNote(false); });
  app.querySelector('[data-clear-note]')?.addEventListener('click', () => saveDayNote(true));
  ui.publishForm?.addEventListener('submit', (event) => { event.preventDefault(); saveMonthSettings(); });
  ui.shiftTypeList?.addEventListener('click', (event) => {
    const id = Number(event.target.closest('[data-shift-type-id]')?.dataset.shiftTypeId);
    const type = state.data.shift_types.find((item) => item.id === id);
    if (type) selectShiftType(type);
  });
  app.querySelector('[data-new-shift-type]')?.addEventListener('click', () => selectShiftType(null));
  ui.shiftTypeForm?.addEventListener('submit', (event) => { event.preventDefault(); saveShiftType(); });
  ui.shiftTypeForm?.elements.namedItem('code')?.addEventListener('input', (event) => {
    event.target.value = event.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 12);
    event.target.setCustomValidity(event.target.value === 'CLEAR' ? 'CLEAR is a protected system action.' : '');
    updateShiftTypePreview();
  });
  ['name', 'color', 'text_color'].forEach((name) => ui.shiftTypeForm?.elements.namedItem(name)?.addEventListener('input', updateShiftTypePreview));
  ui.shiftTypeForm?.elements.namedItem('rota_effect')?.addEventListener('change', updateShiftTypePreview);
  app.querySelector('[data-delete-shift-type]')?.addEventListener('click', deleteShiftType);

  ui.contextShifts?.addEventListener('click', (event) => {
    const option = event.target.closest('[data-code]');
    if (!option || !state.contextCell) return;
    const cell = state.contextCell;
    hideContextMenu();
    if (!state.editing) setEditing(true);
    paintCell(cell, option.dataset.code);
  });
  app.querySelector('[data-context-details]')?.addEventListener('click', () => {
    const cell = state.contextCell;
    hideContextMenu();
    if (cell) openEntryDialog(cell);
  });
  app.querySelector('[data-context-reminder]')?.addEventListener('click', () => {
    const cell = state.contextCell;
    hideContextMenu();
    if (cell) window.open(reminderUrlFor(cell.dataset.date, cell.dataset.staffId), '_blank', 'noopener');
  });
  app.querySelector('[data-context-private-note]')?.addEventListener('click', () => {
    const cell = state.contextCell;
    hideContextMenu();
    if (cell) openPrivateNote(Number(cell.dataset.staffId), cell.dataset.date);
  });
  app.querySelector('[data-context-copy]')?.addEventListener('click', () => {
    const cell = state.contextCell;
    hideContextMenu();
    copyCell(cell);
  });
  app.querySelector('[data-context-paste]')?.addEventListener('click', () => {
    const cell = state.contextCell;
    hideContextMenu();
    pasteCell(cell);
  });
  app.querySelector('[data-context-clear]')?.addEventListener('click', () => {
    const cell = state.contextCell;
    hideContextMenu();
    if (cell) { if (!state.editing) setEditing(true); paintCell(cell, ''); }
  });

  let draggedStaff = null;
  let staffOrderBeforeDrag = '';
  ui.staffList?.addEventListener('dragstart', (event) => {
    const row = event.target.closest('[data-staff-id]');
    if (!row) return;
    draggedStaff = row;
    staffOrderBeforeDrag = staffOrderIds().join(',');
    row.classList.add('dragging');
    event.dataTransfer.effectAllowed = 'move';
  });
  ui.staffList?.addEventListener('dragover', (event) => {
    const row = event.target.closest('[data-staff-id]');
    if (!row || !draggedStaff || row === draggedStaff) return;
    // Temporary cover remains below every permanent or vacant position.
    // Custom ordering is still available independently within either group.
    if (row.classList.contains('temporary-position') !== draggedStaff.classList.contains('temporary-position')) {
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'none';
      return;
    }
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
    const bounds = row.getBoundingClientRect();
    ui.staffList.insertBefore(draggedStaff, event.clientY < bounds.top + bounds.height / 2 ? row : row.nextSibling);
  });
  ui.staffList?.addEventListener('dragend', () => {
    if (!draggedStaff) return;
    draggedStaff?.classList.remove('dragging');
    draggedStaff = null;
    if (staffOrderIds().join(',') !== staffOrderBeforeDrag) saveStaffOrder();
    staffOrderBeforeDrag = '';
  });
  ui.staffList?.addEventListener('click', (event) => {
    const editId = event.target.closest('[data-edit-staff]')?.dataset.editStaff;
    const archiveId = event.target.closest('[data-archive-staff]')?.dataset.archiveStaff;
    const vacateId = event.target.closest('[data-vacate-position]')?.dataset.vacatePosition;
    const fillId = event.target.closest('[data-fill-position]')?.dataset.fillPosition;
    const cancelMoveButton = event.target.closest('[data-cancel-position-change]');
    if (editId) editStaff(staffFor(editId));
    if (archiveId) archiveStaff(staffFor(archiveId));
    if (vacateId) openVacatePosition(staffFor(vacateId));
    if (fillId) openFillPosition(staffFor(fillId));
    if (cancelMoveButton) {
      cancelPositionChange(
        staffFor(cancelMoveButton.dataset.cancelPositionChange),
        cancelMoveButton.dataset.effectiveDate,
      );
    }
  });
  ui.vacatePositionForm?.addEventListener('submit', (event) => { event.preventDefault(); submitVacatePosition(); });
  ['effective_date', 'vacant_until'].forEach((name) => ui.vacatePositionForm?.elements.namedItem(name)?.addEventListener('change', () => updateVacateDates()));
  ui.fillPositionForm?.addEventListener('submit', (event) => { event.preventDefault(); submitFillPosition(); });
  ui.fillPositionForm?.elements.namedItem('source_staff_id')?.addEventListener('change', updatePositionMoveSummary);
  ui.fillPositionForm?.elements.namedItem('user_id')?.addEventListener('change', updatePositionMoveSummary);
  ui.fillPositionForm?.elements.namedItem('source_type')?.addEventListener('change', () => {
    populatePositionSources();
    const form = ui.fillPositionForm;
    const field = form.querySelector(form.elements.namedItem('source_type').value === 'account' ? '[data-position-account-field]' : '[data-position-rota-field]');
    if (field?.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      field.animate([{ opacity: 0, transform: 'translateY(-4px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, easing: 'ease-out' });
    }
  });
  ui.fillPositionForm?.elements.namedItem('effective_date')?.addEventListener('change', populatePositionSources);
  ui.addStaffForm?.addEventListener('submit', (event) => { event.preventDefault(); addStaff(event.currentTarget); });
  ui.addVacantPositionForm?.addEventListener('submit', (event) => { event.preventDefault(); addStaff(event.currentTarget); });
  app.querySelector('[data-cancel-vacant-position]')?.addEventListener('click', () => vacantPositionDisclosure.setOpen(false));
  ui.addVacantPositionForm?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault(); event.stopPropagation();
      vacantPositionDisclosure.setOpen(false);
    }
  });
  const temporaryPersonTransition = ui.addStaffForm ? hub.createSizeTransition(ui.addStaffForm) : null;
  ui.temporaryReuse?.addEventListener('change', () => temporaryPersonTransition.change(updateTemporaryPerson));
  ui.addStaffForm?.elements.namedItem('display_name')?.addEventListener('input', () => {
    ui.addStaffForm.elements.namedItem('different_person').checked = false;
    updateTemporaryDuplicateHint();
  });
  ui.addStaffForm?.elements.namedItem('different_person')?.addEventListener('change', updateTemporaryDuplicateHint);
  app.querySelector('[data-refresh-temporary-staff]')?.addEventListener('click', () => loadTemporaryStaff({ force: true }));
  app.querySelector('[data-edit-reused-temporary]')?.addEventListener('click', () => {
    const member = (state.temporaryStaff || []).find((candidate) => candidate.id === Number(ui.temporaryReuse.value));
    if (member) editStaff(member);
  });
  app.querySelectorAll('[data-add-tab]').forEach((tab) => tab.addEventListener('click', () => temporaryPersonTransition.change(() => setAddStaffTab(tab.dataset.addTab))));

  ui.moreButton?.addEventListener('click', (event) => {
    event.stopPropagation();
    const menu = getMoreMenu();
    menu.hidden = !menu.hidden;
    if (!menu.hidden) {
      menu.querySelector('input[type="month"]').value = state.month;
      const rect = ui.moreButton.getBoundingClientRect();
      menu.style.left = `${Math.max(8, rect.right - menu.offsetWidth)}px`;
      menu.style.top = `${rect.bottom + 7}px`;
    }
  });
  document.addEventListener('pointerdown', (event) => {
    if (ui.noteResizeMenu?.contains(event.target)) return;
    const grip = event.target.closest?.('[data-resize-note-row]');
    if (grip !== noteResizeMenuGrip) closeNoteResizeMenu();
    if (armedNoteRow !== null && Number(grip?.dataset.resizeNoteRow) !== armedNoteRow) armNoteRowResize();
  }, true);
  document.addEventListener('click', (event) => {
    if (!ui.context.contains(event.target)) hideContextMenu();
    const more = app.querySelector('[data-more-menu]');
    if (more && !more.contains(event.target) && event.target !== ui.moreButton) more.hidden = true;
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Control') updateNoteResizeControl(event.ctrlKey);
    if (event.key === 'Escape') {
      if (noteResizeMenuGrip) { event.preventDefault(); closeNoteResizeMenu(true); return; }
      if (armedNoteRow !== null) { event.preventDefault(); armNoteRowResize(); return; }
      hideContextMenu();
      if (ui.hoverCard.contains(document.activeElement)) hoverSourceButton()?.focus({ preventScroll: true });
      hideHoverCard();
      if (state.selectionMode) setSelectionMode(false);
      if (state.selection) clearSelection({ keepClipboard: true });
      closeFallbackFullscreen();
    }
    if (!canEdit || !state.editing || !(event.ctrlKey || event.metaKey) || event.altKey) return;
    const target = event.target instanceof Element ? event.target : null;
    if (target?.matches('input, textarea, select') || target?.closest('[contenteditable="true"]') || document.querySelector('dialog[open]')) return;
    const key = event.key.toLowerCase();
    const direction = key === 'z' ? (event.shiftKey ? 'redo' : 'undo') : (key === 'y' && !event.shiftKey ? 'redo' : null);
    if (!direction) return;
    event.preventDefault();
    performHistory(direction);
  });
  document.addEventListener('keyup', (event) => {
    if (event.key !== 'Control') return;
    updateNoteResizeControl(event.ctrlKey);
    if (!event.ctrlKey && noteRowDrag?.requiresControl) finishNoteRowDrag(null, true);
  });
  document.addEventListener('keydown', (event) => {
    if (!canEdit || !state.editing || state.selectionMode || event.ctrlKey || event.metaKey || event.altKey) return;
    if (event.key !== '[' && event.key !== ']') return;
    const target = event.target instanceof Element ? event.target : null;
    if (target?.closest('input, textarea, select, [contenteditable="true"], [role="textbox"]') || document.querySelector('dialog[open]')) return;
    event.preventDefault();
    cyclePaintCode(event.key === ']' ? 1 : -1);
  });
  document.addEventListener('fullscreenchange', () => { closeDayNoteReader(); updateFullscreenUi(); });
  window.addEventListener('resize', () => { closeDayNoteReader(); closeNoteResizeMenu(); hideContextMenu(); hideHoverCard(); scheduleFitMonthLayout(); scheduleStickyMeasure(); });
  window.addEventListener('erc:workspace-navigation-change', () => { scheduleFitMonthLayout(); scheduleStickyMeasure(); });
  window.addEventListener('beforeunload', stopLiveTransport);
  ui.dayClip?.addEventListener('scroll', () => {
    paintStickyPan();
    hideContextMenu();
    hideHoverCard({ keepPending: true });
  }, { passive: true });
  ui.dayHeadClip?.addEventListener('wheel', (event) => {
    if (!usesStickyFrame() || state.maximumPan === 0) return;
    const delta = event.shiftKey ? event.deltaY : (Math.abs(event.deltaX) > Math.abs(event.deltaY) ? event.deltaX : 0);
    if (!delta) return;
    event.preventDefault();
    setPanOffset((ui.dayClip?.scrollLeft || 0) + delta);
  }, { passive: false });
  ui.scroll.addEventListener('scroll', () => { closeNoteResizeMenu(); hideContextMenu(); hideHoverCard({ keepPending: true }); }, { passive: true });
  ui.scroll.addEventListener('selectstart', (event) => event.preventDefault());
  ui.scroll.addEventListener('dragstart', (event) => event.preventDefault());
  ui.scroll.addEventListener('pointerdown', () => window.getSelection()?.removeAllRanges(), { passive: true });

  installLiveDragPan();
  updateFullscreenUi();
  loadMonth(state.month);
})();

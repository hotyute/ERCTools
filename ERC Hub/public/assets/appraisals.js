(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-appraisals]');
  if (!hub || !root) return;

  const stateTemplate = root.querySelector('[data-appraisal-state]');
  let state = {};
  try {
    state = JSON.parse(stateTemplate?.content?.textContent || '{}');
  } catch {
    state = {};
  }

  const canManage = root.dataset.canManage === '1';
  const currentUserId = Number(root.dataset.userId || 0);
  let rows = [...root.querySelectorAll('[data-appraisal-row]')];
  const search = root.querySelector('[data-appraisal-search]');
  const statusFilter = root.querySelector('[data-appraisal-status]');
  const filterEmpty = root.querySelector('[data-appraisal-filter-empty]');
  const yearSelect = root.querySelector('[data-appraisal-year]');
  let pendingRegistryView = null;

  function syncRegistryView() {
    const view = root.dataset.appraisalView === 'all' && root.dataset.canManage === '1' ? 'all' : 'mine';
    if (pendingRegistryView === view || root.dataset.canManage !== '1') pendingRegistryView = null;
    root.querySelectorAll('[data-appraisal-view-tab]').forEach((tab) => {
      const active = tab.dataset.appraisalViewTab === view;
      tab.classList.toggle('active', active);
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      tab.setAttribute('aria-busy', String(tab.dataset.appraisalViewTab === pendingRegistryView));
    });
    const panel = root.querySelector('#appraisal-register-panel');
    panel?.setAttribute('aria-labelledby', `appraisal-view-${view}`);
    panel?.setAttribute('aria-busy', String(Boolean(pendingRegistryView)));
    root.classList.toggle('is-appraisal-view-loading', Boolean(pendingRegistryView));
    const status = root.querySelector('[data-appraisal-view-status]');
    if (status) status.hidden = !pendingRegistryView;
  }

  function selectRegistryView(view) {
    if (view === 'all' && root.dataset.canManage !== '1') return;
    if (view === root.dataset.appraisalView && !pendingRegistryView) return;
    const tab = root.querySelector(`[data-appraisal-view-tab="${view}"]`);
    if (!tab) return;
    const next = new URL(tab.href);
    next.hash = window.location.hash;
    if (!window.ERCHubLive?.refresh) {
      window.location.assign(next.href);
      return;
    }
    pendingRegistryView = view;
    window.history.replaceState({}, '', next);
    syncRegistryView();
    window.ERCHubLive.refresh();
  }

  root.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-appraisal-view-tab]');
    if (!tab || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    event.preventDefault(); selectRegistryView(tab.dataset.appraisalViewTab);
  });
  root.addEventListener('keydown', (event) => {
    const tab = event.target.closest('[data-appraisal-view-tab]');
    if (!tab || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    const tabs = [...root.querySelectorAll('[data-appraisal-view-tab]')];
    const index = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
      : (tabs.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
    event.preventDefault(); tabs[index].focus(); selectRegistryView(tabs[index].dataset.appraisalViewTab);
  });
  syncRegistryView();
  const detailDialog = document.querySelector('[data-appraisal-detail-dialog]');
  const detailBody = detailDialog?.querySelector('[data-appraisal-detail-body]');
  const detailFoot = detailDialog?.querySelector('[data-appraisal-detail-foot]');
  const meetingDialog = document.querySelector('[data-appraisal-meeting-dialog]');
  const meetingBody = meetingDialog?.querySelector('[data-appraisal-meeting-body]');
  const editorDialog = document.querySelector('[data-appraisal-editor-dialog]');
  const appraisalForm = editorDialog?.querySelector('[data-appraisal-form]');
  const ratingEditor = appraisalForm?.querySelector('[data-appraisal-ratings]');
  const objectiveEditor = appraisalForm?.querySelector('[data-appraisal-objectives]');
  const noObjectives = appraisalForm?.querySelector('[data-no-objectives]');
  const interviewSection = appraisalForm?.querySelector('[data-appraisal-interview-section]');
  const interviewPicker = appraisalForm?.querySelector('[data-interview-picker]');
  const interviewPickerSearch = appraisalForm?.querySelector('[data-interview-picker-search]');
  const bankDialog = document.querySelector('[data-appraisal-interview-bank-dialog]');
  const bankList = bankDialog?.querySelector('[data-interview-bank-list]');
  const bankForm = bankDialog?.querySelector('[data-interview-bank-form]');
  let selectedInterviewIds = [];
  let orphanedInterviewQuestions = [];
  let retainedInterviewItemIds = [];
  const responseDialog = document.querySelector('[data-appraisal-response-dialog]');
  const responseForm = responseDialog?.querySelector('[data-appraisal-response-form]');
  const frameworkDialog = document.querySelector('[data-appraisal-framework-dialog]');
  const frameworkEditDialog = document.querySelector('[data-appraisal-framework-edit-dialog]');
  const frameworkForm = frameworkEditDialog?.querySelector('[data-framework-form]');
  let activeDetail = null;
  let refreshOnClose = false;
  let interviewDrag = null;
  let interviewOrderSaving = false;
  const detailDisclosureState = new Map();
  let detailDisclosures = [];

  const el = (tag, className = '', text = '') => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  };
  const button = (label, className, action) => {
    const node = el('button', className, label);
    node.type = 'button';
    if (action) node.dataset.appraisalAction = action;
    return node;
  };
  const statusLabel = (value) => ({
    draft: 'Private draft', shared: 'Awaiting employee', acknowledged: 'Acknowledged',
    finalised: 'Finalised', archived: 'Archived',
  }[value] || value);
  const objectiveStatusLabel = (value) => ({
    planned: 'Planned', in_progress: 'In progress', completed: 'Completed', deferred: 'Deferred',
  }[value] || value);
  const reminderLabel = (value) => ({
    20160: '2 weeks', 10080: '1 week', 4320: '3 days', 1440: '1 day', 60: '1 hour',
  }[Number(value)] || '');
  const interviewTypeLabel = (type) => ({
    single: 'Single choice', multiple: 'Multiple choice', true_false: 'True / False', text: 'Text answer',
  }[type] || 'Question');
  const formatDate = (value, includeTime = false) => {
    if (!value) return 'Not set';
    const date = new Date(value.length === 10 ? `${value}T00:00:00` : value);
    if (Number.isNaN(date.getTime())) return value;
    return new Intl.DateTimeFormat('en-GB', includeTime
      ? { dateStyle: 'medium', timeStyle: 'short' }
      : { dateStyle: 'medium' }).format(date);
  };
  const toLocalDateTime = (value) => {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const local = new Date(date.getTime() - (date.getTimezoneOffset() * 60000));
    return local.toISOString().slice(0, 16);
  };

  function filterRows() {
    const query = (search?.value || '').trim().toLowerCase();
    const status = statusFilter?.value || '';
    let visible = 0;
    rows.forEach((row) => {
      const matches = (!query || (row.dataset.search || '').includes(query))
        && (!status || row.dataset.status === status);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    if (filterEmpty) filterEmpty.hidden = visible !== 0 || rows.length === 0;
  }
  root.addEventListener('erc:live-rendered', () => {
    rows = [...root.querySelectorAll('[data-appraisal-row]:not([data-live-exiting])')];
    try { state = JSON.parse(root.querySelector('[data-appraisal-state]')?.content?.textContent || '{}'); }
    catch { /* Keep the previous framework until a valid update arrives. */ }
    syncRegistryView();
    filterRows();
    if (bankDialog?.open && !interviewDrag && !interviewOrderSaving) renderInterviewBank();
    if (editorDialog?.open && !interviewSection.hidden) renderInterviewPicker();
  });
  search?.addEventListener('input', filterRows);
  statusFilter?.addEventListener('change', filterRows);
  yearSelect?.addEventListener('change', () => {
    const view = pendingRegistryView || root.dataset.appraisalView || 'mine';
    window.location.assign(hub.url(`/resources/appraisals?year=${encodeURIComponent(yearSelect.value)}&view=${encodeURIComponent(view)}`));
  });

  function addMeta(list, label, value) {
    const item = el('div');
    item.append(el('dt', '', label), el('dd', '', value || '—'));
    list.append(item);
  }

  function narrativeCard(title, value, className = '') {
    const card = el('section', `appraisal-narrative-card ${className}`.trim());
    card.append(el('h3', '', title));
    const copy = el('p', '', value || 'Nothing recorded.');
    if (!value) copy.classList.add('muted');
    card.append(copy);
    return card;
  }

  function gradeBadge(code, name, colour) {
    const badge = el('span', `appraisal-detail-grade${code ? '' : ' is-ungraded'}${code?.length > 2 ? ' is-long-code' : ''}`);
    if (colour) badge.style.setProperty('--grade-colour', colour);
    badge.append(el('b', '', code || '—'));
    const copy = el('span');
    copy.append(el('small', '', 'Overall grade'), el('strong', '', name || 'Not graded'));
    badge.append(copy);
    return badge;
  }

  function reportSection(number, title, count = '') {
    const section = el('section', 'appraisal-detail-section appraisal-report-section');
    const heading = el('header', 'appraisal-report-section-head');
    const id = `appraisal-${activeDetail.appraisal.id}-section-${number}`;
    const titleNode = el('h3', '', title); titleNode.id = id;
    section.setAttribute('aria-labelledby', id);
    heading.append(el('span', 'appraisal-section-number', String(number).padStart(2, '0')), titleNode);
    if (count) heading.append(el('span', 'appraisal-section-count', count));
    section.append(heading);
    return section;
  }

  function reportDisclosure(key, title, subtitle, body) {
    const details = el('details', 'appraisal-report-disclosure');
    details.open = detailDisclosureState.get(key) || false;
    const summary = el('summary');
    const copy = el('span'); copy.append(el('strong', '', title), el('small', '', subtitle));
    summary.append(copy, el('span', 'ui-chevron appraisal-disclosure-chevron'));
    body.id = `appraisal-${activeDetail.appraisal.id}-${key}`;
    details.append(summary, body);
    if (hub.createDisclosure) detailDisclosures.push(hub.createDisclosure(details, {
      body, onChange: (open) => detailDisclosureState.set(key, open),
    }));
    return details;
  }

  function renderDetail(data) {
    detailDisclosures.forEach((controller) => controller.destroy());
    detailDisclosures = [];
    if (activeDetail?.appraisal.id !== data.appraisal.id) detailDisclosureState.clear();
    activeDetail = data;
    const appraisal = data.appraisal;
    detailDialog.querySelector('[data-appraisal-detail-kicker]').textContent = `${statusLabel(appraisal.status).toUpperCase()} · APPRAISAL #${appraisal.id}`;
    detailDialog.querySelector('[data-appraisal-detail-title]').textContent = appraisal.subject_name;
    detailDialog.querySelector('[data-appraisal-detail-subtitle]').textContent = `${appraisal.period_label} · reviewed by ${appraisal.reviewer_name}`;
    detailBody.replaceChildren();

    const paper = el('article', 'appraisal-report-paper');
    const cover = el('header', 'appraisal-report-cover');
    const coverTop = el('div', 'appraisal-report-cover-top');
    coverTop.append(el('span', '', root.dataset.appraisalOrganisation || 'ERC MANAGEMENT HUB'), el('span', '', 'PRIVATE PERSONNEL RECORD'));
    const coverTitle = el('div', 'appraisal-report-cover-title');
    const coverCopy = el('div');
    coverCopy.append(el('span', 'appraisal-report-overline', 'EMPLOYEE PERFORMANCE REVIEW'), el('h2', '', 'Performance appraisal'));
    const reference = el('div', 'appraisal-report-reference');
    reference.append(el('small', '', 'RECORD REFERENCE'), el('strong', '', `APP-${String(appraisal.id).padStart(6, '0')}`));
    if (appraisal.version) reference.append(el('small', '', `Revision ${appraisal.version}`));
    coverTitle.append(coverCopy, reference); cover.append(coverTop, coverTitle); paper.append(cover);
    detailBody.append(paper);

    const hero = el('section', `appraisal-detail-hero status-${appraisal.status}`);
    const person = el('div', 'appraisal-detail-person');
    const avatar = el('span', 'person-avatar', (appraisal.subject_name || appraisal.subject_username || '?')
      .split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase());
    hub.applyAvatar(avatar, appraisal);
    const personCopy = el('span');
    personCopy.append(el('span', `appraisal-status status-${appraisal.status}`, statusLabel(appraisal.status)), el('h3', '', appraisal.subject_name), el('p', '', `${appraisal.subject_position || 'Team member'} · @${appraisal.subject_username}`));
    person.append(avatar, personCopy);
    hero.append(person, gradeBadge(appraisal.overall_grade_code, appraisal.overall_grade_name, appraisal.overall_grade_colour));
    paper.append(hero);

    const meta = el('dl', 'appraisal-detail-meta');
    addMeta(meta, 'Review period', appraisal.period_label);
    addMeta(meta, 'Meeting', appraisal.meeting_at ? formatDate(appraisal.meeting_at, true) : 'Not scheduled');
    addMeta(meta, 'Reviewer', appraisal.reviewer_name);
    addMeta(meta, 'Record status', statusLabel(appraisal.status));
    paper.append(meta);

    if (appraisal.meeting_at && appraisal.meeting_reminder_offsets?.length) {
      const reminders = el('div', 'appraisal-detail-reminders');
      reminders.append(el('strong', '', 'Meeting reminders'));
      reminders.append(el('span', '', appraisal.meeting_reminder_offsets.map(reminderLabel).filter(Boolean).join(' · ') + ' before · both participants'));
      paper.append(reminders);
    }

    const narrative = el('div', 'appraisal-narrative-grid');
    narrative.append(
      narrativeCard('Performance summary', appraisal.summary, 'wide'),
      narrativeCard('Achievements', appraisal.achievements),
      narrativeCard('Development and support', appraisal.development_needs),
    );
    const narrativeSection = reportSection(1, 'Performance review');
    narrativeSection.append(narrative); paper.append(narrativeSection);

    const ratingsSection = reportSection(2, 'Assessment of criteria', `${data.ratings.length} ${data.ratings.length === 1 ? 'criterion' : 'criteria'}`);
    const ratingTable = el('table', 'appraisal-assessment-table');
    ratingTable.append(el('caption', 'sr-only', 'Assessment criteria, recorded grades and supporting evidence'));
    const ratingHead = el('thead'); const columnHead = el('tr');
    ['Assessment criterion', 'Recorded grade', 'Supporting evidence'].forEach((label) => {
      const cell = el('th', '', label); cell.scope = 'col'; columnHead.append(cell);
    });
    ratingHead.append(columnHead); ratingTable.append(ratingHead);
    const ratingList = el('tbody');
    if (!data.ratings.length) {
      const emptyRow = el('tr'); const empty = el('td', 'appraisal-inline-empty', 'No criteria have been recorded.');
      empty.colSpan = 3; emptyRow.append(empty); ratingList.append(emptyRow);
    }
    data.ratings.forEach((rating) => {
      const row = el('tr', 'appraisal-assessment-row');
      const grade = el('span', `appraisal-rating-grade${rating.grade_code ? '' : ' is-ungraded'}${rating.grade_code?.length > 2 ? ' is-long-code' : ''}`, rating.grade_code || '—');
      if (rating.grade_colour) grade.style.setProperty('--grade-colour', rating.grade_colour);
      const criterion = el('th'); criterion.scope = 'row'; criterion.append(el('strong', '', rating.criterion_name));
      if (rating.criterion_description) criterion.append(el('small', '', rating.criterion_description));
      const gradeCell = el('td', 'appraisal-assessment-grade'); gradeCell.dataset.label = 'Recorded grade';
      gradeCell.classList.toggle('is-long-code', (rating.grade_code || '').length > 2);
      const gradeCopy = el('div'); gradeCopy.append(grade, el('span', '', rating.grade_name || 'Not graded')); gradeCell.append(gradeCopy);
      const evidence = el('td', 'appraisal-assessment-evidence'); evidence.dataset.label = 'Supporting evidence';
      evidence.append(el('p', rating.manager_comment ? '' : 'muted', rating.manager_comment || 'No supporting comment recorded.'));
      row.append(criterion, gradeCell, evidence);
      ratingList.append(row);
    });
    ratingTable.append(ratingList); ratingsSection.append(ratingTable);
    paper.append(ratingsSection);

    const objectivesSection = reportSection(3, 'Agreed objectives', `${data.objectives.length} objective${data.objectives.length === 1 ? '' : 's'}`);
    const objectiveList = el('div', 'appraisal-objective-list');
    if (!data.objectives.length) objectiveList.append(el('p', 'appraisal-inline-empty', 'No objectives were recorded for this appraisal.'));
    data.objectives.forEach((objective, index) => {
      const card = el('article', 'appraisal-objective-card');
      const head = el('header');
      const number = el('span', 'appraisal-objective-number', String(index + 1));
      const title = el('div'); title.append(el('h4', '', objective.title), el('small', '', objective.due_date ? `Due ${formatDate(objective.due_date)}` : 'No target date'));
      head.append(number, title, el('i', `appraisal-objective-status status-${objective.status}`, objectiveStatusLabel(objective.status)));
      card.append(head);
      if (objective.description) card.append(narrativeCard('Objective', objective.description, 'compact'));
      if (objective.success_measure) card.append(narrativeCard('Success measure', objective.success_measure, 'compact'));
      if (objective.employee_update) card.append(narrativeCard('Progress update', objective.employee_update, 'compact progress'));
      objectiveList.append(card);
    });
    objectivesSection.append(objectiveList);
    paper.append(objectivesSection);

    const response = el('section', `appraisal-employee-response${appraisal.employee_acknowledged_at ? ' acknowledged' : ''}`);
    const responseIcon = el('span', '', appraisal.employee_acknowledged_at ? '✓' : '↳');
    const responseCopy = el('div');
    responseCopy.append(el('h3', '', appraisal.employee_acknowledged_at ? 'Received and acknowledged' : 'Employee statement'));
    responseCopy.append(el('p', appraisal.employee_comment ? '' : 'muted', appraisal.employee_comment || 'No employee comment has been added yet.'));
    if (appraisal.employee_responded_at) responseCopy.append(el('small', '', `Statement recorded ${formatDate(appraisal.employee_responded_at, true)}`));
    response.append(responseIcon, responseCopy);
    const responseSection = reportSection(4, 'Employee statement and acknowledgement');
    responseSection.append(response);
    const acknowledgement = el('dl', 'appraisal-acknowledgement-record');
    addMeta(acknowledgement, 'Employee', appraisal.subject_name);
    addMeta(acknowledgement, 'Acknowledgement', appraisal.employee_acknowledged_at
      ? formatDate(appraisal.employee_acknowledged_at, true) : appraisal.status === 'draft' ? 'Not yet shared' : 'Not yet recorded');
    responseSection.append(acknowledgement, el('p', 'appraisal-acknowledgement-note', 'Acknowledgement confirms receipt and review of this appraisal, not necessarily agreement with its contents.'));
    paper.append(responseSection);
    const recordLine = el('footer', 'appraisal-report-record-line');
    recordLine.append(el('span', '', 'PRIVATE · EMPLOYEE PERFORMANCE RECORD'), el('span', '', `Last updated ${formatDate(appraisal.updated_at, true)}`));
    paper.append(recordLine);

    const internalBody = el('div', 'appraisal-report-internal');

    if (data.can_manage && appraisal.private_notes) {
      const privateCard = narrativeCard('Manager-only notes', appraisal.private_notes, 'appraisal-private-note');
      privateCard.prepend(el('span', 'appraisal-private-label', 'PRIVATE · NOT SHOWN TO EMPLOYEE OR REPORTS'));
      internalBody.append(privateCard);
    }

    if (data.can_prepare && data.preparation?.length) {
      const prep = el('section', 'appraisal-detail-section appraisal-preparation-detail');
      const head = el('header');
      const copy = el('div'); copy.append(el('span', 'eyebrow', 'APPRAISER ONLY · HISTORICAL'), el('h3', '', 'Earlier manual prompts'));
      head.append(copy, el('span', 'appraisal-section-count', `${data.preparation.length} prompt${data.preparation.length === 1 ? '' : 's'}`));
      prep.append(head);
      data.preparation.forEach((item, index) => {
        const row = el('article', 'appraisal-preparation-detail-row');
        row.append(el('b', '', String(index + 1)));
        const fields = el('div');
        fields.append(el('strong', '', item.dialogue));
        if (item.possible_answer) fields.append(el('p', '', `Possible answer: ${item.possible_answer}`));
        row.append(fields); prep.append(row);
      });
      internalBody.append(prep);
    }

    if (data.can_prepare && data.interview_questions?.length) {
      const section = el('section', 'appraisal-detail-section appraisal-interview-detail');
      const head = el('header');
      const copy = el('div'); copy.append(el('span', 'eyebrow', 'APPRAISER ONLY'), el('h3', '', 'Selected interview questions'));
      head.append(copy, el('span', 'appraisal-section-count', `${data.interview_questions.length} selected`));
      section.append(head);
      data.interview_questions.forEach((item, index) => {
        const row = el('article', 'appraisal-interview-detail-row');
        row.append(el('b', '', String(index + 1)));
        const fields = el('div');
        fields.append(el('strong', '', item.prompt), el('small', '', interviewTypeLabel(item.answer_type)));
        row.append(fields); section.append(row);
      });
      internalBody.append(section);
    }

    if (internalBody.children.length) detailBody.append(reportDisclosure('internal', 'Appraiser’s working record', 'Restricted notes and meeting preparation · not part of the employee report', internalBody));

    const history = el('section', 'appraisal-detail-section appraisal-history');
    const historyHead = el('header'); const historyCopy = el('div');
    historyCopy.append(el('span', 'eyebrow', 'AUDIT HISTORY'), el('h3', '', 'Record timeline'));
    historyHead.append(historyCopy, el('span', 'appraisal-section-count', `${data.events.length} event${data.events.length === 1 ? '' : 's'}`));
    history.append(historyHead);
    const timeline = el('div', 'appraisal-timeline');
    data.events.forEach((event) => {
      const item = el('article'); item.append(el('i'));
      const copy = el('div'); copy.append(el('strong', '', event.message), el('small', '', `${event.actor_name} · ${formatDate(event.created_at, true)}`));
      if (event.old_value !== null || event.new_value !== null) copy.append(el('em', '', `${event.old_value || '—'} → ${event.new_value || '—'}`));
      item.append(copy); timeline.append(item);
    });
    if (!data.events.length) timeline.append(el('p', 'appraisal-inline-empty', 'No record events are available.'));
    history.append(timeline);
    const historyBody = el('div', 'appraisal-report-history-body'); historyBody.append(history);
    detailBody.append(reportDisclosure('history', 'Record history', `${data.events.length} ${data.events.length === 1 ? 'event' : 'events'} · changes and acknowledgements`, historyBody));

    renderDetailActions(data);
  }

  function renderDetailActions(data) {
    const appraisal = data.appraisal;
    detailFoot.replaceChildren();
    const left = el('span', 'appraisal-detail-print');
    const report = el('a', 'button ghost button-link', 'Print / PDF');
    report.href = hub.url(`/resources/appraisals/${appraisal.id}/summary`);
    left.append(report);
    const spacer = el('span');
    const actions = el('span', 'appraisal-detail-actions');

    if (data.can_manage) {
      if (data.can_prepare && ['draft', 'shared', 'acknowledged'].includes(appraisal.status)) {
        actions.append(button('Read meeting guide', 'button ghost appraisal-meeting-open', 'meeting-prep'));
      }
      if (data.can_edit) actions.append(button('Edit draft', 'button ghost', 'edit'));
      if (appraisal.status === 'draft') actions.append(button('Share with employee', 'button primary', 'share'));
      if (appraisal.status === 'shared') actions.append(button('Notify again', 'button ghost', 'share'));
      if (appraisal.status === 'acknowledged') actions.append(button('Finalise appraisal', 'button primary', 'finalise'));
      if (appraisal.status === 'finalised') actions.append(button('Reopen', 'button ghost', 'reopen'));
      if (appraisal.status === 'archived') actions.append(button('Restore as draft', 'button primary', 'restore'));
      else actions.append(button('Archive', 'button ghost danger-button', 'archive'));
    }
    if (data.can_respond) {
      actions.append(button(appraisal.status === 'acknowledged' ? 'Update response' : 'Comment & acknowledge', 'button primary', 'respond'));
    }
    actions.append(button('Close', 'button ghost', 'close'));
    detailFoot.append(left, spacer, actions);
  }

  function openMeetingPrep(data) {
    if (!meetingDialog || !data?.can_prepare) return;
    const appraisal = data.appraisal;
    const items = data.preparation || [];
    const interviewQuestions = data.interview_questions || [];
    meetingDialog.querySelector('[data-appraisal-meeting-title]').textContent = `${appraisal.subject_name} · meeting guide`;
    meetingDialog.querySelector('[data-appraisal-meeting-subtitle]').textContent = appraisal.meeting_at
      ? `${formatDate(appraisal.meeting_at, true)} · ${appraisal.reviewer_name} with ${appraisal.subject_name}`
      : `${appraisal.reviewer_name} with ${appraisal.subject_name} · meeting not scheduled`;
    meetingDialog.querySelector('[data-appraisal-meeting-count]').textContent = `${interviewQuestions.length} interview question${interviewQuestions.length === 1 ? '' : 's'}${items.length ? ` · ${items.length} earlier prompt${items.length === 1 ? '' : 's'}` : ''} · appraiser only`;
    meetingBody.replaceChildren();
    if (!items.length && !interviewQuestions.length) {
      const empty = el('div', 'appraisal-meeting-empty');
      empty.append(el('span', '', '✎'), el('h3', '', 'No interview questions yet'),
        el('p', '', 'Use Edit draft to choose questions from the interview bank.'));
      meetingBody.append(empty);
    } else {
      if (items.length) {
        const intro = el('div', 'appraisal-meeting-intro');
        intro.append(el('span', 'eyebrow', 'CONVERSATION GUIDE'),
          el('p', '', 'Use these prompts as cues, not a script. You can update and save each possible answer here; it stays private to the appraiser.'));
        meetingBody.append(intro);
      }
      items.forEach((item, index) => {
        const card = el('article', 'appraisal-meeting-card');
        const head = el('header');
        head.append(el('span', 'appraisal-meeting-number', String(index + 1).padStart(2, '0')),
          el('span', 'eyebrow', `PROMPT ${index + 1} OF ${items.length}`));
        const dialogue = el('div', 'appraisal-meeting-dialogue');
        dialogue.append(el('small', '', 'Dialogue / question'), el('p', '', item.dialogue));
        card.append(head, dialogue);
        const answer = el('div', 'appraisal-meeting-answer');
        const answerLabel = el('label', '', 'Possible answer / follow-up');
        const answerInput = el('textarea', 'appraisal-meeting-answer-input');
        answerInput.id = `appraisal-meeting-answer-${item.id}`;
        answerInput.maxLength = 5000;
        answerInput.rows = 3;
        answerInput.placeholder = 'Type a possible answer or follow-up…';
        answerInput.value = item.possible_answer || '';
        answerLabel.htmlFor = answerInput.id;
        const answerActions = el('div', 'appraisal-meeting-answer-actions');
        const saveButton = button('Save answer', 'button primary compact', null);
        const saveStatus = el('span', 'appraisal-meeting-answer-status');
        saveStatus.setAttribute('role', 'status');
        saveStatus.setAttribute('aria-live', 'polite');
        let savedValue = item.possible_answer || '';
        let saving = false;
        const syncAnswerState = () => {
          const dirty = answerInput.value.trim() !== savedValue;
          saveButton.disabled = saving || !dirty;
          saveStatus.textContent = saving ? 'Saving…' : dirty ? 'Unsaved changes' : savedValue ? 'Saved' : 'Not written yet';
        };
        const saveAnswer = async () => {
          if (saving || answerInput.value.trim() === savedValue) return;
          const submitted = answerInput.value;
          saving = true;
          syncAnswerState();
          try {
            const response = await hub.api(`/api/appraisals/${appraisal.id}/preparation/${item.id}/answer`, {
              method: 'POST', body: { possible_answer: submitted },
            });
            savedValue = response.data.possible_answer;
            item.possible_answer = savedValue;
            if (answerInput.value === submitted) answerInput.value = savedValue;
            const detailScroll = detailBody.scrollTop;
            renderDetail(data);
            detailBody.scrollTop = detailScroll;
          } catch (error) {
            hub.toast('Answer not saved', error.message, 'error', 5000);
            saveStatus.textContent = 'Could not save — try again';
          } finally {
            saving = false;
            if (saveStatus.textContent !== 'Could not save — try again') syncAnswerState();
            else saveButton.disabled = answerInput.value.trim() === savedValue;
          }
        };
        answerInput.addEventListener('input', syncAnswerState);
        answerInput.addEventListener('keydown', (event) => {
          if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            saveAnswer();
          }
        });
        saveButton.addEventListener('click', saveAnswer);
        syncAnswerState();
        answerActions.append(saveStatus, saveButton);
        answer.append(answerLabel, answerInput, answerActions);
        card.append(answer);
        meetingBody.append(card);
      });
      if (interviewQuestions.length) {
        const heading = el('div', 'appraisal-meeting-intro appraisal-meeting-question-heading');
        heading.append(el('span', 'eyebrow', 'SELECTED INTERVIEW QUESTIONS'),
          el('p', '', 'Record the answers during the meeting. Single, multiple, true/false and written responses stay private to the assigned appraiser.'));
        meetingBody.append(heading);
        interviewQuestions.forEach((item, index) => {
          const card = el('article', 'appraisal-meeting-card appraisal-interview-question');
          const head = el('header');
          head.append(el('span', 'appraisal-meeting-number', String(index + 1).padStart(2, '0')),
            el('span', 'eyebrow', interviewTypeLabel(item.answer_type)));
          card.append(head, el('p', 'appraisal-interview-prompt', item.prompt));
          const choices = el('div', 'appraisal-interview-answers');
          const current = item.response;
          if (item.answer_type === 'text') {
            const input = el('textarea'); input.rows = 4; input.maxLength = 5000;
            input.placeholder = 'Record the answer in the meeting…';
            input.value = typeof current === 'string' ? current : '';
            choices.append(input);
          } else {
            const options = item.answer_type === 'true_false' ? ['true', 'false'] : (item.options || []);
            options.forEach((option) => {
              const label = el('label', 'appraisal-interview-answer-option');
              const input = el('input'); input.type = item.answer_type === 'multiple' ? 'checkbox' : 'radio';
              input.name = `interview-answer-${item.id}`; input.value = option;
              input.checked = item.answer_type === 'multiple'
                ? Array.isArray(current) && current.includes(option) : current === option;
              label.append(input, el('span', '', item.answer_type === 'true_false' ? (option === 'true' ? 'True' : 'False') : option));
              choices.append(label);
            });
          }
          card.append(choices);
          const actions = el('div', 'appraisal-meeting-answer-actions');
          const status = el('span', 'appraisal-meeting-answer-status');
          status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite');
          const save = button('Save answer', 'button primary compact');
          const readResponse = () => {
            if (item.answer_type === 'text') return choices.querySelector('textarea').value.trim() || null;
            if (item.answer_type === 'multiple') {
              const selected = [...choices.querySelectorAll('input:checked')].map((input) => input.value);
              return selected.length ? selected : null;
            }
            return choices.querySelector('input:checked')?.value || null;
          };
          let saved = JSON.stringify(current ?? null);
          let saving = false;
          const sync = () => {
            const dirty = JSON.stringify(readResponse()) !== saved;
            save.disabled = saving || !dirty;
            status.textContent = saving ? 'Saving…' : dirty ? 'Unsaved answer' : item.response === null ? 'Not answered yet' : 'Saved';
          };
          choices.addEventListener('input', sync);
          choices.addEventListener('change', sync);
          save.addEventListener('click', async () => {
            if (saving) return;
            const answer = readResponse();
            saving = true; sync();
            try {
              const response = await hub.api(`/api/appraisals/${appraisal.id}/interview/${item.id}/response`, {
                method: 'POST', body: { response: answer },
              });
              item.response = response.data.response;
              saved = JSON.stringify(item.response ?? null);
              status.textContent = 'Saved';
            } catch (error) {
              hub.toast('Answer not saved', error.message, 'error', 5000);
              status.textContent = 'Could not save — try again';
            } finally {
              saving = false;
              save.disabled = JSON.stringify(readResponse()) === saved;
            }
          });
          sync(); actions.append(status, save); card.append(actions); meetingBody.append(card);
        });
      }
    }
    meetingBody.scrollTop = 0;
    hub.showDialog(meetingDialog);
  }

  async function openDetail(id) {
    const numericId = Number(id);
    if (!numericId) return;
    detailDialog.querySelector('[data-appraisal-detail-kicker]').textContent = 'APPRAISAL RECORD';
    detailDialog.querySelector('[data-appraisal-detail-title]').textContent = 'Appraisal details';
    detailDialog.querySelector('[data-appraisal-detail-subtitle]').textContent = 'Loading the private review…';
    detailBody.replaceChildren();
    const loading = el('div', 'appraisal-loading'); loading.append(el('span'), el('strong', '', 'Loading appraisal'));
    detailBody.append(loading);
    detailFoot.replaceChildren(el('span'), el('span'), button('Close', 'button ghost', 'close'));
    hub.showDialog(detailDialog);
    try {
      const response = await hub.api(`/api/appraisals/${numericId}`);
      renderDetail(response.data);
    } catch (error) {
      detailBody.replaceChildren();
      const failed = el('div', 'empty-state appraisal-empty');
      failed.append(el('span', '', '!'), el('strong', '', 'Appraisal unavailable'), el('p', '', error.message));
      detailBody.append(failed);
    }
  }

  root.addEventListener('click', (event) => {
    const row = event.target.closest('[data-appraisal-row]');
    if (row) openDetail(row.dataset.appraisalId);
  });
  const requestedHash = /^#appraisal-(\d+)$/.exec(window.location.hash);
  if (requestedHash) {
    if (canManage && !root.querySelector(`[data-appraisal-id="${Number(requestedHash[1])}"]`)) selectRegistryView('all');
    window.setTimeout(() => openDetail(requestedHash[1]), 80);
  }

  detailFoot?.addEventListener('click', async (event) => {
    const actionButton = event.target.closest('[data-appraisal-action]');
    if (!actionButton) return;
    const action = actionButton.dataset.appraisalAction;
    if (action === 'close') {
      hub.closeDialog(detailDialog);
      return;
    }
    if (!activeDetail) return;
    const appraisal = activeDetail.appraisal;
    if (action === 'meeting-prep') {
      openMeetingPrep(activeDetail);
      return;
    }
    if (action === 'edit') {
      hub.closeDialog(detailDialog);
      openEditor(activeDetail);
      return;
    }
    if (action === 'respond') {
      openResponse(activeDetail);
      return;
    }
    const prompts = {
      share: ['Share this appraisal?', 'The employee will be notified and can see the review, grades and objectives.', actionButton.textContent],
      finalise: ['Finalise this appraisal?', 'The acknowledged record will be locked into the employee’s appraisal history.', 'Finalise appraisal'],
      reopen: ['Reopen this appraisal?', 'The employee will be asked to review and acknowledge the reopened record again.', 'Reopen appraisal'],
      archive: ['Archive this appraisal?', 'It will leave the employee view but remain in the protected management register.', 'Archive appraisal'],
      restore: ['Restore this appraisal?', 'It will return as a private draft for review and editing.', 'Restore appraisal'],
    };
    const prompt = prompts[action];
    if (!prompt) return;
    const confirmed = await hub.confirm({ title: prompt[0], message: prompt[1], confirmLabel: prompt[2], danger: action === 'archive' });
    if (!confirmed) return;
    actionButton.disabled = true;
    try {
      const response = await hub.api(`/api/appraisals/${appraisal.id}/transition`, { method: 'POST', body: { action } });
      renderDetail(response.data);
      refreshOnClose = true;
      hub.toast('Appraisal updated', statusLabel(response.data.appraisal.status));
    } catch (error) {
      actionButton.disabled = false;
      hub.toast('Appraisal not updated', error.message, 'error', 5000);
    }
  });

  detailDialog?.addEventListener('close', () => {
    if (refreshOnClose) {
      refreshOnClose = false;
      window.ERCHubLive?.refresh();
    }
  });

  function activeGrades(selectedId = 0) {
    return (state.grades || []).filter((grade) => grade.active || Number(grade.id) === Number(selectedId));
  }

  function addGradeOptions(select, selectedId) {
    const blank = el('option', '', 'Not graded yet'); blank.value = '';
    select.append(blank);
    activeGrades(selectedId).forEach((grade) => {
      const option = el('option', '', `${grade.code} · ${grade.name}${grade.active ? '' : ' (retired)'}`);
      option.value = String(grade.id);
      option.selected = Number(grade.id) === Number(selectedId);
      select.append(option);
    });
  }

  function ratingRow(criterion, rating = {}) {
    const row = el('article', 'appraisal-rating-edit-row');
    row.dataset.criterionId = String(criterion.id || rating.criterion_id);
    row.dataset.displayOrder = String(criterion.display_order || rating.display_order || 0);
    const copy = el('div');
    copy.append(el('strong', '', criterion.name || rating.criterion_name), el('small', '', criterion.description || rating.criterion_description || 'No description.'));
    const selectWrap = el('label', 'stacked-field'); selectWrap.append(el('span', '', 'Grade'));
    const select = el('select'); select.dataset.ratingGrade = '';
    addGradeOptions(select, rating.grade_id || 0); selectWrap.append(select);
    const commentWrap = el('label', 'stacked-field rating-comment'); commentWrap.append(el('span', '', 'Evidence / comment'));
    const comment = el('textarea'); comment.dataset.ratingComment = ''; comment.maxLength = 5000; comment.placeholder = 'What supports this grade?'; comment.value = rating.manager_comment || '';
    commentWrap.append(comment);
    row.append(copy, selectWrap, commentWrap);
    return row;
  }

  function renderRatings(existingRatings = []) {
    ratingEditor.replaceChildren();
    const byCriterion = new Map(existingRatings.map((rating) => [Number(rating.criterion_id), rating]));
    const criteria = [];
    existingRatings.forEach((rating) => {
      criteria.push({
        id: rating.criterion_id,
        name: rating.criterion_name,
        description: rating.criterion_description,
        display_order: rating.display_order,
      });
    });
    (state.criteria || []).filter((criterion) => criterion.active && !byCriterion.has(Number(criterion.id))).forEach((criterion) => criteria.push(criterion));
    criteria.sort((left, right) => Number(left.display_order || 0) - Number(right.display_order || 0));
    criteria.forEach((criterion) => ratingEditor.append(ratingRow(criterion, byCriterion.get(Number(criterion.id)) || {})));
    if (!criteria.length) ratingEditor.append(el('p', 'appraisal-inline-empty', 'Create at least one active criterion in Grades & criteria.'));
  }

  function objectiveRow(objective = {}) {
    const row = el('article', 'appraisal-objective-edit-row');
    const head = el('header'); head.append(el('strong', '', 'Objective'), button('Remove', 'text-button danger-text', 'remove-objective'));
    const grid = el('div', 'form-grid two-columns no-margin');
    const field = (label, name, node) => { const wrap = el('label'); wrap.append(el('span', '', label), node); node.dataset.objectiveField = name; return wrap; };
    const title = el('input'); title.type = 'text'; title.maxLength = 180; title.value = objective.title || ''; title.placeholder = 'A clear outcome';
    const due = el('input'); due.type = 'date'; due.value = objective.due_date || '';
    const status = el('select');
    (state.objective_statuses || ['planned', 'in_progress', 'completed', 'deferred']).forEach((value) => { const option = el('option', '', objectiveStatusLabel(value)); option.value = value; option.selected = value === (objective.status || 'planned'); status.append(option); });
    const description = el('textarea'); description.maxLength = 10000; description.value = objective.description || ''; description.placeholder = 'What needs to be achieved?';
    const measure = el('textarea'); measure.maxLength = 10000; measure.value = objective.success_measure || ''; measure.placeholder = 'How will success be recognised?';
    const progress = el('textarea'); progress.maxLength = 10000; progress.value = objective.employee_update || ''; progress.placeholder = 'Optional progress note';
    grid.append(field('Title', 'title', title), field('Target date', 'due_date', due), field('Status', 'status', status));
    const descriptionField = field('Description', 'description', description); descriptionField.classList.add('wide-field'); grid.append(descriptionField);
    grid.append(field('Success measure', 'success_measure', measure), field('Progress update', 'employee_update', progress));
    row.append(head, grid);
    row.querySelector('[data-appraisal-action="remove-objective"]').addEventListener('click', () => { row.remove(); syncObjectiveState(); });
    return row;
  }

  function syncObjectiveState() {
    if (noObjectives) noObjectives.hidden = objectiveEditor.children.length !== 0;
    [...objectiveEditor.children].forEach((row, index) => { row.querySelector('header strong').textContent = `Objective ${index + 1}`; });
  }

  function addObjective(objective = {}) {
    objectiveEditor.append(objectiveRow(objective));
    syncObjectiveState();
  }

  appraisalForm?.querySelector('[data-add-objective]')?.addEventListener('click', () => addObjective());

  function renderInterviewPicker() {
    if (!interviewPicker) return;
    const query = (interviewPickerSearch?.value || '').trim().toLowerCase();
    interviewPicker.replaceChildren();
    const questions = (state.interview_bank || []).filter((item) => item.active || selectedInterviewIds.includes(Number(item.id)));
    const categories = [...(state.interview_categories || []), { id: null, name: 'Uncategorised' }];
    const knownIds = new Set((state.interview_categories || []).map((item) => Number(item.id)));
    categories.forEach((category) => {
      const items = questions.filter((item) => {
        const categoryId = item.category_id && knownIds.has(Number(item.category_id)) ? Number(item.category_id) : null;
        return categoryId === category.id;
      });
      if (!items.length) return;
      const categoryMatch = query && category.name.toLowerCase().includes(query);
      const visible = query && !categoryMatch
        ? items.filter((item) => `${item.prompt} ${item.answer_type} ${(item.options || []).join(' ')}`.toLowerCase().includes(query))
        : items;
      if (!visible.length) return;
      const group = el('section', 'appraisal-interview-picker-group');
      const heading = el('header', 'appraisal-interview-picker-category');
      heading.append(el('span', 'appraisal-interview-category-mark', '▦'),
        el('strong', '', category.name),
        el('small', '', `${items.length} question${items.length === 1 ? '' : 's'}`));
      group.append(heading);
      visible.forEach((item) => {
        const label = el('label', `appraisal-interview-picker-row${item.active ? '' : ' retired'}`);
        const input = el('input'); input.type = 'checkbox'; input.value = String(item.id); input.dataset.bankId = String(item.id);
        input.checked = selectedInterviewIds.includes(Number(item.id));
        const copy = el('span'); copy.append(el('strong', '', item.prompt),
          el('small', '', `${interviewTypeLabel(item.answer_type)}${item.active ? '' : ' · Retired, retained on this appraisal'}`));
        label.append(input, copy); group.append(label);
      });
      interviewPicker.append(group);
    });
    const orphaned = orphanedInterviewQuestions.filter((item) => !query || `${item.prompt} ${item.answer_type} ${(item.options || []).join(' ')}`.toLowerCase().includes(query));
    if (orphaned.length) {
      const group = el('section', 'appraisal-interview-picker-group');
      const heading = el('header', 'appraisal-interview-picker-category');
      heading.append(el('span', 'appraisal-interview-category-mark', '▦'), el('strong', '', 'Deleted from bank'),
        el('small', '', `${orphaned.length} saved`));
      group.append(heading);
      orphaned.forEach((item) => {
        const label = el('label', 'appraisal-interview-picker-row retired');
        const input = el('input'); input.type = 'checkbox'; input.value = String(item.id); input.dataset.orphanId = String(item.id);
        input.checked = retainedInterviewItemIds.includes(Number(item.id));
        const copy = el('span'); copy.append(el('strong', '', item.prompt),
          el('small', '', `${interviewTypeLabel(item.answer_type)} · Saved on this appraisal`));
        label.append(input, copy); group.append(label);
      });
      interviewPicker.append(group);
    }
    if (!interviewPicker.children.length) interviewPicker.append(el('p', 'appraisal-inline-empty', questions.length || orphanedInterviewQuestions.length ? 'No interview questions match your search.' : 'No questions in the bank yet. Use Interview question bank to create one.'));
    appraisalForm.querySelector('[data-interview-selected-count]').textContent = `${selectedInterviewIds.length + retainedInterviewItemIds.length} selected`;
  }
  interviewPickerSearch?.addEventListener('input', renderInterviewPicker);
  interviewPicker?.addEventListener('change', (event) => {
    const input = event.target.closest('input[type="checkbox"]');
    if (!input) return;
    const id = Number(input.value);
    if (input.dataset.orphanId) {
      retainedInterviewItemIds = input.checked
        ? [...retainedInterviewItemIds.filter((value) => value !== id), id]
        : retainedInterviewItemIds.filter((value) => value !== id);
    } else {
      selectedInterviewIds = input.checked
        ? [...selectedInterviewIds.filter((value) => value !== id), id]
        : selectedInterviewIds.filter((value) => value !== id);
    }
    appraisalForm.querySelector('[data-interview-selected-count]').textContent = `${selectedInterviewIds.length + retainedInterviewItemIds.length} selected`;
  });

  function syncReminderAvailability() {
    const available = Boolean(appraisalForm.elements.meeting_at.value);
    appraisalForm.querySelectorAll('[name="meeting_reminder_offsets"]').forEach((choice) => {
      choice.disabled = !available;
      if (!available) choice.checked = false;
    });
    const preview = appraisalForm.querySelector('[data-appraisal-reminder-preview]');
    const meeting = available ? new Date(appraisalForm.elements.meeting_at.value) : null;
    const selected = [...appraisalForm.querySelectorAll('[name="meeting_reminder_offsets"]:checked')];
    preview.replaceChildren();
    if (!meeting || Number.isNaN(meeting.getTime()) || !selected.length) {
      preview.textContent = available ? 'No reminders selected.' : 'Set the meeting date to choose reminders.';
      return;
    }
    selected.forEach((choice) => {
      const sendAt = new Date(meeting.getTime() - (Number(choice.value) * 60000));
      const item = el('span', sendAt <= new Date() ? 'past' : '',
        `${reminderLabel(choice.value)}: ${sendAt <= new Date() ? 'time passed' : formatDate(sendAt.toISOString(), true)}`);
      preview.append(item);
    });
  }
  appraisalForm?.elements.meeting_at.addEventListener('change', syncReminderAvailability);
  appraisalForm?.querySelector('[data-appraisal-reminders]')?.addEventListener('change', syncReminderAvailability);

  function setOverallGradeOptions(selectedId = 0) {
    const select = appraisalForm.elements.overall_grade_id;
    select.replaceChildren(); addGradeOptions(select, selectedId);
  }

  function openEditor(detail = null) {
    if (!appraisalForm) return;
    appraisalForm.reset();
    objectiveEditor.replaceChildren();
    const appraisal = detail?.appraisal || null;
    appraisalForm.elements.appraisal_id.value = appraisal?.id || '';
    appraisalForm.elements.subject_user_id.value = appraisal?.subject_user_id || '';
    appraisalForm.elements.subject_user_id.disabled = Boolean(appraisal && appraisal.status !== 'draft');
    appraisalForm.elements.period_start.value = appraisal?.period_start || `${state.year || new Date().getFullYear()}-01-01`;
    appraisalForm.elements.period_end.value = appraisal?.period_end || `${state.year || new Date().getFullYear()}-12-31`;
    appraisalForm.elements.meeting_at.value = toLocalDateTime(appraisal?.meeting_at);
    const offsets = new Set(appraisal?.meeting_reminder_offsets || []);
    appraisalForm.querySelectorAll('[name="meeting_reminder_offsets"]').forEach((choice) => {
      choice.checked = offsets.has(Number(choice.value));
    });
    syncReminderAvailability();
    setOverallGradeOptions(appraisal?.overall_grade_id || 0);
    appraisalForm.elements.summary.value = appraisal?.summary || '';
    appraisalForm.elements.achievements.value = appraisal?.achievements || '';
    appraisalForm.elements.development_needs.value = appraisal?.development_needs || '';
    appraisalForm.elements.private_notes.value = appraisal?.private_notes || '';
    renderRatings(detail?.ratings || []);
    (detail?.objectives || []).forEach(addObjective);
    syncObjectiveState();
    interviewSection.hidden = Boolean(detail && !detail.can_prepare);
    selectedInterviewIds = (detail?.interview_questions || []).map((item) => Number(item.bank_question_id)).filter(Boolean);
    orphanedInterviewQuestions = (detail?.interview_questions || []).filter((item) => item.bank_question_id === null);
    retainedInterviewItemIds = orphanedInterviewQuestions.map((item) => Number(item.id));
    interviewPickerSearch.value = '';
    renderInterviewPicker();
    editorDialog.querySelector('[data-appraisal-editor-kicker]').textContent = appraisal ? `${statusLabel(appraisal.status).toUpperCase()} · APPRAISAL #${appraisal.id}` : 'PRIVATE DRAFT';
    editorDialog.querySelector('[data-appraisal-editor-title]').textContent = appraisal ? `Edit ${appraisal.subject_name}’s appraisal` : 'New appraisal';
    editorDialog.querySelector('[data-appraisal-save-state]').textContent = appraisal?.status === 'acknowledged'
      ? 'Editing will require a fresh acknowledgement'
      : 'Saved as a private draft until shared';
    const save = appraisalForm.querySelector('[data-appraisal-save]');
    save.disabled = false;
    save.textContent = appraisal ? 'Save changes' : 'Save draft';
    hub.showDialog(editorDialog);
    window.setTimeout(() => appraisalForm.elements.subject_user_id.focus(), 40);
  }

  root.querySelector('[data-new-appraisal]')?.addEventListener('click', () => openEditor());

  function collectAppraisal() {
    const ratings = [...ratingEditor.querySelectorAll('[data-criterion-id]')].map((row) => ({
      criterion_id: Number(row.dataset.criterionId),
      grade_id: Number(row.querySelector('[data-rating-grade]').value) || null,
      comment: row.querySelector('[data-rating-comment]').value,
      display_order: Number(row.dataset.displayOrder || 0),
    }));
    const objectives = [...objectiveEditor.children].map((row, index) => {
      const value = (name) => row.querySelector(`[data-objective-field="${name}"]`)?.value || '';
      return {
        title: value('title'), description: value('description'), success_measure: value('success_measure'),
        due_date: value('due_date'), status: value('status') || 'planned', employee_update: value('employee_update'),
        display_order: (index + 1) * 10,
      };
    });
    return {
      subject_user_id: Number(appraisalForm.elements.subject_user_id.value),
      overall_grade_id: Number(appraisalForm.elements.overall_grade_id.value) || null,
      period_start: appraisalForm.elements.period_start.value,
      period_end: appraisalForm.elements.period_end.value,
      meeting_at: appraisalForm.elements.meeting_at.value,
      meeting_reminder_offsets: [...appraisalForm.querySelectorAll('[name="meeting_reminder_offsets"]:checked')].map((choice) => Number(choice.value)),
      summary: appraisalForm.elements.summary.value,
      achievements: appraisalForm.elements.achievements.value,
      development_needs: appraisalForm.elements.development_needs.value,
      private_notes: appraisalForm.elements.private_notes.value,
      ratings,
      objectives,
      ...(interviewSection.hidden ? {} : {
        interview_question_ids: selectedInterviewIds,
        retained_interview_item_ids: retainedInterviewItemIds,
      }),
    };
  }

  window.ERCHubRecovery?.register('appraisal-draft', {
    capture: () => (editorDialog?.open && appraisalForm ? {
      id: Number(appraisalForm.elements.appraisal_id.value) || 0,
      draft: collectAppraisal(),
    } : null),
    restore: async (saved) => {
      if (!canManage || !appraisalForm || !saved?.draft) return;
      let detail = null;
      if (saved.id) {
        const response = await hub.api(`/api/appraisals/${Number(saved.id)}`);
        if (!response.data?.can_edit) return;
        detail = response.data;
      }
      openEditor(detail);
      const draft = saved.draft;
      appraisalForm.elements.subject_user_id.value = String(draft.subject_user_id || '');
      setOverallGradeOptions(draft.overall_grade_id || 0);
      appraisalForm.elements.period_start.value = draft.period_start || '';
      appraisalForm.elements.period_end.value = draft.period_end || '';
      appraisalForm.elements.meeting_at.value = draft.meeting_at || '';
      const reminders = new Set(draft.meeting_reminder_offsets || []);
      appraisalForm.querySelectorAll('[name="meeting_reminder_offsets"]').forEach((choice) => {
        choice.checked = reminders.has(Number(choice.value));
      });
      syncReminderAvailability();
      ['summary', 'achievements', 'development_needs', 'private_notes'].forEach((name) => {
        appraisalForm.elements[name].value = draft[name] || '';
      });
      const ratings = new Map((draft.ratings || []).map((rating) => [Number(rating.criterion_id), rating]));
      ratingEditor.querySelectorAll('[data-criterion-id]').forEach((row) => {
        const rating = ratings.get(Number(row.dataset.criterionId));
        if (!rating) return;
        row.querySelector('[data-rating-grade]').value = String(rating.grade_id || '');
        row.querySelector('[data-rating-comment]').value = rating.comment || '';
      });
      objectiveEditor.replaceChildren();
      (draft.objectives || []).forEach((item) => addObjective(item));
      syncObjectiveState();
      if (!interviewSection.hidden) {
        selectedInterviewIds = (draft.interview_question_ids || []).map(Number).filter(Boolean);
        if (Array.isArray(draft.retained_interview_item_ids)) {
          const available = new Set(orphanedInterviewQuestions.map((item) => Number(item.id)));
          retainedInterviewItemIds = draft.retained_interview_item_ids.map(Number).filter((id) => available.has(id));
        }
        renderInterviewPicker();
      }
    },
  });

  appraisalForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = appraisalForm.querySelector('[data-appraisal-save]');
    const id = Number(appraisalForm.elements.appraisal_id.value) || 0;
    submit.disabled = true; submit.textContent = 'Saving…';
    try {
      const response = await hub.api(id ? `/api/appraisals/${id}` : '/api/appraisals', { method: 'POST', body: collectAppraisal() });
      hub.closeDialog(editorDialog);
      refreshOnClose = false;
      hub.toast(id ? 'Appraisal updated' : 'Private draft created', `${response.data.appraisal.subject_name} · ${response.data.appraisal.period_label}`);
      await window.ERCHubLive?.refresh();
      root.querySelector(`#appraisal-${Number(response.data.appraisal.id)}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } catch (error) {
      hub.toast('Appraisal not saved', error.message, 'error', 6000);
    } finally {
      submit.disabled = false;
      submit.textContent = id ? 'Save changes' : 'Save draft';
    }
  });

  function openResponse(detail) {
    const appraisal = detail.appraisal;
    responseForm.reset();
    responseForm.querySelector('[type="submit"]').disabled = false;
    responseForm.elements.appraisal_id.value = appraisal.id;
    responseForm.elements.comment.value = appraisal.employee_comment || '';
    responseForm.elements.acknowledge.checked = Boolean(appraisal.employee_acknowledged_at);
    hub.showDialog(responseDialog);
    window.setTimeout(() => responseForm.elements.comment.focus(), 40);
  }

  responseForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = responseForm.querySelector('[type="submit"]');
    submit.disabled = true;
    const id = Number(responseForm.elements.appraisal_id.value);
    try {
      const response = await hub.api(`/api/appraisals/${id}/response`, {
        method: 'POST', body: { comment: responseForm.elements.comment.value, acknowledge: responseForm.elements.acknowledge.checked },
      });
      hub.closeDialog(responseDialog);
      renderDetail(response.data);
      refreshOnClose = true;
      hub.toast(response.data.appraisal.status === 'acknowledged' ? 'Appraisal acknowledged' : 'Response saved', 'Your response is now part of the appraisal record.');
    } catch (error) {
      hub.toast('Response not saved', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  const interviewCategoryKey = (id) => id == null ? 'uncategorised' : `category-${Number(id)}`;
  let activeQuickCategoryKey = null;
  let quickQuestionDraft = null;
  let editingInterviewCategoryId = null;
  let justAddedInterviewQuestionId = null;

  function captureQuickQuestionDraft() {
    const form = bankList?.querySelector('[data-interview-quick-form]');
    if (!form) return;
    quickQuestionDraft = {
      prompt: form.elements.prompt.value,
      answer_type: form.elements.answer_type.value,
      options: form.querySelector('[name="options"]').value,
    };
  }

  function interviewQuestionRow(item) {
    const row = el('article', `appraisal-interview-bank-row${item.active ? '' : ' retired'}${Number(item.id) === justAddedInterviewQuestionId ? ' just-added' : ''}`);
    row.dataset.interviewQuestion = String(item.id);
    const drag = button('⋮⋮', 'appraisal-interview-drag-handle');
    drag.dataset.interviewDragQuestion = String(item.id);
    drag.setAttribute('aria-label', `Drag to reorder question: ${item.prompt}`);
    drag.title = 'Drag to reorder or move to another category';
    drag.disabled = Boolean((bankDialog.querySelector('[data-interview-bank-search]').value || '').trim());
    const badge = el('span', 'appraisal-interview-type', interviewTypeLabel(item.answer_type));
    const copy = el('div');
    copy.append(el('strong', '', item.prompt));
    if (item.options?.length) copy.append(el('small', '', item.options.join(' · ')));
    if (!item.active) copy.append(el('small', '', 'Previously retired — not available for new appraisals'));
    const actions = el('span', 'appraisal-interview-bank-actions');
    const edit = button('Edit', 'button ghost compact'); edit.dataset.interviewEdit = String(item.id);
    const remove = button('Delete', 'button ghost compact danger-button'); remove.dataset.interviewDelete = String(item.id);
    actions.append(edit, remove); row.append(drag, badge, copy, actions);
    return row;
  }

  function quickQuestionForm(category) {
    const form = el('form', 'appraisal-interview-quick-form');
    form.dataset.interviewQuickForm = '';
    form.dataset.categoryId = category.id == null ? '' : String(category.id);
    const promptLabel = el('label'); promptLabel.append(el('span', 'sr-only', 'New question'));
    const prompt = el('textarea'); prompt.name = 'prompt'; prompt.maxLength = 1000; prompt.rows = 2;
    prompt.required = true; prompt.placeholder = 'Type a question…'; prompt.value = quickQuestionDraft?.prompt || '';
    promptLabel.append(prompt);
    const typeLabel = el('label'); typeLabel.append(el('span', 'sr-only', 'Answer type'));
    const type = el('select'); type.name = 'answer_type';
    [['text', 'Text answer'], ['single', 'Single choice'], ['multiple', 'Multiple choice'], ['true_false', 'True / False']].forEach(([value, label]) => {
      const option = el('option', '', label); option.value = value; type.append(option);
    });
    type.value = quickQuestionDraft?.answer_type || 'text'; typeLabel.append(type);
    const optionsLabel = el('label', 'appraisal-interview-quick-options');
    optionsLabel.append(el('span', '', 'Choices · one per line'));
    const options = el('textarea'); options.name = 'options'; options.rows = 3;
    options.placeholder = 'First choice\nSecond choice'; options.value = quickQuestionDraft?.options || '';
    optionsLabel.append(options);
    optionsLabel.hidden = !['single', 'multiple'].includes(type.value);
    options.required = !optionsLabel.hidden;
    const actions = el('div', 'appraisal-interview-quick-actions');
    const save = el('button', 'button primary compact', 'Save & add another'); save.type = 'submit';
    const cancel = button('Cancel', 'button ghost compact'); cancel.dataset.interviewQuickCancel = '';
    actions.append(save, cancel);
    form.append(promptLabel, typeLabel, optionsLabel, actions);
    return form;
  }

  function renderInterviewBank(preserveQuickDraft = true) {
    if (!bankList) return;
    if (preserveQuickDraft) captureQuickQuestionDraft();
    bankList.replaceChildren();
    const query = (bankDialog.querySelector('[data-interview-bank-search]').value || '').trim().toLowerCase();
    const questions = state.interview_bank || [];
    const categories = [...(state.interview_categories || []), { id: null, name: 'Uncategorised' }];
    let shown = 0;
    categories.forEach((category) => {
      const key = interviewCategoryKey(category.id);
      const items = questions.filter((item) => interviewCategoryKey(item.category_id) === key);
      const categoryMatch = query && category.name.toLowerCase().includes(query);
      const visible = query && !categoryMatch
        ? items.filter((item) => `${item.prompt} ${item.answer_type} ${(item.options || []).join(' ')}`.toLowerCase().includes(query))
        : items;
      if (query && !categoryMatch && !visible.length && activeQuickCategoryKey !== key) return;
      const group = el('section', 'appraisal-interview-bank-group');
      group.dataset.interviewCategoryGroup = key;
      const heading = el('header', 'appraisal-interview-bank-category');
      heading.append(el('span', 'appraisal-interview-category-mark', '▦'));
      if (category.id !== null) {
        const drag = button('⋮⋮', 'appraisal-interview-drag-handle category-handle');
        drag.dataset.interviewDragCategory = String(category.id);
        drag.setAttribute('aria-label', `Drag to reorder category: ${category.name}`);
        drag.title = 'Drag to reorder categories';
        drag.disabled = Boolean(query) || editingInterviewCategoryId === Number(category.id);
        heading.append(drag);
      }
      if (category.id !== null && editingInterviewCategoryId === Number(category.id)) {
        const form = el('form', 'appraisal-interview-category-rename'); form.dataset.interviewCategoryRename = String(category.id);
        const input = el('input'); input.name = 'name'; input.type = 'text'; input.maxLength = 120;
        input.required = true; input.value = category.name; input.setAttribute('aria-label', 'Category name');
        const save = el('button', 'button primary compact', 'Save'); save.type = 'submit';
        const cancel = button('Cancel', 'button ghost compact'); cancel.dataset.interviewCategoryCancel = '';
        form.append(input, save, cancel); heading.append(form);
      } else {
        const label = el('span', 'appraisal-interview-category-label');
        label.append(el('strong', '', category.name), el('small', '', `${items.length} question${items.length === 1 ? '' : 's'}`));
        heading.append(label);
        if (category.id !== null) {
          const actions = el('span', 'appraisal-interview-category-actions');
          const rename = button('Rename', 'text-button'); rename.dataset.interviewCategoryEdit = String(category.id);
          const remove = button('Delete', 'text-button danger-text'); remove.dataset.interviewCategoryDelete = String(category.id);
          actions.append(rename, remove); heading.append(actions);
        }
      }
      group.append(heading);
      const list = el('div', 'appraisal-interview-bank-questions');
      list.dataset.interviewQuestionList = '';
      visible.forEach((item) => list.append(interviewQuestionRow(item)));
      shown += visible.length;
      if (!visible.length) {
        const empty = el('p', 'appraisal-interview-category-empty', 'No questions in this category yet.');
        empty.dataset.interviewEmpty = '';
        list.append(empty);
      }
      group.append(list);
      if (activeQuickCategoryKey === key) group.append(quickQuestionForm(category));
      else {
        const add = button('+ New question', 'appraisal-interview-add-line');
        add.dataset.interviewQuickAdd = key; group.append(add);
      }
      bankList.append(group);
    });
    if (!bankList.children.length) bankList.append(el('p', 'appraisal-inline-empty', 'No questions or categories match your search.'));
    bankDialog.querySelector('[data-interview-bank-count]').textContent = query
      ? `${shown} matching question${shown === 1 ? '' : 's'} · ${questions.length} total`
      : `${questions.length} question${questions.length === 1 ? '' : 's'} in ${categories.length} section${categories.length === 1 ? '' : 's'}`;
    justAddedInterviewQuestionId = null;
  }

  const bankBody = bankDialog?.querySelector('.appraisal-interview-bank-body');
  const bankReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const bankLayoutAnimations = new WeakMap();

  function interviewOrderPayload() {
    return [...bankList.querySelectorAll(':scope > [data-interview-category-group]')].map((group) => ({
      category_id: group.dataset.interviewCategoryGroup === 'uncategorised'
        ? null : Number(group.dataset.interviewCategoryGroup.replace('category-', '')),
      question_ids: [...group.querySelectorAll('[data-interview-question-list] > [data-interview-question]')]
        .map((row) => Number(row.dataset.interviewQuestion)),
    }));
  }

  function animateInterviewShift(nodes, move) {
    const unique = [...new Set(nodes)].filter((node) => node?.isConnected && !node.matches('[data-interview-drop-slot]'));
    if (bankReducedMotion.matches) { move(); return; }
    const before = new Map(unique.map((node) => [node, node.getBoundingClientRect()]));
    move();
    unique.forEach((node) => {
      if (!node.isConnected) return;
      const first = before.get(node);
      const last = node.getBoundingClientRect();
      const dx = first.left - last.left;
      const dy = first.top - last.top;
      if (Math.abs(dx) < 1 && Math.abs(dy) < 1) return;
      bankLayoutAnimations.get(node)?.cancel();
      const animation = node.animate([
        { transform: `translate3d(${dx}px, ${dy}px, 0)` },
        { transform: 'translate3d(0, 0, 0)' },
      ], { duration: 220, easing: 'cubic-bezier(.22,1,.36,1)' });
      bankLayoutAnimations.set(node, animation);
      animation.addEventListener('finish', () => {
        if (bankLayoutAnimations.get(node) === animation) bankLayoutAnimations.delete(node);
      }, { once: true });
    });
  }

  function interviewDropTarget(drag, clientY) {
    const groups = [...bankList.querySelectorAll(':scope > [data-interview-category-group]')];
    if (drag.kind === 'category') {
      const before = groups.find((group) => {
        const rect = group.getBoundingClientRect();
        return group.dataset.interviewCategoryGroup === 'uncategorised' || clientY < rect.top + rect.height / 2;
      }) || null;
      return { parent: bankList, before };
    }
    const group = groups.find((item) => {
      const rect = item.getBoundingClientRect();
      return clientY >= rect.top && clientY <= rect.bottom;
    }) || groups.reduce((nearest, item) => {
      const rect = item.getBoundingClientRect();
      const distance = Math.max(rect.top - clientY, clientY - rect.bottom, 0);
      return !nearest || distance < nearest.distance ? { item, distance } : nearest;
    }, null)?.item;
    if (!group) return null;
    const parent = group.querySelector('[data-interview-question-list]');
    const before = [...parent.querySelectorAll(':scope > [data-interview-question]')]
      .find((row) => clientY < row.getBoundingClientRect().top + row.getBoundingClientRect().height / 2) || null;
    return { parent, before };
  }

  function moveInterviewDropSlot(drag) {
    const target = interviewDropTarget(drag, drag.lastY);
    if (!target) return;
    if (drag.slot.parentNode === target.parent && drag.slot.nextElementSibling === target.before) return;
    const nodes = drag.kind === 'category'
      ? [...bankList.querySelectorAll(':scope > [data-interview-category-group]')]
      : [
        ...bankList.querySelectorAll(':scope > [data-interview-category-group]'),
        ...bankList.querySelectorAll('[data-interview-question-list] > [data-interview-question]'),
      ];
    animateInterviewShift(nodes, () => target.parent.insertBefore(drag.slot, target.before));
    if (!bankReducedMotion.matches) {
      drag.ghost.animate([
        { rotate: '1.4deg' }, { rotate: '-1.1deg' }, { rotate: '1deg' },
      ], { duration: 170, easing: 'ease-in-out' });
    }
  }

  function positionInterviewGhost(drag) {
    drag.ghost.style.left = `${drag.lastX - drag.offsetX}px`;
    drag.ghost.style.top = `${drag.lastY - drag.offsetY}px`;
  }

  function startInterviewDrag(drag) {
    const rect = drag.node.getBoundingClientRect();
    drag.offsetX = Math.min(drag.startX - rect.left, Math.min(rect.width, 420) - 18);
    drag.offsetY = Math.min(drag.startY - rect.top, 24);
    drag.slot = el('div', `appraisal-interview-drop-slot ${drag.kind}`);
    drag.slot.dataset.interviewDropSlot = '';
    drag.slot.style.height = `${rect.height}px`;
    drag.ghost = el('div', `appraisal-interview-drag-ghost ${drag.kind}`);
    const title = drag.kind === 'category'
      ? drag.node.querySelector('.appraisal-interview-category-label strong')?.textContent
      : drag.node.querySelector('strong')?.textContent;
    drag.ghost.append(el('span', 'appraisal-interview-ghost-grip', '⋮⋮'), el('strong', '', title || 'Question'));
    drag.ghost.style.width = `${Math.min(rect.width, 420)}px`;
    drag.node.replaceWith(drag.slot);
    document.body.append(drag.ghost);
    document.body.classList.add('appraisal-interview-dragging');
    drag.started = true;
    positionInterviewGhost(drag);
  }

  function autoScrollInterviewBank(drag) {
    if (!drag.started || !bankBody) return;
    const rect = bankBody.getBoundingClientRect();
    const edge = Math.min(75, rect.height * .16);
    let speed = 0;
    if (drag.lastY < rect.top + edge) speed = -Math.ceil(18 * Math.min(1, (rect.top + edge - drag.lastY) / edge));
    else if (drag.lastY > rect.bottom - edge) speed = Math.ceil(18 * Math.min(1, (drag.lastY - rect.bottom + edge) / edge));
    if (speed) {
      const before = bankBody.scrollTop;
      bankBody.scrollTop += speed;
      if (bankBody.scrollTop !== before) moveInterviewDropSlot(drag);
    }
    drag.scrollFrame = window.requestAnimationFrame(() => autoScrollInterviewBank(drag));
  }

  function clearInterviewDrag(drag) {
    drag.started = false;
    window.cancelAnimationFrame(drag.scrollFrame);
    drag.ghost?.remove();
    document.body.classList.remove('appraisal-interview-dragging');
    try { bankDialog.releasePointerCapture(drag.pointerId); } catch { /* Capture may have ended. */ }
    interviewDrag = null;
  }

  function cancelInterviewDrag(event = null) {
    const drag = interviewDrag;
    if (!drag || (event?.pointerId != null && event.pointerId !== drag.pointerId)) return;
    const started = drag.started;
    if (started) drag.slot.replaceWith(drag.node);
    clearInterviewDrag(drag);
    if (started && bankDialog.open) renderInterviewBank();
  }

  bankList?.addEventListener('pointerdown', (event) => {
    const handle = event.target.closest('[data-interview-drag-question], [data-interview-drag-category]');
    if (!handle || handle.disabled || event.button !== 0 || interviewDrag || interviewOrderSaving) return;
    const kind = handle.hasAttribute('data-interview-drag-category') ? 'category' : 'question';
    const node = handle.closest(kind === 'category' ? '[data-interview-category-group]' : '[data-interview-question]');
    if (!node) return;
    event.preventDefault();
    try { bankDialog.setPointerCapture(event.pointerId); } catch { /* Window listeners still handle desktop pointers. */ }
    interviewDrag = {
      kind, node, pointerId: event.pointerId, startX: event.clientX, startY: event.clientY,
      lastX: event.clientX, lastY: event.clientY, started: false,
      original: JSON.stringify(kind === 'category'
        ? interviewOrderPayload().filter((group) => group.category_id !== null).map((group) => group.category_id)
        : interviewOrderPayload()),
    };
  });

  document.addEventListener('selectstart', (event) => {
    if (interviewDrag) event.preventDefault();
  });

  window.addEventListener('pointermove', (event) => {
    const drag = interviewDrag;
    if (!drag || event.pointerId !== drag.pointerId) return;
    drag.lastX = event.clientX; drag.lastY = event.clientY;
    if (!drag.started && Math.hypot(drag.lastX - drag.startX, drag.lastY - drag.startY) >= 5) {
      startInterviewDrag(drag);
      autoScrollInterviewBank(drag);
    }
    if (!drag.started) return;
    event.preventDefault();
    positionInterviewGhost(drag);
    moveInterviewDropSlot(drag);
  }, { passive: false });

  window.addEventListener('pointerup', async (event) => {
    const drag = interviewDrag;
    if (!drag || event.pointerId !== drag.pointerId) return;
    if (!drag.started) { clearInterviewDrag(drag); return; }
    drag.slot.replaceWith(drag.node);
    const order = interviewOrderPayload();
    const ids = order.filter((group) => group.category_id !== null).map((group) => group.category_id);
    const changed = JSON.stringify(drag.kind === 'category' ? ids : order) !== drag.original;
    clearInterviewDrag(drag);
    if (!changed) return;
    interviewOrderSaving = true;
    try {
      const response = await hub.api(drag.kind === 'category'
        ? '/api/appraisals/interview-categories/order' : '/api/appraisals/interview-bank/order', {
        method: 'POST', body: drag.kind === 'category' ? { category_ids: ids } : { groups: order },
      });
      if (drag.kind === 'category') state.interview_categories = response.data;
      else state.interview_bank = response.data;
      refreshOnClose = true;
      renderInterviewBank();
    } catch (error) {
      renderInterviewBank();
      hub.toast('Order not saved', error.message, 'error', 5000);
      window.ERCHubLive?.refresh();
    } finally {
      interviewOrderSaving = false;
    }
  });
  window.addEventListener('pointercancel', cancelInterviewDrag);
  window.addEventListener('blur', () => cancelInterviewDrag());

  function syncBankOptionsField() {
    const type = bankForm.elements.answer_type.value;
    const choices = ['single', 'multiple'].includes(type);
    bankForm.querySelector('[data-interview-options-field]').hidden = !choices;
    interviewChoiceEditor.setActive(choices);
  }

  const interviewChoiceEditor = bankForm ? hub.createChoiceEditor({
    container: bankForm.querySelector('[data-interview-choice-lines]'),
    addButton: bankForm.querySelector('[data-interview-add-choice]'),
    typeSelect: bankForm.elements.answer_type,
  }) : null;

  function openInterviewBankForm(item = null) {
    bankForm.reset();
    bankForm.hidden = false;
    const categorySelect = bankForm.elements.category_id;
    categorySelect.replaceChildren();
    const uncategorised = el('option', '', 'Uncategorised'); uncategorised.value = ''; categorySelect.append(uncategorised);
    (state.interview_categories || []).forEach((category) => {
      const option = el('option', '', category.name); option.value = String(category.id); categorySelect.append(option);
    });
    bankForm.elements.question_id.value = item?.id || '';
    bankForm.elements.prompt.value = item?.prompt || '';
    categorySelect.value = item?.category_id == null ? '' : String(item.category_id);
    bankForm.elements.answer_type.value = item?.answer_type || 'single';
    bankForm.elements.display_order.value = item?.display_order ?? ((state.interview_bank || []).length + 1) * 10;
    bankForm.dataset.initialCategoryId = item?.category_id == null ? '' : String(item.category_id);
    bankForm.dataset.initialOrder = bankForm.elements.display_order.value;
    interviewChoiceEditor.load(item?.options || []);
    bankForm.querySelector('[data-interview-form-title]').textContent = item ? 'Edit question' : 'New question';
    bankForm.querySelector('[data-interview-form-save]').textContent = item ? 'Save changes' : 'Add question';
    syncBankOptionsField();
    bankForm.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    bankForm.elements.prompt.focus();
  }

  root.querySelector('[data-appraisal-interview-bank]')?.addEventListener('click', () => {
    activeQuickCategoryKey = null;
    quickQuestionDraft = null;
    editingInterviewCategoryId = null;
    bankDialog.querySelector('[data-interview-bank-search]').value = '';
    renderInterviewBank(false);
    bankForm.hidden = true;
    hub.showDialog(bankDialog);
  });
  bankDialog?.querySelector('[data-interview-bank-search]')?.addEventListener('input', () => renderInterviewBank());
  bankDialog?.querySelector('[data-interview-new]')?.addEventListener('click', () => {
    if (activeQuickCategoryKey) {
      bankList.querySelector('[data-interview-quick-form] [name="prompt"]')?.focus();
      return;
    }
    activeQuickCategoryKey = 'uncategorised';
    quickQuestionDraft = { prompt: '', answer_type: 'text', options: '' };
    bankDialog.querySelector('[data-interview-bank-search]').value = '';
    renderInterviewBank(false);
    bankList.querySelector('[data-interview-quick-form] [name="prompt"]')?.focus();
  });
  const categoryCreateForm = bankDialog?.querySelector('[data-interview-category-create]');
  bankDialog?.querySelector('[data-interview-new-category]')?.addEventListener('click', () => {
    categoryCreateForm.hidden = false;
    categoryCreateForm.elements.name.focus();
  });
  categoryCreateForm?.querySelector('[data-interview-category-cancel]')?.addEventListener('click', () => {
    categoryCreateForm.hidden = true;
    categoryCreateForm.reset();
  });
  categoryCreateForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const name = categoryCreateForm.elements.name.value.trim();
    if (!name) return;
    const oldIds = new Set((state.interview_categories || []).map((category) => Number(category.id)));
    const save = categoryCreateForm.querySelector('[type="submit"]'); save.disabled = true;
    try {
      const response = await hub.api('/api/appraisals/interview-categories', { method: 'POST', body: { name } });
      state.interview_categories = response.data.categories;
      state.interview_bank = response.data.questions;
      const added = response.data.categories.find((category) => !oldIds.has(Number(category.id)));
      captureQuickQuestionDraft();
      activeQuickCategoryKey = added ? interviewCategoryKey(added.id) : null;
      categoryCreateForm.hidden = true;
      categoryCreateForm.reset();
      renderInterviewBank(false);
      bankList.querySelector('[data-interview-quick-form] [name="prompt"]')?.focus();
      refreshOnClose = true;
      hub.toast('Category added', 'Add its first question in the new line below.');
    } catch (error) {
      hub.toast('Category not added', error.message, 'error', 5000);
    } finally { save.disabled = false; }
  });
  bankForm?.querySelector('[data-interview-form-cancel]')?.addEventListener('click', () => { bankForm.hidden = true; });
  bankForm?.elements.answer_type.addEventListener('change', syncBankOptionsField);
  bankList?.addEventListener('click', async (event) => {
    const add = event.target.closest('[data-interview-quick-add]');
    if (add) {
      captureQuickQuestionDraft();
      activeQuickCategoryKey = add.dataset.interviewQuickAdd;
      quickQuestionDraft ||= { prompt: '', answer_type: 'text', options: '' };
      renderInterviewBank();
      bankList.querySelector('[data-interview-quick-form] [name="prompt"]')?.focus();
      return;
    }
    if (event.target.closest('[data-interview-quick-cancel]')) {
      activeQuickCategoryKey = null; quickQuestionDraft = null; renderInterviewBank(false); return;
    }
    const rename = event.target.closest('[data-interview-category-edit]');
    if (rename) {
      editingInterviewCategoryId = Number(rename.dataset.interviewCategoryEdit);
      renderInterviewBank();
      bankList.querySelector('[data-interview-category-rename] [name="name"]')?.focus();
      return;
    }
    if (event.target.closest('[data-interview-category-cancel]')) {
      editingInterviewCategoryId = null; renderInterviewBank(); return;
    }
    const categoryDelete = event.target.closest('[data-interview-category-delete]');
    if (categoryDelete) {
      const id = Number(categoryDelete.dataset.interviewCategoryDelete);
      const category = (state.interview_categories || []).find((item) => Number(item.id) === id);
      if (!category) return;
      const confirmed = await hub.confirm({
        title: `Delete ${category.name}?`,
        message: 'The category will be removed. Its questions will move to Uncategorised; no questions or appraisal answers will be deleted.',
        confirmLabel: 'Delete category', danger: true,
      });
      if (!confirmed) return;
      categoryDelete.disabled = true;
      try {
        const response = await hub.api(`/api/appraisals/interview-categories/${id}`, { method: 'DELETE' });
        state.interview_categories = response.data.categories;
        state.interview_bank = response.data.questions;
        const removedActiveQuickCategory = activeQuickCategoryKey === interviewCategoryKey(id);
        if (removedActiveQuickCategory) activeQuickCategoryKey = 'uncategorised';
        if (editingInterviewCategoryId === id) editingInterviewCategoryId = null;
        renderInterviewBank();
        refreshOnClose = true;
        hub.toast('Category deleted', 'Its questions moved to Uncategorised.');
      } catch (error) {
        categoryDelete.disabled = false;
        hub.toast('Category not deleted', error.message, 'error', 5000);
      }
      return;
    }
    const edit = event.target.closest('[data-interview-edit]');
    if (edit) return openInterviewBankForm((state.interview_bank || []).find((item) => Number(item.id) === Number(edit.dataset.interviewEdit)));
    const remove = event.target.closest('[data-interview-delete]');
    if (!remove) return;
    const item = (state.interview_bank || []).find((question) => Number(question.id) === Number(remove.dataset.interviewDelete));
    if (!item) return;
    const confirmed = await hub.confirm({
      title: 'Delete this bank question?',
      message: 'This permanently removes it from the shared question bank. Copies already selected for appraisals, including recorded answers, remain on those appraisals.',
      confirmLabel: 'Delete question', danger: true,
    });
    if (!confirmed) return;
    remove.disabled = true;
    try {
      const response = await hub.api(`/api/appraisals/interview-bank/${item.id}`, { method: 'DELETE' });
      state.interview_bank = response.data;
      if (Number(bankForm.elements.question_id.value) === Number(item.id)) bankForm.hidden = true;
      renderInterviewBank();
      refreshOnClose = true;
      hub.toast('Question deleted', 'Existing appraisal copies and answers were kept.');
    } catch (error) {
      remove.disabled = false;
      hub.toast('Question not deleted', error.message, 'error', 5000);
    }
  });
  bankList?.addEventListener('change', (event) => {
    const type = event.target.closest('[data-interview-quick-form] [name="answer_type"]');
    if (!type) return;
    const form = type.closest('[data-interview-quick-form]');
    const options = form.querySelector('.appraisal-interview-quick-options');
    options.hidden = !['single', 'multiple'].includes(type.value);
    options.querySelector('textarea').required = !options.hidden;
    captureQuickQuestionDraft();
  });
  bankList?.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || (!event.ctrlKey && !event.metaKey)) return;
    const form = event.target.closest('[data-interview-quick-form]');
    if (!form) return;
    event.preventDefault(); form.requestSubmit();
  });
  bankList?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const quick = event.target.closest('[data-interview-quick-form]');
    if (quick) {
      const type = quick.elements.answer_type.value;
      const before = new Set((state.interview_bank || []).map((item) => Number(item.id)));
      const order = Math.max(0, ...(state.interview_bank || []).map((item) => Number(item.display_order) || 0)) + 10;
      const payload = {
        category_id: quick.dataset.categoryId ? Number(quick.dataset.categoryId) : null,
        prompt: quick.elements.prompt.value.trim(), answer_type: type,
        options: ['single', 'multiple'].includes(type)
          ? quick.querySelector('[name="options"]').value.split(/\r?\n/).map((value) => value.trim()).filter(Boolean) : [],
        display_order: order,
      };
      const save = quick.querySelector('[type="submit"]'); save.disabled = true;
      try {
        const response = await hub.api('/api/appraisals/interview-bank', { method: 'POST', body: payload });
        state.interview_bank = response.data;
        justAddedInterviewQuestionId = Number(response.data.find((item) => !before.has(Number(item.id)))?.id) || null;
        quickQuestionDraft = null;
        bankDialog.querySelector('[data-interview-bank-search]').value = '';
        renderInterviewBank(false);
        bankList.querySelector('[data-interview-quick-form] [name="prompt"]')?.focus();
        refreshOnClose = true;
        hub.toast('Question added', 'The next line is ready.');
      } catch (error) {
        save.disabled = false;
        hub.toast('Question not added', error.message, 'error', 5000);
      }
      return;
    }
    const rename = event.target.closest('[data-interview-category-rename]');
    if (!rename) return;
    const id = Number(rename.dataset.interviewCategoryRename);
    const save = rename.querySelector('[type="submit"]'); save.disabled = true;
    try {
      const response = await hub.api(`/api/appraisals/interview-categories/${id}`, {
        method: 'POST', body: { name: rename.elements.name.value.trim() },
      });
      state.interview_categories = response.data.categories;
      state.interview_bank = response.data.questions;
      editingInterviewCategoryId = null;
      renderInterviewBank();
      refreshOnClose = true;
      hub.toast('Category renamed', 'Its questions stayed in the category.');
    } catch (error) {
      save.disabled = false;
      hub.toast('Category not renamed', error.message, 'error', 5000);
    }
  });
  bankForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = Number(bankForm.elements.question_id.value) || 0;
    const type = bankForm.elements.answer_type.value;
    const choices = ['single', 'multiple'].includes(type);
    if (choices && !interviewChoiceEditor.validate()) return;
    const current = (state.interview_bank || []).find((item) => Number(item.id) === id);
    const unchangedCategory = bankForm.elements.category_id.value === bankForm.dataset.initialCategoryId;
    const unchangedOrder = bankForm.elements.display_order.value === bankForm.dataset.initialOrder;
    const categoryId = unchangedCategory && current
      ? current.category_id : (Number(bankForm.elements.category_id.value) || null);
    let displayOrder = unchangedOrder && current
      ? Number(current.display_order) : Number(bankForm.elements.display_order.value);
    if (unchangedOrder && current && categoryId !== current.category_id) {
      displayOrder = Math.max(0, ...(state.interview_bank || [])
        .filter((item) => item.category_id === categoryId && Number(item.id) !== id)
        .map((item) => Number(item.display_order) || 0)) + 10;
    }
    const payload = {
      category_id: categoryId,
      prompt: bankForm.elements.prompt.value,
      answer_type: type,
      options: choices ? interviewChoiceEditor.values().options : [],
      display_order: displayOrder,
    };
    const submit = bankForm.querySelector('[data-interview-form-save]'); submit.disabled = true;
    try {
      const response = await hub.api(`/api/appraisals/interview-bank${id ? `/${id}` : ''}`, { method: 'POST', body: payload });
      state.interview_bank = response.data;
      bankForm.hidden = true;
      renderInterviewBank();
      refreshOnClose = true;
      hub.toast(id ? 'Question updated' : 'Question added', 'It is now available for draft appraisals.');
    } catch (error) {
      hub.toast('Question not saved', error.message, 'error', 5000);
    } finally { submit.disabled = false; }
  });
  bankDialog?.addEventListener('close', () => {
    cancelInterviewDrag();
    if (refreshOnClose && !editorDialog?.open && !detailDialog?.open) {
      refreshOnClose = false;
      window.ERCHubLive?.refresh();
    }
  });

  function renderFramework() {
    if (!frameworkDialog) return;
    const gradeList = frameworkDialog.querySelector('[data-grade-list]');
    const criterionList = frameworkDialog.querySelector('[data-criterion-list]');
    gradeList.replaceChildren(); criterionList.replaceChildren();
    frameworkDialog.querySelector('[data-grade-count]').textContent = `(${(state.grades || []).length})`;
    (state.grades || []).forEach((grade) => {
      const row = el('article', `appraisal-framework-row${grade.active ? '' : ' retired'}`);
      const colour = el('span', `appraisal-framework-colour${grade.code?.length > 2 ? ' is-long-code' : ''}`, grade.code); colour.style.setProperty('--framework-colour', grade.colour);
      const copy = el('div'); copy.append(el('strong', '', grade.name), el('small', '', `${Number(grade.score).toLocaleString()} points · order ${grade.display_order}${grade.active ? '' : ' · Retired'}`));
      const actions = el('span');
      const edit = button('Edit', 'text-button', 'edit-grade'); edit.dataset.frameworkId = grade.id;
      const toggle = button(grade.active ? 'Retire' : 'Restore', `text-button${grade.active ? ' danger-text' : ''}`, 'toggle-grade'); toggle.dataset.frameworkId = grade.id; toggle.dataset.active = grade.active ? '0' : '1';
      actions.append(edit, toggle); row.append(colour, copy, actions); gradeList.append(row);
    });
    (state.criteria || []).forEach((criterion, index) => {
      const row = el('article', `appraisal-framework-row criterion${criterion.active ? '' : ' retired'}`);
      row.append(el('span', 'appraisal-framework-number', String(index + 1)));
      const copy = el('div'); copy.append(el('strong', '', criterion.name), el('small', '', `${criterion.description || 'No description'}${criterion.active ? '' : ' · Retired'}`));
      const actions = el('span');
      const edit = button('Edit', 'text-button', 'edit-criterion'); edit.dataset.frameworkId = criterion.id;
      const toggle = button(criterion.active ? 'Retire' : 'Restore', `text-button${criterion.active ? ' danger-text' : ''}`, 'toggle-criterion'); toggle.dataset.frameworkId = criterion.id; toggle.dataset.active = criterion.active ? '0' : '1';
      actions.append(edit, toggle); row.append(copy, actions); criterionList.append(row);
    });
  }

  root.querySelector('[data-appraisal-framework]')?.addEventListener('click', () => { renderFramework(); hub.showDialog(frameworkDialog); });

  function openFrameworkEditor(type, id = 0) {
    frameworkForm.reset();
    frameworkForm.querySelector('[type="submit"]').disabled = false;
    frameworkForm.elements.framework_type.value = type;
    frameworkForm.elements.framework_id.value = id || '';
    const isGrade = type === 'grade';
    frameworkEditDialog.querySelector('[data-grade-fields]').hidden = !isGrade;
    frameworkEditDialog.querySelector('[data-criterion-fields]').hidden = isGrade;
    frameworkEditDialog.querySelector('[data-framework-kicker]').textContent = `${id ? 'EDIT' : 'NEW'} ${type.toUpperCase()}`;
    frameworkEditDialog.querySelector('[data-framework-title]').textContent = `${id ? 'Edit' : 'Add'} ${type}`;
    frameworkEditDialog.querySelector('[data-framework-subtitle]').textContent = isGrade ? 'Define the label, score and colour used throughout appraisals.' : 'Define one area that managers grade in every new appraisal.';
    if (isGrade) {
      const grade = (state.grades || []).find((item) => Number(item.id) === Number(id));
      frameworkForm.elements.code.value = grade?.code || '';
      frameworkForm.elements.score.value = grade?.score ?? '';
      frameworkForm.elements.grade_name.value = grade?.name || '';
      frameworkForm.elements.grade_description.value = grade?.description || '';
      frameworkForm.elements.colour.value = grade?.colour || '#168B7A';
      frameworkForm.elements.grade_order.value = grade?.display_order ?? 10;
    } else {
      const criterion = (state.criteria || []).find((item) => Number(item.id) === Number(id));
      frameworkForm.elements.criterion_name.value = criterion?.name || '';
      frameworkForm.elements.criterion_description.value = criterion?.description || '';
      frameworkForm.elements.criterion_order.value = criterion?.display_order ?? 10;
    }
    hub.showDialog(frameworkEditDialog);
  }

  frameworkDialog?.querySelector('[data-new-grade]')?.addEventListener('click', () => openFrameworkEditor('grade'));
  frameworkDialog?.querySelector('[data-new-criterion]')?.addEventListener('click', () => openFrameworkEditor('criterion'));
  frameworkDialog?.addEventListener('click', async (event) => {
    const actionButton = event.target.closest('[data-appraisal-action]');
    if (!actionButton) return;
    const action = actionButton.dataset.appraisalAction;
    const id = Number(actionButton.dataset.frameworkId);
    if (action === 'edit-grade') return openFrameworkEditor('grade', id);
    if (action === 'edit-criterion') return openFrameworkEditor('criterion', id);
    if (!['toggle-grade', 'toggle-criterion'].includes(action)) return;
    const type = action.endsWith('grade') ? 'grade' : 'criterion';
    const active = actionButton.dataset.active === '1';
    const confirmed = await hub.confirm({
      title: `${active ? 'Restore' : 'Retire'} this ${type}?`,
      message: active ? 'It will be available in future appraisal forms.' : 'Historic appraisal records will keep their existing snapshot.',
      confirmLabel: `${active ? 'Restore' : 'Retire'} ${type}`,
      danger: !active,
    });
    if (!confirmed) return;
    actionButton.disabled = true;
    try {
      const response = await hub.api(`/api/appraisals/framework/${type === 'grade' ? 'grades' : 'criteria'}/${id}/active`, { method: 'POST', body: { active } });
      state.grades = response.data.grades; state.criteria = response.data.criteria;
      renderFramework(); refreshOnClose = true;
      hub.toast(`${type === 'grade' ? 'Grade' : 'Criterion'} ${active ? 'restored' : 'retired'}`, 'Historic appraisals were not changed.');
    } catch (error) {
      actionButton.disabled = false; hub.toast('Framework not updated', error.message, 'error', 5000);
    }
  });

  frameworkForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const type = frameworkForm.elements.framework_type.value;
    const id = Number(frameworkForm.elements.framework_id.value) || 0;
    const existing = type === 'grade'
      ? (state.grades || []).find((item) => Number(item.id) === id)
      : (state.criteria || []).find((item) => Number(item.id) === id);
    const payload = type === 'grade' ? {
      code: frameworkForm.elements.code.value,
      score: frameworkForm.elements.score.value,
      name: frameworkForm.elements.grade_name.value,
      description: frameworkForm.elements.grade_description.value,
      colour: frameworkForm.elements.colour.value,
      display_order: frameworkForm.elements.grade_order.value,
      active: existing ? Boolean(existing.active) : true,
    } : {
      name: frameworkForm.elements.criterion_name.value,
      description: frameworkForm.elements.criterion_description.value,
      display_order: frameworkForm.elements.criterion_order.value,
      active: existing ? Boolean(existing.active) : true,
    };
    const submit = frameworkForm.querySelector('[type="submit"]'); submit.disabled = true;
    try {
      const plural = type === 'grade' ? 'grades' : 'criteria';
      const response = await hub.api(`/api/appraisals/framework/${plural}${id ? `/${id}` : ''}`, { method: 'POST', body: payload });
      state.grades = response.data.grades; state.criteria = response.data.criteria;
      hub.closeDialog(frameworkEditDialog); renderFramework(); refreshOnClose = true;
      hub.toast(`${type === 'grade' ? 'Grade' : 'Criterion'} saved`, 'New drafts will use the updated framework.');
    } catch (error) {
      hub.toast('Framework not saved', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  frameworkDialog?.addEventListener('close', () => {
    if (refreshOnClose && !detailDialog?.open && !editorDialog?.open) {
      refreshOnClose = false;
      window.ERCHubLive?.refresh();
    }
  });
})();

(() => {
  'use strict';
  const hub = window.ERCHub;
  const root = document.querySelector('[data-sentryp-root]');
  if (!hub || !root) return;
  let data = JSON.parse(document.querySelector('#sentryp-initial-data').textContent);
  const list = root.querySelector('[data-sentryp-list]');
  const search = root.querySelector('[data-sentryp-search]');
  const filter = root.querySelector('[data-sentryp-filter]');
  const monthInput = root.querySelector('[data-sentryp-month]');
  const archiveFilter = root.querySelector('[data-sentryp-archive-filter]');
  const editor = document.querySelector('[data-sentryp-dialog]');
  const form = editor?.querySelector('form');
  const contactRows = form?.querySelector('[data-sentryp-contact-rows]');
  const contactTemplate = form?.querySelector('[data-sentryp-contact-template]');
  const contactRowSelector = '[data-sentryp-contact-row]';
  const contactFieldSelector = '[data-sentryp-contact-field]';
  const codesDialog = document.querySelector('[data-sentryp-codes-dialog]');
  const codeList = codesDialog.querySelector('[data-sentryp-code-list]');
  const codeNew = codesDialog.querySelector('[data-sentryp-code-new]');
  const dom = hub.createDOMUpdater();
  const rows = new Map();
  const details = new Map();
  const busy = new Set();
  const states = { in_progress: 'In progress', upcoming: 'Upcoming', to_close: 'To close', finished: 'Finished' };
  const trackingLabels = {
    checking: 'Checking Tracking…', available: 'Tracking Data Available', no_data: 'No Tracking Data Yet',
    no_link: 'No Tracking Link', unsupported: 'Tracking Status Unavailable for This Link',
    link_unavailable: 'Tracking Link Unavailable', unavailable: 'Couldn’t Check Tracking',
  };
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const dates = new Intl.DateTimeFormat('en-GB', { day:'numeric',month:'short',year:'numeric',timeZone:'UTC' });
  const localDate = new Intl.DateTimeFormat('en-CA', { year:'numeric',month:'2-digit',day:'2-digit',timeZone:data.timezone });
  const positionFormat = new Intl.DateTimeFormat('en-GB', { day:'numeric',month:'short',hour:'2-digit',minute:'2-digit',timeZone:data.timezone });
  const olderPositionFormat = new Intl.DateTimeFormat('en-GB', { day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:data.timezone });
  const exactPositionFormat = new Intl.DateTimeFormat('en-GB', { day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZoneName:'short',timeZone:data.timezone });
  let month = data.month;
  let archived = data.archived;
  let readSequence = 0;
  let readController = null;
  let expansionIntent = 0;
  let editingId = null;
  let editingVersion = null;
  let editorSequence = 0;
  let saving = false;
  let codeBusy = false;
  let trackingJobs = 0;
  const trackingObserver = 'IntersectionObserver' in window ? new IntersectionObserver(changes => {
    for (const change of changes) {
      const record = rows.get(Number(change.target.dataset.sentrypEntry));
      if (record?.node === change.target) record.nearby = change.isIntersecting;
    }
    checkVisibleTracking();
  }, {rootMargin:'120px 0px'}) : null;
  const editorDisclosures = new Map([...(editor?.querySelectorAll('[data-sentryp-disclosure]') || [])]
    .map(node => [node, hub.createDisclosure(node)]));

  const escape = value => String(value ?? '').replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);
  const text = (node, value) => { if (node && node.textContent !== String(value)) node.textContent = String(value); };
  const dateLabel = value => value ? dates.format(new Date(`${value}T12:00:00Z`)) : '—';
  const today = () => localDate.format(new Date());
  const safeLink = value => {
    try {
      const link = new URL(value);
      return link.protocol === 'https:' && link.hostname === 'trip.sentryp.com' && !link.username && !link.password && (!link.port || link.port === '443') ? link.href : '';
    } catch { return ''; }
  };
  const animate = (node, frames, duration = 180) => {
    if (!motion.matches && node.animate) node.animate(frames, { duration, easing: 'ease-out' });
  };

  function contactField(row, field) {
    return row.querySelector(`[data-sentryp-contact-field="${field}"]`);
  }

  function syncContactAvailability(row, animateReveal = false) {
    const outOfHours = contactField(row, 'out_of_hours').checked;
    const allDay = contactField(row, 'all_day');
    const timed = outOfHours && !allDay.checked;
    const availability = row.querySelector('[data-sentryp-contact-availability]');
    const times = row.querySelector('[data-sentryp-contact-times]');
    const revealing = outOfHours && (availability.hidden || (timed && times.hidden));
    const reveal = availability.hidden ? availability : times;
    availability.hidden = !outOfHours;
    times.hidden = !timed;
    allDay.disabled = !outOfHours;
    const from = contactField(row, 'from_time');
    const to = contactField(row, 'to_time');
    for (const input of [from, to]) {
      input.disabled = !timed;
      input.required = timed;
    }
    to.setCustomValidity(timed && from.value && from.value === to.value ? 'Choose a different To time, or select All Day.' : '');
    if (animateReveal && revealing) animate(reveal, [{ opacity: 0, transform: 'translateY(-5px)' }, { opacity: 1, transform: 'none' }]);
  }

  const contactEditor = contactRows && contactTemplate ? hub.createLineEditor({
    container: contactRows,
    selector: contactRowSelector,
    createRow: values => {
      const row = contactTemplate.content.firstElementChild.cloneNode(true);
      for (const input of row.querySelectorAll(contactFieldSelector)) {
        const value = values[input.dataset.sentrypContactField];
        if (input.type === 'checkbox') input.checked = Boolean(value);
        else input.value = value ?? '';
      }
      syncContactAvailability(row);
      return row;
    },
    addButton: form.querySelector('[data-sentryp-contact-add]'),
    removeSelector: '[data-sentryp-contact-remove]',
    focusSelector: '[data-sentryp-contact-field="title"]',
    scrollOnFocus: true,
    onChange: rows => rows.forEach((row, index) => {
      const label = `Contact ${index + 1}`;
      text(row.querySelector('[data-sentryp-contact-label]'), label);
      row.setAttribute('aria-label', label);
      row.querySelector('[data-sentryp-contact-remove]').setAttribute('aria-label', `Remove ${label.toLowerCase()}`);
    }),
  }) : null;
  contactRows?.addEventListener('input', event => {
    if (event.target.matches(contactFieldSelector)) syncContactAvailability(event.target.closest(contactRowSelector), true);
  });

  function contactsPayload() {
    return contactEditor.rows().map(row => Object.fromEntries(
      [...row.querySelectorAll(contactFieldSelector)].filter(input => !input.disabled).map(input => [
        input.dataset.sentrypContactField, input.type === 'checkbox' ? input.checked : input.value.trim(),
      ])
    ));
  }

  const notifyError = error => hub.toast('Tracker could not update', error.message || 'Please try again.', 'error', 5500);
  const trip = id => data.entries.find(entry => Number(entry.id) === Number(id));
  const invalidateRead = () => {
    ++readSequence;
    readController?.abort();
    list.removeAttribute('aria-busy');
  };
  const trackLink = entry => {
    const link = safeLink(entry.tracking_url);
    return link ? `<a class="button button-link small sentryp-track-link" href="${escape(link)}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" aria-label="Track ${escape(entry.title)} in SenTryp"><span>Track</span><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M14 3h7v7m-1-6L10 14m0-10H5a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h13a2 2 0 0 0 2-2v-5"/></svg></a>` : '';
  };
  const sourceLabel = entry => entry.source_sheet ? `Imported: ${entry.source_sheet.trim()}, row ${entry.source_row}` : 'Hub entry';
  const recordedStudentTotal = entry => entry?.boys_count != null && entry?.girls_count != null ? null : entry?.student_count ?? null;

  function drawTracking(record) {
    const line = record.summary.querySelector('[data-sentryp-tracking]');
    const result = record.tracking.result;
    const state = record.tracking.url ? result?.state || 'checking' : 'no_link';
    line.dataset.state = state;
    text(line.querySelector('[data-sentryp-tracking-label]'), trackingLabels[state] || trackingLabels.unavailable);
    const time = line.querySelector('time');
    const value = Date.parse(result?.last_position_at || '');
    time.parentElement.hidden = !Number.isFinite(value);
    if (Number.isFinite(value)) {
      text(line.querySelector('[data-sentryp-position-label]'), state === 'available' ? 'Last position' : 'Last known');
      time.dateTime = result.last_position_at;
      time.title = exactPositionFormat.format(value);
      text(time, (localDate.format(value).slice(0,4) === today().slice(0,4) ? positionFormat : olderPositionFormat).format(value));
    } else {
      time.removeAttribute('datetime');
      time.removeAttribute('title');
      text(time, '');
    }
    const checked = Date.parse(result?.checked_at || '');
    line.title = Number.isFinite(checked) ? `SenTryp checked ${exactPositionFormat.format(checked)}` : '';
  }

  function checkVisibleTracking() {
    if (document.hidden) return;
    for (const record of rows.values()) {
      if (trackingJobs >= 2) return;
      const tracking = record.tracking;
      if (!record.node.isConnected || !tracking?.url || tracking.pending || tracking.next > Date.now()) continue;
      if (trackingObserver) {
        if (!record.nearby) continue;
      } else {
        const {top, bottom} = record.node.getBoundingClientRect();
        if (bottom < 0 || top > window.innerHeight) continue;
      }
      void checkTracking(record, tracking);
    }
  }

  async function checkTracking(record, tracking) {
    tracking.pending = true;
    trackingJobs++;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
      const {data: status} = await hub.api(`/api/sentryp-tracker/${record.id}/tracking-status`, {signal:controller.signal});
      if (status.entry_version !== trip(record.id)?.version) {
        tracking.next = Date.now() + 15000;
        return;
      }
      if (status.state !== 'checking' || !tracking.result) tracking.result = status;
      tracking.next = status.check_again_in > 0 ? Date.now() + Math.max(4, status.check_again_in) * 1000 : Infinity;
    } catch {
      tracking.result = {state:'unavailable', last_position_at:tracking.result?.last_position_at};
      tracking.next = Date.now() + 60000;
    } finally {
      clearTimeout(timeout);
      tracking.pending = false;
      trackingJobs--;
      if (rows.get(record.id) === record && record.tracking === tracking) drawTracking(record);
      checkVisibleTracking();
    }
  }

  function summaryMarkup(entry) {
    const group = entry.school_name && entry.group_name ? `<small>${escape(entry.group_name)}</small>` : '';
    return `<span class="sentryp-party"><strong>${escape(entry.title)}</strong>${group}</span>
      <span class="sentryp-place">${escape(entry.destination || 'Destination not set')}${entry.country ? `<small>${escape(entry.country)}</small>` : ''}
        <span class="sentryp-tracking" data-sentryp-tracking><span class="sentryp-tracking-label" data-sentryp-tracking-label></span>
          <span class="sentryp-position" hidden><span data-sentryp-position-label></span> <time></time></span></span></span>
      <span class="sentryp-date sentryp-date-start"><small class="sentryp-date-label">Start</small>${dateLabel(entry.start_date)}<small>${escape(entry.start_time || 'Time not set')}</small></span>
      <span class="sentryp-date sentryp-date-end"><small class="sentryp-date-label">Return</small>${dateLabel(entry.end_date)}<small>${escape(entry.end_time || 'Time not set')}</small></span>
      <span class="sentryp-state sentryp-state-${escape(entry.state)}">${archived ? 'Deleted' : escape(states[entry.state] || entry.state)}</span>
      <span class="sentryp-actions">${trackLink(entry)}${entry.can_edit && !archived ? `<button type="button" class="sentryp-finish" data-sentryp-finish="${entry.id}" aria-pressed="${entry.finished}" aria-label="${entry.finished ? 'Reopen' : 'Mark finished'}: ${escape(entry.title)}" title="${entry.finished ? 'Reopen trip' : 'Mark finished'}" ${busy.has(entry.id) ? 'disabled' : ''}><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/>${entry.finished ? '<path d="m7.5 12 3 3 6-6"/>' : ''}</svg></button>` : ''}</span><i class="ui-chevron" aria-hidden="true"></i>`;
  }

  function detailMarkup(entry) {
    const fields = pairs => {
      const content = pairs.filter(([,value]) => value !== null && value !== undefined && value !== '')
        .map(([label,value]) => `<div><dt>${escape(label)}</dt><dd>${escape(value)}</dd></div>`).join('');
      return content ? `<dl>${content}</dl>` : '';
    };
    const contacts = (entry.contacts || []).map(contact => {
      const label = [contact.title, contact.name].filter(Boolean).join(' · ') || 'Contact';
      const hours = contact.all_day ? 'All Day' : `${contact.from_time}–${contact.to_time}`;
      return `<li><strong>${escape(label)}</strong>${fields([['Phone',contact.phone],['Email',contact.email],['Out of Hours',contact.out_of_hours ? hours : null]])}</li>`;
    }).join('');
    const team = fields([['Staff',entry.staff_count],['Boys',entry.boys_count],['Girls',entry.girls_count],['Recorded student total',recordedStudentTotal(entry)]])
      + (contacts ? `<ul class="sentryp-contact-details">${contacts}</ul>` : '');
    const travel = fields(Object.entries(data.detail_fields).filter(([key]) => !key.startsWith('school_') && !key.startsWith('location_')).map(([key,label]) => [label,entry.details?.[key]]));
    const emergency = fields(Object.entries(data.detail_fields).filter(([key]) => key.startsWith('school_') || key.startsWith('location_')).map(([key,label]) => [label,entry.details?.[key]]));
    const panels = [['Team and contacts',team],['Travel details',travel],['Emergency information',emergency]]
      .filter(([,content]) => content).map(([title,content]) => `<section><h4>${title}</h4>${content}</section>`).join('');
    const history = (entry.history || []).map(event => `<li><strong>${escape(event.summary)}</strong> · ${escape(event.actor_name)} <time>${escape(event.created_at)}</time></li>`).join('');
    return `<div class="sentryp-detail-inner">
      ${entry.warnings?.length ? `<aside class="sentryp-warnings" aria-label="Source data to check">${entry.warnings.map(warning => `<p>${escape(warning)}</p>`).join('')}</aside>` : ''}
      ${panels ? `<div class="sentryp-detail-grid">${panels}</div>` : '<p class="sentryp-detail-notes">No additional contacts or travel details recorded.</p>'}
      ${entry.notes ? `<p class="sentryp-detail-notes"><strong>Notes</strong><br>${escape(entry.notes)}</p>` : ''}
      <div class="sentryp-detail-foot">${entry.can_edit ? `<button type="button" class="button ghost small" data-sentryp-edit="${entry.id}">Edit trip</button>` : ''}
        ${entry.can_archive ? `<button type="button" class="button ghost small danger-text" data-sentryp-archive="${entry.id}">Delete trip</button>` : ''}
        ${entry.can_restore ? `<button type="button" class="button ghost small" data-sentryp-restore="${entry.id}">Restore trip</button>` : ''}<small>${escape(sourceLabel(entry))} · Times: ${escape(data.timezone)}</small></div>
      ${history ? `<details class="sentryp-history" id="sentryp-history-${entry.id}"><summary>History (${entry.history.length})</summary><div id="sentryp-history-body-${entry.id}"><ol>${history}</ol></div></details>` : ''}
    </div>`;
  }

  function renderDetail(record, entry) {
    dom.html(record.body, detailMarkup(entry));
    const history = record.body.querySelector('.sentryp-history');
    if (history && record.historyNode !== history) {
      record.historyController?.destroy();
      record.historyNode = history;
      record.historyController = hub.createDisclosure(history);
    }
  }

  async function getDetail(id, force = false) {
    const current = trip(id);
    const cached = details.get(id);
    if (!force && cached && cached.version === current?.version) return cached;
    const response = await hub.api(`/api/sentryp-tracker/${id}`);
    const latest = trip(id);
    // A slow detail response must not replace a newer revision already received.
    if (latest && response.entry.version < latest.version) return getDetail(id, true);
    details.set(id, response.entry);
    return response.entry;
  }

  async function expand(record, { reveal = false } = {}) {
    const intent = ++expansionIntent;
    if (record.expanded) { record.controller.setOpen(false); return; }
    record.summary.setAttribute('aria-busy','true');
    try {
      const entry = await getDetail(record.id);
      if (intent !== expansionIntent || !record.node.isConnected || record.node.hidden) return;
      renderDetail(record, entry);
      for (const other of rows.values()) if (other !== record && other.expanded) other.controller.setOpen(false);
      record.controller.setOpen(true);
      if (reveal) record.summary.scrollIntoView({ block:'center', behavior:motion.matches ? 'instant' : 'smooth' });
    } catch (error) { if (intent === expansionIntent) notifyError(error); }
    finally { record.summary.removeAttribute('aria-busy'); }
  }

  function makeRow(entry) {
    const node = document.createElement('details');
    node.id = `sentryp-trip-${entry.id}`;
    node.dataset.sentrypEntry = String(entry.id);
    node.dataset.liveKey = `sentryp:${entry.id}`;
    const summary = document.createElement('summary');
    const body = document.createElement('div');
    body.id = `sentryp-detail-${entry.id}`;
    node.append(summary,body);
    const record = { id:entry.id, node, summary, body, expanded:false, signature:'', tracking:null, nearby:false };
    trackingObserver?.observe(node);
    record.controller = hub.createDisclosure(node, { onChange:open => { record.expanded = open; } });
    // Fetch before opening so the shared height animation has its final content.
    summary.addEventListener('click', event => {
      if (event.target.closest('a,button,input,select,textarea')) return;
      event.preventDefault();
      expand(record);
    }, true);
    return record;
  }

  function render({ arrivals = false } = {}) {
    const allIds = new Set(data.entries.map(entry => entry.id));
    for (const [id,record] of rows) if (!allIds.has(id)) {
      trackingObserver?.unobserve(record.node);
      record.controller.destroy(); record.historyController?.destroy(); rows.delete(id); details.delete(id);
    }
    const query = search.value.trim().toLocaleLowerCase('en-GB');
    const wanted = [];
    const freshNodes = [];
    for (const entry of data.entries) {
      let record = rows.get(entry.id);
      if (!record) { record = makeRow(entry); rows.set(entry.id,record); freshNodes.push(record.node); }
      const signature = JSON.stringify(entry);
      if (record.signature !== signature) {
        const changed = !!record.signature;
        record.signature = signature;
        record.node.className = `sentryp-trip sentryp-trip-${entry.state}`;
        dom.html(record.summary,summaryMarkup(entry));
        const url = safeLink(entry.tracking_url);
        if (record.tracking?.url !== url) record.tracking = {url, result:null, next:0, pending:false};
        drawTracking(record);
        if (changed) animate(record.summary,[{ boxShadow:'inset 0 0 0 2px #168b7a55' },{ boxShadow:'inset 0 0 0 2px transparent' }],350);
        if (record.expanded && details.get(entry.id)?.version !== entry.version) {
          getDetail(entry.id).then(fresh => {
            if (record.expanded && rows.get(entry.id) === record && fresh.version === trip(entry.id)?.version) renderDetail(record,fresh);
          }).catch(notifyError);
        }
      }
      const matches = (filter.value === 'all' || filter.value === entry.state)
        && (!query || [entry.school_name,entry.group_name,entry.destination,entry.country,entry.leader_name].some(value => String(value || '').toLocaleLowerCase('en-GB').includes(query)));
      if (matches) wanted.push(record.node);
      else if (record.expanded) record.controller.setOpen(false,{ animate:false });
    }
    if (!wanted.length) {
      const empty = document.createElement('p');
      empty.className = 'sentryp-empty';
      empty.textContent = data.entries.length ? 'No trips match these filters.' : archived ? 'No deleted trips in this period.' : 'No trips in this period. Choose another month or All dates.';
      wanted.push(empty);
    }
    dom.children(list,wanted);
    if (arrivals) freshNodes.filter(node => node.isConnected).forEach(node => animate(node,[{ opacity:0 },{ opacity:1 }]));
    const count = wanted.filter(node => node.matches('details')).length;
    text(root.querySelector('[data-sentryp-count]'), `${count} of ${data.entries.length} trips${archived ? ' · Deleted entries' : ''} · ${data.timezone}`);
    const stats = root.querySelector('[data-sentryp-stats]');
    hub.updateStatValues(stats,data.stats);
    hub.updateStatFilters(stats,filter.value,'trips');
    monthInput.value = month === 'all' ? '' : month;
    root.querySelector('[data-sentryp-all-dates]').setAttribute('aria-pressed',String(month === 'all'));
    if (archiveFilter) archiveFilter.value = archived ? 'archived' : 'active';
    checkVisibleTracking();
  }

  async function refresh({ requestedMonth = month, requestedArchive = archived, navigate = false, quiet = false } = {}) {
    const sequence = ++readSequence;
    readController?.abort();
    readController = new AbortController();
    if (!quiet) list.setAttribute('aria-busy','true');
    try {
      const response = await hub.api(`/api/sentryp-tracker?${new URLSearchParams({month:requestedMonth,archived:requestedArchive ? '1' : '0'})}`,{ signal:readController.signal });
      if (sequence !== readSequence) return false;
      data = response.data; month = data.month; archived = data.archived;
      render({ arrivals:true });
      if (navigate) {
        const url = new URL(location.href);
        url.searchParams.set('month',month);
        if (archived) url.searchParams.set('archived','1'); else url.searchParams.delete('archived');
        history.replaceState(null,'',url);
      }
      return true;
    } catch (error) {
      if (sequence !== readSequence || error.name === 'AbortError') return false;
      if (!quiet) notifyError(error);
      monthInput.value = month === 'all' ? '' : month;
      if (archiveFilter) archiveFilter.value = archived ? 'archived' : 'active';
      return false;
    } finally { if (sequence === readSequence) list.removeAttribute('aria-busy'); }
  }

  async function quickAction(id, operation) {
    const entry = trip(id);
    if (!entry || busy.has(id)) return;
    busy.add(id);
    try {
      if (operation === 'archive' && !await hub.confirm({ title:'Delete this trip?', message:'It will leave the active register. A tracker manager can restore it from Deleted entries. Its history will be retained.', confirmLabel:'Delete trip', danger:true })) return;
      invalidateRead();
      rows.get(id)?.summary.querySelectorAll('button').forEach(button => { button.disabled = true; });
      const endpoint = operation === 'finish' ? '' : `/${operation}`;
      const response = await hub.api(`/api/sentryp-tracker/${id}${endpoint}`, { method:'POST',body:{ version:entry.version,...(operation === 'finish' ? {finished:!entry.finished} : {}) } });
      details.set(id,response.entry);
      const index = data.entries.findIndex(item => item.id === id);
      if (index >= 0) data.entries[index] = {...data.entries[index],...response.entry};
      if (operation !== 'finish') animate(rows.get(id).node,[{ opacity:1 },{ opacity:.2 }],150);
      hub.toast(operation === 'finish' ? (response.entry.finished ? 'Trip marked finished' : 'Trip reopened') : operation === 'restore' ? 'Trip restored' : 'Trip deleted');
      await refresh();
    } catch (error) { notifyError(error); await refresh({quiet:true}); }
    finally {
      busy.delete(id);
      const record = rows.get(id);
      if (record) { record.signature = ''; render(); if (record.expanded && details.has(id)) renderDetail(record,details.get(id)); }
    }
  }

  async function openEditor(id = null) {
    if (!editor || editor.open || saving) return;
    const sequence = ++editorSequence;
    try {
      // Reuse the full version shown in the register when it is still current.
      // Saving checks that version again on the server.
      const entry = id ? await getDetail(id) : null;
      if (sequence !== editorSequence) return;
      if (entry && !entry.can_edit) throw new Error('This trip is no longer available to edit.');
      editingId = entry?.id || null; editingVersion = entry?.version || null;
      form.reset();
      for (const field of form.querySelectorAll('[name]')) {
        const value = field.dataset.sentrypExtra ? entry?.details?.[field.dataset.sentrypExtra] : entry?.[field.name];
        if (field.type === 'checkbox') field.checked = !!value;
        else field.value = value ?? (['start_date','end_date'].includes(field.name) ? today() : '');
      }
      if (contactEditor) {
        contactEditor.clear();
        for (const contact of entry?.contacts || []) contactEditor.add(contact);
      }
      const total = recordedStudentTotal(entry);
      const recorded = form.querySelector('[data-sentryp-recorded-students]');
      if (recorded) {
        recorded.hidden = total === null;
        text(recorded, total === null ? '' : `Recorded student total ${total}`);
      }
      editorDisclosures.forEach(disclosure => disclosure.setOpen(false,{animate:false}));
      editor.querySelector('[data-sentryp-error]').hidden = true;
      text(editor.querySelector('[data-sentryp-editor-title]'),entry ? 'Edit trip' : 'New trip');
      text(editor.querySelector('[data-sentryp-source-label]'),entry ? sourceLabel(entry) : 'Staff can edit and delete their own entries.');
      // Refresh the form's suggestions only when opening it, so a live list
      // update can't interrupt a country picker that someone is using.
      const countries = [...new Set(data.entries.map(item => item.country).filter(Boolean))].sort();
      dom.html(form.querySelector('#sentryp-country-options'),countries.map(country => `<option value="${escape(country)}"></option>`).join(''));
      hub.showDialog(editor);
      form.querySelector('.dialog-body').scrollTop = 0;
    } catch (error) { if (sequence === editorSequence) notifyError(error); }
  }

  function showSavedTrip(entry) {
    const previous = trip(entry.id);
    if (previous && previous.version > entry.version) return;
    const inMonth = month === 'all' || (entry.start_date.slice(0, 7) <= month && entry.end_date.slice(0, 7) >= month);
    const inRegister = !archived && !entry.deleted_at && inMonth;
    if (!previous && !inRegister) return;

    const entries = data.entries.filter(item => item.id !== entry.id);
    if (inRegister) {
      const summary = {...entry};
      for (const field of ['details', 'contacts', 'boys_count', 'girls_count', 'notes', 'leader_email', 'leader_phone', 'history']) delete summary[field];
      details.set(entry.id, entry);
      entries.push(summary);
      entries.sort((a, b) => b.start_date.localeCompare(a.start_date)
        || (b.start_time || '').localeCompare(a.start_time || '') || b.id - a.id);
    }
    data.entries = entries;
    const stats = {total: entries.length, in_progress: 0, upcoming: 0, to_close: 0, finished: 0};
    for (const item of entries) stats[item.state]++;
    data.stats = stats;
    render({arrivals: true});
    const record = rows.get(entry.id);
    if (record?.expanded) renderDetail(record, entry);
  }

  form?.addEventListener('invalid', event => {
    editorDisclosures.get(event.target.closest('[data-sentryp-disclosure]'))?.setOpen(true, {animate:false});
  }, true);

  form?.addEventListener('submit',async event => {
    event.preventDefault();
    if (saving || !form.reportValidity()) return;
    const errorBox = editor.querySelector('[data-sentryp-error]');
    const payload = { details:{} };
    if (contactEditor) payload.contacts = contactsPayload();
    for (const field of form.querySelectorAll('[name]')) {
      if (field.dataset.sentrypExtra) payload.details[field.dataset.sentrypExtra] = field.value;
      else payload[field.name] = field.type === 'checkbox' ? field.checked : field.value;
    }
    if (!payload.school_name.trim() && !payload.group_name.trim()) {
      errorBox.hidden = false; text(errorBox,'Enter a school, party or group name.');
      form.elements.school_name.focus(); return;
    }
    const id = editingId;
    if (id) payload.version = editingVersion;
    saving = true; errorBox.hidden = true;
    const save = editor.querySelector('[data-sentryp-save]'); save.disabled = true;
    // Prevent closing an in-flight save and reusing the editor for another trip.
    const closers = [...editor.querySelectorAll('[data-dialog-close]')]; closers.forEach(button => { button.disabled = true; });
    let savedTrip;
    try {
      invalidateRead();
      const response = await hub.api(`/api/sentryp-tracker${id ? `/${id}` : ''}`,{method:'POST',body:payload});
      savedTrip = response.entry;
    } catch (error) {
      errorBox.hidden = false; text(errorBox,error.message);
      errorBox.scrollIntoView({block:'nearest',behavior:motion.matches ? 'instant' : 'smooth'});
      animate(errorBox,[{opacity:.4},{opacity:1}]);
      return;
    } finally { saving = false; save.disabled = false; closers.forEach(button => { button.disabled = false; }); }

    hub.closeDialog(editor);
    showSavedTrip(savedTrip);
    hub.toast(id ? 'Trip updated' : 'Trip added');
    void refresh({quiet: true});
  });
  editor?.addEventListener('cancel',event => { if (saving) event.preventDefault(); });

  function renderCodes() {
    dom.html(codeList,data.codes.map(code => data.can_manage
      ? `<form class="sentryp-code-form" data-live-key="sentryp-code:${escape(code.code)}" data-sentryp-code="${escape(code.code)}" data-version="${code.version}"><strong>${escape(code.code)}</strong><label><span class="sr-only">Description for ${escape(code.code)}</span><input name="description" maxlength="500" value="${escape(code.description)}" required></label><button class="button ghost small" type="submit">Save</button><button class="button ghost small danger-text" type="button" data-sentryp-code-remove aria-label="Remove ${escape(code.code)}">×</button></form>`
      : `<p class="sentryp-code-copy" data-live-key="sentryp-code:${escape(code.code)}"><strong>${escape(code.code)}</strong><span>${escape(code.description)}</span></p>`).join('') || '<p>No abbreviations recorded.</p>');
  }
  async function saveCode(codeForm, remove = false) {
    if (codeBusy || (!remove && !codeForm.reportValidity())) return;
    codeBusy = true;
    const code = codeForm.dataset.sentrypCode || codeForm.elements.code.value.trim().toUpperCase();
    try {
      if (remove && !await hub.confirm({title:`Remove ${code}?`,message:'This removes the abbreviation from the shared reference list. Trip text will not be changed.',confirmLabel:'Remove',danger:true})) return;
      codeForm.querySelectorAll('button').forEach(button => { button.disabled = true; });
      await hub.api('/api/sentryp-tracker/codes',{method:'POST',body:{code,description:codeForm.elements.description.value,version:codeForm.dataset.version || null,remove}});
      if (await refresh()) { if (codeForm === codeNew) codeNew.reset(); renderCodes(); animate(codeList,[{opacity:.5},{opacity:1}]); }
      hub.toast(remove ? 'Abbreviation removed' : 'Abbreviation saved');
    } catch (error) { notifyError(error); }
    finally { codeBusy = false; codeForm.querySelectorAll('button').forEach(button => { button.disabled = false; }); }
  }
  codesDialog.addEventListener('submit',event => { event.preventDefault(); saveCode(event.target); });
  codesDialog.addEventListener('click',event => {
    const remove = event.target.closest('[data-sentryp-code-remove]');
    if (remove) saveCode(remove.closest('form'),true);
  });
  root.addEventListener('click',event => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.matches('[data-sentryp-new]')) openEditor();
    else if (button.matches('[data-sentryp-codes]')) { renderCodes(); hub.showDialog(codesDialog); }
    else if (button.matches('[data-sentryp-edit]')) openEditor(Number(button.dataset.sentrypEdit));
    else if (button.matches('[data-sentryp-finish]')) quickAction(Number(button.dataset.sentrypFinish),'finish');
    else if (button.matches('[data-sentryp-archive]')) quickAction(Number(button.dataset.sentrypArchive),'archive');
    else if (button.matches('[data-sentryp-restore]')) quickAction(Number(button.dataset.sentrypRestore),'restore');
    else if (button.matches('[data-stat-filter]')) { filter.value = filter.value === button.dataset.statFilter ? 'all' : button.dataset.statFilter; render(); }
    else if (button.matches('[data-sentryp-all-dates]')) refresh({requestedMonth:'all',navigate:true});
    else if (button.matches('[data-sentryp-step]')) {
      const date = new Date(`${monthInput.value || today().slice(0,7)}-01T12:00:00Z`);
      date.setUTCMonth(date.getUTCMonth() + Number(button.dataset.sentrypStep));
      refresh({requestedMonth:date.toISOString().slice(0,7),navigate:true});
    }
  });
  search.addEventListener('input',() => render());
  filter.addEventListener('change',() => render());
  monthInput.addEventListener('change',() => { if (monthInput.value) refresh({requestedMonth:monthInput.value,navigate:true}); });
  archiveFilter?.addEventListener('change',() => refresh({requestedArchive:archiveFilter.value === 'archived',navigate:true}));
  root.addEventListener('erc:live-update',() => refresh({quiet:true}));
  const clock = setInterval(() => { if (!document.hidden) refresh({quiet:true}); },60000);
  const trackingClock = setInterval(checkVisibleTracking, 5000);
  window.addEventListener('pagehide',event => {
    readController?.abort();
    if (!event.persisted) { clearInterval(clock); clearInterval(trackingClock); trackingObserver?.disconnect(); }
  });
  document.addEventListener('visibilitychange',() => { if (!document.hidden) { checkVisibleTracking(); refresh({quiet:true}); } });
  render();
  const target = hub.searchTarget?.();
  if (target?.source === 'sentryp_tracker' && rows.has(Number(target.key))) expand(rows.get(Number(target.key)),{reveal:true});
})();

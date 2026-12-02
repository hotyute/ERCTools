(() => {
  'use strict';
  const hub = window.ERCHub;
  const root = document.querySelector('[data-trip-data-root]');
  if (!hub || !root) return;
  let data = JSON.parse(document.querySelector('#trip-data-initial').textContent);
  const $ = selector => root.querySelector(selector);
  const list = $('[data-trip-list]'), search = $('[data-trip-search]');
  const country = $('[data-trip-country]'), type = $('[data-trip-type]'), deleted = $('[data-trip-deleted]');
  const detail = document.querySelector('[data-trip-detail]'), editor = document.querySelector('[data-trip-editor]');
  const form = editor?.querySelector('form');
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const params = new URLSearchParams(location.search);
  let section = params.get('section') || 'all';
  const countryStates = new Map(), countryGroups = new Map(), countryControls = new Map();
  let currentDetail = null, editing = null, saving = false, busy = false, pending = false;
  let readSequence = 0, detailSequence = 0, readController = null, historyControl = null;
  const contactControl = editor ? hub.createDisclosure(editor.querySelector('.trip-data-contact-fields')) : null;
  const collator = new Intl.Collator('en-GB', { sensitivity:'base', numeric:true });
  const fields = { category:'Section', subcategory:'Type', country:'Country', label:'Name / Label', details:'Details', phone:'Phone', email:'Email', website:'Website', address:'Address', notes:'Notes' };
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[char]);
  const animate = node => { if (!motion.matches && node.animate) node.animate([{ opacity:.35, transform:'translateY(5px)' }, { opacity:1, transform:'translateY(0)' }], { duration:200, easing:'ease-out' }); };
  const errorToast = error => hub.toast('Trip Data Could Not Update', error.message || 'Please try again.', 'error', 5500);
  const entryById = id => data.entries.find(entry => entry.id === id);
  const sourceLabel = entry => entry?.source_sheet ? `Workbook: ${entry.source_sheet} · ${entry.source_cell}${entry.source_group ? ` · ${entry.source_group}` : ''}` : 'Added in the Hub';
  const safeLink = value => {
    try { const url = new URL(value); return ['https:','http:'].includes(url.protocol) && !url.username && !url.password ? url.href : ''; }
    catch { return ''; }
  };
  const dateLabel = value => {
    const date = new Date(String(value).replace(' ','T') + 'Z');
    return Number.isNaN(date.getTime()) ? String(value) : new Intl.DateTimeFormat('en-GB', { dateStyle:'medium', timeStyle:'short', timeZone:'Europe/London' }).format(date);
  };

  function options(select, values, first) {
    const selected = select.value;
    select.replaceChildren(new Option(first,''), ...values.map(value => new Option(value,value)));
    if (values.includes(selected)) select.value = selected;
  }

  function populateFilters() {
    options(country, data.countries, 'All Countries');
    const entries = section === 'all' ? data.entries : data.entries.filter(entry => entry.category === section);
    const types = [...new Set(entries.map(entry => entry.subcategory).filter(Boolean))].sort(collator.compare);
    options(type,types,'All Types');
    type.disabled = types.length === 0;
    if (form) {
      editor.querySelector('#trip-data-countries').replaceChildren(...data.countries.map(value => new Option(value)));
      editor.querySelector('#trip-data-types').replaceChildren(...[...new Set(['Airports','Airlines','Ferry Companies','Ferry Ports',...data.entries.map(entry => entry.subcategory).filter(Boolean)])].map(value => new Option(value)));
    }
    $('[data-stat-value-key="entries"]').textContent = data.total;
    $('[data-stat-value-key="countries"]').textContent = data.countries.length;
    $('[data-stat-value-key="sections"]').textContent = Object.values(data.counts).filter(Boolean).length;
    root.querySelectorAll('[data-trip-section-count]').forEach(node => { node.textContent = node.dataset.tripSectionCount === 'all' ? data.total : data.counts[node.dataset.tripSectionCount]; });
  }

  function syncUrl() {
    const url = new URL(location.href);
    for (const [key,value] of Object.entries({ section:section === 'all' ? '' : section, q:search.value, country:country.value, type:type.value, deleted:data.deleted ? '1' : '' })) {
      if (value) url.searchParams.set(key,value); else url.searchParams.delete(key);
    }
    url.searchParams.delete('find');
    history.replaceState(null,'',url);
  }

  function cardMarkup(entry) {
    return `<article class="trip-data-card" data-section="${escape(entry.category)}" data-deleted="${!!entry.deleted_at}" data-trip-card="${entry.id}">
      <div class="trip-data-card-top"><span>${escape(data.categories[entry.category])}${entry.subcategory ? ` · ${escape(entry.subcategory)}` : ''}</span><span>${escape(entry.country || 'Country Not Set')}</span></div>
      <h3><button type="button" data-trip-open="${entry.id}">${escape(entry.label)}</button></h3>
      <p class="trip-data-preview">${escape(entry.details || entry.address || entry.notes || 'Open this entry for contact information.')}</p>
      <div class="trip-data-card-foot"><button type="button" class="button small trip-data-open" data-trip-open="${entry.id}">View Details <span aria-hidden="true">↗</span></button><button type="button" class="button ghost small" data-trip-copy="${entry.id}" aria-label="Copy ${escape(entry.label)}">Copy</button>${data.can_write && !entry.deleted_at ? `<button class="button ghost small" type="button" data-trip-edit="${entry.id}">Edit</button>` : ''}${entry.deleted_at ? '<small>Deleted</small>' : ''}</div>
    </article>`;
  }

  function drawCountry(group) {
    const { entries,body,state } = group;
    body.innerHTML = `<div class="trip-data-grid">${entries.slice(0,state.limit).map(cardMarkup).join('')}</div>${entries.length > state.limit ? `<div class="trip-data-country-more"><small>Showing ${state.limit} of ${entries.length} Entries</small><button class="button ghost small" type="button" data-trip-more>Show More +</button></div>` : ''}`;
  }

  function render({ motion:showMotion = true } = {}) {
    if (!data.categories[section]) section = 'all';
    const query = search.value.trim().toLocaleLowerCase('en-GB').split(/\s+/u).filter(Boolean);
    const filtered = data.entries.filter(entry => {
      if (section !== 'all' && entry.category !== section || country.value && entry.country !== country.value || type.value && entry.subcategory !== type.value) return false;
      const text = [data.categories[entry.category],...Object.keys(fields).map(key => entry[key])].join(' ').toLocaleLowerCase('en-GB');
      return query.every(word => text.includes(word));
    }).sort((a,b) => (a.country ? 0 : 1)-(b.country ? 0 : 1) || collator.compare(a.country || '',b.country || '') || collator.compare(a.label,b.label) || a.id-b.id);
    for (const control of countryControls.values()) control.destroy();
    countryControls.clear(); countryGroups.clear();
    for (const entry of filtered) {
      const key = entry.country || '';
      if (!countryGroups.has(key)) countryGroups.set(key,{ entries:[],state:countryStates.get(key) || { open:false,limit:24 } });
      countryGroups.get(key).entries.push(entry);
    }
    const firstVisit = countryStates.size === 0;
    const forceOpen = query.length > 0 || !!country.value || countryGroups.size === 1;
    const groups = [...countryGroups];
    list.innerHTML = groups.map(([key,group],index) => {
      if (firstVisit && index === 0 || forceOpen) group.state.open = true;
      countryStates.set(key,group.state);
      return `<details class="trip-data-country" data-trip-country-group="${escape(key)}" ${group.state.open ? 'open' : ''}><summary><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3 12h18M5 6.5c4 2 10 2 14 0M5 17.5c4-2 10-2 14 0"/></svg><span class="trip-data-country-heading"><h3>${escape(key || 'Country Not Set')}</h3><small>${group.entries.length} ${group.entries.length === 1 ? 'Entry' : 'Entries'}</small></span><i class="ui-chevron" aria-hidden="true"></i></summary><div id="trip-country-body-${index}"></div></details>`;
    }).join('') || '<p class="trip-data-empty">No Entries Found. Try another section, country or search.</p>';
    for (const node of list.querySelectorAll('[data-trip-country-group]')) {
      const key = node.dataset.tripCountryGroup,group = countryGroups.get(key);
      group.body = node.querySelector(':scope > div');
      if (group.state.open) drawCountry(group);
      countryControls.set(key,hub.createDisclosure(node,{ onChange:open => {
        group.state.open = open;
        if (open && !group.body.childElementCount) drawCountry(group);
      } }));
    }
    $('[data-trip-count]').textContent = `${filtered.length} ${data.deleted ? 'deleted ' : ''}${filtered.length === 1 ? 'entry' : 'entries'}${section !== 'all' ? ` in ${data.categories[section]}` : ''} · ${groups.length} ${groups.length === 1 ? 'Country Group' : 'Country Groups'}`;
    $('[data-trip-expand]').disabled = $('[data-trip-collapse]').disabled = groups.length === 0;
    root.querySelectorAll('[data-trip-section]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.tripSection === section)));
    if (showMotion) animate(list);
    syncUrl();
  }

  function invalidateRead() { ++readSequence; readController?.abort(); }
  async function refresh() {
    if (editor?.open || detail.open || saving || busy) { pending = true; return false; }
    pending = false;
    readController?.abort(); readController = new AbortController();
    const sequence = ++readSequence;
    const wantedDeleted = deleted?.value === '1';
    try {
      const response = await hub.api(`/api/sentryp-trip-data${wantedDeleted ? '?deleted=1' : ''}`, { signal:readController.signal });
      if (sequence !== readSequence) return false;
      if (editor?.open || detail.open || saving || busy) { pending = true; return false; }
      data = response.data;
      populateFilters(); render();
      return true;
    } catch (error) {
      if (sequence === readSequence && error.name !== 'AbortError') { if (deleted) deleted.value = data.deleted ? '1' : '0'; errorToast(error); }
      return false;
    }
  }

  function historyMarkup(events) {
    const names = { imported:'Imported from Workbook', created:'Entry Added', edited:'Entry Edited', deleted:'Entry Deleted', restored:'Entry Restored' };
    return `<details class="trip-data-history"><summary>History (${events.length}${events.length === 50 ? ' Most Recent' : ''}) <i class="ui-chevron" aria-hidden="true"></i></summary><div><ol>${events.map(event => `<li><strong>${escape(names[event.action] || event.action)}</strong><small>${escape(event.actor_name)} · ${escape(dateLabel(event.created_at))}</small>${event.action === 'edited' ? `<dl>${Object.entries(event.changes).map(([key,change]) => `<dt>${escape(fields[key] || key)}</dt><dd><del>${escape(change.before || 'Empty')}</del> → <ins>${escape(change.after || 'Empty')}</ins></dd>`).join('')}</dl>` : ''}</li>`).join('')}</ol></div></details>`;
  }

  async function openDetail(id) {
    if (saving || busy || editor?.open) return;
    const sequence = ++detailSequence;
    try {
      const response = await hub.api(`/api/sentryp-trip-data/${id}`);
      if (sequence !== detailSequence) return;
      currentDetail = response.entry;
      const entry = currentDetail;
      detail.querySelector('#trip-detail-title').textContent = entry.label;
      detail.querySelector('[data-trip-detail-kicker]').textContent = data.categories[entry.category] + (entry.subcategory ? ` · ${entry.subcategory}` : '');
      detail.querySelector('[data-trip-detail-place]').textContent = [entry.country,entry.deleted_at ? 'Deleted Entry' : ''].filter(Boolean).join(' · ');
      const website = safeLink(entry.website);
      const contact = [['Phone',entry.phone],['Email',entry.email],['Website',entry.website],['Address',entry.address],['Notes',entry.notes]].filter(([,value]) => value);
      detail.querySelector('[data-trip-detail-body]').innerHTML = `<p class="trip-data-fulltext">${escape(entry.details || 'No Additional Details Recorded.')}</p>${contact.length ? `<dl class="trip-data-contact-grid">${contact.map(([label,value]) => `<div><dt>${label}</dt><dd>${label === 'Website' && website ? `<a href="${escape(website)}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">${escape(value)} ↗</a>` : escape(value)}</dd></div>`).join('')}</dl>` : ''}${entry.warnings.length ? `<aside class="trip-data-warnings">${entry.warnings.map(escape).join('<br>')}</aside>` : ''}<p class="trip-data-source">${escape(sourceLabel(entry))}</p>${historyMarkup(response.history)}`;
      detail.querySelector('[data-trip-detail-actions]').innerHTML = `<button class="button ghost small" type="button" data-trip-copy="${id}">Copy Details</button>${response.can_write && !entry.deleted_at ? `<button class="button primary small" type="button" data-trip-edit="${id}">Edit</button>` : ''}${response.can_manage ? `<button class="button ghost small ${entry.deleted_at ? '' : 'danger-text'}" type="button" data-trip-operation="${entry.deleted_at ? 'restore' : 'archive'}">${entry.deleted_at ? 'Restore Entry' : 'Delete Entry'}</button>` : ''}`;
      historyControl?.destroy();
      historyControl = hub.createDisclosure(detail.querySelector('.trip-data-history'));
      hub.showDialog(detail);
      const url = new URL(location.href); url.searchParams.set('entry',id); history.replaceState(null,'',url);
    } catch (error) { if (sequence === detailSequence) errorToast(error); }
  }

  async function openEditor(id = null) {
    if (!form || saving || busy) return;
    const sequence = ++detailSequence;
    try {
      let entry = null;
      if (id) entry = (await hub.api(`/api/sentryp-trip-data/${id}`)).entry;
      if (sequence !== detailSequence) return;
      if (entry?.deleted_at) throw new Error('Restore this entry before editing it.');
      editing = entry;
      form.reset();
      for (const key of Object.keys(fields)) form.elements[key].value = entry?.[key] ?? (key === 'category' ? (section === 'all' ? 'hotels' : section) : key === 'country' ? country.value : '');
      editor.querySelector('#trip-editor-title').textContent = entry ? 'Edit Entry' : 'New Entry';
      editor.querySelector('[data-trip-editor-source]').textContent = entry ? sourceLabel(entry) : 'Shared Trip Directory';
      editor.querySelector('[data-trip-error]').hidden = true;
      contactControl.setOpen(['phone','email','website','address','notes'].some(key => !!entry?.[key]), { animate:false });
      if (detail.open) hub.closeDialog(detail);
      hub.showDialog(editor);
    } catch (error) { if (sequence === detailSequence) errorToast(error); }
  }

  async function copyEntry(id) {
    const entry = currentDetail?.id === id ? currentDetail : entryById(id);
    if (!entry) return;
    const text = [entry.label,[entry.country,entry.subcategory].filter(Boolean).join(' · '),entry.details,
      ...['phone','email','website','address','notes'].filter(key => entry[key]).map(key => `${fields[key]}: ${entry[key]}`)].filter(Boolean).join('\n\n');
    try { await navigator.clipboard.writeText(text); hub.toast('Details Copied'); }
    catch { hub.toast('Copy Unavailable','Select and copy the text from View Details.','error'); }
  }

  async function changeState(operation) {
    if (!currentDetail || busy || saving) return;
    const entry = currentDetail;
    busy = true;
    try {
      if (operation === 'archive' && !await hub.confirm({ title:'Delete This Entry?', message:`${entry.label} will leave the active directory. Managers can restore it from Deleted Entries. Its history is retained.`, confirmLabel:'Delete Entry', danger:true })) return;
      invalidateRead();
      detail.querySelectorAll('[data-trip-operation], [data-trip-edit]').forEach(button => { button.disabled = true; });
      await hub.api(`/api/sentryp-trip-data/${entry.id}/${operation}`, { method:'POST', body:{version:entry.version} });
      hub.closeDialog(detail);
      hub.toast(operation === 'restore' ? 'Entry Restored' : 'Entry Deleted');
      pending = true;
    } catch (error) { errorToast(error); }
    finally {
      busy = false;
      detail.querySelectorAll('[data-trip-operation], [data-trip-edit]').forEach(button => { button.disabled = false; });
      if (pending) refresh();
    }
  }

  form?.addEventListener('submit', async event => {
    event.preventDefault();
    if (saving || !form.reportValidity()) return;
    saving = true; invalidateRead();
    const payload = Object.fromEntries(Object.keys(fields).map(key => [key,form.elements[key].value]));
    if (editing) payload.version = editing.version;
    const errorBox = editor.querySelector('[data-trip-error]');
    errorBox.hidden = true;
    form.querySelectorAll('button').forEach(button => { button.disabled = true; });
    try {
      await hub.api(`/api/sentryp-trip-data${editing ? `/${editing.id}` : ''}`, { method:'POST', body:payload });
      hub.closeDialog(editor);
      hub.toast(editing ? 'Entry Updated' : 'Entry Added');
      pending = true;
    } catch (error) {
      errorBox.textContent = error.message || 'The entry could not be saved.';
      errorBox.hidden = false; errorBox.scrollIntoView({block:'nearest'});
    } finally {
      saving = false;
      form.querySelectorAll('button').forEach(button => { button.disabled = false; });
      if (pending) refresh();
    }
  });
  editor?.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
  // Also catch shared backdrop/close controls while a save is in flight.
  editor?.addEventListener('click', event => { if (saving && (event.target === editor || event.target.closest('[data-dialog-close]'))) { event.preventDefault(); event.stopImmediatePropagation(); } }, true);

  function handleActions(event) {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.hasAttribute('data-trip-open')) openDetail(Number(button.dataset.tripOpen));
    else if (button.hasAttribute('data-trip-edit')) openEditor(Number(button.dataset.tripEdit));
    else if (button.hasAttribute('data-trip-copy')) copyEntry(Number(button.dataset.tripCopy));
    else if (button.hasAttribute('data-trip-operation')) changeState(button.dataset.tripOperation);
    else if (button.hasAttribute('data-trip-new')) openEditor();
    else if (button.hasAttribute('data-trip-section')) { section = button.dataset.tripSection; type.value = ''; populateFilters(); render(); }
    else if (button.hasAttribute('data-trip-expand') || button.hasAttribute('data-trip-collapse')) {
      for (const control of countryControls.values()) control.setOpen(button.hasAttribute('data-trip-expand'));
    }
    else if (button.hasAttribute('data-trip-more')) {
      const group = countryGroups.get(button.closest('[data-trip-country-group]').dataset.tripCountryGroup);
      const previous = group.state.limit;
      group.state.limit += 24; drawCountry(group); animate(group.body);
      if (event.detail === 0) (group.body.querySelector('[data-trip-more]') || group.body.querySelectorAll('[data-trip-card]')[previous]?.querySelector('[data-trip-open]'))?.focus();
    }
    else if (button.hasAttribute('data-trip-reset')) { section = 'all'; countryStates.clear(); search.value = ''; country.value = ''; type.value = ''; populateFilters(); render(); }
  }
  root.addEventListener('click', handleActions); detail.addEventListener('click',handleActions);
  search.addEventListener('input', () => render({motion:false}));
  for (const select of [country,type]) select.addEventListener('change', () => render());
  deleted?.addEventListener('change', refresh);
  root.addEventListener('erc:live-update', refresh);
  for (const dialog of [editor,detail].filter(Boolean)) dialog.addEventListener('close', () => {
    if (dialog === detail) { ++detailSequence; const url = new URL(location.href); url.searchParams.delete('entry'); history.replaceState(null,'',url); }
    window.setTimeout(() => { if (pending) refresh(); },0);
  });
  search.value = params.get('q') || params.get('find') || '';
  populateFilters(); country.value = data.countries.includes(params.get('country')) ? params.get('country') : '';
  if ([...type.options].some(option => option.value === params.get('type'))) type.value = params.get('type');
  render({motion:false});
  const targetId = Number(params.get('entry'));
  if (Number.isSafeInteger(targetId) && targetId > 0) openDetail(targetId);
})();

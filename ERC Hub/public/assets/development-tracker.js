(() => {
  'use strict';
  const hub = window.ERCHub;
  const root = document.querySelector('[data-development-tracker]');
  if (!hub || !root) return;
  let data = JSON.parse(document.querySelector('#development-tracker-data').textContent);
  const ui = name => root.querySelector(`[data-dev-${name}]`);
  const editor = document.querySelector('[data-dev-editor]');
  const form = editor?.querySelector('form');
  const field = name => form?.elements.namedItem(name);
  const dom = hub.createDOMUpdater();
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
  const kindIcons = { bug: 'bug-beetle', tweak: 'sliders-horizontal', fix: 'wrench', feature: 'sparkle' };
  const icon = name => hub.icon(name, 'dev-icon').outerHTML;
  const label = (group, value) => data[group]?.[value] || value;
  const stamp = value => value ? new Date(`${String(value).replace(' ', 'T')}Z`).toLocaleString('en-GB', {day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}) : '';
  const date = value => value ? new Date(`${value}T12:00:00`).toLocaleDateString('en-GB', {day:'numeric',month:'short',year:'numeric'}) : 'Not Set';
  const status = entry => `<span class="dev-status dev-status-${esc(entry.status)}">${esc(label('statuses', entry.status))}</span>`;
  const priority = entry => `<span class="dev-priority dev-priority-${esc(entry.priority)}">${esc(label('priorities', entry.priority))}</span>`;
  let current = null, selectedId = 0, editing = null, editBaseline = '', saving = false;
  let listSequence = 0, detailSequence = 0, searchTimer = null, livePending = false;
  let activityItems = [], activityBefore = 0, activityHasMore = false;
  let filters = {...data.filters};
  let commentEntry = 0;
  const commentForm = ui('comment-form');
  const historyPanel = ui('history');
  const expandedHistories = new Set();
  const empty = (title, copy, art = false) => `<div class="dev-empty">${art ? '<div class="dev-empty-art" aria-hidden="true"><span></span><span></span><span></span></div>' : ''}<h2>${esc(title)}</h2><p>${esc(copy)}</p></div>`;

  function patch(node, markup) {
    const fresh = node.cloneNode(false);
    fresh.innerHTML = markup;
    dom.patch(node, fresh);
  }

  function animate(node, frames = [{opacity:.45},{opacity:1}]) {
    if (!node || reduced.matches || !node.animate) return;
    node.animate(frames, {duration:180,easing:'ease-out'});
  }

  function setError(node, error) {
    if (!node) return;
    node.hidden = !error;
    node.textContent = error?.message || error || '';
  }

  function syncFilters() {
    root.querySelectorAll('[data-dev-scope]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.devScope === filters.scope)));
    root.querySelectorAll('[data-dev-filter]').forEach(control => {
      const value = String(filters[control.dataset.devFilter] || '');
      if (control.value !== value) control.value = value;
    });
  }

  function renderList() {
    hub.updateStatValues(ui('workspace').previousElementSibling, data.stats);
    ui('result-count').textContent = `${data.total} ${data.total === 1 ? 'Request' : 'Requests'}`;
    patch(ui('list'), data.entries.length ? data.entries.map(entry => `<div role="listitem" data-key="entry-${entry.id}"><button type="button" class="dev-card" data-dev-open="${entry.id}" aria-current="${entry.id === selectedId}" aria-label="Open Request ${entry.id}: ${esc(entry.title)}">
      <span class="dev-card-top"><span class="dev-entry-id">#${entry.id}</span><span class="dev-type">${icon(kindIcons[entry.kind] || 'kanban')}${esc(label('kinds',entry.kind))}</span>${priority(entry)}</span>
      <strong class="dev-card-title">${esc(entry.title)}</strong><span class="dev-card-meta"><span>${esc(label('products',entry.product))}</span>${status(entry)}</span>
      <span class="dev-card-bottom">${entry.checklist_total ? `<span class="dev-mini-progress" aria-hidden="true"><span style="width:${Math.round(entry.checklist_done/entry.checklist_total*100)}%"></span></span><span>${entry.checklist_done}/${entry.checklist_total} Tasks</span>` : `<span>${esc(entry.requester_name)}</span>`}${entry.comment_count ? `<span>· ${entry.comment_count} ${entry.comment_count === 1 ? 'Comment' : 'Comments'}</span>` : ''}</span>
    </button></div>`).join('') : empty('No Requests Here', filters.q ? 'Try a different search or reset the filters.' : 'New requests will appear here. Use New Request to raise some work.'));
    patch(ui('pagination'), `<button type="button" data-dev-page="${data.page-1}" ${data.page <= 1 ? 'disabled' : ''} aria-label="Previous Page">←</button><span>Page ${data.page} of ${data.pages}</span><button type="button" data-dev-page="${data.page+1}" ${data.page >= data.pages ? 'disabled' : ''} aria-label="Next Page">→</button>`);
    syncFilters();
  }

  function renderDetail({arrival = false} = {}) {
    const content = ui('detail-content');
    if (!current) {
      patch(content, empty('A Clear View of the Work', 'Choose a request on the left to see the details, tick off tasks and follow its progress.', true));
      ui('discussion').hidden = true;
      return;
    }
    const e = current;
    const archived = Boolean(e.archived_at);
    const completed = e.status === 'done';
    const stages = ['new','planned','in_progress','ready','done'];
    const stageIndex = stages.indexOf(e.status);
    const remaining = e.checklist_total - e.checklist_done;
    const progress = e.checklist_total ? Math.round(e.checklist_done/e.checklist_total*100) : 0;
    const overdue = e.target_date && e.target_date < new Date().toLocaleDateString('en-CA') && !completed && e.status !== 'not_planned';
    patch(content, `${archived ? '<div class="dev-archive-banner">Archived Request · Restore it to make changes.</div>' : ''}
      <header class="dev-detail-header" data-key="detail-header-${e.id}"><div class="dev-detail-top"><span class="dev-entry-id">#${e.id}</span><span class="dev-type">${icon(kindIcons[e.kind] || 'kanban')}${esc(label('kinds',e.kind))}</span><span class="dev-product">${esc(label('products',e.product))}</span>${priority(e)}</div>
        <h2 tabindex="-1" data-dev-detail-title>${esc(e.title)}</h2><div class="dev-detail-credit">Raised by <strong>${esc(e.requester_name)}</strong> · ${esc(stamp(e.created_at))}${e.affected_area ? `<br>Area: <strong>${esc(e.affected_area)}</strong>` : ''}</div>
        <div class="dev-detail-actions">${data.can_manage && !archived ? `<button type="button" class="button dev-complete" data-dev-action="status" data-status="${completed ? 'in_progress' : 'done'}">${icon(completed ? 'arrow-right' : 'check')}${completed ? 'Reopen Request' : 'Mark Done'}</button>` : ''}
          ${e.can_edit ? '<button type="button" class="button ghost" data-dev-edit>Edit Request</button>' : ''}<button type="button" class="button ghost" data-dev-copy-link>Copy Link</button>
          ${data.can_manage ? `<button type="button" class="dev-archive-action" data-dev-action="${archived ? 'restore' : 'archive'}">${archived ? 'Restore Request' : 'Archive'}</button>` : ''}</div>
        ${completed && remaining > 0 ? `<p class="dev-remaining">Marked Done with ${remaining} Checklist ${remaining === 1 ? 'Item' : 'Items'} Still Open</p>` : ''}
      </header>
      <section class="dev-stage-panel" aria-label="Request Progress"><div class="dev-stage-head"><strong>Request Progress</strong>${data.can_manage && !archived ? `<select class="dev-status-select dev-status-${esc(e.status)}" data-dev-status aria-label="Change Request Status">${Object.entries(data.statuses).map(([value,text]) => `<option value="${esc(value)}" ${value === e.status ? 'selected' : ''}>${esc(text)}</option>`).join('')}</select>` : status(e)}</div>${e.status === 'not_planned' ? '<p class="dev-copy">This request is not planned. Its details and discussion are kept for reference.</p>' : `<ol class="dev-stages">${stages.map((stage,i) => `<li class="${i < stageIndex ? 'dev-stage-passed' : i === stageIndex ? 'dev-stage-current' : ''}" ${i === stageIndex ? 'aria-current="step"' : ''}><span class="dev-stage-dot" aria-hidden="true">${i < stageIndex ? '✓' : i+1}</span><span>${esc(label('statuses',stage))}</span></li>`).join('')}</ol>`}</section>
      <div class="dev-planning"><div><small>Assigned To</small><strong>${esc(e.assignee_name)}</strong></div><div class="${overdue ? 'dev-overdue' : ''}"><small>Target Date ${overdue ? '· Overdue' : ''}</small><strong>${esc(date(e.target_date))}</strong></div></div>
      <div class="dev-details-grid"><section class="dev-copy-section"><h3>The Request</h3><p class="dev-copy">${esc(e.description)}</p>${e.reference_url ? `<p><a class="dev-reference" href="${esc(e.reference_url.startsWith('/') ? hub.url(e.reference_url) : e.reference_url)}" target="_blank" rel="noopener noreferrer">Open Reference ↗</a></p>` : ''}</section>
      <div>${e.expected_result ? `<section class="dev-copy-section dev-expected"><h3>What Good Looks Like</h3><p class="dev-copy">${esc(e.expected_result)}</p></section>` : ''}${e.reproduce_steps ? `<section class="dev-copy-section"><h3>Steps to Reproduce</h3><p class="dev-copy">${esc(e.reproduce_steps)}</p></section>` : ''}</div></div>
      <section class="dev-checklist" aria-label="Request Checklist"><div class="dev-section-heading"><div><h3>Checklist</h3><small>${e.checklist_total ? `${e.checklist_done} of ${e.checklist_total} Complete` : 'No Tasks Added Yet'}</small></div><div class="dev-progress-ring" style="--dev-progress:${progress}%" aria-label="${progress}% of Checklist Complete"><span>${progress}%</span></div></div>
        <div>${e.checklist.length ? e.checklist.map(item => `<label class="dev-checklist-item ${item.done ? 'is-done' : ''}" data-key="task-${esc(item.id)}"><input type="checkbox" data-dev-tick="${esc(item.id)}" ${item.done ? 'checked' : ''} ${data.can_manage && !archived ? '' : 'disabled'}><span>${esc(item.text)}</span></label>`).join('') : '<p class="dev-checklist-empty">Add checklist items in Edit Request to split the work into smaller pieces.</p>'}</div></section>
      ${e.completed_at ? `<div class="dev-detail-credit">Completed ${esc(stamp(e.completed_at))}</div>` : ''}`);
    ui('discussion').hidden = false;
    if (commentForm) commentForm.hidden = archived;
    renderActivity();
    if (arrival) animate(content);
  }

  const changeNames = {title:'Title',product:'Product',kind:'Type',priority:'Priority',status:'Status',affected_area:'Affected Area',description:'Description',expected_result:'Expected Result',reproduce_steps:'Steps to Reproduce',reference_url:'Reference Link',checklist_json:'Checklist',assigned_to_user_id:'Assigned To',target_date:'Target Date'};
  function changeValue(key, value) {
    const group = {product:'products',kind:'kinds',priority:'priorities',status:'statuses'}[key];
    if (group) return label(group,value);
    if (key === 'assigned_to_user_id') return data.managers.find(person => person.id === Number(value))?.name || (Number(value) ? `Account #${value}` : 'Unassigned');
    if (key === 'checklist_json') {
      try { return JSON.parse(value).map(item => `${item.done ? '☑' : '☐'} ${item.text}`).join('\n') || 'No Items'; } catch { return 'Checklist Updated'; }
    }
    return value || 'Not Set';
  }

  function renderActivity() {
    patch(ui('activity'), activityItems.map(item => `<article class="dev-activity-item ${item.kind === 'comment' ? 'dev-activity-comment' : ''}" data-key="activity-${item.id}"><div class="dev-activity-credit"><strong>${esc(item.actor_name)}</strong><time>${esc(stamp(item.created_at))}</time></div><p>${esc(item.body)}</p>${Object.keys(item.changes).length ? `<details><summary>View Changes · ${Object.keys(item.changes).map(key => esc(changeNames[key] || key)).join(', ')}</summary>${Object.entries(item.changes).map(([key,change]) => `<div class="dev-change-value"><strong>${esc(changeNames[key] || key)}</strong><br>Before: ${esc(changeValue(key,change.from))}<br>After: ${esc(changeValue(key,change.to))}</div>`).join('')}</details>` : ''}</article>`).join(''));
    ui('more').hidden = !activityHasMore;
    const count = activityItems.length;
    const counter = ui('history-count');
    if (counter) counter.textContent = `${count}${activityHasMore ? '+' : ''} ${count === 1 && !activityHasMore ? 'Entry' : 'Entries'}`;
  }

  function setHistoryOpen(open) {
    if (!historyPanel || !current) return;
    if (open) expandedHistories.add(current.id);
    else expandedHistories.delete(current.id);
    if (historyPanel.open !== open) historyPanel.open = open;
  }

  historyPanel?.addEventListener('toggle', () => {
    setHistoryOpen(historyPanel.open);
    if (historyPanel.open) animate(ui('history-body'), [{opacity:0,transform:'translateY(-4px)'},{opacity:1,transform:'translateY(0)'}]);
  });

  async function refresh({quiet = false} = {}) {
    const token = ++listSequence;
    if (!quiet) root.setAttribute('aria-busy','true');
    try {
      const response = await hub.api(`/api/development-tracker?${new URLSearchParams(filters)}`);
      if (token !== listSequence) return;
      data = response.data;
      filters = {...data.filters};
      renderList();
    } catch (error) {
      if (token !== listSequence) return;
      if (!quiet) hub.toast('Could Not Load Requests', error.message, 'error');
    } finally { if (token === listSequence) root.removeAttribute('aria-busy'); }
  }

  function acceptEntry(entry, {arrival = false, resetActivity = false} = {}) {
    const changedEntry = current?.id !== entry.id;
    current = entry;
    selectedId = entry.id;
    if (changedEntry) setHistoryOpen(expandedHistories.has(entry.id));
    if (resetActivity || changedEntry) activityItems = [];
    const oldItems = new Map(activityItems.map(item => [item.id,item]));
    entry.activity.items.forEach(item => oldItems.set(item.id,item));
    activityItems = [...oldItems.values()].sort((a,b) => b.id-a.id);
    if (resetActivity || changedEntry || !activityBefore) {
      activityBefore = entry.activity.before;
      activityHasMore = entry.activity.has_more;
    }
    if (commentEntry !== entry.id && commentForm) {
      commentForm.reset();
      setError(commentForm.querySelector('[role=alert]'), null);
      commentEntry = entry.id;
    }
    ui('workspace').classList.add('has-selection');
    renderList();
    renderDetail({arrival});
  }

  async function canLeaveComment() {
    if (!commentForm?.elements.body.value.trim()) return true;
    return hub.confirm({title:'Leave This Comment?',message:'Your comment has not been posted. Switching requests will discard this draft.',confirmLabel:'Discard Draft',danger:true});
  }

  function setUrl(id) {
    const next = new URL(location.href);
    if (id) next.searchParams.set('entry',String(id)); else next.searchParams.delete('entry');
    history.replaceState(null,'',next);
  }

  async function select(id, {quiet = false, skipPrompt = false} = {}) {
    if (!quiet && id !== selectedId && !skipPrompt && !await canLeaveComment()) return;
    const token = ++detailSequence;
    try {
      const response = await hub.api(`/api/development-tracker/${id}`);
      if (token !== detailSequence) return;
      acceptEntry(response.entry,{arrival:!quiet});
      if (!quiet) {
        setUrl(id);
        if (window.innerWidth <= 850) ui('detail-content').querySelector('h2')?.focus({preventScroll:true});
      }
    } catch (error) {
      if (token !== detailSequence) return;
      if (!quiet) {
        ui('workspace').classList.add('has-selection');
        patch(ui('detail-content'), `<div class="dev-error-panel">${esc(error.message)}<button type="button" class="button ghost" data-dev-retry="${id}">Try Again</button></div>`);
        ui('discussion').hidden = true;
      }
    }
  }

  async function mutate(action, body = {}, button = null) {
    if (saving || !current) return;
    const entry = current;
    if (action === 'archive' && !await hub.confirm({title:'Archive This Request?',message:'It will leave the active queue. Managers can restore it from the Archive filter, with its history intact.',confirmLabel:'Archive Request'})) return;
    if (action === 'status' && body.status === 'done' && entry.checklist_done < entry.checklist_total
        && !await hub.confirm({title:'Finish with Open Checklist Items?',message:`${entry.checklist_total-entry.checklist_done} checklist items are not ticked. You can still mark the request Done, or cancel and finish the checklist first.`,confirmLabel:'Mark Done'})) return;
    saving = true;
    ++detailSequence;
    if (button) button.disabled = true;
    try {
      const response = await hub.api(`/api/development-tracker/${entry.id}/${action}`, {method:'POST',body:{version:entry.version,...body}});
      if (selectedId === entry.id) acceptEntry(response.entry);
      await refresh({quiet:true});
      if (action !== 'tick') hub.toast(action === 'status' ? label('statuses',body.status) : action === 'archive' ? 'Request Archived' : 'Request Restored',`#${entry.id} · ${entry.title}`);
      if (action === 'tick') animate(root.querySelector(`[data-key="task-${CSS.escape(body.item_id)}"]`),[{backgroundColor:'#d9f1e8'},{backgroundColor:'transparent'}]);
    } catch (error) {
      hub.toast('Could Not Update Request',error.message,'error',6000);
      if (current?.id === entry.id) renderDetail();
    } finally {
      saving = false;
      if (button?.isConnected) button.disabled = false;
      flushLive();
    }
  }

  let lineEditor = null;
  if (form) {
    lineEditor = hub.createLineEditor({container:form.querySelector('[data-dev-checklist-editor]'),selector:'[data-dev-item-row]',addButton:form.querySelector('[data-dev-add-item]'),removeSelector:'[data-dev-item-remove]',focusSelector:'[data-dev-item-text]',max:40,createRow:item => {
      const row = document.createElement('div');
      row.className = 'dev-checklist-edit-row';
      row.dataset.devItemRow = '';
      row.dataset.itemId = item.id || '';
      row.innerHTML = `${data.can_manage ? '<input type="checkbox" data-dev-item-done aria-label="Item Complete">' : '<span class="dev-item-dot" aria-hidden="true"></span>'}<input type="text" maxlength="300" data-dev-item-text placeholder="What needs doing?" aria-label="Checklist Item" required><button type="button" data-dev-item-remove aria-label="Remove Checklist Item">×</button>`;
      row.querySelector('[data-dev-item-text]').value = item.text || '';
      if (data.can_manage) row.querySelector('[data-dev-item-done]').checked = Boolean(item.done);
      return row;
    }});
  }

  function editorInput() {
    const input = Object.fromEntries(new FormData(form));
    if (editing) input.version = editing.version;
    input.checklist = lineEditor.rows().map(row => ({id:row.dataset.itemId,text:row.querySelector('[data-dev-item-text]').value,done:Boolean(row.querySelector('[data-dev-item-done]')?.checked)}));
    return input;
  }

  function openEditor(entry = null) {
    if (!form || saving) return;
    editing = entry ? structuredClone(entry) : null;
    form.reset();
    setError(form.querySelector('[data-dev-error]'),null);
    for (const key of ['title','product','kind','priority','affected_area','description','expected_result','reproduce_steps','reference_url','status','assigned_to_user_id','target_date']) {
      const control = field(key);
      if (control && entry) control.value = entry[key] || '';
    }
    if (!entry) field('priority').value = 'normal';
    lineEditor.clear();
    (entry?.checklist || []).forEach(item => lineEditor.add(item));
    document.querySelector('#dev-editor-title').textContent = entry ? `Edit Request #${entry.id}` : 'New Request';
    form.querySelector('[data-dev-save]').textContent = entry ? 'Save Changes' : 'Create Request';
    form.querySelector('[data-dev-editor-caption]').textContent = entry ? `#${entry.id} · Version ${entry.version}` : 'Shared with Tracker Users';
    editBaseline = JSON.stringify(editorInput());
    hub.showDialog(editor);
    field('title').focus({preventScroll:true});
  }

  async function closeEditor() {
    if (saving) return;
    if (JSON.stringify(editorInput()) !== editBaseline && !await hub.confirm({title:'Discard Request Changes?',message:'Your changes have not been saved.',confirmLabel:'Discard Changes',danger:true})) return;
    hub.closeDialog(editor);
    flushLive();
  }

  editor?.querySelectorAll('[data-dev-close]').forEach(button => button.addEventListener('click',closeEditor));
  editor?.addEventListener('cancel',event => {event.preventDefault();closeEditor();});
  form?.addEventListener('submit',async event => {
    event.preventDefault();
    if (saving) return;
    if (!form.reportValidity()) return;
    const entryId = editing?.id;
    const input = editorInput();
    saving = true;
    ++detailSequence;
    const button = form.querySelector('[data-dev-save]');
    button.disabled = true;
    setError(form.querySelector('[data-dev-error]'),null);
    try {
      const response = await hub.api(`/api/development-tracker${entryId ? `/${entryId}` : ''}`,{method:'POST',body:input});
      hub.closeDialog(editor);
      acceptEntry(response.entry,{arrival:true});
      setUrl(response.entry.id);
      await refresh({quiet:true});
      hub.toast(entryId ? 'Request Updated' : 'Request Created',`#${response.entry.id} · ${response.entry.title}`);
    } catch (error) {
      setError(form.querySelector('[data-dev-error]'),error);
      form.querySelector('[data-dev-error]').scrollIntoView({block:'nearest'});
    } finally {saving=false;button.disabled=false;flushLive();}
  });

  commentForm?.addEventListener('submit',async event => {
    event.preventDefault();
    if (saving || !current || !commentForm.reportValidity()) return;
    const entryId = current.id;
    const body = commentForm.elements.body.value.trim();
    if (!body) return;
    saving = true;
    ++detailSequence;
    const button = commentForm.querySelector('[type=submit]');
    button.disabled = true;
    setError(commentForm.querySelector('[role=alert]'),null);
    try {
      const response = await hub.api(`/api/development-tracker/${entryId}/comment`,{method:'POST',body:{body}});
      if (selectedId === entryId) {commentForm.reset();acceptEntry(response.entry);setHistoryOpen(true);}
      await refresh({quiet:true});
      hub.toast('Comment Posted');
    } catch (error) {setError(commentForm.querySelector('[role=alert]'),error);}
    finally {saving=false;button.disabled=false;flushLive();}
  });

  root.addEventListener('click',async event => {
    const button = event.target.closest('button');
    if (!button || !root.contains(button)) return;
    if (button.hasAttribute('data-dev-new')) openEditor();
    if (button.hasAttribute('data-dev-edit')) openEditor(current);
    if (button.hasAttribute('data-dev-open')) select(Number(button.dataset.devOpen));
    if (button.hasAttribute('data-dev-retry')) select(Number(button.dataset.devRetry),{skipPrompt:true});
    if (button.hasAttribute('data-dev-back')) {ui('workspace').classList.remove('has-selection');ui('list').focus({preventScroll:true});}
    if (button.hasAttribute('data-dev-scope')) {filters.scope=button.dataset.devScope;filters.page=1;syncFilters();refresh();}
    if (button.hasAttribute('data-dev-page')) {filters.page=Number(button.dataset.devPage);await refresh();ui('list').scrollTop=0;}
    if (button.hasAttribute('data-dev-reset')) {filters={q:'',scope:'active',status:'',product:'',kind:'',priority:'',page:1};syncFilters();refresh();}
    if (button.hasAttribute('data-dev-filter-toggle')) {
      const panel = root.querySelector('#dev-extra-filters');
      panel.hidden = !panel.hidden;
      button.setAttribute('aria-expanded',String(!panel.hidden));
      if (!panel.hidden) animate(panel,[{opacity:0,transform:'translateY(-5px)'},{opacity:1,transform:'translateY(0)'}]);
    }
    if (button.hasAttribute('data-dev-action')) mutate(button.dataset.devAction,button.dataset.status ? {status:button.dataset.status} : {},button);
    if (button.hasAttribute('data-dev-copy-link') && current) {
      try {await navigator.clipboard.writeText(new URL(hub.url(`/tools/development-tracker?entry=${current.id}`),location.origin).href);hub.toast('Request Link Copied');}
      catch {hub.toast('Copy the Address Bar Link','Your browser did not allow clipboard access.','error');}
    }
    if (button.hasAttribute('data-dev-more') && current && !saving) {
      const entryId = current.id;
      button.disabled = true;
      try {
        const response = await hub.api(`/api/development-tracker/${entryId}/activity?before=${activityBefore}`);
        if (current?.id !== entryId) return;
        const items = new Map([...activityItems,...response.activity.items].map(item => [item.id,item]));
        activityItems = [...items.values()].sort((a,b) => b.id-a.id);
        activityBefore = response.activity.before;
        activityHasMore = response.activity.has_more;
        renderActivity();
      } catch (error) {hub.toast('Could Not Load Activity',error.message,'error');}
      finally {button.disabled=false;}
    }
  });

  root.addEventListener('change',event => {
    const control = event.target;
    if (control.matches('[data-dev-filter]')) {filters[control.dataset.devFilter]=control.value;filters.page=1;refresh();}
    if (control.matches('[data-dev-tick]')) {
      if (saving) {control.checked=!control.checked;return;}
      mutate('tick',{item_id:control.dataset.devTick,done:control.checked},control);
    }
    if (control.matches('[data-dev-status]')) {
      if (saving) {control.value=current.status;return;}
      const next = control.value;
      control.value=current.status;
      mutate('status',{status:next},control);
    }
  });
  root.querySelector('[data-dev-filter="q"]').addEventListener('input',event => {
    clearTimeout(searchTimer);
    filters.q=event.target.value;
    filters.page=1;
    searchTimer=setTimeout(() => refresh(),220);
  });

  function flushLive() {
    if (!livePending || saving || editor?.open) return;
    livePending=false;
    refresh({quiet:true});
    if (selectedId) select(selectedId,{quiet:true,skipPrompt:true});
  }
  root.addEventListener('erc:live-update',() => {livePending=true;flushLive();});
  window.addEventListener('beforeunload',event => {
    if (commentForm?.elements.body.value.trim() || (editor?.open && JSON.stringify(editorInput()) !== editBaseline)) {event.preventDefault();event.returnValue='';}
  });
  renderList();
  renderDetail();
  const initialId = Number(new URL(location.href).searchParams.get('entry'));
  if (Number.isSafeInteger(initialId) && initialId > 0) select(initialId,{skipPrompt:true});
})();

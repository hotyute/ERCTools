(() => {
  'use strict';
  const root=document.querySelector('[data-employee-shifts]'),hub=window.ERCHub;if(!root||!hub)return;
  const $=selector=>root.querySelector(selector),escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let state=JSON.parse(document.querySelector('[data-admin-state]').content.textContent).employee_shifts;
  const drafts=new Map(),previews=new Map(),base='/api/admin/employee-shifts',dialog=$('[data-employee-shift-dialog]'),status=$('[data-employee-shift-status]');
  const defaultsForm = $('[data-employee-shift-defaults]');
  const defaultsSave = defaultsForm.querySelector('[type="submit"]');
  const defaultsStatus = $('[data-employee-shift-defaults-status]');
  const refresh = $('[data-employee-shift-refresh]');
  let savedDefaults = state.working_hours_defaults;
  const blocksForm = $('[data-employee-shift-blocks]');
  const blocksSave = blocksForm.querySelector('[type="submit"]');
  const blocksStatus = $('[data-employee-shift-block-status]');
  const blockInputs = [...blocksForm.querySelectorAll('input')];
  let savedBlocks = state.shift_block_lengths;

  function blockLengths() {
    return Object.fromEntries(blockInputs.map(input => [input.name, input.valueAsNumber]));
  }

  function updateBlocksSave() {
    const values = blockLengths();
    blocksSave.disabled = refresh.disabled || !blocksForm.checkValidity()
      || Object.keys(savedBlocks).every(key => values[key] === savedBlocks[key]);
  }

  function renderBlocks(lengths, pending = {}) {
    savedBlocks = lengths;
    for (const input of blockInputs) input.value = pending[input.name] ?? lengths[input.name];
  }

  blocksForm.addEventListener('input', () => {
    blocksStatus.textContent = '';
    updateBlocksSave();
  });
  blocksForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (blocksSave.disabled) return;
    const values = blockLengths();
    refresh.disabled = true;
    updateDefaultsSave();
    updateBlocksSave();
    blocksForm.setAttribute('aria-busy', 'true');
    blockInputs.forEach(input => { input.disabled = true; });
    try {
      const response = await hub.api(base + '/shift-blocks', { method: 'POST', body: values });
      renderBlocks(response.data);
      blocksStatus.classList.remove('error-text');
      blocksStatus.textContent = 'Shift Block Lengths Saved';
    } catch (error) {
      blocksStatus.classList.add('error-text');
      blocksStatus.textContent = error.message;
    } finally {
      blockInputs.forEach(input => { input.disabled = false; });
      blocksForm.removeAttribute('aria-busy');
      refresh.disabled = false;
      updateDefaultsSave();
      updateBlocksSave();
    }
  });

  function changedDefaults() {
    const changes = {};
    for (const [preset, saved] of Object.entries(savedDefaults)) {
      const start = defaultsForm.elements.namedItem(preset + '_start').value;
      const end = defaultsForm.elements.namedItem(preset + '_end').value;
      if (start !== saved.start || end !== saved.end) changes[preset] = { start, end };
    }
    return changes;
  }

  function updateDefaultsSave() {
    defaultsSave.disabled = refresh.disabled || Object.keys(changedDefaults()).length === 0;
  }

  function renderDefaults(defaults, pending = {}) {
    savedDefaults = defaults;
    for (const [preset, hours] of Object.entries({ ...defaults, ...pending })) {
      defaultsForm.elements.namedItem(preset + '_start').value = hours.start;
      defaultsForm.elements.namedItem(preset + '_end').value = hours.end;
    }
  }

  defaultsForm.addEventListener('input', () => {
    defaultsStatus.textContent = '';
    updateDefaultsSave();
  });
  defaultsForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (defaultsSave.disabled) return;
    const changes = changedDefaults();
    const inputs = [...defaultsForm.querySelectorAll('input')];
    defaultsForm.setAttribute('aria-busy', 'true');
    refresh.disabled = true;
    defaultsSave.disabled = true;
    updateBlocksSave();
    inputs.forEach(input => { input.disabled = true; });
    try {
      const response = await hub.api(base + '/working-hours', { method: 'POST', body: changes });
      renderDefaults(response.data);
      defaultsStatus.classList.remove('error-text');
      defaultsStatus.textContent = 'Default Working Hours Saved';
    } catch (error) {
      defaultsStatus.classList.add('error-text');
      defaultsStatus.textContent = error.message;
    } finally {
      inputs.forEach(input => { input.disabled = false; });
      defaultsForm.removeAttribute('aria-busy');
      refresh.disabled = false;
      updateDefaultsSave();
      updateBlocksSave();
    }
  });
  const name=person=>person.display_name||person.username;
  const animate=node=>{if(node.animate&&!matchMedia('(prefers-reduced-motion: reduce)').matches)node.animate([{opacity:0,transform:'translateY(4px)'},{opacity:1,transform:'none'}],{duration:170,easing:'ease-out'});};
  const message=(text,error=false)=>{status.textContent=text;status.style.color=error?'#ac4439':'';};
  const label=code=>state.types[code]?.label||'Not Assigned';
  function render(){
    const query=$('[data-employee-shift-search]').value.toLocaleLowerCase(),scope=$('[data-employee-shift-scope]').value;
    const rows=state.people.filter(person=>(scope==='all'||Number(person.active))&&(scope!=='unassigned'||!person.shift_code)&&`${name(person)} ${person.username} ${person.position}`.toLocaleLowerCase().includes(query));
    $('[data-employee-shift-people]').innerHTML=rows.map(person=>{const draft=drafts.get(Number(person.id)),code=draft?.code??person.shift_code??'',profile=state.types[code];return `<tr data-employee-shift-row="${person.id}"><td><span class="identity-cell"><span class="person-avatar" data-shift-avatar="${person.id}">${escape(person.initials||name(person).split(/\s+/).map(x=>x[0]).join('').slice(0,2))}</span><span><strong>${escape(name(person))}</strong><small>${escape(person.position)}${Number(person.active)?'':' · Disabled'}</small></span></span></td><td><label><span class="sr-only">Shift for ${escape(name(person))}</span><select data-employee-shift-select="${person.id}"><option value="" ${code===''?'selected':''}>Not Assigned</option>${Object.entries(state.types).map(([key,value])=>`<option value="${key}" ${code===key?'selected':''}>${escape(value.label)} · ${value.minutes_per_shift/60}h</option>`).join('')}</select></label></td><td><span class="employee-shift-rule" data-shift-rule>${profile?(profile.includes_weekends?'Working Days on the Rota':'Monday–Friday'):'Existing Booking Rules'}<small>${draft?'Unsaved Change':profile?'Assigned':'Choose a Shift for This Person'}</small></span></td><td><div class="employee-shift-actions"><button class="button primary small" type="button" data-employee-shift-save="${person.id}" ${draft?'':'hidden'}>Save Shift</button><button class="button ghost small" type="button" data-employee-shift-history="${person.id}">History</button>${Number(person.pending_requests)?`<button class="button ghost small" type="button" data-employee-shift-pending="${person.id}">Review Leave (${person.pending_requests})</button>`:''}</div></td></tr>`;}).join('')||'<tr><td colspan="4">No Matching People</td></tr>';
    root.querySelectorAll('[data-shift-avatar]').forEach(node=>hub.applyAvatar(node,state.people.find(p=>Number(p.id)===Number(node.dataset.shiftAvatar))));
  }
  async function open(id,kind){const person=state.people.find(p=>Number(p.id)===id);$('[data-employee-shift-title]').textContent=`${name(person)} · ${kind==='pending'?'Pending Leave':'Shift History'}`;$('[data-employee-shift-body]').textContent='Loading…';hub.showDialog(dialog);
    const response=await hub.api(`${base}/${id}/${kind}`),body=$('[data-employee-shift-body]');
    if(kind==='history')body.innerHTML=response.data.map(row=>{const old=JSON.parse(row.previous_json),value=JSON.parse(row.current_json);return `<article class="employee-shift-history"><strong>${row.action==='shift_assigned'?`${escape(label(old.code))} → ${escape(label(value.code))}`:`Pending Leave #${value.request_id}: ${old.days} → ${value.days} Days`}</strong><small>${escape(row.actor_name)} · ${escape(row.created_at)} UTC</small></article>`;}).join('')||'<p>No Shift Changes Recorded</p>';
    else{previews.clear();response.data.forEach(item=>previews.set(Number(item.id),item));body.innerHTML='<p>Review the count before applying a correction. Approved requests are retained.</p>'+response.data.map(item=>`<article class="employee-shift-pending"><div><strong>${escape(item.start_date)} – ${escape(item.end_date)}</strong><small>${item.old_days} → <b>${item.new_days} Leave Days</b> · ${escape(item.employee_shift.label)}</small></div>${item.changed&&item.new_days>0?`<button class="button primary small" type="button" data-shift-recalculate="${item.id}">Apply Correction</button>`:`<small>${item.changed?'No Chargeable Days — Review or Withdraw':'Count Is Correct'}</small>`}</article>`).join('');}
    animate(body);
  }
  root.addEventListener('change',event=>{const input=event.target.closest('[data-employee-shift-select]');if(!input)return;const id=Number(input.dataset.employeeShiftSelect),person=state.people.find(p=>Number(p.id)===id);if(input.value===(person.shift_code||''))drafts.delete(id);else drafts.set(id,{code:input.value,revision:drafts.get(id)?.revision??person.revision});const row=input.closest('tr'),save=row.querySelector('[data-employee-shift-save]'),profile=state.types[input.value];save.hidden=!drafts.has(id);row.querySelector('[data-shift-rule]').innerHTML=`${profile?(profile.includes_weekends?'Working Days on the Rota':'Monday–Friday'):'Existing Booking Rules'}<small>${drafts.has(id)?'Unsaved Change':'Assigned'}</small>`;if(!save.hidden)animate(save);});
  root.addEventListener('click',async event=>{const button=event.target.closest('button');if(!button||button.disabled)return;try{
    if(button.hasAttribute('data-employee-shift-save')){const id=Number(button.dataset.employeeShiftSave),draft=drafts.get(id);if(!draft)return;button.disabled=true;const response=await hub.api(`${base}/${id}`,{method:'POST',body:{shift_code:draft.code,revision:draft.revision}});drafts.delete(id);state=response.data;render();message(`${name(state.people.find(p=>Number(p.id)===id))} · Shift Saved`);}
    else if(button.hasAttribute('data-employee-shift-history'))await open(Number(button.dataset.employeeShiftHistory),'history');
    else if(button.hasAttribute('data-employee-shift-pending'))await open(Number(button.dataset.employeeShiftPending),'pending');
    else if(button.hasAttribute('data-shift-recalculate')){const id=Number(button.dataset.shiftRecalculate),preview=previews.get(id);button.disabled=true;await hub.api(`${base}/leave/${id}/recalculate`,{method:'POST',body:{preview_token:preview.preview_token}});await open(preview.user_id,'pending');message('Pending Leave Calculation Updated');}
    else if (button === refresh) {
      refresh.disabled = true;
      updateDefaultsSave();
      updateBlocksSave();
      const pending = Object.fromEntries(Object.entries(blockLengths()).filter(([key, value]) => value !== savedBlocks[key]));
      state = (await hub.api(base)).data;
      renderDefaults(state.working_hours_defaults, changedDefaults());
      renderBlocks(state.shift_block_lengths, pending);
      render();
      message('Shift Assignments Updated');
    }
  }catch(error){message(error.message,true);if(dialog.open){const note=document.createElement('p');note.className='error-text';note.setAttribute('role','alert');note.textContent=error.message;$('[data-employee-shift-body]').append(note);}}finally{button.disabled=false;if(button===refresh){updateDefaultsSave();updateBlocksSave();}}});
  $('[data-employee-shift-search]').addEventListener('input',render);$('[data-employee-shift-scope]').addEventListener('change',render);render();
})();

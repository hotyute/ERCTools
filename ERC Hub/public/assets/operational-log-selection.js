(() => {
  'use strict';
  const hub = window.ERCHub;
  if (!hub) return;

  // One selection lifecycle and bulk-action UI for Call and IT registers.
  hub.createLogSelection = root => {
    const configNode = document.querySelector('[data-log-selection-config]');
    const toggle = root.querySelector('[data-log-selection-toggle]');
    const panel = root.querySelector('[data-log-selection-panel]');
    if (!configNode || !toggle || !panel) return null;
    const config = JSON.parse(configNode.textContent);
    const all = panel.querySelector('[data-log-selection-all]');
    const clear = panel.querySelector('[data-log-selection-clear]');
    const count = panel.querySelector('[data-log-selection-count]');
    const edit = panel.querySelector('[data-log-selection-edit]');
    const print = panel.querySelector('[data-log-selection-print]');
    const actions = [...panel.querySelectorAll('[data-log-selection-action]')];
    const dialog = document.querySelector('[data-log-selection-dialog]');
    const form = dialog?.querySelector('form');
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    const motions = new WeakMap();
    const selected = new Map();
    let active = false;
    let busy = false;
    let formSelection = [];
    let signature = '';

    const animate = (node,frames,duration=160) => {
      if (!reduced.matches && node.animate) node.animate(frames,{duration,easing:'ease-out'});
    };
    const show = (node,visible,collapse=false) => {
      if (!node) return;
      const previous = motions.get(node);
      if (previous?.visible === visible && (previous.animation || node.hidden === !visible)) return;
      const start = node.hidden ? 0 : node.getBoundingClientRect().height;
      const opacity = node.hidden ? 0 : Number(getComputedStyle(node).opacity);
      previous?.animation?.cancel();
      const state = {visible,animation:null};
      motions.set(node,state);
      node.inert = !visible;
      if (node.hidden && !visible || reduced.matches || !node.animate) { node.hidden = !visible; node.style.removeProperty('overflow'); return; }
      node.hidden = false;
      const end = visible ? node.getBoundingClientRect().height : 0;
      if (collapse) node.style.overflow = 'hidden';
      const animation = node.animate([
        {opacity,...(collapse?{height:`${start}px`}:{})},
        {opacity:visible?1:0,...(collapse?{height:`${end}px`}:{})},
      ],{duration:visible?190:150,easing:'cubic-bezier(.22,1,.36,1)',fill:'both'});
      state.animation=animation;
      animation.finished.then(()=>{
        if (motions.get(node)!==state) return;
        node.hidden=!visible; node.style.removeProperty('overflow'); state.animation=null; animation.cancel();
      }).catch(()=>{});
    };
    const records = () => [...root.querySelectorAll('[data-log-selection-entry]')].map(entry=>({
      entry,row:entry.querySelector('[data-log-select-row]'),control:entry.querySelector('[data-log-selection-control]'),checkbox:entry.querySelector('[data-log-selection-checkbox]'),
    })).filter(record=>record.row && !record.row.hasAttribute('data-live-exiting') && !record.row.hidden);
    const entries = () => [...selected].map(([id,revision])=>({id:Number(id),revision}));

    function refresh() {
      const shown=records();
      const visibleIds=new Set(shown.map(record=>record.checkbox.value));
      for (const id of selected.keys()) if (!visibleIds.has(id)) selected.delete(id);
      let stale=0;
      let updateAllowed=true;
      root.querySelectorAll('[data-log-selection-entry]').forEach(entry=>{
        const row=entry.querySelector('[data-log-select-row]');
        const checkbox=entry.querySelector('[data-log-selection-checkbox]');
        if (!row || !checkbox) return;
        entry.hidden=row.hidden || row.hasAttribute('data-live-exiting');
        const chosen=selected.has(checkbox.value);
        const changed=chosen && selected.get(checkbox.value)!==Number(row.dataset.logRevision);
        if (changed) stale++;
        if (chosen && row.dataset.logCanUpdate!=='1') updateAllowed=false;
        checkbox.checked=chosen; checkbox.disabled=!active || busy || entry.hidden;
        entry.classList.toggle('is-log-selected',chosen);
        entry.classList.toggle('is-log-stale',changed);
        if (active) row.setAttribute('aria-pressed',String(chosen)); else row.removeAttribute('aria-pressed');
        show(entry.querySelector('[data-log-selection-control]'),active && !entry.hidden);
      });
      const size=selected.size;
      const message=`${size} selected${stale ? ` · ${stale} changed — reselect` : ''}`;
      if (count.textContent!==message) { count.textContent=message; animate(count,[{opacity:.5},{opacity:1}]); }
      all.checked=shown.length>0 && size===shown.length;
      all.indeterminate=size>0 && size<shown.length;
      all.disabled=busy || !shown.length;
      clear.disabled=busy || !size;
      // An empty active register must still let managers reach Deleted entries.
      toggle.disabled=busy;
      if (edit) { edit.disabled=busy || !size || stale>0 || !updateAllowed; edit.title=updateAllowed?'Update selected entries':'Select only entries you have permission to manage.'; }
      actions.forEach(button=>{button.disabled=busy || !size || stale>0;});
      print.setAttribute('aria-disabled',String(!size || busy));
      print.tabIndex=size && !busy ? 0 : -1;
      if (size && !busy) {
        const params=new URLSearchParams(root.dataset.logSelectionQuery || '');
        params.set('month',root.dataset.logSelectionMonth || config.month);
        params.set('ids',[...selected.keys()].join(','));
        if (config.deleted) params.set('deleted','1');
        print.href=hub.url(`${config.path}/summary?${params}`);
      } else print.removeAttribute('href');
      const next=JSON.stringify([active,[...selected],shown.length]);
      if (next!==signature) {
        signature=next;
        root.dispatchEvent(new CustomEvent('erc:log-selection-change',{detail:{active,entries:entries()}}));
      }
    }

    function setActive(next) {
      if (busy) return;
      active=Boolean(next);
      if (!active) selected.clear();
      root.classList.toggle('log-selection-mode',active);
      toggle.setAttribute('aria-expanded',String(active));
      toggle.querySelector('span').textContent=active?'Done':'Select';
      if (!active && panel.contains(document.activeElement)) toggle.focus({preventScroll:true});
      show(panel,active,true);
      refresh();
    }
    function toggleRecord(record) {
      if (!active || busy) return;
      const checkbox=record.querySelector('[data-log-selection-checkbox]');
      const row=record.querySelector('[data-log-select-row]');
      if (selected.has(checkbox.value)) selected.delete(checkbox.value);
      else selected.set(checkbox.value,Number(row.dataset.logRevision));
      refresh();
    }
    toggle.addEventListener('click',()=>setActive(!active));
    clear.addEventListener('click',()=>{selected.clear();refresh();});
    all.addEventListener('change',()=>{
      const checked=all.checked;
      records().forEach(({row,checkbox})=>{
        if (checked) selected.set(checkbox.value,Number(row.dataset.logRevision)); else selected.delete(checkbox.value);
      });
      refresh();
    });
    root.addEventListener('change',event=>{
      if (!event.target.matches('[data-log-selection-checkbox]') || busy || !active) return;
      const record=event.target.closest('[data-log-selection-entry]');
      const row=record.querySelector('[data-log-select-row]');
      if (event.target.checked) selected.set(event.target.value,Number(row.dataset.logRevision)); else selected.delete(event.target.value);
      refresh();
    });
    root.addEventListener('click',event=>{
      if (!active) return;
      const row=event.target.closest('[data-log-select-row]');
      if (!row) return;
      event.preventDefault(); event.stopImmediatePropagation();
      toggleRecord(row.closest('[data-log-selection-entry]'));
    },true);
    root.addEventListener('keydown',event=>{
      if (event.key==='Escape' && active && !document.querySelector('dialog[open]') && !event.target.closest('select,textarea,input:not([data-log-selection-checkbox])')) {
        event.preventDefault(); setActive(false); toggle.focus({preventScroll:true});
      }
    });

    function updateOptionalFields(animateChange=true) {
      if (!form) return;
      const due=form.querySelector('[data-log-selection-due]');
      const resolution=form.querySelector('[data-log-selection-resolution]');
      const dueEnabled=form.elements.follow_up_mode?.value==='set';
      const complete=['resolved','closed'].includes(form.elements.status.value);
      if (form.elements.follow_up_at) {form.elements.follow_up_at.required=dueEnabled;form.elements.follow_up_at.disabled=!dueEnabled;}
      if (form.elements.resolution_note) {form.elements.resolution_note.required=complete;form.elements.resolution_note.disabled=!complete;}
      if (animateChange) {show(due,dueEnabled,true);show(resolution,complete,true);}
      else [due,resolution].forEach((node,index)=>{if(node){motions.get(node)?.animation?.cancel();motions.delete(node);node.hidden=!(index===0?dueEnabled:complete);node.inert=node.hidden;node.style.removeProperty('overflow');}});
    }
    edit?.addEventListener('click',()=>{
      if (edit.disabled || !form) return;
      formSelection=entries(); form.reset(); updateOptionalFields(false);
      form.querySelector('[data-log-selection-error]').hidden=true;
      form.querySelector('[data-log-selection-context]').textContent=`Apply changes to ${formSelection.length} selected ${config.prefix==='call'?'calls':'IT entries'}. Leave other fields unchanged.`;
      form.querySelector('[data-log-selection-form-count]').textContent=`${formSelection.length} selected`;
      hub.showDialog(dialog);
    });
    form?.addEventListener('change',()=>updateOptionalFields());
    form?.addEventListener('submit',async event=>{
      event.preventDefault();
      if (busy || !form.reportValidity()) return;
      const changes={};
      for (const name of ['status','priority','assigned_to_user_id','action_required']) {
        const field=form.elements[name];
        if (field && field.value!=='keep') changes[name]=name==='assigned_to_user_id'?(field.value?Number(field.value):null):name==='action_required'?field.value==='1':field.value;
      }
      if (form.elements.follow_up_mode?.value==='set') changes.follow_up_at=form.elements.follow_up_at.value;
      else if (form.elements.follow_up_mode?.value==='clear') changes.follow_up_at=null;
      if (form.elements.outcome?.value.trim()) changes.outcome=form.elements.outcome.value.trim();
      if (form.elements.resolution_note && !form.elements.resolution_note.disabled) changes.resolution_note=form.elements.resolution_note.value.trim();
      const errorBox=form.querySelector('[data-log-selection-error]');
      if (!Object.keys(changes).length) {errorBox.textContent='Choose at least one change to apply.';errorBox.hidden=false;return;}
      errorBox.hidden=true;
      await perform('update',formSelection,changes,errorBox);
    });
    dialog?.addEventListener('cancel',event=>{if(busy)event.preventDefault();});
    actions.forEach(button=>button.addEventListener('click',async()=>{
      if (button.disabled) return;
      const action=button.dataset.logSelectionAction;
      const snapshot=entries();
      if (!await hub.confirm({title:action==='delete'?`Delete ${snapshot.length} selected entries?`:`Restore ${snapshot.length} selected entries?`,
        message:action==='delete'?'The entries will be removed from the active register. Their history is retained, and log managers can restore them from Deleted entries.':'The entries will return to the active register with their previous workflow and history.',
        confirmLabel:action==='delete'?'Delete selected':'Restore selected',danger:action==='delete'})) return;
      await perform(action,snapshot);
    }));
    async function perform(action,snapshot,changes={},errorBox=null) {
      if (busy || !snapshot.length) return;
      busy=true;refresh();
      const formButtons=[...(form?.querySelectorAll('button')||[])];formButtons.forEach(button=>{button.disabled=true;});
      try {
        const response=await hub.api(config.endpoint,{method:'POST',body:{action,entries:snapshot,changes}});
        if (dialog?.open) hub.closeDialog(dialog);
        busy=false;setActive(false);
        hub.toast(action==='delete'?'Entries deleted':action==='restore'?'Entries restored':'Selection updated',`${response.data.count} ${config.prefix==='call'?'calls':'IT entries'} ${action==='delete'?'moved to Deleted entries':action==='restore'?'restored':'processed'}.`);
        await window.ERCHubLive?.refresh();
      } catch(error) {
        if (errorBox) {errorBox.textContent=error.message;errorBox.hidden=false;errorBox.scrollIntoView({block:'nearest',behavior:reduced.matches?'instant':'smooth'});}
        else hub.toast('Selection not changed',error.message,'error',5500);
      } finally {busy=false;formButtons.forEach(button=>{button.disabled=false;});refresh();}
    }
    refresh();
    if (config.start) setActive(true);
    const monthUrl=month=>hub.url(`${config.path}?${new URLSearchParams({month,...(config.deleted?{deleted:'1'}:{})})}`);
    return {refresh,setActive,entries,monthUrl};
  };
})();

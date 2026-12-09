(() => {
  'use strict';
  const hub = window.ERCHub;
  const root = document.querySelector('[data-event-calendar]');
  if (!root || !hub?.events) return;
  let data = JSON.parse(document.querySelector('#event-calendar-initial-data').textContent);
  const stripped = data.stripped === true;
  const ui = key => root.querySelector(`[data-event-${key}]`);
  const content = ui('content'), dayList = ui('day-list'), detail = document.querySelector('[data-event-detail]');
  const detailTitle = detail?.querySelector('#event-detail-title');
  const detailBody = detail?.querySelector('[data-event-detail-body]');
  const detailActions = detail?.querySelector('[data-event-detail-actions]');
  const editor = document.querySelector('[data-event-editor]'), form = editor?.querySelector('form');
  const categoryDialog = document.querySelector('[data-event-categories-dialog]');
  const dom = hub.createDOMUpdater();
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
  const color = value => /^#[0-9a-f]{6}$/i.test(value || '') ? value : '#E8F4F1';
  const palette = event => `--event-bg:${color(event.color)};--event-ink:${color(event.text_color)}`;
  const icon = name => hub.icon(name, 'event-icon').outerHTML;
  const applyPalette = (node, event) => {
    node.style.setProperty('--event-bg',color(event?.color));
    node.style.setProperty('--event-ink',color(event?.text_color||'#174F49'));
  };
  const date = value => new Date(`${value}T12:00:00Z`);
  const key = value => value.toISOString().slice(0,10);
  const addDays = (value,n) => { const d=date(value); d.setUTCDate(d.getUTCDate()+n); return key(d); };
  const monthStart = value => `${value.slice(0,7)}-01`;
  const monday = value => addDays(value,-((date(value).getUTCDay()+6)%7));
  const label = hub.events.dateLabel;
  const field = name => form?.elements.namedItem(name);
  const rotaTitleField = editor?.querySelector('[data-event-rota-title]');
  const sameRotaTitle = editor?.querySelector('[data-event-rota-title-same]');
  const repeatExclusions = editor?.querySelector('[data-event-repeat-exclusions]');
  const missingDatesFlag = editor?.querySelector('[data-event-missing-dates]');
  const repeatMoveSettings = editor?.querySelector('[data-event-repeat-move-settings]');
  const repeatMoveWeekday = editor?.querySelector('[data-event-repeat-move-weekday]');
  const repeatMoveExample = editor?.querySelector('[data-event-repeat-move-example]');
  const weekdays = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
  let customRotaTitle = '';
  const formatEditors = new Map();
  const formatDisclosures = new Map();
  editor?.querySelectorAll('[data-event-text-format]').forEach(section => {
    const scope = section.dataset.eventTextFormat;
    const names = { colour:`event_${scope}_text_color`,size:`event_${scope}_font_size_px`,bold:`event_${scope}_bold`,
      italic:`event_${scope}_italic`,underline:`event_${scope}_underline`,align:`event_${scope}_align` };
    formatDisclosures.set(scope, hub.createDisclosure(section));
    formatEditors.set(scope, hub.textFormatting.bind({ form,panel:section,source:field(scope),names,
      defaults:{text_color:'',font_size_px:null,is_bold:scope==='title',is_italic:false,is_underline:false,text_align:'left'},
      placeholder:scope==='title'?'Event Title Preview':'Event Description Preview',
      colour:()=>data.categories.find(category=>String(category.id)===field('category_id').value)?.text_color || '#174F49',
      boldWeight:'700',normalWeight:'400' }));
  });
  const preferenceKey = `erc-events:${document.body.dataset.userId || 'viewer'}`;
  let preferences = {};
  try { preferences=JSON.parse(localStorage.getItem(preferenceKey)||'{}'); } catch {}
  if (!preferences || typeof preferences !== 'object') preferences={};
  const requestedView=new URL(window.location.href).searchParams.get('view')||preferences.view;
  let view = ['month','week','agenda'].includes(requestedView) ? requestedView : 'month';
  let horizontal = preferences.horizontal !== false;
  let selected = data.selected_date || data.today;
  let readSequence = 0, detailSequence = 0, saving = false, current = null, editing = null;
  const editorSize = form ? hub.createSizeTransition(form.querySelector('[data-event-schedule]')) : null;
  const rotaSettingsSize = form ? hub.createSizeTransition(form.querySelector('[data-event-rota-settings]'), {duration:220}) : null;
  const repeatDisclosure = editor ? hub.createDisclosure(editor.querySelector('[data-event-repeat-details]')) : null;
  const setPreferences = () => { try { localStorage.setItem(preferenceKey,JSON.stringify({view,horizontal})); } catch {} };
  const animations = new Map();
  function animate(node, frames, options = {}) {
    if(!node)return;
    const previous=animations.get(node);animations.delete(node);previous?.cancel();
    if(motion.matches||!node.isConnected||!node.animate)return;
    const animation=node.animate(frames,{duration:220,easing:'cubic-bezier(.22,1,.36,1)',...options});
    animations.set(node,animation);
    const cleanup=()=>{if(animations.get(node)===animation)animations.delete(node);};
    animation.addEventListener('finish',cleanup,{once:true});animation.addEventListener('cancel',cleanup,{once:true});
    return animation;
  }
  const cancelAnimations=()=>{for(const animation of animations.values())animation.cancel();animations.clear();};
  motion.addEventListener('change',()=>{if(motion.matches)cancelAnimations();});
  function revealList(node) {
    [...node.children].slice(0,7).forEach((child,index)=>animate(child,[{opacity:0,transform:'translateY(7px)'},{opacity:1,transform:'none'}],{delay:index*22,duration:200}));
  }
  function showEventDialog(dialog) {
    hub.showDialog(dialog);
    animate(dialog,[{opacity:0,transform:'translateY(10px) scale(.99)'},{opacity:1,transform:'none'}]);
  }
  function syncViews(transition=false) {
    const tabs=ui('view-tabs'),indicator=ui('view-indicator');
    tabs.querySelectorAll('[data-event-set-view]').forEach(button=>{
      const active=button.dataset.eventSetView===view;
      button.setAttribute('aria-selected',String(active));button.tabIndex=active?0:-1;
    });
    const active=tabs.querySelector('[aria-selected=true]');
    content.setAttribute('aria-labelledby',active.id);
    const before=indicator.getBoundingClientRect(),parent=tabs.getBoundingClientRect(),target=active.getBoundingClientRect();
    const left=target.left-parent.left-tabs.clientLeft;
    indicator.style.left=`${left}px`;indicator.style.width=`${target.width}px`;
    if(transition)animate(indicator,[{left:`${before.left-parent.left-tabs.clientLeft}px`,width:`${before.width}px`},{left:`${left}px`,width:`${target.width}px`}]);
    else {animations.get(indicator)?.cancel();animations.delete(indicator);}
  }
  function setView(next) {
    if(!['month','week','agenda'].includes(next)||next===view)return;
    view=next;setPreferences();syncViews(true);refresh({transition:true});
  }
  const tabsResize=new ResizeObserver(()=>syncViews());tabsResize.observe(ui('view-tabs'));
  ui('view-tabs').addEventListener('keydown',event=>{
    const buttons=[...ui('view-tabs').querySelectorAll('[role=tab]')],index=buttons.indexOf(event.target);
    if(index<0||!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
    event.preventDefault();
    const next=event.key==='Home'?0:event.key==='End'?buttons.length-1:(index+(event.key==='ArrowRight'?1:-1)+buttons.length)%buttons.length;
    buttons[next].focus();setView(buttons[next].dataset.eventSetView);
  });
  const emptyDay=()=>`<div class="event-day-empty">${icon('calendar-star')}<strong>No events planned</strong><p>${data.can_write?'Add an event here, or choose another day.':'Choose another day to see what is planned.'}</p></div>`;
  const setError = error => hub.toast('Calendar could not update',error.message||'Please try again.','error',5000);
  function range() {
    const first = view === 'week' ? monday(selected) : monday(monthStart(selected));
    const last=key(new Date(Date.UTC(date(selected).getUTCFullYear(),date(selected).getUTCMonth()+1,0,12)));
    return {from:first,to:view==='week'?addDays(first,6):addDays(monday(last),6)};
  }
  function periodEvents() {
    const lastMonthDay = new Date(Date.UTC(date(selected).getUTCFullYear(),date(selected).getUTCMonth()+1,0,12));
    const dates=range();
    return data.events.filter(event => event.occurrence_start<=dates.to&&event.occurrence_end>=dates.from
      && (view !== 'agenda' || event.occurrence_start <= key(lastMonthDay) && event.occurrence_end >= monthStart(selected)));
  }
  function filtered() {
    const query = ui('search').value.trim().toLocaleLowerCase('en-GB');
    const category = ui('category')?.value ?? 'all', status = ui('status')?.value ?? 'all';
    return periodEvents().filter(event => (category === 'all' || String(event.category_id) === category)
      && (status === 'all' || status === 'deleted' || (status === 'rota' ? event.linked_rota : event.status === status))
      && (!query || [event.title,event.description,event.location,event.category_name].some(value=>String(value||'').toLocaleLowerCase('en-GB').includes(query))));
  }
  const onDay = (event,day) => event.occurrence_start <= day && event.occurrence_end >= day
    && (event.all_day || event.end_time !== '00:00' || event.occurrence_end !== day);
  function card(event, context = 'list', compact = false) {
    if (stripped) {
      return `<div class="event-card event-card-readonly${compact ? ' compact' : ''}" data-live-key="${esc(context)}:${esc(event.occurrence_key)}" style="${palette(event)}" title="${esc(event.title)}"><strong>${esc(event.title)}</strong></div>`;
    }
    const when = event.occurrence_start !== event.occurrence_end ? `${label(event.occurrence_start)} – ${label(event.occurrence_end)} · ` : '';
    return `<button type="button" class="event-card${compact ? ' compact' : ''}${event.status === 'cancelled' ? ' cancelled' : ''}" data-event-open="${event.id}" data-occurrence="${event.occurrence_start}" data-live-key="${esc(context)}:${esc(event.occurrence_key)}" style="${palette(event)}" title="${esc(event.title)} · ${esc(hub.events.timeLabel(event))}"><span class="event-card-time">${esc(compact && !event.all_day ? event.start_time : hub.events.timeLabel(event))}</span><strong>${esc(event.title)}</strong>${compact ? '' : `<small>${esc(when)}${esc(event.category_name)}${event.location ? ` · ${esc(event.location)}` : ''}</small>`}<span class="event-card-flags">${event.linked_rota ? `<span title="Linked to Rota" aria-label="Linked to Rota">${icon('link')}</span>` : ''}${event.repeat_rule !== 'none' ? `<span title="Repeating event" aria-label="Repeating event">${icon('repeat')}</span>` : ''}${event.status !== 'confirmed' ? `<span>${esc(event.status)}</span>` : ''}</span></button>`;
  }
  function updateCategories() {
    const select = ui('category');
    if (!select) return;
    const wanted = select.value;
    dom.html(select,'<option value="all">All categories</option>'+data.categories.map(c=>`<option value="${c.id}">${esc(c.name)}${c.active?'':' (retired)'}</option>`).join(''));
    select.value = [...select.options].some(o=>o.value===wanted) ? wanted : 'all';
    dom.html(ui('legend'),data.categories.filter(c=>c.active).map(c=>`<button type="button" data-event-category-pick="${c.id}" style="${palette(c)}" aria-pressed="${select.value===String(c.id)}"><i aria-hidden="true"></i>${esc(c.name)}</button>`).join(''));
  }
  function render({transition = false,direction = 0,selection = false} = {}) {
    const events = filtered(), dates = range();
    ui('date').value=selected;syncViews(transition);
    const monthLabel = new Intl.DateTimeFormat('en-GB',{month:'long',year:'numeric',timeZone:'UTC'}).format(date(selected));
    ui('period').textContent = view === 'week' ? new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'}).formatRange(date(dates.from),date(dates.to)) : monthLabel;
    ui('workspace').dataset.view=view;
    const count = new Set(events.map(e=>e.id)).size;
    ui('result').textContent=`${events.length} occurrence${events.length===1?'':'s'} · ${count} event${count===1?'':'s'}${data.deleted?' · Deleted events':''}`;
    const exportLink = ui('export');
    if (exportLink) exportLink.href=hub.url(`/api/event-calendar/export?from=${dates.from}&to=${dates.to}`);
    if (view === 'agenda') {
      const groups = new Map();
      events.forEach(event => {const day=maxDay(monthStart(selected),event.occurrence_start); if(!groups.has(day))groups.set(day,[]);groups.get(day).push(event);});
      dom.html(content,groups.size ? [...groups].sort(([a],[b])=>a.localeCompare(b)).map(([day,items])=>`<section class="event-agenda-day" data-live-key="agenda:${day}"><h3>${esc(label(day))}</h3><div>${items.map(e=>card(e,`agenda:${day}`)).join('')}</div></section>`).join('') : '<p class="event-empty">No events match this month and these filters.</p>');
    } else {
      const days = Array.from({length:Math.round((date(dates.to)-date(dates.from))/86400000)+1},(_,i)=>addDays(dates.from,i));
      const headers = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].map(d=>`<span>${d}</span>`).join('');
      dom.html(content,`<div class="event-weekdays" aria-hidden="true">${headers}</div><div class="event-month-grid${view==='week'?' event-week-grid':''}">${days.map(day=>{
        const items=events.filter(event=>onDay(event,day)), outside=day.slice(0,7)!==selected.slice(0,7);
        const dayLabel = esc(label(day));
        const addButton = data.can_write
          ? `<button class="event-day-add" type="button" data-live-key="add:${day}" data-event-add-date="${day}" aria-label="Add event on ${dayLabel}">+</button>`
          : '';
        return `<section class="event-day${outside?' outside':''}${day===data.today?' today':''}${day===selected?' selected':''}" data-event-cell-date="${day}" data-live-key="day:${day}" aria-label="${dayLabel}"><header><button type="button" class="event-day-number" data-live-key="pick:${day}" data-event-pick="${day}" aria-pressed="${day===selected}" aria-label="Show ${dayLabel}; ${items.length} events"><time datetime="${day}">${Number(day.slice(-2))}</time>${day===data.today?'<small>Today</small>':''}<span class="event-mobile-count">${items.length||''}</span></button>${addButton}</header><div class="event-day-events">${items.slice(0,view==='week'?20:3).map(event=>card(event,`grid:${day}`,true)).join('')}${items.length>(view==='week'?20:3)?`<button class="event-more" type="button" data-event-pick="${day}">+${items.length-(view==='week'?20:3)} more</button>`:''}</div><div class="event-day-markers" aria-hidden="true">${items.slice(0,3).map(event=>`<i style="${palette(event)}"></i>`).join('')}</div></section>`;
      }).join('')}</div>`);
    }
    ui('day-title').textContent=label(selected);
    const selectedEvents=events.filter(event=>onDay(event,selected));
    ui('day-number').textContent=Number(selected.slice(-2));
    ui('day-month').textContent=new Intl.DateTimeFormat('en-GB',{month:'short',timeZone:'UTC'}).format(date(selected)).toUpperCase();
    ui('day-total').textContent=selectedEvents.length?`${selectedEvents.length} event${selectedEvents.length===1?'':'s'} scheduled`:'Nothing scheduled';
    dom.html(dayList,selectedEvents.length?selectedEvents.map(event=>card(event,'selected')).join(''):emptyDay());
    updateCategories();
    const records = new Map(data.events.map(event => [Number(event.id),event]));
    root.querySelectorAll('[data-event-open]').forEach(card => {
      const event = records.get(Number(card.dataset.eventOpen));
      if (event) hub.events.styleText(card.querySelector('strong'), event);
    });
    const url=new URL(window.location.href); url.searchParams.set('date',selected);url.searchParams.set('view',view);
    history.replaceState(null,'',url);
    if(transition){
      if(selection)animate(content.querySelector('.event-day.selected .event-day-number'),[{transform:'scale(.92)'},{transform:'none'}]);
      else animate(ui('period'),[{opacity:.45,transform:`translateX(${direction*8}px)`},{opacity:1,transform:'none'}]);
      animate(ui('day-number'),[{opacity:.3,transform:'translateY(5px)'},{opacity:1,transform:'none'}]);
      revealList(dayList);
    }
  }
  function maxDay(a,b) { return a>b?a:b; }
  async function refresh({transition=false,quiet=false,direction=0}={}) {
    const sequence=++readSequence, dates=range(), deleted=ui('status')?.value==='deleted';
    const result = ui('result');
    result.setAttribute('aria-busy','true');
    try {
      const response=await hub.api(`/api/event-calendar?from=${dates.from}&to=${dates.to}${deleted?'&deleted=1':''}`);
      if(sequence!==readSequence)return;
      if ((response.data.stripped === true) !== stripped) { window.location.reload(); return; }
      data={...response.data,selected_date:selected};render({transition,direction});
      if(editor?.open)editorControls({transition:false});
    } catch(error){
      if(sequence!==readSequence)return;
      if(error.status===403)window.location.reload();
      else if(!quiet)setError(error);
    }
    finally{if(sequence===readSequence)result.removeAttribute('aria-busy');}
  }
  async function navigate(next) {
    if(!/^\d{4}-\d{2}-\d{2}$/.test(next)||Number(next.slice(0,4))<2000||Number(next.slice(0,4))>2199)return;
    const direction=next===selected?0:next>selected?1:-1;
    selected=next;await refresh({transition:true,direction});
  }
  function step(direction) {
    if(view==='week')return navigate(addDays(selected,direction*7));
    const d=date(monthStart(selected));d.setUTCMonth(d.getUTCMonth()+direction);
    const last=new Date(Date.UTC(d.getUTCFullYear(),d.getUTCMonth()+1,0,12)).getUTCDate();
    d.setUTCDate(Math.min(Number(selected.slice(-2)),last));navigate(key(d));
  }
  function syncRotaTitle(show, transition) {
    const input = field('rota_title');
    const editable = show && !sameRotaTitle.checked;
    input.disabled = !editable;
    input.required = editable;
    input.value = sameRotaTitle.checked ? field('title').value : customRotaTitle;
    if (rotaTitleField.hidden === !show) return;

    rotaSettingsSize.change(() => { rotaTitleField.hidden = !show; }, {animate:transition});
    if (!show || !transition) return;

    const reveal = () => {
      if (editor.open && !rotaTitleField.hidden) rotaTitleField.scrollIntoView({block:'nearest'});
    };
    const opening = animate(rotaTitleField, [{opacity:0,transform:'translateY(-6px)'}, {opacity:1,transform:'none'}]);
    if (opening) opening.addEventListener('finish', reveal, {once:true});
    else reveal();
  }
  function repeatMoveFor() {
    if (!field('avoid_bank_holidays').checked) return null;
    return field('avoid_weekends').checked ? 'weekends_and_bank_holidays' : 'bank_holidays';
  }
  function repeatMoveSummary(direction, weekday, moveFor = null) {
    const forward = direction === 'forward';
    const subject = moveFor === 'bank_holidays' ? 'Bank Holiday' : (moveFor ? 'Weekend and Bank Holiday' : 'Weekend');
    const destination = weekday ? weekdays[weekday] : (moveFor ? 'weekday' : weekdays[forward ? 1 : 5]);
    return `${subject} starts move to the ${forward ? 'next' : 'previous'}${moveFor ? ' available' : ''} ${destination}.`;
  }
  function missingDatesSummary(direction) {
    return direction === 'forward'
      ? 'Missing dates move to the first day of the next month.'
      : 'Missing dates move to the last day of the month.';
  }
  function editorControls({transition=true}={}) {
    if(!form)return;
    const times=editor.querySelector('[data-event-times]'),wasTimed=!times.hidden;
    editorSize.change(()=>{
      const timed=!field('all_day').checked;
      times.hidden=!timed;
      ['start_time','end_time'].forEach(name=>{field(name).disabled=!timed;field(name).required=timed;});
      const rule=field('repeat_rule').value;
      const repeat=rule!=='none';
      editor.querySelector('[data-event-repeat-until]').hidden=!repeat;
      field('repeat_until').required=repeat;field('repeat_until').disabled=!repeat;
      repeatExclusions.hidden = field('avoid_weekends').disabled = field('avoid_bank_holidays').disabled = !repeat;
      const hasMissingDates = rule === 'monthly' || rule === 'yearly';
      missingDatesFlag.hidden = field('shift_missing_dates').disabled = !hasMissingDates;
      const moveFor = repeatMoveFor();
      const moveExcludedDays = repeat && (field('avoid_weekends').checked || moveFor !== null);
      const moveMissingDates = hasMissingDates && field('shift_missing_dates').checked;
      const canMove = moveExcludedDays || moveMissingDates;
      repeatMoveSettings.hidden = field('repeat_weekend_direction').disabled = !canMove;
      repeatMoveWeekday.hidden = field('repeat_weekend_weekday').disabled = !moveExcludedDays;
      if (canMove) {
        const direction = field('repeat_weekend_direction').value;
        const example = [
          moveMissingDates && missingDatesSummary(direction),
          moveExcludedDays && repeatMoveSummary(direction, field('repeat_weekend_weekday').value, moveFor),
        ].filter(Boolean).join(' ');
        if (repeatMoveExample.textContent !== example) repeatMoveExample.textContent = example;
      }
      field('end_date').min=field('start_date').value;
      field('repeat_until').min=field('start_date').value;
      if(repeat&&!field('repeat_until').value){const d=date(field('start_date').value||selected);d.setUTCFullYear(d.getUTCFullYear()+1);field('repeat_until').value=key(d);}
    },{animate:transition});
    if(transition&&!wasTimed&&!times.hidden)animate(times,[{opacity:0,transform:'translateY(-6px)'},{opacity:1,transform:'none'}]);
    applyPalette(editor,data.categories.find(category=>String(category.id)===field('category_id').value));
    formatEditors.forEach(control => control.refresh());
    const rotaLink=field('linked_rota');
    rotaLink.disabled=!data.can_link_rota;
    editor.querySelector('[data-event-rota-link]').hidden=rotaLink.disabled;
    editor.querySelector('[data-event-rota-link-help]').hidden=!rotaLink.disabled;
    const linked=rotaLink.disabled?Boolean(editing?.linked_rota):rotaLink.checked;
    syncRotaTitle(!rotaLink.disabled && linked, transition);
    editor.querySelector('[data-event-series-warning]').textContent=[field('repeat_rule').value!=='none'?'Whole series':null,linked?'Linked to Rota':'Calendar only'].filter(Boolean).join(' · ');
  }
  function openEditor(event=null, start=selected) {
    if(!form||!data.can_write||saving)return;
    ++detailSequence;editing=event;form.reset();
    const category=editor.querySelector('[data-event-editor-category]');
    dom.html(category,'<option value="">Uncategorised</option>'+data.categories.filter(c=>c.active||c.id===event?.category_id).map(c=>`<option value="${c.id}" style="background:${color(c.color)};color:${color(c.text_color)}">${esc(c.name)}${c.active?'':' (retired)'}</option>`).join(''));
    const values={title:'',description:'',location:'',category_id:data.categories.find(c=>c.active)?.id||'',status:'confirmed',start_date:start,end_date:start,start_time:'09:00',end_time:'10:00',repeat_rule:'none',repeat_until:'',...event};
    for(const name of ['title','description','location','category_id','status','start_date','end_date','start_time','end_time','repeat_rule','repeat_until'])field(name).value=values[name]??(name==='start_time'?'09:00':name==='end_time'?'10:00':'');
    field('all_day').checked=event?event.all_day:true;field('linked_rota').checked=Boolean(event?.linked_rota);
    const movesRepeats = Boolean(event?.repeat_weekend_direction);
    field('avoid_weekends').checked = movesRepeats && event?.repeat_move_for !== 'bank_holidays';
    field('avoid_bank_holidays').checked = movesRepeats && event?.repeat_move_for != null;
    field('shift_missing_dates').checked = Boolean(event?.repeat_missing_date_direction);
    field('repeat_weekend_direction').value = event?.repeat_weekend_direction ?? event?.repeat_missing_date_direction ?? 'forward';
    field('repeat_weekend_weekday').value = event?.repeat_weekend_weekday ?? '';
    customRotaTitle = event?.rota_title ?? '';
    sameRotaTitle.checked = event?.rota_title == null;
    formatEditors.forEach((control,scope) => {
      control.set(event?.text_format?.[scope]);
      formatDisclosures.get(scope).setOpen(false,{animate:false});
    });
    editor.querySelector('[data-event-editor-title]').textContent=event?'Edit event':'New event';
    editor.querySelector('[data-event-error]').hidden=true;
    repeatDisclosure.setOpen(Boolean(event&&event.repeat_rule!=='none'),{animate:false});
    editorControls({transition:false});if(detail.open)hub.closeDialog(detail);showEventDialog(editor);form.querySelector('.dialog-body').scrollTop=0;field('title').focus({preventScroll:true});
  }
  async function openEvent(id, occurrence=selected) {
    if (stripped || !detail) return;
    const sequence = ++detailSequence;
    const preview = data.events.find(event => event.id === id && event.occurrence_start === occurrence)
      ?? data.events.find(event => event.id === id && event.occurrence_start <= occurrence && event.occurrence_end >= occurrence);
    current = null;
    applyPalette(detail, preview);
    detailTitle.textContent = preview?.title ?? 'Event details';
    hub.textFormatting.apply(detailTitle, {is_bold:true}, {boldWeight:'800'});
    if (preview) hub.events.styleText(detailTitle, preview, 'title', {boldWeight:'800'});
    dom.html(detailBody, '<p class="event-empty" role="status">Loading event…</p>');
    dom.html(detailActions, '');
    if (!detail.open) showEventDialog(detail);
    try {
      const response = await hub.api(`/api/event-calendar/${id}`);
      if (sequence !== detailSequence || !detail.open) return;
      current=response.event;
      applyPalette(detail,current);
      const event=current, category=`<span class="event-category-badge" style="${palette(event)}">${esc(event.category_name)}</span>`;
      const startsOn = preview?.occurrence_start ?? event.first_occurrence_start ?? event.start_date;
      const durationDays = (date(event.end_date) - date(event.start_date)) / 86400000;
      const endsOn = preview?.occurrence_end ?? addDays(startsOn, durationDays);
      const rotaDate = startsOn <= occurrence && occurrence <= endsOn ? occurrence : startsOn;
      const repeatSummary = [
        event.repeat_missing_date_direction && missingDatesSummary(event.repeat_missing_date_direction),
        event.repeat_weekend_direction && repeatMoveSummary(event.repeat_weekend_direction, event.repeat_weekend_weekday, event.repeat_move_for),
      ].filter(Boolean).map(summary => `<small>${esc(summary)}</small>`).join('');
      detailTitle.textContent=event.title;
      dom.html(detailBody,`${category}<span class="event-detail-status">${esc(event.deleted_at?'Deleted':event.status)}</span><dl class="event-detail-fields"><div><dt>When</dt><dd>${esc(label(startsOn))}${endsOn!==startsOn?' – '+esc(label(endsOn)):''}<br>${esc(hub.events.timeLabel(event))}</dd></div>${event.repeat_rule!=='none'?`<div><dt>Repeat</dt><dd>${esc(event.repeat_rule)} through ${esc(label(event.repeat_until))}${repeatSummary}</dd></div>`:''}${event.location?`<div><dt>Location</dt><dd>${esc(event.location)}</dd></div>`:''}<div><dt>Rota</dt><dd>${event.linked_rota?'Linked to Day Settings'+(event.status==='cancelled'?' (hidden while cancelled)':''):'Not linked'}${event.linked_rota&&data.can_view_rota?` <a href="${esc(hub.url(`/rota?month=${rotaDate.slice(0,7)}&focus_date=${rotaDate}`))}">Open Rota ↗</a>`:''}</dd></div><div><dt>Added by</dt><dd>${esc(event.creator_name)}</dd></div></dl>${event.description?`<section class="event-detail-description"><h3>Description</h3><p>${esc(event.description)}</p></section>`:''}<details class="event-disclosure" data-event-history><summary>History (${event.history.length}) <i class="ui-chevron" aria-hidden="true"></i></summary><div>${event.history.map(h=>`<article class="event-history-row"><strong>${esc(h.summary)}</strong><small>${esc(h.actor_name)} · ${esc(h.created_at)}</small></article>`).join('')}</div></details>`);
      detail.querySelector('.event-detail-status').classList.add(event.deleted_at?'deleted':event.status);
      hub.events.styleText(detailTitle,event,'title',{boldWeight:'800'});
      hub.events.styleText(detail.querySelector('.event-detail-description p'),event,'description');
      hub.createDisclosure(detail.querySelector('[data-event-history]'));
      const actions = event.deleted_at
        ? (data.can_manage ? '<button type="button" class="button primary small" data-event-action="restore">Restore event</button>' : '')
        : [
          event.can_edit ? '<button type="button" class="button primary small" data-event-action="edit">Edit event</button>' : '',
          data.can_write ? '<button type="button" class="button ghost small" data-event-action="duplicate">Duplicate</button>' : '',
          data.can_manage ? '<button type="button" class="text-button danger-text" data-event-action="delete">Delete</button>' : '',
        ].join('');
      dom.html(detailActions, actions);
    } catch (error) {
      if (sequence === detailSequence && detail.open) {
        dom.html(detailBody, `<p class="event-form-error" role="alert">${esc(error.message || 'Could not load this event. Please try again.')}</p>`);
      }
    }
  }
  form?.addEventListener('input', event => {
    if (event.target === field('rota_title')) customRotaTitle = event.target.value;
    if (event.target === field('title') && sameRotaTitle.checked) field('rota_title').value = event.target.value;
  });
  form?.addEventListener('change',()=>editorControls());
  form?.addEventListener('submit', async event => {
    event.preventDefault();
    if (saving || !form.reportValidity()) return;

    const button = form.querySelector('[data-event-save]');
    const buttonLabel = editor.querySelector('[data-event-save-label]');
    saving = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    buttonLabel.textContent = 'Saving…';

    let saved;
    try {
      const input = Object.fromEntries(new FormData(form));
      input.all_day = field('all_day').checked;
      const direction = input.repeat_weekend_direction ?? null;
      const excludesDays = input.avoid_weekends || input.avoid_bank_holidays;
      input.repeat_missing_date_direction = input.shift_missing_dates ? direction : null;
      input.repeat_weekend_direction = excludesDays ? direction : null;
      input.repeat_weekend_weekday = excludesDays ? input.repeat_weekend_weekday || null : null;
      input.repeat_move_for = excludesDays ? repeatMoveFor() : null;
      delete input.avoid_weekends;
      delete input.avoid_bank_holidays;
      delete input.shift_missing_dates;
      if (data.can_link_rota) {
        input.linked_rota = field('linked_rota').checked;
        if (input.linked_rota && sameRotaTitle.checked) input.rota_title = null;
      }
      input.text_format = Object.fromEntries([...formatEditors].map(([scope, control]) => [scope, control.read()]));
      Object.keys(input).filter(name => /^event_(title|description)_/.test(name)).forEach(name => delete input[name]);
      if (editing) input.version = editing.version;
      const response = await hub.api(`/api/event-calendar${editing ? `/${editing.id}` : ''}`, {method: 'POST', body: input});
      saved = response.event;
    } catch (error) {
      const feedback = editor.querySelector('[data-event-error]');
      feedback.textContent = error.message;
      feedback.hidden = false;
      animate(feedback, [{transform:'translateX(-3px)'}, {transform:'translateX(3px)'}, {transform:'none'}], {duration:180});
      feedback.scrollIntoView({block:'nearest'});
      return;
    } finally {
      saving = false;
      button.disabled = false;
      button.removeAttribute('aria-busy');
      buttonLabel.textContent = 'Save event';
    }

    hub.closeDialog(editor);
    selected = saved.first_occurrence_start ?? saved.start_date;
    hub.toast('Event saved', saved.title);
    // Keep the grid's click targets steady while the saved entry loads.
    void refresh();
  });
  detail?.addEventListener('click',async event=>{
    const action=event.target.closest('[data-event-action]')?.dataset.eventAction;if(!action||!current||saving)return;
    if(action==='edit')return openEditor(current);
    if(action==='duplicate'){const copy={...current,title:`${current.title} (copy)`,linked_rota:false,rota_title:null};openEditor(copy);editing=null;editor.querySelector('[data-event-editor-title]').textContent='Duplicate event';return;}
    const record=current;
    if(action==='delete'&&!await hub.confirm({title:record.repeat_rule!=='none'?'Delete this event series?':'Delete this event?',message:'The event is removed from the calendar and linked Rota days. A calendar manager can restore it from Deleted events.',confirmLabel:'Delete event',danger:true}))return;
    saving=true;
    try{await hub.api(`/api/event-calendar/${record.id}/${action}`,{method:'POST',body:{version:record.version}});hub.closeDialog(detail);void refresh({transition:true});hub.toast(action==='restore'?'Event restored':'Event deleted',record.title);}
    catch(error){setError(error);}finally{saving=false;}
  });
  function renderCategoryForms() {
    const markup=(category=null)=>`<form class="event-category-form" data-event-category-form="${category?.id||'new'}" data-version="${category?.version||''}"><label>${category?'Category':'New category'}<input name="name" maxlength="80" value="${esc(category?.name||'')}" required></label><label>Background<input name="color" type="color" value="${color(category?.color||'#E8F4F1')}" required></label><label>Text<input name="text_color" type="color" value="${color(category?.text_color||'#174F49')}" required></label><label class="event-check"><input name="active" type="checkbox" ${!category||category.active?'checked':''}>Active</label><button class="button ${category?'ghost':'primary'} small" type="submit">${category?'Save':'Add category +'}</button></form>`;
    dom.html(categoryDialog.querySelector('[data-event-category-list]'),data.categories.map(markup).join('')+markup());
  }
  categoryDialog?.addEventListener('submit',async event=>{
    const target=event.target.closest('[data-event-category-form]');if(!target)return;event.preventDefault();if(saving||!target.reportValidity())return;
    saving=true;const button=target.querySelector('button');button.disabled=true;
    const input=Object.fromEntries(new FormData(target));input.active=target.elements.active.checked;input.version=Number(target.dataset.version);
    const id=target.dataset.eventCategoryForm;
    try{const response=await hub.api(`/api/event-calendar/categories${id==='new'?'':`/${id}`}`,{method:'POST',body:input});data.categories=response.categories;renderCategoryForms();void refresh();categoryDialog.querySelector('[data-event-category-feedback]').textContent='Category saved.';}
    catch(error){categoryDialog.querySelector('[data-event-category-feedback]').textContent=error.message;}finally{saving=false;button.disabled=false;}
  });
  function navigation(animate=true) {
    ui('navigation').setAttribute('aria-pressed',String(horizontal));
    const host=ui('navigation-host');
    if(horizontal)hub.workspaceNavigation?.request('event-calendar',{mode:'horizontal',host,animate});else hub.workspaceNavigation?.release('event-calendar',{animate});
    setPreferences();
  }
  root.addEventListener('click',event=>{
    const target=event.target.closest('button, .event-card, [data-event-cell-date]');if(!target)return;
    if(target.dataset.eventSetView)return setView(target.dataset.eventSetView);
    if(target.dataset.eventOpen)return openEvent(Number(target.dataset.eventOpen),target.dataset.occurrence);
    const day = target.dataset.eventPick ?? target.dataset.eventCellDate;
    if(day){
      if(view==='month'&&day.slice(0,7)!==selected.slice(0,7))return navigate(day);
      selected=day;render({transition:true,selection:true});return;
    }
    if(target.dataset.eventAddDate)return openEditor(null,target.dataset.eventAddDate);
    if(target.hasAttribute('data-event-new')||target.hasAttribute('data-event-day-new'))return openEditor();
    if(target.dataset.eventStep)return step(Number(target.dataset.eventStep));
    if(target.hasAttribute('data-event-today'))return navigate(data.today);
    if(target.dataset.eventCategoryPick){ui('category').value=ui('category').value===target.dataset.eventCategoryPick?'all':target.dataset.eventCategoryPick;render();return;}
    if(target.hasAttribute('data-event-navigation')){horizontal=!horizontal;navigation();return;}
    if(target.hasAttribute('data-event-print'))return window.print();
    if(target.hasAttribute('data-event-categories')){renderCategoryForms();showEventDialog(categoryDialog);revealList(categoryDialog.querySelector('[data-event-category-list]'));}
  });
  ui('date').addEventListener('change',()=>navigate(ui('date').value));
  ui('category')?.addEventListener('change',()=>render({transition:true}));
  ui('search').addEventListener('input',()=>render());
  ui('status')?.addEventListener('change',()=>{if((ui('status').value==='deleted')!==data.deleted)refresh({transition:true});else render({transition:true});});
  root.addEventListener('erc:live-update',()=>refresh({quiet:true}));
  window.addEventListener('pagehide',()=>{tabsResize.disconnect();cancelAnimations();hub.workspaceNavigation?.release('event-calendar',{animate:false});});
  window.addEventListener('pageshow',event=>{if(event.persisted){tabsResize.observe(ui('view-tabs'));syncViews();navigation(false);}});
  navigation(false);render({transition:true});
  const params=new URL(window.location.href).searchParams;
  if(view!=='month')refresh();
  if(!stripped&&params.has('event')&&/^[1-9]\d*$/.test(params.get('event')))openEvent(Number(params.get('event')));
  else if(params.get('new')==='1'&&data.can_write)openEditor();
})();

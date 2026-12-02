import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const {PNG}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/pngjs');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const errors=[];
async function assertColourTrim(badge,label){
  const todayColours=await badge.evaluate(node=>{
    const cell=node.closest('.note-cell'),count=node.querySelector('.rota-calendar-event-count');
    const originalClass=cell.className,originalStyle=cell.getAttribute('style');
    cell.classList.add('today');cell.classList.remove('custom-day-colour');
    const result=['#14263B','#FFFFFF','#FF0000'].map(ink=>{
      cell.style.setProperty('--rota-today-ink',ink);
      return{ink,text:getComputedStyle(count).color,background:getComputedStyle(count).backgroundColor};
    });
    cell.className=originalClass;
    if(originalStyle===null)cell.removeAttribute('style');else cell.setAttribute('style',originalStyle);
    return result;
  });
  for(const colours of todayColours){
    assert.equal(colours.text,'rgb(255, 255, 255)',`${label}: Today highlight ${colours.ink} must not recolour the event count.`);
    assert.equal(colours.background,'rgb(41, 78, 92)',`${label}: the count must keep its opaque dark background.`);
  }
  const metrics=await badge.evaluate(node=>{
    const colours=node.querySelector('.rota-calendar-event-colours'),drawing=node.querySelector('svg');
    const box=node.getBoundingClientRect(),trim=colours.getBoundingClientRect();
    const icon=drawing.getBoundingClientRect();
    const count=node.querySelector('.rota-calendar-event-count'),original=count.firstChild.data;
    const countFont=parseFloat(getComputedStyle(count).fontSize),countHeight=count.getBoundingClientRect().height;
    const numbersFit=['1','12','123'].every(value=>{
      count.firstChild.data=value;
      const stamp=count.getBoundingClientRect(),range=document.createRange();range.selectNodeContents(count);
      const text=range.getBoundingClientRect();
      return stamp.left>=box.left&&stamp.right<=box.right&&text.left>=stamp.left&&text.right<=stamp.right&&text.top>=stamp.top-.5&&text.bottom<=stamp.bottom+.5;
    });
    count.firstChild.data=original;
    return{width:box.width,height:box.height,trimWidth:trim.width,trimHeight:trim.height,iconWidth:icon.width,iconHeight:icon.height,countFont,countHeight,numbersFit,mask:getComputedStyle(colours).maskComposite,opaque:[node,colours,...colours.children].every(element=>getComputedStyle(element).opacity==='1')};
  });
  assert.ok(Math.abs(metrics.trimWidth-metrics.width)<1&&Math.abs(metrics.trimHeight-metrics.height)<1,`${label}: event colours must trim the whole badge, not just its bottom edge.`);
  assert.ok(metrics.mask.split(',').every(value=>value.trim()==='exclude'),`${label}: the colour trim must leave the calendar drawing unobstructed.`);
  assert.ok(metrics.opaque,`${label}: category trim colours must remain fully opaque.`);
  const glyph=label==='standard'?24:20;
  assert.equal(metrics.iconWidth,glyph,`${label}: the calendar drawing did not get larger.`);
  assert.equal(metrics.iconHeight,glyph);
  assert.equal(metrics.countFont,label==='standard'?11:9,`${label}: the count text must use the compact middle size.`);
  assert.equal(metrics.countHeight,label==='standard'?15:13);
  assert.ok(metrics.numbersFit,`${label}: single- or multi-digit counts are clipped or extend beyond the calendar badge.`);
  const png=PNG.sync.read(await badge.screenshot({animations:'disabled'}));
  const pixel=(x,y)=>[...png.data.subarray((y*png.width+x)*4,(y*png.width+x)*4+3)];
  const near=(actual,expected)=>actual.every((value,i)=>Math.abs(value-expected[i])<7);
  assert.ok(near(pixel(2,Math.floor(png.height/2)),[203,173,123]),`${label}: the first category colour is missing from the left trim.`);
  assert.ok(near(pixel(3,Math.floor(png.height/2)),[203,173,123]),`${label}: the category colour trim must be 4px thick.`);
  assert.ok(near(pixel(5,Math.floor(png.height/2)),[241,246,247]),`${label}: the trim must leave the calendar drawing area clear.`);
  assert.ok(near(pixel(png.width-3,png.height-5),[137,177,173]),`${label}: the second category colour is missing from the right trim below the count stamp.`);
  assert.ok(near(pixel(Math.floor(png.width/4),png.height-4),[203,173,123])&&near(pixel(Math.floor(png.width*3/4),png.height-4),[137,177,173]),`${label}: both category colours must continue around the thicker bottom trim.`);
}
try{
  for(const layout of ['classic','sticky'])for(const [width,readonly] of [[1440,false],[390,false],[390,true]]){
    const fixture=JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe',[join(root,'tests/test_rota_position_accounts.php')],{encoding:'utf8',env:{...process.env,ERC_ROTA_POSITION_ACCOUNTS_FIXTURE:'1',ERC_ROTA_FIXTURE_LAYOUT:layout}}));
    const page=await browser.newPage({viewport:{width,height:950}});page.on('pageerror',e=>errors.push(e.message));
    await page.route('https://event-rota.test/**',route=>route.fulfill({contentType:'text/html',body:fixture.html}));
    await page.goto('https://event-rota.test/rota');await page.addStyleTag({path:join(root,'public/assets/app.css')});
    await page.evaluate(({data,readonly})=>{
      document.body.dataset.sessionIdleMinutes='0';document.body.dataset.notificationsLive='0';
      const app=document.querySelector('#rotaApp');app.dataset.manageTeam='false';if(readonly)app.dataset.canEdit='false';
      localStorage.setItem('erc-hub-rota-view','month');localStorage.setItem('erc-hub-rota-fit-month','false');
      window.__streams=[];window.EventSource=class{constructor(url){this.url=url;this.listeners={};window.__streams.push(this);}addEventListener(name,listener){this.listeners[name]=listener;}close(){}};
      const first=data.days[0].date,second=data.days[1].date,third=data.days[2].date,fourth=data.days[3].date;
      const event={id:17,version:1,title:'Linked team briefing',all_day:true,start_time:null,end_time:null,start_date:first,end_date:second,occurrence_start:first,occurrence_end:second,occurrence_key:`17-${first.replaceAll('-','')}`,status:'confirmed',repeat_rule:'none',color:'#E7EFFB',text_color:'#254B7B',category_name:'Meeting',linked_rota:true,can_link_rota:true};
      data.day_notes={[first]:{shift_date:first,note_ends_on:second,note:'Existing note must be preserved',note_font_size_px:13}};
      data.can_view_event_calendar=true;
      const palettes=[{color:'#FFF1D0',text_color:'#8B5A13',category_name:'Visit'},{color:'#E5F4F1',text_color:'#185F59',category_name:'Meeting'},{color:'#E7EFFB',text_color:'#254B7B',category_name:'Training'}];
      data.calendar_events={[first]:[event],[second]:[event],[third]:Array.from({length:8},(_,i)=>({...event,...palettes[i%3],id:30+i,occurrence_key:`${30+i}-date`,occurrence_start:third,occurrence_end:third,title:`Additional event ${i+1}`})),[fourth]:Array.from({length:2},(_,i)=>({...event,...palettes[i],id:50+i,occurrence_key:`${50+i}-date`,occurrence_start:fourth,occurrence_end:fourth,title:`Centred calendar event ${i+1}`}))};
      window.__eventRota={data,event,first,second,third,fourth,posts:[]};
    },{data:fixture.data,readonly});
    await page.addScriptTag({path:join(root,'public/assets/app.js')});
    await page.evaluate(()=>{
      const state=window.__eventRota;window.ERCHub.toast=()=>{};
      const calendarEvent = () => ({...state.event, title:'Full briefing title in the Event Calendar', rota_title:state.event.title});
      window.ERCHub.api=async(path,options={})=>{
        if(path.startsWith('/api/rota/month?'))return{data:structuredClone(state.data)};
        if(path.startsWith('/api/rota/revision?'))return{revision:state.data.revision};
        if(path==='/api/rota/staff/temporary')return{staff:[]};
        if(path.startsWith('/api/event-calendar?'))return{data:{events:[calendarEvent()],can_manage:true,can_link_rota:true}};
        if(path==='/api/event-calendar/17/rota'){
          state.posts.push(options.body);state.event.linked_rota=options.body.linked_rota;state.event.version++;
          state.data.calendar_events[state.first]=state.event.linked_rota?[state.event]:[];
          state.data.calendar_events[state.second]=state.event.linked_rota?[state.event]:[];state.data.revision++;
          return{event:calendarEvent()};
        }
        throw new Error('Unexpected calendar/Rota fixture request '+path);
      };
    });
    await page.addScriptTag({path:join(root,'public/assets/event-calendar-shared.js')});await page.addScriptTag({path:join(root,'public/assets/rota-personal-colours.js')});await page.addScriptTag({path:join(root,'public/assets/rota.js')});
    const first=fixture.data.days[0].date,third=fixture.data.days[2].date;
    const block=page.locator(`.note-cell[data-note-row-id="0"][data-date="${first}"]`);await block.locator('.rota-calendar-summary').waitFor();
    assert.equal(await block.locator('.rota-calendar-event').count(),1,'An event spanning a note block must appear only once within that block.');
    assert.equal(await block.locator('.day-note-text').innerText(),'Existing note must be preserved');
    assert.equal(await page.locator('.note-cell:not([data-note-row-id="0"]) .rota-calendar-event').count(),0);
    assert.match(await block.locator('.rota-calendar-event').getAttribute('href'),/event=17/);
    assert.match(await block.locator('.rota-calendar-event').getAttribute('aria-label'),/Linked team briefing.*Open in Event Calendar/);
    assert.equal(await block.locator('.rota-calendar-summary .rota-calendar-event-icon').count(),1);
    assert.equal(await block.locator('.rota-calendar-summary .rota-calendar-event-count').innerText(),'1','A spanning occurrence must count once, not once per day.');
    assert.equal(await block.locator('.rota-calendar-events').isVisible(),false,'Individual grid links must stay hidden behind the summary badge.');
    const iconsOnly=page.locator(`.note-cell[data-note-row-id="0"][data-date="${fixture.data.days[3].date}"]`);
    await iconsOnly.locator('.day-note-expand-trigger').waitFor({state:'visible'});
    assert.equal(await iconsOnly.locator('.day-note-content').isVisible(),false,'An empty note button must not push calendar icons to the bottom.');
    const centred=await iconsOnly.evaluate(cell=>{
      const group=cell.querySelector('.rota-calendar-summary'),box=group.getBoundingClientRect(),cellBox=cell.getBoundingClientRect(),icon=group.querySelector('svg').getBoundingClientRect();
      const style=getComputedStyle(cell),available=cellBox.width-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight)-parseFloat(style.borderLeftWidth)-parseFloat(style.borderRightWidth);
      return{height:box.height,width:box.width,available,cellDx:Math.abs((box.left+box.right-cellBox.left-cellBox.right)/2),cellDy:Math.abs((box.top+box.bottom-cellBox.top-cellBox.bottom)/2),dx:Math.abs((icon.left+icon.right-box.left-box.right)/2),dy:Math.abs((icon.top+icon.bottom-box.top-box.bottom)/2)};
    });
    assert.equal(centred.height,32,'The calendar badge must have a fixed height, not stretch to fill the day cell.');
    assert.ok(Math.abs(centred.width-Math.min(42,centred.available))<1,'The calendar badge must have a compact fixed width, limited only by a narrower cell.');
    assert.ok(centred.cellDx<1&&centred.cellDy<1,'The fixed badge must stay centred in an otherwise empty day cell.');
    assert.ok(centred.dx<2&&centred.dy<2,'The calendar drawing is not centred in its badge.');
    const taller=await iconsOnly.evaluate(cell=>{
      const previous=cell.getAttribute('style');cell.style.height='240px';cell.style.minHeight='240px';
      const box=cell.querySelector('.rota-calendar-summary').getBoundingClientRect(),cellBox=cell.getBoundingClientRect();
      const result={height:box.height,width:box.width,dy:Math.abs((box.top+box.bottom-cellBox.top-cellBox.bottom)/2)};
      if(previous===null)cell.removeAttribute('style');else cell.setAttribute('style',previous);
      return result;
    });
    assert.ok(taller.height===32&&taller.width===centred.width&&taller.dy<1,'Increasing the notes-row height stretched or displaced the badge.');
    assert.equal(await iconsOnly.locator('.rota-calendar-summary').count(),1);
    assert.equal(await iconsOnly.locator('.rota-calendar-event-count').innerText(),'2');
    assert.equal(await iconsOnly.locator('.rota-calendar-event-colour').count(),2,'Both event category colours must appear on the single badge.');
    assert.deepEqual(await iconsOnly.locator('.rota-calendar-event-colour').evaluateAll(nodes=>nodes.map(node=>node.style.getPropertyValue('--event-bg'))),['#FFF1D0','#E5F4F1']);
    await assertColourTrim(iconsOnly.locator('.rota-calendar-summary'),'standard');
    await iconsOnly.locator('.rota-calendar-summary').click();
    await page.locator('.day-note-reader:not([hidden])').waitFor();
    assert.equal(await page.locator('.day-note-reader .rota-calendar-event').count(),2,'Three dots must expand even when both icons fit.');
    assert.equal(await page.locator('.day-note-reader .rota-calendar-event-label').first().isVisible(),true,'Expanded events lost their full linked text.');
    assert.equal(await page.locator('.day-note-reader .rota-calendar-event-label').first().innerText(),'Centred calendar event 1');
    assert.equal(await iconsOnly.locator('.day-note-expand-trigger').getAttribute('aria-expanded'),'true','The badge and three-dot control must share their expanded state.');
    await page.locator('.day-note-reader-close').click();
    const crowded=page.locator(`.note-cell[data-note-row-id="0"][data-date="${third}"]`);
    assert.equal(await crowded.locator('.rota-calendar-summary').count(),1,'A crowded day must not generate multiple preview icons.');
    assert.equal(await crowded.locator('.rota-calendar-event-count').innerText(),'8');
    assert.equal(await crowded.locator('.rota-calendar-event-colour').count(),3,'Repeated colours should share a segment, without losing the total count.');
    await crowded.locator('.day-note-expand-trigger').waitFor({state:'visible'});await crowded.locator('.day-note-expand-trigger').click();
    await page.locator('.day-note-reader:not([hidden])').waitFor();assert.equal(await page.locator('.day-note-reader .rota-calendar-event').count(),8,'Full day details must retain every linked event.');
    assert.notEqual(await page.locator('.day-note-reader .rota-calendar-event-label').first().evaluate(node=>getComputedStyle(node).whiteSpace),'nowrap','Expanded previews must allow full event titles to wrap normally.');
    await page.locator('.day-note-reader-close').click();
    if(!readonly){
      await block.locator('.day-note-content').click();await page.locator('[data-day-note-dialog]').waitFor({state:'visible'});
      await page.locator('[data-day-note-form] [name=note]').fill('Unsaved day note');
      await page.locator('[data-rota-calendar-settings] > summary').click();
      const toggle=page.locator('[data-rota-calendar-list] input[type=checkbox]');await toggle.waitFor();assert.equal(await toggle.isChecked(),true);
      const linkedLabel = page.locator('[data-rota-calendar-list] .rota-calendar-event-label');
      assert.equal(await linkedLabel.textContent(),'Linked team briefing','Day Settings must show the Rota Title for a linked event.');
      await toggle.uncheck();await page.waitForFunction(()=>window.__eventRota.posts.length===1&&!document.querySelector('[data-rota-calendar-list] input').disabled);
      assert.equal(await linkedLabel.textContent(),'Full briefing title in the Event Calendar');
      assert.equal(await block.locator('.rota-calendar-event').count(),0);
      assert.equal(await page.locator('[data-day-note-form] [name=note]').inputValue(),'Unsaved day note','Linking an event overwrote unsaved Day Settings.');
      await toggle.check();await page.waitForFunction(()=>window.__eventRota.posts.length===2&&!document.querySelector('[data-rota-calendar-list] input').disabled);
      assert.equal(await linkedLabel.textContent(),'Linked team briefing');
      await page.locator('[data-day-note-dialog] .dialog-close').click();
      // The existing Rota live stream, not a second calendar poller, refreshes linked events.
      await page.evaluate(()=>{const s=window.__eventRota;s.event.title='Updated linked briefing';s.data.calendar_events[s.first]=[s.event];s.data.calendar_events[s.second]=[s.event];s.data.revision++;window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});});
      await page.waitForFunction(date=>document.querySelector(`.note-cell[data-note-row-id="0"][data-date="${date}"] .rota-calendar-summary`)?.title.includes('Updated linked briefing'),first);
      assert.equal(await block.locator('.day-note-text').innerText(),'Existing note must be preserved');
    }
    if(width===1440&&!readonly)await page.screenshot({path:join(root,'tmp',`event-calendar-rota-${layout}.png`)});
    await page.locator('[data-fit-month]').click();
    await page.waitForFunction(()=>document.querySelector('#rotaApp').classList.contains('rota-fit-month'));
    const preview=crowded.locator('.rota-calendar-summary');
    const fitted=await preview.evaluate(link=>{
      const icon=link.querySelector('.rota-calendar-event-icon');
      const box=link.getBoundingClientRect(),group=link.parentElement.getBoundingClientRect(),iconBox=icon.getBoundingClientRect();
      const count=link.querySelector('.rota-calendar-event-count').getBoundingClientRect();
      return{height:box.height,width:box.width,groupWidth:group.width,iconFits:iconBox.left>=box.left&&iconBox.right<=box.right&&iconBox.top>=box.top&&iconBox.bottom<=box.bottom,countFits:count.left>=box.left&&count.right<=box.right&&count.top>=box.top&&count.bottom<=box.bottom,hasFullTitle:link.title.includes('Additional event 1')};
    });
    assert.ok(fitted.iconFits&&fitted.countFits&&fitted.hasFullTitle,'The fitted badge lost its icon/count or clipped its contents.');
    assert.ok(fitted.height===26&&fitted.width<=32,'Fit Month must keep the badge compact instead of stretching it to the cell.');
    await assertColourTrim(iconsOnly.locator('.rota-calendar-summary'),'fitted');
    assert.equal(await block.locator('.rota-calendar-summary .rota-calendar-event-icon').evaluate(icon=>{const glyph=icon.getBoundingClientRect(),group=icon.closest('.rota-calendar-summary').getBoundingClientRect();return glyph.top>=group.top-1&&glyph.bottom<=group.bottom+1;}),true,'The calendar badge must not clip its icon when a cell also contains a daily note.');
    await iconsOnly.locator('.day-note-expand-trigger').waitFor({state:'visible'});
    await iconsOnly.locator('.day-note-expand-trigger').click();
    await page.locator('.day-note-reader:not([hidden])').waitFor();
    assert.equal(await page.locator('.day-note-reader .rota-calendar-event-label').first().isVisible(),true,'Fit Month must keep full linked titles in the three-dot reader.');
    await page.locator('.day-note-reader-close').click();
    await page.locator('.day-note-reader').waitFor({state:'hidden'});
    // A live count/colour update must retain the focused badge and open reader.
    await iconsOnly.locator('.rota-calendar-summary').click();
    await page.evaluate(()=>{
      const s=window.__eventRota;window.__calendarSummary=document.querySelector(`.note-cell[data-date="${s.fourth}"] .rota-calendar-summary`);
      window.__twoEvents=structuredClone(s.data.calendar_events[s.fourth]);
      s.data.calendar_events[s.fourth]=[s.data.calendar_events[s.fourth][0]];s.data.revision++;
      window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});
    });
    await page.waitForFunction(()=>document.querySelector(`.note-cell[data-date="${window.__eventRota.fourth}"] .rota-calendar-event-count`)?.textContent==='1');
    assert.equal(await iconsOnly.locator('.rota-calendar-summary').evaluate(node=>node===window.__calendarSummary),true,'Live updates replaced the badge instead of patching it.');
    assert.equal(await iconsOnly.locator('.rota-calendar-event-colour').count(),1);
    assert.equal(await iconsOnly.locator('.rota-calendar-summary').getAttribute('aria-expanded'),'true');
    assert.equal(await page.locator('.day-note-reader .rota-calendar-event').count(),1,'An open reader retained an unlinked event.');
    await page.evaluate(()=>{const s=window.__eventRota;s.data.calendar_events[s.fourth]=window.__twoEvents;s.data.revision++;window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});});
    await page.waitForFunction(()=>document.querySelector(`.note-cell[data-date="${window.__eventRota.fourth}"] .rota-calendar-event-count`)?.textContent==='2');
    assert.equal(await iconsOnly.locator('.rota-calendar-summary').evaluate(node=>node===window.__calendarSummary&&node.style.getPropertyValue('--event-bg')===''),true,'Changing from one colour back to multiple colours retained stale styling or replaced the badge.');
    assert.equal(await iconsOnly.locator('.rota-calendar-event-colour').count(),2);
    await page.evaluate(()=>{const s=window.__eventRota;s.data.calendar_events[s.fourth]=[];s.data.revision++;window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});});
    await iconsOnly.locator('.rota-calendar-summary').waitFor({state:'detached'});
    await page.locator('.day-note-reader').waitFor({state:'hidden'});
    await page.evaluate(()=>{const s=window.__eventRota;s.data.calendar_events[s.fourth]=window.__twoEvents;s.data.revision++;window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});});
    await page.waitForFunction(()=>document.querySelector(`.note-cell[data-date="${window.__eventRota.fourth}"] .rota-calendar-event-count`)?.textContent==='2');
    const edgeCases=await page.evaluate(()=>{
      const source=window.__twoEvents[0],events=window.ERCHub.events;
      const many=events.rotaSummary(Array.from({length:12},()=>({...source,color:'#fff1d0'})));
      const safe=events.rotaSummary([{...source,color:'red; background-image:url(unsafe)',text_color:'invalid',title:'<img src=x onerror=alert(1)>'}]);
      return{empty:events.rotaSummary([]),manyCount:many.querySelector('.rota-calendar-event-count').textContent,manySegments:many.querySelectorAll('.rota-calendar-event-colour').length,safeBackground:safe.querySelector('.rota-calendar-event-colour').style.getPropertyValue('--event-bg'),safeInk:safe.querySelector('.rota-calendar-event-colour').style.getPropertyValue('--event-ink'),images:safe.querySelectorAll('img').length};
    });
    assert.deepEqual(edgeCases,{empty:null,manyCount:'12',manySegments:1,safeBackground:'#E8F4F1',safeInk:'#174F49',images:0});
    if(width===1440&&!readonly)await page.screenshot({path:join(root,'tmp',`event-calendar-rota-${layout}-fitted.png`)});
    if(width===1440&&layout==='classic'){
      await page.evaluate(()=>{
        const s=window.__eventRota;
        s.data.can_view_event_calendar=false;
        s.data.revision++;
        window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});
      });
      await iconsOnly.locator('div.rota-calendar-event').first().waitFor({state:'attached'});
      assert.equal(await iconsOnly.locator('.rota-calendar-event-count').innerText(),'2');
      await iconsOnly.locator('.rota-calendar-summary').click();
      const reader=page.locator('.day-note-reader:not([hidden])');
      await reader.waitFor();
      assert.equal(await reader.locator('.rota-calendar-event').count(),2);
      assert.equal(await reader.locator('a[href*="/tools/event-calendar"]').count(),0);
      await reader.getByText('Centred calendar event 1').click();
      assert.equal(new URL(page.url()).pathname,'/rota');
      await reader.locator('.day-note-reader-close').click();
      await block.locator('.day-note-content').click();
      await page.locator('[data-day-note-dialog]').waitFor();
      assert.equal(await page.locator('[data-rota-calendar-settings]').isVisible(),false,'Calendar Off must hide the calendar management section on the Rota.');
      await page.locator('[data-day-note-dialog] .dialog-close').click();
      await page.evaluate(()=>{
        const s=window.__eventRota;
        s.data.can_view_stripped_event_calendar=true;
        s.data.revision++;
        window.__streams.find(source=>source.url.includes('/api/rota/stream')).listeners.rota({data:JSON.stringify({revision:s.data.revision})});
      });
      await iconsOnly.locator('a.rota-calendar-event').first().waitFor({state:'attached'});
      await iconsOnly.locator('.rota-calendar-summary').click();
      await reader.waitFor();
      const limitedLink = reader.locator('a.rota-calendar-event').first();
      assert.match(await limitedLink.getAttribute('href'), /\/tools\/event-calendar\?date=\d{4}-\d{2}-\d{2}&event=\d+$/);
      await reader.locator('.day-note-reader-close').click();
    }
    await page.close();
  }
  assert.deepEqual(errors,[]);console.log('Rota Event Calendar integration: one counted/colour-segmented badge, persistent three-dot/full linked-text reader, classic/sticky, standard/Fit Month, desktop/mobile/read-only, note-block deduplication, preserved notes and stable live count/colour updates passed.');
}finally{await browser.close();}

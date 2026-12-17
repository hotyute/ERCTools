import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {mkdtemp,rm,rmdir} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const folder=await mkdtemp(join(tmpdir(),'erc-event-calendar-'));
const database=join(folder,'events.sqlite');
const php='D:/Tools/php-8.5.11/php.exe';
execFileSync(php,[join(root,'tests/event-calendar-fixture.php')],{env:{...process.env,ERC_EVENT_TEST_DB:database,ERC_EVENT_BROWSER_FIXTURE:'1',ERC_EVENT_FIXTURE_JSON:'1'}});
const port=18937,url=`http://127.0.0.1:${port}`;
const server=spawn(php,['-S',`127.0.0.1:${port}`,'-t','public','tests/event-calendar-router.php'],{cwd:root,env:{...process.env,ERC_EVENT_TEST_DB:database},stdio:'pipe',windowsHide:true});
let serverOutput='';server.stderr.on('data',chunk=>serverOutput+=chunk);
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const errors=[];
const refresh=page=>page.locator('[data-event-calendar]').evaluate(node=>node.dispatchEvent(new CustomEvent('erc:live-update')));
async function bounds(page,selector){return page.locator(selector).evaluate(node=>{const r=node.getBoundingClientRect();return r.left>=-1&&r.right<=innerWidth+1&&r.top>=-1&&r.bottom<=innerHeight+1;});}
function calendarFits(page) {
  return page.locator('[data-event-calendar]').evaluate(calendar => {
    const bounds = calendar.getBoundingClientRect();
    return bounds.left >= -1 && bounds.right <= innerWidth + 1 && calendar.scrollWidth <= calendar.clientWidth + 1;
  });
}
async function clickDayBox(page, day) {
  const cell = page.locator(`[data-live-key="day:${day}"]`);
  const {height} = await cell.boundingBox();
  await cell.click({position: {x: 2, y: Math.floor(height) - 4}});
}
const settled=page=>page.waitForFunction(()=>document.getAnimations().every(animation=>animation.playState!=='running'||animation.effect?.getComputedTiming().iterations===Infinity));
async function tabAlignment(page,view){
  await settled(page);
  const aligned=await page.locator('[data-event-view-tabs]').evaluate((tabs,view)=>{
    const active=tabs.querySelector(`[data-event-set-view="${view}"]`),button=active.getBoundingClientRect(),indicator=tabs.querySelector('[data-event-view-indicator]').getBoundingClientRect();
    return active.getAttribute('aria-selected')==='true'&&active.tabIndex===0&&Math.abs(button.left-indicator.left)<1&&Math.abs(button.width-indicator.width)<1;
  },view);
  assert.ok(aligned,`${view}: the animated view highlight is not aligned with its active button.`);
}

async function createWhileCalendarRefreshes() {
  const context = await browser.newContext({viewport: {width: 1440, height: 900}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const page = await context.newPage();
  page.on('pageerror', error => errors.push(error.message));
  const seeded = await context.request.post(url + '/api/event-calendar', {
    data: {title: 'Existing grid event', start_date: '2027-06-15', end_date: '2027-06-15'},
  });
  assert.equal(seeded.ok(), true);
  const {event: existing} = await seeded.json();
  await page.goto(url + '/tools/event-calendar?date=2027-06-14&view=month');
  await page.locator('.event-month-grid').waitFor();
  const editor = page.locator('[data-event-editor]');
  const detail = page.locator('[data-event-detail]');
  const newEvent = page.locator('[data-event-new]');
  const save = editor.locator('[data-event-save]');
  const title = editor.locator('[name=title]');
  const start = editor.locator('[name=start_date]');
  const grid = page.locator('[data-event-content]');
  const addOnDay = day => grid.locator(`[data-event-add-date="${day}"]`);
  const calendarRead = request => request.method() === 'GET' && new URL(request.url()).pathname === '/api/event-calendar';

  let releaseRead;
  const pendingRead = new Promise(resolve => { releaseRead = resolve; });
  let releaseDetail;
  const pendingDetail = new Promise(resolve => { releaseDetail = resolve; });
  const detailPath = `/api/event-calendar/${existing.id}`;
  let readHeld = false;
  await page.route(requestUrl => requestUrl.pathname === '/api/event-calendar' && requestUrl.searchParams.has('from'), async route => {
    if (!readHeld && calendarRead(route.request())) {
      readHeld = true;
      await pendingRead;
    }
    await route.continue();
  });
  await page.route(requestUrl => requestUrl.pathname === detailPath, async route => {
    await pendingDetail;
    await route.continue();
  });
  async function saveNewEvent(name, day, linked = false) {
    await editor.waitFor({state: 'visible'});
    assert.equal(await title.inputValue(), '');
    assert.equal(await start.inputValue(), day);
    assert.equal(await save.isEnabled(), true);
    await title.fill(name);
    assert.equal(await editor.locator('[name=linked_rota]').isChecked(), false);
    if (linked) await editor.locator('[data-event-rota-link]').click();
    await save.click();
    await editor.waitFor({state: 'hidden'});
  }
  async function openGridEvent(name) {
    await grid.getByRole('button', {name: new RegExp(name)}).click({timeout: 5000});
    await detail.getByRole('heading', {name, exact: true}).waitFor({timeout: 5000});
    await detail.locator('.event-detail-fields').waitFor({timeout: 5000});
    await detail.getByRole('button', {name: 'Close event', exact: true}).click();
  }
  async function clickDayAdd(day) {
    await newEvent.hover();
    const button = addOnDay(day);
    await settled(page);
    assert.equal(await button.evaluate(node => getComputedStyle(node).opacity), '0', 'The date-cell + should be hidden until the day is hovered or focused.');
    await grid.locator(`[data-live-key="day:${day}"]`).hover();
    await settled(page);
    assert.equal(await button.evaluate(node => getComputedStyle(node).opacity), '1', 'Hovering a date cell should reveal its +.');
    await button.click();
  }

  try {
    await clickDayAdd('2027-06-14');
    const readStarted = page.waitForRequest(calendarRead, {timeout: 5000});
    await saveNewEvent('Refresh test first entry', '2027-06-14', true);
    await readStarted;
    const detailRequested = page.waitForRequest(request => new URL(request.url()).pathname === detailPath, {timeout: 5000});
    await grid.getByRole('button', {name: /Existing grid event/}).click({timeout: 5000});
    await detailRequested;
    assert.equal(await page.locator('[data-event-date]').inputValue(), '2027-06-14', 'Opening a grid event also selected its date.');
    await detail.getByText('Loading event…', {exact: true}).waitFor({timeout: 2500});
    const detailResponse = page.waitForResponse(response => new URL(response.url()).pathname === detailPath);
    await detail.getByRole('button', {name: 'Close event', exact: true}).click();
    releaseDetail();
    await (await detailResponse).finished();
    await settled(page);
    assert.equal(await detail.isVisible(), false, 'A late response must not reopen a closed event.');
    await openGridEvent('Existing grid event');
    await newEvent.click();
    await editor.waitFor({state: 'visible'});
    await editor.getByRole('button', {name: 'Cancel', exact: true}).click();
    await clickDayAdd('2027-06-16');
    await saveNewEvent('Refresh test second entry', '2027-06-16');
    await openGridEvent('Refresh test second entry');
    await page.getByRole('button', {name: 'Next period'}).click();
    await page.waitForFunction(() => document.querySelector('[data-event-period]').textContent === 'July 2027');
    await clickDayAdd('2027-07-14');
    await saveNewEvent('Refresh test third entry', '2027-07-14');
    await openGridEvent('Refresh test third entry');
    const response = await context.request.get(url + '/api/event-calendar?from=2027-06-01&to=2027-07-31');
    const {data} = await response.json();
    assert.deepEqual(data.events.filter(event => event.title.startsWith('Refresh test')).map(event => [event.title, event.start_date, event.linked_rota]), [
      ['Refresh test first entry', '2027-06-14', true],
      ['Refresh test second entry', '2027-06-16', false],
      ['Refresh test third entry', '2027-07-14', false],
    ]);
  } finally {
    releaseRead();
    releaseDetail();
    await page.unrouteAll({behavior: 'wait'});
    await context.close();
  }
}

try{
  for(let retry=0;retry<30;retry++){try{const response=await fetch(url+'/api/event-calendar');if(response.ok)break;}catch{}await new Promise(resolve=>setTimeout(resolve,100));}
  await createWhileCalendarRefreshes();
  for(const [width,motion] of [[1440,'no-preference'],[390,'no-preference'],[320,'reduce']]){
    const context=await browser.newContext({viewport:{width,height:900},reducedMotion:motion,extraHTTPHeaders:{'X-Test-User':'1'}});
    const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
    await page.addInitScript(()=>{
      const original=Element.prototype.animate;window.__calendarMotions=[];
      Element.prototype.animate=function(frames,options){
        if(this.matches('.event-view-indicator,.event-calendar-content,.event-day-stamp strong,.event-card,.event-day-empty,.event-editor-dialog,.event-detail-dialog,.event-categories-dialog,[data-event-times],[data-event-rota-title]'))window.__calendarMotions.push(this.className);
        return original.call(this,frames,options);
      };
    });
    await page.goto(url+'/tools/event-calendar?date=2026-10-22');
    await page.locator('.event-month-grid').waitFor();
    await page.waitForFunction(()=>!document.body.classList.contains('workspace-nav-transitioning'));
    assert.equal(await page.locator('.event-day').count(),35);
    assert.equal(await page.locator('body').evaluate(body=>body.classList.contains('workspace-nav-horizontal')),width>900,'Calendar should reuse horizontal navigation on desktop and the responsive sidebar on mobile.');
    assert.ok(await calendarFits(page), `Calendar content spills outside a ${width}px viewport.`);
    await tabAlignment(page,'month');
    const actionsAligned=await page.locator('.event-calendar-intro .page-intro-actions .button').evaluateAll(buttons=>buttons.filter(button=>button.getClientRects().length).every(button=>{
      const box=button.getBoundingClientRect(),icon=button.querySelector('svg').getBoundingClientRect(),text=button.querySelector('span').getBoundingClientRect();
      return box.height>=36&&Math.abs((icon.top+icon.bottom-text.top-text.bottom)/2)<1;
    }));
    assert.ok(actionsAligned,'Calendar action icons/text or button heights are misaligned.');
    await page.screenshot({path:join(root,'tmp',`event-calendar-${width}.png`),fullPage:true});
    await clickDayBox(page, '2026-11-01');
    await page.waitForFunction(()=>document.querySelector('[data-event-period]').textContent==='November 2026');
    assert.equal(await page.locator('[data-event-date]').inputValue(), '2026-11-01');
    await page.locator('[data-event-date]').fill('2026-10-22');await page.locator('[data-event-date]').dispatchEvent('change');
    await page.waitForFunction(()=>document.querySelector('[data-event-period]').textContent==='October 2026');
    await page.locator('[data-event-set-view="week"]').click();
    await page.waitForFunction(()=>document.querySelectorAll('.event-day').length===7);
    await tabAlignment(page,'week');
    await clickDayBox(page, '2026-10-24');
    assert.equal(await page.locator('[data-event-date]').inputValue(), '2026-10-24');
    await page.locator('.event-day-number[data-event-pick="2026-10-22"]').press('Enter');
    assert.equal(await page.locator('[data-event-date]').inputValue(), '2026-10-22');
    await page.locator('[data-event-set-view="week"]').press('ArrowRight');
    await page.locator('.event-agenda-day').first().waitFor();
    await tabAlignment(page,'agenda');
    await page.locator('[data-event-search]').fill('Team briefing');
    await page.locator('.event-calendar-content [data-event-open="1"]').click();
    await page.locator('[data-event-detail]').waitFor({state:'visible'});
    assert.equal(await bounds(page,'[data-event-detail]'),true,'Event detail popup is outside viewport.');
    await page.locator('[data-event-action="edit"]').click();
    const editor=page.locator('[data-event-editor]');await editor.waitFor({state:'visible'});
    await settled(page);
    assert.equal(await bounds(page,'[data-event-editor]'),true,'Event editor popup is outside viewport.');
    await editor.locator('[name=description]').fill('Unsaved draft must survive a live update');
    await refresh(page);
    assert.equal(await editor.locator('[name=description]').inputValue(),'Unsaved draft must survive a live update');
    await editor.locator('[data-dialog-close]').last().click();
    await page.locator('[data-event-search]').fill('');
    await page.locator('[data-event-new]').click();
    await settled(page);
    const controlsAligned=await editor.evaluate(dialog=>{
      const buttons=[...dialog.querySelectorAll('.event-dialog-actions .button')].map(button=>button.getBoundingClientRect());
      const start=dialog.querySelector('[name=start_date]').getBoundingClientRect(),end=dialog.querySelector('[name=end_date]').getBoundingClientRect();
      const twoColumns=getComputedStyle(dialog.querySelector('.form-grid')).gridTemplateColumns.split(' ').length===2;
      const fields=['title','location','description'].map(name=>dialog.querySelector(`[name=${name}]`));
      return Math.abs(buttons[0].top-buttons[1].top)<1&&Math.abs(buttons[0].height-buttons[1].height)<1
        &&(!twoColumns||Math.abs(start.top-end.top)<1)&&fields.every(field=>parseFloat(getComputedStyle(field).borderRadius)>=8&&field.getBoundingClientRect().height>=40);
    });
    assert.ok(controlsAligned,'Event editor actions, date fields or standalone fields are not consistently aligned/styled.');
    await page.screenshot({path:join(root,'tmp',`event-calendar-editor-${width}.png`)});
    await editor.locator('[data-event-repeat-details] > summary').click();
    const repeat = editor.locator('[name=repeat_rule]');
    const avoidWeekends = editor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'});
    const avoidBankHolidays = editor.getByRole('checkbox', {name: 'Do Not Fall on Bank Holidays'});
    const shiftMissingDates = editor.getByRole('checkbox', {name: 'Adjust for Missing Dates'});
    const direction = editor.getByLabel('Move Direction');
    const weekday = editor.getByLabel('Move To');
    assert.equal(await avoidWeekends.isVisible(), false);
    for (const frequency of ['daily', 'weekly', 'monthly', 'yearly']) {
      await repeat.selectOption(frequency);
      assert.equal(await avoidWeekends.isVisible(), true);
      assert.equal(await avoidBankHolidays.isVisible(), true);
      assert.equal(await shiftMissingDates.isVisible(), ['monthly', 'yearly'].includes(frequency));
    }
    assert.equal(await editor.locator('[name=repeat_until]').isVisible(),true,'Repeat dates did not reveal with the repeat schedule.');
    assert.equal(await editor.locator('[name=repeat_until]').evaluate(field=>field.required),true);
    assert.equal(await direction.isDisabled(), true);
    await shiftMissingDates.check();
    assert.equal(await direction.inputValue(), 'forward');
    assert.equal(await weekday.isVisible(), false);
    await editor.getByText('Missing dates move to the first day of the next month.', {exact: true}).waitFor();
    await shiftMissingDates.uncheck();
    await avoidBankHolidays.check();
    await editor.getByText('Bank Holiday starts move to the next available weekday.', {exact: true}).waitFor();
    await avoidBankHolidays.uncheck();
    assert.equal(await direction.isDisabled(), true);
    await avoidWeekends.check();
    assert.equal(await direction.inputValue(), 'forward');
    assert.equal(await weekday.inputValue(), '');
    await direction.selectOption('backward');
    await editor.getByText('Weekend starts move to the previous Friday.', {exact: true}).waitFor();
    await weekday.selectOption('3');
    await editor.getByText('Weekend starts move to the previous Wednesday.', {exact: true}).waitFor();
    await repeat.selectOption('none');
    assert.equal(await editor.locator('[name=repeat_until]').isDisabled(),true,'A hidden repeat date is still blocking validation.');
    assert.equal(await weekday.isDisabled(), true);
    assert.equal(await avoidWeekends.isVisible(), false);
    assert.equal(await avoidBankHolidays.isVisible(), false);
    assert.equal(await shiftMissingDates.isVisible(), false);
    await editor.locator('[data-event-repeat-details] > summary').click();
    await editor.locator('[name=title]').fill(`Browser event ${width}`);
    await editor.locator('[name=start_date]').fill('2026-10-26');await editor.locator('[name=end_date]').fill('2026-10-27');
    await editor.locator('[name=location]').fill('Example control room');
    await editor.locator('[name=description]').fill('Formatted description\nSecond line');
    const titleFormat=editor.locator('[data-event-text-format="title"]'),descriptionFormat=editor.locator('[data-event-text-format="description"]');
    assert.equal(await titleFormat.getAttribute('open'),null);
    assert.equal(await descriptionFormat.getAttribute('open'),null);
    await titleFormat.locator('summary').click();
    const titleColour = titleFormat.getByRole('button', {name:'Title Text Colour',exact:true});
    assert.equal(await titleColour.isDisabled(),true,'Inherited category colours must keep the palette disabled.');
    await titleFormat.locator('[data-format-inherit-colour]').uncheck();
    await titleColour.click();
    const titlePalette=titleFormat.getByRole('dialog',{name:'Title Text Colour palette',exact:true});
    await titlePalette.waitFor();
    assert.equal(await titlePalette.locator('[data-colour-palette-value]').count(),12);
    await titlePalette.getByRole('button',{name:'Red',exact:true}).click();
    assert.equal(await titleFormat.locator('[name=event_title_text_color]').inputValue(),'#ff0000');
    await titleColour.click();
    await titlePalette.getByRole('button', { name: 'Default colour' }).click();
    assert.equal(await titleFormat.locator('[data-format-inherit-colour]').isChecked(), true);
    assert.equal(await titleColour.isDisabled(), true);
    await titleFormat.locator('[data-format-inherit-colour]').uncheck();
    await titleColour.click();
    await titlePalette.locator('input[type=color]').fill('#a1324b');
    await titlePalette.waitFor({state:'hidden'});
    await titleFormat.locator('input[type=number]').fill('24');
    await titleFormat.locator('[name=event_title_bold]').locator('..').click();
    await titleFormat.locator('[name=event_title_underline]').locator('..').click();
    await titleFormat.locator('select').selectOption('center');
    await descriptionFormat.locator('summary').click();
    await descriptionFormat.locator('input[type=number]').fill('16');
    await descriptionFormat.locator('[name=event_description_italic]').locator('..').click();
    await descriptionFormat.locator('select').selectOption('right');
    const titlePreview=await titleFormat.locator('[data-text-format-preview]').evaluate(node=>({size:getComputedStyle(node).fontSize,colour:getComputedStyle(node).color,align:getComputedStyle(node).textAlign}));
    assert.deepEqual(titlePreview,{size:'24px',colour:'rgb(161, 50, 75)',align:'center'});
    const formatBounds=await editor.locator('[data-text-format-controls]').evaluateAll(nodes=>nodes.every(node=>node.scrollWidth<=node.clientWidth+1));
    assert.ok(formatBounds,'Formatting controls overflow on mobile');
    const frame=await editor.evaluate(dialog=>{const outer=dialog.getBoundingClientRect(),head=dialog.querySelector('.dialog-head').getBoundingClientRect(),foot=dialog.querySelector('.dialog-foot').getBoundingClientRect();return {scroll:dialog.scrollTop,headInside:head.top>=outer.top,footerInside:foot.bottom<=outer.bottom+1,bottomGap:outer.bottom-foot.bottom};});
    assert.ok(frame.scroll===0&&frame.headInside&&frame.footerInside&&frame.bottomGap<3,`Expanded formatting broke popup scrolling: ${JSON.stringify(frame)}`);
    await settled(page);await page.screenshot({path:join(root,'tmp',`event-calendar-formatting-${width}.png`)});
    assert.equal(await editor.locator('[name=linked_rota]').isChecked(),false,'New events must not require a Rota link.');
    const rotaTitle = editor.getByLabel('Rota Title', {exact:true});
    const useEventTitle = editor.getByRole('checkbox', {name:'Same as Event Title',exact:true});
    assert.equal(await rotaTitle.isVisible(),false,'A calendar-only event exposed the Rota Title.');
    await editor.locator('[data-event-save]').click();await editor.waitFor({state:'hidden'});
    await page.locator('.event-calendar-content .event-card strong').filter({hasText:`Browser event ${width}`}).first().waitFor();
    let overview=(await(await context.request.get(url+'/api/event-calendar?from=2026-10-01&to=2026-10-31')).json()).data;
    let event=overview.events.find(event=>event.title===`Browser event ${width}`);assert.ok(event);
    assert.equal(event.text_format.title.font_size_px,24);assert.equal(event.text_format.title.is_bold,false);
    assert.equal(event.text_format.description.is_italic,true);assert.equal(event.text_format.description.text_align,'right');
    const titleStyle=await page.locator(`.event-calendar-content [data-event-open="${event.id}"] strong`).first().evaluate(node=>({size:getComputedStyle(node).fontSize,colour:getComputedStyle(node).color,align:getComputedStyle(node).textAlign}));
    assert.deepEqual(titleStyle,titlePreview,'Saved calendar card differs from formatting preview');
    let days=(await(await context.request.get(url+'/api/test/rota-days?from=2026-10-26&to=2026-10-27')).json()).days;
    assert.equal(event.linked_rota,false,'A calendar-only event was linked automatically.');
    assert.equal(Object.values(days).flat().some(item=>item.id===event.id),false,'A calendar-only event appeared on the Rota.');
    // Timed events also save without a link: both unchecked flags must survive INSERT/UPDATE.
    await page.locator('.event-calendar-content .event-card').filter({hasText:`Browser event ${width}`}).first().click();
    await page.locator('[data-event-action="edit"]').click();
    assert.equal(await titleFormat.locator('input[type=number]').inputValue(),'24','Editing lost title formatting');
    assert.equal(await descriptionFormat.locator('input[type=number]').inputValue(),'16','Editing lost description formatting');
    await editor.locator('[name=all_day]').uncheck();
    await editor.locator('[name=start_time]').fill('09:00');await editor.locator('[name=end_time]').fill('10:00');
    await editor.locator('[data-event-save]').click();await editor.waitFor({state:'hidden'});
    event=(await(await context.request.get(url+`/api/event-calendar/${event.id}`)).json()).event;
    assert.equal(event.all_day,false);assert.equal(event.linked_rota,false);assert.equal(event.start_time,'09:00');
    await page.locator('.event-calendar-content .event-card').filter({hasText:`Browser event ${width}`}).first().click();
    await page.locator('[data-event-action="edit"]').click();
    await editor.locator('.event-rota-switch').click();assert.equal(await editor.locator('[name=linked_rota]').isChecked(),true);
    await rotaTitle.waitFor();
    assert.equal(await page.evaluate(()=>window.__calendarMotions.includes('event-rota-title')),motion!=='reduce','Rota Title must animate unless reduced motion is enabled.');
    assert.ok(await useEventTitle.isChecked() && await rotaTitle.isDisabled());
    assert.equal(await rotaTitle.inputValue(),`Browser event ${width}`);
    await editor.locator('[name=title]').fill('Updated while editing');
    assert.equal(await rotaTitle.inputValue(),'Updated while editing','The default must follow the current event title.');
    await editor.locator('[name=title]').fill(`Browser event ${width}`);
    await useEventTitle.uncheck();
    assert.equal(await rotaTitle.evaluate(node=>node.validity.valueMissing),true,'A separate title must be supplied when the checkbox is off.');
    await rotaTitle.fill(`Short Rota title ${width}`);
    await useEventTitle.check();
    assert.equal(await rotaTitle.inputValue(),`Browser event ${width}`);
    await useEventTitle.uncheck();
    assert.equal(await rotaTitle.inputValue(),`Short Rota title ${width}`,'Toggling the checkbox must preserve the draft title.');
    if (width===390) await page.screenshot({path:join(root,'tmp','event-calendar-rota-title-390.png')});
    await editor.locator('[data-event-save]').click();await editor.waitFor({state:'hidden'});
    event=(await(await context.request.get(url+`/api/event-calendar/${event.id}`)).json()).event;
    assert.equal(event.linked_rota,true);
    assert.equal(event.rota_title,`Short Rota title ${width}`);
    days=(await(await context.request.get(url+'/api/test/rota-days?from=2026-10-26&to=2026-10-27')).json()).days;
    for (const day of ['2026-10-26','2026-10-27']) {
      assert.equal(days[day].find(item=>item.id===event.id)?.title,`Short Rota title ${width}`);
    }
    // A second user's live view must see the real repository update without a page refresh.
    const peer=await browser.newContext({viewport:{width,height:900},extraHTTPHeaders:{'X-Test-User':'2'}});
    const other=await peer.newPage();other.on('pageerror',e=>errors.push(e.message));await other.goto(url+'/tools/event-calendar?date=2026-10-26');
    assert.equal(await other.locator('[data-event-new]').count(),0);assert.equal(await other.locator('[data-event-categories]').count(),0);
    const renamed=await(await context.request.post(url+`/api/event-calendar/${event.id}`,{data:{version:event.version,title:`Updated event ${width}`}})).json();assert.equal(renamed.ok,true);
    await refresh(other);await other.locator('.event-day-panel .event-card strong').filter({hasText:`Updated event ${width}`}).first().waitFor();
    const denied=await other.request.post(url+`/api/event-calendar/${event.id}`,{data:{version:renamed.event.version,title:'Not permitted'}});assert.equal(denied.status(),422);
    await other.locator('.event-day-panel .event-card').filter({hasText:`Updated event ${width}`}).first().click();await other.locator('[data-event-detail]').waitFor({state:'visible'});
    assert.equal(await other.locator('.event-detail-description p').evaluate(node=>getComputedStyle(node).fontStyle),'italic','Receiving view lost description formatting');
    assert.equal(await other.locator('.event-detail-description p').evaluate(node=>getComputedStyle(node).textAlign),'right');
    assert.equal(await other.locator('#event-detail-title').evaluate(node=>getComputedStyle(node).fontSize),'24px');
    assert.equal(await other.locator('[data-event-action]').count(),0,'View-only staff gained edit actions.');
    await peer.close();
    await refresh(page);await page.locator('.event-calendar-content .event-card').filter({hasText:`Updated event ${width}`}).first().click();
    await page.locator('[data-event-action="edit"]').click();
    assert.equal(await useEventTitle.isChecked(),false);
    assert.equal(await rotaTitle.inputValue(),`Short Rota title ${width}`);
    await editor.locator('.event-rota-switch').click();assert.equal(await editor.locator('[name=linked_rota]').isChecked(),false);
    assert.equal(await rotaTitle.isVisible(),false);
    await editor.locator('[data-event-save]').click();await editor.waitFor({state:'hidden'});
    event=(await(await context.request.get(url+`/api/event-calendar/${event.id}`)).json()).event;
    assert.equal(event.linked_rota,false);assert.equal(event.all_day,false);
    days=(await(await context.request.get(url+'/api/test/rota-days?from=2026-10-26&to=2026-10-27')).json()).days;
    assert.equal(Object.values(days).flat().some(item=>item.id===event.id),false,'Unlinking left an event on the Rota.');
    await page.locator('.event-calendar-content .event-card').filter({hasText:`Updated event ${width}`}).first().click();
    await page.locator('[data-event-action="delete"]').click();
    await page.locator('[data-confirm-dialog]').waitFor({state:'visible'});
    assert.match(await page.locator('[data-confirm-title]').innerText(),/Delete this event/);
    assert.equal(await page.locator('[data-confirm-dialog]').getByRole('button',{name:'Cancel',exact:true}).isVisible(),true,'Delete confirmation must offer Cancel on mobile.');
    await page.locator('[data-confirm-button]').click();await page.locator('[data-event-detail]').waitFor({state:'hidden'});
    await page.locator('[data-event-status]').selectOption('deleted');
    await page.locator('.event-card').filter({hasText:`Updated event ${width}`}).first().waitFor();
    await page.locator('.event-card').filter({hasText:`Updated event ${width}`}).first().click();
    await page.locator('[data-event-action="restore"]').click();await page.locator('[data-event-detail]').waitFor({state:'hidden'});
    await page.locator('[data-event-status]').selectOption('all');
    await page.locator(`.event-calendar-content [data-event-open="${event.id}"]`).first().click();
    await page.locator('[data-event-action="duplicate"]').click();
    assert.equal(await titleFormat.locator('input[type=number]').inputValue(),'24','Duplication lost formatting');
    await titleFormat.locator('summary').click();await titleFormat.locator('[data-text-format-reset]').click();
    assert.equal(await titleFormat.locator('input[type=number]').inputValue(),'');
    assert.equal(await titleFormat.locator('[data-format-inherit-colour]').isChecked(),true);
    assert.equal(await titleColour.isDisabled(),true,'Reset must restore inherited colours and disable the custom palette.');
    assert.equal(await titleFormat.locator('[name=event_title_bold]').isChecked(),true);
    await descriptionFormat.locator('summary').click();await descriptionFormat.locator('[data-text-format-reset]').click();
    assert.equal(await descriptionFormat.locator('[name=event_description_italic]').isChecked(),false);
    await editor.locator('[data-dialog-close]').last().click();
    await page.locator('[data-event-categories]').click();
    const categories=page.locator('[data-event-categories-dialog]');await categories.waitFor({state:'visible'});
    assert.equal(await bounds(page,'[data-event-categories-dialog]'),true,'Category popup is outside viewport.');
    const fresh=categories.locator('[data-event-category-form="new"]');await fresh.locator('[name=name]').fill(`Exercises ${width}`);await fresh.locator('button').click();
    await categories.locator('[data-event-category-feedback]').filter({hasText:'Category saved.'}).waitFor();
    await categories.locator('[data-dialog-close]').last().click();
    await page.locator('[data-event-set-view="month"]').click();await page.locator('.event-month-grid').waitFor();
    await tabAlignment(page,'month');
    await page.locator('[data-event-date]').fill('2027-01-31');await page.locator('[data-event-date]').dispatchEvent('change');
    await page.waitForFunction(()=>document.querySelector('[data-event-period]').textContent==='January 2027');
    await page.locator('[data-event-step="1"]').click();await page.waitForFunction(()=>document.querySelector('[data-event-date]').value==='2027-02-28');
    if(width===1440){await page.locator('[data-event-navigation]').click();await page.waitForFunction(()=>!document.body.classList.contains('workspace-nav-horizontal'));await page.locator('[data-event-navigation]').click();await page.waitForFunction(()=>document.body.classList.contains('workspace-nav-horizontal'));}
    assert.ok(await calendarFits(page), 'Changing months must keep the Calendar within the viewport.');
    assert.equal(await page.evaluate(()=>window.__calendarMotions.length>0),motion!=='reduce','Calendar motion must run normally and be absent with reduced-motion enabled.');
    await context.close();
  }
  for(const [width,height] of [[1024,700],[768,700],[520,600]]){
    const context=await browser.newContext({viewport:{width,height},extraHTTPHeaders:{'X-Test-User':'1'}});
    const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));
    await page.goto(url+'/tools/event-calendar?date=2026-10-22');await page.locator('.event-month-grid').waitFor();await settled(page);
    assert.ok(await calendarFits(page), `${width}px: calendar toolbar spills outside the viewport.`);
    if(width>900){await page.locator('[data-event-navigation]').click();await settled(page);assert.ok(await calendarFits(page),'The compact desktop calendar overflows with sidebar navigation.');}
    await page.locator('[data-event-set-view="week"]').click();await page.waitForFunction(()=>document.querySelectorAll('.event-day').length===7);await tabAlignment(page,'week');
    await page.emulateMedia({reducedMotion:'reduce'});await page.locator('[data-event-set-view="month"]').click();await page.locator('.event-month-grid:not(.event-week-grid)').waitFor();await tabAlignment(page,'month');
    await page.locator('[data-event-new]').click();await settled(page);
    assert.equal(await bounds(page,'[data-event-editor]'),true,`${width}x${height}: editor exceeds the smaller viewport.`);
    const footerInside=await page.locator('[data-event-editor]').evaluate(dialog=>{
      const outer=dialog.getBoundingClientRect(),footer=dialog.querySelector('.dialog-foot').getBoundingClientRect(),body=dialog.querySelector('.dialog-body');
      return footer.bottom<=outer.bottom&&footer.top>=outer.top&&body.clientHeight<body.scrollHeight&&getComputedStyle(body).overflowY==='auto';
    });
    assert.ok(footerInside,'Short-screen popup content must scroll internally without hiding its action bar.');
    await page.locator('[data-event-editor] [data-dialog-close]').last().click();
    const longEntry=await(await context.request.post(url+'/api/event-calendar',{data:{title:'W'.repeat(200),description:'Long-title layout check',start_date:'2026-10-22',end_date:'2026-10-22',text_format:{title:{font_size_px:32,text_align:'center'}}}})).json();
    assert.equal(longEntry.ok,true,longEntry.error);
    await page.goto(url+`/tools/event-calendar?date=2026-10-22&event=${longEntry.event.id}`);
    await page.locator('[data-event-detail]').waitFor({state:'visible'});await settled(page);
    const longFits=await page.locator('[data-event-detail]').evaluate(dialog=>{const outer=dialog.getBoundingClientRect(),foot=dialog.querySelector('.dialog-foot').getBoundingClientRect(),title=dialog.querySelector('h2');return foot.bottom<=outer.bottom+1&&title.scrollWidth<=title.clientWidth+1&&getComputedStyle(title).textAlign==='center';});
    assert.ok(longFits,'A maximum-length 32px title overflowed the detail popup or hid its controls.');
    await context.close();
  }
  const weekendContext = await browser.newContext({viewport: {width: 390, height: 850}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const weekend = await weekendContext.newPage();
  weekend.on('pageerror', error => errors.push(error.message));
  await weekend.goto(url + '/tools/event-calendar?date=2026-10-31&view=month');
  await weekend.locator('[data-event-new]').click();
  const weekendEditor = weekend.locator('[data-event-editor]');
  await weekendEditor.locator('[name=title]').fill('Weekend handover series');
  await weekendEditor.locator('[data-event-repeat-details] > summary').click();
  await weekendEditor.locator('[name=repeat_rule]').selectOption('monthly');
  await weekendEditor.getByLabel('Repeat Through').fill('2026-10-31');
  await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'}).check();
  await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Bank Holidays'}).check();
  await weekendEditor.locator('[data-event-rota-link]').click();
  await weekendEditor.locator('[data-event-save]').click();
  await weekendEditor.waitFor({state: 'hidden'});
  await weekend.waitForURL(/date=2026-11-03/);
  const weekendCard = weekend.locator('[data-event-day-list] .event-card').filter({hasText: 'Weekend handover series'});
  await weekendCard.click();
  const weekendDetail = weekend.locator('[data-event-detail]');
  await weekendDetail.getByText('Weekend and Bank Holiday starts move to the next available weekday.').waitFor();
  assert.match(await weekendDetail.locator('.event-detail-fields dd').first().textContent(), /3 Nov 2026/);
  assert.equal(await weekendDetail.getByRole('link', {name: /Open Rota/}).getAttribute('href'), '/rota?month=2026-11&focus_date=2026-11-03');
  await weekendDetail.locator('[data-event-action="edit"]').click();
  assert.equal(await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'}).isChecked(), true);
  assert.equal(await weekendEditor.getByRole('checkbox', {name: 'Do Not Fall on Bank Holidays'}).isChecked(), true);
  assert.equal(await weekendEditor.getByLabel('Move To').inputValue(), '');
  await weekendEditor.getByLabel('Move Direction').selectOption('backward');
  await weekendEditor.getByLabel('Move To').selectOption('2');
  await weekendEditor.locator('[data-event-save]').click();
  await weekendEditor.waitFor({state: 'hidden'});
  await weekend.waitForURL(/date=2026-10-20/);
  const moved = (await (await weekendContext.request.get(url + '/api/test/rota-days?from=2026-10-20&to=2026-10-31')).json()).days;
  assert.ok(moved['2026-10-20'].some(event => event.title === 'Weekend handover series'));
  assert.ok(!(moved['2026-10-27'] ?? []).some(event => event.title === 'Weekend handover series'));
  await weekendContext.close();

  const missingContext = await browser.newContext({viewport: {width: 390, height: 850}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const missingPage = await missingContext.newPage();
  missingPage.on('pageerror', error => errors.push(error.message));
  await missingPage.goto(url + '/tools/event-calendar?date=2027-01-31&view=month');
  await missingPage.locator('[data-event-new]').click();
  const missingEditor = missingPage.locator('[data-event-editor]');
  await missingEditor.locator('[name=title]').fill('Review on the 31st');
  await missingEditor.locator('[data-event-repeat-details] > summary').click();
  await missingEditor.locator('[name=repeat_rule]').selectOption('monthly');
  await missingEditor.getByLabel('Repeat Through').fill('2027-02-28');
  await missingEditor.getByRole('checkbox', {name: 'Adjust for Missing Dates'}).check();
  await missingEditor.locator('[data-event-rota-link]').click();
  await missingEditor.locator('[data-event-save]').click();
  await missingEditor.waitFor({state: 'hidden'});
  await missingPage.goto(url + '/tools/event-calendar?date=2027-03-01&view=month');
  await missingPage.locator('[data-event-day-list] .event-card').filter({hasText: 'Review on the 31st'}).click();
  const missingDetail = missingPage.locator('[data-event-detail]');
  await missingDetail.getByText('Missing dates move to the first day of the next month.').waitFor();
  assert.match(await missingDetail.locator('.event-detail-fields dd').first().textContent(), /1 Mar 2027/);
  await missingDetail.locator('[data-event-action="edit"]').click();
  assert.equal(await missingEditor.getByRole('checkbox', {name: 'Adjust for Missing Dates'}).isChecked(), true);
  assert.equal(await missingEditor.getByRole('checkbox', {name: 'Do Not Fall on Weekends'}).isChecked(), false);
  await missingEditor.getByLabel('Move Direction').selectOption('backward');
  await missingEditor.getByText('Missing dates move to the last day of the month.', {exact: true}).waitFor();
  await missingEditor.locator('[data-event-save]').click();
  await missingEditor.waitFor({state: 'hidden'});
  const monthEndBadges = (await (await missingContext.request.get(url + '/api/test/rota-days?from=2027-02-28&to=2027-03-01')).json()).days;
  assert.ok(monthEndBadges['2027-02-28'].some(event => event.title === 'Review on the 31st'));
  assert.ok(!(monthEndBadges['2027-03-01'] ?? []).some(event => event.title === 'Review on the 31st'));
  await missingContext.close();

  const singleContext = await browser.newContext({viewport: {width: 390, height: 850}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const singlePage = await singleContext.newPage();
  singlePage.on('pageerror', error => errors.push(error.message));
  const createdSeries = await (await singleContext.request.post(url + '/api/event-calendar', { data: {
    title: 'Weekly occurrence check', start_date: '2027-04-07', end_date: '2027-04-07',
    repeat_rule: 'weekly', repeat_until: '2027-04-21',
  }})).json();
  assert.equal(createdSeries.ok, true, createdSeries.error);
  await singlePage.goto(url + '/tools/event-calendar?date=2027-04-14&view=month');
  const singleCard = singlePage.locator(`[data-event-day-list] [data-event-open="${createdSeries.event.id}"]`);
  await singleCard.click();
  const singleDetail = singlePage.locator('[data-event-detail]');
  const scope = singleDetail.getByLabel('Apply changes to');
  await scope.selectOption('occurrence');
  await singleDetail.locator('[data-event-action="edit"]').click();
  const singleEditor = singlePage.locator('[data-event-editor]');
  assert.equal(await singleEditor.locator('[name=start_date]').inputValue(), '2027-04-14');
  assert.equal(await singleEditor.locator('[data-repeat-schedule]').isVisible(), false);
  await singleEditor.locator('[name=title]').fill('Edited weekly check');
  await singleEditor.locator('[data-event-save]').click();
  await singleEditor.waitFor({state: 'hidden'});
  await singleCard.filter({hasText: 'Edited weekly check'}).click();
  await scope.waitFor();
  assert.equal(await scope.inputValue(), 'occurrence');
  await singleDetail.locator('[data-event-action="delete"]').click();
  await singlePage.getByRole('button', {name: 'Delete occurrence', exact: true}).click();
  await singleDetail.waitFor({state: 'hidden'});
  await singleCard.waitFor({state: 'detached'});
  const afterDelete = (await (await singleContext.request.get(url + '/api/event-calendar?from=2027-04-01&to=2027-04-30')).json()).data.events;
  assert.deepEqual(afterDelete.filter(event => event.id === createdSeries.event.id)
    .map(event => [event.occurrence_start, event.title]), [['2027-04-07', 'Weekly occurrence check'], ['2027-04-21', 'Weekly occurrence check']]);
  await singleContext.close();

  const observerContext=await browser.newContext({viewport:{width:390,height:850},extraHTTPHeaders:{'X-Test-User':'3'}});const observer=await observerContext.newPage();await observer.goto(url+'/tools/event-calendar');
  await observer.locator('.event-month-grid').waitFor();assert.equal(await observer.locator('[data-event-new]').count(),0);assert.equal(await observer.locator('[data-event-editor]').count(),0);
  const observerDenied=await observerContext.request.post(url+'/api/event-calendar',{data:{title:'Observer write'}});assert.equal(observerDenied.status(),422);await observerContext.close();
  const calendarOnlyContext=await browser.newContext({viewport:{width:390,height:850},extraHTTPHeaders:{'X-Test-User':'4'}});
  const calendarOnly=await calendarOnlyContext.newPage();calendarOnly.on('pageerror',e=>errors.push(e.message));await calendarOnly.goto(url+'/tools/event-calendar?date=2026-10-28');
  await calendarOnly.locator('[data-event-new]').click();const standaloneEditor=calendarOnly.locator('[data-event-editor]');
  assert.equal(await standaloneEditor.locator('[data-event-rota-link]').isVisible(),true,'Calendar managers can link without Rota powers.');
  await standaloneEditor.locator('[name=title]').fill('Calendar manager without Rota powers');
  await standaloneEditor.locator('[data-event-save]').click();await standaloneEditor.waitFor({state:'hidden'});
  const standaloneData=(await(await calendarOnlyContext.request.get(url+'/api/event-calendar?from=2026-10-01&to=2026-10-31')).json()).data;
  assert.equal(standaloneData.events.find(event=>event.title==='Calendar manager without Rota powers')?.linked_rota,false,'A calendar manager without Rota powers could not create an unlinked event.');
  await calendarOnlyContext.close();
  const writerContext = await browser.newContext({ viewport: { width: 390, height: 850 }, extraHTTPHeaders: { 'X-Test-User': '5' } });
  const writer = await writerContext.newPage();
  writer.on('pageerror', error => errors.push(error.message));
  await writer.goto(url + '/tools/event-calendar?date=2026-10-28');
  await writer.locator('[data-event-new]').waitFor();
  assert.equal(await writer.locator('[data-event-categories]').count(), 0);
  await writer.locator('[data-event-new]').click();
  await writer.locator('[data-event-editor] [name=title]').fill('Rank writer’s event');
  await writer.locator('[data-event-rota-link]').click();
  await writer.locator('[data-event-save]').click();
  await writer.locator('[data-event-editor]').waitFor({ state: 'hidden' });
  const writerData = (await (await writerContext.request.get(url + '/api/event-calendar?from=2026-10-01&to=2026-10-31')).json()).data;
  const writerEvent = writerData.events.find(event => event.title === 'Rank writer’s event');
  assert.equal(writerEvent?.linked_rota, true, 'Event Calendar Write can link an event without Rota powers.');
  assert.equal(writerEvent.rota_title, null, 'Same as Event Title should follow the event title without storing a copy.');
  await writer.goto(url + '/tools/event-calendar?date=2026-10-28&event=' + writerEvent.id);
  await writer.locator('[data-event-action="edit"]').waitFor();
  assert.equal(await writer.locator('[data-event-action="delete"]').count(), 0);
  await writer.goto(url + '/tools/event-calendar?date=2026-10-28&event=' + standaloneData.events.find(event => event.title === 'Calendar manager without Rota powers').id);
  await writer.locator('[data-event-detail]').waitFor({ state: 'visible' });
  assert.equal(await writer.locator('[data-event-action="edit"]').count(), 0);
  await writerContext.close();

  const strippedDate = '2031-08-18';
  const createEvent = async event => {
    const result = await fetch(url + '/api/event-calendar', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ start_date: strippedDate, end_date: strippedDate, ...event }),
    });
    assert.equal(result.ok, true);
    return (await result.json()).event;
  };
  const link = await createEvent({ title: 'Private team meeting', rota_title: 'Rota handover',
    description: 'Sensitive agenda text', location: 'Restricted room', linked_rota: true });
  await createEvent({ title: 'Unlinked meeting on the same day' });
  const listUrl = url + '/api/event-calendar?from=' + strippedDate + '&to=' + strippedDate;
  for (const width of [1440, 390]) {
    const limitedContext = await browser.newContext({ viewport: { width, height: 850 }, extraHTTPHeaders: { 'X-Test-User': '6' } });
    const limited = await limitedContext.newPage();
    limited.on('pageerror', error => errors.push(error.message));
    const detailRequests = [];
    limited.on('request', request => {
      if (/\/api\/event-calendar\/\d+$/.test(new URL(request.url()).pathname)) detailRequests.push(request.url());
    });
    await limited.goto(url + '/tools/event-calendar?date=' + strippedDate + '&event=' + link.id);
    const title = limited.locator('[data-event-day-list] .event-card-readonly').getByText('Rota handover', { exact: true });
    await title.click();
    assert.equal(await limited.locator('[data-event-date]').inputValue(), strippedDate);
    assert.equal(await limited.locator('[data-event-detail], [data-event-open], [data-event-export], [data-event-editor], [data-event-category], [data-event-status]').count(), 0);
    assert.deepEqual(detailRequests, [], 'Opening a linked day must not request an event detail in stripped mode.');
    assert.ok(await calendarFits(limited));
    const initial = await limited.locator('#event-calendar-initial-data').textContent();
    assert.doesNotMatch(initial, /Private team meeting|Sensitive agenda text|Restricted room|Unlinked meeting/);
    const list = await limitedContext.request.get(listUrl);
    assert.equal(list.status(), 200);
    const listing = (await list.json()).data;
    assert.equal(listing.stripped, true);
    assert.ok(listing.events.some(event => event.id === link.id && event.title === 'Rota handover'));
    assert.doesNotMatch(JSON.stringify(listing), /Private team meeting|Sensitive agenda text|Restricted room|Unlinked meeting/);
    for (const denied of [listUrl + '&deleted=1', url + '/api/event-calendar/' + link.id, url + '/api/event-calendar/export']) {
      assert.equal((await limitedContext.request.get(denied)).status(), 403);
    }
    assert.equal((await limitedContext.request.post(url + '/api/event-calendar/' + link.id + '/rota', { data: { linked_rota: false } })).status(), 403);
    await limited.getByRole('tab', { name: 'Week' }).click();
    await limited.locator('.event-week-grid').waitFor();
    await limited.getByRole('tab', { name: 'Agenda' }).click();
    await limited.locator('.event-agenda-day .event-card-readonly').first().waitFor();
    const search = limited.getByRole('searchbox', { name: 'Search events' });
    await search.fill('Restricted room');
    assert.equal(await limited.locator('.event-card').count(), 0);
    await search.fill('');
    if (width === 1440) {
      await createEvent({ title: 'Live linked event', linked_rota: true });
      await limited.locator('[data-event-day-list]').getByText('Live linked event', { exact: true }).waitFor();
      assert.equal((await limitedContext.request.get(listUrl, { headers: { 'X-Test-User': '7' } })).status(), 403,
        'Stripped access requires access to the Rota.');
    }
    await limitedContext.close();
  }
  console.log('Stripped Calendar: linked titles, live updates, desktop/mobile browsing and denied detail, write and export routes passed.');
  assert.deepEqual(errors,[]);console.log('Event Calendar browser: desktop/mobile alignment and popup bounds, animated keyboard-accessible view tabs, reduced motion, repeat controls, shared navigation, search, real CRUD/recovery/categories/optional Rota links, multi-user live updates, protected drafts and read-only staff/Observers passed.');
}catch(error){console.error(serverOutput.slice(-3000));throw error;}
finally{await browser.close();server.kill();await new Promise(resolve=>server.once('exit',resolve));await rm(database,{force:true});await rmdir(folder);}

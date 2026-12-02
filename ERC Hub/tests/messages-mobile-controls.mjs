import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup=execFileSync('D:/Tools/php-8.5.11/php.exe',[join(root,'tests/test_observer_messages_render.php')],{encoding:'utf8',env:{...process.env,ERC_OBSERVER_MESSAGE_FIXTURE:'admin'}});
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const errors=[];
const visible=node=>Boolean(node.getClientRects().length)&&getComputedStyle(node).visibility!=='hidden';
const fitsButton=node=>{
  const box=node.getBoundingClientRect(),rects=[];
  const walker=document.createTreeWalker(node,NodeFilter.SHOW_TEXT);
  while(walker.nextNode()){
    const text=walker.currentNode;
    if(!text.textContent.trim()||!text.parentElement.getClientRects().length)continue;
    const range=document.createRange();range.selectNodeContents(text);rects.push(...range.getClientRects());
  }
  node.querySelectorAll('svg').forEach(svg=>rects.push(svg.getBoundingClientRect()));
  return rects.every(rect=>rect.left>=box.left-1&&rect.right<=box.right+1&&rect.top>=box.top-1&&rect.bottom<=box.bottom+1);
};
try {
 for(const width of [1440,768,700,621,620,414,390,375,320]){
  const page=await browser.newPage({viewport:{width,height:900},reducedMotion:width===320?'reduce':'no-preference'});
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://message-layout.test/**',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body data-notifications-live="0" data-page="messages">${markup}</body></html>`}));
  await page.goto('https://message-layout.test/messages?conversation=42');
  await page.addStyleTag({path:join(root,'public/assets/app.css')});
  await page.addScriptTag({path:join(root,'public/assets/app.js')});
  await page.evaluate(()=>{
    const template=document.querySelector('[data-message-state]'),state=JSON.parse(template.content.textContent);
    state.group_requests=[];state.open_report_count=0;state.link_previews_enabled=false;
    template.content.textContent=JSON.stringify(state);window.__layoutState=state;
    window.__group=false;
    window.ERCHub={...window.ERCHub,toast:()=>{},api:async(path,options={})=>{
      if(path==='/api/messages/presence')return {data:[]};
      if(path==='/api/messages')return {data:structuredClone(state)};
      if(path==='/api/messages/42')return {data:{conversation:{...state.conversations[0],other_active:true,other_position:'Administrator',other_online:true,is_group:window.__group,group_name:window.__group?'Operations Team':null,can_manage_group:window.__group,members:[],member_count:3},messages:[{id:10,sender_user_id:8,sender_name:'Leroy',body:'A message to select and forward.',is_mine:false,created_at:'2026-10-27T13:00:00Z',selection_token:'message-10'}],last_message_id:10}};
      if(/\/(read|typing|presence)$/.test(path)&&options.method==='POST')return {ok:true,last_read_message_id:10,unread_count:0};
      return {ok:true,data:[]};
    }};
    window.ERCHubLinkPreviews={create:()=>({close:()=>{},inline:()=>{}}),linkifyPlainText:(node,text)=>{node.textContent=text;}};
  });
  await page.addScriptTag({path:join(root,'public/assets/messages.js')});
  await page.locator('[data-message-id="10"]').waitFor();
  for(const enlarged of [false,true]){
    if(enlarged)await page.addStyleTag({content:':root{--font-caption:16px;--font-ui:18px;--font-micro:14px}.message-intro-actions .button{font-size:16px}'});
    for(const count of [0,999]){
      await page.locator('[data-message-admin-count]').evaluate((node,count)=>{node.textContent=String(count);node.hidden=count===0;},count);
      const button=page.locator('[data-open-message-admin]');
      assert.ok(await button.evaluate(fitsButton),`${width}px, enlarged=${enlarged}, count=${count}: Admin contents overflow.`);
      const centred=await button.evaluate(node=>{
        const svg=node.querySelector('svg').getBoundingClientRect(),text=[...node.childNodes].find(child=>child.nodeType===Node.TEXT_NODE&&child.textContent.includes('Admin'));
        const range=document.createRange();range.selectNodeContents(text);const label=range.getBoundingClientRect();
        return Math.abs((svg.top+svg.bottom-label.top-label.bottom)/2)<2;
      });
      assert.ok(centred,`${width}px: the shared icon/label row is not vertically centred.`);
      for(const action of await page.locator('.message-intro-actions .button').all())if(await action.isVisible())assert.ok(await action.evaluate(fitsButton),`${width}px: a top action label escapes its button.`);
    }
    for(const action of await page.locator('.message-thread-actions .message-thread-action').all())if(await action.isVisible())assert.ok(await action.evaluate(fitsButton),`${width}px: a thread action label/icon escapes its button.`);
    for(const action of await page.locator('.message-bubble-meta > button').all())assert.ok(await action.evaluate(fitsButton),`${width}px: a message action splits or overflows.`);
    const select=page.locator('[data-message-selection-toggle]');
    assert.ok(await select.locator('svg').evaluate(node=>node.getBoundingClientRect().width>=16),'The Select icon has been squeezed away.');
    assert.ok(await select.locator('.message-thread-action-label').isVisible(),'Select needs a readable prompt, not a blank icon-only control.');
    await select.click();await page.locator('[data-message-selection-panel]').waitFor();
    for(const action of await page.locator('[data-message-selection-panel] .message-thread-action').all()){
      assert.ok(await action.evaluate(node=>parseFloat(getComputedStyle(node).fontSize)>=11),`${width}px: selection toolbar text was hidden by icon-only styling.`);
      assert.ok(await action.evaluate(fitsButton),`${width}px: a selection action label escapes its button.`);
    }
    await select.click();await page.locator('[data-message-selection-panel]').waitFor({state:'hidden'});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),`${width}px: page overflow.`);
    if(width<=620){
      const singleLine=await page.locator('[data-live-status]').evaluate(node=>{const range=document.createRange();range.selectNodeContents(node.querySelector('span'));return range.getClientRects().length===1;});
      assert.ok(singleLine,`${width}px: live status breaks mid-phrase.`);
      const inside=await page.locator('.message-thread-actions').evaluate(node=>{const outer=node.getBoundingClientRect();return [...node.children].filter(child=>child.getClientRects().length).every(child=>{const r=child.getBoundingClientRect();return r.left>=outer.left-1&&r.right<=outer.right+1;});});
      assert.ok(inside,`${width}px: thread buttons overflow the header.`);
    }
  }
  if([1440,390,320].includes(width))await page.screenshot({path:join(root,'tmp',`messages-mobile-controls-${width}.png`),fullPage:true});
  await page.evaluate(()=>{window.__group=true;document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));});
  await page.locator('[data-thread-group]').waitFor();
  assert.ok(await page.locator('[data-thread-group]').evaluate(fitsButton),`${width}px: group icon/label overflow.`);
  assert.deepEqual(errors,[]);
  await page.close();
 }
 console.log('Message controls passed at 320–1440px: shared Admin icon alignment, zero/three-digit badges, larger text, top action wrapping, readable Select/bulk actions, direct/group controls and no horizontal overflow.');
} finally {await browser.close();}

import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup=execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/test_observer_messages_render.php')],{encoding:'utf8',env:{...process.env,ERC_OBSERVER_MESSAGE_FIXTURE:'bulk'}});
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const colours=node=>({background:getComputedStyle(node).backgroundColor,text:getComputedStyle(node).color});
try {
 for(const [width,motion] of [[1440,'no-preference'],[390,'no-preference'],[320,'reduce']]) {
  const page=await browser.newPage({viewport:{width,height:900},reducedMotion:motion}),errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://avatar.test/**',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body data-notifications-live="0" data-session-idle-minutes="0">${markup}</body></html>`}));
  await page.goto('https://avatar.test/messages?conversation=42');
  await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
  await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
  await page.evaluate(()=>{
   const template=document.querySelector('[data-message-state]'),state=JSON.parse(template.content.textContent);
   const base={...state.conversations[0],other_active:true,other_typing:false,blocked_by_me:false,blocked_for_me:false,last_read_message_id:2,other_last_read_message_id:2,unread_count:0};
   state.conversations=[{...base,id:42,other_name:'Leroy',other_initials:'LT',other_user_id:8,other_avatar_colour:'#1933EF'},
    {...base,id:43,other_name:'Mick',other_initials:'MW',other_user_id:9,other_avatar_colour:'#FFFF00'},
    {...base,id:44,is_group:true,group_name:'Testing Team',other_name:'Testing Team',other_position:'3 members',member_count:3,other_avatar_colour:'#305779',members:[{id:7,display_name:'Sam'},{id:8,display_name:'Leroy'},{id:9,display_name:'Mick'}]}];
   state.link_previews_enabled=false;template.content.textContent=JSON.stringify(state);
   window.__avatars=state;
   const messages=[{id:1,sender_user_id:8,sender_name:'Leroy',body:'Keep this message stable',is_mine:false,created_at:'2026-10-27T11:00:00Z'},
    {id:2,sender_user_id:7,sender_name:'Sam',body:'And keep the reply',is_mine:true,created_at:'2026-10-27T11:01:00Z'}];
   window.ERCHub={...window.ERCHub,toast:()=>{},api:async(path,options={})=>{
    if(path==='/api/messages/presence')return {data:[]};
    if(path==='/api/messages')return {data:structuredClone(state)};
    const match=path.match(/^\/api\/messages\/(42|43|44)$/);
    if(match)return {data:{conversation:structuredClone(state.conversations.find(item=>item.id===Number(match[1]))),messages:structuredClone(messages),last_message_id:2}};
    if(/\/(read|typing|presence)$/.test(path)&&options.method==='POST')return {ok:true,last_read_message_id:2,unread_count:0};
    throw new Error('Unexpected avatar fixture request: '+path);
   }};
   window.ERCHubLinkPreviews={create:()=>({close:()=>{},inline:()=>{}}),linkifyPlainText:(node,text)=>{node.textContent=text;}};
  });
  await page.addScriptTag({path:resolve(root,'public/assets/messages.js')});
  await page.locator('[data-message-id="1"]').waitFor();
  const header=page.locator('[data-thread-avatar]');
  assert.deepEqual(await header.evaluate(colours),{background:'rgb(25, 51, 239)',text:'rgb(255, 255, 255)'});
  assert.deepEqual(await header.evaluate(colours),await page.locator('[data-conversation-id="42"] .person-avatar').evaluate(colours));
  assert.equal(await header.getAttribute('class'),'person-avatar');
  await page.locator('[data-message-input]').fill('Unsent private draft');await page.locator('[data-message-input]').focus();
  await page.evaluate(()=>{const input=document.querySelector('[data-message-input]');input.setSelectionRange(2,7);window.__stableAvatarChat=[...document.querySelectorAll('[data-message-id], [data-message-input]')];window.__avatars.conversations[0].other_avatar_colour='#FFF0AA';window.__avatars.conversations[0].other_initials='LX';window.__avatars.conversations[0].other_name='Leroy Updated';document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));});
  await page.waitForFunction(()=>document.querySelector('[data-thread-avatar]').style.getPropertyValue('--avatar-colour')==='#FFF0AA');
  assert.deepEqual(await header.evaluate(colours),{background:'rgb(255, 240, 170)',text:'rgb(23, 53, 74)'});
  assert.deepEqual(await header.evaluate(colours),await page.locator('[data-conversation-id="42"] .person-avatar').evaluate(colours));
  assert.equal(await header.textContent(),'LX');assert.equal(await page.locator('[data-thread-name]').textContent(),'Leroy Updated');
  assert.equal(await page.evaluate(()=>window.__stableAvatarChat.every(node=>node.isConnected)),true,'Profile refresh replaced messages/composer');
  assert.equal(await page.locator('[data-message-input]').inputValue(),'Unsent private draft');
  assert.deepEqual(await page.locator('[data-message-input]').evaluate(node=>[node.selectionStart,node.selectionEnd,document.activeElement===node]),[2,7,true]);
  await page.evaluate(()=>{window.__avatarMutations=0;new MutationObserver(records=>window.__avatarMutations+=records.length).observe(document.querySelector('[data-thread-avatar]'),{attributes:true,childList:true,subtree:true});document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));});
  await page.waitForTimeout(250);assert.equal(await page.evaluate(()=>window.__avatarMutations),0,'Unchanged live update rewrote the avatar');
  const choose=async id=>{if(width<720)await page.locator('[data-thread-back]').click();await page.locator(`[data-conversation-id="${id}"]`).click();};
  await choose(43);await page.waitForFunction(()=>document.querySelector('[data-thread-name]').textContent==='Mick');
  assert.deepEqual(await header.evaluate(colours),{background:'rgb(255, 255, 0)',text:'rgb(23, 53, 74)'});
  await choose(44);await header.locator('svg.message-group-avatar').waitFor();
  assert.deepEqual(await header.evaluate(colours),await page.locator('[data-conversation-id="44"] .person-avatar').evaluate(colours));
  await page.evaluate(()=>{window.__groupAvatar=document.querySelector('[data-thread-avatar] svg');document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));});await page.waitForTimeout(250);
  assert.equal(await page.evaluate(()=>window.__groupAvatar===document.querySelector('[data-thread-avatar] svg')),true,'Unchanged group refresh redrew the icon');
  await choose(42);await page.waitForFunction(()=>document.querySelector('[data-thread-avatar]').textContent==='LX');assert.equal(await header.locator('svg').count(),0);
  assert.deepEqual(errors,[]);await page.close();
  console.log(`Message avatars ${width}px (${motion}): profile colours/contrast, header/inbox parity, live identity changes, preserved drafts/nodes, stable unchanged avatars and group/direct switching passed.`);
 }
} finally {await browser.close();}

import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if(!process.env.ERC_UI_LIVE_USER||!process.env.ERC_UI_LIVE_PASSWORD)throw new Error('Supply sign-in details through environment variables.');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context=await browser.newContext({viewport:{width:390,height:844},reducedMotion:'reduce',hasTouch:true});
const page=await context.newPage();
const errors=[],unexpectedWrites=[];
page.on('pageerror',error=>errors.push(error.message));
// Exercise the real deployed page/settings with synthetic chat content. Never
// change read markers, typing, messages, conversations or group membership.
await context.route('**/api/messages**',async route=>{
  const request=route.request(),path=new URL(request.url()).pathname;
  if(request.method()!=='GET'){
    if(/\/\d+\/(read|typing|presence)$/.test(path))return route.fulfill({json:{ok:true,unread_count:0,last_read_message_id:900000001}});
    unexpectedWrites.push(path);return route.abort();
  }
  const match=path.match(/^\/api\/messages\/(\d+)$/);
  if(match){
    const conversation=await page.locator('[data-message-state]').evaluate((node,id)=>JSON.parse(node.content.textContent).conversations.find(item=>item.id===id),Number(match[1]));
    return route.fulfill({json:{data:{conversation,messages:[{id:900000001,sender_user_id:conversation.other_user_id,sender_name:'Layout Check',body:'Synthetic layout verification only.',is_mine:false,created_at:'2026-10-27T13:45:00Z',selection_token:'layout-check'}],last_message_id:900000001}}});
  }
  return route.continue();
});
try{
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click();await page.waitForURL(url=>!url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/messages');
  await page.locator('[data-open-message-admin]').waitFor();
  try {await page.locator('[data-message-id="900000001"]').waitFor({timeout:3000});}
  catch {
    const id=await page.locator('[data-conversation-row]').first().getAttribute('data-conversation-id');
    await page.goto(`https://erchub.co.uk/messages?conversation=${id}`);
  }
  await page.locator('[data-message-id="900000001"]').waitFor();
  for(const width of [390,375,320,1280]){
    await page.setViewportSize({width,height:844});await page.waitForTimeout(300);
    const checks=await page.evaluate(()=>{
      const admin=document.querySelector('[data-open-message-admin]'),icon=admin.querySelector('svg').getBoundingClientRect();
      const text=[...admin.childNodes].find(child=>child.nodeType===Node.TEXT_NODE&&child.textContent.includes('Admin'));
      const range=document.createRange();range.selectNodeContents(text);const label=range.getBoundingClientRect();
      const selector=document.querySelector('[data-message-selection-toggle]'),box=selector.getBoundingClientRect(),selectText=selector.querySelector('.message-thread-action-label').getBoundingClientRect(),selectIcon=selector.querySelector('svg').getBoundingClientRect();
      const containers=[document.querySelector('.message-intro-actions'),document.querySelector('.message-thread-actions')];
      const contained=containers.every(container=>{const r=container.getBoundingClientRect();return [...container.children].filter(node=>node.getClientRects().length).every(node=>{const b=node.getBoundingClientRect();return b.left>=r.left-1&&b.right<=r.right+1;});});
      return {centred:Math.abs((icon.top+icon.bottom-label.top-label.bottom)/2)<2,selectFits:selectText.left>=box.left&&selectText.right<=box.right&&selectIcon.width>=16,contained};
    });
    assert.deepEqual(checks,{centred:true,selectFits:true,contained:true},`${width}px: deployed message controls failed bounds/alignment.`);
    await page.locator('[data-message-selection-toggle]').click();
    await page.locator('[data-message-selection-panel]').waitFor();
    const readable=await page.locator('[data-message-selection-panel] .message-thread-action').evaluateAll(nodes=>nodes.every(node=>parseFloat(getComputedStyle(node).fontSize)>=11));
    assert.ok(readable,'Live bulk controls are not readable.');
    await page.locator('[data-message-selection-toggle]').click();
  }
  assert.deepEqual(errors,[]);assert.deepEqual(unexpectedWrites,[]);
  console.log('Deployed mobile/desktop checks passed at 320, 375, 390 and 1280px with real site settings: Admin icon alignment, contained actions, readable Select and bulk controls. Synthetic chat only; no message data changed.');
}finally{await context.close();await browser.close();}

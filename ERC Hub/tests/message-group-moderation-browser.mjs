import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdtemp, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { createServer } from 'node:net';
import { get } from 'node:http';
import { resolve, dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const temp = await mkdtemp(join(tmpdir(), 'erc-group-moderation-'));
const output = join(root, 'tmp/message-group-moderation'); await mkdir(output, { recursive: true });
const socket = createServer(); await new Promise(r => socket.listen(0, '127.0.0.1', r));
const port = socket.address().port; await new Promise(r => socket.close(r));
const url = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/message-groups-fixture.php'], {
  cwd: root, windowsHide: true, env: { ...process.env, ERC_GROUP_TEST_DB: join(temp, 'messages.sqlite') },
});
let logs = ''; server.stderr.on('data', b => logs += b); server.stdout.on('data', b => logs += b);
let browser;
try {
  for (let i = 0; i < 50; i++) {
    const ready = await new Promise(resolve => get(url, response => { response.resume(); response.on('end', () => resolve(response.statusCode === 200)); }).on('error', () => resolve(false)));
    if (ready) break; await new Promise(r => setTimeout(r, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  for (const [width, motion] of [[1280,'no-preference'],[768,'no-preference'],[390,'no-preference'],[320,'reduce']]) {
    const context = await browser.newContext({ viewport: { width, height: 850 }, reducedMotion: motion });
    const page = await context.newPage(); const errors = []; page.on('pageerror', error => errors.push(error.message));
    const post = async (path, data) => {
      const response = await context.request.post(url + path, { data }); const result = await response.json();
      assert.equal(result.ok, true, result.error); return result;
    };
    const name = `Private Operations ${width}`;
    const created = await post('/api/messages', { mode:'group',recipient_user_ids:[2,3],group_name:name,message:'Private content not for administrators outside the group' });
    const id = created.conversation_id;
    await post(`/api/messages/${id}/group`,{action:'leave'});
    await page.goto(url + '/messages?groups=1');
    const admin = page.locator('[data-message-admin-dialog]'); const group = page.locator('[data-group-dialog]');
    const card = admin.locator(`[data-admin-group-id="${id}"]`);
    await card.waitFor();
    assert.equal(await admin.locator('[data-message-admin-tab="groups"]').getAttribute('aria-selected'),'true');
    assert.ok(!await admin.innerText().then(text => text.includes('Private content')),'Admin list exposed private content');
    await admin.locator('[data-admin-group-search]').fill('zzzzzz'); assert.equal(await card.count(),0);
    await admin.locator('[data-admin-group-search]').fill('Two'); await card.waitFor();
    await card.locator('[data-manage-group]').click();
    await group.waitFor({state:'visible'});
    await page.waitForTimeout(250); // Shared dialog focus settles before field editing.
    assert.equal(await group.locator('[data-group-members] input[value="1"]').isChecked(),false,'Moderator was silently added');
    assert.equal(await group.locator('[data-group-owner]').inputValue(),'2');
    assert.ok(await group.locator('[data-group-leave]').isHidden());
    assert.equal(await group.locator('[data-group-delete-section]').getAttribute('open'),null);
    await group.locator('[data-group-name]').fill(name+' Renamed');
    await group.locator('[data-group-owner]').selectOption('3');
    await page.locator('[data-messages-root]').evaluate(node => node.dispatchEvent(new Event('erc:live-update')));
    await page.waitForTimeout(250);
    assert.equal(await group.locator('[data-group-name]').inputValue(),name+' Renamed','Live update overwrote draft');
    await group.locator('[data-group-save]').click(); await group.waitFor({state:'hidden'});
    await card.locator('strong').filter({hasText:name+' Renamed'}).waitFor();
    assert.match(await card.innerText(),/Owner: Three/);
    const forbidden = await context.request.get(`${url}/api/messages/${id}`); assert.equal(forbidden.status(),422,'Moderator gained chat access');

    await card.locator('[data-manage-group]').click(); await group.waitFor({state:'visible'});
    await group.locator('[data-group-name]').fill('Unsaved Stale Draft');
    const peer = await context.request.post(`${url}/api/messages/${id}/group`, {headers:{'X-Test-User':'3'}, data:{name:name+' Changed By Owner',member_user_ids:[2]}});
    assert.equal((await peer.json()).ok,true);
    const [stale] = await Promise.all([page.waitForResponse(response=>response.url()===`${url}/api/messages/admin/groups/${id}`&&response.request().method()==='POST'),group.locator('[data-group-save]').click()]);
    assert.match((await stale.json()).error,/changed since/);
    await page.waitForFunction(()=>document.querySelector('[data-group-dialog]').getAttribute('aria-busy')==='false');
    assert.equal(await group.locator('[data-group-name]').inputValue(),'Unsaved Stale Draft');
    assert.ok(await group.isVisible(),'Stale edit closed the editor');
    await group.locator('[data-group-reload]').click();
    await page.locator('[data-confirm-dialog] [data-confirm-button]').click();
    await page.waitForFunction(expected => document.querySelector('[data-group-name]').value===expected,name+' Changed By Owner');
    await group.locator('[data-group-end]').click();
    await page.locator('[data-confirm-dialog] [data-confirm-button]').click(); await group.waitFor({state:'hidden'});
    assert.equal(await card.count(),0,'Closed group remained under active filter');
    await admin.locator('[data-admin-group-status]').selectOption('closed'); await card.waitFor();
    assert.match(await card.innerText(),/Closed/);
    await card.locator('[data-manage-group]').click(); await group.waitFor({state:'visible'});
    assert.equal(await group.locator('[data-group-name]').getAttribute('readonly'),'');
    assert.ok(await group.locator('[data-group-save]').isHidden());
    await group.locator('[data-group-reopen]').click(); await page.locator('[data-confirm-dialog] [data-confirm-button]').click(); await group.waitFor({state:'hidden'});
    await admin.locator('[data-admin-group-status]').selectOption('all'); await card.waitFor();
    await admin.evaluate(async node=>{await Promise.all(node.getAnimations({subtree:true}).map(animation=>animation.finished.catch(()=>{})));});
    await admin.screenshot({path:join(output,`groups-${width}.png`)});
    await card.locator('[data-manage-group]').click(); await group.waitFor({state:'visible'});
    await group.locator('[data-group-delete-section] summary').click();
    assert.ok(await group.locator('[data-group-delete]').isDisabled());
    await group.locator('[data-group-delete-name]').fill('Wrong'); assert.ok(await group.locator('[data-group-delete]').isDisabled());
    await group.locator('[data-group-delete-name]').fill(name+' Changed By Owner'); assert.ok(await group.locator('[data-group-delete]').isEnabled());
    await group.locator('[data-group-delete]').scrollIntoViewIfNeeded();
    await group.screenshot({path:join(output,`manage-${width}.png`)});
    const bounds = await group.evaluate(node => {
      const r=node.getBoundingClientRect(), f=node.querySelector('.dialog-foot').getBoundingClientRect();
      return {left:r.left,right:r.right,bottom:r.bottom,footer:f.bottom,client:node.clientWidth,scroll:node.scrollWidth,height:innerHeight};
    });
    assert.ok(bounds.left>=-1&&bounds.right<=width+1&&bounds.bottom<=bounds.height+1&&bounds.footer<=bounds.bottom+1&&bounds.scroll<=bounds.client+1,JSON.stringify(bounds));
    await page.setViewportSize({width,height:460});
    const footer=await group.locator('.dialog-foot').boundingBox();
    assert.ok(footer.y+footer.height<=461,'Manage Group footer clipped on short screens');
    await page.setViewportSize({width,height:850});
    await group.locator('[data-group-delete]').click();
    await page.locator('[data-confirm-dialog]').waitFor({state:'visible'});
    await page.locator('[data-confirm-dialog]').getByRole('button',{name:'Cancel',exact:true}).click();
    assert.ok(await group.isVisible(),'Cancelling deletion closed the editor');
    await group.locator('[data-group-delete]').click(); await page.locator('[data-confirm-dialog] [data-confirm-button]').click(); await group.waitFor({state:'hidden'});
    await page.waitForFunction(id => !document.querySelector(`[data-admin-group-id="${id}"]`),id);
    const check=(await (await context.request.get(url+'/api/messages/admin/groups')).json()).data.groups;
    assert.ok(!check.some(item=>item.id===id),'Deleted group survived');
    const staff=await context.request.get(url+'/api/messages/admin/groups',{headers:{'X-Test-User':'2'}}); assert.equal(staff.status(),422);
    assert.deepEqual(errors,[]);
    console.log(`${width}px (${motion}): real moderation, non-member privacy, filtering, owner changes, stale drafts/reload, close/reopen, typed/cancellable deletion and viewport passed.`);
    await context.close();
  }
} catch(error) { console.error(logs.slice(-2500)); throw error; }
finally { await browser?.close(); server.kill(); await new Promise(r=>server.once('exit',r)); await rm(temp,{recursive:true,force:true}); }

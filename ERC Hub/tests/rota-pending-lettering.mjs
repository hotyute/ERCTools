import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const normal='generated.rota.div-shift-cell.button-rota-cell-button.span-cell-shift';
const pending=normal+'-pending';
const notedPending='generated.rota.div-shift-cell.button-rota-cell-button-has-shift-note.span-cell-shift-pending';
const holiday=normal.replace('div-shift-cell','div-shift-cell-bank-holiday');
const holidayPending=holiday+'-pending';
try {
 for(const [name,settings,weight,classes=''] of [
  ['normal settings',{text_bold:{[normal]:true},text_sizes:{[normal]:125}},'900'],
  ['legacy pending settings',{text_bold:{[pending]:true},text_sizes:{[pending]:140}},'900'],
  ['legacy note and pending settings',{text_bold:{[notedPending]:true},text_sizes:{[notedPending]:125}},'900'],
  ['legacy Bank Holiday settings',{text_bold:{[holiday]:true},text_sizes:{[holiday]:125}},'900'],
  ['legacy Bank Holiday pending settings',{text_bold:{[holidayPending]:true},text_sizes:{[holidayPending]:140}},'900'],
  ['normal settings override holiday settings',{text_bold:{[normal]:true,[holiday]:true},text_sizes:{[normal]:125,[holiday]:80}},'900'],
  ['normal default overrides legacy holiday bold',{text_bold:{[normal]:false,[holiday]:true},text_sizes:{[normal]:100,[holiday]:140}},'800'],
  ['normal settings take precedence',{text_bold:{[normal]:true,[pending]:true},text_sizes:{[normal]:125,[pending]:80}},'900'],
  ['saving and selected cells',{text_bold:{[normal]:true},text_sizes:{[normal]:125}},'900','cell-saving cell-error is-selected selection-top selection-right'],
  ['legacy saving and selection settings',{text_bold:{[normal.replace('.span-', '-cell-saving-selection-top.span-')]:true},text_sizes:{[normal.replace('.span-', '-cell-saving-selection-top.span-')]:125}},'900'],
  ['unmodified default',{text_bold:{},text_sizes:{}},'800'],
 ]) {
  const page=await browser.newPage({viewport:{width:390,height:800}}),errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.setContent(`<body data-page="rota" data-notifications-live="0" data-session-idle-minutes="0"><main class="page-content">
   <div class="shift-cell"><button class="rota-cell-button ${classes}"><span class="cell-shift" data-case="normal">N/CS</span></button></div>
   <div class="shift-cell"><button class="rota-cell-button has-shift-note ${classes}"><span class="cell-shift pending" data-case="pending">N/CS</span></button></div>
   ${['bank-holiday','bank-holiday weekend','bank-holiday today','weekend today bank-holiday','today custom-day-colour bank-holiday','bank-holiday position-change-date-column position-change-cell'].flatMap(cellClasses=>[false,true].map(pending=>`<div class="shift-cell ${cellClasses}"><button class="rota-cell-button has-shift-note ${classes}"><span class="cell-shift${pending?' pending':''}" data-case="holiday">D/?</span></button></div>`)).join('')}
   <div class="shift-cell bank-holiday"><button class="rota-cell-button has-cell-text"><span class="cell-text-note" style="font-weight:400;font-style:italic;text-align:left" data-case="note">Personal Text Note</span></button></div>
   <div class="date-head bank-holiday"><em class="bank-holiday-badge">BH</em></div>
   <div class="example"><span class="status-label pending" data-case="other">Other Pending Status</span></div>
   </main><template data-site-editor-state></template></body>`);
  await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
  await page.evaluate(settings=>{document.querySelector('[data-site-editor-state]').content.textContent=JSON.stringify(settings);},settings);
  await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
  await page.addScriptTag({path:resolve(root,'public/assets/site-editor.js')});
  const values=await page.locator('.cell-shift').evaluateAll(nodes=>nodes.map(node=>{const style=getComputedStyle(node);return {key:node.dataset.siteSizeKey,weight:style.fontWeight,font:style.fontFamily,size:style.fontSize};}));
  values.slice(1).forEach(value=>assert.deepEqual(values[0],value,`${name}: holiday, day highlighting or pending changed lettering`));
  assert.equal(values[0].key,normal);assert.equal(values[0].weight,weight);
  assert.match(await page.locator('[data-case="pending"]').evaluate(node=>getComputedStyle(node).backgroundImage),/repeating-linear-gradient/);
  assert.match(await page.locator('[data-case="other"]').getAttribute('data-site-size-key'),/span-pending$/,'Other modules lost their distinct pending styles');
  const noteStyle=await page.locator('[data-case="note"]').evaluate(node=>({weight:getComputedStyle(node).fontWeight,fontStyle:getComputedStyle(node).fontStyle,align:getComputedStyle(node).textAlign}));
  assert.deepEqual(noteStyle,{weight:'400',fontStyle:'italic',align:'left'},'A text note inherited shift lettering.');
  assert.equal(await page.locator('.bank-holiday-badge').evaluate(node=>getComputedStyle(node).backgroundColor),'rgb(155, 116, 31)','The BH badge lost its colour.');
  assert.deepEqual(errors,[]);
  console.log(`Rota lettering: ${name}; Bank Holiday, weekend/today, pending, position changes and independent note styles passed.`);
  await page.close();
 }
} finally {await browser.close();}

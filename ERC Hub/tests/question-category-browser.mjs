import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {mkdir} from 'node:fs/promises';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const output=resolve(root,'runtime/question-category-browser-20261021');await mkdir(output,{recursive:true});
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
  for(const [width,height,reducedMotion,editor] of [[1440,950,'no-preference',true],[1920,920,'reduce',true],[1024,560,'reduce',true],[768,800,'no-preference',false],[390,844,'reduce',true],[320,480,'reduce',false]]){
    const html=execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/question-bank-fixture.php')],{encoding:'utf8',env:{...process.env,QUESTION_BANK_EDITOR:editor?'1':'0',QUESTION_BANK_CATEGORIES:'many'}});
    assert.doesNotMatch(html,/(?:Warning|Fatal error|Deprecated):/);
    const page=await browser.newPage({viewport:{width,height},reducedMotion});page.setDefaultTimeout(10000);
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://category-browser.test/**',route=>route.request().isNavigationRequest()?route.fulfill({contentType:'text/html',body:html}):route.abort());
    await page.goto('https://category-browser.test/admin?tab=questions');
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(()=>{
      window.__categoryWrites=[];window.__categoryAnimations=0;
      window.__fixtureCategories=JSON.parse(document.querySelector('[data-admin-state]').content.textContent).tests.categories;
      window.ERCHub.toast=()=>{};
      window.ERCHub.api=async(path,options)=>{
        window.__categoryWrites.push({path,...options});
        const changed=window.__fixtureCategories.find(category=>category.id===3);
        changed.name=options.body.name;changed.path=`MTA / ${changed.name}`;
        return{ok:true,categories:structuredClone(window.__fixtureCategories)};
      };
      const animate=Element.prototype.animate;
      Element.prototype.animate=function(...args){if(this.matches('[data-question-browser-body]'))window.__categoryAnimations++;return animate.apply(this,args);};
    });
    await page.addScriptTag({path:resolve(root,'public/assets/site-editor.js')});
    await page.addScriptTag({path:resolve(root,'public/assets/admin.js')});
    const picker=page.locator('[data-question-category-index]');
    const summary=picker.locator(':scope > summary');
    const body=picker.locator('[data-question-browser-body]');
    const list=picker.locator('[data-question-browser-list]');
    const search=picker.locator('[data-question-browser-search]');
    const selected=picker.locator('[data-question-browser-current]');
    const filter=page.locator('[data-question-category-filter]');
    const open=async()=>{if(await summary.getAttribute('aria-expanded')!=='true')await summary.click();await page.waitForFunction(()=>!document.querySelector('[data-question-browser-body]').getAnimations().some(animation=>animation.playState==='running'));};
    const close=async()=>{await search.press('Escape');await body.waitFor({state:'hidden'});};
    async function fit(label){
      const metrics=await picker.evaluate(picker=>{
        const list=picker.querySelector('[data-question-browser-list]');
        return{outer:picker.scrollWidth-picker.clientWidth,list:list.scrollWidth-list.clientWidth,height:list.clientHeight,scrolls:list.scrollHeight>list.clientHeight,
          overflowing:[...list.querySelectorAll('[data-question-category-jump]:not([hidden])')].filter(button=>button.scrollWidth>button.clientWidth+1).length};
      });
      assert.ok(metrics.outer<=1&&metrics.list<=1&&!metrics.overflowing,`${label}: horizontal clipping/overflow ${JSON.stringify(metrics)}`);
      assert.ok(metrics.height<=Math.min(360,height*.48)+1,`${label}: the category list is not height bounded.`);
      return metrics;
    }
    assert.equal(await body.isVisible(),false,'Categories should start compact.');
    assert.equal(await picker.evaluate(node=>node.getBoundingClientRect().height<100),true);
    await summary.press('Enter');await open();
    assert.equal(await list.locator('[data-question-category-jump]').count(),65);
    assert.equal(await list.locator('[data-question-browser-group="2"] [data-question-category-jump="3"]').count(),1,'The child is not grouped with its parent.');
    assert.ok((await fit(`${width}px all categories`)).scrolls,'Large category sets should scroll vertically.');
    await list.screenshot({path:resolve(output,`categories-${width}.png`)});
    await search.fill('Physical Barriers');
    assert.deepEqual(await list.locator('[data-question-category-jump]:visible').evaluateAll(nodes=>nodes.map(node=>node.dataset.questionCategoryJump)),['2','3'],'Search must retain the matching category’s ancestor.');
    assert.equal(await filter.inputValue(),'','Searching categories unexpectedly filtered questions.');
    await picker.locator('[data-question-category-jump="3"]').click();
    await body.waitFor({state:'hidden'});
    assert.equal(await filter.inputValue(),'3');
    assert.equal(await selected.innerText(),'MTA / Physical Barriers to Delay and Discourage');
    assert.equal(await page.locator('[data-question-row]:not([hidden])').count(),2,'Selecting a category did not use the existing filter.');
    assert.equal(await summary.evaluate(node=>node===document.activeElement),true,'Closing the browser lost keyboard focus.');
    await open();await search.fill('');
    assert.equal(await picker.locator('[data-question-category-jump="3"]').getAttribute('aria-pressed'),'true');
    await picker.locator('[data-question-category-jump="2"]').click();await body.waitFor({state:'hidden'});
    assert.equal(await filter.inputValue(),'2');
    assert.equal(await page.locator('[data-question-row]:not([hidden])').count(),2,'Parent selection omitted descendant questions.');
    await filter.selectOption('4');
    assert.equal(await selected.innerText(),"Martyn's Law",'The dropdown and browser summary got out of sync.');
    assert.equal(await picker.locator('[data-question-category-jump="4"]').getAttribute('aria-pressed'),'true');
    await open();await search.fill('unfindable category');
    assert.equal(await picker.locator('[data-question-browser-empty]').isVisible(),true);
    assert.equal(await filter.inputValue(),'4');
    await close();assert.equal(await summary.evaluate(node=>node===document.activeElement),true);
    await open();await search.fill('');
    await picker.locator('[data-question-category-jump="65"]').scrollIntoViewIfNeeded();
    await fit(`${width}px deeply nested long name`);
    await picker.locator('[data-question-category-jump="65"]').click();await body.waitFor({state:'hidden'});
    assert.equal(await page.locator('[data-question-row]:not([hidden])').count(),0,'An empty category should remain selectable.');
    assert.equal(await picker.evaluate(node=>node.scrollWidth<=node.clientWidth+1),true,'The selected long breadcrumb overflowed.');
    await open();await search.fill('');
    await picker.locator('[data-question-category-jump=""]').click();await body.waitFor({state:'hidden'});
    assert.equal(await filter.inputValue(),'');
    assert.equal(await selected.innerText(),'All categories');
    assert.equal(await page.locator('[data-question-row]:not([hidden])').count(),4);
    await open();await summary.click();await summary.click();await summary.click();await body.waitFor({state:'hidden'});
    assert.equal(await page.evaluate(()=>window.__categoryWrites.length),0,'Browsing or filtering categories wrote to the server.');
    assert.equal(await page.evaluate(()=>window.__categoryAnimations>0),reducedMotion!=='reduce','Disclosure animations did not respect reduced motion.');
    if(width===1440){
      await filter.selectOption('3');await open();await search.fill('physical');
      await page.locator('[data-question-category-manager-toggle]').click();
      await page.locator('[data-question-category-rename="3"]').click();
      const rename=page.locator('[data-question-category-inline-form="rename"]');
      await rename.locator('[name=name]').fill('Updated Physical Barriers');
      await rename.locator('[type=submit]').click();
      await page.waitForFunction(()=>document.querySelector('[data-question-browser-current]').textContent==='MTA / Updated Physical Barriers');
      assert.equal(await summary.getAttribute('aria-expanded'),'true','Refreshing categories closed the open browser.');
      assert.equal(await search.inputValue(),'physical','Refreshing categories lost the category search.');
      assert.match(await picker.locator('[data-question-category-jump="3"]').innerText(),/Updated Physical Barriers/);
      assert.equal(await page.evaluate(()=>window.__categoryWrites.length),1);
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(`Category browser ${width}x${height}: compact disclosure, 65 nested categories, wrapping, bounded vertical scroll, ancestor search, filters/counts, keyboard, animations and refresh passed.`);
  }
}finally{await browser.close();}

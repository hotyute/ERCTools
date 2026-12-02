import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {mkdir} from 'node:fs/promises';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const output=resolve(root,'runtime/question-bank-viewport-20261021');
await mkdir(output,{recursive:true});
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
  for(const [width,height,editorEnabled] of [[1536,736,true],[1920,920,true],[1366,600,false],[1024,560,true],[800,370,true],[390,844,true],[320,480,false]]){
    const html=execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/question-bank-fixture.php')],{encoding:'utf8',env:{...process.env,QUESTION_BANK_EDITOR:editorEnabled?'1':'0'}});
    assert.doesNotMatch(html,/(?:Warning|Fatal error|Deprecated):/);
    const page=await browser.newPage({viewport:{width,height},reducedMotion:'reduce'});
    page.setDefaultTimeout(10000);
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://question-bank.test/**',route=>route.request().isNavigationRequest()?route.fulfill({contentType:'text/html',body:html}):route.abort());
    await page.goto('https://question-bank.test/admin?tab=questions');
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(()=>{
      window.__questionWrites=[];window.__questionReloads=0;
      window.ERCHub.api=async(path,options)=>{window.__questionWrites.push({path,...options});return{ok:true};};
      const schedule=window.setTimeout;
      window.setTimeout=(callback,delay,...args)=>delay===450?++window.__questionReloads:schedule(callback,delay,...args);
    });
    await page.addScriptTag({path:resolve(root,'public/assets/site-editor.js')});
    await page.addScriptTag({path:resolve(root,'public/assets/admin.js')});
    await page.locator('[data-question-expand-all]').click();
    const dialog=page.locator('[data-question-dialog]');
    const form=dialog.locator('form');
    const editor=dialog.locator('[data-choice-options]');
    async function geometry(label,target=dialog){
      const state=await target.evaluate(dialog=>{
        const rect=dialog.getBoundingClientRect(),body=dialog.querySelector('.dialog-body'),editor=dialog.querySelector('[data-choice-options]');
        const save=dialog.querySelector('[type=submit]'),saveRect=save.getBoundingClientRect();
        const fields=[...body.children].filter(node=>node.getBoundingClientRect().height>0);
        return{top:rect.top,bottom:rect.bottom,left:rect.left,right:rect.right,viewport:{width:innerWidth,height:innerHeight},
          bodyHeight:body.clientHeight,bodyOverflow:body.scrollWidth-body.clientWidth,
          editorHeight:editor?.clientHeight??0,editorContent:editor?.scrollHeight??0,editorHidden:!editor||editor.hidden,
          overlap:fields.some((field,index)=>index&&field.getBoundingClientRect().top<fields[index-1].getBoundingClientRect().bottom-1),
          saveVisible:saveRect.top>=rect.top&&saveRect.bottom<=Math.min(rect.bottom,innerHeight),
          saveReachable:save.contains(document.elementFromPoint(saveRect.x+saveRect.width/2,saveRect.y+saveRect.height/2))};
      });
      assert.ok(state.top>=-1&&state.left>=-1&&state.bottom<=height+1&&state.right<=width+1,`${label}: popup escapes the viewport: ${JSON.stringify(state)}`);
      assert.ok(state.bodyHeight>0&&state.bodyOverflow<=1,`${label}: popup body overflows horizontally.`);
      assert.ok(state.saveVisible&&state.saveReachable,`${label}: Save question is not reachable.`);
      if(state.overlap||(!state.editorHidden&&state.editorHeight<state.editorContent-1))await page.screenshot({path:resolve(output,'question-clipped-before.png')});
      assert.equal(state.overlap,false,`${label}: form fields overlap.`);
      if(!state.editorHidden)assert.ok(state.editorHeight>=state.editorContent-1,`${label}: answers are clipped: ${JSON.stringify(state)}`);
      return state;
    }
    for(const [id,count] of [[1,4],[2,12],[3,0],[4,0]]){
      await page.locator(`[data-question-row][data-question-id="${id}"]`).locator('[data-edit-question]').click();
      await dialog.waitFor({state:'visible'});
      const label=`${width}x${height}, editor ${editorEnabled}, question ${id}`;
      assert.equal(await dialog.locator('[data-choice-row]:visible').count(),count);
      await geometry(label);
      if(count){
        await dialog.locator('[data-choice-text]').last().focus();
        assert.ok(await dialog.locator('[data-choice-text]').last().evaluate(input=>{
          const box=input.getBoundingClientRect(),body=input.closest('.dialog-body').getBoundingClientRect(),editor=input.closest('.question-answer-editor').getBoundingClientRect();
          return box.top>=Math.max(body.top,editor.top)-1&&box.bottom<=Math.min(body.bottom,editor.bottom)+1;
        }),`${label}: last answer cannot be scrolled into view.`);
        await dialog.locator('[data-add-answer]').scrollIntoViewIfNeeded();
        await geometry(label+' at last answer');
        if(id===1)await page.screenshot({path:resolve(output,`question-fixed-${width}x${height}.png`)});
      }
      await dialog.locator('.dialog-close').click();
    }
    await page.locator('[data-new-question]').click();
    await form.locator('[name=question_text]').fill('A newly created question with dynamic answers.');
    await dialog.locator('[data-choice-text]').nth(0).fill('First answer');
    await dialog.locator('[data-choice-text]').nth(1).fill('Second answer');
    await dialog.locator('[data-choice-correct]').nth(0).check();
    await dialog.locator('[data-add-answer]').click();
    assert.equal(await dialog.locator('[data-choice-text]').count(),3);
    assert.equal(await dialog.locator('[data-choice-text]').last().evaluate(input=>input===document.activeElement),true);
    await dialog.locator('[data-choice-text]').last().fill('Third answer');
    await geometry(`${width}x${height} add answer`);
    await dialog.locator('[data-choice-text]').last().press('Enter');
    assert.equal(await dialog.locator('[data-choice-text]').count(),4);
    assert.equal(await dialog.locator('[data-choice-text]').last().evaluate(input=>input===document.activeElement),true);
    await dialog.locator('[data-choice-remove]').last().click();
    await dialog.locator('[data-choice-remove]').last().click();
    assert.equal(await dialog.locator('[data-choice-text]').count(),2);
    await form.locator('[name=question_type]').selectOption('true_false');
    assert.equal(await editor.isVisible(),false);
    await form.locator('[name=question_type]').selectOption('multiple');
    assert.equal(await editor.isVisible(),true);
    await dialog.locator('[data-choice-correct]').nth(1).check();
    await geometry(`${width}x${height} type switching`);
    await form.locator('[name=category_choice]').selectOption('__new__');
    await form.locator('[name=new_category]').fill('Additional category');
    await form.locator('[name=question_text]').evaluate(input=>input.style.height='240px');
    await geometry(`${width}x${height} new category and resized question`);
    await form.locator('[name=category_choice]').selectOption('1');
    await dialog.locator('[type=submit]').click();
    assert.equal(await page.evaluate(()=>window.__questionWrites.length),1);
    const saved=await page.evaluate(()=>window.__questionWrites[0]);
    assert.deepEqual(saved.body.options,['First answer','Second answer']);
    assert.deepEqual(saved.body.correct_answers,['0','1']);
    await dialog.locator('.dialog-close').click();
    // This fixture omits the layout's sidebar navigation; open the sibling
    // form directly to check the same shared grid without unrelated page data.
    await page.locator('[data-test-dialog]').evaluate(node=>window.ERCHub.showDialog(node));
    await geometry(`${width}x${height} shared test form`,page.locator('[data-test-dialog]'));
    await page.locator('[data-test-dialog] .dialog-close').click();
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(`Question Bank ${width}x${height}, editor ${editorEnabled}: viewport, unclipped 2–12 answers, body scroll, fixed actions, all types and shared add/remove/save passed.`);
  }
}finally{await browser.close();}

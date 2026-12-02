import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname,resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs/promises';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const { chromium }=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const palette=[
  ['Day','#FFFF00','#000000','#e6e600','D'],['Soft Day','#F4D35E','#5F4700','#dcbe55','D'],['Night','#FF0000','#000000','#ffffff','N'],
  ['Leave','#667085','#FFFFFF','#ffffff','L'],['Owed','#69A7E8','#173F66','#ffffff','DO'],['Custom Dark','#14263B','#FFFFFF','#ffffff','D'],
  ['Custom Pale','#FCF9EF','#14263B','#e3e0d7','CUSTOM'],['Custom Text','#FFFFFF','#888888','#e6e6e6','CUSTOM'],
];
const output=resolve(root,'runtime/rota-pending-stripes-do-light-20261106');await fs.mkdir(output,{recursive:true});
const luminance=rgb=>rgb.map(value=>value/255).map(value=>value<=.04045?value/12.92:((value+.055)/1.055)**2.4).reduce((sum,value,index)=>sum+value*[.2126,.7152,.0722][index],0);
const rgb=hex=>[1,3,5].map(offset=>parseInt(hex.slice(offset,offset+2),16));
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try {
  for(const [layout,width] of [['classic',1440],['sticky',390]]) {
    const fixture=JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/test_rota_position_accounts.php')],{encoding:'utf8',env:{...process.env,ERC_ROTA_POSITION_ACCOUNTS_FIXTURE:'1',ERC_ROTA_FIXTURE_LAYOUT:layout}}));
    const page=await browser.newPage({viewport:{width,height:1000},reducedMotion:'reduce'}),errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://rota-stripes.test/**',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:fixture.html}));
    await page.goto('https://rota-stripes.test/rota');
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.evaluate(({data,palette})=>{
      document.body.dataset.notificationsLive='0';document.body.dataset.sessionIdleMinutes='0';document.body.dataset.page='rota';
      document.querySelector('#rotaApp').dataset.manageTeam='false';
      localStorage.setItem('erc-hub-rota-view','month');localStorage.setItem('erc-hub-rota-fit-month','false');
      const model=structuredClone(data),sample=Object.values(model.entries).find(entry=>entry.staff_id===101);
      model.cell_notes ||= {};
      palette.forEach(([name,color,text_color,,type_code],index)=>{
        const date=model.days[index].date,key=`101:${date}`;
        delete model.cell_notes[key];
        model.entries[key]={...sample,kind:'shift',staff_id:101,shift_date:date,type_code,display_code:`${type_code==='CUSTOM'?'D':type_code}/?`,color,text_color,wrap_text:true,text_size_px:null,
          note:'',confirmed:false,extra_duty:false,shift_swap:false,pattern_changed:false,pending_confirmation:true};
      });
      window.__stripes={data:model,streams:[]};
      window.EventSource=class{constructor(){this.listeners={};window.__stripes.streams.push(this);}addEventListener(name,listener){this.listeners[name]=listener;}close(){}};
    },{data:fixture.data,palette});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(()=>{
      window.ERCHub.toast=()=>{};
      window.ERCHub.api=async path=>{
        if(path.startsWith('/api/rota/month?'))return {data:structuredClone(window.__stripes.data)};
        if(path.startsWith('/api/rota/revision?'))return {revision:window.__stripes.data.revision};
        throw new Error('Unexpected stripes request: '+path);
      };
    });
    for(const asset of ['rota-personal-colours.js','rota.js']) await page.addScriptTag({path:resolve(root,'public/assets',asset)});
    const dates=fixture.data.days.slice(0,palette.length).map(day=>day.date);
    const gallery=[];
    for(let index=0;index<palette.length;index++) {
      const [name,background,foreground,expectedInk,code]=palette[index],tile=page.locator(`.rota-cell-button[data-cell-key="101:${dates[index]}"] .cell-shift`);
      await tile.waitFor();
      const style=await tile.evaluate(node=>{
        const css=getComputedStyle(node),canvas=document.createElement('canvas'),context=canvas.getContext('2d');
        const colours=css.backgroundImage.match(/color\(srgb[^)]+\)|rgba?\([^)]+\)/g);
        context.fillStyle=colours.at(-1);context.fillRect(0,0,1,1);
        return {ink:css.getPropertyValue('--shift-stripe-ink').trim(),background:css.backgroundColor,gradient:css.backgroundImage,color:css.color,text:node.textContent,shadow:css.textShadow,band:[...context.getImageData(0,0,1,1).data]};
      });
      assert.equal(style.ink,expectedInk,`${name}: light backgrounds need a darker shade of their own colour.`);
      assert.match(style.gradient,/repeating-linear-gradient/);
      assert.equal(style.text,`${code==='CUSTOM'?'D':code}/?`);
      const base=rgb(background),ink=rgb(style.ink),alpha=style.band[3]/255;
      const expectedAlpha=expectedInk==='#ffffff'?.32:1;
      assert(Math.abs(alpha-expectedAlpha)<.01,'Dark shifts retain the original translucent white stripe; tonal shades remain solid.');
      assert.equal(style.shadow,'none','Shift lettering should return to its original plain style.');
      ink.forEach((channel,index)=>assert(Math.abs(channel-style.band[index])<=2,`${name}: the rendered stripe must use the contrast ink.`));
      const band=base.map((value,index)=>value*(1-alpha)+style.band[index]*alpha);
      const contrast=(Math.max(luminance(base),luminance(band))+.05)/(Math.min(luminance(base),luminance(band))+.05);
      assert(contrast>1.2,`${name}: stripe is too close to its background (${contrast}).`);
      if (expectedInk!=='#ffffff') {
        assert(luminance(ink)<luminance(base),`${name}: the stripe must be darker than the shift background.`);
        base.forEach((channel,index)=>{if(channel===0) assert.equal(ink[index],0,'Keep the original hue instead of adding an unrelated accent.');});
      }
      if (name==='Day' || name==='Soft Day' || name==='Owed') {
        const textContrast=(Math.max(luminance(ink),luminance(rgb(foreground)))+.05)/(Math.min(luminance(ink),luminance(rgb(foreground)))+.05);
        assert(textContrast>3,`${name}: the darker band must stay readable behind the bold shift text.`);
      }
      gallery.push({name,background,foreground,ink:style.ink,opacity:expectedAlpha*100,text:style.text});
    }
    // A live colour/status update must not retain the previous shift's stripe ink.
    await page.evaluate(()=>{
      const model=window.__stripes.data,key=`101:${model.days[0].date}`;
      model.entries[key].color='#14263B';model.entries[key].text_color='#FFFFFF';model.revision++;
      window.__stripes.streams.at(-1).listeners.rota({data:JSON.stringify({revision:model.revision})});
    });
    const firstTile=page.locator(`.rota-cell-button[data-cell-key="101:${dates[0]}"] .cell-shift`);
    await page.waitForFunction(date=>{
      const tile=document.querySelector(`.rota-cell-button[data-cell-key="101:${date}"] .cell-shift`);
      return tile?.style.getPropertyValue('--shift-stripe-ink')==='#ffffff' && getComputedStyle(tile).backgroundColor==='rgb(20, 38, 59)';
    },dates[0]);
    assert.equal(await firstTile.evaluate(node=>getComputedStyle(node).backgroundColor),'rgb(20, 38, 59)','Live changes must refresh the background and stripe together.');
    await page.evaluate(()=>{
      const model=window.__stripes.data;model.entries[`101:${model.days[0].date}`].pending_confirmation=false;model.revision++;
      window.__stripes.streams.at(-1).listeners.rota({data:JSON.stringify({revision:model.revision})});
    });
    await page.waitForFunction(date=>!document.querySelector(`.rota-cell-button[data-cell-key="101:${date}"] .cell-shift`)?.classList.contains('pending'),dates[0]);
    assert.equal(await firstTile.evaluate(node=>getComputedStyle(node).backgroundImage),'none','Confirmed/non-pending shifts must not keep stale stripes.');
    // Present the actual resolved tile colours at normal rota size for visual QA.
    await page.evaluate(gallery=>{
      const panel=document.createElement('section');panel.id='stripe-gallery';
      panel.style.cssText='position:fixed;z-index:99999;inset:20px auto auto 20px;padding:18px;background:white;border:1px solid #dce6eb;border-radius:12px;display:grid;grid-template-columns:repeat(2,130px);gap:16px';
      for(const item of gallery){const row=document.createElement('div');const label=document.createElement('small');label.textContent=item.name;
        const tile=document.createElement('span');tile.className='cell-shift pending';tile.textContent=item.text;tile.style.cssText=`--shift-bg:${item.background};--shift-fg:${item.foreground};--shift-stripe-ink:${item.ink};--shift-stripe-opacity:${item.opacity}%;width:46px;height:46px;margin-top:5px;font-family:Tahoma;font-weight:800`;
        row.append(label,tile);panel.append(row);}
      document.body.append(panel);
    },gallery);
    await page.locator('#stripe-gallery').screenshot({path:resolve(output,`${layout}-${width}.png`)});
    assert.deepEqual(errors,[]);
    await page.close();console.log(`Awaiting Reply stripes: ${layout} ${width}px, light/dark/custom backgrounds passed.`);
  }
} finally {await browser.close();}

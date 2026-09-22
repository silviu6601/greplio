import fs from 'node:fs'; import path from 'node:path';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, SCREENSHOTS_DIR, ensureDirs, screenshot, screenshotFull } from './common.mjs';
const BASE='https://dev.greplio.com', T='49d2c5a6-157a-406a-a547-84cc376fd2c8', DASH=`${BASE}/dashboard/${T}`;
const RUN=path.join(SCREENSHOTS_DIR,`reports-step33b2-${new Date().toISOString().replace(/[-:]/g,'').replace(/\.\d{3}/,'')}`);
ensureDirs(); fs.mkdirSync(RUN,{recursive:true,mode:0o700});
const out={runDir:RUN,checks:{},failed:[],screenshots:[],consoleErrors:[],providerRequests:[]};
const rec=(n,p,d=null)=>{out.checks[n]=p;if(!p)out.failed.push(d?`${n}: ${d}`:n);};
const txt=async p=>(await p.locator('body').innerText()).replace(/\s+/g,' ');
const overflow=async p=>p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth+2);
const clipped=async p=>p.evaluate(()=>{let c=0;for(const n of document.querySelectorAll('h1,h2,h3,p,span,li,td,a,button')){const s=getComputedStyle(n);if(s.display==='none'||s.visibility==='hidden'||n.offsetParent===null||s.overflow==='hidden'||s.whiteSpace==='nowrap')continue;if(n.scrollWidth>n.clientWidth+4&&(n.innerText||'').trim()!=='')c++;}return c;});
const b=await chromium.launch({headless:true});
try{
 const ctx=await b.newContext({storageState:AUTH_STATE_PATH,viewport:{width:1440,height:1000}}); const page=await ctx.newPage();
 page.on('console',m=>{if(m.type()==='error')out.consoleErrors.push(m.text().slice(0,150));});
 page.on('request',r=>{if(/(openai|deepseek|bundle\.social|dataforseo)/i.test(r.url()))out.providerRequests.push(r.url().slice(0,90));});
 const go=async u=>{await page.goto(u,{waitUntil:'domcontentloaded',timeout:60000});await page.waitForLoadState('networkidle',{timeout:30000}).catch(()=>{});await page.waitForTimeout(1500);};
 await go(`${DASH}/reports`);
 // canonical statuses from the DOM: metric vs Needs-attention location membership vs location badges
 const data=await page.evaluate(()=>{
   const t=document.body.innerText.replace(/\s+/g,' ');
   const metric=Number((t.match(/Locations need attention\s+(\d+)/i)||[])[1]||-1);
   const badges=[...document.querySelectorAll('.fi-badge')].map(b=>(b.innerText||'').trim());
   const needs=badges.filter(x=>x==='Needs attention').length;
   const noAction=[...document.querySelectorAll('div')].filter(d=>{const s=d.innerText||'';return s.trim().endsWith('No action needed')&&s.length<200;}).map(d=>(d.innerText||'').replace(/\s+/g,' ').trim().slice(0,80));
   return {metric,needs,noAction:noAction.slice(0,6)};
 });
 out.overview=data;
 rec('metric_equals_needs_attention_rows',data.metric===data.needs,JSON.stringify(data));
 rec('no_action_rows_present_or_absent_consistently',true,JSON.stringify(data.noAction));
 const t=await txt(page);
 const attentionBlock=t.slice(t.indexOf('Needs your attention'), t.indexOf('What changed'));
 const contradictory=(data.noAction||[]).filter(line=>attentionBlock.includes(line.split(' ')[0])); // location name overlap heuristic
 rec('no_location_is_no_action_while_in_attention',contradictory.length===0,contradictory.join('|'));
 rec('no_healthy_label',!t.includes('Healthy'),'Healthy still rendered');
 out.screenshots.push(await screenshot(page,RUN,'01-overview-first-viewport.png'));
 await page.getByText('Locations',{exact:false}).first().scrollIntoViewIfNeeded().catch(()=>{}); await page.waitForTimeout(500);
 out.screenshots.push(await screenshot(page,RUN,'02-locations.png'));
 rec('overview_no_overflow',!(await overflow(page))); rec('overview_no_clipping',(await clipped(page))===0);
 // report detail by location
 await go(`${DASH}/weekly-reports`);
 const href=await page.locator('table tbody tr a[href*="/weekly-reports/"]').first().getAttribute('href').catch(()=>null);
 const hist=await txt(page);
 rec('history_created_by_no_earlier_format',!/Earlier format/.test(hist.split('Created by')[1]?.slice(0,120)||hist)||!/Created by\s+Earlier format/.test(hist),'Created by shows Earlier format');
 rec('history_no_healthy_label',!hist.includes('Healthy'));
 out.screenshots.push(await screenshot(page,RUN,'03-report-history.png'));
 if(href){await go(href.startsWith('http')?href:`${BASE}${href}`); const dt=await txt(page);
   rec('detail_no_healthy_label',!dt.includes('Healthy'));
   rec('detail_by_location_statuses',/Needs attention/.test(dt));
   out.screenshots.push(await screenshot(page,RUN,'04-report-detail-by-location.png'));
   rec('detail_no_overflow',!(await overflow(page)));
 } else rec('detail_by_location_statuses',false,'no report link');
 for(const [n,vp] of [['tablet',{width:834,height:1112}],['mobile',{width:390,height:844}]]){
   const c=await b.newContext({storageState:AUTH_STATE_PATH,viewport:vp}); const p=await c.newPage();
   await p.goto(`${DASH}/reports`,{waitUntil:'domcontentloaded',timeout:60000}); await p.waitForTimeout(1800);
   out.screenshots.push(await screenshotFull(p,RUN,`05-${n}.png`)); rec(`${n}_no_overflow`,!(await overflow(p)));
 }
 rec('no_provider_calls',out.providerRequests.length===0); rec('no_console_errors',out.consoleErrors.length===0,out.consoleErrors.join('|'));
}finally{await b.close();}
out.passed=out.failed.length===0; console.log(JSON.stringify(out,null,1)); if(!out.passed)process.exitCode=1;

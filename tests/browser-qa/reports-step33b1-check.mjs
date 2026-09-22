import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';
import { AUTH_STATE_PATH, SCREENSHOTS_DIR, ensureDirs, screenshot, screenshotFull } from './common.mjs';
const BASE='https://dev.greplio.com', T='49d2c5a6-157a-406a-a547-84cc376fd2c8', DASH=`${BASE}/dashboard/${T}`;
const RUN=path.join(SCREENSHOTS_DIR,`reports-step33b1-${new Date().toISOString().replace(/[-:]/g,'').replace(/\.\d{3}/,'')}`);
ensureDirs(); fs.mkdirSync(RUN,{recursive:true,mode:0o700});
const out={runDir:RUN,checks:{},failed:[],screenshots:[],consoleErrors:[]};
const rec=(n,p,d=null)=>{out.checks[n]=p;if(!p)out.failed.push(d?`${n}: ${d}`:n);};
const txt=async p=>(await p.locator('body').innerText()).replace(/\s+/g,' ');
const overflow=async p=>p.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth+2);
const clipped=async p=>p.evaluate(()=>{let c=0;for(const n of document.querySelectorAll('h1,h2,h3,p,span,li,td,a,button')){const s=getComputedStyle(n);if(s.display==='none'||s.visibility==='hidden'||n.offsetParent===null||s.overflow==='hidden'||s.whiteSpace==='nowrap')continue;if(n.scrollWidth>n.clientWidth+4&&(n.innerText||'').trim()!=='')c++;}return c;});
const INTERNAL=['Canonical','HQ Reports','Generate HQ report','HQ Report'];
const browser=await chromium.launch({headless:true});
try{
  const ctx=await browser.newContext({storageState:AUTH_STATE_PATH,viewport:{width:1440,height:1000}});
  const page=await ctx.newPage();
  page.on('console',m=>{if(m.type()==='error')out.consoleErrors.push(m.text().slice(0,160));});
  const go=async u=>{await page.goto(u,{waitUntil:'domcontentloaded',timeout:60000});await page.waitForLoadState('networkidle',{timeout:30000}).catch(()=>{});await page.waitForTimeout(1200);};
  await go(`${DASH}/reports`);
  let t=await txt(page);
  const nav=await page.locator('.fi-sidebar a, nav a').evaluateAll(a=>a.map(x=>(x.innerText||'').trim()).filter(Boolean));
  out.sidebar=nav.filter(l=>/Overview|Report History|Reports/.test(l));
  rec('sidebar_has_overview',out.sidebar.includes('Overview'),out.sidebar.join('|'));
  rec('sidebar_has_report_history',out.sidebar.includes('Report History'),out.sidebar.join('|'));
  rec('locations_section_populated',/Needs attention|Watching|Healthy/.test(t)&&/RoofTop at Exchange Place/.test(t),'no location rows');
  rec('no_internal_terms_overview',!INTERNAL.some(x=>t.includes(x)),INTERNAL.join(','));
  out.screenshots.push(await screenshot(page,RUN,'01-overview-first-viewport.png'));
  await page.getByText('Locations',{exact:false}).first().scrollIntoViewIfNeeded().catch(()=>{});await page.waitForTimeout(500);
  out.screenshots.push(await screenshot(page,RUN,'02-locations-and-history.png'));
  rec('overview_no_overflow',!(await overflow(page)));
  rec('overview_no_clipping',(await clipped(page))===0);
  // Report History
  await go(`${DASH}/weekly-reports`);
  t=await txt(page);
  rec('history_title',t.includes('Report History'),t.slice(0,120));
  rec('history_subtitle',t.includes('Weekly, monthly and manually generated reports for this workspace.'));
  rec('history_no_internal_terms',!INTERNAL.some(x=>t.includes(x)),INTERNAL.join(','));
  rec('history_no_canonical_column',!/Canonical/.test(t));
  out.screenshots.push(await screenshot(page,RUN,'03-report-history-desktop.png'));
  const href=await page.locator('table tbody tr a[href*="/weekly-reports/"]').first().getAttribute('href').catch(()=>null);
  if(href){await go(href.startsWith('http')?href:`${BASE}${href}`);t=await txt(page);
    rec('detail_breadcrumb',/Reports/.test(t)&&/Report History/.test(t));
    rec('detail_title',/Weekly Report/.test(t),t.slice(0,120));
    out.screenshots.push(await screenshot(page,RUN,'04-weekly-report-detail.png'));
  } else rec('detail_breadcrumb',false,'no report link');
  // tablet + mobile
  for(const [name,vp] of [['tablet',{width:834,height:1112}],['mobile',{width:390,height:844}]]){
    const c=await browser.newContext({storageState:AUTH_STATE_PATH,viewport:vp});const p=await c.newPage();await p.goto(`${DASH}/reports`,{waitUntil:'domcontentloaded',timeout:60000});await p.waitForLoadState('networkidle',{timeout:30000}).catch(()=>{});await p.waitForTimeout(1500);
    out.screenshots.push(await screenshotFull(p,RUN,`05-${name}-overview.png`));
    rec(`${name}_no_overflow`,!(await overflow(p)));
    const nt=await txt(p);rec(`${name}_has_overview_and_history`,/Overview/.test(nt)&&/Report History/.test(nt));
  }
  rec('no_console_errors',out.consoleErrors.length===0,out.consoleErrors.join('|'));
}finally{await browser.close();}
out.passed=out.failed.length===0;
console.log(JSON.stringify(out,null,1));
if(!out.passed)process.exitCode=1;

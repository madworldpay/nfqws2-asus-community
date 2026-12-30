import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { readFile, stat } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const { chromium }=await import(process.env.NFQWS_PLAYWRIGHT_MODULE||'playwright');
const project=fileURLToPath(new URL('../',import.meta.url));
const publicDir=join(project,'webui/web/public');
const dist=process.env.NFQWS_PANEL_DIST||join(project,'webui/web/dist');
const conf=await readFile(join(project,'core/etc/nfqws2/nfqws2.conf'),'utf8');
const activeTitle='Дом.ру v2';
const profile={id:'dom-ru-v2',title:activeTitle,category:'provider',provider:'Дом.ру',region:'',description:'Рабочая стратегия',attribution:'Автор 1',updated_at:'2026-12-01T00:00:00Z',revision:1,min_build:1,size:2,sha256:'a'.repeat(64)};
const profiles=[...Array.from({length:36},(_,i)=>({...profile,id:'profile-'+i,title:'Профиль '+i})),profile];
const library={archive_date:'2026-12-01',attribution:'Автор 2',entries:[{id:'b'.repeat(24),title:activeTitle,group:'presets',attribution:'Автор 2'}]};
let choice={revision:'0'.repeat(32),monthly:false,interval_days:30,auto_apply:false,vpn:null,next_at:null};
let job=null;
let leaseStatus=null;
const calls=[];
const exports=[];
const exportFile=(type, schema_version, fields)=>{
 const bytes=Buffer.from(JSON.stringify({type:'nfqws2_'+type,schema_version,...fields}));
 return {type,filename:'NFQWS2_'+type.toUpperCase()+'_2026-01-01_00-00-00Z.json',byte_length:bytes.length,
  sha256:createHash('sha256').update(bytes).digest('hex'),data_base64:bytes.toString('base64')};
};
const exportBundle=withDns=>({version:4,submission_id:'abcef012-0000-4000-8000-0123456789ab',files:[
 exportFile('strategy',2,{mode:'config'}),
 exportFile('resources',2,{files:[],package_files:[],audit:{complete:true}}),
 ...(withDns?[exportFile('dns',1,{sources:[{complete:true}]} )]:[]),
]});
const snapshot=()=>({settings:choice,job,baseline_at:null,scheduler_ready:true,vpn:{connections:[{id:'wgc1@100',interface:'wgc1',protocol:'WireGuard'}],state:choice.vpn?'ready':'off',routes:[],last_error:null}});
const server=createServer(async(req,res)=>{
 try{
  const url=new URL(req.url,'http://127.0.0.1');
  if(req.method==='POST'){
   const chunks=[];for await(const chunk of req)chunks.push(chunk);const body=Buffer.concat(chunks);
   const params=new URLSearchParams([...await new Response(body,{headers:{'content-type':req.headers['content-type']}}).formData()].map(([key,value])=>[key,String(value)]));
   const cmd=params.get('cmd');calls.push(cmd);let value;let status=200;
   if(cmd==='status'){
    const mode=req.headers['x-mode']||'match';
    value={status:0,platform:req.headers['x-platform']||'asus-entware',nfqws2:true,service:true,anonym:true,authenticated:false,csrf_token:'fixture',version:'1.3.2-asus6+b153',strategy_picker:true,strategy_automation:true};
    if(mode!=='unknown')value.strategy_title=activeTitle;
    if(mode!=='legacy'&&mode!=='unknown')value.strategy_ref={source:'package',id:mode==='missing'?'removed-profile':'dom-ru-v2'};
    if(req.headers['x-lease-test']==='1'){
     if(leaseStatus==='core-transition'){value.status=1;value.service=false;}
     else if(leaseStatus==='unavailable'){status=503;value={error:'fixture_status_unavailable'};}
     else if(leaseStatus==='unauthorized'){status=401;value={error:'auth'};}
    }
   }else if(cmd==='filenames')value={status:0,files:['nfqws2.conf','nfqws2.log']};
   else if(cmd==='filecontent')value={status:0,filename:params.get('filename'),content:conf};
   else if(cmd==='smartdnsconfigstatus')value={routing:'inactive',status:{schema_version:1,state:'idle',request_id:null,preview_id:null,deadline_remaining_s:null}};
   else if(cmd==='importstatus')value={state:'idle',id:null,can_undo:false,config_saved:false,dns_draft_saved:false};
   else if(cmd==='importlocalpack')value=library;
   else if(cmd==='importcatalog') {if(req.headers['x-mode']==='catalog-error'){status=503;value={error:'catalog_unavailable'};}else value={schema_version:1,revision:1,build:153,profiles};}
   else if(cmd==='automationstatus')value=snapshot();
   else if(cmd==='automationsave'){
    assert.equal(params.get('revision'),choice.revision);
    choice={revision:'1'.repeat(32),monthly:params.get('monthly')==='1',interval_days:Number(params.get('interval_days')),auto_apply:params.get('auto_apply')==='1',vpn:params.get('vpn')||null,next_at:1797855000};value=snapshot();
   }else if(cmd==='automationcheck'){job={phase:'queued',code:null,probe_number:0,finished_at:null};value=snapshot();}
   else if(cmd==='automationcancel'){job={phase:'cancelled',code:null,probe_number:0,finished_at:1797855000};value=snapshot();}
   else if(cmd==='strategyexportinfo')value={origin:'active',sha256:'f'.repeat(64)};
   else if(cmd==='strategyexport'){const withDns=params.get('smartdns')==='1';
    assert.equal(params.get('dns_source'),withDns?'active':null);
    assert.equal(params.get('dns_sha256'),withDns?'f'.repeat(64):null);
    exports.push(withDns);value=exportBundle(withDns);}
   else if(cmd==='dpiterminalinfo')value={available:false,installed:false,code:'unsupported_runtime'};
   else {status=503;value={error:'fixture_unavailable'};}
   res.writeHead(status,{'content-type':'application/json'});res.end(JSON.stringify(value));return;
  }
  let path=join(dist,url.pathname.replace(/^\//,''));let data;
  if(url.pathname==='/index.php'&&(url.searchParams.has('strategy-picker')||url.searchParams.has('orchestrator'))){
   const tool=url.searchParams.has('strategy-picker')?'strategy-picker':'orchestrator';
   let html=await readFile(join(publicDir,tool,'index.html'),'utf8');
   if(tool==='strategy-picker')html=html.replace('href="picker.css"','href="/strategy-picker/picker.css"').replace('src="picker.js"','src="/strategy-picker/picker.js"');
   res.writeHead(200,{'content-type':'text/html'});res.end(html);return;
  }
  if(url.pathname.startsWith('/device-profiles-lab/')){
   const name=url.pathname.split('/').pop();
   path=join(project,['device-profiles-lab.html','device-profiles-lab.js'].includes(name)?'asus/device-profiles':'experimental/device-profiles',name);
  }
  if(!(await stat(path).catch(()=>null))?.isFile())path=join(dist,'index.html');
  data=await readFile(path);const ext=path.split('.').pop();
  res.writeHead(200,{'content-type':{js:'text/javascript',css:'text/css',html:'text/html',png:'image/png',webp:'image/webp',woff2:'font/woff2'}[ext]||'application/octet-stream'});res.end(data);
 }catch(error){res.writeHead(500);res.end(String(error));}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base='http://127.0.0.1:'+server.address().port;
const browser=await chromium.launch({headless:true,...(process.env.NFQWS_CHROMIUM_EXECUTABLE?{executablePath:process.env.NFQWS_CHROMIUM_EXECUTABLE}:{})});
try{
 for(const viewport of [{width:1366,height:900},{width:390,height:844}]){
  const page=await browser.newPage({viewport});page.setDefaultTimeout(10000);const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(()=>{localStorage.setItem('lang',JSON.stringify('ru'));localStorage.setItem('theme','dark');});
  await page.goto(base+'/');const header=page.locator('header').first();const strategy=header.locator('[data-active-strategy]');await strategy.waitFor();
  const height=(await header.boundingBox()).height;assert.ok(height<= (viewport.width<600?55:67),`header height ${height}`);
  await strategy.click();const row=page.locator('[data-active-catalog-row]');await row.waitFor();assert.equal(await row.count(),1);
  assert.equal(await row.getAttribute('aria-current'),'true');assert.ok((await row.innerText()).includes(activeTitle));
  assert.ok((await row.innerText()).includes('Автор 1'));const position=await row.evaluate(el=>{const list=el.closest('ul').closest('[data-strategy-block]').parentElement;const a=el.getBoundingClientRect(),b=list.getBoundingClientRect();return a.top>=b.top-1&&a.bottom<=b.bottom+1;});assert.equal(position,true,'active row scrolled into view');
  assert.equal(calls.includes('importcatalogload'),false);assert.equal(calls.includes('importapply'),false);
  await page.keyboard.press('Escape');await row.waitFor({state:'hidden'});
  const nav=page.getByRole('navigation',{name:'Разделы панели'});const navigate=async name=>{
   if(viewport.width<600)await header.getByRole('button',{name:'Развернуть меню'}).click();
   await nav.getByRole('tab',{name,exact:true}).click();
  };
  for(const [label,tool,h1] of [['Устройства','devices','Стратегии устройств'],['Подбор стратегий (бета)','strategy-picker','Подбор стратегий (бета)'],['Оркестратор (бета)','orchestrator','Оркестратор (бета)']]){
   await navigate(label);await page.waitForURL('**/tools/'+tool);
   const frame=page.locator('main iframe');await frame.waitFor();
   await frame.contentFrame().getByRole('heading',{name:h1,exact:true}).waitFor();
   assert.equal(await frame.contentFrame().locator('html').getAttribute('data-panel-embedded'),'true');
   assert.equal(await frame.contentFrame().locator('[data-panel-home]').isVisible(),false);
   assert.equal(await strategy.isVisible(),true);assert.ok(Math.abs((await header.boundingBox()).height-height)<=1);
   assert.equal(await header.getByRole('button',{name:'Импорт стратегий'}).isVisible(),true);
  }
  await navigate('DPI Detector');await page.waitForURL('**/tools/dpi-detector');await page.getByRole('region',{name:'DPI Detector'}).waitFor();
  assert.equal(await page.getByRole('dialog',{name:'DPI Detector'}).count(),0);assert.equal(await strategy.isVisible(),true);
  await page.evaluate(()=>window.scrollTo(0,document.documentElement.scrollHeight));assert.ok((await header.boundingBox()).y>=-1);
  await navigate('Автоматизация');await page.waitForURL('**/tools/automation');await page.getByRole('heading',{name:'Автоматизация'}).waitFor();
  assert.ok(await page.getByRole('button',{name:'Проверить сейчас'}).isEnabled());
  if(viewport.width===1366){
   await page.getByRole('checkbox',{name:'Проверять автоматически'}).check();await page.getByRole('checkbox',{name:'Автоматически применять улучшения'}).check();
   const interval=page.getByRole('spinbutton',{name:'Период проверки, дней'});
   await interval.fill('0');await page.getByText('Введите целое число от 1 до 3650.').waitFor();
   await interval.fill('7');
   await page.getByRole('combobox',{name:'Существующее VPN-подключение'}).click();await page.getByRole('option',{name:'WireGuard · wgc1'}).click();
   await header.getByRole('button',{name:'Сохранить',exact:true}).click();
   await page.waitForFunction(()=>document.querySelector('header button[aria-label="Сохранить"]')?.disabled!==false||document.body.textContent.includes('Резервное подключение обнаружено'));
   assert.equal(choice.monthly,true);assert.equal(choice.interval_days,7);assert.equal(choice.auto_apply,true);assert.equal(choice.vpn,'wgc1@100');
   await page.reload();await page.getByRole('spinbutton',{name:'Период проверки, дней'}).waitFor();assert.equal(await page.getByRole('spinbutton',{name:'Период проверки, дней'}).inputValue(),'7');
   await page.getByRole('button',{name:'Проверить сейчас'}).click();await page.getByText('Проверка ожидает запуска').waitFor();
   await page.getByRole('button',{name:'Отменить проверку'}).click();await page.getByText('Проверка отменена').waitFor();
  }
  assert.deepEqual(errors,[]);await page.close();console.log('PASS active import and shared ASUS layout, automation controls',viewport.width);
 }
 // A routine status poll during an actual core transition must preserve the
 // generator iframe and its independent browser lease.
 {
  const page=await browser.newPage({viewport:{width:1366,height:900},extraHTTPHeaders:{'x-lease-test':'1'}});
  await page.clock.install();await page.addInitScript(()=>localStorage.setItem('lang',JSON.stringify('ru')));
  await page.goto(base+'/');
  const nav=page.getByRole('navigation',{name:'Разделы панели'});
  await nav.getByRole('tab',{name:'Подбор стратегий (бета)',exact:true}).click();
  await page.waitForURL('**/tools/strategy-picker');
  const locator=page.locator('main iframe');await locator.waitFor();
  const frame=await (await locator.elementHandle()).contentFrame();assert.ok(frame);
  await frame.getByRole('heading',{name:'Подбор стратегий (бета)',exact:true}).waitFor();
  await frame.evaluate(()=>{
   window.testFrameMarker='original-frame';
   window.addEventListener('nfqws-panel-leave',()=>{parent.testPickerLeaves=(parent.testPickerLeaves||0)+1;});
  });
  const refresh=async(mode,accept)=>{
   leaseStatus=mode;
   const response=page.waitForResponse(async r=>{
    if(r.request().method()!=='POST'||r.request().frame()!==page.mainFrame())return false;
    try{return accept(r.status(),await r.json());}catch{return false;}
   },{timeout:10000});
   await page.clock.fastForward(31000);await response;
   await new Promise(resolve=>setTimeout(resolve,200));
  };
  await refresh('core-transition',(code,v)=>code===200&&v.status===1&&v.service===false);
  assert.equal(await locator.count(),1);
  assert.equal(await frame.evaluate(()=>window.testFrameMarker),'original-frame');
  assert.equal(await page.evaluate(()=>window.testPickerLeaves||0),0);
  await refresh('unavailable',(code,v)=>code===503&&v.error==='fixture_status_unavailable');
  assert.equal(await locator.count(),1);
  assert.equal(await frame.evaluate(()=>window.testFrameMarker),'original-frame');
  assert.equal(await page.evaluate(()=>window.testPickerLeaves||0),0);
  await refresh(null,(code,v)=>code===200&&v.status===0&&v.strategy_picker===true);
  assert.equal(await frame.evaluate(()=>window.testFrameMarker),'original-frame');
  await nav.getByRole('tab',{name:'Оркестратор (бета)',exact:true}).click();
  await page.waitForURL('**/tools/orchestrator');
  assert.equal(await page.evaluate(()=>window.testPickerLeaves||0),1,'leaving the picker releases its browser lease');
  await page.close();
  console.log('PASS generator iframe and browser lease survive core status failures');
 }
 for(const mode of ['unknown','missing','legacy','catalog-error']){
  const page=await browser.newPage({extraHTTPHeaders:{'x-mode':mode}});await page.addInitScript(()=>{
   localStorage.setItem('lang',JSON.stringify('ru'));
   window.showSaveFilePicker=async()=>({createWritable:async()=>({write:async blob=>{window.savedExport=await blob.text();},close:async()=>{},abort:async()=>{}})});
  });await page.goto(base+'/');const exportCount=exports.length;
  await page.locator('header [data-active-strategy]').click();
  if(mode==='unknown'||mode==='missing'){
   const dialog=page.getByRole('dialog',{name:'Экспорт в файл'});
   await dialog.waitFor();await page.getByText('Текущая стратегия не найдена в каталоге импорта. Сохраните её в файл.').waitFor();
   const smartDns=dialog.getByRole('checkbox',{name:'Добавить настройки SmartDNS'});
   assert.ok(await smartDns.isVisible());assert.equal(exports.length,exportCount);
   const withDns=mode==='missing';
   if(withDns){
     await smartDns.check();
     await dialog.getByRole('button',{name:'Экспорт в файл',exact:true}).and(page.locator(':enabled')).waitFor();
   }
   const confirmation = page.waitForEvent('dialog');
   const exporting = dialog.getByRole('button',{name:'Экспорт в файл',exact:true}).click();
   const prompt = await confirmation;
   assert.equal(prompt.type(),'confirm');
   assert.match(prompt.message(),/WAN, назначения устройств и временные правила/);
   assert.ok(prompt.message().includes(withDns?'SmartDNS · действующий профиль':'Настройки SmartDNS исключены.'));
   await prompt.accept();
   await exporting;
   await page.waitForFunction(()=>typeof window.savedExport==='string');
   assert.deepEqual(JSON.parse(await page.evaluate(()=>window.savedExport)),exportBundle(withDns));
   assert.deepEqual(exports.slice(exportCount),[withDns]);
  }else if(mode==='legacy'){
   await page.getByText('В каталоге несколько стратегий с таким названием. Уточните нужную по автору.').waitFor();assert.equal(await page.locator('[data-active-catalog-row]').count(),0);
  }else{
   await page.getByRole('dialog',{name:'Импорт профиля'}).waitFor();await page.getByRole('alert').first().waitFor();assert.equal(await page.getByRole('dialog',{name:'Экспорт в файл'}).count(),0);
  }
  if(mode==='legacy'||mode==='catalog-error')assert.equal(exports.length,exportCount);
  await page.close();console.log('PASS active catalog lookup',mode);
 }
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}

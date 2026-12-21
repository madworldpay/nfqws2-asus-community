import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const source = new URL('./',import.meta.url);
const assets = new URL('../../webui/web/public/zapret2-pack/',source);
const read = async url=>JSON.parse(await readFile(url,'utf8'));
const provider=JSON.parse(Buffer.from((await read(new URL('../../profile-catalog/snapshot/v1/catalog.json',source))).manifest,'base64'));
const local=await read(new URL('catalog.json',assets));
for(const file of ['collections.json','zemidala-index.json']) local.entries.push(...(await read(new URL(file,assets))).entries);
const count=provider.profiles.length+local.entries.filter(x=>x.group==='presets'&&!x.unavailable?.length&&!x.resident).length;
const browser=await chromium.launch({executablePath:process.env.NFQWS_CHROMIUM_EXECUTABLE || '/usr/bin/google-chrome',headless:true});
try {
 for(const [width,theme,overlay] of [[1130,'light',true],[390,'dark',false]]) {
  const page=await browser.newPage({viewport:{width,height:840},reducedMotion:'reduce'});
  page.setDefaultTimeout(5000);
  const errors=[], calls=[], presetIds=new Map();
  const devices=['Телевизор','Телефон','Игровая приставка','Ноутбук','Планшет'].map((name,i)=>({name,addresses:['192.0.2.'+(i+1)],id:'ip-c000020'+(i+1),mac:'',sources:['dhcp']}));
  const draft={schema_version:1,mode:'common',devices:[],profiles:[]};
  const runtime={available:true,running:true,core_running:true,mode:'common',job:null,applied_revision:null};
  const model={draft,revision:'a'.repeat(64),schema_version:1,discovery:{state:'available',devices},templates:[],runtime};
  page.on('pageerror',err=>errors.push(err.message));
  await page.addInitScript(theme=>localStorage.setItem('theme',theme),theme);
  await page.route('**/*',async route=>{
   const request=route.request(), name=new URL(request.url()).pathname.split('/').pop();
   if(request.method()==='POST'){
    const params=Object.fromEntries(new URLSearchParams(request.postData()));
    const cmd=params.cmd;calls.push(params);
    const send=json=>route.fulfill({json});
    if(cmd==='status')return send({csrf_token:'token'});
    assert.equal(params.csrf_token,'token');
    if(cmd==='deviceprofilesstatus')return send(model);
    if(cmd==='importcatalog'){assert.equal(params.source,'package');return send(provider);}
    if(cmd==='importlocalpack')return send(local);
    if(cmd==='deviceprofilespreset'){
      if(!presetIds.has(params.preset))presetIds.set(params.preset,'saved-'+String(presetIds.size+1).padStart(16,'0'));
      const id=presetIds.get(params.preset);
      const name=params.preset.startsWith('provider:')?provider.profiles.find(p=>'provider:'+p.id+':'+p.sha256===params.preset).title:local.entries.find(p=>'pack:'+p.id===params.preset).title;
      if(params.check_only!==undefined) assert.equal(params.check_only,'1');
      else if(!model.templates.some(t=>t.id===id))model.templates.push({id,name});
      return send({id,name});
    }
    if(cmd==='deviceprofilessave'){
      assert.equal(params.revision,model.revision);
      model.draft=JSON.parse(params.draft);model.revision=(model.revision[0]==='a'?'b':'c').repeat(64);
      return send(model);
    }
    if(cmd==='deviceprofilesapply'){
      assert.equal(params.revision,model.revision);assert.equal(params.start_after,'1');
      runtime.job={id:'d'.repeat(32),state:'queued',phase:'queued'};
      return send(runtime.job);
    }
    if(cmd==='deviceprofilesruntime'){
      if(runtime.job){runtime.mode=model.draft.mode;runtime.applied_revision=model.revision;runtime.job={...runtime.job,state:'succeeded',phase:'finished'};}
      return send(runtime);
    }
    errors.push(cmd);return send({error:'invalid_request'});
   }
   if(!/^device-profiles-(lab\.(html|js|css)|quick\.js)$/.test(name))return route.abort();
   const base=overlay&&['device-profiles-lab.html','device-profiles-lab.js'].includes(name)?new URL('../../asus/device-profiles/',source):source;
   return route.fulfill({body:await readFile(new URL(name,base)),contentType:name.endsWith('html')?'text/html':name.endsWith('css')?'text/css':'text/javascript'});
  });
  const click=selector=>page.locator(selector).click();
  const screenshot=async name=>{if(process.env.PREVIEWS)await page.screenshot({path:process.env.PREVIEWS+'/devices-'+name+'-'+theme+'.png',animations:'disabled'});};
  await page.goto('http://127.0.0.1/device-profiles-lab/device-profiles-lab.html?standalone=1');
  await page.locator('#quick-devices button').first().waitFor();
  await click('#catalog-load');
  await page.locator('#quick-count').filter({hasText:String(count+2)}).waitFor();
  assert.equal(await page.locator('#quick-options button').count(),count+2);
  assert.equal(await page.locator('#quick-target').inputValue(),'');
  await click('#quick-close');
  const choose=async (i,word)=>{
    await page.locator('#quick-devices button').nth(i).click();
    assert.equal(await page.locator('#quick-target').inputValue(),devices[i].id);
    await page.locator('#strategy-find').fill(word);
    if(i===0)await screenshot('picker');
    await page.locator('#quick-options button').first().click();
  };
  // A fifth distinct profile must not occupy five library slots on a rejected save.
  for(let i=0;i<5;i++){
    await page.locator('#quick-devices button').nth(i).click();
    await page.locator('#quick-options button').nth(i+2).click();
  }
  await click('#quick-start');
  await page.locator('#quick-start:enabled').waitFor();
  assert.equal(model.templates.length,0,'rejected save wrote catalog presets to the router');
  assert.equal(calls.some(p=>['deviceprofilessave','deviceprofilesapply'].includes(p.cmd)),false);
  assert.match(await page.locator('#notice').innerText(),/четыр/);
  await click('#quick-reset');
  // Seven templates already present on a second tab. Only one slot remains.
  model.templates=Array.from({length:7},(_,i)=>({id:'saved-'+('e'+i).padStart(16,'0'),name:'Stored '+i}));
  for(let i=0;i<2;i++){
    await page.locator('#quick-devices button').nth(i).click();
    await page.locator('#quick-options button').nth(i+2).click();
  }
  await click('#quick-save');
  await page.locator('#quick-save:enabled').waitFor();
  assert.match(await page.locator('#notice').innerText(),/восемь/);
  const checks=calls.filter(p=>p.cmd==='deviceprofilespreset');
  assert.equal(checks.length,2);
  assert.ok(checks.every(p=>p.check_only==='1'));
  assert.equal(model.templates.length,7);
  assert.equal(calls.some(p=>['deviceprofilessave','deviceprofilesapply'].includes(p.cmd)),false);
  await click('#quick-reset');
  model.templates=[];calls.length=0;
  await choose(0,'Тульская область');
  await choose(1,'Zemidala');
  await choose(2,'Тульская область');
  await screenshot('choices');
  assert.equal(calls.some(p=>['deviceprofilessave','deviceprofilesapply','deviceprofilespreset'].includes(p.cmd)),false);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  await click('#quick-start');
  await page.locator('#quick-status').filter({hasText:'NFQWS2 работает'}).waitFor();
  assert.equal(calls.filter(p=>p.cmd==='deviceprofilesapply').length,1);
  assert.equal(calls.filter(p=>p.cmd==='deviceprofilespreset').length,2);
  assert.equal(model.draft.profiles.length,2);
  assert.deepEqual(model.draft.profiles[0].device_ids,[devices[0].id,devices[2].id]);
  assert.deepEqual(model.draft.profiles[1].device_ids,[devices[1].id]);
  assert.equal(model.draft.devices.length,3);
  assert.equal(calls.some(p=>p.cmd==='importapply'),false);
  await screenshot('done');
  await page.locator('[data-device="'+devices[0].id+'"]').click();
  await page.locator('#quick-options button').first().click();
  await click('#quick-save');
  await page.locator('#quick-status').filter({hasText:'Назначения сохранены'}).waitFor();
  assert.equal(calls.filter(p=>p.cmd==='deviceprofilesapply').length,1);
  assert.deepEqual(model.draft.profiles[0].device_ids,[devices[2].id]);
  assert.deepEqual(model.draft.profiles[1].device_ids,[devices[1].id]);
  // A full library still allows reuse of a preset found by its real ID.
  const stored=model.templates[0];
  while(model.templates.length<8) model.templates.push({id:'saved-'+('f'+model.templates.length).padStart(16,'0'),name:'Other'});
  await page.locator('[data-device="'+devices[0].id+'"]').click();
  await page.locator('#strategy-find').fill('Тульская область');
  await page.locator('#quick-options button').last().click();
  await click('#quick-save');
  await page.locator('#quick-start:enabled').waitFor();
  assert.equal(model.templates.length,8);
  assert.equal(model.draft.profiles.find(p=>p.device_ids.includes(devices[0].id))?.strategy,stored.id);
  await page.locator('[data-device="'+devices[0].id+'"]').click();
  await page.locator('#quick-options button').nth(1).click();
  model.revision='f'.repeat(64);
  await click('#quick-start');
  await page.locator('#stale-notice').waitFor();
  assert.equal(calls.filter(p=>p.cmd==='deviceprofilesapply').length,1);
  assert.deepEqual(errors,[]);
  console.log('PASS',width,theme,count,'presets, safe capacity checks, re-use, multi-select, single restart, return one device to default, stale revision');
  await page.close();
 }
} finally { await browser.close(); }

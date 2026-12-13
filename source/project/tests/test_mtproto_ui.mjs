import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';
const {chromium}=await import(process.env.NFQWS_PLAYWRIGHT_MODULE||'playwright');
const web=fileURLToPath(new URL('../webui/web/',import.meta.url));
let browser,server;
try{
 const bundle=await build({stdin:{resolveDir:web,loader:'tsx',contents:`import React,{useState}from'react';import{createRoot}from'react-dom/client';import{Layout}from'./src/components/Layout';import{MtprotoInstallDialog}from'./src/components/MtprotoInstallDialog';function App(){const[open,set]=useState(true);return <Layout><button onClick={()=>set(true)}>Open</button>{open&&<MtprotoInstallDialog onClose={()=>set(false)} csrfToken="fixture" routerMode={location.search.includes("router") ? "install" : undefined}/>}</Layout>}createRoot(document.getElementById('root')).render(<App/>);`},bundle:true,platform:'browser',format:'iife',write:false,jsx:'automatic',logLevel:'silent',tsconfig:web+'tsconfig.app.json',loader:{'.sh':'text','.py':'text'}});
 server=createServer((req,res)=>{if(req.method==='POST'&&req.url==='/index.php'){res.setHeader('Content-Type','application/json');setTimeout(()=>res.end(JSON.stringify({router:'192.168.12.1',docker:'192.168.12.232'})),80);return;}res.setHeader('Content-Type',req.url==='/fixture.js'?'text/javascript':'text/html');res.end(req.url==='/fixture.js'?bundle.outputFiles[0].contents:'<!doctype html><html><body><div id="root"></div><script src="/fixture.js"></script></body></html>');});
 await new Promise(r=>server.listen(0,'127.0.0.1',r));
 browser=await chromium.launch({headless:true,...(process.env.NFQWS_CHROMIUM_EXECUTABLE?{executablePath:process.env.NFQWS_CHROMIUM_EXECUTABLE}:{})});
 const page=await browser.newPage({locale:'ru-RU'});page.setDefaultTimeout(6000);
 const mutations=[];page.on('request',req=>{if(!['GET','HEAD'].includes(req.method()))mutations.push(req.postData()?.includes('cmd=mtprotoaddresses')?'mtprotoaddresses':req.url());});
 await page.addInitScript(()=>{Object.defineProperty(navigator,'clipboard',{value:undefined});window.copied=[];document.execCommand=(cmd)=>{const e=document.activeElement;if(cmd==='copy'&&e instanceof HTMLTextAreaElement&&e.selectionStart===0&&e.selectionEnd===e.value.length){window.copied.push(e.value);return true;}return false;};});
 await page.goto(`http://127.0.0.1:${server.address().port}`);
 await page.waitForFunction(()=>[...document.querySelectorAll('input,textarea')].some(e=>e.value==='192.168.12.1'));
 assert.equal(await page.getByLabel('Адрес роутера ASUS',{exact:true}).inputValue(),'192.168.12.1','Router address auto-filled from firmware');
 await page.getByLabel('Адрес роутера ASUS',{exact:true}).fill('proxy.example.org');
 const secret=await page.getByLabel('Секрет',{exact:true}).inputValue();assert.match(secret,/^dd[0-9a-f]{32}$/);
 let command=await page.getByLabel('Команда установки',{exact:true}).inputValue();assert.ok(command.includes("NFQWS_MT_METHOD='entware'"));assert.ok(command.includes(secret.slice(2)));
 await page.getByRole('button',{name:'Копировать: Команда установки',exact:true}).click();
 assert.equal((await page.evaluate(()=>window.copied)).at(-1),command,'HTTP fallback copies entire multi-line command inside modal');
 await page.getByRole('button',{name:'С Docker',exact:true}).click();assert.equal(await page.getByLabel('Адрес устройства с Docker',{exact:true}).inputValue(),'192.168.12.232','AI Board host differs from router');
 const updateImage=await page.getByLabel('Образ для обновления существующего стека',{exact:true}).inputValue();assert.ok(updateImage.startsWith('lordarrin/tg-ws-proxy@sha256:'));await page.getByRole('button',{name:'Копировать: Образ для обновления существующего стека',exact:true}).click();assert.equal((await page.evaluate(()=>window.copied)).at(-1),updateImage);assert.ok((await page.getByText('Для обновления откройте существующий стек в Portainer',{exact:false}).textContent()).includes('Сохраните прежние PROXY_SECRET'));
 const compose=await page.getByLabel('Конфигурация Portainer',{exact:true}).inputValue();assert.ok(compose.includes('lordarrin/tg-ws-proxy@sha256:'));assert.ok(compose.includes('PROXY_SECRET: "'+secret.slice(2)+'"'));
 await page.getByRole('button',{name:'Копировать: Конфигурация Portainer',exact:true}).click();assert.equal((await page.evaluate(()=>window.copied)).at(-1),compose);
 const yamlEvent=page.waitForEvent('download');await page.getByRole('button',{name:'Скачать compose.yaml',exact:true}).click();const yaml=await yamlEvent;assert.equal(yaml.suggestedFilename(),'compose.yaml');assert.equal(await readFile(await yaml.path(),'utf8'),compose);
 await page.getByRole('button',{name:'Терминал',exact:true}).click();command=await page.getByLabel('Команда установки',{exact:true}).inputValue();assert.ok(command.includes("NFQWS_MT_METHOD='docker'"));assert.equal(await page.getByLabel('Секрет',{exact:true}).inputValue(),secret,'Switching methods preserves key');
 const link=await page.getByLabel('Ссылка подключения',{exact:true}).inputValue();assert.equal(new URL(link).searchParams.get('secret'),secret);
 await page.getByRole('button',{name:'Копировать: Ссылка подключения',exact:true}).click();assert.equal((await page.evaluate(()=>window.copied)).at(-1),link);
 const downloadEvent=page.waitForEvent('download');await page.getByRole('button',{name:'Скачать скрипт .sh',exact:true}).click();const download=await downloadEvent;assert.equal(await readFile(await download.path(),'utf8'),command,'Downloaded script equals displayed/copied command');
 await page.getByLabel('Адрес устройства с Docker',{exact:true}).fill('host;id');assert.equal(await page.getByLabel('Команда установки',{exact:true}).count(),0,'Unsafe input removes command');
 await page.getByLabel('Адрес устройства с Docker',{exact:true}).fill('[2001:db8::1]');await page.getByRole('button',{name:'Без Docker',exact:true}).click();assert.equal(await page.getByLabel('Адрес роутера ASUS',{exact:true}).inputValue(),'proxy.example.org','Manual router edit survives method switches');
 await page.getByLabel('TCP-порт',{exact:true}).fill('443');assert.equal(await page.getByLabel('Команда установки',{exact:true}).count(),0);
 await page.getByLabel('TCP-порт',{exact:true}).fill('1443');
 await page.getByRole('button',{name:'Сгенерировать другой секрет',exact:true}).click();assert.notEqual(await page.getByLabel('Секрет',{exact:true}).inputValue(),secret);
 await page.setViewportSize({width:390,height:844});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Mobile no page overflow');
 if(process.env.NFQWS_UI_SCREENSHOT)await page.screenshot({path:process.env.NFQWS_UI_SCREENSHOT,fullPage:true});
 await page.getByRole('button',{name:'Закрыть',exact:true}).click();const discovery=page.waitForResponse(r=>r.url().endsWith('/index.php'));await page.getByRole('button',{name:'Open',exact:true}).click();await page.getByLabel('Адрес роутера ASUS',{exact:true}).fill('proxy.example.org');assert.notEqual(await page.getByLabel('Секрет',{exact:true}).inputValue(),secret,'Closing discards key');await (await discovery).finished();await page.waitForTimeout(100);assert.equal(await page.getByLabel('Адрес роутера ASUS',{exact:true}).inputValue(),'proxy.example.org','Late discovery preserves manual edits');
 await page.evaluate(()=>localStorage.setItem('lang',JSON.stringify('en')));await page.reload();await page.getByRole('heading',{name:'Install or update Telegram proxy',exact:true}).waitFor();await page.getByLabel('ASUS router address',{exact:true}).fill('proxy.example.org');await page.getByRole('button',{name:'With Docker',exact:true}).click();await page.getByRole('button',{name:'Copy: Connection link',exact:true}).click();assert.match((await page.evaluate(()=>window.copied)).at(-1),/^https:\/\/t.me\/proxy\?/);
 assert.ok(mutations.length>0&&mutations.every(v=>v==='mtprotoaddresses'),'Only read-only address discovery requests; no backend mutation');
 // The backend is simulated here. Only the explicit install click may start the job.
 const direct=await browser.newPage({locale:'ru-RU'});
 await direct.addInitScript(()=>localStorage.setItem('lang',JSON.stringify('ru')));
 let job=null, startCount=0, parameters, polls=0;
 await direct.route('**/index.php',async route=>{
   const data=new URLSearchParams(route.request().postData());
   const cmd=data.get('cmd');let body;
   if(cmd==='mtprotoaddresses')body={router:'192.0.2.1',docker:null};
   else if(cmd==='mtprotoinstallstatus'){
     if(job&&++polls>=2)job={...job,state:'completed'};body={job};
   }else if(cmd==='mtprotoinstall'){
     startCount++;assert.equal(data.get('csrf_token'),'fixture');
     assert.deepEqual([...data.keys()].sort(),['cmd','csrf_token','port','request_id','secret']);
     parameters={port:Number(data.get('port')),secret:data.get('secret')};
     job={id:data.get('request_id'),state:'queued',port:parameters.port,code:null};body={job};
   }else if(cmd==='mtprotoinstalllink'){
     assert.equal(data.get('request_id'),job.id);body=parameters;
   }else throw Error(cmd);
   await route.fulfill({json:body});
 });
 await direct.goto('http://127.0.0.1:'+server.address().port+'/?router');
 const install=direct.getByRole('button',{name:'Установить на этот роутер',exact:true});
 await direct.waitForFunction(el=>!el.disabled,await install.elementHandle());assert.equal(startCount,0);
 if (process.env.NFQWS_MTPROTO_SCREEN_DIR) {
   for (const lang of ['ru','en']) {
     const shot=await browser.newPage({viewport:{width:1000,height:900},deviceScaleFactor:1.5});
     await shot.addInitScript(language=>localStorage.setItem('lang',JSON.stringify(language)),lang);
     await shot.route('**/index.php', route=>route.fulfill({json:new URLSearchParams(route.request().postData()).get('cmd')==='mtprotoaddresses'
       ? {router:'192.0.2.1',docker:null} : {job:null}}));
     await shot.goto('http://127.0.0.1:'+server.address().port+'/?router');
     const main=shot.getByRole('button',{name:lang==='ru'?'Установить на этот роутер':'Install on this router',exact:true});
     await shot.waitForFunction(e=>!e.disabled,await main.elementHandle());
     await main.evaluate(e=>e.scrollIntoView({block:'center'}));
     await shot.waitForFunction(()=>getComputedStyle(document.querySelector('[role=dialog]').parentElement).opacity==='1');
     const heading=shot.getByText(lang==='ru'?'1. Установите или обновите на выбранном устройстве':'1. Install or update on the selected device',{exact:true});
     const a=await heading.boundingBox(),b=await shot.locator('details > summary').boundingBox();
     await shot.screenshot({animations:'disabled',path:process.env.NFQWS_MTPROTO_SCREEN_DIR+'/build100-mtproto-'+lang+'.png',
       clip:{x:a.x-8,y:a.y-8,width:a.width+16,height:b.y+b.height-a.y+16}});
     await shot.close();
   }
 }
 await install.click();await direct.getByText('Прокси установлен. Telegram ответил через порт 1443.').waitFor();
 const open=direct.getByRole('link',{name:'Открыть в Telegram',exact:true});
 assert.equal(new URL(await open.getAttribute('href')).searchParams.get('secret'),parameters.secret);
 await direct.reload();await direct.getByRole('button',{name:'Показать ссылку для Telegram'}).click();
 assert.equal(new URL(await open.getAttribute('href')).searchParams.get('secret'),parameters.secret);
 assert.equal(startCount,1,'reopening and reading the verified link must not reinstall');
 await direct.close();
 const maintenance=await browser.newPage({locale:'ru-RU'});
 maintenance.setDefaultTimeout(6000);
 await maintenance.addInitScript(()=>localStorage.setItem('lang',JSON.stringify('ru')));
 const rollbackId='b'.repeat(32);
 const submitted=[];
 let service={job:null,managed:true,rollback_id:null,recovery_pending:false};
 let terminal;
 await maintenance.route('**/index.php',async route=>{
   const data=new URLSearchParams(route.request().postData());
   const cmd=data.get('cmd');
   if(cmd==='mtprotoaddresses')return route.fulfill({json:{router:'192.0.2.1',docker:null}});
   if(cmd==='mtprotoinstallstatus'){
     if(terminal){service=terminal;terminal=undefined;}
     return route.fulfill({json:service});
   }
   assert.ok(['mtprotoinstallupdate','mtprotoinstallrollback'].includes(cmd));
   const action=cmd==='mtprotoinstallupdate'?'update':'rollback';
   const required=['cmd','csrf_token','request_id'];
   if(action==='rollback'){
     required.push('rollback_id');
     assert.equal(data.get('rollback_id'),rollbackId);
   }
   assert.deepEqual([...data.keys()].sort(),required);
   assert.equal(data.get('csrf_token'),'fixture');
   const id=data.get('request_id');
   assert.match(id,/^[a-f0-9]{32}$/);
   assert.ok(submitted.every(entry=>entry.id!==id));
   submitted.push({action,id});
   const recovering=service.recovery_pending;
   service={...service,job:{action,id,state:'queued',code:null}};
   terminal={
     job:{action,id,state:'completed',code:recovering?'recovered':null},
     managed:true,
     rollback_id:action==='update'&&!recovering?rollbackId:null,
     recovery_pending:false,
   };
   return route.fulfill({json:service});
 });
 await maintenance.goto('http://127.0.0.1:'+server.address().port+'/?router');
 await maintenance.getByRole('button',{name:'Обновить',exact:true}).click();
 const update=maintenance.getByRole('button',{name:'Обновить на этом роутере',exact:true});
 const rollback=maintenance.getByRole('button',{name:'Вернуть предыдущую версию',exact:true});
 assert.equal(await rollback.count(),0,'no rollback without a receipt');
 await maintenance.getByLabel('Адрес роутера ASUS',{exact:true}).fill('not a host');
 assert.equal(submitted.length,0,'opening management is read-only');
 await update.click();
 await maintenance.getByText('Прокси обновлён. Используйте прежнюю ссылку для Telegram.').waitFor();
 await rollback.click();
 await maintenance.getByText('Предыдущая версия прокси восстановлена. Ссылка для Telegram сохранилась.').waitFor();
 assert.equal(await rollback.count(),0,'consumed rollback disappears');
 service={job:null,managed:false,rollback_id:rollbackId,recovery_pending:true};
 await maintenance.getByRole('button',{name:'Установить',exact:true}).click();
 await maintenance.getByRole('button',{name:'Обновить',exact:true}).click();
 const recover=maintenance.getByRole('button',{name:'Восстановить',exact:true});
 await recover.waitFor();
 assert.equal(await update.count(),0,'interrupted operations expose recovery');
 assert.equal(await rollback.count(),0,'receipt does not permit rollback during recovery');
 await recover.click();
 await maintenance.getByText('Прокси восстановлен. Используйте прежнюю ссылку для Telegram.').waitFor();
 await maintenance.getByRole('button',{name:'С Docker',exact:true}).click();
 assert.equal(await update.count(),0,'Docker stays on its manual workflow');
 assert.deepEqual(submitted.map(entry=>entry.action),['update','rollback','update']);
 await maintenance.close();
 console.log('PASS real MTProto UI: native/Docker + Portainer YAML, HTTP clipboard fallback, exact downloaded script, key/link consistency, invalid input and low ports, fresh keys on reopen, RU/EN, mobile, no backend mutations');
}finally{await browser?.close();if(server)await new Promise(r=>server.close(r));}

import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {build} from '../webui/web/node_modules/esbuild/lib/main.js';

const {chromium}=await import(process.env.NFQWS_PLAYWRIGHT_MODULE || 'playwright');
const web=fileURLToPath(new URL('../webui/web/',import.meta.url));
let server,browser;
try {
  // The dialog reads platform information from the app status hook.
  const statusFixture={name:'isolated-status',setup(context){
    context.onResolve({filter:/^@\/hooks\/useStatus$/},()=>({path:'status',namespace:'fixture'}));
    context.onLoad({filter:/.*/,namespace:'fixture'},()=>({contents:"export const useStatus=()=>({platform:'asus-entware',csrfToken:'test-session'})"}));
  }};
  const bundle=await build({stdin:{resolveDir:web,loader:'tsx',contents:`
    import React,{useState} from 'react';import {createRoot} from 'react-dom/client';
    import {PackageUpdateDialog} from './src/components/PackageUpdateDialog';
    import {TranslationContext} from './src/context/TranslationContext';
    import ru from './src/translations/ru.json';import en from './src/translations/en.json';
    const pack=location.search.includes('en')?en:ru;
    const t=(key,params)=>{const text=key.split('.').reduce((v,k)=>v?.[k],pack);return params?text.replace(/{{(\\w+)}}/g,(_,k)=>String(params[k]??'')):text;};
    const base={pending:false,checking:false,error:null,refresh(){},prepare(){},apply(){},data:{check:{state:'current',code:null,candidate:null,installed_version:'1.3.2-asus6+b86'},operation:null}};
    function App(){const [props,setProps]=useState({updates:base});window.fixture={set:(value)=>setProps({updates:{...base,...value}})};
      return <TranslationContext.Provider value={{t,langcode:pack===ru?"ru":"en"}}><PackageUpdateDialog open onClose={()=>{}} installed="1.3.2-asus6+b86" {...props}/></TranslationContext.Provider>;}
    createRoot(document.getElementById('root')).render(<App/>);
  `},plugins:[statusFixture],bundle:true,write:false,platform:'browser',format:'iife',jsx:'automatic',tsconfig:join(web,'tsconfig.app.json'),logLevel:'silent'});
  server=createServer((req,res)=>{res.setHeader('Content-Type',req.url.startsWith('/fixture.js')?'text/javascript':'text/html');res.end(req.url.startsWith('/fixture.js')?bundle.outputFiles[0].contents:'<!doctype html><html><body><div id="root"></div><script src="/fixture.js"></script></body></html>');});
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
  browser=await chromium.launch({headless:true,...(process.env.NFQWS_CHROMIUM_EXECUTABLE?{executablePath:process.env.NFQWS_CHROMIUM_EXECUTABLE}:{})});
  for(const lang of ['ru','en']) for(const width of [1280,390]) {
    const p=await browser.newPage({viewport:{width,height:844}});p.setDefaultTimeout(2500);
    const errors=[];p.on('pageerror',e=>errors.push(e.message));
    await p.route('**/*',route=>{
      const req=route.request();
      if (req.method()!=='POST') return route.continue();
      const fields=new URLSearchParams(req.postData()??'');
      if (fields.get('cmd')!=='buildfeedbackinfo') return route.continue();
      assert.equal(fields.get('installed'),'1.3.2-asus6+b86');
      return route.fulfill({json:{available:true,build:86,model:null,firmware:null,platform:'asus-entware'}});
    });
    await p.goto(`http://127.0.0.1:${server.address().port}/?${lang}`);
    const locale=JSON.parse(await readFile(join(web,`src/translations/${lang}.json`),'utf8'));
    const pack=locale.package_update;
    const operation={id:'c'.repeat(32),revision:'a'.repeat(64),state:'applying',phase:'installing',package_version:'1.3.2-asus6+b87',code:null,service_intent:null};
    const check={state:'current',code:null,candidate:null,installed_version:'1.3.2-asus6+b86'};
    const set=async (operation,extra={})=>{await p.evaluate(({operation,check,extra})=>window.fixture.set({data:{check,operation},...extra}),{operation,check,extra});};
    await p.getByRole('dialog').waitFor();
    // Passive checks must use the same reserved space whether idle or polling.
    await p.getByRole('button',{name:locale.build_feedback.down,exact:true}).waitFor();
    const idleHeight=(await p.getByRole('dialog').boundingBox()).height;
    await p.evaluate(()=>window.fixture.set({checking:true}));
    await p.getByRole('progressbar',{name:pack.check,exact:true}).waitFor();
    assert.equal(await p.getByRole('progressbar').count(),1);
    assert.equal((await p.getByRole('dialog').boundingBox()).height,idleHeight);
    // With a real session the feedback controls must remain mounted during polling.
    await p.getByRole('button',{name:locale.build_feedback.down,exact:true}).click();
    const details=p.getByRole('button',{name:locale.build_feedback.more,exact:true});
    if (await details.isVisible()) await details.click();
    const comment=p.getByRole('textbox',{name:locale.build_feedback.comment});
    const feedbackDraft='Check the settings after the update';
    await comment.fill(feedbackDraft);
    const draftHeight=(await p.getByRole('dialog').boundingBox()).height;
    for (const checking of [false,true,false]) {
      await p.evaluate(flag=>window.fixture.set({checking:flag}),checking);
      await p.getByRole('progressbar',{name:pack.check,exact:true}).waitFor({state:checking?'visible':'hidden'});
      assert.equal(await comment.inputValue(),feedbackDraft);
      assert.equal((await p.getByRole('dialog').boundingBox()).height,draftHeight);
    }
    await set(operation);
    await p.waitForFunction(()=>document.querySelector('[role="progressbar"]')?.getAttribute('aria-valuenow')==='71');
    assert.ok((await p.getByRole('dialog').innerText()).includes('71%'));
    assert.ok((await p.getByRole('dialog').innerText()).includes(pack.stage_installing));
    assert.ok((await p.getByRole('dialog').innerText()).includes(pack.progress_hint));
    // A connection error leaves the last known stage; it cannot label the
    // backend operation as failed or show the original-failure field.
    await set(operation,{error:'request_failed'});
    await p.getByRole('button',{name:pack.copy_error,exact:true}).waitFor();
    assert.ok((await p.getByRole('dialog').innerText()).includes(pack.request_failed));
    assert.ok(!(await p.getByRole('dialog').innerText()).includes(pack.failed_stage.replace('{{stage}}',pack.stage_installing)));
    assert.equal(await p.getByRole('progressbar').getAttribute('aria-valuenow'),'71');
    const failed={...operation,state:'failed',phase:'finished',failure_phase:'installing',failure_code:'install_failed',code:'update_rolled_back'};
    await set(failed,{error:'auth_required'});
    const stopped=pack.failed_stage.replace('{{stage}}',pack.stage_installing);
    await p.getByText(stopped,{exact:true}).waitFor();
    assert.ok((await p.getByRole('dialog').innerText()).includes('install_failed'));
    assert.ok((await p.getByRole('dialog').innerText()).includes('update_rolled_back'));
    assert.equal(await p.getByRole('progressbar').getAttribute('aria-valuenow'),'71');
    assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'update details must fit a narrow screen');
    if(process.env.NFQWS_UPDATE_PROGRESS_SCREENSHOTS) await p.screenshot({path:`${process.env.NFQWS_UPDATE_PROGRESS_SCREENSHOTS}/${lang}-${width}.png`});
    // Force the production HTTP clipboard fallback inside the real MUI modal.
    await p.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});window.copied='';document.execCommand=command=>{if(command!=='copy')return false;window.copied=document.activeElement.value;return true;};});
    await p.getByRole('button',{name:pack.copy_error,exact:true}).click();
    await p.getByRole('status').filter({hasText:pack.error_copied}).waitFor();
    const copied=await p.evaluate(()=>window.copied);
    for(const text of ['1.3.2-asus6+b86','1.3.2-asus6+b87',pack.stage_installing,'install_failed','update_rolled_back','auth_required','c'.repeat(32)])assert.ok(copied.includes(text),`${text}: ${JSON.stringify(copied)}`);
    const info=locale.diagnosis;
    const guide=p.getByRole('dialog',{name:info.title});
    await p.getByRole('button',{name:info.title,exact:true}).click();
    const search=guide.getByRole('searchbox');
    assert.equal(await search.inputValue(),'auth_required');
    await search.fill('  [DOWNLOAD_FAILED] ');
    await guide.getByText(pack.download_failed,{exact:true}).waitFor();
    assert.equal(await guide.getByRole('listitem').count(),1);
    await search.fill('busy');
    assert.ok(await guide.getByRole('listitem').count()>=3);
    await search.fill('[install_unknown]');
    await guide.getByText('install_unknown',{exact:true}).waitFor();
    await search.fill('constructor');
    await guide.getByText(info.unknown).waitFor();
    assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth),true);
    await guide.getByRole('button',{name:info.close,exact:true}).click();
    await guide.waitFor({state:'hidden'});
    // Old receipts can have no code at all. Show only a real ID, never a fabricated cause.
    await set({...failed,code:null,failure_code:undefined});
    await p.getByRole('alert').filter({hasText:info.unknown}).waitFor();
    await p.getByText('ID · '+operation.id).waitFor();
    const foreign={...failed,package_version:"PRIVATE_CANARY",code:'private_canary',failure_code:'constructor'};
    await set(foreign,{error:'user:token@192.0.2.7',installed:'password=PRIVATE_CANARY'});
    await p.getByRole('alert').filter({hasText:info.unknown}).waitFor();
    await p.getByText(pack.primary_failure.split('{{')[0],{exact:false}).first().waitFor();
    await p.getByRole('button',{name:pack.copy_error,exact:true}).click();
    await p.getByRole('status').filter({hasText:pack.error_copied}).waitFor();
    const safeText=await p.evaluate(()=>window.copied);
    assert.ok(safeText.includes(operation.id) && safeText.includes(info.unknown));
    assert.doesNotMatch(safeText,/private_canary|constructor|PRIVATE_CANARY|user:token|192\.0\.2\.7/);
    await set(failed,{error:'auth_required'});
    await p.getByRole('alert').filter({hasText:pack.session}).waitFor();
    await p.getByRole('button',{name:pack.copy_error,exact:true}).focus();
    assert.equal(await p.getByRole('button',{name:pack.copy_error,exact:true}).evaluate(el=>el===document.activeElement),true,'copy restores button focus');
    await p.evaluate(()=>{document.execCommand=()=>false;});
    await p.getByRole('button',{name:pack.copy_error,exact:true}).click();
    await p.getByRole('status').filter({hasText:pack.error_copy_failed}).waitFor();
    // A backend backup timeout and a current sign-in problem are separate.
    const timeoutMessage=lang==='ru'?'Этап обновления превысил допустимое время.':'This update step exceeded its time limit.';
    await set({...failed,failure_phase:'backing_up',failure_code:'timed_out'},{error:'auth_required'});
    await p.getByText(pack.failed_stage.replace('{{stage}}',pack.stage_backing_up),{exact:true}).waitFor();
    assert.ok((await p.getByRole('dialog').innerText()).includes(timeoutMessage),'the original timeout must have a human explanation');
    assert.ok((await p.getByRole('dialog').innerText()).includes('timed_out'));
    assert.equal(await p.getByRole('alert').filter({hasText:pack.session}).count(),1,'the current error remains the session problem');
    assert.equal(await p.getByRole('progressbar').getAttribute('aria-valuenow'),'57');
    await p.evaluate(()=>{document.execCommand=()=>{window.copied=document.activeElement.value;return true;};});
    await p.getByRole('button',{name:pack.copy_error,exact:true}).click();
    await p.getByRole('status').filter({hasText:pack.error_copied}).waitFor();
    const timeoutCopy=await p.evaluate(()=>window.copied);
    for(const text of [timeoutMessage,pack.stage_backing_up,'timed_out','update_rolled_back','auth_required',pack.session])assert.ok(timeoutCopy.includes(text),text);
    assert.ok(timeoutCopy.includes(`${lang==='ru'?'Текущая ошибка':'Current error'}: ${pack.session}`),'the copied current error must not be replaced by the primary server failure');
    for(const code of ['timed_out','download_hash','download_failed','install_failed','web_start_failed','web_health_failed','version_mismatch']) {
      await set({...operation,state:'failed',phase:'finished',code});
      await p.getByRole('alert').filter({hasText:pack[code]}).waitFor();
    }
    // Old receipts have no original failure stage. Never manufacture 100%.
    await set({...operation,state:'failed',phase:'finished',code:'rollback_failed'});
    await p.getByText(pack.failed_stage.replace('{{stage}}',pack.stage_unknown),{exact:true}).waitFor();
    assert.notEqual(await p.getByRole('progressbar').getAttribute('aria-valuenow'),'100');
    assert.ok(!(await p.getByRole('dialog').innerText()).includes('100%'));

    // A real recovery-required terminal receipt can explicitly deny settings
    // verification. The error must never promise the opposite.
    await set({...failed,code:'recovery_required',settings_verified:false});
    const recoveryAlert=p.getByRole('alert').filter({hasText:pack.recovery_required});
    await recoveryAlert.waitFor();
    assert.doesNotMatch(await recoveryAlert.innerText(),/settings have been preserved|настройки сохранены/iu);
    await p.getByText(pack.settings_unverified,{exact:true}).waitFor();
    assert.equal(await p.getByText(pack.settings_verified,{exact:true}).count(),0);

    // Package rollback and SmartDNS resumption are independent results.
    const restored={...failed,settings_verified:true,installed_version:'1.3.2-asus6+b86',core_state:'stopped'};
    const dnsLink=p.getByRole('link',{name:locale.smartdns.checkup.open,exact:true});
    await set({...restored,smartdns_resume:'pending'});
    await p.getByText(pack.settings_verified,{exact:true}).waitFor();
    await p.getByText(pack.smartdns_pending,{exact:true}).waitFor();
    assert.equal(await dnsLink.count(),0);
    await set({...restored,smartdns_resume:'failed'});
    await p.getByText(pack.smartdns_failed,{exact:true}).waitFor();
    assert.equal(await dnsLink.getAttribute('href'),'/smartdns');
    await set({...restored,smartdns_resume:'restored'});
    await p.getByText(pack.smartdns_restored,{exact:true}).waitFor();
    assert.equal(await dnsLink.count(),0);

    // A successful installation can still need SmartDNS attention and support
    // diagnostics. Legacy receipts do not assert settings status by omission.
    const succeeded={...operation,state:'succeeded',phase:'finished',installed_version:operation.package_version};
    // After an install the previous check cache is invalid for this version.
    const recheck={state:'failed',code:'check_required',candidate:null,installed_version:succeeded.installed_version};
    const showWithCheck=async (op,check)=>set(op,{data:{check,operation:op}});
    await showWithCheck({...succeeded,settings_verified:true},recheck);
    await p.getByText(pack.settings_verified,{exact:true}).waitFor();
    assert.equal(await p.getByText(pack.failed,{exact:true}).count(),0,'cache miss is not an installation failure');
    assert.equal(await p.getByRole('button',{name:pack.copy_error}).count(),0);
    await showWithCheck(failed,recheck);
    await p.getByText(pack.update_rolled_back,{exact:false}).first().waitFor();
    await showWithCheck(succeeded,{...recheck,code:'download_failed'});
    await p.getByText(pack.download_failed,{exact:true}).waitFor();
    await set({...succeeded,smartdns_resume:'unconfirmed'});
    await p.getByText(pack.smartdns_unconfirmed,{exact:true}).waitFor();
    assert.equal(await dnsLink.getAttribute('href'),'/smartdns');
    assert.equal(await p.getByText(pack.settings_verified,{exact:true}).count(),0);
    assert.equal(await p.getByText(pack.settings_unverified,{exact:true}).count(),0);
    await p.getByRole('button',{name:pack.copy_error,exact:true}).click();
    await p.getByRole('status').filter({hasText:pack.error_copied}).waitFor();
    assert.ok((await p.evaluate(()=>window.copied)).includes(pack.smartdns_unconfirmed));

    await set({...failed,code:'dns_restore_required'});
    await p.getByRole('alert').filter({hasText:pack.dns_restore_required}).waitFor();
    assert.equal(await dnsLink.getAttribute('href'),'/smartdns');
    assert.deepEqual(errors,[]);
    console.log(`PASS ${lang}-${width} stages, recovery receipts, SmartDNS navigation and accessible copy fallback`);
    await p.close();
  }
} finally {await browser?.close();if(server)await new Promise(resolve=>server.close(resolve));}

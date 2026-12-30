import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';

const source = new URL('../webui/web/src/api/packageUpdates.ts', import.meta.url);
assert.ok(existsSync(source), 'package update client is missing');
const api = await import(source.href);
const candidate = {
  revision: 'a'.repeat(64), package_version: '1.3.1-asus6+b12',
  core_version: '1.3.1-asus6', web_version: '0.1.4', build: 12,
  notes: 'A real signed Build.',
  package: { family: 'aarch64-3.10', filename: 'nfqws2-asus_1.3.1-asus6+b12_aarch64-3.10.ipk', size: 1000, sha256: 'b'.repeat(64) },
};
const available = { state: 'available', candidate, code: null, installed_version: '1.3.1-asus6+b11' };
assert.deepEqual(api.packageUpdateBadges(available, '1.3.1-asus6+b11', '0.1.4', '11'), { core: false, web: false, build: true });
assert.deepEqual(api.packageUpdateBadges({ ...available, candidate: { ...candidate, core_version: '1.3.2-asus7', web_version: '0.1.5' } }, '1.3.1-asus6+b11', '0.1.4', '11'), { core: true, web: true, build: true });
assert.deepEqual(api.packageUpdateBadges({ ...available, state: 'failed' }, '1.3.1-asus6+b11', '0.1.4', '11'), { core: false, web: false, build: false });
assert.match(api.packageUpdateRequestId(), /^[a-f0-9]{32}$/);
assert.notEqual(api.packageUpdateRequestId(), api.packageUpdateRequestId());

const operation = { id: 'c'.repeat(32), revision: candidate.revision, state: 'applying', phase: 'queued', package_version: candidate.package_version, code: null, service_intent: null };
const calls = [];
globalThis.fetch = async (url, options) => {
  calls.push([url, options]);
  const cmd = options.body.get('cmd');
  return Response.json(cmd === 'packageupdatecheck' ? available : cmd === 'packageupdatestatus' ? { check: available, operation } : operation);
};
assert.deepEqual(await api.checkPackageUpdate('csrf', true), available);
assert.equal(calls[0][0], '/index.php');assert.equal(calls[0][1].credentials, 'same-origin');assert.equal(calls[0][1].redirect, 'error');
assert.equal(calls[0][1].body.get('force'), '1');
await api.preparePackageUpdate('csrf', candidate.revision, 'd'.repeat(32));
await api.applyPackageUpdate('csrf', operation.id, candidate.revision, 'e'.repeat(32));
assert.equal(calls.at(-1)[1].body.get('consent'), 'install');
assert.equal(calls.at(-1)[1].body.get('csrf_token'), 'csrf');
assert.equal((await api.getPackageUpdate('csrf', operation.id)).id, operation.id);
assert.equal((await api.getPackageUpdateOverview('csrf')).operation.state, 'applying');

const resume = {...available, installed_version:candidate.package_version, candidate:{...candidate,action:'configure'}};
globalThis.fetch=async()=>Response.json(resume);
assert.deepEqual(await api.checkPackageUpdate('csrf'),resume);
for(const invalid of [
 {...resume,candidate:{...resume.candidate,action:'configure-all'}},
 {...resume,installed_version:'1.3.1-asus6+b11'},
]){
 globalThis.fetch=async()=>Response.json(invalid);
 await assert.rejects(api.checkPackageUpdate('csrf'),e=>e.code==='invalid_response');
}

for(const [version,installed,family,format]of [
 ['1.3.2-r72','1.3.2-r71','x86_64','apk'],
 ['1.3.2-72','1.3.2-71','arm_cortex-a9','ipk'],
]){
 const nativeCandidate={...candidate,package_version:version,core_version:'1.3.2',build:72,
  package:{family,filename:`nfqws2-native_${version}_${family}.${format}`,size:1000,sha256:'b'.repeat(64)}};
 const nativeAvailable={...available,candidate:nativeCandidate,installed_version:installed};
 globalThis.fetch=async()=>Response.json(nativeAvailable);
 assert.deepEqual(await api.checkPackageUpdate('csrf'),nativeAvailable);
 assert.deepEqual(api.packageUpdateBadges(nativeAvailable,installed,'0.1.4','71'),{core:false,web:false,build:true});
 globalThis.fetch=async()=>Response.json({...nativeAvailable,installed_version:'1.3.2-asus6+b71'});
 await assert.rejects(api.checkPackageUpdate('csrf'),e=>e.code==='invalid_response');
 globalThis.fetch=async()=>Response.json({...nativeAvailable,candidate:{...nativeCandidate,package:{...nativeCandidate.package,family:'armv7-3.2'}}});
 await assert.rejects(api.checkPackageUpdate('csrf'),e=>e.code==='invalid_response');
}

function keeneticOffer(installed, stock, family, build=113, release=4) {
 const version=`${stock}+b${build}-${release}`;
 return {...available,installed_version:installed,candidate:{...candidate,
  package_version:version,core_version:stock,build,
  package:{family,filename:`nfqws2-keenetic-community_${version}_${family}.ipk`,size:1000,sha256:'b'.repeat(64)}}};
}
const keeneticInstalled='1.5.2+b112-4';
const keeneticNext=keeneticOffer(keeneticInstalled,'1.5.2','mipsel-3.4');
for(const offer of [keeneticNext,keeneticOffer(keeneticInstalled,'1.5.3','mips-3.4'),
 keeneticOffer(keeneticInstalled,'2.0.0','aarch64-3.10'),keeneticOffer('1.4.2+b111-4','1.5.2','mips-3.4',112),
 keeneticOffer('1.3.3+b110-3','1.3.3','aarch64-3.10',111,3)]) {
 globalThis.fetch=async()=>Response.json(offer);
 assert.deepEqual(await api.checkPackageUpdate('csrf'),offer);
}
assert.deepEqual(api.packageUpdateBadges(keeneticNext,keeneticInstalled,'0.1.4','112'),{core:false,web:false,build:true});
const keeneticOperation={...operation,package_version:keeneticNext.candidate.package_version};
globalThis.fetch=async(_url,{body})=>{
 switch(body.get('cmd')) {
  case 'packageupdateprepare':return Response.json({...keeneticOperation,state:'prepared'});
  case 'packageupdateapply':return Response.json(keeneticOperation);
  default:return Response.json({check:{state:'current',code:null,candidate:null,installed_version:keeneticOperation.package_version},
   operation:{...keeneticOperation,state:'succeeded',installed_version:keeneticOperation.package_version}});
 }
};
assert.equal((await api.preparePackageUpdate('csrf',candidate.revision,'d'.repeat(32))).state,'prepared');
assert.equal((await api.applyPackageUpdate('csrf',operation.id,candidate.revision,'e'.repeat(32))).state,'applying');
assert.equal((await api.getPackageUpdate('csrf',operation.id)).state,'succeeded');
for(const invalidOffer of [
 keeneticOffer(keeneticInstalled,'1.5.1','mipsel-3.4'),keeneticOffer(keeneticInstalled,'1.05.2','mipsel-3.4'),
 keeneticOffer(keeneticInstalled,'1.5.2','mipsel-3.4',112,3),keeneticOffer(keeneticInstalled,'1.5.2','x86_64'),
 {...keeneticNext,installed_version:'1.3.2-r112'},
 {...keeneticNext,candidate:{...keeneticNext.candidate,core_version:'1.5.3'}},
 {...keeneticNext,candidate:{...keeneticNext.candidate,build:114}},
 {...keeneticNext,candidate:{...keeneticNext.candidate,package:{...keeneticNext.candidate.package,filename:'nfqws2-native_1.5.2-113_x86_64.ipk'}}},
]) {
 globalThis.fetch=async()=>Response.json(invalidOffer);
 await assert.rejects(api.checkPackageUpdate('csrf'),e=>e.code==='invalid_response');
}
console.log('PASS: Keenetic modern and legacy check, prepare, apply, status and tamper rejection');

globalThis.fetch = async () => Response.json({ error: 'busy' }, { status: 409 });
await assert.rejects(api.checkPackageUpdate('csrf', false), error => error.code === 'busy');
// The protected PHP entry rejects an expired session before emitting JSON.
globalThis.fetch = async () => new Response(null, { status: 401 });
await assert.rejects(api.checkPackageUpdate('csrf'), error => error.code === 'auth_required');
globalThis.fetch = async () => Response.json({ error: 'csrf_failed' }, { status: 403 });
await assert.rejects(api.checkPackageUpdate('csrf'), error => error.code === 'csrf_failed');
globalThis.fetch = async () => Response.json({ ...available, token: 'PRIVATE_CANARY' });
await assert.rejects(api.checkPackageUpdate('csrf', false), error => error.code === 'invalid_response');
globalThis.fetch = async () => Response.json({ state: 'current', candidate: null, code: null, installed_version: null });
assert.equal((await api.checkPackageUpdate('csrf', false)).state, 'current');
console.log('PASS: component-specific update badges, HTTP-LAN request IDs, consent/CSRF, strict responses and status-only recovery');

// A persisted receipt must name its own release, even while a newer one is
// installed or available. Render the actual dialog, not a string formatter.
const {build}=await import('../webui/web/node_modules/esbuild/lib/main.js');
const {mkdtemp,rm,readFile}=await import('node:fs/promises');
const {tmpdir}=await import('node:os');const {join}=await import('node:path');
const {fileURLToPath,pathToFileURL}=await import('node:url');
const directory=await mkdtemp(join(tmpdir(),'update-receipt-'));
try {
 const outfile=join(directory,'render.cjs');
 await build({stdin:{resolveDir:fileURLToPath(new URL('../webui/web/',import.meta.url)),contents:`
import {createElement as h} from 'react';import {renderToStaticMarkup} from 'react-dom/server';
import {PackageUpdateDialog} from '@/components/PackageUpdateDialog';import {TranslationContext} from '@/context/TranslationContext';
import ru from '@/translations/ru.json';import en from '@/translations/en.json';
export function render(language,operation,resuming=false,checkOverride,installed='1.3.1-asus6+b17'){
const pack=language==='ru'?ru:en;const t=(key,params={})=>key.split('.').reduce((v,k)=>v[k],pack).replace(/{{(\\w+)}}/g,(_,k)=>String(params[k]??''));
return renderToStaticMarkup(h(TranslationContext.Provider,{value:{t}},h(PackageUpdateDialog,{open:true,onClose(){},installed,updates:{pending:false,error:null,data:{check:checkOverride??{state:'available',candidate:{package_version:resuming?'1.3.1-asus6+b17':'1.3.1-asus6+b18',core_version:'1.3.1-asus6',web_version:'0.1.4',build:resuming?17:18,revision:'x',notes:'',...(resuming?{action:'configure'}:{})}},operation},refresh(){},prepare(){},apply(){}}})));
}`},bundle:true,platform:'node',format:'cjs',outfile,logLevel:'silent',tsconfig:fileURLToPath(new URL('../webui/web/tsconfig.app.json',import.meta.url)),plugins:[{name:'render-in-place',setup(b){b.onResolve({filter:/^@\/hooks\/useStatus$/},()=>({path:'status',namespace:'router-state'}));
      b.onLoad({filter:/.*/,namespace:'router-state'},()=>({contents:"export const useStatus=()=>({platform:'asus-entware'})"}));
      b.onResolve({filter:/^@mui\/material$/},()=>({path:'mui',namespace:'fixture'}));b.onLoad({filter:/.*/,namespace:'fixture'},()=>({contents:`import {createElement as h} from 'react';export const Dialog=({children})=>h('section',{},children);export const DialogTitle=Dialog,DialogContent=Dialog,DialogActions=Dialog,Stack=Dialog,Typography=Dialog,Button=Dialog,LinearProgress=Dialog,TextField=Dialog,MenuItem=Dialog,DialogContentText=Dialog;export const Link=({href,children,target,rel})=>h('a',{href,target,rel},children);export const Alert=({children,severity})=>h('div',{'data-severity':severity},children);`,resolveDir:fileURLToPath(new URL('../webui/web/',import.meta.url))}));}}]});
 const {render}=await import(pathToFileURL(outfile));
 for(const lang of ['ru','en'])for(const installed_version of ['1.3.1-asus6+b16',undefined]) {
  const html=render(lang,{...operation,state:'succeeded',package_version:'1.3.1-asus6+b16',installed_version});
  const receipt=html.match(/<div data-severity="success">([^<]*)<\/div>/)?.[1];
  assert.ok(receipt,'completed operation needs a success receipt');
  const labels=JSON.parse(await readFile(new URL(`../webui/web/src/translations/${lang}.json`,import.meta.url),'utf8'));
  const star=labels.package_update.star_project;
  assert.equal(html.split(star).length-1,1);
  assert.ok(html.includes('href="https://github.com/madworldpay/nfqws2-asus-community" target="_blank" rel="noopener noreferrer">'+star+'</a>'));
  for(const state of ['applying','failed'])assert.ok(!render(lang,{...operation,state}).includes(star));
  assert.match(receipt,/1\.3\.1-asus6/);assert.match(receipt,/Build 16/);
  assert.doesNotMatch(receipt,/Build 17|Build 18/,'receipt must not use current or candidate version');
  assert.doesNotMatch(html,/Установка завершена\.|Обновление установлено\./,'remove duplicated generic messages');
 }
 console.log('PASS RU/EN success receipt names the completed release, including older persisted operations');
 for(const lang of ['ru','en'])for(const code of ['dns_preparation_interrupted','dns_restore_required','dns_restore_failed']) {
  const html=render(lang,{...operation,state:'failed',code});
  // The dialog also renders a separate, selectable code after the explanation.
  const alert=html.match(/<div data-severity="(?:warning|error)">(.*?)<\/div>/s)?.[1];
  assert.ok(alert?.includes(code), 'the alert must identify the original DNS error');
  const error=alert?.replace(/<[^>]*>/g,'');
  assert.ok(error?.includes('SmartDNS'),'DNS recovery must name SmartDNS and its recovery action');
  assert.doesNotMatch(error,/другая операция|Another operation/,'an unresolved DNS restore is not a running update');
 }
 console.log('PASS RU/EN DNS recovery errors show the SmartDNS recovery action');
 for(const lang of ['ru','en']) {
  const html=render(lang,{...operation,state:'prepared',revision:'x'},true);
  assert.match(html,lang==='ru'?/Завершение прерванной установки/:/Finish interrupted installation/);
  assert.match(html,lang==='ru'?/Завершить установку/:/Finish installation/);
  const error=render(lang,{...operation,state:'failed',code:'recovery_required'},true);
  const labels=JSON.parse(await readFile(new URL(`../webui/web/src/translations/${lang}.json`,import.meta.url),'utf8')).package_update;
  assert.ok(error.includes(labels.recovery_required));
  assert.ok(!error.includes(labels.settings_verified),'a missing receipt cannot prove settings were saved');
  const verified=render(lang,{...operation,state:'failed',code:'recovery_required',settings_verified:true},true);
  assert.ok(verified.includes(labels.settings_verified));
  const unknown=render(lang,{...operation,state:'failed',code:'recovery_required',settings_verified:false},true);
  assert.ok(unknown.includes(labels.settings_unverified));
 }
 console.log('PASS RU/EN verified recovery has explicit action and preservation failure text');
 for(const lang of ['ru','en']) {
  const pack=JSON.parse(await readFile(new URL(`../webui/web/src/translations/${lang}.json`,import.meta.url),'utf8'));
  const current={state:'current',candidate:null,code:null,installed_version:'1.3.1-asus6+b17'};
  const historical=render(lang,{...operation,state:'failed',package_version:'1.3.1-asus6+b16',code:'pending_packages'},false,current);
  const warnings=[...historical.matchAll(/<div data-severity="warning">([^<]*)<\/div>/g)].map(match=>match[1]);
  assert.ok(historical.includes(pack.package_update.current),'show the current successful check');
  assert.ok(!warnings.includes(pack.package_update.pending_packages),'a historical failed attempt must not appear as an unqualified current pending-packages blocker');
  const genuine=render(lang,null,false,{...current,state:'failed',code:'pending_packages'});
  assert.ok(genuine.includes(pack.package_update.pending_packages),'a fresh pending-packages failure must still be visible');
 }
 console.log('PASS RU/EN historical failure is distinguished from current package eligibility');
 for (const lang of ['ru', 'en']) {
  const {package_update: labels} = JSON.parse(await readFile(new URL(`../webui/web/src/translations/${lang}.json`, import.meta.url), 'utf8'));
  const failedPreparation = {
   ...operation, state: 'failed', phase: 'finished', failure_phase: 'checking_package',
   package_version: '1.3.2-107', code: 'update_failed',
  };
  const current = {state: 'current', candidate: null, code: null, installed_version: '1.3.2-107'};
  const recovered = render(lang, failedPreparation, false, current, current.installed_version);
  assert.ok(recovered.includes(labels.current));
  assert.ok(!recovered.includes(labels.copy_error), 'manual installation supersedes the failed old preparation');
  assert.ok(!recovered.includes(labels.state_failed));
  assert.ok(!recovered.includes('14%'));
  const newer = {...current, installed_version: '1.3.2-108'};
  assert.ok(!render(lang, failedPreparation, false, newer, newer.installed_version).includes(labels.copy_error));
  const installing = {...failedPreparation, failure_phase: 'installing'};
  assert.ok(render(lang, installing, false, current, current.installed_version).includes(labels.copy_error));
  const failureAhead = {...failedPreparation, package_version: '1.3.2-108'};
  assert.ok(render(lang, failureAhead, false, current, current.installed_version).includes(labels.copy_error));
  assert.ok(render(lang, failedPreparation, false, {...current, state: 'checking'}, current.installed_version).includes(labels.copy_error));
 }
 console.log('PASS RU/EN failed preparation remains visible until the target or a newer package is installed');
}finally{await rm(directory,{recursive:true,force:true});}

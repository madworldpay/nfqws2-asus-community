import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {test} from 'node:test';

const file = new URL('../webui/web/public/orchestrator/orchestrator.js',import.meta.url);
const code = readFileSync(file,'utf8').replace('import.meta.url',JSON.stringify(file.href));
const settings = {enabled:true,domains:['example.org'],choices:{http:[],tls:[],quic:[]}};
const sample = {settings,running:true,hosts:[],events:[]};
const settle = () => new Promise(resolve=>setImmediate(resolve));

async function panel(){
 const nodes = new Map(), pending = [], timers = new Map();
 function element(){
   return {value:'',append(){},replaceChildren(){},setAttribute(){},addEventListener(key,fn){this[key]=fn;}};
 }
 function byId(id){
   if(!nodes.has(id))nodes.set(id,element());
   return nodes.get(id);
 }
 let tick;
 const window = {top:{}};
 const context = {
   window, URL, URLSearchParams, AbortController,
   document:{getElementById:byId,createElement:element},
   setInterval(fn){tick=fn;},
   setTimeout(fn,ms){timers.set(fn,ms);return fn;},
   clearTimeout(handle){timers.delete(handle);},
   async fetch(url,{body,signal}){
     const cmd=body.get('cmd');
     let data;
     if(cmd==='status')data={csrf_token:'lab'};
     else if(cmd==='orchestratorcatalog')data={pools:settings.choices};
     else if(cmd==='orchestratorstatus'&&!tick)data=sample;
     else data=await new Promise((resolve,reject)=>pending.push({cmd,signal,resolve,reject}));
     return {ok:true,status:200,json:async()=>data};
   }
 };
 runInNewContext(code,context);
 await settle();
 assert.equal(byId('state').textContent,'Работает');
 return {byId,tick,pending,timers};
}

test('One outstanding read, delayed status marked stale, successful recovery',async()=>{
 const {tick,byId,pending,timers}=await panel();
 const first=tick();
 await tick();
 assert.equal(pending.length,1);
 const timer=[...timers.keys()].find(fn=>timers.get(fn)===15000);
 timer();
 assert.equal(byId('state').textContent,'Данные устарели');
 assert.match(byId('status-detail').textContent,/ждёт ответ/);
 pending[0].resolve(sample);
 await first;
 assert.equal(timers.size,0);
 assert.equal(byId('state').textContent,'Работает');
});

for(const mode of ['success','failure']){
 test('Late read '+mode+' cannot overwrite stop',async()=>{
   const {tick,byId,pending}=await panel();
   const old=tick();
   const stop=byId('stop').click();
   assert.equal(pending[0].signal.aborted,true);
   assert.equal(pending[1].cmd,'orchestratorstop');
   await tick();
   assert.equal(pending.length,2);
   pending[1].resolve({...sample,running:false,settings:{...settings,enabled:false}});
   await stop;
   if(mode==='success')pending[0].resolve(sample);
   else pending[0].reject(new Error('auth'));
   await old;
   assert.equal(byId('state').textContent,'Выключен');
   assert.equal(byId('error').hidden,true);
 });
}

test('A status read failure is cleared by the next result without hiding an action error',async()=>{
 const {tick,byId,pending}=await panel();
 const failed=tick();
 pending[0].reject(new Error('auth'));
 await failed;
 assert.match(byId('status-detail').textContent,/Войдите/);
 const action=byId('stop').click();
 pending[1].reject(new Error('busy'));
 await action;
 const previous=byId('error').textContent;
 assert.ok(previous);
 const recovery=tick();
 pending[2].resolve(sample);
 await recovery;
 assert.equal(byId('state').textContent,'Работает');
 assert.equal(byId('error').textContent,previous);
});

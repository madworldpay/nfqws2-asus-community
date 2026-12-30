import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {test} from 'node:test';

const file = new URL('../webui/web/public/orchestrator/orchestrator.js',import.meta.url);
const code = readFileSync(file,'utf8').replace('import.meta.url',JSON.stringify(file.href));
const settings = {enabled:true,domains:['example.org'],choices:{http:[],tls:[],quic:[]}};
const sample = {settings,running:true,hosts:[],events:[]};
const settle = () => new Promise(resolve=>setImmediate(resolve));

async function panel(initial=sample){
 const nodes = new Map(), pending = [], timers = new Map();
 function element(){
   return {dataset:{},value:'',children:[],append(...items){this.children.push(...items);},replaceChildren(...items){this.children=items;},setAttribute(){},addEventListener(key,fn){this[key]=fn;}};
 }
 function byId(id){
   if(!nodes.has(id))nodes.set(id,element());
   return nodes.get(id);
 }
 let tick, second, now=1000000;
 const window = {top:{}};
 const context = {
   window, URL, URLSearchParams, AbortController,
   document:{getElementById:byId,createElement:element},
   Date:class extends Date{static now(){return now;}},
   setInterval(fn,ms){if(ms===1000)second=fn;else tick=fn;return fn;},
   clearInterval(handle){if(second===handle)second=null;},
   setTimeout(fn,ms){timers.set(fn,ms);return fn;},
   clearTimeout(handle){timers.delete(handle);},
   async fetch(url,{body,signal}){
     const cmd=body.get('cmd');
     let data;
     if(cmd==='status')data={csrf_token:'lab'};
     else if(cmd==='orchestratorcatalog')data={pools:settings.choices};
     else if(cmd==='orchestratorstatus'&&!tick)data=initial;
     else data=await new Promise((resolve,reject)=>pending.push({cmd,signal,resolve,reject}));
     return {ok:true,status:200,json:async()=>data};
   }
 };
 runInNewContext(code,context);
 await settle();
 assert.equal(byId('state').textContent,'Работает');
 async function begin(snapshot=initial) {
   byId('video-check').click();
   const request=pending.pop();
   assert.equal(request?.cmd,'orchestratorstatus','Start must read a new baseline');
   request.resolve(snapshot);
   await settle();
 }
 return {byId,tick,pending,timers,document:context.document,begin,advance(seconds){now+=seconds*1000;second?.();}};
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

test('Reply visibility distinguishes an unseen sample from a rejection',async()=>{
 const {tick,byId,pending}=await panel();
 const refresh=tick();
 const host={host:'cdn.example.org',pool:'tls',strategy:'0'.repeat(24),stats:[],
   coverage:{samples:2,unseen:1,alerts:1,full:3,pending:4}};
 pending[0].resolve({...sample,hosts:[host]});
 await refresh;
 const card=byId('cards').children[0];
 assert.match(card.children[2].textContent,/1 из 2 .*отказы TLS: 1 .*В работе: 4 .*лимита: 3/);
 assert.equal(byId('events').children.length,0);
 const stop=tick();
 pending[1].resolve({...sample,running:false,hosts:[host]});
 await stop;
 assert.equal(byId('cards').children[0].children.length,3);
});

test('Follow-up events show elapsed time and keep the original sample separate',async()=>{
 const {tick,byId,pending}=await panel();
 const refresh=tick();
 const events=['media_gap','media_resumed','media_reset','media_retry','media_no_reply'].map(reason=>({
  at:1234,pool:'quic',host:'media.example.org',id:'0'.repeat(24),
  result:'partial',reason,ms:36600,bytes:131072
 }));
 pending[0].resolve({...sample,events});
 await refresh;
 const rows=byId('events').children;
 assert.equal(rows.length,5);
 assert.match(rows[0].children[3].textContent,/обратный трафик/);
 assert.match(rows[0].children[4].textContent,/36600/);
 assert.match(rows[3].children[3].textContent,/возобновилась/);
 assert.match(rows[4].children[3].textContent,/25 с/);
 assert.match(rows[4].children[4].textContent,/36[.,]6 с/);
 assert.equal(byId('cards').children.length,0);
});

function snapshot(cursor,now,rows=[],session='local'){
 return {...sample,settings:{...settings,domains:['googlevideo.com'],choices:{http:[],tls:['a'.repeat(24),'b'.repeat(24)],quic:[]}},video:{session,cursor,now,rows}};
}
function item(seq,at,reason,device='1.3',stream=1){
 return {seq,at,reason,device,stream};
}
test('Two-minute window separates devices, ignores baseline, duplicate reads and late events',async()=>{
 const initial=[item(1,99,'start')];
 const {byId,tick,pending,advance,begin}=await panel(snapshot(1,100,initial));
 const button=byId('video-check');
 assert.equal(button.disabled,false);
 byId('video-device').value='1.3';
 await begin();
 assert.equal(byId('video-clock').textContent,'02:00');
 const rows=[...initial,item(2,120,'media_reset','2.3'),item(3,130,'media_gap'),item(4,148,'media_resumed'),item(5,220,'media_retry')];
 advance(60);
 const read=tick();
 pending[0].resolve(snapshot(4,160,rows.slice(0,4)));
 await read;
 assert.equal(byId('video-clock').textContent,'01:00');
 advance(66);
 const last=tick();
 pending[1].resolve(snapshot(5,226,rows));
 await last;
 assert.equal(byId('video-log').children.length,2);
 assert.match(byId('video-result').textContent,/Пауз от 25 с: 1/);
 assert.match(byId('video-result').textContent,/Возобновлений.*: 1/);
 assert.doesNotMatch(byId('video-result').textContent,/Сбросов|Повторных попыток/);
 assert.equal(byId('video-device').disabled,false);
 assert.equal(byId('video-clock').hidden,true);
 await begin(snapshot(5,226,rows));
 assert.equal(byId('video-log').children.length,0);
 button.click();
 assert.match(byId('video-result').textContent,/остановлена/);
});
test('A restart, a missing journal and an expired poll never count as success',async()=>{
 for(const mode of ['restart','missing','timeout','lost']){
   const {byId,tick,pending,advance,begin}=await panel(snapshot(1,100));
   await begin();
   advance(mode==='timeout'?141:126);
   if(mode!=='timeout'){
     const read=tick();
     pending[0].resolve(mode==='missing'?sample:snapshot(20,226,[],mode==='restart'?'changed':'local'));
     await read;
   }
   assert.match(byId('video-result').textContent,/неполный|пропущена/);
   assert.equal(byId('video-clock').hidden,true);
 }
});
test('No events cannot be interpreted as clean playback',async()=>{
 const {byId,tick,pending,advance,begin}=await panel(snapshot(0,100));
 await begin();
 advance(126);
 const read=tick();
 pending[0].resolve(snapshot(0,226));
 await read;
 assert.match(byId('video-result').textContent,/Нет новых событий/);
});

test('Video availability matches media domain and protocol, independently of the edit form',async()=>{
 for(const [domain,proto,enabled] of [
   ['googlevideo.com','http',false],['redirector.googlevideo.com','tls',false],
   ['manifest.googlevideo.com','quic',false],['nogooglevideo.com','tls',false],
   ['googlevideo.com','tls',true],['edge.googlevideo.com','quic',true]
 ]){
   const state=snapshot(0,100);
   const ids=state.settings.choices.tls;
   state.settings.domains=[domain];
   state.settings.choices={http:[],tls:[],quic:[],[proto]:ids};
   const {byId}=await panel(state);
   assert.equal(byId('video-check').disabled,!enabled,domain+' '+proto);
   if(!enabled)assert.match(byId('video-result').textContent,/TLS.*QUIC/);
 }
});

test('Slow poll cannot backdate the check even if a stale read arrives after the click',async()=>{
 const {tick,byId,pending,advance,begin}=await panel(snapshot(0,100));
 advance(5);const slow=tick();advance(12);
 pending[0].resolve(snapshot(0,105));await slow;
 const stale=tick();
 const before=item(1,111,'media_reset');
 await begin(snapshot(1,117,[before]));
 assert.equal(pending[1].signal.aborted,true);
 pending[1].resolve(snapshot(0,106));await stale;
 advance(126);const end=tick();
 pending[2].resolve(snapshot(2,243,[before,item(2,118,'complete')]));
 await end;
 assert.equal(byId('video-log').children.length,1);
 assert.doesNotMatch(byId('video-result').textContent,/Сбросов|пропущена/);
});

test('Delayed flush includes second 119 only and never extends the observation window',async()=>{
 const {tick,byId,pending,advance,begin}=await panel(snapshot(0,100));
 await begin();
 advance(120);const early=tick();
 pending[0].resolve(snapshot(0,220));await early;
 assert.equal(byId('video-clock').hidden,false);
 advance(6);const read=tick();
 pending[1].resolve(snapshot(2,226,[item(1,219,'media_reset'),item(2,220,'complete')]));await read;
 assert.equal(byId('video-clock').hidden,true);
 assert.equal(byId('video-log').children.length,1);
 assert.match(byId('video-result').textContent,/Сбросов: 1/);
 assert.doesNotMatch(byId('video-result').textContent,/Передача данных подтверждена/);
});

test('A pause alone is not evidence that bytes arrived during this window',async()=>{
 const {byId,tick,pending,advance,begin}=await panel(snapshot(0,100));
 await begin();advance(126);
 const read=tick();pending[0].resolve(snapshot(1,226,[item(1,104,'media_gap')]));await read;
 const result=byId('video-result').textContent;
 assert.match(result,/Пауз от 25 с: 1/);
 assert.match(result,/недостаточно/);
});

test('Hidden holes, duplicates and clock rollback survive early stop as incomplete evidence',async()=>{
 const old=[item(1,96,'start'),item(2,97,'complete')];
 for(const scenario of ['gap','duplicate','clock','tail']){
   const {begin,byId,tick,pending,advance}=await panel(snapshot(2,100,old));
   await begin();advance(10);
   const rows=[...old,item(scenario==='gap'?4:3,101,'media_reset')];
   if(scenario==='duplicate')rows.push(rows.at(-1));
   const read=tick();pending[0].resolve(snapshot(scenario==='gap'||scenario==='tail'?4:3,110,rows));await read;
   if(scenario==='clock'){
     advance(2);const again=tick();pending[1].resolve(snapshot(3,105,rows));await again;
   }
   byId('video-check').click();
   const result=byId('video-result').textContent;
   assert.match(result,/остановлена.*пропущена/,scenario);
   assert.match(result,/Сбросов: 1/);
   assert.equal(byId('video-log').children.length,1);
 }
});

test('A rotated device cannot silently become all devices, and a restart replaces focused options',async()=>{
 const {begin,byId,tick,pending,advance,document}=await panel(snapshot(1,100,[item(1,99,'start')]));
 const select=byId('video-device');
 select.value='1.3';
 const rows=[item(2,104,'start','2.3')];
 advance(5);const read=tick();pending[0].resolve(snapshot(2,105,rows));await read;
 assert.equal(select.value,'1.3');
 assert.ok(select.children.some(n=>n.value==='1.3'));
 await begin(snapshot(2,105,rows));
 const other=[...rows,item(3,110,'media_reset','2.3')];
 advance(126);const last=tick();pending[1].resolve(snapshot(3,231,other));await last;
 assert.equal(byId('video-log').children.length,0);
 assert.doesNotMatch(byId('video-result').textContent,/пропущена|Сбросов/);
 document.activeElement=select;
 const restart=tick();pending[2].resolve(snapshot(1,235,[item(1,235,'start','2.3')],'changed'));await restart;
 assert.equal(select.value,'');
 assert.deepEqual(select.children.map(n=>n.value),['','2.3']);
});

test('Baseline failures and restarts do not start a check for another session',async()=>{
 for(const mode of ['failure','restart','cancel','slow']){
   const {byId,pending,tick,timers}=await panel(snapshot(0,100));
   const button=byId('video-check');
   button.click();
   assert.equal(pending[0].cmd,'orchestratorstatus');
   if(mode==='cancel')button.click();
   if(mode==='slow')[...timers.keys()].find(fn=>timers.get(fn)===15000)();
   if(mode==='failure')pending[0].reject(new Error('auth'));
   else pending[0].resolve(snapshot(1,121,[],mode==='restart'?'changed':'local'));
   await settle();
   assert.equal(byId('video-clock').hidden,true,mode);
   assert.match(byId('video-result').textContent,/неполный|остановлена|не началась/i);
   const recover=tick();pending[1].resolve(snapshot(0,122));await recover;
   assert.equal(button.disabled,false);
   assert.equal(byId('video-device').disabled,false);
 }
});

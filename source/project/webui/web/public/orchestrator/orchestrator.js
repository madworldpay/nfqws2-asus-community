const base=new URL('../',import.meta.url), $=id=>document.getElementById(id);
const pools=['tls','http','quic'];
const labels={tls:'TLS / HTTPS',http:'HTTP',quic:'QUIC'};
const referenceId='000000000000000000000000';
const reasons={reply:'HTTP-ответ',sampled:'Ответ в выборке',complete:'Получено 64 КБ',udp_reply:'Два UDP-ответа',conntrack_delivery:'Ответный трафик продолжился',
 media_gap:'25 с без подтверждённого прогресса',media_resumed:'Передача возобновилась',
 media_reset:'Сброс после начала передачи',media_retry:'Повторные попытки после начала передачи',
 media_no_reply:'Не виден обратный трафик',rst:'Сброс соединения',retrans:'Повторные отправки',redirect:'Подозрительное перенаправление',tls_alert:'Отказ TLS',silent:'Нет ответа',udp_silent:'UDP без ответа',throttled:'Замедление по выборке',partial:'Неполная выборка',short:'Короткий ответ',strategy_error:'Ошибка исполнения стратегии'};
const errors={csrf_failed:'Проверка запроса не прошла. Обновите страницу панели и повторите действие.',invalid_response:'Панель вернула неожиданный ответ. Проверьте адрес панели и повторите запрос.',auth:'Войдите в панель и откройте оркестратор снова.',busy:'Роутер занят другой операцией. Завершите текущий подбор или обновление.',invalid_domain:'Укажите корректные домены без URL и портов.',invalid_request:'Выберите домены и минимум две стратегии.',incompatible_config:'В действующих настройках уже задано несовместимое управление conntrack или каталог записи Lua.',incompatible_lua:'Для оркестратора нужна установленная версия штатных Lua-файлов.',port_not_intercepted:'Порт выбранного протокола отсутствует в настройках NFQWS2.',service_failed:'Запуск оркестратора не подтверждён. Исходная конфигурация службы восстановлена.',restore_required:'Требуется проверка состояния службы.',unsupported_runtime:'Оркестратор пока недоступен на этой платформе.'};
let csrf='',catalog=null,selected=Object.fromEntries(pools.map(p=>[p,[]])),status=null,busy=false;
const names=new Map();
function element(tag,value,cls){const node=document.createElement(tag);if(value!==undefined)node.textContent=value;if(cls)node.className=cls;return node;}
async function call(cmd,extra={},controller=new AbortController()){
 const body=new URLSearchParams({cmd,...(cmd==='status'?{}:{csrf_token:csrf}),...extra});
 const changing=cmd==='orchestratorstart'||cmd==='orchestratorstop';
 const timer=setTimeout(()=>controller.abort(),changing?300000:80000);
 try{const response=await fetch(new URL('index.php',base),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body,signal:controller.signal});if(response.status===401)throw new Error('auth');
 const data=await response.json().catch(()=>({error:'invalid_response'}));
 if(data.error==='auth_required')throw new Error('auth');
 if(!response.ok||data.error)throw new Error(data.error||'invalid_state');return data;}finally{clearTimeout(timer);}
}
function showError(code){$('error').hidden=!code;$('error').textContent=code?(errors[code]||'Не удалось выполнить операцию. Проверьте состояние и повторите попытку.'):'';}
function domains(){return [...new Set($('domains').value.toLowerCase().split(/[\s,;]+/).filter(Boolean))];}
function selectionCount(){return pools.reduce((n,p)=>n+selected[p].length,0);}
function setButtons(){const ready=!!catalog&&!busy,count=domains().length;$('start').disabled=!ready||!count||count>16||selectionCount()<2;$('stop').disabled=!ready||!status?.settings?.enabled;$('domains').disabled=!ready;$('automatic').disabled=!ready;$('start').textContent=status?.settings?.enabled?'Применить выбор':'Запустить';}
function renderSelection(){const list=domains();$('selection-summary').textContent=selectionCount()?`${list.length} доменов · ${selectionCount()} вариантов подбора при сбоях`:catalog?.default_selection?.domains.length?'Выберите стратегии или восстановите автоматический выбор.':'Для подбора нужны перехватываемые порты 80 или 443 в настройках NFQWS2.';setButtons();}
function setSelection(selection){$('domains').value=selection.domains.join('\n');for(const p of pools)selected[p]=selection.choices[p].filter(id=>catalog.pools[p].some(row=>row.id===id));initPools();renderSelection();}
function initPools(){
 $('pools').replaceChildren();
 for(const pool of pools){const box=element('div',undefined,'pool'),head=element('div',undefined,'pool-head'),count=element('span',undefined,'muted'),title=element('h3',labels[pool]);head.append(title,count);const search=element('input');search.type='search';search.placeholder='Найти стратегию';search.setAttribute('aria-label','Поиск '+labels[pool]);const list=element('div',undefined,'pool-list');
 const paint=()=>{count.textContent=selected[pool].length+' / 12';const query=search.value.toLowerCase();list.replaceChildren();const rows=catalog.pools[pool].filter(r=>(r.title+' '+r.author).toLowerCase().includes(query));rows.sort((a,b)=>Number(selected[pool].includes(b.id))-Number(selected[pool].includes(a.id)));for(const row of rows){const label=element('label',undefined,'choice'),input=element('input');input.type='checkbox';input.checked=selected[pool].includes(row.id);input.disabled=!input.checked&&selected[pool].length>=12;input.addEventListener('change',()=>{selected[pool]=input.checked?[...selected[pool],row.id]:selected[pool].filter(id=>id!==row.id);paint();renderSelection();});const content=element('span',row.title);content.append(element('small',row.author));label.append(input,content);list.append(label);}};search.addEventListener('input',paint);box.append(head,search,list);$('pools').append(box);paint();}
}
const videoLabels={
 start:'Новое соединение',sampled:'Есть ответ',complete:'Получены данные',
 udp_reply:'Ответ по QUIC',conntrack_delivery:'Передача подтверждена',
 media_gap:'Пауза в передаче',media_resumed:'Передача возобновилась',
 media_reset:'Сброс соединения',media_retry:'Повторная попытка',media_no_reply:'Не виден ответ'
};
const videoDuration=120;
let check=null, videoSession=null, interrupted=false;
function clock(seconds){
 return String(Math.floor(seconds/60)).padStart(2,'0')+':'+String(seconds%60).padStart(2,'0');
}
function deviceLabel(device){
 const parts=device.match(/^(\d+)([.:].+)$/);
 return '№'+parts[1]+' · …'+parts[2];
}
function summarizeVideo(rows){
 if(!rows.length)return 'Нет новых событий. Запустите другой ролик или перемотайте видео и повторите проверку.';
 const streams=new Set(), delivered=new Set(), paused=new Set();
 let gaps=0,resumed=0,resets=0,retries=0;
 for(const {stream,reason} of rows){
   streams.add(stream);
   if(['complete','sampled','conntrack_delivery','media_resumed'].includes(reason))delivered.add(stream);
   if(reason==='media_gap'){gaps++;paused.add(stream);}
   if(reason==='media_resumed'&&paused.delete(stream))resumed++;
   if(reason==='media_reset'||reason==='rst')resets++;
   if(reason==='media_retry'||reason==='retrans')retries++;
 }
 const summary=[delivered.size?'Передача данных подтверждена.':'Данных для подтверждения передачи недостаточно.',
   'Соединений: '+streams.size+'.'];
 if(gaps)summary.push('Пауз от 25 с: '+gaps+'.');
 if(gaps)summary.push('Возобновлений после этих пауз: '+resumed+'.');
 if(resets)summary.push('Сбросов: '+resets+'.');
 if(retries)summary.push('Повторных попыток: '+retries+'.');
 return summary.join(' ');
}
function finishVideo(note){
 interrupted=Boolean(note);
 if(check.timer)clearInterval(check.timer);
 const prefix=(note||'За 2 минуты. ')+(check.incomplete?'Часть наблюдений пропущена. ':'');
 const groups=new Map();
 for(const row of check.rows){
   if(!groups.has(row.device))groups.set(row.device,[]);
   groups.get(row.device).push(row);
 }
 const result=[...groups].map(([device,rows])=>deviceLabel(device)+' — '+summarizeVideo(rows));
 $('video-result').textContent=check.start===null?note:prefix+(result.length?result.join('\n'):summarizeVideo([]));
 $('video-clock').hidden=true;
 $('video-device').disabled=false;
 $('video-check').textContent='Повторить проверку';
 check=null;
}
// The daemon publishes a dirty journal at five-second intervals. Let it
// flush the tail, without counting events beyond the 120 second window.
const videoFlushDelay=6;
function tickVideo(){
 if(!check||check.start===null)return;
 const left=Math.max(0,Math.ceil((check.until-Date.now())/1000));
 $('video-clock').textContent=left?clock(left):'Собираю итог…';
 if(Date.now()>check.until+20000)finishVideo('Нет свежих данных с роутера. Итог неполный. ');
}
function videoScope(settings){
 return (settings.choices.tls.length>0||settings.choices.quic.length>0)&&
   settings.domains.some(d=>d==='googlevideo.com'||(d.endsWith('.googlevideo.com')&&
     d!=='manifest.googlevideo.com'&&d!=='redirector.googlevideo.com'));
}
function startVideo(){
 if(check){finishVideo('Проверка остановлена. ');return;}
 if(busy||!status?.running||!status.video||!videoScope(status.settings)||status.observation_error)return;
 // A response to an earlier poll may already be several seconds old. Get
 // a fresh cursor and clock on the router after the user presses Start.
 if(pendingRead){pendingRead.abort();pendingRead=null;}
 check={session:status.video.session,device:$('video-device').value,start:null,rows:[],incomplete:false};
 interrupted=false;
 $('video-device').disabled=true;
 $('video-check').textContent='Отменить';
 $('video-log').replaceChildren();
 $('video-details').open=false;
 $('video-details').hidden=true;
 $('video-clock').hidden=true;
 $('video-result').textContent='Получаю начальные данные с роутера…';
 refresh();
}
function renderVideo(){
 const v=status.video, button=$('video-check'), select=$('video-device');
 const inScope=videoScope(status.settings);
 const ready=status.running&&inScope&&v&&!status.observation_error;
 button.disabled=!ready;
 if(check&&(!ready||check.session!==v.session||(check.start!==null&&v.cursor<check.cursor))){
   finishVideo('Наблюдение прервано. Итог неполный. ');
 }
 if(!ready){
   select.disabled=true;
   if(!interrupted)
     $('video-result').textContent=!status.running||!inScope?'Для проверки запустите оркестратор с доменом googlevideo.com и стратегиями для TLS или QUIC.':'Жду данные оркестратора. Если они не появятся, проверьте версию службы.';
   return;
 }
 const newSession=videoSession!==v.session;
 if(newSession){
   videoSession=v.session;
   select.value='';
   if(select.dataset)delete select.dataset.devices;
   if(!interrupted)$('video-result').textContent='В списке виден конец IP-адреса. Если нужного устройства пока нет, выберите «Все устройства» и начните ролик.';
   if(!interrupted)$('video-details').hidden=true;
 }
 if(!check){
   select.disabled=false;
   const devices=new Set(v.rows.map(row=>row.device));
   const deviceKey=[...devices].join(',');
   if(!newSession&&(document.activeElement===select||select.dataset?.devices===deviceKey))return;
   if(select.dataset)select.dataset.devices=deviceKey;
   const selected=select.value;
   const options=[...devices].map(device=>{
     const option=element('option',deviceLabel(device));option.value=device;return option;
   });
   // Device IDs are valid for the entire session, even after ring rotation.
   if(selected&&!devices.has(selected)){
     const option=element('option',deviceLabel(selected)+' · нет свежих событий');
     option.value=selected;options.push(option);
   }
   const all=element('option','Все устройства');all.value='';
   select.replaceChildren(all,...options);
   select.value=selected;
   return;
 }
 if(check.start===null){
   check.start=check.last=v.now;
   check.cursor=v.cursor;
   check.until=Date.now()+videoDuration*1000;
   button.textContent='Завершить раньше';
   $('video-clock').hidden=false;
   $('video-result').textContent='Идёт проверка. Запустите или продолжайте смотреть видео.';
   check.timer=setInterval(tickVideo,1000);
   tickVideo();
   return;
 }
 if(v.now<check.last)check.incomplete=true;
 check.last=v.now;
 let seen=check.cursor;
 for(const row of v.rows){
   // Verify the whole sequence before filtering by device or by time.
   if(row.seq<=check.cursor)continue;
   if(row.seq!==seen+1)check.incomplete=true;
   if(row.seq<=seen)continue;
   seen=row.seq;
   if(row.at<check.start||row.at>=check.start+videoDuration||
      (check.device&&row.device!==check.device))continue;
   if(check.rows.length>=512){check.incomplete=true;break;}
   check.rows.push(row);
   const detail=clock(row.at-check.start)+' · '+deviceLabel(row.device)+' · № соединения '+row.stream+' · '+(videoLabels[row.reason]||reasons[row.reason]||'Наблюдение');
   $('video-log').append(element('li',detail));
 }
 if(seen!==v.cursor)check.incomplete=true;
 check.cursor=v.cursor;
 $('video-details').hidden=!check.rows.length;
 if(check.rows.length)$('video-result').textContent='Идёт проверка. Событий: '+check.rows.length+'.';
 if(v.now>=check.start+videoDuration+videoFlushDelay&&Date.now()>=check.until+videoFlushDelay*1000)finishVideo();
}
function render(){
 if(!status)return;
 const s=status.settings;
 renderVideo();
 $('state').textContent=status.running?'Работает':s.enabled?'Не запущен':'Выключен';
 $('state').className=status.running?'good':s.enabled?'warn':'muted';
 $('status-detail').textContent=status.running
   ?`${s.domains.length} выбранных доменов · ${pools.filter(p=>s.choices[p].length).map(p=>labels[p]).join(', ')}`
   :status.service?'NFQWS2 работает с сохранённой стратегией.':'Служба NFQWS2 остановлена.';
 if(status.observation_error)$('status-detail').textContent+=' Не удалось прочитать наблюдения.';
 const referenceName=status.reference?.name||catalog?.reference?.name||'Текущая стратегия';
 const strategyName=id=>id===referenceId?referenceName:names.get(id)||id;
 const observationName=id=>id===referenceId?referenceName+' (опорная)':strategyName(id);
 $('reference').textContent=referenceName;

 const fallbackRows=status.running?(status.fallbacks||[]):[];
 const fallbackBox=$('fallbacks');
 fallbackBox.replaceChildren();
 fallbackBox.hidden=!fallbackRows.length;
 for(const fallback of fallbackRows){
   const card=element('article',undefined,'card');
   const title=element('h3',fallback.host);
   title.append(element('span',labels[fallback.pool],'badge'));
   const seconds=Math.max(0,Math.ceil(fallback.until-Date.now()/1000));
   const retry=seconds?`Подбор при сбоях доступен через ${seconds} с`:'Подбор при сбоях доступен';
   card.append(title,element('p',observationName(referenceId)),
     element('p',(fallback.kind==='scope'?'С поддоменами · ':'')+retry,'muted'));
   fallbackBox.append(card);
 }

 $('cards').replaceChildren();
 $('empty').hidden=status.hosts.length>0;
 $('observed').textContent=status.hosts.length?`${status.hosts.length} сочетаний сайт / протокол`:'';
 for(const h of status.hosts){
   const card=element('article',undefined,'card');
   const title=element('h3',h.host);
   title.append(element('span',labels[h.pool],'badge'));
   card.append(title);
   const returning=fallbackRows.some(f=>f.pool===h.pool&&f.until>Date.now()/1000&&
     (h.host===f.host||f.kind==='scope'&&h.host.endsWith('.'+f.host)));
   const strategy=returning?referenceId:h.strategy;
   const current=element('p',strategyName(strategy),!returning&&h.locked?'good':'');
   const state=returning?'Опорная · временный возврат':strategy===referenceId
     ?(h.trial_active?'Подбор при следующем соединении':h.locked?'Опорная · подтверждена':'Опорная · проверка')
     :(h.locked?'Закреплена':'Подбор');
   current.append(element('span',state,'badge'));
   card.append(current);
   if(status.running&&h.coverage){
     const {samples,unseen,alerts,full,pending}=h.coverage;
     const counts=[`Видимые ответы с данными: ${samples-unseen} из ${samples}`];
     if(h.pool==='tls'&&alerts)counts.push(`Из них отказы TLS: ${alerts}`);
     if(pending)counts.push(`В работе: ${pending}`);
     if(full)counts.push(`Пропущено из-за лимита: ${full}`);
     card.append(element('p',counts.join(' · '),unseen||full?'warn':'muted'));
   }
   const head=element('div',undefined,'stat-line muted');
   head.append(element('span','Стратегия'),element('span','Успех'),element('span','Сбой'),element('span','Непол.'));
   card.append(head);
   const rows=[...h.stats].sort((a,b)=>Number(b.id===referenceId)-Number(a.id===referenceId)
     ||Number(b.id===strategy)-Number(a.id===strategy)||b.ok-a.ok);
   for(const row of rows){
     const line=element('div',undefined,'stat-line');
     line.append(element('strong',observationName(row.id)),element('span',String(row.ok),'good'),
       element('span',String(row.fail),'bad'),element('span',String(row.partial),'muted'));
     card.append(line);
   }
   $('cards').append(card);
 }
 $('events').replaceChildren();
 for(const e of [...status.events].reverse()){
   const followup=['media_gap','media_resumed','media_reset','media_retry'].includes(e.reason);
   const detail=followup?'Через '+(e.ms/1000).toFixed(1)+' с от старта':`${(e.bytes/1024).toFixed(1)} КБ · ${e.ms} мс`;
   const row=element('tr');
   row.append(element('td',new Date(e.at*1000).toLocaleTimeString('ru-RU')),
     element('td',e.host+' · '+labels[e.pool]),element('td',observationName(e.id)),
     element('td',reasons[e.reason]||e.reason,e.reason==='media_resumed'?'good':e.result==='fail'?'bad':e.result==='ok'?'good':'warn'),
     element('td',detail));
   $('events').append(row);
 }
 setButtons();
}
let pendingRead=null;
function staleStatus(message){
 if(check?.start===null)finishVideo('Проверка не началась. Дождитесь свежих данных и повторите. ');
 $('state').textContent='Данные устарели';
 $('state').className='warn';
 $('status-detail').textContent=message;
}
async function refresh(){
 if(busy||pendingRead)return;
 const request=new AbortController();
 pendingRead=request;
 const slow=setTimeout(()=>{
   if(pendingRead===request)staleStatus('Панель ждёт ответ роутера. Ниже показаны предыдущие данные.');
 },15000);
 try{
   const next=await call('orchestratorstatus',{},request);
   if(pendingRead!==request)return;
   status=next;
   render();
 }catch(e){
   if(pendingRead!==request)return;
   staleStatus(e.message==='auth'?errors.auth:'Не удалось обновить состояние. Панель повторит запрос автоматически.');
 }finally{
   clearTimeout(slow);
   if(pendingRead===request)pendingRead=null;
 }
}
async function apply(enable){if(busy)return;busy=true;setButtons();showError('');try{let extra={};if(enable){const chosen=domains();if(!chosen.length||chosen.length>16||selectionCount()<2)throw new Error('invalid_request');extra={selection:JSON.stringify({domains:chosen,choices:selected,reference:catalog.reference.sha256})};}
 if(check?.start===null)finishVideo('Проверка не началась. Дождитесь применения настроек. ');
 if(pendingRead){
   pendingRead.abort();
   pendingRead=null;
 }
 status=await call(enable?'orchestratorstart':'orchestratorstop',extra);render();}catch(e){showError(e.message);}finally{busy=false;setButtons();}}
if (window.top===window && new URLSearchParams(location.search).get('orchestrator')==='1' &&
    !new URLSearchParams(location.search).has('standalone')) {
  location.replace(base.pathname+(base.pathname==='/'?'tools/orchestrator':'#/tools/orchestrator'));
} else {
$('video-check').addEventListener('click',startVideo);
$('start').addEventListener('click',()=>apply(true));$('stop').addEventListener('click',()=>apply(false));
$('automatic').addEventListener('click',()=>setSelection(catalog.default_selection));$('domains').addEventListener('input',renderSelection);
(async()=>{try{const initial=await call('status');csrf=initial.csrf_token;[catalog,status]=await Promise.all([call('orchestratorcatalog'),call('orchestratorstatus')]);for(const p of pools)for(const r of catalog.pools[p])names.set(r.id,r.title);setSelection(status.settings.domains.length?status.settings:catalog.default_selection);render();setInterval(refresh,5000);}catch(e){showError(e.message);$('state').textContent='Нет связи';}})();

}

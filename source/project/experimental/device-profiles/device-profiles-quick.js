'use strict';
try { if (localStorage.getItem('theme') === 'light') document.documentElement.dataset.theme = 'light'; } catch {}
/** Per-device selections stay in memory until the user applies them. */
window.createQuickAssignments = function createQuickAssignments({
  $, state, button, element, request, clone, notice, jobPending, dirty, checkedStatus,
  acceptStatus, perform, activateSaved, randomId, userError, problem, names,
}) {
  const picks = new Map();
  const picker = $('quick-picker');
  const alphabet = new Intl.Collator('ru', { numeric: true, sensitivity: 'base' });
  const clean = text => String(text ?? '').toLocaleLowerCase('ru').replace(/ё/g, 'е').trim();
  const targets = new Map();
  let catalog = [], loaded = false, loading = false, failure = '', signature;
  const title = d => d.name || d.mac || d.addresses[0] || 'Устройство';
  const locked = () => !state.loaded || state.busy || state.stale || jobPending() || !state.runtime?.available;
  const pending = () => picks.size > 0;
  const active = (draft, id) => draft.mode === 'split'
    ? draft.profiles.find(p => p.enabled && p.device_ids.includes(id))?.strategy || 'current'
    : 'current';
  function devices() {
    targets.clear();
    const seen = new Set();
    for (const d of [...state.draft.devices, ...(state.discovery?.devices || [])]) {
      const mac = d.mac.toLowerCase();
      const keys = [d.id, ...(mac ? [mac] : []), ...d.addresses];
      if (keys.some(key => seen.has(key))) continue;
      keys.forEach(key => seen.add(key));
      targets.set(d.id,{ id:d.id, mac, name:title(d), addresses:[...d.addresses] });
    }
  }
  function options() {
    const saved = Object.entries(names()).map(([key,name]) => ({
      key, title:key === 'current' ? 'Общая стратегия' : name,
      source:key === 'current' ? 'Как у остальных устройств' : key === 'stock' ? 'Из поставки NFQWS2' : 'Моя библиотека',
    }));
    return saved.concat(catalog);
  }
  function showChoices() {
    const id = $('quick-target').value;
    const search = clean($('strategy-find').value);
    const matches = options().filter(x => clean([x.title,x.source,x.terms].join(' ')).includes(search));
    const selected = picks.get(id)?.key ?? active(state.draft,id);
    $('quick-count').textContent = loading ? 'Читаем стратегии из пакета…' :
      [failure, !id ? 'Для назначения выберите устройство.' : '', matches.length ? 'Найдено — ' + matches.length : 'Ничего не найдено'].filter(Boolean).join(' ');
    $('quick-options').replaceChildren(...matches.map(x => {
      const item = element('li');
      const action = button('', () => {
        if (!targets.has(id) || locked() || dirty()) return;
        if (x.key === active(state.draft,id)) picks.delete(id);
        else picks.set(id,{...x,device:clone(targets.get(id))});
        $('device-find').value='';
        picker.close();
        sync();
        $('quick-devices').querySelector('[data-pending="true"]')?.focus({preventScroll:true});
      },'quick-option');
      action.append(element('strong','',x.title), element('small','',x.source));
      action.setAttribute('aria-pressed',String(!!id && x.key===selected));
      action.disabled = !id || !!locked() || dirty();
      item.append(action);
      return item;
    }));
  }
  async function load() {
    if(loading || loaded) return;
    loading=true; failure=''; showChoices();
    const responses = await Promise.allSettled([
      request('importcatalog',{source:'package'}),request('importlocalpack')
    ]);
    const provider = responses[0].value?.profiles;
    const pack = responses[1].value;
    const list=[];
    if(Array.isArray(provider)) for (const p of provider) {
      if(!p || typeof p.title!=='string' || !/^[a-z0-9][a-z0-9-]{0,63}$/.test(p.id) || !/^[0-9a-f]{64}$/.test(p.sha256)) continue;
      list.push({key:'provider:'+p.id+':'+p.sha256,title:p.title,source:p.attribution || 'По провайдерам',terms:[p.region,p.provider].join(' ')});
    }
    if(Array.isArray(pack?.entries)) for (const p of pack.entries) {
      if(p?.group!=='presets'|| p.resident || p.unavailable?.length || typeof p.title!=='string'|| !/^[a-f0-9]{24}$/.test(p.id)) continue;
      list.push({key:'pack:'+p.id,title:p.title,source:p.attribution || pack.attribution || 'Из пакета',terms:p.collection});
    }
    catalog=list.sort((a,b)=>alphabet.compare(a.title,b.title));
    loading=false;
    loaded=Array.isArray(provider)&&Array.isArray(pack?.entries);
    if(!loaded) failure='Часть каталога недоступна. Закройте и откройте его повторно.';
    if(picker.open) showChoices();
  }
  function open(id='') {
    const select=$('quick-target');
    select.replaceChildren(new Option('Выберите устройство', ''), ...Array.from(targets,([key,d])=>new Option(title(d)+' · '+(d.addresses[0]||d.mac),key)));
    select.value=id;
    $('strategy-find').value='';
    picker.showModal(); showChoices(); $('strategy-find').focus(); void load();
  }
  function rows() {
    devices();
    const term=clean($('device-find').value);
    const matches=Array.from(targets.values()).filter(d=>clean([d.name,d.mac,...d.addresses].join(' ')).includes(term));
    const list=matches.map(d=>{
      const chosen=picks.get(d.id);
      const current=active(state.draft,d.id);
      const label=chosen?.title || (current==='current' ? 'Общая стратегия' : names()[current] || 'Стратегия недоступна');
      const line=element('li');
      const action=button('',()=>open(d.id),'quick-row');
      const info=element('span');
      info.append(element('strong','',title(d)),element('small','',d.addresses.join(' · ') || d.mac));
      action.dataset.pending=String(!!chosen);
      action.dataset.device=d.id;
      action.append(info,element('span','quick-strategy',label),element('span','quick-arrow','›'));
      line.append(action);return line;
    });
    $('quick-devices').replaceChildren(...(list.length?list:[element('li','empty',term?'Ничего не найдено':'Устройств пока нет. Их можно добавить вручную в «Дополнительно».')]));
  }
  function sync() {
    const blocked=!!locked() || dirty();
    const runtime=state.runtime;
    const changed = runtime?.applied_revision ? runtime.applied_revision!==state.revision : state.draft.mode==='split';
    const running=runtime?.running || runtime?.core_running;
    $('quick-save').disabled=blocked||!pending();
    $('quick-start').disabled=blocked;
    $('quick-start').textContent=running?'Перезапустить NFQWS2':'Запустить NFQWS2';
    $('quick-reset').hidden=!pending(); $('quick-reset').disabled=!!state.busy;
    $('advanced').inert=pending() || !!state.busy;
    $('catalog-load').disabled=!!state.busy;
    $('quick-status').textContent = state.busy || (!state.loaded ? 'Загрузка устройств…' :
      state.stale ? 'Настройки изменились в другой вкладке. Загрузите их повторно.' :
      jobPending()? $('runtime-info').textContent :
      runtime?.job?.state==='failed' && !pending() ? 'Не удалось применить. Откройте «Дополнительно» для подробностей.' :
      !runtime?.available ? 'Сейчас можно только посмотреть каталог.' :
      dirty() ? 'Сохраните изменения в «Дополнительно».' :
      pending() ? 'Изменено устройств — '+picks.size+'. «Применить» сохранит выбор. '+(running?'Перезапуск':'Запуск')+' также сохранит его и включит новые правила.' :
      changed ? 'Назначения сохранены. Для включения '+(running?'перезапустите':'запустите')+' NFQWS2.' :
      running ? 'NFQWS2 работает' : 'NFQWS2 выключен');
    const fingerprint=JSON.stringify([state.draft,state.discovery,names(),Array.from(picks)]);
    if(signature!==fingerprint){signature=fingerprint; rows();}
    if(picker.open) showChoices();
  }
  function assignment(draft,device,key,name) {
    if(active(draft,device.id)===key) return;
    if(draft.mode==='common') {
      // A dormant split setup must not reactivate on unrelated devices.
      for (const profile of draft.profiles) profile.enabled=false;
      draft.mode='split';
    }
    if(!draft.devices.some(x=>x.id===device.id)) draft.devices.push(device);
    for(const profile of draft.profiles) {
      if(profile.enabled)profile.device_ids=profile.device_ids.filter(id=>id!==device.id);
    }
    if(key!=='current') {
      let profile=draft.profiles.find(p=>p.enabled && p.strategy===key);
      if(!profile) {
        profile={id:randomId('profile-'),name:[...name.trim()].slice(0,64).join(''),enabled:true,strategy:key,device_ids:[]};
        draft.profiles.push(profile);
      }
      profile.device_ids.push(device.id);
    }
  }
  async function saveAndRun(start) {
    if(locked()||dirty()||(!pending()&&!start)) return;
    await perform('Проверяем назначения…',async()=>{
      const latest=checkedStatus(await request('deviceprofilesstatus'));
      if(latest.revision!==state.revision){state.stale=true;throw problem('stale_revision');}
      if(!latest.runtime?.available||['running','queued'].includes(latest.runtime.job?.state))throw problem('busy');
      if(pending()){
        const draft=clone(state.draft);
        const savedIds=new Map();
        for(const [id,p] of picks) {
          const d=targets.get(id);
          if(!d || JSON.stringify(d)!==JSON.stringify(p.device))throw userError('Список устройств изменился. Повторите выбор.');
          assignment(draft,d,p.key,p.title);
        }
        // Remove only emptied, previously populated profiles. Preserve unrelated drafts.
        draft.profiles=draft.profiles.filter(p=>p.device_ids.length||!state.draft.profiles.some(old=>old.id===p.id&&old.enabled&&old.device_ids.length));
        if(draft.devices.length>128||draft.profiles.length>16)throw userError('Достигнут предел устройств или профилей. Проверьте раздел «Дополнительно».');
        const used=draft.profiles.filter(p=>p.enabled&&p.device_ids.length && p.strategy!=='current');
        if(!used.length) draft.mode='common';
        // Saving a preset writes to the shared library. Check both limits first.
        const keys=new Set(used.map(p=>p.strategy));
        const packed=[...keys].filter(key=>key.includes(':'));
        const stored=new Set((latest.templates || []).map(row=>row.id).filter(k=>/^saved-[0-9a-f]{16}$/.test(k)));
        if(packed.length+Number(keys.has('stock'))>4 || keys.size-packed.length>4)
          throw problem('runtime_profile_limit');
        const preview=new Map();
        if(keys.size>4 || stored.size+packed.length>8) {
          // A catalog entry may already be assigned by its saved ID. Titles are not unique.
          for(const preset of packed){
            const row=await request('deviceprofilespreset',{preset,check_only:'1'});
            if(!/^saved-[0-9a-f]{16}$/.test(row.id))throw problem('invalid_response');
            preview.set(preset,row.id);
          }
          if(new Set([...keys].map(key=>preview.get(key) || key)).size>4)throw problem('runtime_profile_limit');
          if(new Set([...stored,...preview.values()]).size>8)throw problem('library_limit');
        }
        for(const p of used){
          if(!p.strategy.includes(':'))continue;
          if(!savedIds.has(p.strategy)){
            const row=await request('deviceprofilespreset',{preset:p.strategy});
            if(!/^saved-[0-9a-f]{16}$/.test(row.id))throw problem('invalid_response');
            if(preview.has(p.strategy) && preview.get(p.strategy)!==row.id)throw problem('source_changed');
            savedIds.set(p.strategy,row.id);
          }
          p.strategy=savedIds.get(p.strategy);
        }
        if(new Set(used.map(p=>p.strategy)).size>4)throw problem('runtime_profile_limit');
        const result=checkedStatus(await request('deviceprofilessave',{draft:JSON.stringify(draft),revision:state.revision}));
        acceptStatus(result);
        notice('Выбор сохранён.');
      }
      if(start) await activateSaved(true);
    });
  }
  $('device-find').oninput=rows;
  $('quick-target').onchange=showChoices;
  $('strategy-find').oninput=showChoices;
  $('quick-close').onclick=()=>picker.close();
  $('catalog-load').onclick=()=>open();
  $('quick-reset').onclick=()=>{picks.clear();sync();};
  $('quick-save').onclick=()=>saveAndRun(false);
  $('quick-start').onclick=()=>saveAndRun(true);
  return {sync,pending,clear:()=>picks.clear()};
};

-- Live per-host selection for the stock Zapret 2 execution-plan interface.
-- Only an explicitly scoped profile calls this module. The selected chain stays
-- fixed for the lifetime of a connection; observations affect new connections.
local pools = {tls=true, http=true, quic=true}
local records, pending, events = {}, {}, {}
local host_count, pending_count, dirty, last_flush = 0, 0, 0, 0
local MAX_HOSTS, MAX_PENDING, MAX_EVENTS = 128, 512, 96
local MAX_STRATEGIES, MAX_FILE = 24, 524288
local MAX_TCP_RANGES = 32
local GOOD_TO_LOCK, FAIL_TO_ROTATE = 3, 2
local MAX_COLD_CHOICES, SHARED_AGE = 3, 3600
local FALLBACK_GRACE, FALLBACK_WINDOW, FALLBACK_SECONDS = 20, 90, 180
local MEDIA_WINDOW, MEDIA_SAMPLE_BYTES, MEDIA_QUIC_PACKETS = 15, 8192, 4
local MEDIA_STATE_MARKER='V\tmedia-sample-1'
local state_directory = os.getenv('WRITABLE')
local state_path = state_directory and state_directory .. '/community-orchestrator.tsv'
local active_run, restored_fallbacks = nil, {}
local fallbacks = {tls={},http={},quic={}}
local REFERENCE_ID=string.rep('0',24)
local ACTIVE_SENTINEL='^nfqws2-orchestrator-inactive.invalid'
local reference_scope, reference_pools=nil,{}
local active_hosts={tls={},http={},quic={}}
local set_active
local reasons = {reply=true, sampled=true, complete=true, udp_reply=true, conntrack_delivery=true, rst=true,
    retrans=true, redirect=true, tls_alert=true, silent=true, udp_silent=true,
    throttled=true, partial=true, short=true, strategy_error=true,
    media_gap=true, media_resumed=true, media_reset=true, media_retry=true, media_no_reply=true}

local function valid_id(s)
    return type(s)=='string' and #s==24 and not s:find('[^0-9a-f]')
end

local function valid_run(s)
    return type(s)=='string' and #s==32 and not s:find('[^0-9a-f]')
end

local function valid_host(s)
    if type(s)~='string' or #s<3 or #s>253 or not s:find('%.') or
       not s:find('[a-z]') or s:find('[^a-z0-9.%-]') or s:sub(1,1)=='.' or
       s:sub(-1)=='.' or s:find('..',1,true) then return false end
    for label in s:gmatch('[^.]+') do
        if #label>63 or label:sub(1,1)=='-' or label:sub(-1)=='-' then return false end
    end
    return true
end

local function media_host(pool,host)
    return (pool=='tls' or pool=='quic') and host~='redirector.googlevideo.com' and host~='manifest.googlevideo.com' and
        host:sub(-#'.googlevideo.com')=='.googlevideo.com'
end

-- Rotating Googlevideo server names can point to the same delivery network.
-- Keep the optional a1 route distinct and leave other media names unclassified.
local function media_network(pool,host)
    if not media_host(pool,host) then return nil end
    return host:match('^r?r%d+%-%-%-(sn%-%w[%w%-]*)%.googlevideo%.com$') or
        host:match('^r?r%d+%-%-%-(sn%-%w[%w%-]*%.a1)%.googlevideo%.com$')
end

local function now()
    return clock_getfloattime()
end

local function safe_number(value, maximum)
    local n=tonumber(value)
    if not n or n<0 or n>maximum or n~=math.floor(n) then return nil end
    return n
end

local function key(pool, host)
    return pool .. '\t' .. host
end

local function mark_dirty()
    dirty=dirty+1
end

local function prune_host()
    if host_count<MAX_HOSTS then return true end
    local oldest, stamp
    for k,h in pairs(records) do
        if not h.active or h.active==0 then
            if not stamp or h.seen<stamp then oldest,stamp=k,h.seen end
        end
    end
    if not oldest then return false end
    if set_active and not set_active(records[oldest],false) then return false end
    records[oldest]=nil;host_count=host_count-1;mark_dirty()
    return true
end

local function record(pool, host, stamp)
    local k=key(pool,host)
    if not records[k] then
        if not prune_host() then return nil end
        records[k]={pool=pool,host=host,stats={},seen=math.floor(stamp),good=0,bad=0,locked=false}
        host_count=host_count+1
    end
    return records[k]
end

local function stat(h, id)
    if h.stats[id] then return h.stats[id] end
    local count,oldest,stamp=0,nil,nil
    for k,v in pairs(h.stats) do
        count=count+1
        if k~=h.current and (not stamp or v.at<stamp) then oldest,stamp=k,v.at end
    end
    if count>=MAX_STRATEGIES and oldest then h.stats[oldest]=nil end
    h.stats[id]={ok=0,fail=0,partial=0,at=0,ms=0,bytes=0}
    return h.stats[id]
end

local function load_state()
    if not state_path then return end
    local f=io.open(state_path,'rb');if not f then return end
    local data=f:read(MAX_FILE+1);f:close()
    local header='NFQWS2-ORCH-1\n'
    if type(data)~='string' or #data>MAX_FILE or data:sub(1,#header)~=header then return end
    local stamp=math.floor(now() or 0)
    local old_media_sample=not data:find('\n'..MEDIA_STATE_MARKER..'\n',1,true)
    -- A records are telemetry only. load_active reads the current run's files.
    for line in data:gmatch('[^\n]+') do
        local kind,pool,host,choice,lock,good,bad,seen=line:match('^(H)\t([a-z]+)\t([^\t]+)\t([^\t]+)\t([01])\t(%d+)\t(%d+)\t(%d+)$')
        if kind and pools[pool] and valid_host(host) and valid_id(choice) and
           safe_number(good,1000000) and safe_number(bad,1000000) and safe_number(seen,stamp+60) and
           tonumber(seen)>=stamp-2592000 and host_count<MAX_HOSTS then
            local h=record(pool,host,tonumber(seen));h.current=choice;h.locked=lock=='1'
            h.good=tonumber(good);h.bad=tonumber(bad)
            if old_media_sample and media_host(pool,host) then h.locked=false;h.good=0;mark_dirty() end
        else
            local sk,sp,sh,id,ok,fail,partial,at,ms,bytes=line:match('^(S)\t([a-z]+)\t([^\t]+)\t([^\t]+)\t(%d+)\t(%d+)\t(%d+)\t(%d+)\t(%d+)\t(%d+)$')
            local h=sk and records[key(sp,sh)]
            if h and valid_id(id) and safe_number(ok,1000000) and safe_number(fail,1000000) and
               safe_number(partial,1000000) and safe_number(at,stamp+60) and safe_number(ms,600000) and safe_number(bytes,16777216) then
                local v=stat(h,id);v.ok=tonumber(ok);v.fail=tonumber(fail);v.partial=tonumber(partial)
                v.at=tonumber(at);v.ms=tonumber(ms);v.bytes=tonumber(bytes)
                -- Older CDN observations could become successes on the
                -- handshake alone. Keep them as inconclusive observations.
                if old_media_sample and media_host(sp,sh) then
                    v.partial=math.min(1000000,v.partial+v.ok);v.ok=0;mark_dirty()
                end
            else
                local ek,et,ep,eh,ei,eo,er,em,eb=line:match('^(E)\t(%d+)\t([a-z]+)\t([^\t]+)\t([^\t]+)\t([a-z]+)\t([a-z_]+)\t(%d+)\t(%d+)$')
                if ek and pools[ep] and valid_host(eh) and valid_id(ei) and reasons[er] and
                   (eo=='ok' or eo=='fail' or eo=='partial') and safe_number(et,stamp+60) and
                   safe_number(em,600000) and safe_number(eb,16777216) and #events<MAX_EVENTS then events[#events+1]=line end
                local run,pool,host,kind,until_at=line:match('^F\t([a-f0-9]+)\t([a-z]+)\t([^\t]+)\t([a-z]+)\t(%d+)$')
                if valid_run(run) and pools[pool] and valid_host(host) and (kind=='host' or kind=='scope') and
                   safe_number(until_at,stamp+FALLBACK_SECONDS+60) and tonumber(until_at)>stamp and #restored_fallbacks<MAX_HOSTS then
                    restored_fallbacks[#restored_fallbacks+1]={run=run,pool=pool,host=host,kind=kind,until_at=tonumber(until_at)}
                end
            end
        end
    end
end

-- A separate bounded journal for a browser's two-minute video check.
-- Keep raw source addresses in memory only. Device numbers are never reused.
local video_rows, clients, serial, cursor, epoch = {}, {}, 0, 0, nil
local function video_client(dis)
    local address=dis.ip and dis.ip.ip_src or (dis.ip6 and dis.ip6.ip6_src)
    if type(address)~='string' or (#address~=4 and #address~=16) then return end
    if clients[address] then return clients[address] end
    if serial>=2147483647 then return end
    if serial>=128 then
        local oldest=serial-127
        clients[clients[oldest]]=nil
        clients[oldest]=nil
    end
    serial=serial+1
    local suffix=#address==4 and '.'..address:byte(4) or string.format(':%x',address:byte(15)*256+address:byte(16))
    local device=serial..suffix
    clients[address]=device
    clients[serial]=address
    return device
end

local function video_event(c,stamp,reason)
    if not c.device or not active_run or c.host.run~=active_run then return end
    if #video_rows>=MAX_EVENTS then table.remove(video_rows,1) end
    cursor=cursor+1
    video_rows[#video_rows+1]=table.concat({'M',c.host.pool,c.host.host,cursor,math.floor(stamp),c.device,c.stream,reason},'	')
    mark_dirty()
end

local function flush_state()
    if not state_path or dirty==0 then return end
    local lines={'NFQWS2-ORCH-1',MEDIA_STATE_MARKER}
    for _,h in pairs(records) do
        if valid_id(h.current) then
            lines[#lines+1]=table.concat({'H',h.pool,h.host,h.current,h.locked and 1 or 0,h.good,h.bad,h.seen},'\t')
            for id,v in pairs(h.stats) do
                lines[#lines+1]=table.concat({'S',h.pool,h.host,id,v.ok,v.fail,v.partial,v.at,v.ms,v.bytes},'\t')
            end
        end
    end
    for _,event in ipairs(events) do lines[#lines+1]=event end
    if active_run then
        for pool,hosts in pairs(active_hosts) do
            for host in pairs(hosts) do
                lines[#lines+1]=table.concat({'A',pool,host,active_run},'\t')
            end
        end
        for pool,entries in pairs(fallbacks) do
            for _,entry in pairs(entries) do
                lines[#lines+1]=table.concat({'F',active_run,pool,entry.host,entry.kind,entry.until_at},'\t')
            end
        end
    end
    local data=table.concat(lines,'\n')..'\n'
    -- A full snapshot must still preserve the original outcomes and journal.
    if active_run then
        local extra={}
        for _,h in pairs(records) do
            -- Session diagnostics only. Never restore these as strategy evidence.
            if h.coverage and h.run==active_run then
                local v=h.coverage
                extra[#extra+1]=table.concat({'D',h.pool,h.host,active_run,v.samples,v.unseen,v.alerts,v.full,h.active},'\t')
            end
        end
        if epoch then
            extra[#extra+1]=table.concat({'V2',active_run,epoch,cursor},'\t')
            for _,row in ipairs(video_rows) do extra[#extra+1]=row end
        end
        if #extra>0 then
            local details=table.concat(extra,'\n')..'\n'
            if #data+#details<=MAX_FILE then data=data..details end
        end
    end
    if #data>MAX_FILE then return end
    local temp=state_path..'.tmp'
    local f=io.open(temp,'wb');if not f then return end
    local saved=f:write(data);local closed=f:close()
    if saved and closed and os.rename(temp,state_path) then dirty=0 end
end

local function candidates(desync)
    local ordered,known={},{}
    for _,instance in ipairs(desync.plan or {}) do
        local id=instance.arg.strategy
        if not valid_id(id) then return {},{} end
        if not known[id] then
            if #ordered>=MAX_STRATEGIES then return {},{} end
            ordered[#ordered+1]=id;known[id]=true
        end
    end
    return ordered,known
end

-- Related names such as the changing googlevideo CDN hosts share a hint,
-- while each exact hostname still earns its own observations and lock.
local function scope_host(host, scope)
    local best=host
    local length=0
    if type(scope)~='string' or #scope>4096 then return best,false end
    for domain in scope:gmatch('[^,]+') do
        if valid_host(domain) and #domain>length and
           (host==domain or host:sub(-#domain-1)=='.'..domain) then
            best,length=domain,#domain
        end
    end
    return best,length>0
end

local function observation_group(h)
    local network=media_network(h.pool,h.host)
    return key(h.pool,h.scope)..(network and '\t'..network or ''),network
end

local function matches(host, entry)
    return host==entry.host or (entry.kind=='scope' and host:sub(-#entry.host-1)=='.'..entry.host)
end

local function fallback_key(host,kind)
    return (kind=='host' and '^' or '')..host
end

local function write_fallback(pool)
    if not state_directory or not active_run then return false end
    local path=state_directory..'/fallback-'..active_run..'-'..pool..'.list'
    -- Only selected protocol files exist. The timer never opens arbitrary paths.
    local existing=io.open(path,'rb');if not existing then return false end;existing:close()
    local names={}
    for name in pairs(fallbacks[pool]) do names[#names+1]=name end
    table.sort(names)
    local temp=path..'.tmp'
    local f=io.open(temp,'wb');if not f then return false end
    local ok=f:write(#names>0 and table.concat(names,'\n')..'\n' or '')
    local closed=f:close()
    return ok and closed and os.rename(temp,path) and true or false
end

local function active_file(pool)
    return state_directory..'/active-'..active_run..'-'..pool..'.list'
end

local function write_active(pool)
    if not reference_scope or not reference_pools[pool] then return false end
    local path=active_file(pool)
    local existing=io.open(path,'rb');if not existing then return false end;existing:close()
    local names={ACTIVE_SENTINEL}
    for host in pairs(active_hosts[pool]) do names[#names+1]='^'..host end
    table.sort(names)
    local temp=path..'.tmp'
    local f=io.open(temp,'wb');if not f then return false end
    local ok=f:write(table.concat(names,'\n')..'\n');local closed=f:close()
    return ok and closed and os.rename(temp,path) and true or false
end

set_active=function(h,enabled)
    if not reference_scope or not reference_pools[h.pool] then return not enabled end
    local entries=active_hosts[h.pool]
    if (entries[h.host]~=nil)==enabled then return true end
    if enabled then
        local _,selected=scope_host(h.host,reference_scope)
        if not selected then return false end
        local count=0
        for _,group in pairs(active_hosts) do for _ in pairs(group) do count=count+1 end end
        if count>=MAX_HOSTS then return false end
    end
    local old=entries[h.host];entries[h.host]=enabled and true or nil
    if not write_active(h.pool) then entries[h.host]=old;return false end
    mark_dirty();return true
end

local function load_active(pool)
    local f=io.open(active_file(pool),'rb');if not f then return end
    local raw=f:read(65537);f:close();reference_pools[pool]=true
    if type(raw)=='string' and #raw<=65536 then
        for line in raw:gmatch('[^\n]+') do
            local host=line:match('^%^(.+)$')
            if valid_host(host) and line~=ACTIVE_SENTINEL and records[key(pool,host)] then
                local _,selected=scope_host(host,reference_scope)
                if selected then active_hosts[pool][host]=true end
            end
        end
    end
    if not write_active(pool) then error('orchestrator activation storage unavailable') end
end

function community_orchestrator_begin(run,scope)
    if not valid_run(run) or not state_directory then error('invalid orchestrator run') end
    active_run=run
    video_rows,clients,serial,cursor,epoch={},{},0,0,math.floor(now()*1000)
    reference_scope=type(scope)=='string' and #scope>0 and #scope<=4096 and scope or nil
    reference_pools={};active_hosts={tls={},http={},quic={}}
    for _,entry in ipairs(restored_fallbacks) do
        if entry.run==run then fallbacks[entry.pool][fallback_key(entry.host,entry.kind)]=entry end
    end
    restored_fallbacks={}
    for pool in pairs(pools) do
        local path=state_directory..'/fallback-'..run..'-'..pool..'.list'
        local f=io.open(path,'rb')
        if f then f:close();if not write_fallback(pool) then error('orchestrator fallback storage unavailable') end end
        if reference_scope then load_active(pool) end
    end
    mark_dirty()
end

local function reset_trial(h)
    h.failed_ids={};h.failures=0;h.trial_started=nil;h.last_failure=nil
end

local function reset_reference(h)
    h.reference_failures=0;h.reference_started=nil;h.reference_last_failure=nil
end

local function recent_reference_trial(h,stamp)
    return reference_scope and h.run==active_run and reference_pools[h.pool] and
        h.reference_started and h.reference_last_failure and stamp>=h.reference_last_failure and
        stamp-h.reference_started>=FALLBACK_GRACE and stamp-h.reference_started<=FALLBACK_WINDOW
end

local function activate_reference_trial(h)
    if not active_hosts[h.pool][h.host] and set_active(h,true) then
        h.good=0;h.bad=0;h.locked=false;mark_dirty()
    end
end

local function consider_reference(h,stamp)
    if recent_reference_trial(h,stamp) and (h.reference_failures or 0)>=3 then activate_reference_trial(h) end
end

-- Rotating CDN names can distribute reference failures, too. Admit only
-- the observed failing exact hosts, and keep working siblings on reference.
local function consider_reference_groups(stamp)
    if not reference_scope then return end
    local groups={}
    for _,h in pairs(records) do
        if recent_reference_trial(h,stamp) and h.scope and h.scope~=h.host and (h.reference_failures or 0)>=2 then
            local k,network=observation_group(h)
            local group=groups[k]
            if not group then group={pool=h.pool,scope=h.scope,network=network,hosts={},failures=0};groups[k]=group end
            group.hosts[#group.hosts+1]=h;group.failures=group.failures+h.reference_failures
        end
    end
    for _,group in pairs(groups) do
        if #group.hosts>=2 and group.failures>=6 then
            local healthy=false
            for _,h in pairs(records) do
                if h.pool==group.pool and h.run==active_run and scope_host(h.host,group.scope)==group.scope and
                   (not group.network or media_network(h.pool,h.host)==group.network) and
                   h.reference_last_ok and stamp-h.reference_last_ok<=FALLBACK_WINDOW then healthy=true;break end
            end
            if not healthy then for _,h in ipairs(group.hosts) do activate_reference_trial(h) end end
        end
    end
end

local function add_fallback(pool,host,kind,stamp)
    if not active_run or not valid_host(host) then return false end
    local entries=fallbacks[pool];local name=fallback_key(host,kind)
    for _,entry in pairs(entries) do
        if matches(host,entry) and (kind=='host' or entry.kind=='scope') then return false end
    end
    local count=0
    for _,group in pairs(fallbacks) do for _ in pairs(group) do count=count+1 end end
    if count>=MAX_HOSTS then return false end
    entries[name]={host=host,kind=kind,until_at=math.floor(stamp+FALLBACK_SECONDS)}
    if not write_fallback(pool) then entries[name]=nil;return false end
    mark_dirty();return true
end

local function recent_trial(h,stamp)
    return active_run and h.run==active_run and h.trial_started and h.last_failure and
        stamp-h.trial_started>=FALLBACK_GRACE and stamp>=h.last_failure and stamp-h.last_failure<=FALLBACK_WINDOW
end

local function distinct_failures(h)
    local count=0
    for _ in pairs(h.failed_ids or {}) do count=count+1 end
    return count
end

local function recent_scope_success(pool,group,stamp,network)
    for _,h in pairs(records) do
        if h.pool==pool and h.run==active_run and scope_host(h.host,group)==group and
           (not network or media_network(pool,h.host)==network) and
           h.last_ok and stamp-h.last_ok<=FALLBACK_WINDOW then return true end
    end
    return false
end

local function consider_fallback(h,stamp)
    if not recent_trial(h,stamp) or (h.failures or 0)<3 or
       distinct_failures(h)<math.min(3,h.trial_choices or 1) then return end
    local group=h.scope
    if not add_fallback(h.pool,h.host,'host',stamp) then return end
    -- Changing CDN names may exhibit the same failure. Use a scoped fallback
    -- only after distinct hosts failed and there is no recent working sibling.
    if type(group)~='string' or group==h.host then return end
    -- A delivery network can fail independently of the rest of Googlevideo.
    -- Its observed hosts can fall through individually.
    if media_network(h.pool,h.host) then return end
    local affected=0
    for _,entry in pairs(fallbacks[h.pool]) do
        if entry.kind=='host' and entry.host~=group and scope_host(entry.host,group)==group and
           not media_network(h.pool,entry.host) then affected=affected+1 end
    end
    if affected<2 or recent_scope_success(h.pool,group,stamp) then return end
    add_fallback(h.pool,group,'scope',stamp)
end

-- Rotating CDN names may split failed trials across hosts. Require at least
-- the same total number of failures as two individual fallbacks, diverse
-- candidates on each host, and recent evidence within one evaluation window.
local function consider_distributed_fallbacks(stamp)
    if not active_run then return end
    local groups={}
    for _,h in pairs(records) do
        if recent_trial(h,stamp) and stamp-h.trial_started<=FALLBACK_WINDOW and
           h.scope and h.scope~=h.host and distinct_failures(h)>=2 then
            local k,network=observation_group(h)
            local group=groups[k]
            if not group then
                group={pool=h.pool,scope=h.scope,network=network,hosts={},failures=0,ids={}}
                groups[k]=group
            end
            group.hosts[#group.hosts+1]=h.host
            group.failures=group.failures+h.failures
            for id in pairs(h.failed_ids) do group.ids[id]=true end
        end
    end
    for _,group in pairs(groups) do
        if #group.hosts>=2 and group.failures>=6 then
            local count=0
            for _ in pairs(group.ids) do count=count+1 end
            if count>=3 and not recent_scope_success(group.pool,group.scope,stamp,group.network) then
                if group.network then
                    for _,host in ipairs(group.hosts) do add_fallback(group.pool,host,'host',stamp) end
                else
                    add_fallback(group.pool,group.scope,'scope',stamp)
                end
            end
        end
    end
end

local function expire_fallbacks(stamp)
    if not active_run then return end
    for pool,entries in pairs(fallbacks) do
        local expired={}
        for name,entry in pairs(entries) do
            if stamp>=entry.until_at then expired[name]=entry;entries[name]=nil end
        end
        if next(expired) then
            if write_fallback(pool) then
                for _,h in pairs(records) do
                    if h.pool==pool then for _,entry in pairs(expired) do if matches(h.host,entry) then reset_trial(h);break end end end
                end
                mark_dirty()
            else for name,entry in pairs(expired) do entries[name]=entry end end
        end
    end
end

local function shared_choice(h, ordered, scope, stamp)
    local group=scope_host(h.host,scope)
    local delivery_network=media_network(h.pool,h.host)
    local recent={}
    for _,event in ipairs(events) do
        local at,pool,host,id,outcome=event:match('^E\t(%d+)\t([^\t]+)\t([^\t]+)\t([^\t]+)\t([^\t]+)\t')
        at=tonumber(at)
        if at and stamp>=at and stamp-at<=SHARED_AGE and pool==h.pool and host~=h.host and
           (outcome=='ok' or outcome=='fail') then
            local stats=recent[host]
            if not stats then stats={};recent[host]=stats end
            local v=stats[id]
            if not v then v={ok=0,fail=0};stats[id]=v end
            v[outcome]=v[outcome]+1
        end
    end
    local sibling, network, same_delivery_network={},{},{}
    for host,stats in pairs(recent) do
        local related=scope_host(host,scope)==group
        local same_network=related and delivery_network and media_network(h.pool,host)==delivery_network
        for id,v in pairs(stats) do
            -- Bound the weight of each host during a burst of requests.
            local total=v.ok+v.fail
            local weight=math.min(4,total)/total
            local function add(rows)
                local r=rows[id]
                if not r then r={ok=0,fail=0,hosts=0};rows[id]=r end
                r.ok=r.ok+v.ok*weight;r.fail=r.fail+v.fail*weight;r.hosts=r.hosts+1
            end
            add(network)
            if related then add(sibling) end
            if same_network then add(same_delivery_network) end
        end
    end
    local function best(rows, required_hosts, required_ok)
        local id,score,count
        for _,candidate in ipairs(ordered) do
            local r=rows[candidate]
            if r and r.hosts>=required_hosts and r.ok>=required_ok and r.ok>=3*r.fail then
                local value=(r.ok+1)/(r.ok+r.fail+2)
                if not id or value>score or (value==score and r.ok>count) then
                    id,score,count=candidate,value,r.ok
                end
            end
        end
        return id
    end
    return best(same_delivery_network,1,3) or best(sibling,1,3) or best(network,3,6) or ordered[1]
end

-- During a cold burst, try up to three distinct chains on separate
-- connections instead of spending every request on the same unproven chain.
local function connection_choice(h, ordered)
    if h.locked or (h.active or 0)==0 then return h.current end
    local preferred=h.stats[h.current]
    if preferred and preferred.ok>preferred.fail then return h.current end
    local inflight={};local count=0
    for c in pairs(pending) do
        if c.host==h and not inflight[c.id] then inflight[c.id]=true;count=count+1 end
    end
    if not inflight[h.current] or count>=MAX_COLD_CHOICES then return h.current end
    for _,id in ipairs(ordered) do
        local v=h.stats[id]
        if not inflight[id] and v and v.ok>v.fail then return id end
    end
    for _,id in ipairs(ordered) do
        local v=h.stats[id]
        if not inflight[id] and (not v or v.fail==0) then return id end
    end
    return h.current
end

-- After a repeated failure, prefer a chain already successful on this host.
-- Then explore untried chains and finally compare previously tried ones.
local function alternate(h, ordered, current)
    local proven,rate
    for _,id in ipairs(ordered) do
        local v=h.stats[id]
        if id~=current and v and v.ok>v.fail then
            local score=(v.ok+1)/(v.ok+v.fail+2)
            if not proven or score>rate then proven,rate=id,score end
        end
    end
    if proven then return proven end
    local best,best_score,best_time
    for _,id in ipairs(ordered) do
        if id~=current then
            local v=h.stats[id]
            if not v or v.ok+v.fail==0 then return id end
            local score=(v.ok+1)/(v.ok+v.fail+2)
            if not best or score>best_score or (score==best_score and v.at<best_time) then
                best,best_score,best_time=id,score,v.at
            end
        end
    end
    return best or current
end

local function log_event(h, id, outcome, reason, stamp, ms, bytes)
    if not reasons[reason] then return end
    if #events>=MAX_EVENTS then table.remove(events,1) end
    events[#events+1]=table.concat({'E',math.floor(stamp),h.pool,h.host,id,outcome,reason,ms,bytes},'\t')
end

local function reference_outcome(h,c,outcome,stamp)
    if h.run~=active_run then return end
    if outcome=='ok' then
        reset_reference(h);h.reference_last_ok=stamp
        if set_active(h,false) then
            h.current=REFERENCE_ID;h.good=0;h.bad=0;h.locked=true;reset_trial(h)
        end
    elseif outcome=='fail' and (not h.reference_last_ok or c.started>h.reference_last_ok) then
        if not h.reference_started or stamp-h.reference_started>FALLBACK_WINDOW then
            reset_reference(h);h.reference_started=c.started
        end
        h.reference_failures=h.reference_failures+1;h.reference_last_failure=stamp
        if not active_hosts[h.pool][h.host] then h.current=REFERENCE_ID;h.locked=false end
        consider_reference(h,stamp)
    end
end

local function observed_bytes(c)
    -- A single unpositioned payload is a lower bound, but it may overlap any
    -- positioned data. Never add it to the measured union.
    return math.max(c.received or 0,c.untracked_reply_bytes or 0)
end

local function record_untracked_reply(c,length)
    c.untracked_reply_bytes=math.max(c.untracked_reply_bytes or 0,length)
end

local function record_tcp_reply(c,sequence,length)
    if type(sequence)~='number' or sequence~=math.floor(sequence) or sequence<1 or sequence+length>4294967296 then
        record_untracked_reply(c,length)
        return
    end

    -- Maintain a bounded, sorted union of actual captured TCP payload ranges.
    -- Merge overlaps and adjacent ranges, including out-of-order arrivals.
    local ranges=c.reply_ranges or {}
    c.reply_ranges=ranges
    local first,last=sequence,sequence+length
    local i=1
    while i<=#ranges and ranges[i][2]<first do i=i+1 end
    local insert_at=i
    local old_bytes=0
    while i<=#ranges and ranges[i][1]<=last do
        local range=ranges[i]
        first=math.min(first,range[1])
        last=math.max(last,range[2])
        old_bytes=old_bytes+range[2]-range[1]
        i=i+1
    end
    if i==insert_at then
        if #ranges>=MAX_TCP_RANGES then
            record_untracked_reply(c,length)
            return
        end
        table.insert(ranges,insert_at,{first,last})
    else
        ranges[insert_at]={first,last}
        for j=i-1,insert_at+1,-1 do table.remove(ranges,j) end
    end
    c.received=c.received+last-first-old_bytes
end

local function complete_tcp_sample(c)
    local ranges=c.reply_ranges
    return not c.untracked_reply_bytes and ranges and #ranges==1 and ranges[1][1]==1
end

local function media_sample_ready(c)
    if c.host.pool=='quic' then
        return (c.media_reply_bytes or 0)>=MEDIA_SAMPLE_BYTES and (c.media_replies or 0)>=MEDIA_QUIC_PACKETS
    end
    return c.received>=MEDIA_SAMPLE_BYTES
end

local function observation_window(c)
    return media_host(c.host.pool,c.host.host) and MEDIA_WINDOW or 5
end

local function record_outcome(c,outcome,reason,stamp,bytes)
    local h=c.host
    local row=stat(h,c.id)
    row[outcome]=math.min(1000000,row[outcome]+1)
    row.at=math.floor(stamp);row.ms=math.min(600000,math.max(0,math.floor((stamp-c.started)*1000)))
    row.bytes=math.min(16777216,bytes);h.seen=row.at
    row.observation_version=(row.observation_version or 0)+1
    c.outcome,c.outcome_row,c.outcome_version=outcome,row,row.observation_version
    c.sample_bytes=row.bytes
    video_event(c,stamp,reason)
    log_event(h,c.id,outcome,reason,stamp,row.ms,row.bytes)
    if c.reference then
        reference_outcome(h,c,outcome,stamp);mark_dirty();return
    end
    if reference_scope and not active_hosts[h.pool][h.host] then mark_dirty();return end
    if active_run and h.run==active_run then
        if outcome=='ok' then reset_trial(h);h.last_ok=stamp
        elseif outcome=='fail' then
            if not h.trial_started or stamp-(h.last_failure or h.trial_started)>FALLBACK_WINDOW then
                reset_trial(h);h.trial_started=math.max(c.started,h.last_ok or c.started)
            end
            h.failed_ids[c.id]=true;h.failures=h.failures+1;h.last_failure=stamp;h.trial_choices=#c.ordered
            consider_fallback(h,stamp)
        end
    end
    if c.id==h.current then
        if outcome=='ok' then
            h.good=math.min(1000000,h.good+1);h.bad=0
            if h.good>=GOOD_TO_LOCK then h.locked=true end
        elseif outcome=='fail' then
            h.good=0;h.bad=math.min(1000000,h.bad+1)
            if h.bad>=FAIL_TO_ROTATE then
                h.locked=false;h.current=alternate(h,c.ordered,c.id);h.bad=0
            end
        end
    elseif not h.locked and outcome=='ok' and row.ok>=2 and row.fail==0 then
        local current=h.stats[h.current]
        if not current or current.ok==0 then
            h.current=c.id;h.good=1;h.bad=0
        end
    end
    mark_dirty()
end

-- Count the initial sample once. Later kernel confirmations never change
-- packet visibility. A reply requires a payload, not just a TCP ACK.
local function finish(c,outcome,reason,stamp,delivery_bytes)
    if c.finished then return end
    c.finished=true
    local h=c.host
    local admitted=pending[c]
    if admitted then pending[c]=nil;pending_count=pending_count-1 end
    if active_run and h.run==active_run then
        local v=h.coverage
        if not admitted then
            v.full=math.min(1000000,v.full+1)
        elseif v.samples<1000000 then
            v.samples=v.samples+1
            if c.replies==0 then v.unseen=v.unseen+1 end
            if reason=='tls_alert' then v.alerts=v.alerts+1 end
        end
    end
    h.active=math.max(0,(h.active or 1)-1)
    local bytes=delivery_bytes or (media_host(h.pool,h.host) and h.pool=='quic' and (c.media_reply_bytes or 0) or observed_bytes(c))
    c.reply_ranges=nil
    record_outcome(c,outcome,reason,stamp,bytes)
end

local function watch_connection(c,stamp)
    local h=c.host
    if active_run and not h.coverage then
        h.coverage={samples=0,unseen=0,alerts=0,full=0}
    end
    h.active=(h.active or 0)+1
    if pending_count<MAX_PENDING then
        pending[c]=true;pending_count=pending_count+1
        if active_run then mark_dirty() end
    else
        finish(c,'partial','partial',stamp)
    end
end

-- Sustained two-way traffic beyond the initial packet window can resolve an
-- inconclusive observation. One connection still contributes at most one
-- successful outcome, and a later failure has priority over earlier traffic.
local function confirm_media_delivery(c,stamp,bytes)
    local h=c.host
    if c.late_accounted or c.media_closed or c.outcome=='fail' or records[key(h.pool,h.host)]~=h or
       h.run~=active_run or stamp<c.started or not media_host(h.pool,h.host) then return end
    local failure=c.reference and h.reference_last_failure or h.last_failure
    if failure and failure>=c.started then return end
    if reference_scope then
        local active=active_hosts[h.pool][h.host]
        if (c.reference and active) or (not c.reference and not active) then return end
    end
    c.late_accounted=true
    c.sample_bytes=math.max(bytes,c.sample_bytes or 0)
    if not c.finished then
        finish(c,'ok','conntrack_delivery',stamp,bytes)
        return
    end
    local row=h.stats[c.id]
    if not row or row~=c.outcome_row or row.observation_version~=c.outcome_version then return end
    if c.outcome=='partial' and row.partial>0 then
        row.partial=row.partial-1
        record_outcome(c,'ok','conntrack_delivery',stamp,bytes)
    elseif c.outcome=='ok' then
        -- Preserve the initial sample and counters. The later positive signal
        -- is diagnostic evidence about the same connection.
        local ms=math.min(600000,math.max(0,math.floor((stamp-c.started)*1000)))
        video_event(c,stamp,'conntrack_delivery')
        log_event(h,c.id,'ok','conntrack_delivery',stamp,ms,math.min(16777216,bytes))
        mark_dirty()
    end
end

local function watch_media(desync,c,stamp)
    if not media_host(c.host.pool,c.host.host) then return end
    -- The packet journal also works on kernels without conntrack counters.
    if active_run and desync.outgoing and desync.dis then
        c.device=video_client(desync.dis)
        c.stream=cursor+1
        video_event(c,stamp,'start')
    end
    if type(community_orchestrator_media_track)=='function' then
        pcall(community_orchestrator_media_track,desync,c,stamp)
    end
end

-- Follow-up events describe transport after the initial sample. A player
-- can prefetch, seek, close a segment, or cancel a redundant request. Never
-- turn these observations into additional trials or strategy failures.
local function media_note(c,stamp,reason,bytes)
    local h=c.host
    if stamp<c.started or stamp-c.started>300 or c.media_closed or c.outcome=='fail'
       or h.run~=active_run or records[key(h.pool,h.host)]~=h or not media_host(h.pool,h.host) then return end
    if reason=='media_reset' or reason=='media_retry' then c.media_closed=true end
    -- Several snapshots and the packet path may describe the same request.
    -- Keep the byte total of this connection, independent of newer sessions.
    c.sample_bytes=math.max(c.sample_bytes or 0,bytes)
    video_event(c,stamp,reason)
    log_event(h,c.id,'partial',reason,stamp,math.floor((stamp-c.started)*1000),math.min(16777216,c.sample_bytes))
    mark_dirty()
end

local function deadline(c,stamp)
    if media_host(c.host.pool,c.host.host) then
        if media_sample_ready(c) then finish(c,'ok','sampled',stamp)
        elseif c.replies>0 then finish(c,'partial','short',stamp)
        elseif not c.reply_path_known then finish(c,'partial','media_no_reply',stamp)
        else finish(c,'partial','partial',stamp) end
    elseif c.host.pool=='quic' then
        -- Silence alone is inconclusive without the explicit retry detector.
        if c.replies>=2 then finish(c,'ok','udp_reply',stamp)
        else finish(c,'partial',c.replies==0 and 'partial' or 'short',stamp) end
    elseif c.received>=4096 then finish(c,'ok','sampled',stamp)
    elseif c.untracked_reply_bytes then finish(c,'partial','partial',stamp)
    elseif c.received>0 then finish(c,'partial','short',stamp)
    else
        -- A TCP silence is meaningful only if we can see the reply path.
        -- An incomplete capture (for example during a network rebind) must
        -- not convince the orchestrator to discard a working strategy.
        if c.reply_path_known then finish(c,'fail','silent',stamp)
        else finish(c,'partial','partial',stamp) end
    end
end

local function tick()
    local stamp=now()
    if not stamp then return end
    if type(community_orchestrator_media_tick)=='function' then
        pcall(community_orchestrator_media_tick,stamp,confirm_media_delivery,media_note)
    end
    for c in pairs(pending) do
        if stamp<c.started or stamp-c.started>60 then finish(c,'partial','partial',stamp)
        elseif stamp>=c.started+observation_window(c) then deadline(c,stamp) end
    end
    expire_fallbacks(stamp)
    for _,h in pairs(records) do consider_reference(h,stamp);consider_fallback(h,stamp) end
    consider_reference_groups(stamp)
    consider_distributed_fallbacks(stamp)
    if stamp-last_flush>=5 then flush_state();last_flush=stamp end
end

local function observe(desync,c,stamp)
    if c.finished then
        if not c.media_closed and c.outcome~='fail' and stamp>=c.started and stamp-c.started<=300
           and media_host(c.host.pool,c.host.host) then
            local tcp=desync.dis.tcp
            if tcp and bitand(tcp.th_flags,TH_RST)~=0 then
                media_note(c,stamp,'media_reset',c.sample_bytes)
            elseif desync.outgoing and standard_failure_detector(desync,c) then
                media_note(c,stamp,'media_retry',c.sample_bytes)
            end
        end
        return
    end
    if stamp<c.started then finish(c,'partial','partial',stamp);return end
    local payload=desync.dis.payload or ''
    local media=media_host(c.host.pool,c.host.host)
    if not desync.outgoing then c.reply_path_known=true end
    if not desync.outgoing and #payload>0 then
        c.replies=c.replies+1
        if not c.first_reply then c.first_reply=stamp end
        if desync.dis.tcp then
            record_tcp_reply(c,pos_get(desync,'s'),#payload)
            if c.host.pool=='tls' and observed_bytes(c)<4096 and #payload>=7 and payload:byte(1)==21 and payload:byte(2)==3 and payload:byte(6)==2 then
                finish(c,'fail','tls_alert',stamp);return
            end
            if c.received>=65536 then
                -- Gaps in capture can conceal a faster transfer.
                if media or stamp-c.first_reply<=4 then finish(c,'ok','complete',stamp)
                elseif complete_tcp_sample(c) then finish(c,'fail','throttled',stamp)
                else finish(c,'partial','partial',stamp) end
                return
            end
        else
            c.received=c.received+#payload
            -- A QUIC long header is used during negotiation. Count only
            -- substantial short-header datagrams as media-path evidence.
            if media and #payload>=512 and bitand(payload:byte(1),0xc0)==0x40 then
                c.media_reply_bytes=(c.media_reply_bytes or 0)+#payload
                c.media_replies=(c.media_replies or 0)+1
            end
        end
    end
    if standard_failure_detector(desync,c) then
        local reason=desync.dis.udp and 'udp_silent' or desync.outgoing and 'retrans' or
            (bitand(desync.dis.tcp.th_flags,TH_RST)~=0 and 'rst' or 'redirect')
        -- A late RST after a substantial response is not evidence that the
        -- initial bypass failed.
        if observed_bytes(c)<4096 then finish(c,'fail',reason,stamp);return end
        if media and (reason=='rst' or reason=='retrans' or desync.dis.udp) then
            c.media_closed=true
            finish(c,'partial',reason=='rst' and 'media_reset' or 'media_retry',stamp)
            return
        end
    end
    if not desync.outgoing and c.host.pool=='http' and desync.l7payload=='http_reply' then
        local reply=http_dissect_reply(payload)
        if reply and reply.code>=200 and reply.code<400 and standard_success_detector(desync,c) then
            finish(c,'ok','reply',stamp);return
        end
    end
    if desync.dis.udp then
        if media and media_sample_ready(c) then finish(c,'ok','sampled',stamp);return end
        if not media and c.replies>=2 then finish(c,'ok','udp_reply',stamp);return end
    end
    if desync.dis.tcp and bitand(desync.dis.tcp.th_flags,TH_FIN)~=0 and observed_bytes(c)>0 then
        deadline(c,stamp)
        return
    end
    if stamp>=c.started+observation_window(c) then deadline(c,stamp) end
end

local reference_payloads={tls_client_hello='tls',http_req='http',quic_initial='quic'}

-- Observe the saved profile before its original Lua actions run. This
-- function never changes the packet or takes over the execution plan.
function community_orchestrator_reference(ctx,desync)
    if not reference_scope or not desync.track or not desync.track.lua_state then return VERDICT_PASS end
    local state=desync.track.lua_state
    local c=state.community_orchestrator_reference
    local stamp=now()
    if not c and desync.outgoing and stamp then
        local pool=reference_payloads[desync.l7payload]
        local host=desync.track.hostname
        if not reference_pools[pool] or type(host)~='string' or desync.track.hostname_is_ip or
           (state.community_orchestrator and state.community_orchestrator[pool]) then return VERDICT_PASS end
        host=host:lower();if not valid_host(host) then return VERDICT_PASS end
        local group,selected=scope_host(host,reference_scope)
        if not selected then return VERDICT_PASS end
        local h=record(pool,host,stamp)
        if h then
            if h.run~=active_run then
                reset_trial(h);reset_reference(h);h.coverage=nil;h.run=active_run;h.last_ok=nil;h.reference_last_ok=nil
            end
            h.scope=group
            if not active_hosts[pool][host] and h.current~=REFERENCE_ID then
                h.current=REFERENCE_ID;h.good=0;h.bad=0;h.locked=false;mark_dirty()
            end
            c={host=h,id=REFERENCE_ID,reference=true,instance=desync.func_instance,started=stamp,received=0,replies=0,
                reply_path_known=desync.dis.tcp and pos_get(desync,'n',true)>0}
            state.community_orchestrator_reference=c
            watch_media(desync,c,stamp)
            watch_connection(c,stamp)
        end
    end
    if c and stamp and (not c.instance or c.instance==desync.func_instance) then
        local ok=pcall(observe,desync,c,stamp)
        if not ok then finish(c,'partial','partial',stamp) end
    end
    return VERDICT_PASS
end

function community_orchestrator(ctx,desync)
    local pool=desync.arg.pool
    if not pools[pool] then return VERDICT_PASS end
    orchestrate(ctx,desync)
    local ordered,known=candidates(desync)
    if #ordered==0 or not desync.track or not desync.track.lua_state then return VERDICT_PASS end
    local host=desync.track.hostname
    if type(host)~='string' or desync.track.hostname_is_ip then return VERDICT_PASS end
    host=host:lower()
    if not valid_host(host) then return VERDICT_PASS end
    local state=desync.track.lua_state
    if not state.community_orchestrator then state.community_orchestrator={} end
    local c=state.community_orchestrator[pool]
    if reference_scope and not c and (not active_hosts[pool][host] or state.community_orchestrator_reference) then return VERDICT_PASS end
    local stamp=now()
    local requested=pool=='tls' and 'tls_client_hello' or pool=='http' and 'http_req' or 'quic_initial'
    if not c and desync.outgoing and desync.l7payload==requested and stamp then
        local h=record(pool,host,stamp)
        if h then
            if h.run~=active_run then
                reset_trial(h);reset_reference(h);h.coverage=nil;h.run=active_run;h.last_ok=nil;h.reference_last_ok=nil
            end
            if not h.trial_started then h.trial_started=stamp end
            h.scope=scope_host(host,desync.arg.scope)
            if not known[h.current] then h.current=shared_choice(h,ordered,desync.arg.scope,stamp);h.locked=false;h.good=0;h.bad=0;mark_dirty() end
            c={host=h,id=connection_choice(h,ordered),ordered=ordered,started=stamp,received=0,replies=0,
                reply_path_known=desync.dis.tcp and pos_get(desync,'n',true)>0}
            state.community_orchestrator[pool]=c
            watch_media(desync,c,stamp)
            watch_connection(c,stamp)
        end
    end
    if c and stamp then
        local ok=pcall(observe,desync,c,stamp)
        if not ok then finish(c,'partial','partial',stamp) end
    end
    local id=c and c.id or ordered[1]
    if not known[id] then return VERDICT_PASS end
    local verdict=VERDICT_PASS
    while true do
        local instance=plan_instance_pop(desync);if not instance then break end
        if instance.arg.strategy==id then
            local ok,result=pcall(plan_instance_execute,desync,verdict,instance)
            if not ok then
                if c and stamp then finish(c,'fail','strategy_error',stamp) end
                break
            end
            verdict=result
        end
    end
    return verdict
end

function community_orchestrator_tick()
    tick()
end

load_state()
timer_set('nfqws2-community-orchestrator','community_orchestrator_tick',1000,false)

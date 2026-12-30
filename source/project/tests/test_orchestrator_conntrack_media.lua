-- Simulate the read-only companion's snapshots inside the pinned engine.
local source=assert(os.getenv('ORCH_MODULE'))
local bridge=assert(os.getenv('ORCH_MEDIA_MODULE'))
local directory=assert(os.getenv('WRITABLE'))
local fake='/var/run/nfqws2-orchestrator-media.Test01'
local session='nfqws2-orchestrator-media.Test01'
local now_value=1797609000
local A,B=string.rep('a',24),string.rep('b',24)

local real_open,real_rename=io.open,os.rename
local function translate(path)
    if path:sub(1,#fake+1)==fake..'/' then
        return directory..'/bridge-'..path:sub(#fake+2):gsub('/','-')
    end
    return path
end
io.open=function(path,mode)return real_open(translate(path),mode)end
os.rename=function(a,b)return real_rename(translate(a),translate(b))end

clock_getfloattime=function() return now_value end
timer_set=function(...) end
VERDICT_PASS=0;TH_RST=4;TH_FIN=1
bitand=function(a,b) return bit.band(a,b) end
function orchestrate(ctx,d)d.plan={{arg={strategy=A}},{arg={strategy=B}}}end
function plan_instance_pop(d)return table.remove(d.plan,1)end
function plan_instance_execute(d,verdict,instance)return verdict end
function pos_get(d,kind)return kind=='s' and d.seq or 1 end
function standard_failure_detector(d,c)return d.failure==true end
function standard_success_detector(d,c)return true end
function http_dissect_reply(p)return {code=200}end

local function tick(seconds)
    now_value=now_value+seconds
    community_orchestrator_tick()
end
local function read(path)
    local f=assert(io.open(path,'rb'));local raw=f:read('*a');f:close();return raw
end
local function status(host)
    local raw=read(directory..'/community-orchestrator.tsv')
    local selected
    for line in raw:gmatch('[^\n]+')do
        local h,id,ok,fail,partial=line:match('^S\tquic\t([^\t]+)\t([^\t]+)\t(%d+)\t(%d+)\t(%d+)\t')
        if h==host and id==A then selected={ok=tonumber(ok),fail=tonumber(fail),partial=tonumber(partial)} end
    end
    return selected,raw
end
local function requests()
    local raw=read(fake..'/requests/flows.tsv')
    local ids={}
    for id,port in raw:gmatch('W\t(%d+)\tudp\tc0000203\t(%d+)\tc6336404\t443')do ids[tonumber(port)]=tonumber(id)end
    return ids,raw
end
local function sample(rows,epoch)
    local file=assert(io.open(fake..'/snapshot.tsv','wb'))
    file:write('NFQWS2-MEDIA-1\t'..session..'\t'..(epoch or now_value)..'\n')
    for _,v in ipairs(rows)do file:write(table.concat({'R',v[1],v[2],v[3],v[4]},'\t')..'\n')end
    file:close()
end
local function flow(host,port,track,out,payload,fail,dport,reference)
    local t=track or {hostname=host,lua_state={}}
    local d={arg={pool='quic',scope='googlevideo.com,youtube.com'},track=t,outgoing=out,
        l7payload=out and 'quic_initial' or 'unknown',failure=fail,seq=1,
        dis={ip={ip_src=string.char(192,0,2,3),ip_dst=string.char(198,51,100,4)},
             udp={uh_sport=port,uh_dport=dport or 443},payload=payload or ''}}
    if reference then community_orchestrator_reference(nil,d) else community_orchestrator({},d) end
    return t
end

assert(loadfile(source))()
assert(loadfile(bridge))()
community_orchestrator_media_enable(fake)

local host='rr1---sn-late.googlevideo.com'
local t=flow(host,50001,nil,true)
flow(host,50001,t,false,string.char(0xc0)..string.rep('x',1199))
flow('redirector.googlevideo.com',50101,nil,true)
flow('manifest.googlevideo.com',50102,nil,true)
flow('rr1---sn-other.googlevideo.com',50103,nil,true,'',false,80)
tick(6)
local ids,raw=requests()
assert(ids[50001] and not ids[50101] and not ids[50102] and not ids[50103],raw)
local id=ids[50001]
-- Initial handshake-only observation is inconclusive.
tick(10);tick(5)
local s=status(host);assert(s.ok==0 and s.fail==0 and s.partial==1)
sample({{id,262144,80,1}});tick(5)
s=status(host);assert(s.ok==0 and s.partial==1,'one interval reversed the outcome')
-- A stale snapshot cannot resolve the connection.
sample({{id,262144,90,2}},now_value-30);tick(5)
s=status(host);assert(s.ok==0 and s.partial==1)
sample({{id,262144,90,2}});tick(5);tick(5)
s,raw=status(host);assert(s.ok==1 and s.fail==0 and s.partial==0,'late progress did not resolve exactly one inconclusive sample')
assert(raw:find('conntrack_delivery',1,true))
sample({{id,524288,180,4}});tick(6)
s=status(host);assert(s.ok==1 and s.partial==0,'duplicate delivery inflated the number of successful connections')

-- A captured success can gain a later diagnostic event, but its success
-- count cannot be counted a second time.
host='rr2---sn-early.googlevideo.com'
t=flow(host,50002,nil,true)
local short=string.char(0x40)..string.rep('x',1299)
for _=1,7 do flow(host,50002,t,false,short)end
tick(6)
ids=requests();id=ids[50002];assert(id)
sample({{id,262144,90,2}});tick(5);tick(5)
s=status(host);assert(s.ok==1 and s.fail==0 and s.partial==0)

-- An explicit failure remains a failure after any unrelated or late data.
host='rr3---sn-failure.googlevideo.com'
t=flow(host,50003,nil,true)
tick(6);ids=requests();id=ids[50003];assert(id)
flow(host,50003,t,true,'',true);tick(5)
sample({{id,524288,100,2}});tick(5);tick(5)
s=status(host);assert(s.fail==1 and s.ok==0,'explicit failure was overridden')

-- Reused tuples get a new token. Traffic from the retired token must not
-- become evidence about the new connection or a previous host.
host='rr4---sn-old.googlevideo.com'
flow(host,50004,nil,true);tick(6)
ids=requests();local old=ids[50004];assert(old)
local replacement='rr5---sn-new.googlevideo.com'
flow(replacement,50004,nil,true);tick(6)
ids=requests();local current=ids[50004];assert(current and current~=old)
sample({{old,524288,100,3}});tick(15);tick(5)
s=status(replacement);assert(s.ok==0 and s.fail==0 and s.partial==1)
sample({{current,0,0,0}});tick(310);tick(5)
s=status(replacement);assert(s.ok==0 and s.fail==0 and s.partial==1,'quiet/expired flow became a failure')

-- A newer failure for the host must take priority over an old connection.
host='rr6---sn-newer-failure.googlevideo.com'
flow(host,50005,nil,true);tick(6)
ids=requests();local earlier=ids[50005]
tick(15);tick(5)
local newer=flow(host,50006,nil,true)
flow(host,50006,newer,true,'',true);tick(5)
sample({{earlier,524288,100,2}});tick(5);tick(5)
s=status(host);assert(s.ok==0 and s.fail==1 and s.partial==1,'older media delivery obscured a newer failure')

-- The actual reference-first mode receives credit for a single sustained
-- flow and retains the saved strategy for that exact host.
local run=string.rep('e',32)
local referenceId=string.rep('0',24)
for _,pool in ipairs({'tls','quic','http'})do
    local f=assert(io.open(directory..'/active-'..run..'-'..pool..'.list','wb'))
    f:write('^nfqws2-orchestrator-inactive.invalid\n');f:close()
    f=assert(io.open(directory..'/fallback-'..run..'-'..pool..'.list','wb'));f:close()
end
os.remove(translate(fake..'/snapshot.tsv'))
community_orchestrator_begin(run,'googlevideo.com,youtube.com')
community_orchestrator_media_enable(fake)
host='rr7---sn-reference.googlevideo.com'
flow(host,50007,nil,true,nil,false,443,true);tick(6)
ids=requests();id=ids[50007];assert(id)
tick(15);tick(5)
sample({{id,262144,80,2}});tick(5);tick(5)
raw=read(directory..'/community-orchestrator.tsv')
assert(raw:find('S\tquic\t'..host..'\t'..referenceId..'\t1\t0\t0\t',1,true),'reference delivery was not credited')
assert(not read(directory..'/active-'..run..'-quic.list'):find(host,1,true),'reference success activated a trial')

assert(raw:find('D\tquic\t'..host..'\t'..run..'\t1\t1\t0\t0\t0\n',1,true),
       'A kernel confirmation must not fabricate a packet sample or count twice')

-- Transport continuity must not double count a success, turn a player pause
-- into network failure, or use an absent snapshot as a silent interval.
local function notes(why)
    local n=0
    for line in read(directory..'/community-orchestrator.tsv'):gmatch('[^\n]+')do
        if line:sub(1,2)=='E\t' and line:find('\t'..host..'\t',1,true) and
           line:find('\tpartial\t'..why..'\t',1,true) then n=n+1 end
    end
    return n
end
local function check_progress(bytes,n)
    sample({{id,bytes,80+n,n}});tick(5)
end
for _=1,3 do check_progress(262144,2) end
assert(notes('media_gap')==0,'Pause was reported too early')
check_progress(262144,2);tick(5)
assert(notes('media_gap')==1,'Missing gap after initial delivery')
check_progress(262144,2)
assert(notes('media_gap')==1,'Duplicate gap')
check_progress(524288,3);tick(5)
assert(notes('media_resumed')==1,'New interval did not end a gap')
local video_state=read(directory..'/community-orchestrator.tsv')
assert(video_state:find('V2\t'..run..'\t',1,true))
assert(video_state:find('\t1.3\t1\tmedia_gap\n',1,true))
assert(video_state:find('\t1.3\t1\tmedia_resumed\n',1,true))
assert(not video_state:find('192.0.2.3',1,true) and not video_state:find('c0000203',1,true))
-- A missing sample, a sampler restart, or a stale file breaks continuity.
for _=1,3 do check_progress(524288,3) end
sample({});tick(5)
for _=1,3 do check_progress(524288,3) end
tick(24)
for _=1,3 do check_progress(524288,3) end
check_progress(131072,2)
for _=1,3 do check_progress(131072,2) end
assert(notes('media_gap')==1,'Stale or missing counters looked like a stall')
-- A single missing publication can leave only ten seconds between good
-- counters, inside the clock tolerance. This still breaks continuity.
check_progress(131072,2)
os.remove(translate(fake..'/snapshot.tsv'));tick(5)
check_progress(131072,2);tick(5)
assert(notes('media_gap')==1,'A missing file was interpreted as a pause')
check_progress(131072,2)
sample({{id,131072,82,2},{id,131072,82,2}});tick(5)
check_progress(131072,2);tick(5)
assert(notes('media_gap')==1,'A rejected snapshot was interpreted as a pause')
check_progress(16777216,63)
check_progress(16777216,64)
for _=1,7 do check_progress(16777216,64) end
assert(notes('media_gap')==1,'Saturated counters looked like a stall')
assert(read(directory..'/community-orchestrator.tsv'):find('S\tquic\t'..host..'\t'..referenceId..'\t1\t0\t0\t',1,true),
       'Continuity events must not count as additional connections')
assert(not read(directory..'/active-'..run..'-quic.list'):find(host,1,true))

-- While response packets are missing, a live flow can still be resolved
-- by the observer. An explicit error closes observation for this tuple.
local transfer='rr6---sn-follow.googlevideo.com'
local stream=flow(transfer,51111,nil,true,'',false,443,true)
tick(6);id=assert(requests()[51111])
sample({{id,262144,80,2}});tick(6)
flow(transfer,51111,stream,true,'',true,443,true);tick(6)
assert(not requests()[51111])
local raw=read(directory..'/community-orchestrator.tsv')
assert(raw:find('partial\tmedia_retry\t',1,true))
assert(raw:find('S\tquic\t'..transfer..'\t'..referenceId..'\t1\t0\t0\t',1,true))
local recovered='rr7---sn-reuse.googlevideo.com'
local new_flow=flow(recovered,51111,nil,true,'',false,443,true)
tick(6);local replacement_id=assert(requests()[51111])
assert(replacement_id~=id)
sample({{id,524288,200,7}});tick(16);tick(5)
assert(not read(directory..'/community-orchestrator.tsv'):find('S\tquic\t'..recovered..'\t'..referenceId..'\t1\t',1,true))
print('orchestrator-conntrack-media-observations-ok')

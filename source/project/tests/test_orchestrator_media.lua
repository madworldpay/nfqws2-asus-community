-- Run in the pinned nfqws2 interpreter with an isolated WRITABLE directory.
local module=assert(os.getenv('ORCH_MODULE'))
local directory=assert(os.getenv('WRITABLE'))
local state_path=directory..'/community-orchestrator.tsv'
local now_value=1797609000
local A,B=string.rep('a',24),string.rep('b',24)

clock_getfloattime=function() return now_value end
timer_set=function(...) end
VERDICT_PASS=0;TH_RST=4;TH_FIN=1
bitand=function(a,b) return bit.band(a,b) end
function orchestrate(ctx,d)
    d.plan={{arg={strategy=A}},{arg={strategy=B}}}
end
function plan_instance_pop(d) return table.remove(d.plan,1) end
function plan_instance_execute(d,verdict,instance) return verdict end
function pos_get(d,kind) return kind=='s' and d.seq or 1 end
function standard_failure_detector(d,c) return d.failure==true end
function standard_success_detector(d,c) return true end
function http_dissect_reply(p) return {code=200} end

local function tick(seconds)
    now_value=now_value+seconds
    community_orchestrator_tick()
end

local function state()
    local f=assert(io.open(state_path,'rb'));local raw=f:read('*a');f:close()
    return raw
end

local function observed(host,pool,track,out,payload,seq,fail)
    local t=track or {hostname=host,lua_state={}}
    local d={arg={pool=pool,scope='googlevideo.com,youtube.com'},track=t,outgoing=out,
        l7payload=out and (pool=='tls' and 'tls_client_hello' or 'quic_initial') or 'unknown',
        dis={payload=payload or ''},seq=seq or 1,failure=fail}
    if pool=='quic' then d.dis.udp={} else d.dis.tcp={th_flags=0} end
    community_orchestrator({},d)
    return t
end

local function event(host,pool,outcome,reason,bytes)
    local wanted=table.concat({pool,host,A,outcome,reason},'\t')
    for line in state():gmatch('[^\n]+') do
        if line:sub(1,2)=='E\t' and line:find(wanted,1,true) and tonumber(line:match('\t(%d+)$'))==bytes then return true end
    end
    return false
end

local function write_old_state()
    local f=assert(io.open(state_path,'wb'))
    f:write('NFQWS2-ORCH-1\n')
    for _,host in ipairs({'old.googlevideo.com','api.youtube.com','redirector.googlevideo.com','manifest.googlevideo.com'}) do
        f:write(table.concat({'H','quic',host,A,1,3,0,now_value},'\t')..'\n')
        f:write(table.concat({'S','quic',host,A,3,0,0,now_value,100,2400},'\t')..'\n')
    end
    f:close()
end

write_old_state()
assert(loadfile(module))()
tick(6)
local raw=state()
assert(raw:find('V\tmedia-sample-1',1,true))
assert(raw:find('H\tquic\told.googlevideo.com\t'..A..'\t0\t0\t',1,true))
assert(raw:find('S\tquic\told.googlevideo.com\t'..A..'\t0\t0\t3\t',1,true))
assert(raw:find('H\tquic\tapi.youtube.com\t'..A..'\t1\t3\t',1,true))
assert(raw:find('H\tquic\tredirector.googlevideo.com\t'..A..'\t1\t3\t',1,true))
assert(raw:find('H\tquic\tmanifest.googlevideo.com\t'..A..'\t1\t3\t',1,true))

local long=string.char(0xc0)..string.rep('x',1199)
local short=string.char(0x40)..string.rep('x',1299)

for _,service_host in ipairs({'redirector.googlevideo.com','manifest.googlevideo.com'}) do
    local service_track=observed(service_host,'quic',nil,true)
    observed(service_host,'quic',service_track,false,long)
    observed(service_host,'quic',service_track,false,long)
    tick(6)
    assert(event(service_host,'quic','ok','udp_reply',2400),'A control endpoint was mistaken for a media transfer')
end

local host='handshake.googlevideo.com'
local track=observed(host,'quic',nil,true)
observed(host,'quic',track,false,long)
observed(host,'quic',track,false,long)
tick(6)
assert(not event(host,'quic','ok','udp_reply',2400),'QUIC negotiation was treated as media delivery')
assert(not event(host,'quic','partial','short',0),'Media warm-up ended early')
tick(10)
assert(event(host,'quic','partial','short',0),'Handshake-only CDN response was not inconclusive')

host='progress.googlevideo.com'
track=observed(host,'quic',nil,true)
observed(host,'quic',track,false,long)
tick(7)
for _=1,7 do observed(host,'quic',track,false,short) end
tick(6)
assert(event(host,'quic','ok','sampled',9100),'Substantial post-handshake QUIC data was not counted')

host='slow-start.googlevideo.com'
track=observed(host,'tls',nil,true)
observed(host,'tls',track,false,string.rep('a',4096),1)
tick(7)
assert(not event(host,'tls','ok','sampled',4096),'Short initial TCP response became a media success')
observed(host,'tls',track,false,string.rep('a',4096),4097)
tick(9)
assert(event(host,'tls','ok','sampled',8192),'Delayed media data was wrongly discarded')

host='retry.googlevideo.com'
track=observed(host,'quic',nil,true)
observed(host,'quic',track,true,'',nil,true)
tick(6)
assert(event(host,'quic','fail','udp_silent',0),'Explicit network failure disappeared')

assert(loadfile(module))()
tick(6)
raw=state()
assert(raw:find('S\tquic\tprogress.googlevideo.com\t'..A..'\t1\t0\t0\t',1,true),'Confirmed data was reset on reload')
print('orchestrator-media-observations-ok')

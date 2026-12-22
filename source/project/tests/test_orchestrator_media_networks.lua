-- Exercise Googlevideo delivery-network hints with synthetic observations.
local source=assert(os.getenv('ORCH_MODULE'))
local directory=assert(os.getenv('WRITABLE'))
local timestamp=1797609000
local run
local scope='googlevideo.com,youtube.com'
local A,B,C=string.rep('a',24),string.rep('b',24),string.rep('c',24)
local choices={A,B,C}
local sentinel='^nfqws2-orchestrator-inactive.invalid\n'
local selected

clock_getfloattime=function() return timestamp end
timer_set=function(...) end
VERDICT_PASS=0;TH_RST=4;TH_FIN=1
bitand=function(a,b) return bit.band(a,b) end
function orchestrate(ctx,d)
    d.plan={}
    for _,id in ipairs(ctx) do d.plan[#d.plan+1]={arg={strategy=id}} end
end
function plan_instance_pop(d) return table.remove(d.plan,1) end
function plan_instance_execute(d,verdict,instance)
    if d.outgoing then selected=instance.arg.strategy end
    return verdict
end
function pos_get(d,kind) return 1 end
function standard_failure_detector(d,c) return d.failure==true end
function standard_success_detector(d,c) return true end
function http_dissect_reply(p) return {code=200} end

local function path(kind,pool) return directory..'/'..kind..'-'..run..'-'..pool..'.list' end
local function contents(kind,pool)
    local f=assert(io.open(path(kind,pool),'rb'))
    local raw=f:read('*a');f:close();return raw
end
local function begin(digit,reference)
    timestamp=timestamp+300;run=string.rep(digit,32)
    os.remove(directory..'/community-orchestrator.tsv')
    for _,pool in ipairs({'tls','quic','http'}) do
        local f=assert(io.open(path('fallback',pool),'wb'));f:close()
        if reference then
            f=assert(io.open(path('active',pool),'wb'));f:write(sentinel);f:close()
        end
    end
    assert(loadfile(source))()
    community_orchestrator_begin(run,reference and scope or nil)
end
local function flow(host,pool,track,outgoing,failure,payload,ordered,reference)
    local t=track or {hostname=host,lua_state={}}
    local d={arg={pool=pool,scope=scope,run=run},track=t,outgoing=outgoing,
        l7payload=outgoing and (pool=='tls' and 'tls_client_hello' or 'quic_initial') or 'unknown',
        dis={payload=payload or 'abc'},failure=failure}
    if pool=='quic' then d.dis.udp={} else d.dis.tcp={th_flags=0} end
    selected=nil
    if reference then community_orchestrator_reference(nil,d)
    else community_orchestrator(ordered or choices,d) end
    return t,selected
end
local function tick(seconds) timestamp=timestamp+seconds;community_orchestrator_tick() end
local function success(host,ordered,reference)
    local track=flow(host,'tls',nil,true,false,nil,ordered,reference)
    flow(host,'tls',track,false,false,string.rep('a',65536),ordered,reference)
end
local function burst(host,pool,count,reference)
    local tracks={}
    for i=1,count do tracks[i]=flow(host,pool,nil,true,false,nil,nil,reference) end
    for _,track in ipairs(tracks) do flow(host,pool,track,true,true,nil,nil,reference) end
end
local function has_host(kind,pool,host)
    return contents(kind,pool):find('^'..host..'\n',1,true)~=nil
end
local function has_scope(pool)
    return ('\n'..contents('fallback',pool)):find('\ngooglevideo.com\n',1,true)~=nil
end

local alpha1='rr1---sn-alpha-abcd.googlevideo.com'
local alpha2='r2---sn-alpha-abcd.googlevideo.com'
local alpha3='rr3---sn-alpha-abcd.googlevideo.com'
local beta1='rr1---sn-beta-efgh.googlevideo.com'
local beta2='rr2---sn-beta-efgh.googlevideo.com'
local a1route='rr5---sn-alpha-abcd.a1.googlevideo.com'

begin('1')
for _=1,3 do success(alpha1,{B}) end
for _=1,4 do success(beta1,{A});success(beta2,{A});success(a1route,{A}) end
local _,hint=flow(alpha2,'tls',nil,true,false);assert(hint==B,'A different delivery network overrode a proven local hint')
_,hint=flow('r8---sn-alpha-abcd.a1.googlevideo.com','tls',nil,true,false);assert(hint==A,'Alternate a1 route borrowed the wrong network hint')
_,hint=flow(alpha3,'quic',nil,true,false);assert(hint==A,'TLS evidence crossed the protocol boundary')

begin('2')
success(beta1)
burst(alpha1,'tls',3);burst(alpha1,'tls',1);burst(alpha2,'tls',2)
tick(19)
assert(contents('fallback','tls')=='','Delivery network bypassed before the grace period')
tick(2)
assert(has_host('fallback','tls',alpha1) and has_host('fallback','tls',alpha2),
    'Healthy unrelated delivery network suppressed qualified exact-host fallbacks')
assert(not has_scope('tls') and not has_host('fallback','tls',beta1) and not has_host('fallback','tls',alpha3),
    'A failed delivery network widened fallback to unobserved hosts')
tick(5)
local saved=contents('fallback','tls')
assert(loadfile(source))();community_orchestrator_begin(run)
assert(contents('fallback','tls')==saved,'Reload lost exact media fallback')
tick(180)
assert(contents('fallback','tls')=='','Delivery network cooldown did not expire')

begin('3')
burst(alpha1,'tls',3);burst(alpha1,'tls',1);burst(beta1,'tls',2);tick(21)
assert(has_host('fallback','tls',alpha1) and not has_host('fallback','tls',beta1) and not has_scope('tls'),
    'Failures from independent Googlevideo networks were pooled')

begin('4')
success(alpha3)
burst(alpha1,'tls',3);burst(alpha1,'tls',1);burst(alpha2,'tls',2);tick(21)
assert(has_host('fallback','tls',alpha1) and not has_host('fallback','tls',alpha2) and not has_scope('tls'),
    'A healthy server in the same delivery network did not veto distributed fallback')

begin('5',true)
success(beta1,nil,true)
burst(alpha1,'tls',4,true);burst(alpha2,'tls',2,true);tick(21)
assert(has_host('active','tls',alpha1) and has_host('active','tls',alpha2),
    'Healthy unrelated network suppressed reference trials')
assert(not has_host('active','tls',beta1) and not has_host('active','tls',alpha3),
    'Reference trials activated healthy or unobserved media hosts')
assert(contents('active','quic')==sentinel,'Reference trials crossed the protocol boundary')

begin('6',true)
burst(alpha1,'tls',4,true);burst(beta1,'tls',2,true);tick(21)
assert(has_host('active','tls',alpha1) and not has_host('active','tls',beta1),
    'Reference failures from different delivery networks were pooled')

print('orchestrator-media-networks-ok')

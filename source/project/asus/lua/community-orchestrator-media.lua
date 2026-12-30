-- Optional bridge to the read-only, out-of-process kernel conntrack sampler.
-- Connection tuples stay in the private RAM directory for this core process.
local directory, session
local entries, by_tuple = {}, {}
local count, next_id = 0, 0
local dirty, last_publish, last_read, last_epoch = true, 0, 0, 0
local MAX_ENTRIES, MAX_FILE, MAX_AGE = 64, 16384, 300
local PUBLISH_SECONDS, READ_SECONDS, MAX_SNAPSHOT_AGE = 5, 3, 20
local DELIVERY_BYTES, DELIVERY_PACKETS, DELIVERY_INTERVALS = 131072, 32, 2
local HEADER = 'NFQWS2-MEDIA-1'

local function remove(id)
    local e=entries[id]
    if not e then return end
    if by_tuple[e.key]==id then by_tuple[e.key]=nil end
    entries[id]=nil
    count=count-1
    dirty=true
end

local function hex_address(raw)
    if type(raw)~='string' or (#raw~=4 and #raw~=16) then return nil end
    return (raw:gsub('.',function(byte)return string.format('%02x',byte:byte())end))
end

local function flow_tuple(dis)
    if type(dis)~='table' then return nil end
    local source,destination
    if dis.ip then source,destination=dis.ip.ip_src,dis.ip.ip_dst
    elseif dis.ip6 then source,destination=dis.ip6.ip6_src,dis.ip6.ip6_dst end
    source,destination=hex_address(source),hex_address(destination)
    if not source or not destination or #source~=#destination then return nil end
    local protocol,sport,dport
    if dis.tcp then protocol,sport,dport='tcp',dis.tcp.th_sport,dis.tcp.th_dport
    elseif dis.udp then protocol,sport,dport='udp',dis.udp.uh_sport,dis.udp.uh_dport end
    if not protocol or dport~=443 or type(sport)~='number' or sport~=math.floor(sport) or sport<1 or sport>65535 then return nil end
    return table.concat({protocol,source,sport,destination,dport},'\t')
end

local function publish()
    if not dirty then return end
    local lines={HEADER..'\t'..session}
    local rows={}
    for id,e in pairs(entries) do rows[#rows+1]='W\t'..id..'\t'..e.key end
    table.sort(rows)
    for _,row in ipairs(rows) do lines[#lines+1]=row end
    local raw=table.concat(lines,'\n')..'\n'
    if #raw>MAX_FILE then return end
    local partial=directory..'/requests/flows.tmp'
    local file=io.open(partial,'wb')
    if not file then return end
    local saved=file:write(raw)
    local closed=file:close()
    if saved and closed and os.rename(partial,directory..'/requests/flows.tsv') then dirty=false end
end

local function checked_number(raw,maximum)
    local value=tonumber(raw)
    if not value or value<0 or value>maximum or value~=math.floor(value) then return nil end
    return value
end

local function read_snapshot(stamp)
    local file=io.open(directory..'/snapshot.tsv','rb')
    if not file then return nil end
    local raw=file:read(MAX_FILE+1)
    file:close()
    if type(raw)~='string' or #raw>MAX_FILE or raw:sub(-1)~='\n' then return nil end
    local first=raw:find('\n',1,true)
    local prefix=HEADER..'\t'..session..'\t'
    if not first or raw:sub(1,#prefix)~=prefix then return nil end
    local epoch=checked_number(raw:sub(#prefix+1,first-1),stamp+5)
    if not epoch or epoch<stamp-MAX_SNAPSHOT_AGE or epoch<last_epoch then return nil end
    -- Polling is faster than publishing. Re-reading the current file is normal.
    if epoch==last_epoch then return nil,'duplicate' end
    local rows={}
    local n=0
    for line in raw:sub(first+1):gmatch('[^\n]+') do
        local id,bytes,packets,intervals=line:match('^R\t(%d+)\t(%d+)\t(%d+)\t(%d+)$')
        id=checked_number(id,2147483647)
        bytes=checked_number(bytes,16777216)
        packets=checked_number(packets,1048576)
        intervals=checked_number(intervals,64)
        n=n+1
        if not id or not bytes or not packets or not intervals or rows[id] or n>MAX_ENTRIES then return nil end
        rows[id]={bytes=bytes,packets=packets,intervals=intervals}
    end
    last_epoch=epoch
    return rows
end

function community_orchestrator_media_enable(path)
    if type(path)~='string' then return end
    local suffix='nfqws2%-orchestrator%-media%.[A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9]$'
    if not path:match('^/var/run/'..suffix) and not path:match('^/run/'..suffix) and not path:match('^/tmp/run/'..suffix) then return end
    directory=path
    session=path:match('([^/]+)$')
    entries,by_tuple={},{}
    count,next_id,dirty,last_publish,last_read,last_epoch=0,0,true,0,0,0
end

function community_orchestrator_media_track(desync, connection, stamp)
    if not directory or not desync.outgoing or type(stamp)~='number' or next_id>=2147483647 then return end
    local key=flow_tuple(desync.dis)
    if not key then return end
    local old=by_tuple[key]
    if old then
        if entries[old].connection==connection then return end
        remove(old)
    end
    if count>=MAX_ENTRIES then
        local oldest
        for id,e in pairs(entries) do
            -- Prefer a new observation to retaining an already credited flow.
            local prior=entries[oldest]
            if not prior or (e.connection.late_accounted and not prior.connection.late_accounted)
               or (e.connection.late_accounted==prior.connection.late_accounted and e.started<prior.started) then oldest=id end
        end
        if oldest then remove(oldest) end
    end
    next_id=next_id+1
    entries[next_id]={key=key,connection=connection,started=stamp}
    by_tuple[key]=next_id
    count=count+1
    dirty=true
end

-- These counters are lower bounds over substantial two-way intervals.
-- An unchanged counter is also possible when the player has filled its buffer.
-- Only report a gap across continuous, fresh snapshots of the same flow.
local GAP_SECONDS, MAX_STEP = 25, 12
local function follow(e,sample,epoch,stamp,report)
    local prior=e.last
    e.last=sample
    local elapsed=prior and epoch-e.epoch or 0
    e.epoch=epoch
    if not prior or elapsed<=0 or elapsed>MAX_STEP or sample.intervals<prior.intervals
       or sample.bytes<prior.bytes or sample.packets<prior.packets then
        e.progress,e.paused=epoch,false
        return
    end
    if sample.intervals>prior.intervals then
        if e.paused then report(e.connection,stamp,'media_resumed',sample.bytes) end
        e.progress,e.paused=epoch,false
    elseif not e.paused and epoch-e.progress>=GAP_SECONDS then
        report(e.connection,stamp,'media_gap',sample.bytes)
        e.paused=true
    end
end

function community_orchestrator_media_tick(stamp,confirm,report)
    if not directory or type(stamp)~='number' or type(confirm)~='function' then return end
    if stamp<last_publish or stamp<last_read then
        entries,by_tuple={},{}
        count,dirty,last_publish,last_read,last_epoch=0,true,0,0,0
    end
    for id,e in pairs(entries) do
        if stamp<e.started or stamp-e.started>MAX_AGE or e.connection.outcome=='fail' or e.connection.media_closed then
            remove(id)
        end
    end
    if dirty and stamp-last_publish>=PUBLISH_SECONDS then
        publish()
        last_publish=stamp
    end
    if stamp-last_read<READ_SECONDS then return end
    last_read=stamp
    if count==0 then return end
    local snapshot,why=read_snapshot(stamp)
    if not snapshot then
        -- A missing or malformed file breaks the sequence even if the next
        -- valid sample arrives within MAX_STEP. Do not infer a stall across it.
        if why~='duplicate' then
            for _,e in pairs(entries) do e.last=nil end
        end
        return
    end
    for id,e in pairs(entries) do
        local sample=snapshot[id]
        if not sample or sample.bytes<DELIVERY_BYTES or sample.packets<DELIVERY_PACKETS or sample.intervals<DELIVERY_INTERVALS then
            e.last=nil
        else
            local c=e.connection
            if not c.late_accounted then confirm(c,stamp,sample.bytes) end
            -- Missing or saturated counters cannot tell a pause from a blind spot.
            if not c.late_accounted or type(report)~='function' or sample.intervals>=64 then
                remove(id)
            else
                follow(e,sample,last_epoch,stamp,report)
            end
        end
    end
end

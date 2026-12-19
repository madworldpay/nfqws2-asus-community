import assert from 'node:assert/strict';
import test from 'node:test';
import { dnsIpSetPlan } from '../webui/web/src/api/smartDnsIpSetPlan.ts';

const id='c'.repeat(32);
const hash='f'.repeat(64);
const v4='192.0.2.4';
const v6='2001:db8::4';
function fixture(checks=[], overrides={}) {
  const route={id,enabled:true,upstreams:['main'],domains:[
    {name:'Site.Example.',include_subdomains:true},
    {name:'only.example',include_subdomains:false},
  ],...overrides};
  const profile={category_routes:[route]};
  const preview={profile_hash:hash,checks,groups:route.domains.map(d=>({
    domain:d.name.toLowerCase().replace(/\.$/,''),include_subdomains:d.include_subdomains,servers:[...route.upstreams],
  }))};
  return {profile,preview};
}
const answer=(name,patch={})=>({
  stage:'profile',server_id:null,name,ok:true,selected_domain:true,
  answers:[v4,v6],family_status:{A:'answered',AAAA:'answered'},...patch,
});
const inspect=({preview,profile},target='include')=>dnsIpSetPlan(preview,profile,id,target);

test('one snapshot, no write, no TTL inference or duplicate IPs',()=>{
  const data=fixture([answer('site.example',{answers:[v4,v4,v6,'2001:0DB8:0:0:0:0:0:4']})]);
  const before=structuredClone(data);
  const include=inspect(data);
  assert.equal(include.state,'preview_only');
  assert.deepEqual(include.rows[0].A.ttlSeconds,{});
  assert.equal(include.list,'ipset.list');
  assert.deepEqual(include.ipv4,[v4]);
  assert.deepEqual(include.ipv6,[v6]);
  assert.equal(include.unchecked,1);
  assert.deepEqual(include.shared,[]);
  const exclude=inspect(data,'exclude');
  assert.equal(exclude.list,'ipset_exclude.list');
  assert.deepEqual(exclude.rows,include.rows);
  assert.deepEqual(data,before);
});

test('same IPv4 and equivalent IPv6 addresses are shared across domains, including outside this route',()=>{
  const result=inspect(fixture([answer('site.example'),answer('outside.example',{answers:[v4,'2001:0db8:0:0::4']}),
    answer('only.example',{answers:[v4],family_status:{A:'answered',AAAA:'no_address'}})]));
  assert.deepEqual(result.shared,[
    {ip:v4,names:['site.example','outside.example','only.example']},
    {ip:v6,names:['site.example','outside.example']},
  ]);
  assert.equal(result.rows.length,2);
  assert.equal(result.rows[1].AAAA.state,'no_address');
});

test('subdomain scope includes only actual queries with a label boundary',()=>{
  const result=inspect(fixture([answer('checked.site.example'),answer('wrongsite.example'),answer('sub.only.example')]));
  assert.deepEqual(result.rows.map(row=>row.name),['site.example','only.example','checked.site.example']);
  assert.equal(result.unchecked,2);
  assert.equal(result.rows[0].A.state,'not_checked');
  assert.deepEqual(result.rows[2].A.addresses,[v4]);
});

test('upstream checks, stale records, control queries and absent checks never substitute for group queries',()=>{
  for (const patch of [{stage:'upstream'},{stage:'upstream_group'},{server_id:'main'},{selected_domain:false},
    {profile_hash:'b'.repeat(64)},{selected_domain:undefined}]){
    const result=inspect(fixture([answer('site.example',patch)]));
    assert.deepEqual(result.ipv4,[]);
    assert.deepEqual(result.ipv6,[]);
    assert.equal(result.unchecked,2);
  }
  const control=inspect(fixture([answer('example.com',{selected_domain:undefined})],
    {domains:[{name:'example.com',include_subdomains:false}]}));
  assert.equal(control.unchecked,1);
});

test('disabled, foreign, mismatched and ambiguous scopes are not available',()=>{
  assert.equal(inspect(fixture([],{enabled:false})),null);
  assert.equal(inspect(fixture(),'vpn_bypass'),null);
  assert.equal(inspect(fixture(),'custom_set'),null);
  const f=fixture();
  f.preview.groups[0].servers=['other'];
  assert.equal(inspect(f),null);
  assert.equal(inspect(fixture([],{id:'../file'})),null);
  const repeated=fixture();
  repeated.profile.category_routes.push(repeated.profile.category_routes[0]);
  assert.equal(inspect(repeated),null);
  const duplicate=inspect(fixture([answer('site.example'),answer('site.example')]));
  assert.equal(duplicate.rows[0].A.state,'inconsistent');
  assert.deepEqual(duplicate.ipv4,[]);
});

test('malformed DNS values and failed families cannot produce addresses',()=>{
  for(const ip of ['127.1','0127.0.0.1','1.2.3.400','::0%eth0','bad::ip','test\n','1.2.3.4/24','[::1]',null,4]){
    const result=inspect(fixture([answer('site.example',{answers:[ip]})]));
    assert.deepEqual(result.ipv4,[]);
    assert.deepEqual(result.ipv6,[]);
  }
  const result=inspect(fixture([answer('site.example',{family_status:{A:'timeout',AAAA:'answered'}}),
    answer('only.example',{ok:false,code:'timed_out',family_status:undefined})]));
  assert.deepEqual(result.ipv4,[]);
  assert.deepEqual(result.ipv6,[v6]);
  assert.equal(result.rows[0].A.state,'timeout');
  assert.equal(result.rows[1].AAAA.state,'timeout');
});

test('a suppressed or ignored answer is flagged and omitted, no simulated bypass',()=>{
  const mismatch=inspect(fixture([answer('site.example')],{suppress_aaaa:true,ignore_addresses:[v4]}));
  assert.deepEqual(mismatch.ipv4,[]);
  assert.deepEqual(mismatch.ipv6,[]);
  assert.equal(mismatch.rows[0].AAAA.state,'inconsistent');
  assert.equal(mismatch.rows[0].A.state,'inconsistent');
  const normal=inspect(fixture([answer('site.example',{family_status:{A:'answered',AAAA:'no_address'},answers:[v4]})],{suppress_aaaa:true}));
  assert.deepEqual(normal.ipv4,[v4]);
  assert.equal(normal.rows[0].AAAA.state,'suppressed');
});

test('reply TTL is scoped to the matching profile, address and family',()=>{
  const parsed=inspect(fixture([answer('site.example',{
    profile_hash:hash,answer_ttl_s:{[v4]:30,[v6]:7,'2001:0db8:0:0::4':6},
  })]));
  assert.deepEqual(parsed.rows[0].A.ttlSeconds,{[v4]:30});
  assert.deepEqual(parsed.rows[0].AAAA.ttlSeconds,{[v6]:6});
  const old=inspect(fixture([answer('site.example',{answer_ttl_s:{[v4]:30}})]));
  assert.deepEqual(old.rows[0].A.ttlSeconds,{});
  const malformed=inspect(fixture([answer('site.example',{
    profile_hash:hash,answer_ttl_s:{[v4]:30,'192.0.2.5':15},
  })]));
  assert.deepEqual(malformed.rows[0].A.ttlSeconds,{});
  assert.deepEqual(malformed.rows[0].A.addresses,[v4]);
});

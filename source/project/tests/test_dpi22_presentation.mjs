import assert from 'node:assert/strict';
import { presentDpiNative } from '../webui/web/src/api/dpiPresentation.ts';

const row = {domain:'example.com',http:'ok',tls12:'no_ca_bundle',tls13:'ru_ca',quic:'no_ipv6',cert_detail:'LOCAL_CERT'};
const results = [
  {network_info:{ipv4:null},ggc:{placement:'local',org:'PRIVATE_ORG'},ggc_control:{placement:'global'},ggc_ip_mismatch:true},
  {dns_availability:{no_ca_bundle:2}},
  {domain_inspection:[row,{...row,cert_detail:null}]}
];
const doc = {type:'nfqws2_dpi_native',groups:results.map((results,group)=>({group,document:{results}}))};
for (const language of ['ru','en']) {
  const tables = presentDpiNative(doc,language);
  const network=tables.find(x=>x.group===0);
  assert.match(network.note,/GGC/);
  assert.deepEqual(network.rows.slice(-2).map(row=>row[1].text),['local','global']);
  assert.ok(!JSON.stringify(network).includes('PRIVATE_ORG'));
  assert.equal(tables.find(x=>x.group===1).rows.at(-1)[1].text,'2');
  const sites=tables.find(x=>x.group===2);
  assert.deepEqual(sites.rows.map(row=>row.at(-1).text),['LOCAL_CERT','—']);
  assert.deepEqual(sites.rows[0].slice(2,6).map(cell=>cell.tone),['success','neutral','warning','neutral']);
  assert.ok(sites.rows.every(row=>row.length===sites.headers.length));
}
delete row.cert_detail;
const old=presentDpiNative(doc,'en').find(x=>x.group===2);
assert.equal(old.headers.length,6);
assert.ok(old.rows.every(row=>row.length===old.headers.length));
console.log('PASS RU/EN native tables, conditional certificates, GGC and unmeasured checks');

import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import {DNS_PRESETS,applyDnsPreset,findDnsPreset,selectedDnsPreset} from '../webui/web/src/api/smartDnsPresets.ts';
import {newUpstream} from '../webui/web/src/api/smartDnsProfile.ts';
const native=JSON.parse(readFileSync(new URL('../support/dpi-native-defaults.json',import.meta.url))).config;
const dpi=JSON.parse(readFileSync(new URL('../support/dpi-catalog.json',import.meta.url)));
test('allowed DPI and regional DoT/DoH presets use explicit addresses and strict TLS',()=>{
 const nativeRows=native.DNS_AVAILABILITY_SERVERS.filter(row=>['dot','doh_wire'].includes(row[2]));
 const hostname=endpoint=>endpoint.startsWith('https://')?new URL(endpoint).hostname:endpoint;
 const allowed=endpoint=>!hostname(endpoint).endsWith('.mullvad.net');
 assert.equal(nativeRows.length,71);
 assert.equal(nativeRows.filter(row=>!allowed(row[0])).length,2);
 assert.ok(DNS_PRESETS.every(preset=>allowed(preset.address)));
 assert.equal(new Set(DNS_PRESETS.map(preset=>preset.id)).size,DNS_PRESETS.length);
 assert.equal(new Set(DNS_PRESETS.map(preset=>preset.label)).size,DNS_PRESETS.length);
 for (const [endpoint,,protocol] of nativeRows.filter(row=>allowed(row[0]))) {
  const preset=DNS_PRESETS.find(p=>p.protocol===(protocol==='dot'?'dot':'doh')&&(p.url||p.address)===endpoint);
  assert.ok(preset,endpoint);
  if (protocol==='doh_wire') assert.equal(preset.port,Number(new URL(endpoint).port)||443);
 }
 for (const preset of DNS_PRESETS) {
  assert.ok(preset.bootstrap.length>0,preset.id);
  assert.ok(preset.bootstrap.every(ip=>/^\d+(\.\d+){3}$/.test(ip)),preset.id);
  assert.ok(!/^\d+(\.\d+){3}$/.test(preset.tls_name),preset.id);
 }
 for (const row of dpi.profile.dns.filter(row=>['dot','doh_wire'].includes(row.protocol)&&allowed(row.endpoint))) {
  const preset=DNS_PRESETS.find(p=>p.id===row.id);
  assert.ok(preset,row.id);
  assert.equal(preset.url||preset.address,row.endpoint);
 }
 for (const [id,address,bootstrap] of [
  ['iij-doh','public.dns.iij.jp',['103.2.57.5','103.2.57.6']],
  ['quad101-doh','dns.twnic.tw',['101.101.101.101']],
  ['dns-sb-doh','doh.dns.sb',['185.222.222.222','45.11.45.11']],
 ]) {
  const preset=DNS_PRESETS.find(p=>p.id===id);
  assert.ok(preset,id);
  assert.equal(preset.protocol,'doh');
  assert.equal(preset.port,443);
  assert.equal(preset.address,address);
  assert.equal(preset.tls_name,address);
  assert.equal(preset.url,`https://${address}/dns-query`);
  assert.deepEqual(preset.bootstrap,bootstrap);
 }
});
test('choosing a resolver fills connection fields without losing sites, scope or card identity',()=>{
 const original={...newUpstream('site_dns'),label:'TMDB',default:false,domains:[{name:'image.tmdb.org',include_subdomains:true}]};
 const next=applyDnsPreset(original,'quad9-doh');assert.equal(next.label,'TMDB');assert.equal(next.id,'site_dns');assert.equal(next.default,false);assert.deepEqual(next.domains,original.domains);assert.equal(next.protocol,'doh');assert.equal(next.port,443);assert.equal(next.url,'https://dns.quad9.net/dns-query');assert.equal(findDnsPreset(next)?.id,'quad9-doh');assert.equal(original.url,'');
});
test('manual edits are kept and choosing custom does not clear entered settings',()=>{
 const preset=applyDnsPreset(newUpstream('a'),'google-dot');const changed={...preset,tls_name:'my.example'};
 assert.equal(findDnsPreset(changed),undefined);assert.equal(selectedDnsPreset(preset,true),'custom');assert.equal(selectedDnsPreset(preset,false),'google-dot');assert.deepEqual(applyDnsPreset(changed,''),changed);assert.equal(findDnsPreset(applyDnsPreset(preset,'cloudflare-doh'))?.id,'cloudflare-doh');
});

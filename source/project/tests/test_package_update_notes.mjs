import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';

const source = new URL('../webui/web/src/api/packageUpdateNotes.ts', import.meta.url);
assert.ok(existsSync(source), 'cumulative release notes loader is missing');
const { getPackageUpdateNotes, getKeeneticPanelUpdate } = await import(source.href);
const release = (build, body = `Changes ${build}`, extra = {}) => ({
  tag_name: `build${build}`, body, draft: false, prerelease: false,
  published_at: '2026-10-25T00:00:00Z', ...extra,
});
let calls = [];
function pages(values) {
  calls = [];
  globalThis.fetch = async (url, options) => {
    calls.push({ url, options });
    return Response.json(values[calls.length - 1] ?? []);
  };
}
// Exclude the installed release and future/draft/prerelease entries; sort by
// global Build, not API ordering or the engine's semantic version.
pages([
  [release(62), release(71), release(65), release(64), release(69),
   release(68), release(67), release(66), release(70), release(72),
   release(63, 'unpublished', { draft: true }),
   release(74, 'preview', { prerelease: true })],
]);
const notes = await getPackageUpdateNotes('1.3.1-asus6+b62', 71);
assert.equal(notes.complete, true);
assert.deepEqual(notes.releases.map(r => r.build), [64,65,66,67,68,69,70,71]);
assert.equal(notes.releases.at(-1).notes, 'Changes 71');
assert.equal(calls.length, 1);
assert.match(calls[0].url, /^https:\/\/api.github.com\/repos\/madworldpay\/nfqws2-asus-community\/releases\?per_page=30&page=1$/);
assert.equal(calls[0].options.credentials, 'omit');
assert.equal(calls[0].options.referrerPolicy, 'no-referrer');
assert.equal(calls[0].options.redirect, 'error');
assert.deepEqual(Object.keys(calls[0].options.headers), ['Accept']);

// Pagination must not assume that a numerically older release ends the range.
pages([Array.from({length:30}, (_, i) => release(i + 1)), [release(71), release(70)]]);
assert.deepEqual((await getPackageUpdateNotes('1.3.2-asus6+b69',71)).releases.map(r=>r.build), [70,71]);
assert.equal(calls.length,2);

// A real GitHub release page includes metadata for many package assets and
// can exceed one MiB even when every release body is short.
const largePage = Array.from({length:30}, (_, i) => release(100+i, `Changes ${100+i}`, {
  assets: Array.from({length:60}, (_, j) => ({
    name: `package-${i}-${j}.ipk`,
    state: 'uploaded',
    size: 1000,
    browser_download_url: `https://github.com/madworldpay/nfqws2-asus-community/releases/download/build${100+i}/package-${i}-${j}.ipk`,
    uploader: {login: 'madworldpay', metadata: 'x'.repeat(850)},
  })),
}));
assert.ok(Buffer.byteLength(JSON.stringify(largePage)) > 1024*1024);
pages([largePage, []]);
const largeNotes = await getPackageUpdateNotes('1.3.2-asus6+b128',129);
assert.equal(largeNotes.complete,true);
assert.equal(largeNotes.releases[0].notes,'Changes 129');
assert.equal(calls.length,2);

for(const native of ['1.3.2-69','1.3.2-r69']){
 pages([[release(70),release(71)]]);
 const nativeNotes=await getPackageUpdateNotes(native,71);
 assert.equal(nativeNotes.complete,true);
 assert.deepEqual(nativeNotes.releases.map(r=>r.build),[70,71]);
}

// Keenetic package revisions identify a package within a global Build.
pages([[release(126),release(128),release(129),release(127)]]);
assert.deepEqual(await getPackageUpdateNotes('1.3.2+b126-1',128),{
 from_build:126,to_build:128,complete:true,
 releases:[{build:127,notes:'Changes 127'},{build:128,notes:'Changes 128'}],
});
assert.equal(calls.length,1);

// Do not claim a complete changelog when target/middle text is missing or the
// fetch is bounded before the last page. Never invent a missing Build.
pages([[release(70)]]);
assert.equal((await getPackageUpdateNotes('1.3.2-asus6+b69',71)).complete,false);
pages([[release(70,null),release(71)]]);
const empty = await getPackageUpdateNotes('1.3.2-asus6+b69',71);
assert.equal(empty.complete,false);
assert.deepEqual(empty.releases.map(r=>r.build),[70,71]);
assert.equal(empty.releases[0].notes,'');
pages(Array.from({length:4},(_,page)=>Array.from({length:30},(_,i)=>release(page*30+i+1))));
assert.equal((await getPackageUpdateNotes('1.3.1-asus6+b62',71)).complete,false);
assert.equal(calls.length,4);

pages([[release(71)]]);
await assert.rejects(getPackageUpdateNotes('unknown',71));
await assert.rejects(getPackageUpdateNotes('1.3.2-asus6+b71',71));
await assert.rejects(getPackageUpdateNotes('1.3.2+b71-1',71));
await assert.rejects(getPackageUpdateNotes('1.3.2+b70',71));
await assert.rejects(getPackageUpdateNotes('1.3.2+b70-0',71));
assert.equal(calls.length,0,'invalid ranges must not contact GitHub');
pages([[release(71)]]);
const abort = new AbortController();abort.abort();
await assert.rejects(getPackageUpdateNotes('1.3.2-asus6+b70',71,abort.signal));
assert.equal(calls.length,0);
for (const response of [
  () => Response.json({message:'rate limit'}, {status:403}),
  () => Response.json({bad:'not a list'}),
  () => new Response('<html>bad</html>', {headers:{'Content-Type':'text/html'}}),
  () => new Response(' '.repeat(4*1024*1024+1), {headers:{'Content-Type':'application/json'}}),
]) {
  globalThis.fetch = async () => response();
  await assert.rejects(getPackageUpdateNotes('1.3.2-asus6+b70',71));
}
const panelRelease = (build, revision, arch, extra={}) => release(build, '', {
  tag_name:`keenetic-build${build}-r${revision}`,
  assets:[{name:`nfqws2-keenetic-community_1.4.0+b${build}-${revision}_${arch}.ipk`,state:'uploaded',size:1000}],
  ...extra,
});
pages([[panelRelease(102,2,'mips-3.4'),panelRelease(104,1,'aarch64-3.10',{draft:true}),panelRelease(102,3,'aarch64-3.10')]]);
assert.equal(await getKeeneticPanelUpdate('1.3.3+b102-1','aarch64-3.10'),'https://github.com/madworldpay/nfqws2-asus-community/releases/tag/keenetic-build102-r3');
pages([[panelRelease(102,1,'aarch64-3.10'),panelRelease(102,3,'mips-3.4'),panelRelease(103,1,'aarch64-3.10',{assets:[]})]]);
assert.equal(await getKeeneticPanelUpdate('1.3.3+b102-1','aarch64-3.10'),null);
pages([[panelRelease(108,1,'aarch64-3.10',{tag_name:'build108'}),
        panelRelease(109,2,'mipsel-3.4',{tag_name:'build109'}),
        panelRelease(110,1,'aarch64-3.10',{tag_name:'build110',prerelease:true})]]);
assert.equal(await getKeeneticPanelUpdate('1.3.3+b107-2','aarch64-3.10'),
             'https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build108');
console.log('PASS release notes and architecture-specific Keenetic updates');

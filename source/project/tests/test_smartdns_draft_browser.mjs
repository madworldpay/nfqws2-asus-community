import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { after, before, test } from 'node:test';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';

const { chromium } = await import(process.env.NFQWS_PLAYWRIGHT_MODULE || 'playwright');
const web = fileURLToPath(new URL('../webui/web/', import.meta.url));
const dir = await mkdtemp(join(tmpdir(), 'nfqws-smartdns-draft-'));
const en = JSON.parse(await readFile(join(web, 'src/translations/en.json'), 'utf8'));
let browser, server;

// Handwritten server snapshots stand in for authenticated HTTP on a router.
// The real configurator, form, preset mapping, state, and request client run here.
const profile = (label = 'Original DNS') => ({
  schema_version: 1,
  upstreams: [{
    id: 'household', label, protocol: 'dot', address: '9.9.9.9', port: 853,
    tls_name: 'dns.quad9.net', url: '', bootstrap: [], default: true,
    domains: [{ name: 'image.example.org', include_subdomains: true }],
  }],
  records: [{ name: 'fixed.example.org', include_subdomains: false,
    addresses: ['192.0.2.10'], checked_at: '2026-11-01' }],
});
const status = (state = 'idle') => ({
  schema_version: 1, state, request_id: null, preview_id: null, code: null,
  active_profile_hash: null, deadline_remaining_s: null, checks: [], conflicts: [],
});

before(async () => {
  await build({
    stdin: { resolveDir: web, loader: 'tsx', contents: `
      import React from 'react';import {createRoot} from 'react-dom/client';
      import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
      import {SmartDnsConfigurator} from './src/components/SmartDnsConfigurator';
      import {TranslationContext} from './src/context/TranslationContext';
      import en from './src/translations/en.json';
      const t=(k,values={})=>Object.entries(values).reduce(
        (text,[key,value])=>text.replaceAll('{{'+key+'}}', String(value)),
        k.split('.').reduce((v,p)=>v?.[p],en)||k);
      createRoot(document.getElementById('root')).render(
        <QueryClientProvider client={new QueryClient()}><TranslationContext.Provider value={{t,langcode:'en'}}>
          <SmartDnsConfigurator csrf="session" external={false}/>
        </TranslationContext.Provider></QueryClientProvider>);
    ` },
    bundle: true, platform: 'browser', format: 'iife', outfile: join(dir, 'fixture.js'),
    jsx: 'automatic', logLevel: 'silent', tsconfig: join(web, 'tsconfig.app.json'),
  });
  const script = await readFile(join(dir, 'fixture.js'));
  server = createServer((req, res) => {
    res.setHeader('Content-Type', req.url === '/fixture.js' ? 'text/javascript' : 'text/html');
    res.end(req.url === '/fixture.js' ? script : '<!doctype html><html><body><div id="root"></div><script src="/fixture.js"></script></body></html>');
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  browser = await chromium.launch({ headless: true, ...(process.env.NFQWS_CHROMIUM_EXECUTABLE ? { executablePath: process.env.NFQWS_CHROMIUM_EXECUTABLE } : {}) });
});
after(async () => {
  await browser?.close();
  if (server) await new Promise(resolve => server.close(resolve));
  await rm(dir, { recursive: true, force: true });
});

async function fixture(t, delayInitial = false, draft = profile(), ipv6Supported = false) {
  const page = await browser.newPage();
  page.setDefaultTimeout(5000);
  t.after(() => page.close());
  const model = { draft, polls: 0, saves: [], checks: 0, state: status(), normalize: null, preview: null,
    activeProfile: null, routing: 'inactive', dns: undefined, failStatus: false, resumeCode: null,
    liveOperation: undefined, restores: [], ipv6Checks: 0 };
  let release;
  const initial = new Promise(resolve => { release = resolve; });
  await page.route('**/index.php', async route => {
    const body = new URLSearchParams(route.request().postData());
    assert.equal(body.get('csrf_token'), 'session');
    let data;
    switch (body.get('cmd')) {
      case 'smartdnsconfigstatus': {
        model.polls++;
        if (model.failStatus) {
          await route.abort('failed');
          return;
        }
        const draft = structuredClone(model.draft);
        if (delayInitial && model.polls === 1) await initial;
        data = { status: model.state, prepared_rollback_id: model.preparedId, draft, active_profile: model.activeProfile, confirmed_profile: null,
          routing: model.routing, dns: model.dns, resume_code: model.resumeCode,
          live_operation: model.liveOperation, live_capability: model.liveCapability,
          ipv6_status_supported: ipv6Supported || undefined };
        break;
      }
      case 'smartdnsipv6status':
        assert.equal(ipv6Supported, true);
        model.ipv6Checks++;
        data = { schema_version: 1, default_route: 'present', nfqws2_setting: 'disabled' };
        break;
      case 'smartdnsdraft':
        model.draft = JSON.parse(body.get('profile'));
        model.saves.push(structuredClone(model.draft));
        if (model.normalize) model.draft = model.normalize(model.draft);
        data = { profile_hash: 'a'.repeat(64) };
        break;
      case 'smartdnslivevalidate':
        assert.equal(body.get('profile_hash'), model.state.active_profile_hash);
        assert.equal(body.get('active_profile_hash'), model.state.active_profile_hash);
        model.checks++;
        data = model.liveOperation = {
          schema_version: 1, state: 'preview_ready', request_id: body.get('request_id'),
          preview_id: model.preview.id, profile_hash: model.state.active_profile_hash,
          active_profile_hash: model.state.active_profile_hash, code: null,
        };
        break;
      case 'smartdnslivepreview':
        assert.equal(body.get('active_profile_hash'), model.state.active_profile_hash);
        assert.equal(body.get('preview_id'), model.preview.id);
        data = model.preview;
        break;
      case 'smartdnsvalidate':
        model.checks++;
        model.state = model.preview
          ? { ...status('preview_ready'), request_id: 'b'.repeat(32), preview_id: 'c'.repeat(32) }
          : status('failed');
        data = model.state;
        break;
      case 'smartdnsrollback':
        model.restores.push(body.get('request_id'));
        if (model.preparedId) {
          model.preparedId = undefined;
          data = model.state;
          break;
        }
        model.liveOperation = undefined;
        model.state = status('rolled_back');
        data = model.state;
        break;
      case 'smartdnspreview':
        data = model.preview;
        break;
      default: throw Error('Unexpected DNS mutation: ' + body.get('cmd'));
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(data) });
  });
  const firstRequest = page.waitForRequest(r => r.url().endsWith('/index.php'));
  await page.goto(`http://127.0.0.1:${server.address().port}`);
  await firstRequest;
  return { page, model, release };
}
const card = (page, label) => page.getByRole('button', { name: new RegExp(label + ' · DOT') });

test('a fresh installation shows an empty profile and keeps the current DNS', async t => {
  const { page, model } = await fixture(t, false, null);
  await page.getByText(en.smartdns.first_profile, { exact: true }).waitFor();
  await page.getByText(en.smartdns.profile_state.no_draft, { exact: true }).waitFor();
  assert.equal(await page.getByRole('button', { name: en.smartdns.connect, exact: true }).count(), 0);
  assert.deepEqual(model.saves, []);
  assert.equal(model.checks, 0);
});

// Enabling editing before the initial GET lets its late snapshot erase a choice.
test('the initial draft loads before profile editing becomes available', async t => {
  const { page, release } = await fixture(t, true);
  assert.equal(await page.getByRole('button', { name: en.smartdns.form.add_dns, exact: true }).isDisabled(), true,
    'a late initial snapshot must not overwrite an already editable profile');
  assert.equal(await page.getByRole('button', { name: en.smartdns.reload_draft, exact: true }).isDisabled(), true);
  release();
  await card(page, 'Original DNS').waitFor();
  assert.equal(await page.getByRole('button', { name: en.smartdns.form.add_dns, exact: true }).isEnabled(), true);
});

// Import/undo writes the server draft while this page remains mounted.
test('polling adopts an imported draft while the editor is clean', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').waitFor();
  model.draft = profile('Imported DNS');
  await card(page, 'Imported DNS').waitFor();
  assert.equal(await card(page, 'Original DNS').count(), 0);
  assert.equal(model.saves.length, 0, 'reading an import must not save or apply DNS');
  assert.equal(model.checks, 0);
});

test('polling preserves a locally selected preset and saves it on the first check', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').click();
  await page.getByRole('combobox', { name: en.smartdns.form.preset }).click();
  await page.getByRole('option', { name: 'Cloudflare — DoH', exact: true }).click();
  const nextPoll = page.waitForResponse(r => r.url().endsWith('/index.php') && new URLSearchParams(r.request().postData()).get('cmd') === 'smartdnsconfigstatus');
  model.draft = profile('Imported elsewhere');
  await (await nextPoll).finished();
  assert.equal(await card(page, 'Imported elsewhere').count(), 0, 'dirty input belongs to the user');
  const checked = page.waitForResponse(r => r.url().endsWith('/index.php') && new URLSearchParams(r.request().postData()).get('cmd') === 'smartdnsvalidate');
  await page.getByRole('button', { name: en.smartdns.validate, exact: true }).click();
  await (await checked).finished();
  assert.equal(model.saves.length, 1);
  const saved = model.saves[0];
  assert.equal(saved.upstreams[0].protocol, 'doh');
  assert.equal(saved.upstreams[0].url, 'https://cloudflare-dns.com/dns-query');
  assert.equal(saved.upstreams[0].id, 'household');
  assert.equal(saved.upstreams[0].default, true);
  assert.deepEqual(saved.upstreams[0].domains, [{ name: 'image.example.org', include_subdomains: true }]);
  assert.deepEqual(saved.records, [{ name: 'fixed.example.org', include_subdomains: false, addresses: ['192.0.2.10'], checked_at: '2026-11-01' }]);
});


test('server normalization after a successful check keeps its matching preview usable', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').click();
  await page.getByRole('textbox', { name: en.smartdns.form.domain, exact: true }).first().fill('IMAGE.EXAMPLE.ORG.');
  model.normalize = p => ({ ...p, upstreams: p.upstreams.map(s => ({ ...s,
    domains: s.domains.map(d => ({ ...d, name: d.name.toLowerCase().replace(/\.$/, '') })),
  })) });
  model.preview = {
    schema_version: 1, id: 'c'.repeat(32), profile_hash: 'a'.repeat(64), baseline_hash: 'd'.repeat(64),
    config: '# checked configuration', groups: [], overlaps: [], checks: [], dns_answered: true, expires_uptime: 600,
    scope: 'configuration_only', service_success_tested: false,
  };
  await page.getByRole('button', { name: en.smartdns.validate, exact: true }).click();
  await page.getByRole('button', { name: en.smartdns.connect, exact: true }).waitFor();
  assert.equal(await page.getByRole('button', { name: en.smartdns.connect, exact: true }).isEnabled(), true);
  assert.equal(model.saves.length, 1);
  assert.equal(model.saves[0].upstreams[0].domains[0].name, 'IMAGE.EXAMPLE.ORG.');
  assert.equal(await page.getByRole('textbox', { name: en.smartdns.form.domain, exact: true }).first().inputValue(), 'image.example.org');
});

test('a preview from another saved hash cannot cross a replaced draft revision', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').click();
  await page.getByRole('textbox', { name: en.smartdns.form.label, exact: true }).fill('My draft');
  model.normalize = () => profile('Another saved draft');
  model.preview = {
    schema_version: 1, id: 'c'.repeat(32), profile_hash: 'e'.repeat(64), baseline_hash: 'd'.repeat(64),
    config: '# another configuration', groups: [], overlaps: [], checks: [], expires_uptime: 600,
    scope: 'configuration_only', service_success_tested: false,
  };
  const previewResponse = page.waitForResponse(r => r.url().endsWith('/index.php') && new URLSearchParams(r.request().postData()).get('cmd') === 'smartdnspreview');
  await page.getByRole('button', { name: en.smartdns.validate, exact: true }).click();
  await (await previewResponse).finished();
  await card(page, 'Another saved draft').waitFor();
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  assert.equal(await page.getByRole('button', { name: en.smartdns.connect, exact: true }).count(), 0);
});

test('loading an imported draft leaves confirmed DNS behind the explicit restore guard', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').waitFor();
  model.state = { ...status('confirmed'), request_id: 'b'.repeat(32), active_profile_hash: 'f'.repeat(64) };
  model.draft = profile('Imported while connected');
  await card(page, 'Imported while connected').waitFor();
  assert.equal(await page.getByRole('button', { name: en.smartdns.validate, exact: true }).isDisabled(), true);
  assert.equal(await page.getByRole('button', { name: en.smartdns.reload_draft, exact: true }).isDisabled(), true);
  assert.equal(await page.getByRole('button', { name: en.smartdns.restore, exact: true }).isEnabled(), true);
  assert.equal(model.saves.length, 0);
  assert.equal(model.checks, 0);
});

test('dynamic dnsmasq sources are named once without exposing paths or changing DNS', async t => {
  const { page, model, release } = await fixture(t, true);
  model.dns = { state: 'partial', default_servers: ['192.0.2.53'], conditional_servers: [],
    dhcp_dns: [], client_overrides_observed: false, connectivity_tested: false,
    blocked_includes: ['conf-script', 'conf-dir', 'conf-dir', '/private/unknown-rule'] };
  model.state = { ...status('failed'), code: 'existing_dns_rules' };
  release();
  const warning = page.getByText(en.smartdns.dynamic_sources.replace('{{sources}}', 'conf-dir, conf-script'), { exact: true });
  await warning.waitFor();
  assert.equal(await page.getByText(/private\/unknown-rule/).count(), 0);
  assert.equal(await page.getByText(en.smartdns.errors.conflict, { exact: true }).count(), 0);
  assert.equal(await page.getByRole('button', { name: en.smartdns.repair_hook }).count(), 0);
  delete model.dns.blocked_includes;
  await warning.waitFor({ state: 'hidden' });
  await page.getByText(en.smartdns.errors.conflict, { exact: true }).waitFor();
  assert.deepEqual(model.saves, []);
  assert.equal(model.checks, 0);
  assert.deepEqual(model.restores, []);
});

test('connected DNS stays visible and only differing servers appear in DNS details', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').waitFor();
  model.state = { ...status('confirmed'), request_id: 'b'.repeat(32), active_profile_hash: 'f'.repeat(64) };
  model.routing = 'managed';
  model.activeProfile = profile();
  model.dns = { state: 'available', default_servers: ['127.0.0.1#6054'], conditional_servers: [],
    dhcp_dns: [], client_overrides_observed: false, connectivity_tested: false };
  await page.getByText(en.smartdns.confirmed, { exact: true }).waitFor();
  await page.getByText(en.smartdns.profile_state.draft_saved, { exact: true }).waitFor();
  const details = page.locator('details').filter({ hasText: en.smartdns.current_dns });
  assert.equal(await details.evaluate(el => el.open), false);
  await details.locator('summary').click();
  await details.getByText('127.0.0.1#6054', { exact: true }).waitFor();
  assert.equal(await details.getByText(/Original DNS/).count(), 0);
  model.draft = profile('Different draft');
  await card(page, 'Different draft').waitFor();
  await page.getByText(en.smartdns.profile_state.draft_differs, { exact: true }).waitFor();
  await details.getByText(/Original DNS/).waitFor();
  assert.equal(model.saves.length, 0);
});

test('loading a saved draft clears unsaved edits without writing or starting DNS', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').click();
  await page.getByRole('textbox', { name: en.smartdns.form.label, exact: true }).fill('Only in the editor');
  await page.getByText(en.smartdns.profile_state.unsaved, { exact: true }).waitFor();
  await page.getByRole('button', { name: en.smartdns.reload_draft, exact: true }).click();
  await card(page, 'Original DNS').waitFor();
  await page.getByText(en.smartdns.profile_state.unsaved, { exact: true }).waitFor({ state: 'hidden' });
  assert.deepEqual(model.saves, []);
  assert.equal(model.checks, 0);
});

test('a failed DNS restore exposes a retry for the same operation', async t => {
  const { page, model, release } = await fixture(t, true);
  const requestId = 'b'.repeat(32);
  model.state = { ...status('conflict'), request_id: requestId, code: 'dns_restore_failed' };
  model.liveOperation = {
    schema_version: 1, state: 'conflict', request_id: 'a'.repeat(32), preview_id: null,
    profile_hash: 'c'.repeat(64), active_profile_hash: 'd'.repeat(64), code: 'runtime_stop_failed',
  };
  release();

  await card(page, 'Original DNS').waitFor();
  const restore = page.getByRole('button', { name: en.smartdns.restore, exact: true });
  assert.equal(await restore.isEnabled(), true);
  await page.getByText('The router did not confirm that its previous DNS was restored.', { exact: true }).waitFor();
  assert.deepEqual(model.restores, []);
  await restore.click();
  await restore.waitFor({ state: 'hidden' });
  assert.deepEqual(model.restores, [requestId]);
  assert.deepEqual(model.saves, []);
});

test('an active profile without a draft never looks like an empty installation', async t => {
  const { page, model, release } = await fixture(t, true, null);
  model.state = { ...status('confirmed'), request_id: 'b'.repeat(32), active_profile_hash: 'f'.repeat(64) };
  model.activeProfile = profile('Current DNS');
  model.routing = 'managed';
  release();
  await card(page, 'Current DNS').waitFor();
  await page.getByText(en.smartdns.confirmed, { exact: true }).waitFor();
  await page.getByText(en.smartdns.profile_state.no_draft, { exact: true }).waitFor();
  assert.equal(await page.getByText(en.smartdns.first_profile, { exact: true }).count(), 0);
  assert.equal(await page.getByRole('button', { name: en.smartdns.reload_draft, exact: true }).isDisabled(), true);
  assert.deepEqual(model.saves, []);
});

test('a failed status poll or a resume warning cannot leave a green connection badge', async t => {
  const { page, model } = await fixture(t);
  model.state = { ...status('confirmed'), request_id: 'b'.repeat(32), active_profile_hash: 'f'.repeat(64) };
  model.activeProfile = profile();
  model.routing = 'managed';
  const connected = page.getByText(en.smartdns.confirmed, { exact: true });
  await connected.waitFor();
  await card(page, 'Original DNS').click();
  await page.getByRole('textbox', { name: en.smartdns.form.label, exact: true }).fill('My unsaved draft');
  model.failStatus = true;
  await page.getByText(en.smartdns.request_error, { exact: true }).waitFor();
  assert.equal(await connected.count(), 0);
  await page.getByText(en.smartdns.profile_state.unsaved, { exact: true }).waitFor();
  await card(page, 'My unsaved draft').waitFor();
  model.failStatus = false;
  model.resumeCode = 'routing_unknown';
  await page.getByText(en.smartdns.routing_unknown, { exact: true }).waitFor();
  assert.equal(await connected.count(), 0);
  model.resumeCode = null;
  await connected.waitFor();
  await page.getByText(en.smartdns.profile_state.unsaved, { exact: true }).waitFor();
  assert.deepEqual(model.saves, []);
});

test('a known saved hash rejects a mismatched preview at the same revision', async t => {
  const { page, model } = await fixture(t);
  await card(page, 'Original DNS').click();
  await page.getByRole('textbox', { name: en.smartdns.form.label, exact: true }).fill('My unchanged draft');
  // No normalization or external draft replacement: the editor revision stays
  // the one submitted by Check, while the returned preview belongs elsewhere.
  model.preview = {
    schema_version: 1, id: 'c'.repeat(32), profile_hash: 'e'.repeat(64), baseline_hash: 'd'.repeat(64),
    config: '# another configuration', groups: [], overlaps: [], checks: [], expires_uptime: 600,
    scope: 'configuration_only', service_success_tested: false,
  };
  const previewResponse = page.waitForResponse(r => r.url().endsWith('/index.php') && new URLSearchParams(r.request().postData()).get('cmd') === 'smartdnspreview');
  await page.getByRole('button', { name: en.smartdns.validate, exact: true }).click();
  await (await previewResponse).finished();
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  assert.equal(model.saves.length, 1);
  assert.equal(model.draft.upstreams[0].label, 'My unchanged draft');
  assert.equal(await page.getByRole('button', { name: en.smartdns.connect, exact: true }).count(), 0,
    'a matching editor revision cannot override the known submitted profile hash');
});

test('a prepared orphan requires an explicit DNS check and keeps the saved preview', async t => {
  const { page, model, release } = await fixture(t, true);
  model.state = { ...status('preview_ready'), request_id: 'b'.repeat(32), preview_id: 'c'.repeat(32) };
  model.preview = {
    schema_version: 1, id: 'c'.repeat(32), profile_hash: 'e'.repeat(64), baseline_hash: 'd'.repeat(64),
    config: '# saved configuration', groups: [], overlaps: [], checks: [], expires_uptime: 600,
    scope: 'configuration_only', service_success_tested: false,
  };
  model.preparedId = 'a'.repeat(32);
  release();
  const finish = page.getByRole('button', { name: en.smartdns.finish_preparation });
  const connect = page.getByRole('button', { name: en.smartdns.connect, exact: true });
  await finish.waitFor();
  assert.equal(await connect.count(), 0);
  assert.deepEqual(model.restores, []);
  await finish.click();
  await connect.waitFor({ timeout: 5000 });
  await page.getByText(en.smartdns.preparation_finished).waitFor({ timeout: 3000 });
  assert.deepEqual(model.restores, ['a'.repeat(32)]);
  assert.equal(model.saves.length, 0);
  assert.equal(model.checks, 0);
});

test('an initial saved preview can resume before this editor has submitted a hash', async t => {
  const { page, model, release } = await fixture(t, true);
  model.state = { ...status('preview_ready'), request_id: 'b'.repeat(32), preview_id: 'c'.repeat(32) };
  model.preview = {
    schema_version: 1, id: 'c'.repeat(32), profile_hash: 'e'.repeat(64), baseline_hash: 'd'.repeat(64),
    config: '# saved configuration', groups: [], overlaps: [], checks: [], expires_uptime: 600,
    scope: 'configuration_only', service_success_tested: false,
  };
  release();
  await page.getByRole('button', { name: en.smartdns.connect, exact: true }).waitFor();
  assert.equal(model.saves.length, 0);
  assert.equal(model.checks, 0);
});

test('active group results are read-only and expire if the running instance changes', async t => {
  const { page, model, release } = await fixture(t, true, null);
  const hash = 'f'.repeat(64), groupId = 'c'.repeat(32);
  model.routing = 'managed';
  model.state = { ...status('confirmed'), request_id: 'b'.repeat(32), active_profile_hash: hash };
  model.liveCapability = { schema_version: 1, active_profile_hash: hash, runtime_request_id: 'a'.repeat(32) };
  const servers = ['primary', 'backup', 'media'].map((id, i) => ({
    ...profile(id).upstreams[0], id, protocol: 'udp', tls_name: '', port: 53,
    address: '192.0.2.' + (i + 1), domains: [], default: i < 2,
  }));
  model.activeProfile = { schema_version: 1, upstreams: servers, records: [], category_routes: [{
    id: groupId, enabled: true, upstreams: ['media'],
    domains: [{ name: 'movie.example', include_subdomains: true }],
  }] };
  const group = { stage: 'upstream_group', name: 'example.com', profile_hash: hash };
  model.preview = {
    schema_version: 1, id: 'e'.repeat(32), profile_hash: hash, baseline_hash: 'd'.repeat(64),
    config: '', groups: [], overlaps: [], scope: 'dns_only', service_success_tested: false,
    dns_answered: true, checks: [
      { ...group, group_id: 'default', ok: true, state: 'degraded',
        answered_count: 1, failed_count: 1, not_checked_count: 0 },
      { ...group, group_id: groupId, ok: false, state: 'inconclusive',
        answered_count: 0, failed_count: 0, not_checked_count: 1 },
    ],
  };
  release();
  await page.getByText(en.smartdns.confirmed, { exact: true }).waitFor();
  await page.getByRole('button', { name: en.smartdns.validate, exact: true }).click();
  const heading = page.getByRole('heading', { name: en.smartdns.preview.group_checks });
  await heading.waitFor();
  await page.getByText(en.smartdns.preview.group_checks_hint, { exact: true }).waitFor();
  const rows = page.getByRole('listitem');
  const defaults = rows.filter({ hasText: 'Default group' });
  assert.match(await defaults.innerText(), /Partial response/);
  assert.match(await defaults.innerText(), /Answered 1 · No response 1 · Unchecked 0/);
  const media = rows.filter({ hasText: 'movie.example' }).filter({ hasText: 'Inconclusive' });
  assert.match(await media.innerText(), /Answered 0 · No response 0 · Unchecked 1/);
  for (const name of [en.smartdns.live.apply, en.smartdns.connect])
    assert.equal(await page.getByRole('button', { name, exact: true }).count(), 0);
  assert.deepEqual(model.saves, []);
  assert.equal(model.checks, 1);
  model.liveCapability.runtime_request_id = 'e'.repeat(32);
  await heading.waitFor({ state: 'hidden' });
});

test('only an explicit IPv6 check reads status and leaves the DNS draft alone', async t => {
  const { page, model } = await fixture(t, false, profile(), true);
  const check = page.getByRole('button', { name: en.smartdns.ipv6_status.check });
  await check.waitFor();
  assert.equal(model.ipv6Checks, 0);
  await check.click();
  await page.getByText(en.smartdns.ipv6_status.route_present, { exact: true }).waitFor();
  await page.getByText(en.smartdns.ipv6_status.nfqws_disabled, { exact: true }).waitFor();
  assert.equal(model.ipv6Checks, 1);
  assert.deepEqual(model.saves, []);
});

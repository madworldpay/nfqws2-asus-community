import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { mkdir, readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';

const { chromium } = await import(process.env.NFQWS_PLAYWRIGHT_MODULE || 'playwright');
const web = fileURLToPath(new URL('../webui/web/', import.meta.url));
const compact = await readFile(new URL('../webui/web/public/compact-viewport.css', import.meta.url));
const panelCss = await readFile(new URL('../webui/web/src/index.css', import.meta.url), 'utf8');
const installJob = {
  id: 'c'.repeat(32), kind: 'install', state: 'queued', started_at: 1, finished_at: null,
  code: null, tests: [], completed_tests: [], current_group: null,
};
const measuredOnly = process.env.NFQWS_HEADER_MEASURED_IMPORT === '1';
const localPicker = measuredOnly || process.env.NFQWS_HEADER_LOCAL_PICKER === '1';
const measured = { id: '7'.repeat(32), result: '8'.repeat(32) };
const measuredRaw = '{"fixture":"sealed measurement from the first round"}';
const measuredHash = createHash('sha256').update(measuredRaw).digest('hex');
const packageVersions = {
  'asus-entware': '1.3.2-asus6+b128',
  openwrt: '1.3.2-128',
  'keenetic-entware': '1.5.3+b128-5',
};
const calls = [];
const bundle = await build({ stdin: { resolveDir: web, loader: 'tsx', contents: `
  import React from 'react'; import {createRoot} from 'react-dom/client';
  import {QueryClientProvider} from '@tanstack/react-query';
  import {createRootRoute,createRoute,createRouter,RouterProvider,Outlet,useNavigate} from '@tanstack/react-router';
  import {queryClient} from './src/api/client'; import {App} from './src/components/App';
  import {DpiTerminalDialog} from './src/components/DpiTerminalDialog';
  import {Layout} from './src/components/Layout'; import {useAppStore} from './src/store/useAppStore';
  useAppStore.setState({auth:true});
  function Panel() { return <App showFilesTabs={false}/>; }
  function DpiPage(){const navigate=useNavigate();return <App showFilesTabs={false} scrollContent><DpiTerminalDialog embedded csrfToken='fixture' onClose={()=>void navigate({to:'/'})}/></App>;}
  const root=createRootRoute({component:Outlet});
  const index=createRoute({getParentRoute:()=>root,path:'/',component:Panel});
  const tools=createRoute({getParentRoute:()=>root,path:'/tools/$tool',component:DpiPage});
  const router=createRouter({routeTree:root.addChildren([index,tools])});
  createRoot(document.getElementById('root')).render(<QueryClientProvider client={queryClient}><Layout><RouterProvider router={router}/></Layout></QueryClientProvider>);
` }, bundle: true, platform: 'browser', format: 'iife', write: false, outfile: '/fixture.js', jsx: 'automatic', external: ['/community/*'], loader: { '.py': 'text', '.sh': 'text' },
tsconfig: web + '/tsconfig.app.json', logLevel: 'silent', define: { 'process.env.APP_VERSION': '"0.1.4"' } });
let server, browser;
try {
  server = createServer(async (req, res) => {
    if (req.method !== 'POST') {
      if (/^\/community\/[A-Za-z0-9_.-]+$/.test(req.url)) {
        try { res.setHeader('Content-Type', req.url.endsWith('.webp') ? 'image/webp' : 'image/png'); res.end(await readFile(new URL('../webui/web/public' + req.url, import.meta.url))); }
        catch { res.statusCode = 404; res.end(); }
        return;
      }
      const file = bundle.outputFiles.find(file => file.path.endsWith(req.url));
      res.setHeader('Content-Type', req.url.endsWith('.js') ? 'text/javascript' : req.url.endsWith('.css') ? 'text/css' : 'text/html');
      res.end(req.url === '/compact.css' ? compact : file ? file.contents : '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/fixture.css"><link rel="stylesheet" href="/compact.css"></head><body><div id="root"></div><script src="/fixture.js"></script></body></html>');
      return;
    }
    let raw = ''; for await (const chunk of req) raw += chunk;
    const params = req.headers['content-type']?.startsWith('multipart/form-data')
      ? new URLSearchParams([...await new Response(raw, { headers: { 'Content-Type': req.headers['content-type'] } }).formData()].map(([key, value]) => [key, String(value)]))
      : new URLSearchParams(raw);
    res.setHeader('Content-Type', 'application/json');
    const cmd = params.get('cmd');
    if (measuredOnly) calls.push(Object.fromEntries(params));
    if (cmd === 'status') res.end(JSON.stringify({
      status: 0, platform: req.headers['x-platform'], nfqws2: true, anonym: true, authenticated: false,
      csrf_token: 'fixture', version: packageVersions[req.headers['x-platform']], service: false,
      strategy_picker: localPicker && req.headers['x-platform'] === 'asus-entware',
    }));
    else if (cmd === 'dpiterminalinfo') res.end(JSON.stringify({ available: false, installed: false, code: 'not_installed' }));
    else if (cmd === 'sharesavedrefresh') res.end(JSON.stringify({
      code: 'ready', skipped: 0, scan_truncated: false,
      reports: Array.from({length: 10}, (_, i) => ({
        id: String(i).repeat(32), sha256: String(i).repeat(64), bytes: 25000,
        filename: 'dpi_detector_results-20261227-11572' + i + '.txt',
      })),
    }));
    else if (cmd === 'dpiinstall') res.end(JSON.stringify(installJob));
    else if (cmd === 'dpistatus') res.end(JSON.stringify({
      available: {available: true, code: 'ready'}, installed: {installed: false, version: null},
      active: null, version: 'v5.0.0-alpha.22', default_tests: [1, 2],
      history: [
        {...installJob, id: 'd'.repeat(32), state: 'failed', finished_at: 3, code: 'unsupported_binary'},
        {...installJob, state: 'failed', finished_at: 2, code: 'download_failed'},
      ],
    }));
    else if (cmd === 'smartdnsconfigstatus') res.end(JSON.stringify({
      routing: 'inactive',
      status: { schema_version: 1, state: 'idle', request_id: null, preview_id: null, deadline_remaining_s: null },
    }));
    else if (measuredOnly && cmd === 'pickerexport') res.end(JSON.stringify({
      raw: measuredRaw, sha256: req.headers['x-damaged'] ? '0'.repeat(64) : measuredHash,
      filename: `NFQWS2_MEASURED_${measured.result}.json`,
    }));
    else if (measuredOnly && cmd === 'importstatus') res.end(JSON.stringify({
      state: 'idle', id: null, can_undo: false, config_saved: false, dns_draft_saved: false,
    }));
    else if (measuredOnly && cmd === 'importinspect') res.end(JSON.stringify({
      values: { NFQWS_ARGS: '--filter-tcp=443' }, ports: {}, resources: [],
      dns_sources: [], context: { purpose: 'Замер из первого прогона' },
      source: null, ignored: [], input_sha256: measuredHash,
    }));
    else if (measuredOnly && cmd === 'importprepare') res.end(JSON.stringify({
      ready: true, problems: [], warnings: [], required: { files: [], shared: [] },
      affected_blocks: [], config: 'fixture', changes: [{ key: 'NFQWS_ARGS', before: '', after: '--filter-tcp=443' }],
      files: [], draft: null, old_draft: null, digest: measuredHash, proof: 'fixture',
    }));
    else { res.statusCode = 400; res.end(JSON.stringify({ error: 'unexpected_command' })); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  browser = await chromium.launch({ headless: true, ...(process.env.NFQWS_CHROMIUM_EXECUTABLE ? { executablePath: process.env.NFQWS_CHROMIUM_EXECUTABLE } : {}) });
  if (measuredOnly) for (const damaged of [false, true]) {
    calls.length = 0;
    const page = await browser.newPage({ extraHTTPHeaders: {
      'x-platform': 'asus-entware', ...(damaged ? { 'x-damaged': '1' } : {}),
    } });
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(ref => {
      sessionStorage.setItem('nfqws-picker-import-v1', JSON.stringify(ref));
      localStorage.setItem('lang', JSON.stringify('ru'));
    }, measured);
    await page.goto(`http://127.0.0.1:${server.address().port}/?picker-import=1`);
    const dialog = page.getByRole('dialog', { name: 'Импорт профиля' });
    await dialog.waitFor();
    const preview = dialog.getByRole('button', { name: 'Предпросмотр', exact: true }).filter({ hasText: 'Предпросмотр' });
    const save = dialog.getByRole('button', { name: 'Сохранить выбранное', exact: true }).filter({ hasText: 'Сохранить выбранное' });
    if (damaged) {
      await dialog.getByRole('alert').waitFor();
      assert.equal(await preview.isEnabled(), false);
      assert.equal(calls.some(p => p.cmd === 'importinspect'), false);
    } else {
      await preview.and(page.locator(':enabled')).waitFor();
      assert.deepEqual(calls.filter(p => p.cmd === 'pickerexport'), [
        { cmd: 'pickerexport', csrf_token: 'fixture', ...measured },
      ]);
      assert.deepEqual(calls.filter(p => p.cmd === 'importinspect').map(p => JSON.parse(p.documents)), [[measuredRaw]]);
      assert.equal(calls.some(p => p.cmd === 'importprepare'), false);
      assert.equal(await save.isEnabled(), false);
      await preview.click();
      await save.and(page.locator(':enabled')).waitFor();
      assert.deepEqual(calls.filter(p => p.cmd === 'importprepare').map(p => JSON.parse(p.documents)), [[measuredRaw]]);
    }
    assert.equal(calls.some(p => p.cmd === 'importapply' || p.cmd === 'pickerapply'), false);
    assert.equal(await page.evaluate(() => sessionStorage.getItem('nfqws-picker-import-v1')), null);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(damaged ? 'PASS refused a damaged measurement document' : 'PASS explicit Import preview for a sealed earlier measurement');
  }
  if (process.env.NFQWS_HEADER_EXPORT === '1') {
    const file = (type, data) => {
      const buf = Buffer.from(JSON.stringify({ type: 'nfqws2_' + type, schema_version: 2, ...data }));
      return {
        type, filename: 'NFQWS2_' + type.toUpperCase() + '_2026-01-01_00-00-00Z.json',
        byte_length: buf.length, sha256: createHash('sha256').update(buf).digest('hex'),
        data_base64: buf.toString('base64'),
      };
    };
    const exportData = process.env.NFQWS_HEADER_EXPORT_FILE
      ? JSON.parse(await readFile(process.env.NFQWS_HEADER_EXPORT_FILE, 'utf8'))
      : { version: 4, submission_id: 'abcef012-0000-4000-8000-0123456789ab', files: [
        file('strategy', { mode: 'config' }),
        file('resources', { files: [], package_files: [], audit: { complete: true } }),
      ] };
    const digest = s => createHash('sha256').update(s).digest('hex');
    const expected = digest(JSON.stringify(exportData) + '\n');
    for (const [platform, mode, phone] of [
      ['asus-entware', 'download', false], ['keenetic-entware', 'download', true],
      ['openwrt', 'save', false], ['asus-entware', 'cancel', false],
      ['keenetic-entware', 'damaged', false], ['asus-entware', 'write-error', false],
    ]) {
      const page = await browser.newPage({ viewport: phone ? {width:390,height:844} : {width:1306,height:900},
        acceptDownloads: true, extraHTTPHeaders: { 'x-platform': platform } });
      page.setDefaultTimeout(7500);
      const errors = [], requests = [], downloads = [];
      page.on('pageerror', e => errors.push(e.message));
      page.on('download', d => downloads.push(d));
      await page.addInitScript(mode => {
        localStorage.setItem('lang', JSON.stringify('ru'));
        window.events = [];
        if (mode === 'download') return;
        window.showSaveFilePicker = async options => {
          window.events.push('picker');
          if (!options.suggestedName.endsWith('.json')) throw Error('name');
          if (mode === 'cancel') throw new DOMException('cancelled','AbortError');
          return { createWritable: async () => {
            window.events.push('create');
            return {
              write: async blob => {
                window.events.push('write');
                if (mode === 'write-error') throw Error('disk');
                window.saved = await blob.text();
              },
              close: async () => window.events.push('close'),
              abort: async () => window.events.push('abort'),
            };
          } };
        };
      }, mode);
      const local = 'http://127.0.0.1:' + server.address().port;
      await page.route('**/*', async route => {
        const req = route.request(), url = new URL(req.url());
        if (url.hostname !== 'panel.test' && url.origin !== local) return route.abort();
        const cmd = new URLSearchParams(req.postData() || '');
        if (cmd.get('cmd') === 'strategyexport') {
          requests.push(Object.fromEntries(cmd));
          const reply = structuredClone(exportData);
          if (mode === 'damaged') reply.files.at(-1).sha256 = 'f'.repeat(64);
          return route.fulfill({ json: reply });
        }
        if (/^(share|dpi|support)/.test(cmd.get('cmd') || '')) requests.push({cmd:cmd.get('cmd')});
        if (url.hostname === 'panel.test')
          return route.fulfill({response: await route.fetch({url:local + url.pathname + url.search})});
        return route.continue();
      });
      await page.goto(mode === 'download' ? 'http://panel.test/' : local + '/');
      assert.equal(await page.evaluate(() => window.isSecureContext), mode !== 'download');
      const button = name => page.getByRole('button', {name, exact:true});
      if (phone) await button('Развернуть меню').click();
      const action = button('Экспорт в файл');
      await action.waitFor();
      const waitFile = mode === 'download' ? page.waitForEvent('download') : null;
      await action.evaluate(el => { el.click(); el.click(); });
      if (waitFile) {
        const dl = await waitFile;
        assert.match(dl.suggestedFilename(), /^NFQWS2_.+\.json$/);
        assert.equal(digest(await readFile(await dl.path())), expected);
      } else {
        await page.waitForFunction(() => window.events.includes('picker'));
        await action.and(page.locator(':enabled')).waitFor();
        const sequence = await page.evaluate(() => window.events);
        if (mode === 'save') {
          assert.deepEqual(sequence, ['picker','create','write','close']);
          assert.equal(digest(await page.evaluate(() => window.saved)), expected);
        } else if (mode === 'write-error') assert.deepEqual(sequence, ['picker','create','write','abort']);
        else assert.deepEqual(sequence, ['picker']);
      }
      if (['damaged','write-error'].includes(mode)) await page.getByRole('alert').waitFor();
      else assert.equal(await page.getByRole('alert').count(),0);
      assert.equal(await page.getByRole('dialog').count(),0);
      assert.equal(downloads.length, mode === 'download' ? 1 : 0);
      assert.deepEqual(requests, mode === 'cancel' ? [] : [{cmd:'strategyexport',csrf_token:'fixture'}]);
      assert.deepEqual(errors,[]);
      console.log('PASS one-click',platform,mode,phone ? 'mobile':'desktop');
      await page.close();
    }
  }
  const platforms = process.env.NFQWS_HEADER_PLATFORM ? [process.env.NFQWS_HEADER_PLATFORM] : ['asus-entware', 'openwrt', 'keenetic-entware'];
  if (!measuredOnly && process.env.NFQWS_HEADER_EXPORT !== '1') {
    for (const viewport of [{width: 1255, height: 750}, {width: 360, height: 640}]) {
      const page = await browser.newPage({viewport, extraHTTPHeaders: {'x-platform': 'asus-entware'}});
      page.setDefaultTimeout(7500);
      await page.addInitScript(() => localStorage.setItem('lang', JSON.stringify('ru')));
      await page.goto(`http://127.0.0.1:${server.address().port}/tools/dpi-detector`);
      await page.addStyleTag({content: panelCss});
      await page.getByText('unsupported_binary', {exact: true}).waitFor();
      await page.getByRole('button', {name: 'Установить DPI Detector', exact: true}).click();
      await page.getByRole('button', {name: 'Согласен, установить', exact: true}).click();
      await page.getByText('download_failed', {exact: true}).waitFor();
      assert.equal(await page.getByText('unsupported_binary', {exact: true}).count(), 0);
      const last = page.getByRole('button', {name: /^Скачать TXT:/}).last();
      await last.waitFor();
      await page.locator('main').evaluate(el => {el.scrollTop = el.scrollHeight;});
      const box = await last.boundingBox();
      assert.ok(box && box.y > 0 && box.y + box.height <= viewport.height);
      assert.ok(box.x >= 0 && box.x + box.width <= viewport.width);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
      await page.close();
    }
  }
  assert.ok(platforms.every(value => ['asus-entware', 'openwrt', 'keenetic-entware'].includes(value)));
  const viewports = [
    { width: 1306, height: 900, phone: false },
    { width: 1024, height: 768, phone: false },
    { width: 965, height: 520, phone: false },
    { width: 390, height: 844, phone: true },
    { width: 844, height: 390, phone: true },
  ];
  for (const platform of measuredOnly || process.env.NFQWS_HEADER_EXPORT === '1' ? [] : platforms) for (const language of ['ru', 'en']) for (const theme of ['dark', 'light']) {
    const ru = language === 'ru';
    const labels = {
      navigation: ru ? 'Разделы панели' : 'Panel sections',
      open: ru ? 'Развернуть меню' : 'Expand menu',
      close: ru ? 'Свернуть меню' : 'Collapse menu',
      settings: ru ? 'Настройки' : 'Settings',
      lists: ru ? 'Списки' : 'Lists',
      save: ru ? 'Сохранить' : 'Save',
      start: ru ? 'Запустить' : 'Start',
      help: ru ? 'С чего начать' : 'Getting started',
      ark: ru ? 'Проверка ARK' : 'ARK check',
      import: ru ? 'Импорт стратегий' : 'Import strategies',
      export: ru ? 'Экспорт в файл' : 'Export to file',
      support: ru ? 'Поддержать проект' : 'Support the project',
      proxy: ru ? 'Прокси для Telegram' : 'Telegram proxy',
    };
    for (const { phone, ...viewport } of viewports) {
      const page = await browser.newPage({
        viewport, hasTouch: phone, colorScheme: theme, reducedMotion: 'reduce', extraHTTPHeaders: { 'x-platform': platform },
      });
      page.setDefaultTimeout(8000);
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.addInitScript(({ language, theme }) => {
        localStorage.setItem('lang', JSON.stringify(language));
        localStorage.setItem('theme', theme);
      }, { language, theme });
      await page.goto(`http://127.0.0.1:${server.address().port}/`);

      const label = `${platform}/${language}/${theme}/${viewport.width}x${viewport.height}`;
      const header = page.locator('header');
      const navigation = page.getByRole('navigation', { name: labels.navigation, exact: true });
      const button = (container, name) => container.getByRole('button', { name, exact: true });
      const tab = (container, name) => container.getByRole('tab', { name, exact: true });
      const sidebarLayout = !phone && viewport.width >= 1000 && viewport.height >= 601;
      const dpi = button(header, 'DPI Detector');
      const sidebarDpi = tab(navigation, 'DPI Detector');
      const headerBadge = header.locator('.MuiChip-root');
      const sidebarBadge = navigation.locator('.MuiChip-root');
      const tabRow = navigation.getByRole('tablist');
      if (sidebarLayout && theme === 'light' && viewport.width === 1306) {
        const lists = tab(navigation, labels.lists);
        await lists.waitFor();
        const box = await lists.boundingBox();
        const checkRing = async el => {
          const style = await el.evaluate(el => {
            const css = getComputedStyle(el);
            return [css.outlineWidth, css.outlineStyle, css.outlineColor, css.outlineOffset];
          });
          assert.deepEqual(style.slice(0,3),['2px','solid','rgb(21, 85, 140)']);
          assert.ok(parseInt(style[3],10)<=-2);
        };
        await lists.waitFor();
        await lists.hover();
        await checkRing(lists);
        assert.deepEqual(await lists.boundingBox(),box);
        if(ru && process.env.NFQWS_HEADER_SCREENSHOT_DIR){
          const dir=process.env.NFQWS_HEADER_SCREENSHOT_DIR;
          await mkdir(dir,{recursive:true});
          await page.screenshot({path:dir+'/left-hover.png',animations:'disabled'});
        }
        await button(navigation, labels.close).hover();
        await checkRing(button(navigation,labels.close));
        await button(navigation,labels.help).hover();
        await checkRing(button(navigation,labels.help));
        await page.mouse.move(825,500);
        await page.keyboard.press('Tab');
        await button(navigation, labels.close).focus();
        await checkRing(button(navigation,labels.close));
      }
      const rabbit = navigation.locator('.rabbit-build-stage');
      const compactMenu = button(header, labels.open);
      const assertTopControls = async () => {
        for (const name of [labels.import, labels.export, labels.start, labels.save]) {
          await button(header, name).waitFor();
        }
      };
      const assertHeaderTools = async () => {
        for (const name of [labels.help, 'DPI Detector']) await button(header, name).waitFor();
        if (platform !== 'keenetic-entware') await button(header, labels.ark).waitFor();
        await headerBadge.waitFor();
      };

      assert.equal(await header.locator('h2').innerText(), 'NFQWS2 COMMUNITY');
      await button(header, labels.import).waitFor();
      await button(header, labels.save).waitFor();
      if (phone) {
        await compactMenu.waitFor();
        assert.equal(await navigation.count(), 0, `${label}: drawer starts closed`);
        assert.equal(await header.locator('.MuiChip-root').count(), 0, `${label}: version is in the phone drawer`);
        assert.equal(await dpi.count(), 0, `${label}: DPI is in the phone drawer`);
        await compactMenu.click();
        await navigation.waitFor();
        await sidebarBadge.waitFor();
        await button(navigation, labels.help).waitFor();
        await button(navigation, labels.export).waitFor();
        await button(navigation, labels.start).waitFor();
        if (platform !== 'keenetic-entware') await button(navigation, labels.ark).waitFor();
        await tab(navigation, 'DPI Detector').waitFor();
        assert.equal(await rabbit.count(), 0, `${label}: artwork is absent on phones`);
      } else {
        await assertTopControls();
        assert.equal(await compactMenu.count(), 0, `${label}: desktop header has no drawer trigger`);
        const [row, nav, toolbar] = await Promise.all([
          tabRow.boundingBox(), navigation.boundingBox(), header.boundingBox(),
        ]);
        if (sidebarLayout) {
          await sidebarBadge.waitFor();
          await button(navigation, labels.help).waitFor();
          await sidebarDpi.waitFor();
          if (platform !== 'keenetic-entware') await button(navigation, labels.ark).waitFor();
          assert.equal(await dpi.count(), 0, `${label}: DPI is in the left rail`);
          assert.equal(await headerBadge.count(), 0, `${label}: version is in the left rail`);
          assert.ok(nav.x + nav.width <= toolbar.x + 1, `${label}: sections are to the left of the toolbar`);
          assert.ok(row.x >= nav.x && row.x + row.width <= nav.x + nav.width + 1, `${label}: sections stay inside the left rail`);
          await rabbit.waitFor();
          const [stage, sprite] = await Promise.all([
            rabbit.boundingBox(), rabbit.locator('.rabbit-build-off').boundingBox(),
          ]);
          assert.ok(Math.abs(sprite.width - 100.92544) <= 0.2, `${label}: original sprite width ${sprite.width}`);
          assert.ok(Math.abs(sprite.height - 151.38816) <= 0.2, `${label}: original sprite height ${sprite.height}`);
          assert.ok(sprite.y + sprite.height <= row.y + 1, `${label}: Frank is above the navigation sections`);
          assert.ok(Math.abs(stage.x + stage.width / 2 - (nav.x + nav.width / 2)) <= 1,
            `${label}: Frank is centered in the sidebar`);
        } else {
          await assertHeaderTools();
          assert.ok(nav.y >= toolbar.y + toolbar.height - 1, `${label}: short-window sections are below the toolbar`);
          assert.equal(await rabbit.count(), 0, `${label}: artwork leaves space in short windows`);
        }
      }

      const orientation = await tabRow.getAttribute('aria-orientation');
      if (phone || sidebarLayout) assert.equal(orientation, 'vertical', `${label}: navigation is vertical`);
      else assert.notEqual(orientation, 'vertical', `${label}: short-window navigation is horizontal`);
      await tab(tabRow, labels.settings).waitFor();
      await tab(tabRow, labels.lists).waitFor();
      await tabRow.getByRole('tab', { name: /^SmartDNS/ }).waitFor();
      const pickerLinks = tabRow.locator('a[href="/tools/strategy-picker"]');
      assert.equal(await pickerLinks.count(), localPicker && platform === 'asus-entware' ? 1 : 0, `${label}: strategy picker availability`);
      if (localPicker && platform === 'asus-entware') {
        const logs = tab(tabRow, ru ? 'Журнал событий' : 'Logs');
        assert.equal(await logs.evaluate(node => node.nextElementSibling?.getAttribute('href')), '/tools/strategy-picker', `${label}: strategy picker follows logs`);
        assert.equal(await pickerLinks.evaluate(node => node.nextElementSibling?.getAttribute('href')), '/tools/orchestrator', `${label}: orchestrator follows strategy picker`);
      }

      if (phone) {
        await tab(tabRow, labels.settings).click();
        await navigation.waitFor({ state: 'hidden' });
      } else {
        await header.locator('button img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        const result = await header.evaluate(node => ({
          split: [...node.querySelectorAll('[data-export-actions] button')].map(button => {
            const { x, width, right } = button.getBoundingClientRect();
            const parent = button.closest('[data-export-actions]').getBoundingClientRect();
            return { x, width, right, parentX: parent.x, parentRight: parent.right, overflow: button.scrollWidth - button.clientWidth };
          }),
          controls: [...node.querySelectorAll('button,.MuiChip-root,[data-export-actions]')].filter(el => !el.parentElement.closest('[data-export-actions]')).map(control => {
            const { x, y, width, height } = control.getBoundingClientRect();
            return { x, y, width, height, text: control.getAttribute('aria-label') || control.textContent };
          }),
          transfers: [...node.querySelectorAll('button img')].map(image => ({
            src: image.src, loaded: image.complete && image.naturalWidth > 0, width: image.getBoundingClientRect().width,
          })),
          width: document.documentElement.clientWidth,
        }));
        for (const name of ['import-937c2946.png', 'export-e9a226cd.png']) {
          const image = result.transfers.find(value => value.src.endsWith(name));
          assert.ok(image?.loaded && image.width >= (sidebarLayout ? 19 : 28), `${label}: visible loaded rabbit for ${name}`);
        }
        assert.equal(result.split.length,2);
        const [saveFile, options] = result.split;
        assert.ok(saveFile.width >= 28 && options.width >= 24 && saveFile.right <= options.x + 1 &&
          options.right <= options.parentRight + 1 && saveFile.overflow <= 1, label + ': ' + JSON.stringify(result.split));
        for (const control of result.controls) {
          assert.ok(Math.abs(control.height - 36) <= 1, `${label}: ${control.text} height ${control.height}`);
          assert.ok(control.x >= -1 && control.x + control.width <= result.width + 1, `${label}: ${control.text} fits the viewport`);
        }
        if (sidebarLayout) {
          assert.equal(new Set(result.controls.map(control => Math.round(control.y))).size, 1, `${label}: actions occupy one row as in Build 127`);
          assert.equal(new Set(result.controls.map(control => Math.round(control.width))).size, 1, `${label}: actions have equal widths as in Build 127`);
          const proxy = button(navigation, labels.proxy);
          const support = button(navigation, labels.support);
          const [supportPosition, proxyPosition] = await Promise.all([support.boundingBox(), proxy.boundingBox()]);
          assert.ok(supportPosition.y >= proxyPosition.y + proxyPosition.height - 1, `${label}: Telegram proxy directly above support`);
          const collapse = button(navigation, labels.close);
          const expand = button(navigation, labels.open);
          await collapse.click();
          await tabRow.waitFor({ state: 'hidden' });
          await rabbit.waitFor({ state: 'hidden' });
          assert.equal(await expand.getAttribute('aria-expanded'), 'false');
          await assertTopControls();
          await assertHeaderTools();
          await expand.click();
          await tabRow.waitFor();
          await rabbit.waitFor();
          assert.equal(await collapse.getAttribute('aria-expanded'), 'true');
          await assertTopControls();
        }
      }

      if (ru && theme === 'dark' && (viewport.width === 1306 || viewport.width === 390)) {
        if (phone) {
          await compactMenu.click();
          await tab(navigation, 'DPI Detector').click();
          await navigation.waitFor({ state: 'hidden' });
        } else {
          await button(navigation, labels.support).click();
          const supportMenu = page.getByRole('menu');
          await supportMenu.waitFor();
          await page.keyboard.press('Escape');
          await supportMenu.waitFor({ state: 'hidden' });
          await button(navigation, labels.proxy).click();
          const proxyDialog = page.getByRole('dialog', { name: 'Установка и обновление прокси Telegram' });
          await proxyDialog.waitFor();
          await page.keyboard.press('Escape');
          await proxyDialog.waitFor({ state: 'hidden' });
          await sidebarDpi.click();
        }
        const dpiSection = page.getByRole('region', { name: 'DPI Detector' });
        await dpiSection.waitFor();
        await page.locator('header').waitFor({state:'visible'});
        assert.equal(await page.getByRole('dialog', {name:'DPI Detector'}).count(),0);
        await dpiSection.locator('button[aria-label="Закрыть"]').click();
        await dpiSection.waitFor({ state: 'hidden' });
      }

      assert.equal(await header.locator('.rabbit-build-sprite').count(), 0, `${label}: the header contains no status artwork`);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), `${label}: no horizontal page overflow`);
      if (process.env.NFQWS_HEADER_SCREENSHOT_DIR && platform === (process.env.NFQWS_HEADER_PLATFORM || 'openwrt') && ru) {
        await mkdir(process.env.NFQWS_HEADER_SCREENSHOT_DIR, { recursive: true });
        await page.screenshot({ path: `${process.env.NFQWS_HEADER_SCREENSHOT_DIR}/panel-${theme}-${viewport.width}x${viewport.height}.png` });
      }
      assert.deepEqual(errors, [], label);
      console.log(`PASS ${label}: ${phone ? 'phone drawer' : sidebarLayout ? 'original desktop layout' : 'original short-window layout'}`);
      await page.close();
    }
  }
} finally { await browser?.close(); if (server) await new Promise(resolve => server.close(resolve)); }

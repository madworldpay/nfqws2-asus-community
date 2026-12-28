import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';

const { chromium } = await import(process.env.NFQWS_PLAYWRIGHT_MODULE || 'playwright');
const web = fileURLToPath(new URL('../webui/web/', import.meta.url));
const origin = 'http://panel.test/';
// Mount the real App. Testing LoginDialog alone misses the parent switching
// to its loading indicator on a background refetch after an empty 401.
const bundle = await build({
  stdin: { resolveDir: web, loader: 'tsx', contents: `
    import React from 'react';
    import {createRoot} from 'react-dom/client';
    import {focusManager, QueryClientProvider} from '@tanstack/react-query';
    import {createRootRoute, createRouter, RouterProvider} from '@tanstack/react-router';
    import {API, queryClient} from './src/api/client';
    import {App} from './src/components/App';
    import {Layout} from './src/components/Layout';
    window.fixture = {
      refresh: () => API.invalidateStatus(),
      refocus: () => {focusManager.setFocused(false); focusManager.setFocused(true)},
    };
    const routeTree = createRootRoute({component: () =>
      <App showFilesTabs={false}><div data-testid="private-panel">Private</div></App>});
    const router = createRouter({routeTree});
    createRoot(document.getElementById('root')).render(
      <QueryClientProvider client={queryClient}><Layout><RouterProvider router={router}/></Layout></QueryClientProvider>);
  ` },
  bundle: true, write: false, minify: true, platform: 'browser', format: 'iife', jsx: 'automatic',
  tsconfig: web + 'tsconfig.app.json', external: ['/community/*'],
  loader: { '.css': 'empty', '.py': 'text', '.sh': 'text' },
  define: { 'process.env.APP_VERSION': '"0.1.4"', 'import.meta.env.BASE_URL': '"/"' },
});
const browser = await chromium.launch({
  headless: true, args: ['--disable-background-networking', '--disable-gpu'],
  ...(process.env.NFQWS_CHROMIUM_EXECUTABLE ? { executablePath: process.env.NFQWS_CHROMIUM_EXECUTABLE } : {}),
});
try {
  for (const [platform, width] of [['keenetic-entware', 1280], ['asus-entware', 390]]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, serviceWorkers: 'block' });
    const errors = [], calls = [];
    let hint = platform === 'keenetic-entware' ? 'entware' : 'asus';
    let session = false, release, version;
    const setVersion = build => {version = platform === 'keenetic-entware'
      ? '1.5.4+b' + build + '-5' : '1.3.2-asus6+b' + build};
    setVersion(129);
    const statuses = () => calls.filter(c => c === 'status').length;
    page.setDefaultTimeout(6500);
    page.setDefaultNavigationTimeout(18000);
    page.on('pageerror', e => errors.push(e.message));
    await page.clock.install();
    await page.addInitScript(() => localStorage.setItem('lang', JSON.stringify('ru')));
    await page.route('**/*', async route => {
      const req = route.request();
      if (!req.url().startsWith(origin)) return route.abort();
      if (req.url() === origin) return route.fulfill({ contentType:'text/html',
        body:'<!doctype html><meta charset="utf-8"><div id="root"></div><script src="/fixture.js"></script>' });
      if (req.url() === origin + 'fixture.js')
        return route.fulfill({ contentType:'text/javascript', body:Buffer.from(bundle.outputFiles[0].contents) });
      if (req.method() !== 'POST') return route.fulfill({ status:404 });
      const type = req.headers()['content-type'];
      const data = type.startsWith('multipart/form-data')
        ? await new Response(req.postDataBuffer(), { headers: { 'content-type': type } }).formData()
        : new URLSearchParams(req.postData());
      const cmd = data.get('cmd');
      calls.push(cmd);
      if (cmd === 'login' && data.get('user') === 'test' && data.get('password') === 'test-only') {
        session = true;
        return route.fulfill({ json:{ status:0 } });
      }
      if (!session) {
        if (cmd === 'status' && release) await release;
        return route.fulfill({ status:401, headers:hint ? {'X-NFQWS-Account':hint} : {}, body:'' });
      }
      if (cmd === 'status') return route.fulfill({ json:{
        platform, version, status:0, nfqws2:true, service:false, anonym:false, authenticated:true,
        csrf_token:'fixture-' + version, username:'test',
      } });
      const check = { state:'current', code:null, candidate:null, installed_version:version };
      if (cmd === 'packageupdatestatus') return route.fulfill({ json:{ check, operation:null } });
      if (cmd === 'packageupdatecheck') return route.fulfill({ json:check });
      return route.fulfill({ status:400, json:{ error:'unexpected_command' } });
    });
    const password=page.getByLabel('Пароль',{exact:true});
    const username=page.getByLabel('Имя пользователя',{exact:true});
    const submit=page.getByRole('button',{name:'Войти',exact:true});
    const panel=page.getByTestId('private-panel');
    const settle=()=>page.waitForTimeout(150);
    const mobileMenu=page.getByRole('button',{name:'Развернуть меню',exact:true});
    const signIn=async build=>{
      await password.fill('test-only');
      await submit.click();
      await panel.waitFor();
      if(width<600) await mobileMenu.click();
      await page.locator('.MuiChip-root').filter({hasText:'Build '+build}).first().waitFor();
      if(width<600) await page.keyboard.press('Escape');
      assert.equal(await password.count(),0);
    };
    const expected = hint === 'entware' ? 'На Keenetic и Netcraze' : 'Используйте имя и пароль администратора ASUS';
    for (const [source, message] of [
      ['openwrt', 'Войдите как root'],
      ['panel', 'Введите имя пользователя и отдельный пароль'],
      ['unknown', 'Проверьте учётную запись'],
      ['', 'Проверьте учётную запись'],
      [hint, expected],
    ]) {
      hint = source;
      await page.goto(origin);
      await page.getByText(message).first().waitFor();
      assert.equal(await panel.count(), 0);
    }
    await username.fill('test');
    await password.fill('wrong');
    const before=statuses();
    await page.clock.fastForward(31000);
    await page.evaluate(()=>window.fixture.refocus());
    await settle();
    assert.equal(statuses(),before,'status must not poll or refetch on focus during login');
    assert.equal(await username.inputValue(),'test');
    assert.equal(await password.inputValue(),'wrong');
    await submit.click();
    await page.getByText('Неверное имя пользователя или пароль',{exact:true}).waitFor();
    // Even an explicit invalidation must not unmount the login while status
    // is in flight. No authenticated content may be rendered in the meantime.
    let unblock;
    release = new Promise(resolve=>{unblock=resolve});
    const request = page.waitForRequest(r=>r.method()==='POST');
    await page.evaluate(()=>{window.pendingRefresh=window.fixture.refresh()});
    await request;
    await settle();
    try {
      assert.equal(await password.count(),1);
      assert.equal(await password.inputValue(),'wrong');
      assert.equal(await panel.count(),0);
    } finally { unblock(); release=undefined; }
    await page.evaluate(()=>window.pendingRefresh);
    await settle();
    assert.equal(await username.inputValue(),'test');
    assert.equal(await password.inputValue(),'wrong');
    await signIn(129);
    const active=statuses();
    await page.clock.fastForward(31000);
    await settle();
    assert.ok(statuses()>active,'status polling resumes after successful login');
    // A package replacement may invalidate the login. A reload must ask again.
    session=false;
    setVersion(130);
    await page.reload();
    await password.waitFor();
    assert.equal(await panel.count(),0);
    assert.equal(await password.inputValue(),'');
    await username.fill('test');
    await signIn(130);
    assert.equal(calls.filter(c=>c==='login').length,3);
    assert.ok(!calls.some(c=>['packageupdateprepare','packageupdateapply'].includes(c)));
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',platform,width,'login, 401, background refresh, authenticated polling and re-login');
  }
} finally {
  await browser.close();
}

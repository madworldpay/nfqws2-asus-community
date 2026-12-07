import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';

const { chromium } = await import(process.env.NFQWS_PLAYWRIGHT_MODULE || 'playwright');
const web = fileURLToPath(new URL('../webui/web/', import.meta.url));
const result = await build({
  stdin: { resolveDir: web, loader: 'tsx', contents: `
    import React from 'react';
    import { createRoot } from 'react-dom/client';
    import { useTheme, TextField } from '@mui/material';
    import { Layout } from './src/components/Layout';
    import { ThemeCycleButton } from './src/components/ThemeCycleButton';
    function Probe() {
      const { palette } = useTheme();
      return <div id="probe" data-mode={palette.mode} data-primary={palette.primary.main}>
        <ThemeCycleButton /><TextField label="Test input" />
      </div>;
    }
    createRoot(document.getElementById('root')).render(<Layout><Probe /></Layout>);
  ` },
  bundle: true, platform: 'browser', format: 'iife', write: false,
  jsx: 'automatic', logLevel: 'silent', tsconfig: web + '/tsconfig.app.json',
});

let browser, server;
try {
  server = createServer((req, res) => {
    res.setHeader('Content-Type', req.url === '/fixture.js' ? 'text/javascript' : 'text/html');
    res.end(req.url === '/fixture.js' ? result.outputFiles[0].contents :
      '<!doctype html><html><body><div id="root"></div><script src="/fixture.js"></script></body></html>');
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  browser = await chromium.launch({
    headless: true,
    ...(process.env.NFQWS_CHROMIUM_EXECUTABLE ? { executablePath: process.env.NFQWS_CHROMIUM_EXECUTABLE } : {}),
  });
  const url = 'http://127.0.0.1:' + server.address().port;
  const page = await browser.newPage({ colorScheme: 'light' });
  await page.goto(url);
  const switcher = page.locator('button[data-current-theme]');
  async function check(mode, stored) {
    await page.waitForFunction(mode => document.querySelector('#probe')?.dataset.mode === mode, mode);
    assert.equal(await switcher.getAttribute('data-current-theme'), mode);
    assert.equal(await page.evaluate(() => localStorage.getItem('theme')), stored);
    const dark = mode === 'dark';
    assert.equal(await page.locator('#probe').getAttribute('data-primary'), dark ? '#91b9df' : '#245b89');
    assert.match(await page.locator('body').evaluate(body => getComputedStyle(body).backgroundImage),
      dark ? /rgb\(28, 44, 68\)/ : /rgb\(226, 237, 249\)/);
    assert.equal(await page.locator('.MuiOutlinedInput-root').evaluate(input => getComputedStyle(input).backgroundColor),
      dark ? 'rgb(14, 24, 39)' : 'rgb(246, 249, 253)');
  }
  await check('dark', null);
  await switcher.click();
  await check('light', 'light');
  await page.reload();
  await check('light', 'light');
  await switcher.click();
  await check('dark', 'dark');
  await page.reload();
  await check('dark', 'dark');
  console.log('PASS dark by default, both modes apply and persist across reloads');
} finally {
  await browser?.close();
  if (server) await new Promise(resolve => server.close(resolve));
}

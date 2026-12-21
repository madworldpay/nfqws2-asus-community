import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';

const web = fileURLToPath(new URL('../webui/web/', import.meta.url));
const dir = await mkdtemp(join(tmpdir(), 'current-panel-labels-'));
try {
  await build({ stdin: { resolveDir: web, loader: 'tsx', contents: `
    import React from 'react';
    import {renderToStaticMarkup} from 'react-dom/server';
    import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
    import {MainTabs} from './src/components/MainTabs';
    import {ImportAddons} from './src/components/ImportAddons';
    import {TranslationContext} from './src/context/TranslationContext';
    import ru from './src/translations/ru.json';
    import en from './src/translations/en.json';
    export function render(lang) {
      const pack=lang==='ru'?ru:en;
      const t=key=>key.split('.').reduce((value,part)=>value[part],pack);
      return renderToStaticMarkup(<QueryClientProvider client={new QueryClient()}><TranslationContext.Provider value={{t,langcode:lang,setLanguage(){}}}>
        <MainTabs/><ImportAddons csrfToken="fixture" disabled={false} value={[]} onChange={()=>{}}/>
      </TranslationContext.Provider></QueryClientProvider>);
    }
  ` }, bundle: true, platform: 'node', format: 'cjs', outfile: join(dir, 'ui.cjs'),
  tsconfig: join(web, 'tsconfig.app.json'), logLevel: 'silent', plugins: [{ name: 'offline-boundaries', setup(b) {
    b.onResolve({ filter: /^@tanstack\/react-router$/ }, () => ({ path: 'router', namespace: 'fixture' }));
    b.onLoad({ filter: /^router$/, namespace: 'fixture' }, () => ({ contents: 'import React from "react";export const Link=React.forwardRef(({to,children,...rest},ref)=>React.createElement("a",{...rest,href:to,ref},children));export const useNavigate=()=>()=>{};export const useLocation=()=>({pathname:"/"});export const useParams=()=>({});', loader: 'js', resolveDir:web }));
    b.onLoad({ filter: /hooks\/useStatus\.tsx$/ }, () => ({ contents: 'export const useStatus=()=>({platform:"asus-entware",isPending:false,strategyPicker:true});', loader: 'tsx' }));
  } }] });
  const { render } = await import(pathToFileURL(join(dir, 'ui.cjs')));
  const values = object => Object.values(object).flatMap(value => typeof value === 'string' ? [value] : values(value));
  for (const lang of ['ru', 'en']) {
    const html = render(lang).replace(/<style\b[^>]*>[\s\S]*?<\/style>/g, '');
    const pickerLabel = lang === 'ru' ? 'Подбор стратегий (бета)' : 'Strategy selection (beta)';
    assert.ok(html.includes(pickerLabel), `${lang}: the strategy picker tab has its beta label`);
    const orchestratorLabel = lang === 'ru' ? 'Оркестратор (бета)' : 'Live strategy selector (beta)';
    assert.ok(html.includes(orchestratorLabel));
    assert.doesNotMatch(html.replaceAll(pickerLabel, '').replaceAll(orchestratorLabel,''), /beta|бета/iu, `${lang}: other tabs and add-ons have no beta label`);
    assert.match(html, /href="\/tools\/devices"/);
    assert.match(html, /href="\/tools\/strategy-picker"/);
    assert.match(html, lang === 'ru' ? /aria-label="Дополнения"/ : /aria-label="Add-ons"/);
    const pack = JSON.parse(await readFile(join(web, 'src/translations', lang + '.json'), 'utf8'));
    assert.equal(typeof pack.tabs.devices_beta, 'string', 'existing translation keys stay compatible');
    assert.equal(pack.tabs.strategy_picker_beta, pickerLabel);
    assert.doesNotMatch(values(pack).filter(value => value !== pickerLabel && value !== orchestratorLabel).join('\n'), /beta|бета/iu, `${lang}: help and recovery text have no beta label`);
  }
  console.log('PASS current MainTabs/ImportAddons React render and translation values RU/EN; compatible keys retained');
} finally {
  await rm(dir, { recursive: true, force: true });
}

import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from '../webui/web/node_modules/esbuild/lib/main.js';

const web = fileURLToPath(new URL('../webui/web/', import.meta.url));
const dir = await mkdtemp(join(tmpdir(), 'strategy-resources-'));
try {
  const outfile = join(dir, 'preview.cjs');
  await build({
    stdin: {
      resolveDir: web,
      contents: `
        import {createElement as h} from 'react';
        import {renderToStaticMarkup} from 'react-dom/server';
        import {ImportPreview} from '@/components/ImportPreview';
        import {TranslationContext} from '@/context/TranslationContext';
        import en from '@/translations/en.json';
        import ru from '@/translations/ru.json';
        export function view(lang, compact, problems) {
          const t = path => path.split('.').reduce((data,k)=>data[k], lang==='ru'?ru:en);
          const plan = {ready: false, problems, changes: [], files: [],
            required: {files: [], shared: []}, warnings: [], affected_blocks: []};
          return renderToStaticMarkup(h(TranslationContext.Provider, {value: {t, langcode:lang}},
            h(ImportPreview,{plan,compact})));
        }
      `,
    },
    tsconfig: join(web, 'tsconfig.app.json'), platform: 'node', bundle: true, outfile,
    define: { 'import.meta.env': JSON.stringify({ BASE_URL: '/' }) },
  });
  const { view } = (await import(pathToFileURL(outfile))).default;
  for (const compact of [false, true]) {
    for (const lang of ['ru', 'en']) {
      const phrase = lang === 'ru' ? /проверенные версии/g : /Verified versions/g;
      const code = 'package_resource_unavailable';
      const other = {code:'unresolved_file',name:'other.bin'};
      const html = view(lang, compact, [
        {code, name:'first.lua'}, {code, name:'first.lua'}, {code,name:'<b>second.lua</b>'}, other,
      ]);
      assert.equal(html.match(phrase)?.length, 1);
      assert.equal(html.match(/first\.lua/g)?.length, 1);
      assert.match(html, /&lt;b&gt;second\.lua&lt;\/b&gt;/);
      assert.match(html, /other\.bin/);
      assert.doesNotMatch(view(lang,compact,[other]), phrase);
      assert.match(view(lang,compact,[{code}]), phrase);
    }
  }
  console.log('PASS missing resource hints, compact and full, RU/EN');
} finally { await rm(dir, {recursive:true,force:true}); }

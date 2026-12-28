import assert from "node:assert/strict";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { build } from "../webui/web/node_modules/esbuild/lib/main.js";

const web = fileURLToPath(new URL("../webui/web/", import.meta.url));
const { chromium } = await import(
  process.env.NFQWS_PLAYWRIGHT_MODULE || "playwright"
);
const fixtures = {
  useStatus:
    "export const useStatus=()=>({csrfToken:'fixture',platform:'asus-entware'})",
  useTranslation: "const t=key=>key; export const useTranslation=()=>({t})",
  InlineHelp: "export const InlineHelp=()=>null",
  ConfirmationDialog: "export const ConfirmationDialog=()=>null",
  RouterCheckup: "export const RouterCheckup=()=>null",
  SmartDnsConfigurator: "export const SmartDnsConfigurator=()=>null",
  supportReport: "export const newSupportSubmissionId=()=>'c'.repeat(32)",
  dpiClient:
    "export class DpiError extends Error {constructor(code){super(code);this.code=code}}",
  smartDnsClient: `
    import { DpiError } from '@/api/dpiClient';
    export const getSmartDnsStatus = async()=>({
      installed:{installed:false}, available:{available:true},
      job:window.job || null, external_detected:false
    });
    export const installSmartDns = async(_csrf,id)=>{
      if(window.newJob) window.job={...window.newJob,id};
      throw new DpiError(window.failure);
    };
    export const changeSmartDnsEngine=installSmartDns;
  `,
};

const bundle = await build({
  stdin: {
    resolveDir: web,
    loader: "tsx",
    contents: `
    import {createRoot} from 'react-dom/client';
    import {SmartDnsPanel} from './src/components/SmartDnsPanel';
    import {PackageRollback} from './src/components/PackageRollback';
    const root=createRoot(document.getElementById('root'));
    window.show=(op,error)=>root.render(<>
      <SmartDnsPanel/>
      <PackageRollback blocked={false} rollback={{operation:op,error,working:false}}/>
    </>);
    window.show(null);
  `,
  },
  bundle: true,
  write: false,
  jsx: "automatic",
  format: "iife",
  platform: "browser",
  tsconfig: join(web, "tsconfig.app.json"),
  plugins: [
    {
      name: "services",
      setup(ctx) {
        ctx.onResolve({ filter: /^@\// }, ({ path }) => {
          const name = path.split("/").pop();
          if (Object.hasOwn(fixtures, name))
            return { path: name, namespace: "services" };
        });
        ctx.onLoad({ filter: /.*/, namespace: "services" }, ({ path }) => ({
          contents: fixtures[path],
        }));
      },
    },
  ],
});
const browser = await chromium.launch({
  headless: true,
  args: ["--disable-gpu"],
  ...(process.env.NFQWS_CHROMIUM_EXECUTABLE
    ? { executablePath: process.env.NFQWS_CHROMIUM_EXECUTABLE }
    : {}),
});
try {
  const page = await browser.newPage({
    offline: true,
    viewport: { width: 390, height: 810 },
  });
  page.setDefaultTimeout(4800);
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await page.setContent(
    '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><div id="root"></div>',
  );
  await page.addScriptTag({ content: bundle.outputFiles[0].text });
  const run = page.getByText("smartdns.install", { exact: true });
  await run.waitFor();
  // A prior successful task must not erase the failure of a subsequent request.
  await page.evaluate(() => {
    window.job = { state: "completed", id: "a".repeat(32), code: null };
    window.failure = "busy";
  });
  await run.click();
  await page.getByText("smartdns.errors.busy (busy)").waitFor();
  await page.getByText("smartdns.refresh").click();
  await page
    .getByText("smartdns.errors.busy (busy)")
    .waitFor({ state: "hidden" });
  // A reply lost after job creation must preserve the matching job and its ID.
  await page.evaluate(() => {
    window.newJob = { state: "failed", code: "dns_unconfirmed" };
  });
  await run.click();
  await page.getByText("dns_unconfirmed", { exact: true }).waitFor();
  await page.getByText("ID · " + "c".repeat(32)).waitFor();
  assert.equal(await page.getByText("smartdns.errors.busy (busy)").count(), 0);
  await page.evaluate(() => {
    window.job = {
      state: "failed",
      code: "https://test:SECRET@192.0.2.7",
      id: "bad_PRIVATE_ID",
    };
    window.show(
      { state: "failed", code: "constructor", id: "a".repeat(32) },
      "stale_revision",
    );
  });
  await page.getByText("smartdns.refresh").click();
  await page
    .getByText("package_rollback.stale_revision", { exact: true })
    .waitFor();
  await page.getByText("ID · " + "a".repeat(32)).waitFor();
  assert.equal(
    await page.getByText("diagnosis.unknown", { exact: true }).count(),
    2,
  );
  assert.doesNotMatch(
    await page.locator("body").innerText(),
    /192\.0\.2\.7|SECRET|PRIVATE|constructor/,
  );
  assert.deepEqual(errors, []);
  console.log(
    "PASS SmartDNS and package rollback: previous job, matching request, unknown cause, operation ID and redaction",
  );
} finally {
  await browser.close();
}

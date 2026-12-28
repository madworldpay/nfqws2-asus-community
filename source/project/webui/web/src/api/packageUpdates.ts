import { panelApi } from './panelPaths.js';

export type PackageCandidate = {
  revision: string;
  package_version: string;
  core_version: string;
  web_version: string;
  build: number;
  notes: string;
  action?: 'configure';
  package: {
    family: string;
    filename: string;
    size: number;
    sha256: string;
  };
};
export type PackageCheck = {
  state: 'unconfigured' | 'checking' | 'current' | 'available' | 'failed';
  code: string | null;
  candidate: PackageCandidate | null;
  installed_version: string | null;
};
export type PackageOperationPhase =
  | 'queued'
  | 'checking_settings'
  | 'downloading'
  | 'checking_package'
  | 'validating'
  | 'stopping'
  | 'backing_up'
  | 'installing'
  | 'verifying'
  | 'finished';
export type PackageOperation = {
  id: string;
  revision: string;
  state:
    | 'preparing'
    | 'prepared'
    | 'applying'
    | 'succeeded'
    | 'failed'
    | 'interrupted';
  phase?: PackageOperationPhase;
  failure_phase?: PackageOperationPhase;
  failure_code?: string;
  package_version: string;
  installed_version?: string;
  core_state?: 'running' | 'waiting_for_wan' | 'stopped';
  smartdns_resume?: 'pending' | 'restored' | 'failed' | 'unconfirmed';
  settings_verified?: boolean;
  code: string | null;
  service_intent: 'running' | 'waiting_for_wan' | 'stopped' | null;
};
export type PackageOverview = {
  check: PackageCheck;
  operation: PackageOperation | null;
};
export type PackageRollbackCandidate = {
  revision: string;
  version: string;
  installed_version: string;
};
export type PackageRollbackOperation = PackageRollbackCandidate & {
  id: string;
  state:
    | 'queued'
    | 'preparing'
    | 'applying'
    | 'restored'
    | 'reverted'
    | 'cancelled'
    | 'failed'
    | 'recovery_required';
  code: string | null;
};
export type PackageRollbackOverview = {
  candidate: PackageRollbackCandidate | null;
  operation: PackageRollbackOperation | null;
  checkpoint_pending?: true;
};
export class PackageUpdateError extends Error {
  code: string;
  constructor(code: string) {
    super(code);
    this.code = code;
  }
}
const ASUS_VERSION = /^[0-9]+\.[0-9]+\.[0-9]+-asus[1-9][0-9]*\+b[1-9][0-9]*$/;
const NATIVE_VERSION = /^[0-9]+\.[0-9]+\.[0-9]+-r?[1-9][0-9]*$/;
const STOCK_PART = '(?:0|[1-9][0-9]{0,5})';
const KEENETIC_VERSION = new RegExp(
  `^(${STOCK_PART}(?:\\.${STOCK_PART}){2})\\+b([1-9][0-9]{0,8})-([1-9][0-9]{0,8})$`,
);
function keeneticVersion(value: string) {
  const match = KEENETIC_VERSION.exec(value);
  if (!match || match[0] !== value || value.length > 40) return null;
  const [, stock, build, revision] = match;
  if (stock === '1.3.3' || stock === '1.4.2')
    return { stock, build: Number(build) };

  // Match the stock and Build floors enforced by the signed pair verifier.
  const [major, minor, patch] = stock.split('.').map(Number);
  const modernStock =
    major > 1 || (major === 1 && (minor > 5 || (minor === 5 && patch >= 2)));
  const modernBuild = Number(build);
  if (
    !modernStock ||
    modernBuild < 112 ||
    (modernBuild === 112 && Number(revision) < 4)
  )
    return null;
  return { stock, build: modernBuild };
}
export const validVersion = (v: string) =>
  ASUS_VERSION.test(v) || NATIVE_VERSION.test(v) || keeneticVersion(v) !== null;
const HEX32 = /^[a-f0-9]{32}$/;
const HEX64 = /^[a-f0-9]{64}$/;
const record = (v: unknown): v is Record<string, unknown> =>
  v !== null && typeof v === 'object' && !Array.isArray(v);
const keys = (v: Record<string, unknown>, expected: string[]) =>
  Object.keys(v).sort().join(',') === [...expected].sort().join(',');
const code = (v: unknown) =>
  v === null || (typeof v === 'string' && /^[a-z_]{1,64}$/.test(v));
const operationPhase = (v: unknown) =>
  typeof v === 'string' &&
  [
    'queued',
    'checking_settings',
    'downloading',
    'checking_package',
    'validating',
    'stopping',
    'backing_up',
    'installing',
    'verifying',
    'finished',
  ].includes(v);
const coreState = (v: unknown) =>
  v === 'running' || v === 'waiting_for_wan' || v === 'stopped';
const invalid = (): never => {
  throw new PackageUpdateError('invalid_response');
};

function candidate(value: unknown): PackageCandidate {
  if (
    !record(value) ||
    !keys(value, [
      'revision',
      'package_version',
      'core_version',
      'web_version',
      'build',
      'notes',
      'package',
      ...(value.action === undefined ? [] : ['action']),
    ])
  )
    return invalid();
  const p = value.package;
  if (
    typeof value.revision !== 'string' ||
    !HEX64.test(value.revision) ||
    typeof value.package_version !== 'string' ||
    !validVersion(value.package_version) ||
    (value.action !== undefined &&
      (value.action !== 'configure' ||
        !ASUS_VERSION.test(value.package_version))) ||
    typeof value.core_version !== 'string' ||
    !/^[0-9]+\.[0-9]+\.[0-9]+(?:-asus[1-9][0-9]*)?$/.test(value.core_version) ||
    typeof value.web_version !== 'string' ||
    !/^[0-9]+\.[0-9]+\.[0-9]+$/.test(value.web_version) ||
    !Number.isSafeInteger(value.build) ||
    (value.build as number) < 1 ||
    typeof value.notes !== 'string' ||
    value.notes.length > 2000 ||
    !record(p) ||
    !keys(p, ['family', 'filename', 'size', 'sha256'])
  )
    return invalid();
  const keenetic = keeneticVersion(value.package_version);
  const native = NATIVE_VERSION.test(value.package_version);
  const filenameMatches = keenetic
    ? ['aarch64-3.10', 'mips-3.4', 'mipsel-3.4'].includes(String(p.family)) &&
      value.core_version === keenetic.stock &&
      value.build === keenetic.build &&
      p.filename ===
        `nfqws2-keenetic-community_${value.package_version}_${p.family}.ipk`
    : native
      ? typeof p.family === 'string' &&
        /^[a-z0-9][a-z0-9_+-]{0,99}$/.test(p.family) &&
        !value.core_version.includes('-') &&
        value.package_version.startsWith(value.core_version + '-') &&
        p.filename ===
          `nfqws2-native_${value.package_version}_${p.family}.${value.package_version.includes('-r') ? 'apk' : 'ipk'}`
      : (p.family === 'aarch64-3.10' || p.family === 'armv7') &&
        value.core_version ===
          value.package_version.replace(/\+b[0-9]+$/, '') &&
        p.filename === `nfqws2-asus_${value.package_version}_${p.family}.ipk`;
  if (
    !filenameMatches ||
    !Number.isSafeInteger(p.size) ||
    (p.size as number) < 1 ||
    (p.size as number) > 33554432 ||
    typeof p.sha256 !== 'string' ||
    !HEX64.test(p.sha256)
  )
    return invalid();
  return value as PackageCandidate;
}
function check(value: unknown): PackageCheck {
  if (
    !record(value) ||
    !keys(value, ['state', 'code', 'candidate', 'installed_version']) ||
    !['unconfigured', 'checking', 'current', 'available', 'failed'].includes(
      String(value.state),
    ) ||
    !code(value.code) ||
    (value.installed_version !== null &&
      (typeof value.installed_version !== 'string' ||
        !validVersion(value.installed_version)))
  )
    return invalid();
  if (value.state === 'available') {
    const c = candidate(value.candidate);
    if (
      c.action === 'configure' &&
      c.package_version !== value.installed_version
    )
      return invalid();
    if (
      typeof value.installed_version === 'string' &&
      (ASUS_VERSION.test(c.package_version) !==
        ASUS_VERSION.test(value.installed_version) ||
        (keeneticVersion(c.package_version) !== null) !==
          (keeneticVersion(value.installed_version) !== null) ||
        c.package_version.includes('-r') !==
          value.installed_version.includes('-r'))
    )
      return invalid();
  } else if (value.candidate !== null) return invalid();
  return value as PackageCheck;
}
function operation(value: unknown): PackageOperation {
  const required = [
    'id',
    'revision',
    'state',
    'package_version',
    'code',
    'service_intent',
  ];
  const optional = [
    'phase',
    'failure_phase',
    'failure_code',
    'installed_version',
    'core_state',
    'settings_verified',
    'smartdns_resume',
  ];
  if (
    !record(value) ||
    required.some((key) => !(key in value)) ||
    Object.keys(value).some(
      (key) => !required.includes(key) && !optional.includes(key),
    ) ||
    typeof value.id !== 'string' ||
    !HEX32.test(value.id) ||
    typeof value.revision !== 'string' ||
    !HEX64.test(value.revision) ||
    ![
      'preparing',
      'prepared',
      'applying',
      'succeeded',
      'failed',
      'interrupted',
    ].includes(String(value.state)) ||
    typeof value.package_version !== 'string' ||
    !validVersion(value.package_version) ||
    !code(value.code) ||
    (value.service_intent !== null && !coreState(value.service_intent))
  )
    return invalid();
  if (
    (value.phase !== undefined && !operationPhase(value.phase)) ||
    (value.failure_phase !== undefined &&
      !operationPhase(value.failure_phase)) ||
    (value.failure_code !== undefined &&
      (typeof value.failure_code !== 'string' || !code(value.failure_code)))
  )
    return invalid();
  if (
    value.installed_version !== undefined &&
    (typeof value.installed_version !== 'string' ||
      !validVersion(value.installed_version))
  )
    return invalid();
  if (value.core_state !== undefined && !coreState(value.core_state))
    return invalid();
  if (
    value.smartdns_resume !== undefined &&
    (typeof value.smartdns_resume !== 'string' ||
      !['pending', 'restored', 'failed', 'unconfirmed'].includes(
        value.smartdns_resume,
      ))
  )
    return invalid();
  if (
    value.settings_verified !== undefined &&
    typeof value.settings_verified !== 'boolean'
  )
    return invalid();
  return value as PackageOperation;
}
async function request(
  csrf: string,
  cmd: string,
  params: Record<string, string>,
): Promise<unknown> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 15000);
  try {
    const response = await fetch(panelApi, {
      method: 'POST',
      credentials: 'same-origin',
      redirect: 'error',
      cache: 'no-store',
      headers:
        cmd === 'packageupdatestatus' ? { 'X-NFQWS-Update-DNS': '1' } : {},
      body: new URLSearchParams({ cmd, csrf_token: csrf, ...params }),
      signal: controller.signal,
    });
    // PHP rejects an expired protected session before sending a JSON body.
    if (response.status === 401) throw new PackageUpdateError('auth_required');
    if (
      !/^application\/json(?:;|$)/i.test(
        response.headers.get('Content-Type') ?? '',
      )
    )
      return invalid();
    const reader = response.body?.getReader();
    if (!reader) return invalid();
    let total = 0;
    const chunks: Uint8Array[] = [];
    try {
      while (true) {
        const result = await reader.read();
        if (result.done) break;
        total += result.value.length;
        if (total > 32768) return invalid();
        chunks.push(result.value);
      }
    } finally {
      await reader.cancel().catch(() => {});
      reader.releaseLock();
    }
    const bytes = new Uint8Array(total);
    let at = 0;
    for (const chunk of chunks) {
      bytes.set(chunk, at);
      at += chunk.length;
    }
    let value: unknown;
    try {
      value = JSON.parse(new TextDecoder().decode(bytes));
    } catch {
      return invalid();
    }
    if (!response.ok)
      throw new PackageUpdateError(
        record(value) && typeof value.error === 'string' && code(value.error)
          ? value.error
          : 'update_failed',
      );
    return value;
  } catch (error) {
    if (error instanceof PackageUpdateError) throw error;
    throw new PackageUpdateError('request_failed');
  } finally {
    clearTimeout(timer);
  }
}
// Copy only recognizable device families and firmware versions. Never copy a hostname or arbitrary error response.
export async function updatePlatform(csrf: string) {
  const values = await request(csrf, 'updateplatform', {});
  if (!values || typeof values !== 'object') return '';
  const model = 'model' in values && typeof values.model === 'string' &&
    /^(?:OpenWrt|(?:KN|NC)-[0-9]{4}|(?:GT|RT|TUF|DSL|4G)-(?:AC|AXE?|BE)[0-9]{2,6}(?:U|G|Go|Pro|AI|S|P|V[0-9]){0,2}|BE[0-9]{2,4}|ZenWiFi_(?:XT|ET|BT)[0-9]{1,3})$/.test(values.model)
      ? values.model : '—';
  const firmware = 'firmware' in values && typeof values.firmware === 'string' &&
    /^[0-9]{1,8}(?:[._-][0-9]{1,8}){1,8}(?:[_-]gnuton[0-9._-]*|[.][AB][.][0-9]+[.][0-9]+-[0-9]+)?$/i.test(values.firmware) &&
    !/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}$/.test(values.firmware) ? values.firmware : '—';
  return [model, firmware].join(' · ');
}

export function packageUpdateRequestId(): string {
  const bytes = new Uint8Array(16);
  globalThis.crypto.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}
export async function checkPackageUpdate(
  csrf: string,
  force = false,
): Promise<PackageCheck> {
  return check(
    await request(csrf, 'packageupdatecheck', { force: force ? '1' : '0' }),
  );
}
export async function preparePackageUpdate(
  csrf: string,
  revision: string,
  requestId: string,
): Promise<PackageOperation> {
  return operation(
    await request(csrf, 'packageupdateprepare', {
      revision,
      request_id: requestId,
    }),
  );
}
export async function applyPackageUpdate(
  csrf: string,
  id: string,
  revision: string,
  requestId: string,
): Promise<PackageOperation> {
  return operation(
    await request(csrf, 'packageupdateapply', {
      operation_id: id,
      revision,
      request_id: requestId,
      consent: 'install',
    }),
  );
}
export async function getPackageUpdateOverview(
  csrf: string,
  id = '',
): Promise<PackageOverview> {
  const value = await request(csrf, 'packageupdatestatus', {
    operation_id: id,
  });
  if (!record(value) || !keys(value, ['check', 'operation'])) return invalid();
  return {
    check: check(value.check),
    operation: value.operation === null ? null : operation(value.operation),
  };
}
export async function getPackageUpdate(
  csrf: string,
  id: string,
): Promise<PackageOperation> {
  const value = await getPackageUpdateOverview(csrf, id);
  return value.operation ?? invalid();
}

const rollbackStates = [
  'queued',
  'preparing',
  'applying',
  'restored',
  'reverted',
  'cancelled',
  'failed',
  'recovery_required',
] as const;
const rollbackCandidateKeys = ['revision', 'version', 'installed_version'];
function rollbackValue(value: unknown): PackageRollbackOverview {
  if (
    !record(value) ||
    !keys(
      value,
      'checkpoint_pending' in value
        ? ['candidate', 'operation', 'checkpoint_pending']
        : ['candidate', 'operation'],
    ) ||
    ('checkpoint_pending' in value && value.checkpoint_pending !== true)
  )
    return invalid();
  for (const kind of ['candidate', 'operation'] as const) {
    const item = value[kind];
    if (item === null) continue;
    if (
      !record(item) ||
      !keys(
        item,
        kind === 'operation'
          ? [...rollbackCandidateKeys, 'id', 'state', 'code']
          : rollbackCandidateKeys,
      ) ||
      typeof item.revision !== 'string' ||
      !HEX64.test(item.revision) ||
      typeof item.version !== 'string' ||
      !ASUS_VERSION.test(item.version) ||
      typeof item.installed_version !== 'string' ||
      !ASUS_VERSION.test(item.installed_version)
    )
      return invalid();
    if (
      kind === 'operation' &&
      (typeof item.id !== 'string' ||
        !HEX32.test(item.id) ||
        !rollbackStates.some((state) => state === item.state) ||
        !code(item.code))
    )
      return invalid();
  }
  return value as PackageRollbackOverview;
}

export async function getPackageRollback(csrf: string) {
  return rollbackValue(await request(csrf, 'packagerollbackstatus', {}));
}

export async function startPackageRollback(
  csrf: string,
  revision: string,
  requestId: string,
) {
  const result = rollbackValue(
    await request(csrf, 'packagerollbackapply', {
      revision,
      request_id: requestId,
      consent: 'rollback',
    }),
  );
  if (
    result.operation?.id !== requestId ||
    result.operation.revision !== revision
  )
    return invalid();
  return result;
}
export function packageUpdateBadges(
  checkResult: PackageCheck | undefined,
  installed: string | undefined,
  web: string,
  build: string | undefined,
) {
  const c = checkResult?.state === 'available' ? checkResult.candidate : null;
  if (!c) return { core: false, web: false, build: false };
  const newerWeb = c.web_version.split('.').map(Number);
  const oldWeb = web.split('.').map(Number);
  let webNew = false;
  for (let i = 0; i < 3; i++) {
    if (newerWeb[i] !== oldWeb[i]) {
      webNew = newerWeb[i] > oldWeb[i];
      break;
    }
  }
  return {
    core:
      !!installed &&
      c.core_version !==
        (keeneticVersion(installed)?.stock ??
          (NATIVE_VERSION.test(installed)
            ? installed.replace(/-r?[1-9][0-9]*$/, '')
            : installed.replace(/\+b[0-9]+$/, ''))),
    web: webNew,
    build: c.build > Number(build ?? 0),
  };
}

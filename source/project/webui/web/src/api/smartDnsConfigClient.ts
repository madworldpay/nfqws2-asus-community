import { DpiError, request } from '@/api/dpiClient';
import { isSmartDnsLayout, type SmartDnsLayout } from '@/api/smartDnsLayout';
import {
  canonicalDnsCacheWarmupDomains,
  dnsCacheWarmupDomains,
  withDnsCacheWarmupDomains,
  type DnsPreview,
  type Profile,
} from '@/api/smartDnsProfile';

export type ConfigStatus = {
  schema_version: 1;
  state:
    | 'idle'
    | 'validating'
    | 'preview_ready'
    | 'applying'
    | 'awaiting_confirmation'
    | 'confirmed'
    | 'rolling_back'
    | 'rolled_back'
    | 'failed'
    | 'conflict';
  request_id: string | null;
  preview_id: string | null;
  code: string | null;
  active_profile_hash: string | null;
  deadline_remaining_s: number | null;
  checks: { ok: boolean; code?: string }[];
  conflicts: string[];
};
export type SmartDnsLiveCapability = {
  schema_version: 1;
  active_profile_hash: string;
  runtime_request_id?: string;
};
export type SmartDnsLiveOperation = {
  schema_version: 1;
  state:
    | 'validating'
    | 'preview_ready'
    | 'applying'
    | 'applied'
    | 'failed'
    | 'rolled_back'
    | 'conflict';
  request_id: string;
  preview_id: string | null;
  profile_hash: string;
  active_profile_hash: string;
  code: string | null;
};
export type Checkup = {
  schema_version: 1;
  items: {
    id: string;
    state: 'ready' | 'attention' | 'info';
    facts: Record<string, unknown>;
    action_code: string;
  }[];
  readiness: Record<
    'nfqws2' | 'smartdns_install' | 'smartdns_connect',
    { ready: boolean; codes: string[] }
  >;
};
export type SmartDnsIpv6Status = {
  schema_version: 1;
  default_route: 'present' | 'absent' | 'unknown';
  nfqws2_setting: 'enabled' | 'disabled' | 'unknown';
};
export type ConfigView = {
  keenetic_runtime?: 'running' | 'external' | 'stopped' | 'unknown';
  keenetic_profile_hash?: string | null;
  draft_hash?: string | null;
  status: ConfigStatus;
  draft: Profile | null;
  active_profile: Profile | null;
  layout?: SmartDnsLayout;
  warmup_supported?: true;
  ipv6_status_supported?: true;
  smartdns_link_supported?: true;
  live_capability?: SmartDnsLiveCapability;
  live_operation?: SmartDnsLiveOperation;
  prepared_rollback_id?: string;
  live_retryable_request_id?: string;
  resume_code?: string | null;
  confirmed_profile?: Profile | null;
  routing?: 'managed' | 'external' | 'unknown' | 'inactive';
  dns?: {
    state: 'available' | 'partial' | 'unknown';
    default_servers: string[];
    conditional_servers: string[];
    blocked_includes?: ('conf-dir' | 'conf-script')[];
    dhcp_dns: { scope: string; servers: string[] }[];
    client_overrides_observed: false;
    connectivity_tested: false;
  };
};
const ID = /^[a-f0-9]{32}$/;
const HASH = /^[a-f0-9]{64}$/;
function isLiveCapability(value: unknown): value is SmartDnsLiveCapability {
  const c = value as SmartDnsLiveCapability;
  return (
    c?.schema_version === 1 &&
    typeof c.active_profile_hash === 'string' &&
    HASH.test(c.active_profile_hash)
  );
}
function isLiveOperation(value: unknown): value is SmartDnsLiveOperation {
  const op = value as SmartDnsLiveOperation;
  return (
    op?.schema_version === 1 &&
    [
      'validating',
      'preview_ready',
      'applying',
      'applied',
      'failed',
      'rolled_back',
      'conflict',
    ].includes(op.state) &&
    typeof op.request_id === 'string' &&
    ID.test(op.request_id) &&
    (op.preview_id === null
      ? op.state !== 'preview_ready'
      : typeof op.preview_id === 'string' && ID.test(op.preview_id)) &&
    typeof op.profile_hash === 'string' &&
    HASH.test(op.profile_hash) &&
    typeof op.active_profile_hash === 'string' &&
    HASH.test(op.active_profile_hash) &&
    (op.code === null ||
      (typeof op.code === 'string' && /^[a-z0-9_]{1,64}$/.test(op.code)))
  );
}
function status(v: unknown): ConfigStatus {
  const s = v as ConfigStatus;
  if (
    !s ||
    s.schema_version !== 1 ||
    ![
      'idle',
      'validating',
      'preview_ready',
      'applying',
      'awaiting_confirmation',
      'confirmed',
      'rolling_back',
      'rolled_back',
      'failed',
      'conflict',
    ].includes(s.state) ||
    (s.request_id !== null && !ID.test(s.request_id)) ||
    (s.preview_id !== null && !ID.test(s.preview_id)) ||
    (s.deadline_remaining_s !== null &&
      (!Number.isFinite(s.deadline_remaining_s) ||
        s.deadline_remaining_s < 0 ||
        s.deadline_remaining_s > 120))
  )
    throw new DpiError('invalid_response');
  return s;
}
async function call(
  csrf: string,
  cmd: string,
  params: Record<string, string> = {},
) {
  return (await request(csrf, cmd, params, 524288)).value;
}
export async function getSmartDnsIpv6Status(csrf: string): Promise<SmartDnsIpv6Status> {
  const view = (await call(csrf, 'smartdnsipv6status')) as SmartDnsIpv6Status;
  if (
    view?.schema_version !== 1 ||
    !['present', 'absent', 'unknown'].includes(view.default_route) ||
    !['enabled', 'disabled', 'unknown'].includes(view.nfqws2_setting)
  ) {
    throw new DpiError('invalid_response');
  }
  return view;
}
export type SmartDnsLinkState = {
  selection: { group_id: string; profile_hash: string } | null;
  prepared: boolean;
};

async function smartDnsLinkCall(
  csrf: string,
  cmd: 'smartdnslinkstatus' | 'smartdnslinksave',
  params: Record<string, string> = {},
): Promise<SmartDnsLinkState> {
  const view = (await call(csrf, cmd, params)) as SmartDnsLinkState;
  if (!view || typeof view.prepared !== 'boolean' ||
    (view.selection !== null &&
      (!view.selection || !ID.test(view.selection.group_id) ||
        !HASH.test(view.selection.profile_hash)))
  ) throw new DpiError('invalid_response');
  return view;
}

export const getSmartDnsLinkState = (csrf: string) =>
  smartDnsLinkCall(csrf, 'smartdnslinkstatus');

export const saveSmartDnsLink = (csrf: string, group: string, profileHash: string) =>
  smartDnsLinkCall(csrf, 'smartdnslinksave', { group_id: group, profile_hash: profileHash });

export async function getRouterCheckup(csrf: string): Promise<Checkup> {
  const c = (await call(csrf, 'routercheckup')) as Checkup;
  if (
    !c ||
    c.schema_version !== 1 ||
    !Array.isArray(c.items) ||
    !c.readiness?.smartdns_connect ||
    !c.readiness.smartdns_install
  )
    throw new DpiError('invalid_response');
  return c;
}
export async function getSmartDnsConfigStatus(
  csrf: string,
): Promise<ConfigView> {
  const c = (await call(csrf, 'smartdnsconfigstatus')) as ConfigView;
  status(c?.status);
  if (
    c.status.state !== 'preview_ready' ||
    typeof c.prepared_rollback_id !== 'string' ||
    !ID.test(c.prepared_rollback_id)
  )
    delete c.prepared_rollback_id;
  if (c.layout !== undefined && !isSmartDnsLayout(c.layout))
    throw new DpiError('invalid_response');
  if (c.warmup_supported !== true) delete c.warmup_supported;
  if (!isLiveCapability(c.live_capability)) delete c.live_capability;
  else if (
    typeof c.live_capability.runtime_request_id !== 'string' ||
    !ID.test(c.live_capability.runtime_request_id)
  )
    delete c.live_capability.runtime_request_id;
  if (!isLiveOperation(c.live_operation)) delete c.live_operation;
  if (
    c.live_operation?.state !== 'applying' ||
    c.live_retryable_request_id !== c.live_operation.request_id
  )
    delete c.live_retryable_request_id;
  return c;
}

export const smartDnsConfigQuery = (csrf: string) => ({
  queryKey: ['smartdns-config', csrf] as const,
  queryFn: () => getSmartDnsConfigStatus(csrf),
  staleTime: 0,
  retry: false as const,
});

export function smartDnsVerifiedActiveHash(view: ConfigView): string | null {
  const hash = view.status.active_profile_hash;
  return view.status.state === 'confirmed' &&
    typeof hash === 'string' &&
    HASH.test(hash) &&
    view.routing === 'managed' &&
    view.active_profile?.schema_version === 1 &&
    Array.isArray(view.active_profile.upstreams) &&
    view.active_profile.upstreams.length > 0 &&
    Array.isArray(view.active_profile.records) &&
    !view.resume_code
    ? hash
    : null;
}

export function smartDnsConnectionState(view?: ConfigView) {
  if (view?.keenetic_runtime) return view.keenetic_runtime;
  if (view?.prepared_rollback_id) return 'interrupted';
  if (
    !view?.routing ||
    view.routing === 'unknown' ||
    view.status.state === 'conflict'
  )
    return 'unknown';
  const { state } = view.status;
  if (state === 'applying' || state === 'rolling_back') return 'switching';
  if (state === 'awaiting_confirmation')
    return view.routing === 'managed' ? 'trial' : 'unknown';
  if (state === 'confirmed') {
    if (view.routing === 'managed') return 'on';
    return view.routing === 'external' ? 'off' : 'unknown';
  }
  return view.routing === 'inactive' ? 'off' : 'unknown';
}
export async function switchKeeneticSmartDns(
  csrf: string,
  hash: string | null,
) {
  const result = (await call(
    csrf,
    hash === null ? 'smartdnskeeneticstop' : 'smartdnskeeneticstart',
    hash === null ? {} : { profile_hash: hash },
  )) as ConfigView;
  status(result?.status);
  if (result.keenetic_runtime !== (hash === null ? 'stopped' : 'running'))
    throw new DpiError('connection_failed');
  return result;
}
export async function saveSmartDnsDraft(
  csrf: string,
  profile: Profile,
  keepWarmupDomains = false,
): Promise<string> {
  const warmup = profile.performance?.cache_warmup_domains;
  const draft =
    warmup === undefined
      ? profile
      : withDnsCacheWarmupDomains(
          profile,
          keepWarmupDomains ? dnsCacheWarmupDomains(profile) : [],
        );
  const c = (await call(csrf, 'smartdnsdraft', {
    profile: JSON.stringify(draft),
  })) as { profile_hash: string };
  if (!HASH.test(c?.profile_hash ?? '')) throw new DpiError('invalid_response');
  return c.profile_hash;
}
export async function saveSmartDnsCacheWarmup(
  csrf: string,
  activeHash: string,
  runtimeRequestId: string,
  domains: string[],
): Promise<{ profile_hash: string; domains: string[] }> {
  const saved = (await call(csrf, 'smartdnscachewarmup', {
    active_profile_hash: activeHash,
    runtime_request_id: runtimeRequestId,
    domains: JSON.stringify(domains),
  })) as { profile_hash: string; domains: string[] };
  if (
    saved?.profile_hash !== activeHash ||
    JSON.stringify(saved.domains) !==
      JSON.stringify(canonicalDnsCacheWarmupDomains(domains))
  )
    throw new DpiError('invalid_response');
  return saved;
}
export async function saveSmartDnsLayout(
  csrf: string,
  layout: SmartDnsLayout,
): Promise<SmartDnsLayout> {
  const c = (await call(csrf, 'smartdnslayout', {
    layout: JSON.stringify(layout),
  })) as { layout?: unknown };
  if (!isSmartDnsLayout(c?.layout)) throw new DpiError('invalid_response');
  return c.layout;
}
export async function validateSmartDnsDraft(
  csrf: string,
  id: string,
  hash: string,
) {
  return status(
    await call(csrf, 'smartdnsvalidate', {
      request_id: id,
      profile_hash: hash,
    }),
  );
}
export async function getSmartDnsPreview(
  csrf: string,
  id: string,
): Promise<DnsPreview> {
  return preview(await call(csrf, 'smartdnspreview', { preview_id: id }));
}
function preview(value: unknown): DnsPreview {
  const p = value as DnsPreview;
  if (
    !p ||
    p.schema_version !== 1 ||
    !ID.test(p.id) ||
    !HASH.test(p.profile_hash) ||
    !HASH.test(p.baseline_hash) ||
    typeof p.config !== 'string' ||
    !Array.isArray(p.groups) ||
    !Array.isArray(p.overlaps) ||
    !['dns_only', 'configuration_only'].includes(p.scope) ||
    p.service_success_tested !== false
  )
    throw new DpiError('invalid_response');
  return p;
}
export async function getSmartDnsLivePreview(
  csrf: string,
  id: string,
  activeHash: string,
): Promise<DnsPreview> {
  const result = preview(
    await call(csrf, 'smartdnslivepreview', {
      preview_id: id,
      active_profile_hash: activeHash,
    }),
  );
  if (result.id !== id) throw new DpiError('invalid_response');
  return result;
}

function liveOperation(
  value: unknown,
  id: string,
  profileHash: string,
  activeHash: string,
): SmartDnsLiveOperation {
  if (
    !isLiveOperation(value) ||
    value.request_id !== id ||
    value.profile_hash !== profileHash ||
    value.active_profile_hash !== activeHash
  )
    throw new DpiError('invalid_response');
  return value;
}
export async function validateSmartDnsLiveDraft(
  csrf: string,
  id: string,
  profileHash: string,
  activeHash: string,
): Promise<SmartDnsLiveOperation> {
  return liveOperation(
    await call(csrf, 'smartdnslivevalidate', {
      request_id: id,
      profile_hash: profileHash,
      active_profile_hash: activeHash,
    }),
    id,
    profileHash,
    activeHash,
  );
}
export async function applySmartDnsLivePreview(
  csrf: string,
  id: string,
  p: DnsPreview,
  activeHash: string,
): Promise<SmartDnsLiveOperation> {
  return liveOperation(
    await call(csrf, 'smartdnsliveapply', {
      request_id: id,
      preview_id: p.id,
      profile_hash: p.profile_hash,
      baseline_hash: p.baseline_hash,
      active_profile_hash: activeHash,
    }),
    id,
    p.profile_hash,
    activeHash,
  );
}
export async function retrySmartDnsLiveApply(
  csrf: string,
  operation: SmartDnsLiveOperation,
): Promise<SmartDnsLiveOperation> {
  if (operation.state !== 'applying') throw new DpiError('invalid_request');
  const result = liveOperation(
    await call(csrf, 'smartdnsliveretry', { request_id: operation.request_id }),
    operation.request_id,
    operation.profile_hash,
    operation.active_profile_hash,
  );
  if (result.state !== 'applying' || result.preview_id !== operation.preview_id)
    throw new DpiError('invalid_response');
  return result;
}
export async function applySmartDnsPreview(
  csrf: string,
  id: string,
  p: DnsPreview,
) {
  return status(
    await call(csrf, 'smartdnsapply', {
      request_id: id,
      preview_id: p.id,
      profile_hash: p.profile_hash,
      baseline_hash: p.baseline_hash,
    }),
  );
}
export async function confirmSmartDns(csrf: string, id: string) {
  return status(await call(csrf, 'smartdnsconfirm', { request_id: id }));
}
export async function rollbackSmartDns(csrf: string, id: string) {
  return status(await call(csrf, 'smartdnsrollback', { request_id: id }));
}
export async function repairSmartDnsHook(csrf: string): Promise<void> {
  const result = (await call(csrf, 'smartdnsrepairhook')) as {
    repaired: boolean;
    backup_id: string | null;
  };
  if (
    typeof result?.repaired !== 'boolean' ||
    (result.repaired
      ? !ID.test(result.backup_id ?? '')
      : result.backup_id !== null)
  )
    throw new DpiError('invalid_response');
}

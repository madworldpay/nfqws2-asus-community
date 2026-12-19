/** Pure editor state. No browser APIs, request side effects, or implicit resolver. */
export type DomainRule = { name: string; include_subdomains: boolean };
export type DnsUpstream = {
  id: string;
  label: string;
  protocol: 'udp' | 'tcp' | 'dot' | 'doh';
  address: string;
  port: number;
  tls_name: string;
  url: string;
  bootstrap: string[];
  default: boolean;
  domains: DomainRule[];
};
export type StaticRecord = DomainRule & {
  addresses: string[];
  checked_at: string | null;
};
export const DEFAULT_DNS_CACHE_SIZE = 256;
export const DNS_CACHE_SIZES = [DEFAULT_DNS_CACHE_SIZE, 2048, 4096] as const;
export const MAX_DNS_CACHE_WARMUP_DOMAINS = 8;
export const MAX_DNS_SPEEDCHECK_DOMAINS = 32;
type DnsCacheSize = (typeof DNS_CACHE_SIZES)[number];
export type DnsPerformance = {
  cache?: true;
  cache_size?: Exclude<DnsCacheSize, typeof DEFAULT_DNS_CACHE_SIZE>;
  cache_warmup_domains?: string[];
  fastest_ip?: boolean;
  speedcheck_domains?: DomainRule[];
};
export type DnsCategoryRoute = {
  id: string;
  enabled: boolean;
  upstreams: string[];
  domains: DomainRule[];
  suppress_aaaa?: true;
  suppress_https?: true;
  tcp_443?: true;
  ignore_addresses?: string[];
};
export const MAX_DNS_CATEGORY_ROUTE_DOMAINS = 32;
export const MAX_DNS_CATEGORY_IGNORED_ADDRESSES = 8;
export type Profile = {
  schema_version: 1;
  upstreams: DnsUpstream[];
  records: StaticRecord[];
  performance?: DnsPerformance;
  category_routes?: DnsCategoryRoute[];
};
type DnsFamilyStatus =
  | 'answered'
  | 'no_address'
  | 'timeout'
  | 'servfail'
  | 'nxdomain'
  | 'refused'
  | 'dns_error'
  | 'io_failed'
  | 'truncated'
  | 'invalid_response';
type DnsGroupState = 'available' | 'degraded' | 'no_answer' | 'inconclusive';
export type DnsPreview = {
  schema_version: 1;
  id: string;
  profile_hash: string;
  baseline_hash: string;
  config: string;
  groups: { domain: string; include_subdomains: boolean; servers: string[] }[];
  overlaps: { record: string; dns_domain: string }[];
  checks: {
    stage: string;
    server_id?: string | null;
    group_id?: string;
    state?: DnsGroupState;
    answered_count?: number;
    failed_count?: number;
    not_checked_count?: number;
    profile_hash?: string;
    name?: string;
    selected_domain?: boolean;
    ok: boolean;
    code?: string;
    response_ms?: number;
    answer_ttl_s?: Record<string, number>;
    family_status?: { A: DnsFamilyStatus; AAAA: DnsFamilyStatus };
  }[];
  expires_uptime: number;
  dns_answered?: boolean;
  scope: 'dns_only' | 'configuration_only';
  service_success_tested: false;
};

/** Only show complete group summaries from this preview, never infer them from missing probes. */
export function dnsGroupResults(preview: DnsPreview, profile: Profile) {
  if (!Array.isArray(preview.checks) || !preview.profile_hash) return [];
  const checks = preview.checks.filter(
    (check) =>
      check?.stage === 'upstream_group' &&
      check.name === 'example.com' &&
      check.profile_hash === preview.profile_hash,
  );
  if (!checks.length) return [];
  const groups = [
    {
      id: 'default',
      size: profile.upstreams.filter((server) => server.default).length,
      domains: [] as string[],
    },
    ...(profile.category_routes ?? [])
      .filter((route) => route.enabled)
      .map((route) => ({
        id: route.id,
        size: route.upstreams.length,
        domains: route.domains.map((domain) => domain.name),
      })),
  ];
  return groups.flatMap(({ id, size, domains }) => {
    const matches = checks.filter((check) => check.group_id === id);
    if (matches.length !== 1 || !size) return [];
    const [check] = matches;
    const {
      answered_count: answered,
      failed_count: failed,
      not_checked_count: unchecked,
    } = check;
    if (
      answered === undefined ||
      failed === undefined ||
      unchecked === undefined ||
      ![answered, failed, unchecked].every(
        (n) => Number.isSafeInteger(n) && n >= 0,
      ) ||
      answered + failed + unchecked !== size ||
      check.ok !== answered > 0
    )
      return [];
    const state: DnsGroupState = answered
      ? failed
        ? 'degraded'
        : 'available'
      : unchecked
        ? 'inconclusive'
        : 'no_answer';
    if (check.state !== state) return [];
    return [{ id, domains, state, answered, failed, unchecked }];
  });
}

export type EditorState = {
  profile: Profile;
  revision: number;
  preview: DnsPreview | null;
};
export const emptyProfile = (): Profile => ({
  schema_version: 1,
  upstreams: [],
  records: [],
});
export const newUpstream = (id: string): DnsUpstream => ({
  id,
  label: '',
  protocol: 'dot',
  address: '',
  port: 853,
  tls_name: '',
  url: '',
  bootstrap: [],
  default: false,
  domains: [],
});
export const editProfile = (
  state: EditorState,
  profile: Profile,
): EditorState => ({ profile, revision: state.revision + 1, preview: null });
export const acceptPreview = (
  state: EditorState,
  revision: number,
  preview: DnsPreview,
): EditorState => (state.revision === revision ? { ...state, preview } : state);
export const withDomain = (
  profile: Profile,
  index: number,
  domain: DomainRule,
): Profile => ({
  ...profile,
  upstreams: profile.upstreams.map((s, i) =>
    i === index ? { ...s, domains: [...s.domains, domain] } : s,
  ),
});
export const withDnsCategoryRoute = (
  profile: Profile,
  id: string,
  route: DnsCategoryRoute | null,
): Profile => {
  const routes = profile.category_routes ?? [];
  const existing = routes.some((entry) => entry.id === id);
  const next = { ...profile };
  const categoryRoutes = route
    ? existing
      ? routes.map((entry) => (entry.id === id ? route : entry))
      : [...routes, route]
    : routes.filter((entry) => entry.id !== id);
  if (categoryRoutes.length) next.category_routes = categoryRoutes;
  else delete next.category_routes;
  return next;
};
export const withoutDnsUpstream = (profile: Profile, id: string): Profile => {
  if (
    profile.category_routes?.some(
      (route) => route.enabled && route.upstreams.includes(id),
    )
  )
    return profile;
  const next = {
    ...profile,
    upstreams: profile.upstreams.filter((server) => server.id !== id),
  };
  if (profile.category_routes?.some((route) => route.upstreams.includes(id))) {
    next.category_routes = profile.category_routes.map((route) =>
      route.upstreams.includes(id)
        ? {
            ...route,
            upstreams: route.upstreams.filter((upstream) => upstream !== id),
          }
        : route,
    );
  }
  return next;
};
export const isDnsCategoryOverlapField = (field: string): boolean =>
  /^category_routes\.\d+\.domains\.\d+\.overlap$/.test(field);
export const withDnsPerformance = (
  profile: Profile,
  key: 'cache' | 'fastest_ip',
  enabled: boolean,
): Profile => {
  if (
    enabled &&
    key === 'fastest_ip' &&
    (profile.performance?.speedcheck_domains?.length ||
      profile.category_routes?.some((route) => route.enabled && route.tcp_443))
  )
    return profile;
  const performance = { ...profile.performance };
  if (enabled) performance[key] = true;
  else {
    delete performance[key];
    if (key === 'cache') {
      delete performance.cache_size;
      delete performance.cache_warmup_domains;
    }
  }
  const next = { ...profile };
  if (Object.keys(performance).length) next.performance = performance;
  else delete next.performance;
  return next;
};
/** Replace global TCP probing with a single enabled group's domain rule. */
export const restrictDnsSpeedcheckToCategory = (profile: Profile, id: string): Profile => {
  const route = profile.category_routes?.find((entry) => entry.id === id && entry.enabled);
  if (!profile.performance?.fastest_ip || !route?.domains.some(({ name }) => name.trim())) {
    return profile;
  }
  return withDnsCategoryRoute(withDnsPerformance(profile, 'fastest_ip', false), id, {
    ...route,
    tcp_443: true,
  });
};
export const withDnsSpeedcheckDomains = (
  profile: Profile,
  domains: DomainRule[],
): Profile => {
  if (
    profile.performance?.fastest_ip ||
    domains.length > MAX_DNS_SPEEDCHECK_DOMAINS
  )
    return profile;
  const performance = { ...profile.performance };
  if (domains.length) performance.speedcheck_domains = domains;
  else delete performance.speedcheck_domains;
  const next = { ...profile };
  if (Object.keys(performance).length) next.performance = performance;
  else delete next.performance;
  return next;
};
export const withDnsCacheSize = (
  profile: Profile,
  size: DnsCacheSize,
): Profile => {
  if (!profile.performance?.cache) return profile;
  const performance = { ...profile.performance };
  if (size === DEFAULT_DNS_CACHE_SIZE) delete performance.cache_size;
  else performance.cache_size = size;
  return { ...profile, performance };
};
export const withDnsCacheWarmupDomains = (
  profile: Profile,
  domains: string[],
): Profile => {
  if (
    domains.length > MAX_DNS_CACHE_WARMUP_DOMAINS ||
    (domains.length > 0 && profile.performance?.cache !== true)
  )
    return profile;
  const performance = { ...profile.performance };
  if (domains.length) performance.cache_warmup_domains = domains;
  else delete performance.cache_warmup_domains;
  const next = { ...profile };
  if (Object.keys(performance).length) next.performance = performance;
  else delete next.performance;
  return next;
};
export const dnsCacheWarmupDomains = (profile: Profile): string[] =>
  profile.performance?.cache === true
    ? (profile.performance.cache_warmup_domains ?? [])
        .map((domain) => domain.trim())
        .filter(Boolean)
    : [];
export const canonicalDnsCacheWarmupDomains = (domains: string[]): string[] =>
  [
    ...new Set(
      domains.map((domain) => domain.toLowerCase().replace(/\.$/, '')),
    ),
  ].sort();
export const remainingSeconds = (
  server: number | null,
  received: number,
  now: number,
): number | null =>
  server === null
    ? null
    : Math.max(0, Math.ceil(server - Math.max(0, now - received) / 1000));

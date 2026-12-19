import type { DnsPreview, Profile } from '@/api/smartDnsProfile';

type Check = DnsPreview['checks'][number] & { answers?: unknown };
type Family = 'A' | 'AAAA';
type FamilyResult = {
  state:
    | NonNullable<Check['family_status']>[Family]
    | 'not_checked'
    | 'suppressed'
    | 'inconsistent';
  addresses: string[];
  ttlSeconds: Record<string, number>;
};
export type ListTarget = 'include' | 'exclude';

const domain = (name: string) => name.toLowerCase().replace(/\.$/, '');

// Require a full decimal IPv4 address. A URL alone accepts abbreviated,
// hexadecimal and integer forms. The IPv6 parser also canonicalizes aliases.
function address(value: unknown): string | null {
  if (typeof value !== 'string' || value.length > 45) return null;
  if (!value.includes(':')) {
    const parts = value.split('.');
    return parts.length === 4 &&
      parts.every(
        (part) => /^(0|[1-9][0-9]{0,2})$/.test(part) && Number(part) <= 255,
      )
      ? value
      : null;
  }
  if (!/^[0-9a-f:.]+$/i.test(value)) return null;
  try {
    return new URL('http://[' + value + ']/').hostname.slice(1, -1);
  } catch {
    return null;
  }
}

function observedAddresses(check: Check) {
  if (
    check.ok !== true ||
    !Array.isArray(check.answers) ||
    check.answers.length > 128
  )
    return [];
  const values = check.answers.map(address);
  if (values.includes(null)) return [];
  return [
    ...new Set(
      values.filter(
        (ip): ip is string =>
          ip !== null &&
          check.family_status?.[ip.includes(':') ? 'AAAA' : 'A'] === 'answered',
      ),
    ),
  ];
}

function observedTtls(check: Check, addresses: string[]): Record<string, number> {
  const values = check.answer_ttl_s;
  if (!values || typeof values !== 'object' || Array.isArray(values)) return {};
  const entries = Object.entries(values);
  if (entries.length > 128) return {};
  const observed = new Set(addresses);
  const output: Record<string, number> = {};
  for (const [raw, ttl] of entries) {
    const ip = address(raw);
    if (
      ip === null || !observed.has(ip) || typeof ttl !== 'number' ||
      !Number.isInteger(ttl) || ttl < 0 || ttl > 2147483647
    ) return {};
    output[ip] = Math.min(ttl, output[ip] ?? ttl);
  }
  return output;
}

/** TTL is captured at query time and never authorizes a live IP set update. */
export function dnsIpSetPlan(
  preview: DnsPreview,
  profile: Profile,
  id: string,
  target: ListTarget,
) {
  if (
    (target !== 'include' && target !== 'exclude') ||
    !/^[a-f0-9]{64}$/.test(preview.profile_hash) ||
    !/^[a-f0-9]{32}$/.test(id) ||
    !Array.isArray(preview.groups) ||
    !Array.isArray(preview.checks)
  )
    return null;
  const routes = profile.category_routes?.filter((route) => route.id === id);
  if (routes?.length !== 1 || !routes[0].enabled) return null;
  const route = routes[0];
  if (!route.upstreams.length || !route.domains.length) return null;
  const names = new Map<string, boolean>();
  for (const rule of route.domains) {
    const name = domain(rule.name);
    const matches = preview.groups.filter(
      (g) =>
        g?.domain === name && g.include_subdomains === rule.include_subdomains,
    );
    if (
      matches.length !== 1 ||
      !Array.isArray(matches[0].servers) ||
      matches[0].servers.length !== route.upstreams.length ||
      !route.upstreams.every((server) => matches[0].servers.includes(server))
    )
      return null;
    names.set(name, rule.include_subdomains);
  }

  // Never reuse an upstream control query, another profile's response or a
  // second, ambiguous observation. A suffix does not cover unqueried names.
  const selected = new Map<string, Check | null>();
  for (const check of preview.checks) {
    if (
      check?.stage !== 'profile' ||
      check.selected_domain !== true ||
      check.server_id != null ||
      typeof check.name !== 'string' ||
      !check.name ||
      (check.profile_hash !== undefined &&
        check.profile_hash !== preview.profile_hash)
    )
      continue;
    const name = domain(check.name);
    selected.set(name, selected.has(name) ? null : check);
  }
  const byName = new Map<string, string[]>();
  const ttlByName = new Map<string, Record<string, number>>();
  const owners = new Map<string, string[]>();
  for (const [name, check] of selected) {
    if (!check) continue;
    const addresses = observedAddresses(check);
    byName.set(name, addresses);
    if (check.profile_hash === preview.profile_hash) {
      ttlByName.set(name, observedTtls(check, addresses));
    }
    for (const ip of addresses)
      owners.set(ip, [...(owners.get(ip) ?? []), name]);
    if (
      !names.has(name) &&
      route.domains.some(
        (d) => d.include_subdomains && name.endsWith('.' + domain(d.name)),
      )
    )
      names.set(name, false);
  }

  const ignored = new Set((route.ignore_addresses ?? []).map(address));
  const distinct = { A: new Set<string>(), AAAA: new Set<string>() };
  const rows = Array.from(names, ([name, subdomains]) => {
    const check = selected.get(name);
    const family = (type: Family): FamilyResult => {
      const values = (byName.get(name) ?? []).filter(
        (ip) => ip.includes(':') === (type === 'AAAA'),
      );
      const suppressed = type === 'AAAA' && route.suppress_aaaa;
      const status =
        check?.family_status?.[type] ??
        (check?.code === 'timed_out' ? 'timeout' : 'not_checked');
      const conflict =
        check === null ||
        values.some((ip) => ignored.has(ip)) ||
        (status === 'answered' && (!values.length || suppressed));
      if (conflict || suppressed)
        return {
          state: conflict ? 'inconsistent' : 'suppressed',
          addresses: [],
          ttlSeconds: {},
        };
      for (const ip of values) distinct[type].add(ip);
      const ttl = ttlByName.get(name);
      const ttlSeconds: Record<string, number> = {};
      for (const ip of values) {
        const seconds = ttl?.[ip];
        if (seconds !== undefined) ttlSeconds[ip] = seconds;
      }
      return { state: status, addresses: values, ttlSeconds };
    };
    return { name, subdomains, A: family('A'), AAAA: family('AAAA') };
  });
  const shared = [...distinct.A, ...distinct.AAAA].flatMap((ip) => {
    const names = owners.get(ip) ?? [];
    return names.length > 1 ? [{ ip, names }] : [];
  });
  return {
    state: 'preview_only' as const,
    target,
    list: target === 'include' ? 'ipset.list' : 'ipset_exclude.list',
    rows,
    shared,
    ipv4: [...distinct.A],
    ipv6: [...distinct.AAAA],
    unchecked: rows.filter(
      (r) =>
        r.A.state === 'not_checked' && !selected.get(r.name)?.family_status,
    ).length,
  };
}

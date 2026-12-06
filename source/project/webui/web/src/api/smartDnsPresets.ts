import catalog from './smartDnsPresets.json' with { type: 'json' };
import type { DnsUpstream, Profile } from './smartDnsProfile';

export type DnsPreset = Pick<
  DnsUpstream,
  'label' | 'protocol' | 'address' | 'port' | 'tls_name' | 'url' | 'bootstrap'
> & { id: string };
const regionalResolvers: DnsPreset[] = [
  {
    id: 'iij-doh',
    label: 'IIJ Public DNS — DoH',
    protocol: 'doh',
    port: 443,
    address: 'public.dns.iij.jp',
    tls_name: 'public.dns.iij.jp',
    url: 'https://public.dns.iij.jp/dns-query',
    bootstrap: ['103.2.57.5', '103.2.57.6'],
  },
  {
    id: 'quad101-doh',
    label: 'TWNIC Quad101 — DoH',
    protocol: 'doh',
    port: 443,
    address: 'dns.twnic.tw',
    tls_name: 'dns.twnic.tw',
    url: 'https://dns.twnic.tw/dns-query',
    bootstrap: ['101.101.101.101'],
  },
  {
    id: 'dns-sb-doh',
    label: 'DNS.SB — DoH',
    protocol: 'doh',
    port: 443,
    address: 'doh.dns.sb',
    tls_name: 'doh.dns.sb',
    url: 'https://doh.dns.sb/dns-query',
    bootstrap: ['185.222.222.222', '45.11.45.11'],
  },
];

export const DNS_PRESETS = [
  ...(catalog.presets as DnsPreset[]).filter(
    (preset) => !preset.address.endsWith('.mullvad.net'),
  ),
  ...regionalResolvers,
];
export const findDnsPreset = (server: DnsUpstream) =>
  DNS_PRESETS.find(
    (p) =>
      p.protocol === server.protocol &&
      p.address === server.address &&
      p.port === server.port &&
      p.tls_name === server.tls_name &&
      p.url === server.url &&
      p.bootstrap.join('|') === server.bootstrap.join('|'),
  );
export const applyDnsPreset = (
  server: DnsUpstream,
  id: string,
): DnsUpstream => {
  const preset = DNS_PRESETS.find((p) => p.id === id);
  if (!preset) return server;
  const old = findDnsPreset(server);
  return {
    ...server,
    protocol: preset.protocol,
    address: preset.address,
    port: preset.port,
    tls_name: preset.tls_name,
    url: preset.url,
    bootstrap: [...preset.bootstrap],
    label:
      !server.label || server.label === old?.label
        ? preset.label
        : server.label,
  };
};

export const selectedDnsPreset = (server: DnsUpstream, manual: boolean) =>
  manual ? 'custom' : findDnsPreset(server)?.id || 'custom';

export const REGIONAL_DNS_PRESET_IDS = ['europe', 'far_east', 'china'] as const;
export type RegionalDnsPresetId = (typeof REGIONAL_DNS_PRESET_IDS)[number];

const regionalPools: Record<RegionalDnsPresetId, string[]> = {
  europe: ['dpi-doh-37e9101e5da8', 'dns-sb-doh'],
  far_east: ['iij-doh', 'quad101-doh', 'dpi-doh-37e9101e5da8'],
  china: ['dpi-doh-8fb2538f1414'],
};

export const appendRegionalResolvers = (
  profile: Profile,
  region: RegionalDnsPresetId,
): Profile => {
  if (region === 'china' && !profile.upstreams.some((server) => server.default))
    return profile;
  const presets = regionalPools[region].map((id) =>
    DNS_PRESETS.find((preset) => preset.id === id),
  );
  if (presets.some((preset) => !preset)) return profile;
  const existing = new Set(profile.upstreams.map((server) => server.id));
  const additions: DnsUpstream[] = [];
  for (const preset of presets) {
    if (
      !preset ||
      profile.upstreams.some(
        (server) =>
          server.protocol === preset.protocol && server.url === preset.url,
      )
    )
      continue;
    const rootId = `region-${preset.id}`;
    let id = rootId;
    for (let suffix = 2; existing.has(id); suffix++) id = `${rootId}-${suffix}`;
    existing.add(id);
    additions.push({
      ...preset,
      id,
      bootstrap: [...preset.bootstrap],
      domains: [],
      default: profile.upstreams.length === 0,
    });
  }
  if (!additions.length || profile.upstreams.length + additions.length > 32)
    return profile;
  return { ...profile, upstreams: [...profile.upstreams, ...additions] };
};

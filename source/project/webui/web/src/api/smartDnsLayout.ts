import type { DnsUpstream } from '@/api/smartDnsProfile';

export type SmartDnsCategory = {
  id: string;
  name: string;
  upstreams: string[];
};

export type SmartDnsLayout = {
  version: 1;
  groups: SmartDnsCategory[];
};

export const MAX_DNS_CATEGORIES = 16;
const MAX_DNS_UPSTREAMS = 32;

export function isSmartDnsLayout(value: unknown): value is SmartDnsLayout {
  const layout = value as SmartDnsLayout;
  if (
    layout?.version !== 1 ||
    !Array.isArray(layout.groups) ||
    layout.groups.length > MAX_DNS_CATEGORIES
  )
    return false;
  const groups = new Set<string>();
  const upstreams = new Set<string>();
  for (const group of layout.groups) {
    if (
      typeof group?.id !== 'string' ||
      !/^[a-f0-9]{32}$/.test(group.id) ||
      groups.has(group.id) ||
      typeof group.name !== 'string' ||
      !group.name.trim() ||
      Array.from(group.name).length > 64 ||
      !Array.isArray(group.upstreams) ||
      group.upstreams.length > MAX_DNS_UPSTREAMS
    )
      return false;
    groups.add(group.id);
    for (const id of group.upstreams) {
      if (
        typeof id !== 'string' ||
        !/^[a-z][a-z0-9_-]{0,31}$/.test(id) ||
        upstreams.has(id)
      )
        return false;
      upstreams.add(id);
    }
  }
  return upstreams.size <= MAX_DNS_UPSTREAMS;
}

export function groupSmartDnsUpstreams(
  layout: SmartDnsLayout,
  upstreams: DnsUpstream[],
) {
  const assigned = new Set(layout.groups.flatMap((group) => group.upstreams));
  const indexed = upstreams.map((server, index) => ({ server, index }));
  return [
    {
      id: '',
      name: '',
      upstreams: indexed.filter(({ server }) => !assigned.has(server.id)),
    },
    ...layout.groups.map((group) => ({
      id: group.id,
      name: group.name,
      upstreams: indexed.filter(({ server }) =>
        group.upstreams.includes(server.id),
      ),
    })),
  ];
}

export function moveSmartDnsUpstream(
  layout: SmartDnsLayout,
  upstreamId: string,
  categoryId: string,
  visibleUpstreamIds: string[],
): SmartDnsLayout {
  const visible = new Set(visibleUpstreamIds);
  return {
    version: 1,
    groups: layout.groups.map((group) => {
      const upstreams = group.upstreams.filter(
        (id) => id !== upstreamId && visible.has(id),
      );
      if (group.id === categoryId) upstreams.push(upstreamId);
      return { ...group, upstreams };
    }),
  };
}

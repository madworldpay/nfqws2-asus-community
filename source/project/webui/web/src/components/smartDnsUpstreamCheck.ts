import type { DnsPreview } from '@/api/smartDnsProfile';
import type { TFunction } from '@/context/TranslationProvider';

export function smartDnsUpstreamCheckLabel(
  preview: DnsPreview | null,
  serverId: string,
  t: TFunction,
): string | null {
  if (!preview || !Array.isArray(preview.checks)) return null;
  const check = preview.checks.find(
    (result) =>
      result?.stage === 'upstream' &&
      result.profile_hash === preview.profile_hash &&
      result.server_id === serverId &&
      typeof result.ok === 'boolean',
  );
  if (!check) return null;

  const status = check.ok
    ? 'upstream_answer'
    : check.code === 'not_checked'
      ? 'upstream_skipped'
      : check.code === 'timed_out'
        ? 'upstream_timeout'
        : 'upstream_no_address';
  const label = t(`smartdns.preview.${status}`);
  const ms = check.response_ms;
  const measured =
    check.ok &&
    typeof ms === 'number' &&
    Number.isInteger(ms) &&
    ms >= 0 &&
    ms <= 7000;
  return measured
    ? `${label} · ${ms} ${t('smartdns.preview.milliseconds')}`
    : label;
}

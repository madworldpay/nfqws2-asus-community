import { useEffect, useState } from 'react';
import CheckCircleOutlineIcon from '@mui/icons-material/CheckCircleOutline';
import InfoOutlinedIcon from '@mui/icons-material/InfoOutlined';
import { Alert, Button, Chip, Paper, Stack, Typography } from '@mui/material';

import { getRouterCheckup, type Checkup } from '@/api/smartDnsConfigClient';

import { InlineHelp } from '@/components/InlineHelp';

import { useTranslation } from '@/hooks/useTranslation';

const FRESH_FOR_MS = 60_000;

type Snapshot = { data: Checkup; receivedAt: Date };
type RequestResult = {
  csrf: string;
  refresh: number;
  snapshot?: Snapshot;
  failed: boolean;
};

export const RouterCheckup = ({
  csrf,
  onOpenSmartDns,
  onResult,
  scope = 'router',
}: {
  scope?: 'router' | 'smartdns';
  csrf: string;
  onOpenSmartDns?: VoidFunction;
  onResult?: (data: Checkup | undefined, current: boolean) => void;
}) => {
  const { t, langcode } = useTranslation();
  const [result, setResult] = useState<RequestResult>();
  const [refresh, setRefresh] = useState(0);
  const [expired, setExpired] = useState<Snapshot>();
  const sameSession = result?.csrf === csrf ? result : undefined;
  const snapshot = sameSession?.snapshot;
  const loading = sameSession?.refresh !== refresh;
  const error = !loading && sameSession?.failed === true;
  const previous = Boolean(
    snapshot && (loading || error || expired === snapshot),
  );
  const fresh = snapshot !== undefined && !previous;

  useEffect(() => {
    let active = true;
    void getRouterCheckup(csrf)
      .then((data) => {
        if (active) {
          setResult({
            csrf,
            refresh,
            snapshot: { data, receivedAt: new Date() },
            failed: false,
          });
        }
      })
      .catch(() => {
        if (active) {
          setResult((old) => ({
            csrf,
            refresh,
            snapshot: old?.csrf === csrf ? old.snapshot : undefined,
            failed: true,
          }));
        }
      });
    return () => {
      active = false;
    };
  }, [csrf, refresh]);

  useEffect(() => {
    if (!snapshot) return;
    const timer = window.setTimeout(() => setExpired(snapshot), FRESH_FOR_MS);
    return () => window.clearTimeout(timer);
  }, [snapshot]);

  useEffect(() => {
    onResult?.(snapshot?.data, fresh);
  }, [snapshot, fresh, onResult]);

  const facts = (id: string) =>
    snapshot?.data.items.find((item) => item.id === id)?.facts;
  const mib = (value: unknown, scale = 1048576) => {
    const amount =
      typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value;
    return typeof amount === 'number' && Number.isFinite(amount) && amount >= 0
      ? `${(amount / scale).toFixed(1)} MiB`
      : t('smartdns.checkup.unknown');
  };
  const platform = facts('platform');
  const native = platform?.platform === 'openwrt';
  const model = typeof platform?.model === 'string' ? platform.model : '';
  const memory = facts('memory');
  const load = facts('system_load');
  const averages = [
    load?.one_minute,
    load?.five_minutes,
    load?.fifteen_minutes,
  ];
  const loadText = averages.every(
    (value): value is number =>
      typeof value === 'number' && Number.isFinite(value) && value >= 0,
  )
    ? averages
        .map((value) =>
          value.toLocaleString(langcode, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
          }),
        )
        .join(' / ')
    : t('smartdns.checkup.unknown');
  const running = facts('process')?.running;
  const queue = facts('nfqueue');
  const ark = facts('ark');
  const arkAbsent = ark?.present === false && ark.loaded === false;
  const dns = facts('dns_runtime');
  const engineInstalled = facts('smartdns_engine')?.installed;
  const dnsRuntimeLabel = t(
    dns?.external_smartdns === true
      ? 'smartdns.checkup.dns_runtime_external'
      : dns?.managed_runtime === true
        ? 'smartdns.checkup.dns_runtime_verified'
        : engineInstalled === false
          ? 'smartdns.checkup.dns_engine_missing'
          : 'smartdns.checkup.dns_runtime_unverified',
  );
  const connectCodes = snapshot?.data.readiness.smartdns_connect.codes;
  const codes = Array.isArray(connectCodes)
    ? [...new Set(connectCodes)].filter(
        (code) => code !== 'not_installed' && code !== 'external_smartdns',
      )
    : undefined;
  const suitable =
    fresh &&
    connectCodes &&
    codes?.length === 0 &&
    dns?.external_smartdns !== true &&
    !connectCodes.includes('external_smartdns') &&
    engineInstalled !== false &&
    snapshot.data.readiness.smartdns_connect.ready === true;
  const attention = (code: string) =>
    t(
      ['jffs_scripts_disabled', 'jffs_scripts_unknown'].includes(code)
        ? 'smartdns.checkup.need_scripts'
        : code === 'jffs_unavailable'
          ? 'smartdns.checkup.need_jffs'
          : ['invalid_clock', 'https_unavailable'].includes(code)
            ? 'smartdns.checkup.need_tls'
            : 'smartdns.checkup.need_review',
    );
  const indicators = [
    {
      id: 'process',
      label: `NFQWS2: ${t(running === true ? 'smartdns.checkup.running' : running === false ? 'smartdns.checkup.stopped' : 'smartdns.checkup.unknown')}`,
      good: running === true,
    },
    ...(queue
      ? [
          {
            id: 'queue',
            label: `${t('smartdns.checkup.nfqueue')}: ${
              queue.number == null
                ? t('smartdns.checkup.unknown')
                : `${String(queue.number)} · ${t(queue.bound === true ? 'smartdns.checkup.bound' : queue.bound === false ? 'smartdns.checkup.unbound' : 'smartdns.checkup.unknown')}`
            }`,
            good: queue.bound === true && typeof queue.number === 'number',
          },
        ]
      : []),
    ...(ark
      ? [
          {
            id: 'ark',
            label: `${t('smartdns.checkup.ark')}: ${t(ark.loaded === true ? 'ark.loaded' : arkAbsent ? 'ark.absent' : ark.loaded === false ? 'ark.unloaded' : 'ark.unknown')}`,
            good: ark.loaded === false,
            warning: ark.loaded === true,
          },
        ]
      : []),
  ];

  return (
    <Paper variant="outlined" sx={{ p: 1.5 }}>
      <Stack spacing={0.75}>
        <Stack
          direction="row"
          alignItems="center"
          spacing={0.5}
          useFlexGap
          flexWrap="wrap"
        >
          <Typography variant="subtitle2">
            {t('smartdns.checkup.title')}
            {model && ` · ${model}`}
          </Typography>
          <InlineHelp title={t('smartdns.checkup.details')}>
            <Stack spacing={2}>
              <Typography variant="body2">
                {t('smartdns.checkup.readonly')}
              </Typography>
              {previous && (
                <Typography variant="body2">
                  {t('smartdns.checkup.stale')}
                </Typography>
              )}
              {platform && (
                <Typography variant="body2">
                  {String(platform.kernel || '—')} ·{' '}
                  {native
                    ? `OpenWrt ${String(platform.firmware || '—')}`
                    : `Entware ${String(platform.entware_abi || '—')}`}
                </Typography>
              )}
              {memory && (
                <Typography variant="body2">
                  {t('smartdns.checkup.memory')}:{' '}
                  {mib(memory.available_kib, 1024)}
                  {memory.available_estimated === true ? ' ≈' : ''}
                  {memory.total_kib != null &&
                    ` / ${mib(memory.total_kib, 1024)}`}
                  {' · NFQWS2 RSS: '}
                  {mib(memory.nfqws2_rss_kib, 1024)}
                </Typography>
              )}
              {(native
                ? ['storage_native']
                : ['storage_opt', 'storage_jffs']
              ).map((id) => {
                const storage = facts(id);
                return (
                  storage && (
                    <Typography variant="body2" key={id}>
                      {native
                        ? String(storage.path)
                        : id === 'storage_opt'
                          ? '/opt'
                          : 'JFFS'}
                      : {mib(storage.free_bytes)} ·{' '}
                      {t(
                        storage.readonly === true
                          ? 'smartdns.checkup.readonly_storage'
                          : 'smartdns.checkup.write_estimate',
                      )}
                    </Typography>
                  )
                );
              })}
              {dns?.connectivity_tested === false && (
                <Typography variant="body2">
                  {t('smartdns.checkup.dns_validation_hint')}
                </Typography>
              )}
              <Typography variant="body2">
                {t(
                  arkAbsent
                    ? 'ark.readiness.absent'
                    : 'smartdns.checkup.ark_help',
                )}
              </Typography>
              {!native && (
                <Typography variant="body2">
                  {t('smartdns.checkup.hooks')}
                </Typography>
              )}
            </Stack>
          </InlineHelp>
          <Button
            size="small"
            disabled={loading}
            onClick={() => setRefresh((old) => old + 1)}
          >
            {t('smartdns.checkup.refresh')}
          </Button>
          {onOpenSmartDns && (
            <Button size="small" onClick={onOpenSmartDns}>
              {t('smartdns.checkup.open')}
            </Button>
          )}
        </Stack>
        {error && (
          <Alert severity="warning" sx={{ py: 0 }}>
            {t('smartdns.checkup.refresh_failed')}
            {previous && ` ${t('smartdns.checkup.stale')}`}
          </Alert>
        )}
        {!error && (loading || previous) && (
          <Typography role="status" variant="caption" color="text.secondary">
            {loading && t('smartdns.checkup.checking_now')}
            {loading && previous && ' '}
            {previous && t('smartdns.checkup.stale')}
          </Typography>
        )}
        {snapshot && (
          <>
            {scope === 'router' && (
              <>
                <Stack
                  direction="row"
                  spacing={0.75}
                  useFlexGap
                  flexWrap="wrap"
                >
                  {indicators.map(({ id, label, good, warning }) => {
                    const ready = fresh && good;
                    return (
                      <Chip
                        key={id}
                        size="small"
                        variant="outlined"
                        color={
                          ready
                            ? 'success'
                            : fresh && warning
                              ? 'warning'
                              : 'default'
                        }
                        icon={
                          ready ? (
                            <CheckCircleOutlineIcon />
                          ) : (
                            <InfoOutlinedIcon />
                          )
                        }
                        label={label}
                      />
                    );
                  })}
                </Stack>
                {load && (
                  <Typography
                    variant="body2"
                    color={fresh ? 'text.primary' : 'text.secondary'}
                  >
                    {t('smartdns.checkup.system_load')}: {loadText}
                  </Typography>
                )}
              </>
            )}
            {(dns || engineInstalled !== undefined) && (
              <Stack spacing={0.125}>
                <Typography
                  variant="body2"
                  color={fresh ? 'text.primary' : 'text.secondary'}
                >
                  SmartDNS · {dnsRuntimeLabel}
                </Typography>
                {dns?.connectivity_tested === false && (
                  <Typography variant="caption" color="text.secondary">
                    {t('smartdns.checkup.dns_queries_not_tested')}
                  </Typography>
                )}
              </Stack>
            )}
            <Typography variant="caption" color="text.secondary">
              {t('smartdns.checkup.last_checked', {
                time: (
                  <time dateTime={snapshot.receivedAt.toISOString()}>
                    {snapshot.receivedAt.toLocaleTimeString(langcode, {
                      hour: '2-digit',
                      minute: '2-digit',
                      second: '2-digit',
                    })}
                  </time>
                ),
              })}
              {fresh && ` · ${t('smartdns.checkup.panel_responsive')}`}
            </Typography>
          </>
        )}
        {suitable && scope === 'smartdns' && (
          <Stack direction="row" spacing={1} alignItems="center">
            <CheckCircleOutlineIcon color="success" fontSize="small" />
            <Typography variant="body2">
              {t('smartdns.checkup.suitable')}
            </Typography>
          </Stack>
        )}
        {fresh && codes && codes.length > 0 && (
          <Alert severity="info" sx={{ py: 0 }}>
            {[...new Set(codes.map(attention))].join(' ')}
          </Alert>
        )}
      </Stack>
    </Paper>
  );
};

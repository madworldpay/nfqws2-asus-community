import { useCallback, useEffect, useState } from 'react';
import { Alert, Box, Button, Link, Stack, Typography } from '@mui/material';

import { DpiError } from '@/api/dpiClient';
import {
  changeSmartDnsEngine,
  getSmartDnsStatus,
  installSmartDns,
  type SmartDnsEngineAction,
  type SmartDnsStatus,
} from '@/api/smartDnsClient';
import type { Checkup } from '@/api/smartDnsConfigClient';
import { newSupportSubmissionId } from '@/api/supportReport';

import { ConfirmationDialog } from '@/components/ConfirmationDialog';
import { InlineHelp } from '@/components/InlineHelp';
import { RouterCheckup } from '@/components/RouterCheckup';
import { SmartDnsConfigurator } from '@/components/SmartDnsConfigurator';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

import { errorKey, operationId } from '@/utils/errorCatalog';

export const SmartDnsPanel = () => {
  const { csrfToken, platform } = useStatus();
  const { t } = useTranslation();
  const [data, setData] = useState<SmartDnsStatus>();
  const [error, setError] = useState('');
  const [checkup, setCheckup] = useState<Checkup>();
  const [submitting, setSubmitting] = useState(false);
  const [engineChange, setEngineChange] = useState<SmartDnsEngineAction | null>(
    null,
  );
  const job = data?.job;
  const failure = errorKey('dns', job?.code);
  const active =
    data?.job?.state === 'queued' || data?.job?.state === 'running';
  const load = useCallback(async () => {
    if (!csrfToken) return;
    try {
      const status = await getSmartDnsStatus(csrfToken);
      setData(status);
      setError('');
      return status;
    } catch {
      setError(t('smartdns.request_error'));
    }
  }, [csrfToken, t]);
  useEffect(() => {
    void load();
  }, [load]);
  useEffect(() => {
    if (!active) return;
    const timer = setInterval(() => void load(), 1500);
    return () => clearInterval(timer);
  }, [active, load]);
  const confirmFailure = async (e: unknown, requestId: string) => {
    // A lost HTTP reply does not cancel the detached operation. Only a
    // matching job can resolve that uncertainty, never a previous success.
    const current = await load();
    if (current?.job?.id === requestId) return;
    const code = e instanceof DpiError ? e.code : null;
    const key = errorKey('dns', code);
    setError(key ? t(key) + ' (' + code + ')' : t('diagnosis.unknown'));
  };
  const install = async () => {
    if (!csrfToken || submitting) return;
    const requestId = newSupportSubmissionId().replace(/-/g, '');
    setSubmitting(true);
    try {
      await installSmartDns(csrfToken, requestId);
      await load();
    } catch (e) {
      await confirmFailure(e, requestId);
    } finally {
      setSubmitting(false);
    }
  };
  const changeEngine = async (action: SmartDnsEngineAction) => {
    if (!csrfToken || submitting || active || !data?.engine_actions?.[action])
      return;
    const requestId = newSupportSubmissionId().replace(/-/g, '');
    setSubmitting(true);
    try {
      await changeSmartDnsEngine(csrfToken, requestId, action);
      await load();
    } catch (e) {
      await confirmFailure(e, requestId);
    } finally {
      setSubmitting(false);
    }
  };
  return (
    <Box sx={{ position: 'absolute', inset: 0, overflowY: 'auto', p: 2 }}>
      <Stack spacing={2} sx={{ maxWidth: 1000, mx: 'auto' }}>
        <Stack
          direction="row"
          alignItems="center"
          justifyContent="space-between"
        >
          <Typography component="h1" variant="h6">
            SmartDNS{' '}
            <InlineHelp title={t('smartdns.guide')}>
              <Stack spacing={2}>
                <Typography>{t('smartdns.intro')}</Typography>
                <Typography>{t('smartdns.scope')}</Typography>
                <Typography>{t('smartdns.resources')}</Typography>
              </Stack>
            </InlineHelp>
          </Typography>
          <Button onClick={() => void load()}>{t('smartdns.refresh')}</Button>
        </Stack>
        <Typography variant="body2">{t('smartdns.short_intro')}</Typography>
        {csrfToken && (
          <RouterCheckup
            csrf={csrfToken}
            onResult={setCheckup}
            scope="smartdns"
          />
        )}
        {data?.installed.installed && data.installed.version && (
          <Typography variant="caption" color="text.secondary">
            {t('smartdns.engine_version')}: {data.installed.version}
          </Typography>
        )}
        {(data?.engine_actions?.upgrade || data?.engine_actions?.rollback) && (
          <Stack direction="row" flexWrap="wrap" gap={1}>
            {(['upgrade', 'rollback'] as const)
              .filter((action) => data.engine_actions?.[action])
              .map((action) => (
                <Button
                  key={action}
                  variant="outlined"
                  disabled={submitting || active || Boolean(error)}
                  onClick={() => setEngineChange(action)}
                >
                  {t(`smartdns.engine_${action}`)}
                </Button>
              ))}
          </Stack>
        )}
        {data?.installed.installed && (
          <>
            {csrfToken && (
              <SmartDnsConfigurator
                csrf={csrfToken}
                canFilterAnswers={platform === 'asus-entware'}
                canStoreWarmupDomains={platform === 'asus-entware'}
                external={
                  data.external_detected ||
                  checkup?.items.some(
                    (x) =>
                      x.id === 'dns_runtime' &&
                      x.facts.external_smartdns === true,
                  ) === true
                }
              />
            )}
          </>
        )}
        {active && (
          <Alert severity="info">
            {t(
              data?.job?.action
                ? 'smartdns.engine_changing'
                : 'smartdns.installing',
            )}
          </Alert>
        )}
        {job && ['failed', 'interrupted'].includes(job.state) && (
          <Alert severity="warning">
            <span>{t(failure ?? 'diagnosis.unknown')}</span>
            {failure && <code> {job.code}</code>}
            {operationId(job.id) && (
              <Typography
                variant="caption"
                component="div"
                sx={{ overflowWrap: 'anywhere' }}
              >
                ID · {job.id}
              </Typography>
            )}
          </Alert>
        )}
        {error && <Alert severity="warning">{error}</Alert>}
        {data && !data.installed.installed && !active && (
          <>
            {!data.available.available && (
              <Alert severity="info">{t('smartdns.unavailable')}</Alert>
            )}
            <Button
              variant="contained"
              disabled={submitting || !data.available.available}
              onClick={() => void install()}
            >
              {t('smartdns.install')}
            </Button>
          </>
        )}
        <Link
          href="https://github.com/madworldpay/nfqws2-asus-community/blob/main/SMARTDNS.md"
          target="_blank"
          rel="noreferrer"
        >
          {t('smartdns.guide')}
        </Link>
        <Link
          href="https://github.com/pymumu/smartdns"
          target="_blank"
          rel="noreferrer"
        >
          SmartDNS · pymumu
        </Link>
        {engineChange && (
          <ConfirmationDialog
            title={t(`smartdns.engine_${engineChange}`)}
            description={t(
              data?.engine_active
                ? `smartdns.engine_${engineChange}_active_confirm`
                : `smartdns.engine_${engineChange}_confirm`,
            )}
            open
            onClose={() => setEngineChange(null)}
            onSubmit={() => void changeEngine(engineChange)}
          />
        )}
      </Stack>
    </Box>
  );
};

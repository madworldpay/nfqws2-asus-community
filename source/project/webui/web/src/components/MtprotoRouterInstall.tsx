import { forgetProblem, rememberProblem } from '@/utils/feedbackProblem';
import { errorKey, operationId } from '@/utils/errorCatalog';
import { useEffect, useRef, useState } from 'react';
import { Alert, Button, Link, Stack, Typography } from '@mui/material';

import { DpiError } from '@/api/dpiClient';
import {
  routerInstallConnection,
  routerInstallStatus,
  type RouterInstallJob,
  type RouterInstallRequest,
  type RouterInstallStatus,
} from '@/api/mtprotoAddresses';
import { newSupportSubmissionId } from '@/api/supportReport';

import { useTranslation } from '@/hooks/useTranslation';

import { mtprotoLink, type MtprotoValues } from '@/utils/mtprotoInstall';

function reason(code: string | null, action?: RouterInstallJob['action']) {
  if (code === 'unsupported_runtime') return 'router_runtime';
  if (code === 'already_installed') return 'router_exists';
  if (
    code === 'telegram_unreachable' &&
    action !== 'update' &&
    action !== 'rollback'
  )
    return 'router_no_telegram';
  if (code === 'forbidden' || code === 'unauthorized') return 'router_login';
  if (code === 'busy') return 'router_busy';
  if (code === 'recovery_required') return 'router_recovery_pending';
  if (code === 'rollback_unavailable') return 'router_rollback_unavailable';
  if (code === 'not_managed') return 'router_unmanaged';
  if (code === 'update_unsupported') return 'router_update_unsupported';
  if (code === 'service_unavailable') return 'router_service_unavailable';
  if (code === 'source_changed') return 'router_source_changed';
  if (code === 'interrupted') return 'router_interrupted';
  if (code === 'link_unavailable') return 'router_no_link';
  if (action === 'update') return 'router_update_failed';
  if (action === 'rollback') return 'router_rollback_failed';
  return 'router_failed';
}

export function MtprotoRouterInstall({
  csrf,
  values,
  mode,
}: {
  csrf?: string;
  values: MtprotoValues;
  mode: 'install' | 'update';
}) {
  const { t } = useTranslation();
  const [status, setStatus] = useState<RouterInstallStatus | null>(null);
  const [error, setError] = useState<{
    code: string;
    action?: RouterInstallJob['action'];
  }>();
  const [busy, setBusy] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const [connection, setConnection] = useState<
    Pick<MtprotoValues, 'port' | 'secret'> & { id: string }
  >();
  const pending = useRef(false);
  const attempt =
    useRef<Extract<RouterInstallRequest, { action: 'install' }>>(null);
  const job = status?.job;
  useEffect(()=>{
    if(error?.action)rememberProblem({topic:'mtproto',action:error.action,code:error.code});
    else if(job?.state==='failed')rememberProblem({topic:'mtproto',action:job.action,code:job.code??''});
    else if(job?.state==='completed')forgetProblem('mtproto');
  },[job,error]);
  const active = job?.state === 'queued' || job?.state === 'running';
  const unavailable = !status || !!error || busy || active;
  const freshInstall = job?.action === 'install' && job.state === 'completed';
  const relevant =
    job &&
    (mode === 'install' ? job.action === 'install' : job.action !== 'install');
  useEffect(() => {
    if (!csrf) return;
    let current = true;
    let timer: ReturnType<typeof setTimeout>;
    const check = async () => {
      try {
        const result = await routerInstallStatus(csrf);
        if (!current) return;
        setError(undefined);
        setStatus(result);
        const sent = attempt.current;
        const resultJob = result.job;
        if (
          sent &&
          resultJob?.action === 'install' &&
          resultJob.state === 'completed' &&
          sent.request_id === resultJob.id
        )
          setConnection({
            id: resultJob.id,
            port: String(resultJob.port),
            secret: sent.secret,
          });
        if (resultJob?.state === 'queued' || resultJob?.state === 'running')
          timer = setTimeout(check, 1500);
      } catch (e) {
        if (current)
          setError({
            code: e instanceof DpiError ? e.code : 'status_unavailable',
          });
      }
    };
    void check();
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [csrf, refresh]);

  const start = async (action: RouterInstallJob['action']) => {
    if (!csrf || pending.current || unavailable) return;
    const request_id = newSupportSubmissionId().replace(/-/g, '');
    let request: RouterInstallRequest;
    if (action === 'install') {
      if (status.managed || status.recovery_pending) return;
      const sent = attempt.current;
      request =
        sent &&
        sent.port === values.port &&
        sent.secret === values.secret &&
        job?.state !== 'failed'
          ? sent
          : { action, request_id, port: values.port, secret: values.secret };
      attempt.current = request;
    } else {
      if (action === 'rollback') {
        if (!status.managed || !status.rollback_id || status.recovery_pending)
          return;
        request = { action, request_id, rollback_id: status.rollback_id };
      } else {
        if (!status.managed && !status.recovery_pending) return;
        request = { action, request_id };
      }
    }
    pending.current = true;
    setBusy(true);
    setError(undefined);
    setConnection(undefined);
    try {
      setStatus(await routerInstallStatus(csrf, request));
      setRefresh((n) => n + 1);
    } catch (e) {
      setError({
        code: e instanceof DpiError ? e.code : 'status_unavailable',
        action,
      });
    } finally {
      pending.current = false;
      setBusy(false);
    }
  };
  const getLink = async () => {
    if (!csrf || !freshInstall || pending.current) return;
    pending.current = true;
    setBusy(true);
    setError(undefined);
    try {
      setConnection({
        ...(await routerInstallConnection(csrf, job.id)),
        id: job.id,
      });
    } catch (e) {
      setError({
        code: e instanceof DpiError ? e.code : 'link_unavailable',
        action: 'install',
      });
    } finally {
      pending.current = false;
      setBusy(false);
    }
  };
  return (
    <Stack spacing={1} alignItems="flex-start">
      {!csrf ? (
        <Alert severity="info">{t('mtproto.router_login')}</Alert>
      ) : (
        <>
          {mode === 'install' && !freshInstall && !status?.managed && (
            <Button
              variant="contained"
              disabled={unavailable || status?.recovery_pending}
              onClick={() => void start('install')}
            >
              {t('mtproto.router_install')}
            </Button>
          )}
          {mode === 'install' &&
            status?.managed &&
            !freshInstall &&
            !active && (
              <Alert severity="info">{t('mtproto.router_exists')}</Alert>
            )}
          {mode === 'update' &&
            (status?.managed || status?.recovery_pending) && (
              <Stack direction="row" flexWrap="wrap" useFlexGap gap={1}>
                <Button
                  variant="contained"
                  disabled={unavailable}
                  onClick={() => void start('update')}
                >
                  {t(
                    status.recovery_pending
                      ? 'mtproto.router_recover'
                      : 'mtproto.router_update',
                  )}
                </Button>
                {status.rollback_id && !status.recovery_pending && (
                  <Button
                    variant="outlined"
                    disabled={unavailable}
                    onClick={() => void start('rollback')}
                  >
                    {t('mtproto.router_rollback')}
                  </Button>
                )}
              </Stack>
            )}
          {mode === 'update' &&
            status &&
            !status.managed &&
            !status.recovery_pending &&
            !active && (
              <Alert severity="info">{t('mtproto.router_unmanaged')}</Alert>
            )}
          {status?.recovery_pending && !active && !error && (
            <Alert severity="warning">
              {t('mtproto.router_recovery_pending')}
            </Alert>
          )}
          {active && (
            <Alert severity="info" role="status">
              {job.action === 'install'
                ? t('mtproto.router_working', { port: job.port })
                : t(
                    job.action === 'rollback'
                      ? 'mtproto.router_rolling_back'
                      : status?.recovery_pending
                        ? 'mtproto.router_recovering'
                        : 'mtproto.router_updating',
                  )}
            </Alert>
          )}
          {relevant && job.state === 'failed' && !error && (
            <Alert severity="error">
              {t(`mtproto.${reason(job.code, job.action)}`)}
              {errorKey('mtproto', job.code) && <code> {job.code}</code>}
              {operationId(job.id) && (
                <Typography variant="caption" component="div" sx={{ overflowWrap: 'anywhere' }}>
                  ID · {job.id}
                </Typography>
              )}
            </Alert>
          )}
          {relevant &&
            job.state === 'completed' &&
            job.action !== 'install' && (
              <Alert severity="success" role="status">
                {t(
                  job.action === 'rollback'
                    ? 'mtproto.router_rolled_back'
                    : job.code === 'recovered'
                      ? 'mtproto.router_recovered'
                      : job.code === 'unchanged'
                        ? 'mtproto.router_unchanged'
                        : 'mtproto.router_updated',
                )}
              </Alert>
            )}
          {mode === 'install' && freshInstall && (
            <>
              <Alert severity="success" role="status">
                {t('mtproto.router_done', { port: job.port })}
              </Alert>
              {connection?.id === job.id ? (
                <Link
                  href={mtprotoLink({ server: values.server, ...connection })}
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {t('mtproto.open_telegram')}
                </Link>
              ) : (
                <Button disabled={busy} onClick={() => void getLink()}>
                  {t('mtproto.router_link')}
                </Button>
              )}
            </>
          )}
          {error && (
            <>
              <Alert severity="warning">
                {t(
                  error.code === 'status_unavailable' ||
                    error.code === 'invalid_response'
                    ? 'mtproto.router_status_failed'
                    : `mtproto.${reason(error.code, error.action)}`,
                )}
                {errorKey('mtproto', error.code) && <code> {error.code}</code>}
              </Alert>
              <Button disabled={busy} onClick={() => setRefresh((n) => n + 1)}>
                {t('mtproto.router_check')}
              </Button>
            </>
          )}
        </>
      )}
    </Stack>
  );
}

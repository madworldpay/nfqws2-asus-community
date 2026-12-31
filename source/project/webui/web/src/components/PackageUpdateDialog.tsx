import { useEffect, useState } from 'react';
import { BuildFeedback } from './BuildFeedback';
import { errorKey as lookup, operationId } from '@/utils/errorCatalog';
import { ErrorGuide } from '@/components/ErrorGuide';
import ContentCopyIcon from '@mui/icons-material/ContentCopy';
import {
  Alert,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  LinearProgress,
  Link,
  Stack,
  Typography,
} from '@mui/material';

import { panelBase } from '@/api/panelPaths';

import { CommunityChatLink } from '@/components/CommunityChatLink';
import { PackageRollback } from '@/components/PackageRollback';

import type { usePackageRollback } from '@/hooks/usePackageRollback';
import type { usePackageUpdates } from '@/hooks/usePackageUpdates';
import { useTranslation } from '@/hooks/useTranslation';

import { copyText } from '@/utils/copyText';
import { useStatus } from '@/hooks/useStatus';
import { updatePlatform, validVersion } from '@/api/packageUpdates';
import {
  packageUpdateErrorText,
  packageUpdateProgress,
  visiblePackageOperation,
} from '@/utils/packageUpdateProgress';
import { formatPackageVersion } from '@/utils/packageVersion';

// Count observed wall time, never extrapolate a worker phase or an ETA.
// A new phase, operation or connection gets a fresh timer via the React key.
function UpdateWait({ offline }: { offline: boolean }) {
  const { t } = useTranslation();
  const [seconds, setSeconds] = useState(0);
  useEffect(() => {
    const start = Date.now();
    const id = setInterval(
      () => setSeconds(Math.max(0, Math.floor((Date.now() - start) / 1000))),
      1000,
    );
    return () => clearInterval(id);
  }, []);
  const elapsed = [Math.floor(seconds / 60), seconds % 60]
    .map((n) => String(n).padStart(2, '0'))
    .join(':');
  return (
    <Stack spacing={0.75}>
      <Typography
        variant="caption"
        role="timer"
        aria-live="off"
        sx={{ fontVariantNumeric: 'tabular-nums' }}
      >
        {t(offline ? 'package_update.offline_elapsed' : 'package_update.stage_elapsed', { elapsed })}
      </Typography>
      {seconds >= 60 && (
        <Alert severity="info" role="status">
          {t(offline ? 'package_update.reconnect_help' : 'package_update.slow_stage')}
        </Alert>
      )}
    </Stack>
  );
}

function ReleaseNotes({ text }: { text: string }) {
  // Render only simple emphasis and links to this project's documentation.
  // Release bodies never enter an HTML/Markdown execution pipeline.
  const parts = text.split(
    /(\[[^\]\n]+\]\(https:\/\/[^\s()]+\)|\*\*[^*\n]+\*\*)/g,
  );
  return (
    <Typography
      variant="body2"
      sx={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}
    >
      {parts.map((part, index) => {
        if (part.startsWith('**') && part.endsWith('**'))
          return <strong key={index}>{part.slice(2, -2)}</strong>;
        const match = part.match(/^\[([^\]\n]+)\]\((https:\/\/[^\s()]+)\)$/);
        if (match) {
          let url: URL;
          try {
            url = new URL(match[2]);
          } catch {
            return part;
          }
          const repo = '/madworldpay/nfqws2-asus-community';
          if (
            url.origin === 'https://github.com' &&
            !url.username &&
            !url.password &&
            (url.pathname === repo || url.pathname.startsWith(repo + '/'))
          )
            return (
              <Link
                key={index}
                href={url.href}
                target="_blank"
                rel="noopener noreferrer"
              >
                {match[1]}
              </Link>
            );
        }
        return part;
      })}
    </Typography>
  );
}

export function PackageUpdateDialog({
  open,
  onClose,
  updates,
  rollback,
  installed,
  onCheck,
  onRecover,
  recovering = false,
  sessionError,
}: {
  open: boolean;
  onClose: () => void;
  updates: ReturnType<typeof usePackageUpdates>;
  rollback?: ReturnType<typeof usePackageRollback>;
  installed?: string;
  onCheck?: VoidFunction;
  onRecover?: VoidFunction;
  recovering?: boolean;
  sessionError?: string;
}) {
  const { t } = useTranslation();
  const [guideOpen, setGuideOpen] = useState(false);
  const [copyResult, setCopyResult] = useState<{ text: string; ok: boolean }>();
  const { csrfToken, platform, isReady, authUnavailable } = useStatus();
  const check = updates.data?.check;
  const candidate = check?.state === 'available' ? check.candidate : null;
  const operation = visiblePackageOperation(updates.data?.operation, check);
  const completedVersion =
    operation?.state === 'succeeded'
      ? formatPackageVersion(
          operation.installed_version ?? operation.package_version,
        )
      : null;
  // A failed shared status poll drops the version and CSRF token while the
  // web server is stopped. Remember only that this dialog saw an active worker.
  const [sawActive, setSawActive] = useState(false);
  const applying = operation?.state === 'applying';
  const reset = !open || authUnavailable || (isReady && !csrfToken);
  const hasOverview = !!updates.data;
  const inProgress = applying || operation?.state === 'preparing';
  const keepActive = !reset && (hasOverview ? inProgress : sawActive);
  if (sawActive !== keepActive) setSawActive(keepActive);
  const reconnecting =
    !reset &&
    !sessionError &&
    updates.error !== 'auth_required' &&
    updates.error !== 'csrf_failed' &&
    (updates.panelUnreachable || (sawActive && !hasOverview && (!isReady || !updates.error || updates.error === 'request_failed' || updates.error === 'invalid_response')));
  const working = inProgress || reconnecting;
  const rollbackBusy =
    rollback?.working || rollback?.operation?.state === 'recovery_required';
  // A passive refresh must not unmount the feedback form or move the dialog.
  const showProgress = updates.pending || working || recovering;
  const checking = updates.checking || check?.state === 'checking';
  const prepared =
    operation?.state === 'prepared' &&
    operation.revision === candidate?.revision;
  const failed =
    operation?.state === 'failed' || operation?.state === 'interrupted';
  const localError = sessionError ?? updates.error;
  // The installed version changed or the cache expired. Neither invalidates
  // a completed operation. Real session, check and operation failures remain.
  const checkError =
    check?.state === 'failed' && check.code !== 'check_required'
      ? check.code
      : null;
  const errorCode = localError ?? checkError ?? (failed ? operation?.code : null);
  const previousFailure = failed && !checkError && !localError;
  const progress = packageUpdateProgress(operation);
  const stageLabel = t(`package_update.stage_${progress?.stage ?? 'unknown'}`);
  const needsSession =
    errorCode === 'auth_required' || errorCode === 'csrf_failed';
  const terminal = failed || operation?.state === 'succeeded';
  const settingsVerified = terminal ? operation?.settings_verified : undefined;
  const settingsText =
    settingsVerified === undefined
      ? undefined
      : t(
          settingsVerified
            ? 'package_update.settings_verified'
            : 'package_update.settings_unverified',
        );
  const dnsOutcome = terminal ? operation?.smartdns_resume : undefined;
  const dnsText = dnsOutcome
    ? t(`package_update.smartdns_${dnsOutcome}`)
    : undefined;
  const dnsNeedsAttention =
    dnsOutcome === 'failed' || dnsOutcome === 'unconfirmed';
  const dnsBlocked =
    errorCode === 'dns_preparation_interrupted' ||
    errorCode === 'dns_restore_required' ||
    errorCode === 'dns_restore_failed';
  const smartDnsAction = !working && !recovering && !needsSession && (
    <Button size="small" href={`${panelBase}smartdns`}>
      {t('smartdns.checkup.open')}
    </Button>
  );
  const validatedVersion = (version?: string | null) =>
    version && version.length <= 48 && validVersion(version) ? version : undefined;
  const missingFailure = failed && !errorCode && !operation?.failure_code;
  const knownError = lookup('update', errorCode);
  const errorKey = knownError ?? 'diagnosis.unknown';
  const primaryKnownError = lookup('update', operation?.failure_code);
  const reportOperation = operation && {
    ...operation,
    package_version: validatedVersion(operation.package_version) ?? '—',
    id: operationId(operation.id) ?? '—',
    failure_code: primaryKnownError ? operation.failure_code : undefined,
    code: lookup('update', operation.code) ? operation.code : null,
  };
  const primaryFailureText =
    failed && operation?.failure_code
      ? String(
          t('package_update.primary_failure', {
            code: primaryKnownError ? operation.failure_code : '—',
            reason: t(primaryKnownError ?? 'diagnosis.unknown'),
          }),
        )
      : '';
  const errorReport = packageUpdateErrorText({
    installed: validatedVersion(installed) ?? validatedVersion(check?.installed_version),
    target: validatedVersion(operation?.package_version ?? candidate?.package_version),
    operation: reportOperation,
    stage: stageLabel,
    state: operation
      ? t(`package_update.state_${operation.state}`)
      : t('package_update.operation_unconfirmed'),
    errorCode: knownError ? errorCode : null,
    errorMessage: errorCode || missingFailure ? t(errorKey) : '',
    template: primaryFailureText
      ? `${primaryFailureText}\n${t('package_update.error_report')}`
      : t('package_update.error_report'),
  });
  const errorText = [errorReport,
    failed && platform === 'openwrt' ? t('package_update.native_recovery') : undefined,
    settingsText, dnsText]
    .filter(Boolean)
    .join('\n');
  const showErrorDetails =
    !!errorCode || failed || settingsVerified === false || dnsNeedsAttention;
  return (
    <Dialog open={open} onClose={onClose} fullWidth maxWidth="sm">
      <DialogTitle sx={{ position: 'relative' }}>
        {t('package_update.title')}
        {checking && !showProgress && !progress && (
          <LinearProgress
            aria-label={t('package_update.check')}
            sx={{ position: 'absolute', insetInline: 0, bottom: 0 }}
          />
        )}
      </DialogTitle>
      {open && guideOpen && <ErrorGuide initial={knownError ? errorCode ?? '' : primaryKnownError ? operation?.failure_code : ''} onClose={() => setGuideOpen(false)} />}
      <DialogContent>
        <Stack spacing={2} sx={{ pt: 1 }}>
          {reconnecting ? (
            <Stack spacing={1}>
              <Typography role="status" variant="body2">{t('package_update.reconnecting')}</Typography>
              <LinearProgress aria-label={t('package_update.reconnecting')} />
              <Typography variant="body2">{t('package_update.reconnecting_hint')}</Typography>
              <UpdateWait offline />
            </Stack>
          ) : (
            <Typography variant="body2">
              {t('package_update.installed', {
                version: formatPackageVersion(installed) ?? '—',
              })}
            </Typography>
          )}
          {open && installed && csrfToken && !showProgress && !rollbackBusy && !failed && (!completedVersion || operation?.installed_version === installed) && (
            <BuildFeedback key={installed} installed={installed} token={csrfToken} />
          )}
          {!reconnecting && (showProgress || progress) && (
          <Stack spacing={0.5}>
            <Stack
              direction="row"
              spacing={1}
              alignItems="flex-start"
              justifyContent="space-between"
              sx={{
                minHeight: '2.86em',
                visibility: progress ? 'visible' : 'hidden',
              }}
            >
              <Typography variant="body2" role="status" aria-live="polite">
                {progress?.failed
                  ? t('package_update.failed_stage', { stage: stageLabel })
                  : stageLabel}
              </Typography>
              <Typography variant="body2" sx={{ whiteSpace: 'nowrap' }}>
                {progress?.percent === null || !progress
                  ? '—'
                  : `${progress.percent}%`}
              </Typography>
            </Stack>
            <LinearProgress
              variant={progress ? 'determinate' : 'indeterminate'}
              value={progress?.percent ?? 0}
              color={progress?.failed ? 'error' : 'primary'}
              aria-label={stageLabel}
              aria-valuetext={
                progress?.percent === null ? stageLabel : undefined
              }
              sx={{
                visibility: showProgress || progress ? 'visible' : 'hidden',
              }}
            />
            <Typography
              variant="caption"
              color="text.secondary"
              sx={{
                minHeight: '2.86em',
                visibility: progress ? 'visible' : 'hidden',
              }}
            >
              {applying && platform === 'asus-entware' && progress?.stage === 'backing_up'
                ? t('package_update.snapshot_hint')
                : t('package_update.progress_hint')}
            </Typography>
            {open && inProgress && !needsSession && (
              <UpdateWait key={`${operation?.id}/${progress?.stage}`} offline={false} />
            )}
          </Stack>
          )}
          {(errorCode || missingFailure) && (
            <Alert
              severity="warning"
              action={
                dnsBlocked && !dnsNeedsAttention ? smartDnsAction : undefined
              }
            >
              {previousFailure && `${t('package_update.previous_attempt')} `}
              <span>{t(errorKey)}</span>
              {knownError && (
                <Typography component="div" variant="caption" sx={{ userSelect: 'all' }}>
                  {errorCode}
                </Typography>
              )}
            </Alert>
          )}
          {failed && platform === 'openwrt' && (
            <Alert severity="info">{t('package_update.native_recovery')}</Alert>
          )}
          {showErrorDetails && (
            <Stack spacing={0.5}>
              {failed && operation?.failure_code && (
                <Typography variant="body2" sx={{ overflowWrap: 'anywhere' }}>
                  {primaryFailureText}
                </Typography>
              )}
              {failed && operation?.code && reportOperation?.code && (
                <Typography variant="body2" sx={{ overflowWrap: 'anywhere' }}>
                  {t('package_update.operation_error', {
                    code: operation.code,
                  })}
                </Typography>
              )}
              {operation && <Typography variant="caption" sx={{ userSelect: 'all' }}>
                ID · {reportOperation?.id}
              </Typography>}
              <Button size="small" sx={{ alignSelf: 'flex-start' }} onClick={() => setGuideOpen(true)}>
                {t('diagnosis.title')}
              </Button>
              <Button
                size="small"
                startIcon={<ContentCopyIcon />}
                sx={{ alignSelf: 'flex-start' }}
                onClick={() => {
                  setCopyResult(undefined);
                  void (async () => {
                    const board = csrfToken ? await updatePlatform(csrfToken).catch(() => '') : '';
                    return copyText([['asus-entware','openwrt','keenetic-entware'].includes(platform) ? platform : '', board, errorText].filter(Boolean).join('\n'));
                  })()
                    .then((ok) => setCopyResult({ text: errorText, ok }))
                    .catch(() => setCopyResult({ text: errorText, ok: false }));
                }}
              >
                {t('package_update.copy_error')}
              </Button>
              {copyResult?.text === errorText && (
                <Typography variant="caption" role="status" aria-live="polite">
                  {t(
                    copyResult.ok
                      ? 'package_update.error_copied'
                      : 'package_update.error_copy_failed',
                  )}
                </Typography>
              )}
            </Stack>
          )}
          {check?.state === 'unconfigured' && (
            <Alert severity="info">{t('package_update.unconfigured')}</Alert>
          )}
          {check?.state === 'current' && !working && (
            <Alert severity={showErrorDetails ? 'info' : 'success'}>
              {t('package_update.current')}
            </Alert>
          )}
          {candidate && !reconnecting && (
            <>
              <Typography variant="subtitle1">
                {t(
                  candidate.action === 'configure'
                    ? 'package_update.recovery_available'
                    : 'package_update.available',
                  {
                    version: formatPackageVersion(candidate.package_version),
                  },
                )}
              </Typography>
              <Typography variant="subtitle2">
                {t('package_update.changes')}
              </Typography>
              {updates.notesLoading && (
                <Typography
                  variant="body2"
                  color="text.secondary"
                  role="status"
                >
                  {t('package_update.changes_loading')}
                </Typography>
              )}
              {updates.notes && (
                <Typography variant="body2" color="text.secondary">
                  {t('package_update.changes_range', {
                    from: updates.notes.from_build,
                    to: updates.notes.to_build,
                  })}
                </Typography>
              )}
              {updates.notes?.releases
                .filter(
                  (r) =>
                    r.notes || r.build !== candidate.build || !candidate.notes,
                )
                .map((release) => (
                  <Stack key={release.build} spacing={0.5}>
                    <Typography variant="subtitle2">
                      Build {release.build}
                    </Typography>
                    <ReleaseNotes
                      text={release.notes || t('package_update.changes_empty')}
                    />
                  </Stack>
                ))}
              {!updates.notesLoading && !updates.notes?.complete && (
                <Typography
                  variant="body2"
                  color="text.secondary"
                  role="status"
                >
                  {t('package_update.changes_partial')}
                </Typography>
              )}
              {!updates.notes?.releases.some(
                (r) => r.build === candidate.build && r.notes,
              ) &&
                candidate.notes && (
                  <Stack spacing={0.5}>
                    <Typography variant="subtitle2">
                      Build {candidate.build}
                    </Typography>
                    <ReleaseNotes text={candidate.notes} />
                  </Stack>
                )}
              <Alert severity="info">{t('package_update.preserve')}</Alert>
            </>
          )}
          {!reconnecting && operation && operation.state !== 'succeeded' && (
            <Typography variant="body2">
              {t(`package_update.state_${operation.state}`)}
            </Typography>
          )}
          {completedVersion && (
            <Stack spacing={0.5}>
              <Alert severity="success">
                {t('package_update.done', { version: completedVersion })}
              </Alert>
              <CommunityChatLink copyable />
              <Link
                href="https://github.com/madworldpay/nfqws2-asus-community"
                target="_blank"
                rel="noopener noreferrer"
                variant="caption"
                color="text.secondary"
                underline="hover"
                sx={{ alignSelf: 'flex-start' }}
              >
                {t('package_update.star_project')}
              </Link>
            </Stack>
          )}
          {operation?.core_state === 'waiting_for_wan' && (
            <Alert severity="info">{t('package_update.waiting')}</Alert>
          )}
          {settingsText && (
            <Alert severity={settingsVerified ? 'info' : 'warning'}>
              {settingsText}
            </Alert>
          )}
          {dnsText && (
            <Alert
              severity={dnsNeedsAttention ? 'warning' : 'info'}
              action={dnsNeedsAttention ? smartDnsAction : undefined}
            >
              {dnsText}
            </Alert>
          )}
          {rollback && (
            <PackageRollback
              rollback={rollback}
              blocked={updates.pending || working || recovering || needsSession}
            />
          )}
        </Stack>
      </DialogContent>
      <DialogActions sx={{ flexWrap: 'wrap', gap: 1 }}>
        <Button
          disabled={
            updates.pending || working || recovering || rollback?.working
          }
          onClick={onCheck ?? (() => void updates.refresh(true))}
        >
          {t('package_update.check')}
        </Button>
        {needsSession && onRecover && (
          <Button disabled={recovering || updates.pending} onClick={onRecover}>
            {t('package_update.recover')}
          </Button>
        )}
        {candidate && !working && !prepared && (
          <Button
            variant="outlined"
            disabled={
              updates.pending ||
              updates.checking ||
              recovering ||
              needsSession ||
              rollbackBusy
            }
            onClick={() => void updates.prepare(candidate.revision)}
          >
            {t('package_update.prepare')}
          </Button>
        )}
        {prepared && operation && (
          <Button
            variant="contained"
            disabled={
              updates.pending ||
              updates.checking ||
              recovering ||
              needsSession ||
              rollbackBusy
            }
            onClick={() => void updates.apply(operation)}
          >
            {t(
              candidate?.action === 'configure'
                ? 'package_update.configure'
                : 'package_update.install',
            )}
          </Button>
        )}
        <Button onClick={onClose}>{t('package_update.close')}</Button>
      </DialogActions>
    </Dialog>
  );
}

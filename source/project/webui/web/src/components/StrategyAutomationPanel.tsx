import { useCallback, useEffect, useRef, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Checkbox,
  CircularProgress,
  FormControlLabel,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';
import { Link as RouterLink } from '@tanstack/react-router';

import { ShareError, shareRequest } from '@/api/shareClient';

import { useAppStore } from '@/store/useAppStore';

import { useTranslation } from '@/hooks/useTranslation';

type Settings = {
  revision: string;
  monthly: boolean;
  interval_days: number;
  auto_apply: boolean;
  vpn: string | null;
  next_at: number | null;
};
type Phase =
  | 'queued'
  | 'probe_start'
  | 'probe_wait'
  | 'waiting_for_generator'
  | 'generator_start'
  | 'generator_wait'
  | 'applying'
  | 'baseline_saved'
  | 'healthy'
  | 'incomparable'
  | 'proposal'
  | 'no_improvement'
  | 'applied'
  | 'restored'
  | 'failed'
  | 'cancelled';
type VpnState = 'off' | 'ready' | 'vpn_unavailable' | 'policy_unavailable';
type Snapshot = {
  settings: Settings;
  scheduler_ready: boolean;
  baseline_at: number | null;
  job: {
    phase: Phase;
    code: string | null;
    probe_number: number;
    generator_id?: string;
    finished_at: number | null;
    degraded?: { host: string | null; protocol: string }[];
  } | null;
  vpn: {
    connections: { id: string; interface: string; protocol: string }[];
    state: VpnState;
    routes: { host: string; phase: string }[];
    last_error: string | null;
  };
};
const runningPhases: Phase[] = [
  'queued',
  'probe_start',
  'probe_wait',
  'waiting_for_generator',
  'generator_start',
  'generator_wait',
  'applying',
];
const terminalPhases: Phase[] = [
  'baseline_saved',
  'healthy',
  'incomparable',
  'proposal',
  'no_improvement',
  'applied',
  'restored',
  'failed',
  'cancelled',
];
const vpnStates: VpnState[] = [
  'off',
  'ready',
  'vpn_unavailable',
  'policy_unavailable',
];
const maxIntervalDays = 3650;
const validInterval = (days: number) =>
  Number.isInteger(days) && days >= 1 && days <= maxIntervalDays;
const sameSettings = (a: Settings, b: Settings) =>
  a.monthly === b.monthly &&
  a.interval_days === b.interval_days &&
  a.auto_apply === b.auto_apply &&
  a.vpn === b.vpn;

function parseSnapshot(value: unknown): Snapshot {
  if (!value || typeof value !== 'object') throw new Error('invalid_response');
  const v = value as Snapshot;
  if (
    !v.settings ||
    typeof v.settings.revision !== 'string' ||
    typeof v.settings.monthly !== 'boolean' ||
    !validInterval(v.settings.interval_days) ||
    typeof v.settings.auto_apply !== 'boolean' ||
    !(v.settings.vpn === null || typeof v.settings.vpn === 'string') ||
    !(v.settings.next_at === null || Number.isFinite(v.settings.next_at)) ||
    typeof v.scheduler_ready !== 'boolean' ||
    !v.vpn ||
    !vpnStates.includes(v.vpn.state) ||
    !Array.isArray(v.vpn.connections) ||
    !v.vpn.connections.every(
      (row) =>
        typeof row.id === 'string' &&
        typeof row.interface === 'string' &&
        typeof row.protocol === 'string',
    ) ||
    !Array.isArray(v.vpn.routes) ||
    !v.vpn.routes.every(
      (row) => typeof row.host === 'string' && typeof row.phase === 'string',
    ) ||
    !(
      v.job === null ||
      runningPhases.includes(v.job.phase) ||
      terminalPhases.includes(v.job.phase)
    )
  )
    throw new Error('invalid_response');
  return v;
}

export function StrategyAutomationPanel({ csrfToken }: { csrfToken: string }) {
  const { t, langcode } = useTranslation();
  const { setNeedSave, setOnSave } = useAppStore();
  const [snapshot, setSnapshot] = useState<Snapshot>();
  const [draft, setDraft] = useState<Settings>();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const latest = useRef<Settings | undefined>(undefined);
  const polling = useRef<Promise<void> | null>(null);
  const mutationPending = useRef(false);
  const mounted = useRef(false);
  const receive = useCallback((value: unknown, replace = false) => {
    const next = parseSnapshot(value);
    const previous = latest.current;
    if (!mounted.current) return;
    latest.current = next.settings;
    setSnapshot(next);
    setDraft((current) =>
      replace || !current || (previous && sameSettings(current, previous))
        ? next.settings
        : current,
    );
  }, []);
  const refresh = useCallback(
    (replace = false) => {
      if (mutationPending.current || polling.current) return polling.current;
      const request = (async () => {
        try {
          receive(
            await shareRequest(csrfToken, 'automationstatus', {}, 65536),
            replace,
          );
          if (mounted.current) setError('');
        } catch (e) {
          if (mounted.current)
            setError(e instanceof ShareError ? e.code : 'unavailable');
        } finally {
          polling.current = null;
        }
      })();
      polling.current = request;
      return request;
    },
    [csrfToken, receive],
  );
  useEffect(() => {
    mounted.current = true;
    void refresh();
    const timer = window.setInterval(() => void refresh(), 10000);
    return () => {
      mounted.current = false;
      window.clearInterval(timer);
    };
  }, [refresh]);
  const action = useCallback(
    async (
      cmd: string,
      params: Record<string, string> = {},
      replace = false,
    ) => {
      if (mutationPending.current) return;
      mutationPending.current = true;
      setBusy(true);
      setError('');
      try {
        await polling.current;
        if (!mounted.current) return;
        receive(await shareRequest(csrfToken, cmd, params, 65536), replace);
      } catch (e) {
        if (mounted.current)
          setError(e instanceof ShareError ? e.code : 'unavailable');
      } finally {
        mutationPending.current = false;
        if (mounted.current) setBusy(false);
      }
    },
    [csrfToken, receive],
  );
  const dirty = !!(
    draft &&
    snapshot &&
    !sameSettings(draft, snapshot.settings)
  );
  const save = useCallback(async () => {
    if (!draft || !dirty) return;
    if (!validInterval(draft.interval_days)) {
      setError('invalid_interval');
      return;
    }
    await action(
      'automationsave',
      {
        revision: draft.revision,
        monthly: draft.monthly ? '1' : '0',
        interval_days: String(draft.interval_days),
        auto_apply: draft.auto_apply ? '1' : '0',
        vpn: draft.vpn ?? '',
      },
      true,
    );
  }, [action, draft, dirty]);
  useEffect(() => {
    setNeedSave(dirty);
    return () => setNeedSave(false);
  }, [dirty, setNeedSave]);
  useEffect(() => {
    setOnSave(save);
    return () => setOnSave(async () => {});
  }, [save, setOnSave]);
  const change = (patch: Partial<Settings>) =>
    setDraft((current) => (current ? { ...current, ...patch } : current));
  const date = (timestamp: number | null) =>
    timestamp
      ? new Intl.DateTimeFormat(langcode, {
          dateStyle: 'short',
          timeStyle: 'short',
        }).format(new Date(timestamp * 1000))
      : t('automation.never');
  const active = !!(
    snapshot?.job && runningPhases.includes(snapshot.job.phase)
  );
  const errorLabel =
    error === 'busy'
      ? t('automation.busy')
      : error === 'source_changed'
        ? t('automation.changed')
        : error === 'unsupported_scheduler'
          ? t('automation.scheduler_unavailable')
          : error === 'invalid_interval'
            ? t('automation.interval_invalid')
            : t('automation.request_failed');
  const phase = snapshot?.job?.phase;
  const jobCode = snapshot?.job?.code;
  const jobHint =
    jobCode === 'busy'
      ? t('automation.busy')
      : jobCode === 'orchestrator_active'
        ? t('automation.orchestrator_active')
        : jobCode === 'split_mode_active'
          ? t('automation.split_mode_active')
          : jobCode === 'service_stopped'
            ? t('automation.service_stopped')
            : jobCode === 'not_installed'
              ? t('automation.detector_missing')
              : jobCode === 'source_changed'
                ? t('automation.check_changed')
                : null;
  return (
    <Box
      sx={{
        width: '100%',
        minWidth: 0,
        maxWidth: 1040,
        mx: 'auto',
        p: { xs: 1.75, sm: 3 },
        alignSelf: 'flex-start',
      }}
    >
      <Stack spacing={2.5}>
        <Typography variant="h5" component="h1">
          {t('automation.title')}
        </Typography>
        {error && (
          <Alert
            severity="error"
            action={
              <Button onClick={() => void refresh(error === 'source_changed')}>
                {t('automation.refresh')}
              </Button>
            }
          >
            {errorLabel}
          </Alert>
        )}
        {!snapshot || !draft ? (
          <CircularProgress size={24} />
        ) : (
          <>
            {!snapshot.scheduler_ready && (
              <Alert severity="warning">
                {t('automation.scheduler_unavailable')}
              </Alert>
            )}
            <Stack
              component="section"
              spacing={1.5}
              sx={{
                bgcolor: 'background.paper',
                border: 1,
                borderColor: 'divider',
                borderRadius: 2,
                p: 2,
              }}
            >
              <Typography variant="h6" component="h2">
                {t('automation.vpn')}
              </Typography>
              <TextField
                select
                size="small"
                fullWidth
                label={t('automation.vpn_connection')}
                value={draft.vpn ?? ''}
                disabled={busy}
                onChange={(event) =>
                  change({ vpn: event.target.value || null })
                }
              >
                <MenuItem value="">{t('automation.off')}</MenuItem>
                {snapshot.vpn.connections.map((row) => (
                  <MenuItem key={row.id} value={row.id}>
                    {row.protocol} · {row.interface}
                  </MenuItem>
                ))}
                {draft.vpn &&
                  !snapshot.vpn.connections.some(
                    (row) => row.id === draft.vpn,
                  ) && (
                    <MenuItem disabled value={draft.vpn}>
                      {draft.vpn} · {t('automation.unavailable')}
                    </MenuItem>
                  )}
              </TextField>
              <Typography variant="body2" color="text.secondary">
                {t(
                  snapshot.vpn.connections.length
                    ? 'automation.vpn_help'
                    : 'automation.no_vpn',
                )}
              </Typography>
              {snapshot.settings.vpn && (
                <Typography
                  variant="body2"
                  color={
                    snapshot.vpn.state === 'ready'
                      ? 'success.main'
                      : 'text.secondary'
                  }
                >
                  {t(`automation.vpn_states.${snapshot.vpn.state}`)}
                </Typography>
              )}
              {snapshot.vpn.last_error && (
                <Alert severity="warning">{t('automation.vpn_error')}</Alert>
              )}
              {snapshot.vpn.routes.some((row) => row.phase === 'active') && (
                <Typography variant="body2">
                  {t('automation.reserve_routes')}{' '}
                  {
                    snapshot.vpn.routes.filter((row) => row.phase === 'active')
                      .length
                  }
                </Typography>
              )}
            </Stack>
            <Stack
              component="section"
              spacing={1.5}
              sx={{
                bgcolor: 'background.paper',
                border: 1,
                borderColor: 'divider',
                borderRadius: 2,
                p: 2,
              }}
            >
              <Typography variant="h6" component="h2">
                {t('automation.checks')}
              </Typography>
              <FormControlLabel
                control={
                  <Checkbox
                    checked={draft.monthly}
                    disabled={busy}
                    onChange={(_, checked) => change({ monthly: checked })}
                  />
                }
                label={t('automation.monthly')}
              />
              <TextField
                type="number"
                size="small"
                label={t('automation.interval_days')}
                value={
                  Number.isFinite(draft.interval_days)
                    ? draft.interval_days
                    : ''
                }
                error={!validInterval(draft.interval_days)}
                helperText={
                  !validInterval(draft.interval_days)
                    ? t('automation.interval_invalid')
                    : undefined
                }
                disabled={busy}
                slotProps={{
                  htmlInput: { min: 1, max: maxIntervalDays, step: 1 },
                }}
                onChange={(event) =>
                  change({
                    interval_days:
                      event.target.value === ''
                        ? NaN
                        : Number(event.target.value),
                  })
                }
                sx={{ width: '100%', maxWidth: 250 }}
              />
              <Typography variant="body2" color="text.secondary">
                {t('automation.monthly_help')}
              </Typography>
              <FormControlLabel
                control={
                  <Checkbox
                    checked={draft.auto_apply}
                    disabled={busy}
                    onChange={(_, checked) => change({ auto_apply: checked })}
                  />
                }
                label={t('automation.auto_apply')}
              />
              <Typography variant="body2" color="text.secondary">
                {t('automation.auto_apply_help')}
              </Typography>
              {dirty && (
                <Typography variant="body2" color="warning.main">
                  {t('automation.save_hint')}
                </Typography>
              )}
              <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                <Button
                  variant="contained"
                  disabled={
                    dirty || busy || active || !snapshot.scheduler_ready
                  }
                  onClick={() => void action('automationcheck')}
                >
                  {t('automation.check_now')}
                </Button>
                {active && (
                  <Button
                    color="warning"
                    disabled={busy}
                    onClick={() => void action('automationcancel')}
                  >
                    {t('automation.cancel')}
                  </Button>
                )}
                {phase === 'proposal' && (
                  <Button component={RouterLink} to="/tools/strategy-picker">
                    {t('automation.open_generator')}
                  </Button>
                )}
              </Stack>
              <Typography variant="body2">
                {t('automation.baseline_at')} {date(snapshot.baseline_at)}
              </Typography>
              {snapshot.settings.monthly && (
                <Typography variant="body2">
                  {t('automation.next_check')} {date(snapshot.settings.next_at)}
                </Typography>
              )}
              {phase && (
                <Alert
                  severity={
                    phase === 'failed'
                      ? 'warning'
                      : phase === 'healthy' ||
                          phase === 'applied' ||
                          phase === 'baseline_saved'
                        ? 'success'
                        : 'info'
                  }
                  aria-live="polite"
                >
                  {t(`automation.phases.${phase}`)}
                  {phase === 'probe_wait' && snapshot.job?.probe_number
                    ? ` (${snapshot.job.probe_number}/2)`
                    : ''}
                  {snapshot.job?.degraded?.length
                    ? ` · ${t('automation.degraded')} ${snapshot.job.degraded.length}`
                    : ''}
                  {jobHint && (
                    <Typography variant="body2">{jobHint}</Typography>
                  )}
                </Alert>
              )}
            </Stack>
          </>
        )}
      </Stack>
    </Box>
  );
}

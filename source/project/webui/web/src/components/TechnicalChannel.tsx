import { useEffect, useMemo, useState, useSyncExternalStore } from 'react';
import {
  Alert,
  Box,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  TextField,
  Typography,
} from '@mui/material';

import {
  TechnicalChannelSession,
  technicalRequest,
} from '@/api/technicalChannelClient';

import { InlineHelp } from '@/components/InlineHelp';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

export const TechnicalChannel = () => {
  const { t, langcode } = useTranslation();
  const { csrfToken, anonym } = useStatus();
  const [open, setOpen] = useState(false);
  const [invitation, setInvitation] = useState('');
  const session = useMemo(
    () =>
      new TechnicalChannelSession((cmd, link) =>
        technicalRequest(csrfToken ?? '', cmd, link),
      ),
    [csrfToken],
  );
  const { state, error, busy, unresolved } = useSyncExternalStore(
    session.subscribe,
    session.snapshot,
  );
  const active =
    state.state === 'connecting' || state.state === 'connected' || unresolved;
  const refresh = session.refresh;
  useEffect(() => {
    if (csrfToken && !anonym) void refresh();
  }, [refresh, csrfToken, anonym]);
  useEffect(() => {
    if (!active || !csrfToken || anonym) return;
    const timer = window.setInterval(() => {
      void refresh();
    }, 2000);
    return () => window.clearInterval(timer);
  }, [active, refresh, csrfToken, anonym]);
  const close = () => {
    setOpen(false);
    setInvitation('');
  };
  const action = async (cmd: 'technicalstart' | 'technicalstop') => {
    if (!csrfToken || busy) return;
    const link = invitation;
    setInvitation('');
    await session.action(cmd, link);
  };
  const labels = {
    idle: t('technical.idle'),
    connecting: t('technical.connecting'),
    connected: t('technical.connected'),
    stopped: t('technical.stopped'),
    expired: t('technical.expired'),
    failed: t('technical.failed'),
  };
  const statusLabel = error
    ? t('technical.status_unavailable')
    : unresolved
      ? t('technical.status_checking')
      : labels[state.state];
  const messages: Record<string, string> = {
    auth_required: t('technical.auth_required'),
    invalid_invitation: t('technical.invalid_invitation'),
    key_conflict: t('technical.key_conflict'),
    unsafe_key_file: t('technical.unsafe_key_file'),
    unsafe_root_permissions: t('technical.unsafe_root_permissions'),
    unsupported_runtime: t('technical.unsupported_runtime'),
    root_required: t('technical.unsupported_runtime'),
    busy: t('technical.busy'),
    expired: t('technical.expired'),
    interrupted: t('technical.interrupted'),
    multicall_usage: t('technical.local_server_failed'),
    unsupported_option: t('technical.unsupported_runtime'),
    host_key_mismatch: t('technical.server_identity_failed'),
    authentication_failed: t('technical.server_auth_failed'),
    connection_refused: t('technical.server_refused'),
    connection_timeout: t('technical.server_timeout'),
  };
  const problem = error ?? state.code;
  const diagnosticMessage =
    !error && state.state === 'failed' && state.diagnostic
      ? (messages[state.diagnostic.reason] ??
        (state.diagnostic.stage === 'local_server'
          ? t('technical.local_server_failed')
          : undefined))
      : undefined;
  return (
    <>
      <Box
        sx={{
          px: { xs: 0.5, sm: 1.5 },
          minWidth: 0,
          display: 'flex',
          alignItems: 'center',
          gap: 0.5,
          flexWrap: 'wrap',
        }}
      >
        <Button
          size="small"
          color="inherit"
          aria-haspopup="dialog"
          sx={{
            color: 'text.secondary',
            textTransform: 'none',
            fontSize: 12,
            minHeight: { xs: 36, sm: 28 },
            '@media (pointer:coarse)': { minHeight: 36 },
          }}
          onClick={() => {
            setOpen(true);
            if (csrfToken && !anonym) void refresh();
          }}
        >
          {t('technical.title')}
        </Button>
        <InlineHelp title={t('technical.help_title')}>
          <Stack spacing={1}>
            {[
              'arrangement',
              'invitation_help',
              'not_support',
              'not_request',
              'disconnect_help',
            ].map((key) => (
              <Typography key={key}>
                {t(`technical.${key}` as 'technical.arrangement')}
              </Typography>
            ))}
          </Stack>
        </InlineHelp>
        {(active || (Boolean(error) && csrfToken && !anonym)) && (
          <Typography
            variant="caption"
            color={error ? 'warning.main' : 'text.secondary'}
            role="status"
          >
            {statusLabel}
          </Typography>
        )}
      </Box>
      <Dialog open={open} fullWidth maxWidth="sm" onClose={close}>
        <DialogTitle>{t('technical.title')}</DialogTitle>
        <DialogContent dividers>
          <Stack spacing={2}>
            <Typography>{t('technical.arrangement')}</Typography>
            <Typography variant="body2" color="text.secondary">
              {t('technical.access')}
            </Typography>
            <Typography role="status">{statusLabel}</Typography>
            {state.expires_at !== null && (
              <Typography variant="body2">
                {t('technical.deadline', {
                  time: new Date(state.expires_at * 1000).toLocaleString(
                    langcode === 'en' ? 'en-GB' : 'ru-RU',
                  ),
                })}
              </Typography>
            )}
            {(anonym || problem) && (
              <Alert severity="warning">
                {anonym
                  ? messages.auth_required
                  : (diagnosticMessage ??
                    messages[problem ?? ''] ??
                    t('technical.connection_failed'))}
              </Alert>
            )}
            {!active && (
              <TextField
                label={t('technical.link')}
                value={invitation}
                onChange={(e) => setInvitation(e.target.value)}
                multiline
                minRows={2}
                autoComplete="off"
                spellCheck={false}
                disabled={busy || anonym}
                slotProps={{ htmlInput: { maxLength: 16384 } }}
                helperText={t('technical.link_hint')}
              />
            )}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={close}>{t('common.close')}</Button>
          {error && !anonym && csrfToken && (
            <Button disabled={busy} onClick={() => void refresh()}>
              {t('technical.check_status')}
            </Button>
          )}
          {active ? (
            <Button
              disabled={busy || anonym}
              color="error"
              onClick={() => void action('technicalstop')}
            >
              {t('technical.disconnect')}
            </Button>
          ) : (
            <Button
              disabled={busy || anonym || !csrfToken || !invitation.trim()}
              onClick={() => void action('technicalstart')}
            >
              {t('technical.connect')}
            </Button>
          )}
        </DialogActions>
      </Dialog>
    </>
  );
};

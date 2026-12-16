import { lazy, Suspense, useEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import CloudDoneIcon from '@mui/icons-material/CloudDone';
import CloudOffIcon from '@mui/icons-material/CloudOff';
import FileDownloadOutlinedIcon from '@mui/icons-material/FileDownloadOutlined';
import HelpOutlineIcon from '@mui/icons-material/HelpOutline';
import PasswordIcon from '@mui/icons-material/Password';
import PlayArrowIcon from '@mui/icons-material/PlayArrow';
import SaveIcon from '@mui/icons-material/Save';
import ShieldOutlinedIcon from '@mui/icons-material/ShieldOutlined';
import StopCircleIcon from '@mui/icons-material/StopCircle';
import TerminalIcon from '@mui/icons-material/Terminal';
import {
  Alert,
  AlertTitle,
  Box,
  Button,
  Checkbox,
  FormControlLabel,
  IconButton,
  LinearProgress,
  Snackbar,
  Link,
  Stack,
  Tooltip,
  Typography,
} from '@mui/material';
import { Link as RouterLink, useNavigate } from '@tanstack/react-router';

import { API } from '@/api/client';
import type { MeasuredImport } from '@/api/importClient';
import { type ServiceActionRequest } from '@/api/schema';
import {
  exportStrategy,
  ShareError,
  isDownloadShareInput,
  type DownloadShareInput,
} from '@/api/shareClient';

import { ArkDialog } from '@/components/ArkDialog';
import { CommunityActions } from '@/components/CommunityActions';
import { CurrentVersion } from '@/components/CurrentVersion';
import { ImportDialog } from '@/components/ImportDialog';
import { OutputLogDialog } from '@/components/OutputLogDialog';
import { PasswordDialog } from '@/components/PasswordDialog';
import { RequirementsDialog } from '@/components/RequirementsDialog';
import { RestartScheduleDialog } from '@/components/RestartScheduleDialog';
import { ArtifactShareDialog } from '@/components/ShareDialog';
import { Trans } from '@/components/Trans';

import { useAppStore } from '@/store/useAppStore';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

const DpiTerminalDialog = lazy(() =>
  import('@/components/DpiTerminalDialog').then((module) => ({
    default: module.DpiTerminalDialog,
  })),
);

const platformDisplay = {
  'asus-entware': 'nfqws2-asus',
  'keenetic-entware': 'S51nfqws2',
  openwrt: 'nfqws2-native',
} as const;

export const Header = ({
  rabbitSlot,
  sidebarVersionSlot,
  sidebarHelpSlot,
  compactMenu,
  onCloseCompactMenu,
  dpiTerminalOpen: controlledDpiTerminalOpen,
  setDpiTerminalOpen: setControlledDpiTerminalOpen,
}: {
  rabbitSlot?: HTMLDivElement | null;
  sidebarVersionSlot?: HTMLDivElement | null;
  sidebarHelpSlot?: HTMLDivElement | null;
  compactMenu?: ReactNode;
  onCloseCompactMenu?: VoidFunction;
  dpiTerminalOpen?: boolean;
  setDpiTerminalOpen?: (open: boolean) => void;
} = {}) => {
  const { t } = useTranslation();
  const navigate = useNavigate();

  const {
    service,
    arkLoaded,
    strategyTitle,
    platform,
    strategyPicker,
    authenticated,
    anonym,
    csrfToken,
    isReady,
  } = useStatus();

  const { auth, needSave, onSave, needReload, setNeedReload } = useAppStore();

  // Basic service actions also work in the intentionally password-free panel.
  // Session CSRF protection also applies in the intentionally password-free mode.
  const canControlService = auth && isReady && (authenticated || anonym);

  const [output, setOutput] = useState<boolean | string>(false);
  const [passwordOpen, setPasswordOpen] = useState(false);
  const [arkOpen, setArkOpen] = useState(false);
  const [requirementsOpen, setRequirementsOpen] = useState(false);
  const exporting = useRef(false);
  const [mobileDns, setMobileDns] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);
  const [exportError, setExportError] = useState('');
  const [downloadShare, setDownloadShare] = useState<DownloadShareInput | null>(
    null,
  );
  useEffect(() => {
    if (!canControlService || !csrfToken) return;
    const open = (event: Event) => {
      const value = (event as CustomEvent<unknown>).detail;
      if (isDownloadShareInput(value))
        setDownloadShare(Object.freeze({ ...value }));
    };
    window.addEventListener('nfqws-share-download', open);
    if (new URLSearchParams(window.location.search).has('share-frank')) {
      try {
        const raw = sessionStorage.getItem('nfqws-share-download-v1');
        sessionStorage.removeItem('nfqws-share-download-v1');
        if (raw && raw.length < 1410000) {
          const value: unknown = JSON.parse(raw);
          if (isDownloadShareInput(value))
            setDownloadShare(Object.freeze({ ...value }));
        }
      } catch {
        /* Optional download content, never consent to send. */
      }
    }
    return () => window.removeEventListener('nfqws-share-download', open);
  }, [canControlService, csrfToken]);

  const [importOpen, setImportOpen] = useState<true | MeasuredImport | null>(
    null,
  );
  useEffect(() => {
    if (
      !canControlService ||
      !strategyPicker ||
      !csrfToken ||
      needSave ||
      new URLSearchParams(window.location.search).get('picker-import') !== '1'
    )
      return;
    try {
      const raw = sessionStorage.getItem('nfqws-picker-import-v1');
      sessionStorage.removeItem('nfqws-picker-import-v1');
      if (!raw || raw.length > 128) return;
      const measured = JSON.parse(raw) as Partial<MeasuredImport> | null;
      if (
        typeof measured?.id === 'string' &&
        typeof measured.result === 'string' &&
        measured.id.length === 32 &&
        measured.result.length === 32 &&
        /^[a-f0-9]{32}$/.test(measured.id) &&
        /^[a-f0-9]{32}$/.test(measured.result)
      )
        setImportOpen({ id: measured.id, result: measured.result });
    } catch {
      /* The handoff contains only references to locally saved measurements. */
    }
  }, [canControlService, csrfToken, needSave, strategyPicker]);
  const [scheduleOpen, setScheduleOpen] = useState(false);
  const [localDpiTerminalOpen, setLocalDpiTerminalOpen] = useState(false);
  const dpiTerminalOpen = controlledDpiTerminalOpen ?? localDpiTerminalOpen;
  const setDpiTerminalOpen = setControlledDpiTerminalOpen ?? setLocalDpiTerminalOpen;
  const [siteCheckTargets, setSiteCheckTargets] = useState<
    string[] | undefined
  >();
  useEffect(() => {
    if (
      !canControlService ||
      !csrfToken ||
      !new URLSearchParams(window.location.search).has('site-check')
    )
      return;
    try {
      const raw = sessionStorage.getItem('nfqws-site-check-targets-v1');
      sessionStorage.removeItem('nfqws-site-check-targets-v1');
      if (!raw || raw.length > 4096) return;
      const targets: unknown = JSON.parse(raw);
      if (
        !Array.isArray(targets) ||
        targets.length < 1 ||
        targets.length > 10 ||
        targets.some(
          (value) =>
            typeof value !== 'string' ||
            value.length > 253 ||
            !/^[a-z0-9.-]+$/.test(value),
        )
      )
        return;
      setSiteCheckTargets(targets);
      setDpiTerminalOpen(true);
    } catch {
      /* The handoff contains optional input, never job or permission state. */
    }
  }, [canControlService, csrfToken, setDpiTerminalOpen]);

  const [actionPending, setActionPending] = useState(false);
  const actionInFlight = useRef(false);

  const handleMenuClick = async (command: ServiceActionRequest['cmd']) => {
    if (!canControlService || actionInFlight.current) return;
    actionInFlight.current = true;
    setActionPending(true);
    setOutput(true);
    try {
      const { data, error } = await API.action(command);
      const lines = data?.output?.join('\n') || '';
      const failed = error || !data || data.status !== 0;
      setOutput(
        `> ${platformDisplay[platform]} ${command}\n${lines}${failed ? `\n${t(command === 'restart' ? 'restart_schedule.restart_failed' : 'restart_schedule.action_failed')}` : ''}`,
      );
      if (!failed && command === 'upgrade') setNeedReload(true);
      if (!failed && (command === 'start' || command === 'restart'))
        useAppStore.getState().setImportRestartPending(false);
    } catch {
      setOutput(
        t(
          command === 'restart'
            ? 'restart_schedule.restart_failed'
            : 'restart_schedule.action_failed',
        ),
      );
    } finally {
      actionInFlight.current = false;
      setActionPending(false);
      void API.invalidateStatus();
    }
  };

  const pendingImport = useAppStore((state) => state.importRestartPending);
  const compact = Boolean(compactMenu);
  const strategyName = auth && service && !pendingImport && strategyTitle ? (
    <Typography
      component="span"
      variant="body2"
      dir="auto"
      data-active-strategy
      title={strategyTitle}
      sx={{
        fontWeight: 500,
        minWidth: 0,
        maxWidth: compact ? '55%' : 'min(28vw, 260px)',
        overflow: 'hidden',
        textOverflow: 'ellipsis',
        whiteSpace: 'nowrap',
        textTransform: 'none',
        ...(compact ? { ml: 'auto', pl: 1 } : { textAlign: 'right' }),
      }}
    >
      {strategyTitle}
    </Typography>
  ) : null;
  const menuTools = compact || Boolean(sidebarHelpSlot && sidebarVersionSlot);
  const sidebarToolbar = !compact && menuTools;
  const openMenuDialog = (open: () => void) => {
    if (compact) onCloseCompactMenu?.();
    open();
  };
  const openImport = () => setImportOpen(true);
  const saveStrategy = async (smartDns = false) => {
    setMobileDns(false);
    if (exporting.current) return;
    if (!csrfToken) {
      setExportError(t('share.errors.unauthorized'));
      return;
    }
    exporting.current = true;
    setExportBusy(true);
    setExportError('');
    try {
      await exportStrategy(csrfToken, service && !pendingImport ? strategyTitle : undefined, smartDns);
    } catch (e) {
      if (e instanceof DOMException && e.name === 'AbortError') return;
      const code = e instanceof ShareError ? e.code : '';
      if (code === 'unauthorized') useAppStore.getState().setAuth(false);
      if (code === 'unauthorized' || code === 'forbidden' || code === 'busy')
        setExportError(t(`share.errors.${code}`));
      else if (code === 'invalid_dns_resource' || code === 'private_dns_url')
        setExportError(t('community.export_dns_missing'));
      else if (code === 'strategy_scope_incomplete' || code === 'resource_unavailable')
        setExportError(t('community.export_missing'));
      else if (code === 'output_limit' || code === 'file_too_large')
        setExportError(t('community.export_limit'));
      else if (code === 'source_changed')
        setExportError(t('community.export_changed'));
      else setExportError(t('community.export_failed'));
    } finally {
      exporting.current = false;
      setExportBusy(false);
    }
  };
  const helpActions = (
    <>
      <Button
        variant={menuTools ? 'text' : 'outlined'}
        size="small"
        onClick={() => openMenuDialog(() => setRequirementsOpen(true))}
        startIcon={<HelpOutlineIcon />}
        sx={menuTools ? undefined : {
          borderWidth: 2,
          borderColor: 'primary.main',
          '&:hover': { borderWidth: 2 },
        }}
      >
        <Trans i18nKey="requirements.title" />
      </Button>
      {auth && platform !== 'keenetic-entware' && (
        <Button
          variant={menuTools ? 'text' : 'outlined'}
          size="small"
          startIcon={menuTools ? <ShieldOutlinedIcon /> : undefined}
          onClick={() => openMenuDialog(() => setArkOpen(true))}
        >
          <Trans i18nKey="ark.title" />
        </Button>
      )}
    </>
  );

  const displayVersion = (
    <CurrentVersion
      rabbitSlot={rabbitSlot}
      badgeSlot={sidebarVersionSlot}
      sx={{ alignItems: 'center', flexGrow: 0, height: 36 }}
    />
  );
  const menuButtons = sidebarHelpSlot && createPortal(
    <Stack spacing={0.5} sx={{
      mt: compact ? 0 : 1.375,
      '& .MuiButton-root': {
        justifyContent: 'flex-start', color: 'text.primary', minHeight: 40,
        borderRadius: 2, px: 1.5, fontSize: 14, fontWeight: 400,
      },
      '& .MuiButton-startIcon': { ml: 0, mr: 0.75 },
      '& .MuiButton-startIcon svg': { fontSize: 18 },
    }}>
      {helpActions}
      {compact && auth && (
        <>
        <FormControlLabel
          sx={{ m: 0, '& .MuiTypography-root': { fontSize: 13 } }}
          control={<Checkbox size="small" checked={mobileDns} disabled={exportBusy}
            onChange={(_, checked) => setMobileDns(checked)} />}
          label={t('community.export_dns')}
        />
        <Button size="small" aria-label={t('community.export')} disabled={exportBusy} startIcon={<FileDownloadOutlinedIcon />}
          onClick={() => openMenuDialog(() => void saveStrategy(mobileDns))}>
          {t('community.export_short')}
          {strategyName}
        </Button>
        </>
      )}
      {compact && auth && platform !== 'keenetic-entware' && (
        <Button size="small" startIcon={<PasswordIcon />} onClick={() => openMenuDialog(() => setPasswordOpen(true))}>
          {t('auth.change_password')}
        </Button>
      )}
      {compact && canControlService && (
        <>
          <Button size="small" startIcon={<PlayArrowIcon />} disabled={service || actionPending}
            onClick={() => openMenuDialog(() => void handleMenuClick('start'))}>
            {t('common.start')}
          </Button>
          <Button size="small" startIcon={<Box component="span" aria-hidden="true">↻</Box>}
            disabled={!service || actionPending} onClick={() => openMenuDialog(() => void handleMenuClick('restart'))}>
            {t('restart_schedule.restart')}
          </Button>
          <Button size="small" startIcon={<StopCircleIcon />} disabled={!service || actionPending}
            onClick={() => openMenuDialog(() => void handleMenuClick('stop'))}>
            {t('common.stop')}
          </Button>
          {csrfToken && (
            <Button size="small" startIcon={<Box component="span" aria-hidden="true">⏱</Box>}
              aria-haspopup="dialog" onClick={() => openMenuDialog(() => setScheduleOpen(true))}>
              {t('restart_schedule.title')}
            </Button>
          )}
        </>
      )}
    </Stack>, sidebarHelpSlot,
  );

  return (
    <>
      <Box
        component="header"
        sx={{
          display: 'flex',
          flexDirection: 'column',
          justifyContent: 'center',
          px: 'max(15px, 1.6vh)',
          py: compact ? 1 : sidebarToolbar ? 1.75 : 'max(15px, 1.6vh)',
          borderBottom: '1px solid',
          borderColor: 'divider',
          backgroundColor: 'background.paper',
          whiteSpace: 'nowrap',
          '& .MuiButton-root, & .MuiIconButton-root, & .MuiChip-root': {
            height: 36,
            minHeight: 36,
            flexShrink: 0,
          },
          '& .MuiIconButton-root': { width: 36 },
          '@media (max-width: 599.95px)': {
            px: 1.25,
            py: 1,
            '& .MuiButton-root': {
              fontSize: 12,
              px: 0.75,
              minHeight: 36,
            },
            '& .MuiButton-startIcon': { ml: 0, mr: 0.5 },
            '& .MuiIconButton-root': { width: 36, height: 36 },
            '& .MuiButton-root img': { width: 22, height: 22 },
          },
        }}
      >
        <Box
          display="flex"
          alignItems="center"
          justifyContent="space-between"
          flexWrap={compact || sidebarToolbar ? 'nowrap' : 'wrap'}
          rowGap={{ xs: 1, sm: 2 }}
          columnGap={sidebarToolbar ? 2.25 : 1}
        >
          {compactMenu}
          <Link
            component={RouterLink}
            underline="none"
            to="/"
            sx={{
              display: 'inline-flex',
              gap: 1.3,
              alignItems: 'center',
              direction: 'row',
              userSelect: 'none',
              flexShrink: compact ? 1 : 0,
              minWidth: 0,
              ...(compact && { marginRight: 'auto' }),
            }}
          >
            <Typography
              component="h2"
              fontFamily={'Roboto, sans-serif'}
              textTransform="uppercase"
              color="primary.main"
              fontSize="1.1875rem"
              fontWeight={650}
              letterSpacing="0.035em"
              lineHeight={1}
              sx={{
                ...(compact && { overflow: 'hidden', textOverflow: 'ellipsis' }),
                '@media (max-width: 475px)': {
                  fontSize: '0.85em',
                },
              }}
            >
              NFQWS2 COMMUNITY
            </Typography>

            {auth && service && (
              <CloudDoneIcon
                sx={{
                  fontSize: '1.25em',
                  color: 'success.main',
                  alignSelf: 'center',
                  opacity: 0.9,
                  '@media (max-width: 475px)': {
                    fontSize: '1em',
                  },
                }}
              />
            )}
            {auth && !service && (
              <CloudOffIcon
                sx={{
                  fontSize: '1.25em',
                  color: 'error.main',
                  alignSelf: 'center',
                  opacity: 0.9,
                  '@media (max-width: 475px)': {
                    fontSize: '1em',
                  },
                }}
              />
            )}
          </Link>
          {compact ? (
            <Stack direction="row" spacing={0.5} sx={{ flexShrink: 0 }}>
              {auth && (
                <IconButton
                  size="small"
                  disabled={needSave || actionPending}
                  onClick={openImport}
                  aria-label={t('community.import')}
                  aria-haspopup="dialog"
                >
                  <FileDownloadOutlinedIcon fontSize="small" />
                </IconButton>
              )}
              <IconButton
                size="small"
                disabled={!needSave}
                color="error"
                onClick={onSave}
                aria-label={t('common.save')}
              >
                <SaveIcon fontSize="small" />
              </IconButton>
            </Stack>
          ) : <Stack
            direction="row"
            spacing={{ xs: 0.5, sm: 0.75 }}
            useFlexGap
            flexWrap={sidebarToolbar ? 'nowrap' : 'wrap'}
            flexGrow={1}
            alignItems="center"
            justifyContent="flex-end"
            sx={sidebarToolbar ? {
              display: 'grid', gridAutoFlow: 'column', gridAutoColumns: 'minmax(0, 1fr)',
              flexBasis: strategyName ? 'min(100%, 1020px)' : 'min(100%, 773px)',
              ...(strategyName && { gridTemplateColumns: 'minmax(0, 2fr)' }),
              flexGrow: 0, gap: 0.75, minWidth: 0,
              justifyContent: 'stretch',
              '& .MuiButton-root, & .MuiIconButton-root': {
                width: '100%', minWidth: 0, px: 0.75, border: '1px solid',
                borderColor: 'divider', borderRadius: 2, fontSize: 12,
              },
              '& .MuiButton-startIcon': { ml: 0, mr: 0.625 },
              '& .MuiButton-startIcon svg': { fontSize: 16 },
              '@media (max-width: 1280px)': {
                '& .panel-action-label': { display: 'none' },
                '& .MuiButton-startIcon': { m: 0 },
              },
            } : { rowGap: 1, flexBasis: { xs: '100%', lg: 0 }, minWidth: 0 }}
          >
            {displayVersion}
            {sidebarHelpSlot ? menuButtons : helpActions}
            {!sidebarToolbar && canControlService && csrfToken && (
              <Button
                variant="outlined"
                size="small"
                startIcon={<TerminalIcon />}
                aria-haspopup="dialog"
                aria-expanded={dpiTerminalOpen}
                onClick={() => setDpiTerminalOpen(true)}
              >
                {t('dpi_terminal.title')}
              </Button>
            )}
            {strategyName}
            {auth && (
              <CommunityActions
                inToolbar={sidebarToolbar}
                onImport={openImport}
                importDisabled={needSave || actionPending}
                onExport={(smartDns) => void saveStrategy(smartDns)}
                exportBusy={exportBusy}
              />
            )}
            {auth && platform !== 'keenetic-entware' && (
              <Tooltip title={t('auth.change_password')} enterTouchDelay={0}>
                <IconButton
                  size="small"
                  aria-label={t('auth.change_password')}
                  onClick={() => setPasswordOpen(true)}
                  sx={{
                    width: 34,
                    height: 34,
                    border: '1px solid',
                    borderColor: 'divider',
                    borderRadius: 1,
                  }}
                >
                  <PasswordIcon fontSize="small" />
                </IconButton>
              </Tooltip>
            )}
            <Stack
              direction="row"
              alignItems="center"
              flexGrow={0}
              justifyContent="flex-end"
              sx={sidebarToolbar ? { display: 'contents' } : undefined}
            >
              {canControlService && (
                <>
                  <Tooltip title={t('common.start')} enterTouchDelay={0}>
                    <span>
                      <IconButton
                        size="small"
                        aria-label={t('common.start')}
                        disabled={service || actionPending}
                        onClick={() => void handleMenuClick('start')}
                        sx={{ width: 36, height: 36 }}
                      >
                        <PlayArrowIcon fontSize="small" />
                      </IconButton>
                    </span>
                  </Tooltip>
                  <Tooltip
                    title={t('restart_schedule.restart')}
                    enterTouchDelay={0}
                  >
                    <span>
                      <IconButton
                        size="small"
                        aria-label={t('restart_schedule.restart')}
                        disabled={!service || actionPending}
                        onClick={() => void handleMenuClick('restart')}
                        sx={{ width: 36, height: 36 }}
                      >
                        <Box
                          component="span"
                          aria-hidden="true"
                          sx={{ fontSize: 26, lineHeight: 1 }}
                        >
                          ↻
                        </Box>
                      </IconButton>
                    </span>
                  </Tooltip>
                  <Tooltip title={t('common.stop')} enterTouchDelay={0}>
                    <span>
                      <IconButton
                        size="small"
                        aria-label={t('common.stop')}
                        disabled={!service || actionPending}
                        onClick={() => void handleMenuClick('stop')}
                        sx={{ width: 36, height: 36 }}
                      >
                        <StopCircleIcon fontSize="small" />
                      </IconButton>
                    </span>
                  </Tooltip>
                  {csrfToken && (
                    <Tooltip
                      title={t('restart_schedule.title')}
                      enterTouchDelay={0}
                    >
                      <IconButton
                        size="small"
                        aria-label={t('restart_schedule.title')}
                        aria-haspopup="dialog"
                        aria-expanded={scheduleOpen}
                        onClick={() => setScheduleOpen(true)}
                        sx={{ width: 36, height: 36 }}
                      >
                        <Box
                          component="span"
                          aria-hidden="true"
                          sx={{ fontSize: 21, lineHeight: 1 }}
                        >
                          ⏱
                        </Box>
                      </IconButton>
                    </Tooltip>
                  )}
                </>
              )}
            </Stack>
            <Button
              variant="contained"
              size="small"
              aria-label={t('common.save')}
              startIcon={<SaveIcon />}
              disabled={!needSave}
              color="error"
              onClick={onSave}
            >
              <Box component="span" className="panel-action-label">
                <Trans i18nKey="common.save" />
              </Box>
            </Button>
          </Stack>}
        </Box>
        {auth && arkLoaded === true && (
          <Alert
            severity="error"
            sx={{ mt: 2, whiteSpace: 'normal' }}
            action={
              <Button
                color="inherit"
                size="small"
                onClick={() => setArkOpen(true)}
              >
                {t('ark.title')}
              </Button>
            }
          >
            <AlertTitle>{t('ark.runtime_loaded_title')}</AlertTitle>
            {t('ark.runtime_loaded_hint')}
          </Alert>
        )}
      </Box>

      {compact && <Box hidden>{displayVersion}{menuButtons}</Box>}
      {canControlService && (
        <OutputLogDialog
          content={output}
          open={Boolean(output)}
          onClose={() => {
            setOutput('');
            if (needReload) {
              window.location.reload();
            }
          }}
        />
      )}
      {canControlService && csrfToken && dpiTerminalOpen && (
        <Suspense
          fallback={<LinearProgress aria-label={t('dpi_terminal.loading')} />}
        >
          <DpiTerminalDialog
            csrfToken={csrfToken}
            initialSiteTargets={siteCheckTargets}
            onClose={() => {
              setDpiTerminalOpen(false);
              setSiteCheckTargets(undefined);
            }}
          />
        </Suspense>
      )}
      {downloadShare && csrfToken && (
        <ArtifactShareDialog
          input={downloadShare}
          csrfToken={csrfToken}
          onClose={() => setDownloadShare(null)}
        />
      )}
      {scheduleOpen && (
        <RestartScheduleDialog
          csrfToken={csrfToken}
          onClose={() => setScheduleOpen(false)}
        />
      )}
      {requirementsOpen && (
        <RequirementsDialog
          onClose={() => setRequirementsOpen(false)}
          onOpenSmartDns={() => {
            setRequirementsOpen(false);
            void navigate({ to: '/smartdns' });
          }}
          onOpenArk={() => {
            setRequirementsOpen(false);
            setArkOpen(true);
          }}
        />
      )}
      {auth && arkOpen && <ArkDialog onClose={() => setArkOpen(false)} />}
      <Snackbar open={Boolean(exportError)} onClose={() => setExportError('')}>
        <Alert severity="error" onClose={() => setExportError('')}>{exportError}</Alert>
      </Snackbar>
      {auth && importOpen && (
        <ImportDialog
          onClose={() => setImportOpen(null)}
          measured={importOpen === true ? undefined : importOpen}
        />
      )}
      {auth && passwordOpen && (
        <PasswordDialog onClose={() => setPasswordOpen(false)} />
      )}
    </>
  );
};

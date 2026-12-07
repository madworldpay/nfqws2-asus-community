import { useId, useState, type ReactNode } from 'react';
import MenuIcon from '@mui/icons-material/Menu';
import {
  Alert,
  Backdrop,
  Box,
  CircularProgress,
  IconButton,
  Tooltip,
  useMediaQuery,
  Typography,
} from '@mui/material';
import { useBlocker, type AnyRouter } from '@tanstack/react-router';

import { ConfirmationDialog } from '@/components/ConfirmationDialog';
import { FilesTabs } from '@/components/FilesTabs';
import { Footer } from '@/components/Footer';
import { Header } from '@/components/Header';
import { LoginDialog } from '@/components/LoginDialog';
import { MainTabs } from '@/components/MainTabs';

import { useAppStore } from '@/store/useAppStore';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

export function App({
  children,
  showFilesTabs = true,
}: {
  children?: ReactNode;
  showFilesTabs?: boolean;
}) {
  const { auth, needSave } = useAppStore();
  const [rabbitSlot, setRabbitSlot] = useState<HTMLDivElement | null>(null);
  const [sidebarVersionSlot, setSidebarVersionSlot] = useState<HTMLDivElement | null>(null);
  const [sidebarHelpSlot, setSidebarHelpSlot] = useState<HTMLDivElement | null>(null);
  const [sidebarFooterSlot, setSidebarFooterSlot] = useState<HTMLDivElement | null>(null);
  const [dpiTerminalOpen, setDpiTerminalOpen] = useState(false);

  const { t, langcode } = useTranslation();
  const desktop = useMediaQuery('(min-width:1000px) and (min-height:601px)');
  const [sidebarOpen, setSidebarOpen] = useState(true);
  const sidebarVisible = desktop && sidebarOpen;
  const navigationId = useId();
  const sidebarLabel = langcode === 'ru'
    ? (sidebarOpen ? 'Свернуть меню' : 'Развернуть меню')
    : (sidebarOpen ? 'Collapse menu' : 'Expand menu');

  const { isPending, status, authUnavailable, isReady, csrfToken, authenticated, anonym } = useStatus();
  const nfqwsInstalled = isPending || status;
  const showDpiInSidebar = sidebarVisible && auth && isReady && csrfToken && (authenticated || anonym);

  const {
    proceed,
    reset,
    status: blockStatus,
  } = useBlocker<AnyRouter, true>({
    shouldBlockFn: () => needSave,
    enableBeforeUnload: () => needSave,
    withResolver: true,
  });

  return (
    <Box
      sx={{
        flex: 1,
        display: 'grid',
        minHeight: '100svh',
        gridTemplateAreas: desktop
          ? '"nav header" "nav files" "nav content" "nav footer"'
          : '"header" "nav" "files" "content" "footer"',
        gridTemplateColumns: desktop ? `${sidebarOpen ? 248 : 52}px minmax(0, 1fr)` : 'minmax(0, 1fr)',
        gridTemplateRows: desktop ? 'auto auto minmax(0, 1fr) auto' : 'auto auto auto minmax(0, 1fr) auto',
        '& > header': { gridArea: 'header', minWidth: 0 },
      }}
    >
      <Header
        rabbitSlot={sidebarVisible ? rabbitSlot : null}
        sidebarVersionSlot={sidebarVisible ? sidebarVersionSlot : null}
        sidebarHelpSlot={sidebarVisible ? sidebarHelpSlot : null}
        dpiTerminalOpen={dpiTerminalOpen}
        setDpiTerminalOpen={setDpiTerminalOpen}
      />
      <Box
        component="nav"
        aria-label={langcode === 'ru' ? 'Разделы панели' : 'Panel sections'}
        sx={{
          gridArea: 'nav', minWidth: 0,
          borderRight: desktop ? '1px solid' : 0,
          borderBottom: desktop ? 0 : '1px solid', borderColor: 'divider',
          ...(desktop && {
            position: 'sticky', top: 0, height: '100svh', overflowY: 'auto',
            display: 'flex', flexDirection: 'column', bgcolor: 'background.paper',
          }),
        }}
      >
        {desktop && (
          <Tooltip title={sidebarLabel} placement="right">
            <IconButton
              aria-label={sidebarLabel} aria-controls={navigationId} aria-expanded={sidebarOpen}
              onClick={() => setSidebarOpen(open => !open)}
              sx={{ alignSelf: 'flex-start', m: 0.75 }}
            >
              <MenuIcon />
            </IconButton>
          </Tooltip>
        )}
        {sidebarVisible && (
          <Box data-testid="sidebar-frank" sx={{
            position: 'relative', display: 'flex', justifyContent: 'center',
            '&:has(.rabbit-build-stage)': { pb: 1 },
            '&:has(.rabbit-build-stage)::before': {
              content: '""', position: 'absolute', insetInline: 0, bottom: 8,
              borderBottom: '1px solid', borderColor: 'divider',
            },
            '&:has(.rabbit-build-stage[data-state="off"])': { pb: 6.5 },
            '&:has(.rabbit-build-stage[data-state="off"])::before': { bottom: 52 },
          }}>
            <Box ref={setRabbitSlot} />
          </Box>
        )}
        {sidebarVisible && (
          <Box sx={{ px: 1, pb: 0.875 }}>
            <Box ref={setSidebarVersionSlot} sx={{ display: 'flex', justifyContent: 'center' }} />
            <Box ref={setSidebarHelpSlot} />
          </Box>
        )}
        <Box id={navigationId} hidden={desktop && !sidebarOpen}>
          <MainTabs
            inPanelNavigation
            vertical={desktop}
            dpiTerminalOpen={dpiTerminalOpen}
            onOpenDpiTerminal={showDpiInSidebar ? () => setDpiTerminalOpen(true) : undefined}
          />
        </Box>
        {sidebarVisible && (
          <Box ref={setSidebarFooterSlot} sx={{ mt: 'auto', p: 1, borderTop: '1px solid', borderColor: 'divider' }} />
        )}
      </Box>
      {showFilesTabs && nfqwsInstalled && auth ? (
        <Box sx={{ gridArea: 'files', minWidth: 0 }}><FilesTabs /></Box>
      ) : <Box sx={{ gridArea: 'files' }} />}
      <Box component="main" sx={{ gridArea: 'content', minWidth: 0, display: 'flex', position: 'relative' }}>
        {authUnavailable ? (
          <Alert severity="info" sx={{ m: 2 }}>
            {t('openwrt.auth_required')}
          </Alert>
        ) : auth === undefined || isPending || !nfqwsInstalled ? (
          <Backdrop open={true}>
            {nfqwsInstalled ? (
              <CircularProgress color="inherit" />
            ) : (
              <Typography variant="subtitle1" color="text.primary">
                {t('system.not_installed')}
              </Typography>
            )}
          </Backdrop>
        ) : auth ? (
          children
        ) : (
          <LoginDialog />
        )}
      </Box>

      <ConfirmationDialog
        title={t('confirmation.file_not_saved.title')}
        description={t('confirmation.file_not_saved.description')}
        open={blockStatus === 'blocked'}
        onClose={() => reset?.()}
        onSubmit={() => proceed?.()}
      />

      <Box sx={{ gridArea: 'footer', minWidth: 0 }}>
        <Footer sidebarSlot={sidebarVisible ? sidebarFooterSlot : null} />
      </Box>
    </Box>
  );
}

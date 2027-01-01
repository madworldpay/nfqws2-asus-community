import { useId, useState, type ReactNode } from 'react';
import CloseIcon from '@mui/icons-material/Close';
import MenuIcon from '@mui/icons-material/Menu';
import {
  Alert,
  Backdrop,
  Box,
  CircularProgress,
  Drawer,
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
  scrollContent = false,
  retainContentDuringRefresh = false,
  hasUnsavedChanges,
}: {
  children?: ReactNode;
  showFilesTabs?: boolean;
  scrollContent?: boolean;
  retainContentDuringRefresh?: boolean;
  hasUnsavedChanges?: () => boolean;
}) {
  const { auth, needSave } = useAppStore();
  const [rabbitSlot, setRabbitSlot] = useState<HTMLDivElement | null>(null);
  const [sidebarVersionSlot, setSidebarVersionSlot] = useState<HTMLDivElement | null>(null);
  const [sidebarHelpSlot, setSidebarHelpSlot] = useState<HTMLDivElement | null>(null);
  const [sidebarFooterSlot, setSidebarFooterSlot] = useState<HTMLDivElement | null>(null);

  const { t, langcode } = useTranslation();
  const desktop = useMediaQuery('(min-width:1000px) and (min-height:601px)');
  const compactScreen = useMediaQuery('(max-width:600px), (max-height:600px) and (pointer:coarse)');
  const phone = !desktop && compactScreen;
  const [sidebarOpen, setSidebarOpen] = useState(true);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
  const sidebarVisible = desktop && sidebarOpen;
  const closeMobileMenu = () => setMobileMenuOpen(false);
  const navigationId = useId();
  const navigationLabel = langcode === 'ru' ? 'Разделы панели' : 'Panel sections';
  const expandLabel = langcode === 'ru' ? 'Развернуть меню' : 'Expand menu';
  const collapseLabel = langcode === 'ru' ? 'Свернуть меню' : 'Collapse menu';
  const sidebarLabel = sidebarOpen ? collapseLabel : expandLabel;

  const { isPending, status, authUnavailable, authErrorCode, platform } = useStatus();
  const nfqwsInstalled = isPending || status;

  const {
    proceed,
    reset,
    status: blockStatus,
  } = useBlocker<AnyRouter, true>({
    shouldBlockFn: () => needSave || Boolean(hasUnsavedChanges?.()),
    enableBeforeUnload: () => needSave || Boolean(hasUnsavedChanges?.()),
    withResolver: true,
  });

  return (
    <Box
      sx={{
        flex: scrollContent ? '0 0 100svh' : 1,
        display: 'grid',
        minHeight: '100svh',
        maxHeight: scrollContent ? '100svh' : undefined,
        gridTemplateAreas: desktop
          ? '"nav header" "nav files" "nav content" "nav footer"'
          : phone
            ? '"header" "files" "content" "footer"'
            : '"header" "nav" "files" "content" "footer"',
        gridTemplateColumns: desktop ? `${sidebarOpen ? 248 : 52}px minmax(0, 1fr)` : 'minmax(0, 1fr)',
        gridTemplateRows: desktop || phone ? 'auto auto minmax(0, 1fr) auto' : 'auto auto auto minmax(0, 1fr) auto',
        '& > header': {
          gridArea: 'header', minWidth: 0, position: 'sticky', top: 0,
          alignSelf: 'start', zIndex: (theme) => theme.zIndex.appBar,
        },
      }}
    >
      <Header
        rabbitSlot={sidebarVisible ? rabbitSlot : null}
        sidebarVersionSlot={sidebarVisible || phone ? sidebarVersionSlot : null}
        sidebarHelpSlot={sidebarVisible || phone ? sidebarHelpSlot : null}
        compactMenu={phone ? (
          <IconButton
            aria-label={expandLabel}
            aria-controls={navigationId}
            aria-expanded={mobileMenuOpen}
            onClick={() => setMobileMenuOpen(true)}
          >
            <MenuIcon />
          </IconButton>
        ) : undefined}
        onCloseCompactMenu={closeMobileMenu}
      />
      {desktop ? <Box
        component="nav"
        aria-label={navigationLabel}
        sx={(theme) => ({
          gridArea: 'nav', minWidth: 0,
          borderRight: '1px solid', borderColor: 'divider',
          position: 'sticky', top: 0, height: '100svh', overflowY: 'auto',
          display: 'flex', flexDirection: 'column', bgcolor: 'background.paper',
          ...(sidebarOpen && theme.applyStyles('light', {
            borderRight: 0, paddingRight: '1px',
            backgroundColor: 'transparent',
            backgroundImage: [
              'radial-gradient(ellipse 96% 325px at 12% 115px, #94a7ba 0%, #a8bbce80 54%, transparent 93%)',
              'linear-gradient(90deg, #c2cfdd 0%, #cbd6e1b0 60%, transparent 100%)',
            ].join(', '),
          })),
        })}
      >
          <Tooltip title={sidebarLabel} placement="right">
            <IconButton
              aria-label={sidebarLabel} aria-controls={navigationId} aria-expanded={sidebarOpen}
              onClick={() => setSidebarOpen(open => !open)}
              sx={{ alignSelf: 'flex-start', m: 0.75 }}
            >
              <MenuIcon />
            </IconButton>
          </Tooltip>
        {sidebarVisible && (
          <Box data-testid="sidebar-frank" sx={(theme) => ({
            position: 'relative', display: 'flex', justifyContent: 'center',
            '--frank-space': '36px',
            '&:has(.rabbit-build-stage[data-state="off"])': { '--frank-space': '52px' },
            '&:has(.rabbit-build-stage)': { paddingBottom: 'var(--frank-space)' },
            '&:has(.rabbit-build-stage)::before': {
              content: '""', position: 'absolute', insetInline: 0, bottom: 'var(--frank-space)',
              borderBottom: '1px solid', borderColor: 'divider',
            },
            '&:has(.rabbit-build-stage[data-state="update"])::before': {
              height: '3px', borderBottom: 0, boxShadow: '0 1px 2px #28364838',
              backgroundImage: 'linear-gradient(180deg,#9caec0,#788fa6 55%,#5f778f)',
              ...theme.applyStyles('dark', {
                backgroundImage: 'linear-gradient(180deg,#647991,#44576a 55%,#304359)',
              }),
            },
          })}>
            <Box ref={setRabbitSlot} />
          </Box>
        )}
        {sidebarVisible && (
          <Box sx={{ px: 1, pb: 0.875 }}>
            <Box ref={setSidebarVersionSlot} sx={{ display: 'flex', justifyContent: 'center' }} />
            <Box ref={setSidebarHelpSlot} />
          </Box>
        )}
        <Box id={navigationId} hidden={!sidebarOpen}>
          <MainTabs
            inPanelNavigation
            vertical
          />
        </Box>
        {sidebarVisible && (
          <Box ref={setSidebarFooterSlot} sx={{ mt: 'auto', p: 1, borderTop: '1px solid', borderColor: 'divider' }} />
        )}
      </Box> : phone ? (
        <Drawer
          anchor="left"
          open={mobileMenuOpen}
          onClose={closeMobileMenu}
          ModalProps={{ keepMounted: true }}
          slotProps={{ paper: { sx: { width: 'min(320px, 85vw)' } } }}
        >
          <Box
            component="nav"
            id={navigationId}
            aria-label={navigationLabel}
            sx={{ display: 'flex', flexDirection: 'column', flex: 1 }}
          >
            <Box sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', px: 1.5, py: 0.5 }}>
              <Box ref={setSidebarVersionSlot} />
              <IconButton aria-label={collapseLabel} onClick={closeMobileMenu}>
                <CloseIcon />
              </IconButton>
            </Box>
            <MainTabs
              inPanelNavigation
              vertical
              onNavigate={closeMobileMenu}
            />
            <Box ref={setSidebarHelpSlot} sx={{ px: 1, py: 0.75 }} />
            <Box ref={setSidebarFooterSlot} sx={{ mt: 'auto', p: 1, borderTop: '1px solid', borderColor: 'divider' }} />
          </Box>
        </Drawer>
      ) : (
        <Box
          component="nav"
          aria-label={navigationLabel}
          sx={{ gridArea: 'nav', minWidth: 0, borderBottom: '1px solid', borderColor: 'divider' }}
        >
          <MainTabs inPanelNavigation />
        </Box>
      )}
      {showFilesTabs && nfqwsInstalled && auth ? (
        <Box sx={{ gridArea: 'files', minWidth: 0 }}><FilesTabs /></Box>
      ) : <Box sx={{ gridArea: 'files' }} />}
      <Box
        component="main"
        sx={{
          gridArea: 'content', minWidth: 0, minHeight: 0, display: 'flex', position: 'relative',
          overflowY: scrollContent ? 'auto' : undefined,
        }}
      >
        {authUnavailable ? (
          <Alert severity="info" sx={{ m: 2 }}>
            {t(authErrorCode === 'platform_profile_unavailable'
              ? 'diagnosis.platform_profile_unavailable'
              : platform === 'openwrt'
              ? 'openwrt.auth_required'
              : platform === 'keenetic-entware' ? 'auth.entware_unavailable' : 'auth.unavailable')}
            {authErrorCode && <code> {authErrorCode}</code>}
          </Alert>
        ) : auth === false ? (
          // A status refetch after a 401 is pending until the next response.
          // Keep the form mounted so it does not discard the user's input.
          <LoginDialog />
        ) : auth === undefined || (!retainContentDuringRefresh && (isPending || !nfqwsInstalled)) ? (
          <Backdrop open={true}>
            {nfqwsInstalled ? (
              <CircularProgress color="inherit" />
            ) : (
              <Typography variant="subtitle1" color="text.primary">
                {t('system.not_installed')}
              </Typography>
            )}
          </Backdrop>
        ) : (
          children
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
        <Footer sidebarSlot={sidebarVisible || phone ? sidebarFooterSlot : null} />
      </Box>
    </Box>
  );
}

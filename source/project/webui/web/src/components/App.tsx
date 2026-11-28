import { useState, type ReactNode } from 'react';
import {
  Alert,
  Backdrop,
  Box,
  CircularProgress,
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

  const { t } = useTranslation();

  const { isPending, status, authUnavailable } = useStatus();
  const nfqwsInstalled = isPending || status;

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
    <>
      <Box
        sx={{
          display: 'grid',
          gridTemplateAreas: '"header rabbit" "tabs rabbit" "rail rail" "files files"',
          gridTemplateColumns: 'minmax(0, 1fr) auto',
          gridTemplateRows: '1fr auto 2px auto',
          '& > header': { gridArea: 'header', minWidth: 0 },
          '&:has(.rabbit-build-stage)': {
            gridTemplateAreas: '"header rabbit" "tabs rabbit" "rail rail" "files ."',
            gridTemplateColumns: 'minmax(0, max-content) minmax(112px, 1fr)',
            // Let the navigation tabs determine where the rabbit's column starts.
            '& > header': { contain: 'inline-size' },
            '& > .panel-no-file-tabs': { minHeight: '8px' },
          },
          '&:has(.rabbit-build-stage[data-state="off"]) > .panel-no-file-tabs': {
            minHeight: '48px',
          },
        }}
      >
        <Header rabbitSlot={rabbitSlot} />
        <Box sx={{ gridArea: 'tabs', minWidth: 0 }}>
          <MainTabs inPanelNavigation />
        </Box>
        <Box
          ref={setRabbitSlot}
          sx={{ gridArea: 'rabbit', alignSelf: 'end', justifySelf: 'center' }}
        />
        <Box sx={{ gridArea: 'rail', bgcolor: 'divider' }} />
        {showFilesTabs && nfqwsInstalled && auth ? (
          <Box sx={{ gridArea: 'files', minWidth: 0, contain: 'inline-size' }}>
            <FilesTabs />
          </Box>
        ) : (
          <Box className="panel-no-file-tabs" sx={{ gridArea: 'files' }} />
        )}
      </Box>

      <Box flex={1} sx={{ display: 'flex', position: 'relative' }}>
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

      <Footer />
    </>
  );
}

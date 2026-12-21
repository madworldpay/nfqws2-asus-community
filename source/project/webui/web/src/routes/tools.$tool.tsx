import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { Alert, LinearProgress } from '@mui/material';
import { createFileRoute, useNavigate } from '@tanstack/react-router';

import { App } from '@/components/App';
import { ArkDialog } from '@/components/ArkDialog';
import { EmbeddedTool } from '@/components/EmbeddedTool';
import { RequirementsDialog } from '@/components/RequirementsDialog';
import { StrategyAutomationPanel } from '@/components/StrategyAutomationPanel';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

import {
  clearSiteCheckTargets,
  readSiteCheckTargets,
} from '@/utils/siteCheckHandoff';

const DpiTerminalDialog = lazy(() =>
  import('@/components/DpiTerminalDialog').then((module) => ({
    default: module.DpiTerminalDialog,
  })),
);

export const Route = createFileRoute('/tools/$tool')({ component: ToolsPage });

function DpiPage({
  csrfToken,
  onClose,
}: {
  csrfToken: string;
  onClose: VoidFunction;
}) {
  const { t } = useTranslation();
  const [targets] = useState(readSiteCheckTargets);
  useEffect(clearSiteCheckTargets, []);
  return (
    <Suspense
      fallback={<LinearProgress aria-label={t('dpi_terminal.loading')} />}
    >
      <DpiTerminalDialog
        embedded
        csrfToken={csrfToken}
        initialSiteTargets={targets}
        onClose={onClose}
      />
    </Suspense>
  );
}

function ToolsPage() {
  const { tool } = Route.useParams();
  const navigate = useNavigate();
  const { platform, strategyPicker, strategyAutomation, isReady, csrfToken } =
    useStatus();
  const { t } = useTranslation();
  const frameRef = useRef<HTMLIFrameElement>(null);
  const openTool = (next: string) =>
    void navigate({ to: '/tools/$tool', params: { tool: next } });
  const close = () => void navigate({ to: '/' });
  const unsavedDevices = () => {
    const child = frameRef.current?.contentWindow as
      | (Window & { nfqwsPanelUnsavedChanges?: () => boolean })
      | null;
    return child?.nfqwsPanelUnsavedChanges?.() ?? false;
  };
  let content;
  if (isReady) {
    if (tool === 'devices' && platform !== 'keenetic-entware') {
      content = (
        <EmbeddedTool
          key={tool}
          tool={tool}
          title={t('tabs.devices_beta')}
          frameRef={frameRef}
        />
      );
    } else if (tool === 'strategy-picker' && strategyPicker) {
      content = (
        <EmbeddedTool
          key={tool}
          tool={tool}
          title={t('tabs.strategy_picker_beta')}
          frameRef={frameRef}
        />
      );
    } else if (tool === 'orchestrator' && strategyPicker) {
      content = (
        <EmbeddedTool
          key={tool}
          tool={tool}
          title={t('tabs.orchestrator_beta')}
          frameRef={frameRef}
        />
      );
    } else if (tool === 'automation' && strategyAutomation && csrfToken) {
      content = <StrategyAutomationPanel csrfToken={csrfToken} />;
    } else if (tool === 'dpi-detector' && csrfToken) {
      content = <DpiPage csrfToken={csrfToken} onClose={close} />;
    } else if (tool === 'requirements') {
      content = (
        <RequirementsDialog
          embedded
          onClose={close}
          onOpenSmartDns={() => void navigate({ to: '/smartdns' })}
          onOpenArk={
            platform !== 'keenetic-entware' ? () => openTool('ark') : undefined
          }
        />
      );
    } else if (tool === 'ark' && platform !== 'keenetic-entware') {
      content = <ArkDialog embedded onClose={close} />;
    } else {
      content = (
        <Alert severity="info" sx={{ m: 2 }}>
          {t('tabs.tool_unavailable')}
        </Alert>
      );
    }
  }
  return (
    <App
      showFilesTabs={false}
      hasUnsavedChanges={tool === 'devices' ? unsavedDevices : undefined}
    >
      {content}
    </App>
  );
}

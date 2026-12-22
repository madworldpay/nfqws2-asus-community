import { lazy, Suspense, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Alert, LinearProgress } from '@mui/material';
import { createFileRoute, useNavigate } from '@tanstack/react-router';

import { App } from '@/components/App';
import { ArkDialog } from '@/components/ArkDialog';
import { EmbeddedTool, type EmbeddedToolName } from '@/components/EmbeddedTool';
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
  const { platform, strategyPicker, strategyAutomation, isReady, csrfToken, authUnavailable } =
    useStatus();
  const { t } = useTranslation();
  const frameRef = useRef<HTMLIFrameElement>(null);
  const [retainedTool, setRetainedTool] = useState<EmbeddedToolName | null>(null);
  const openTool = (next: string) =>
    void navigate({ to: '/tools/$tool', params: { tool: next } });
  const close = () => void navigate({ to: '/' });
  const unsavedDevices = () => {
    const child = frameRef.current?.contentWindow as
      | (Window & { nfqwsPanelUnsavedChanges?: () => boolean })
      | null;
    return child?.nfqwsPanelUnsavedChanges?.() ?? false;
  };
  let readyTool: EmbeddedToolName | null = null;
  if (isReady) {
    if (tool === 'devices' && platform !== 'keenetic-entware') readyTool = 'devices';
    if ((tool === 'strategy-picker' || tool === 'orchestrator') && strategyPicker) readyTool = tool;
  }
  useLayoutEffect(() => {
    if (isReady || authUnavailable) setRetainedTool(readyTool);
  }, [isReady, readyTool, authUnavailable]);

  // A core restart during a strategy search can briefly interrupt the
  // dashboard status poll. Keep the current frame and its browser lease
  // alive until the user actually navigates away or loses authentication.
  const visibleTool = isReady
    ? readyTool
    : !authUnavailable && retainedTool === tool
      ? retainedTool
      : null;
  let content;
  if (visibleTool) {
    const title = visibleTool === 'devices'
      ? t('tabs.devices_beta')
      : visibleTool === 'strategy-picker'
        ? t('tabs.strategy_picker_beta')
        : t('tabs.orchestrator_beta');
    content = <EmbeddedTool key={visibleTool} tool={visibleTool} title={title} frameRef={frameRef} />;
  } else if (isReady) {
    if (tool === 'automation' && strategyAutomation && csrfToken) {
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
      retainContentDuringRefresh={visibleTool !== null}
      hasUnsavedChanges={tool === 'devices' ? unsavedDevices : undefined}
    >
      {content}
    </App>
  );
}

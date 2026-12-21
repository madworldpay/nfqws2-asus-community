import { useLayoutEffect, type RefObject } from 'react';
import { Box, useColorScheme } from '@mui/material';

import { panelApi, panelBase } from '@/api/panelPaths.js';

const sources = {
  devices:
    panelBase + 'device-profiles-lab/device-profiles-lab.html?embedded=1',
  'strategy-picker': panelApi + '?strategy-picker=1&embedded=1',
  orchestrator: panelApi + '?orchestrator=1&embedded=1',
};

export type EmbeddedToolName = keyof typeof sources;

export function EmbeddedTool({
  tool,
  title,
  frameRef,
}: {
  tool: EmbeddedToolName;
  title: string;
  frameRef: RefObject<HTMLIFrameElement | null>;
}) {
  const { mode, systemMode } = useColorScheme();
  const theme =
    (mode === 'system' ? systemMode : mode) === 'light' ? 'light' : 'dark';
  const applyTheme = (frame: HTMLIFrameElement | null) => {
    const root = frame?.contentDocument?.documentElement;
    if (!root) return;
    root.dataset.panelEmbedded = 'true';
    root.dataset.theme = theme;
  };
  useLayoutEffect(() => applyTheme(frameRef.current), [frameRef, theme]);
  useLayoutEffect(() => {
    const frame = frameRef.current;
    return () => {
      // Closing the picker must release its browser lease on SPA navigation too.
      frame?.contentWindow?.dispatchEvent(new Event('nfqws-panel-leave'));
    };
  }, [frameRef]);
  return (
    <Box
      sx={{
        flex: 1,
        position: 'relative',
        minWidth: 0,
        minHeight: 'min(440px, 65svh)',
      }}
    >
      <Box
        component="iframe"
        ref={frameRef}
        src={sources[tool]}
        title={title}
        onLoad={(event) => applyTheme(event.currentTarget)}
        sx={{
          display: 'block',
          position: 'absolute',
          inset: 0,
          width: '100%',
          height: '100%',
          border: 0,
        }}
      />
    </Box>
  );
}

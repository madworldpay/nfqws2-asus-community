import ArticleOutlinedIcon from '@mui/icons-material/ArticleOutlined';
import DescriptionOutlinedIcon from '@mui/icons-material/DescriptionOutlined';
import DevicesOtherOutlinedIcon from '@mui/icons-material/DevicesOtherOutlined';
import DisplaySettingsIcon from '@mui/icons-material/DisplaySettings';
import DnsOutlinedIcon from '@mui/icons-material/DnsOutlined';
import ShieldOutlinedIcon from '@mui/icons-material/ShieldOutlined';
import TerminalIcon from '@mui/icons-material/Terminal';
import TuneOutlinedIcon from '@mui/icons-material/TuneOutlined';
import { Box, Tab, Tabs } from '@mui/material';
import { useQuery } from '@tanstack/react-query';
import { useLocation, useNavigate, useParams } from '@tanstack/react-router';

import { panelApi } from '@/api/panelPaths.js';
import {
  smartDnsConfigQuery,
  smartDnsConnectionState,
} from '@/api/smartDnsConfigClient';

import { mainTabsValues, type MainTabsValues } from '@/types/types';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

const deviceProfilesHref = '/device-profiles-lab/device-profiles-lab.html';

const strategyPickerHref = panelApi + '?strategy-picker=1';
const orchestratorHref = panelApi + '?orchestrator=1';
const dpiTerminalValue = 'dpi-terminal';

export const MainTabs = ({
  inPanelNavigation = false,
  vertical = false,
  dpiTerminalOpen = false,
  onOpenDpiTerminal,
  onNavigate,
}: {
  inPanelNavigation?: boolean;
  vertical?: boolean;
  dpiTerminalOpen?: boolean;
  onOpenDpiTerminal?: VoidFunction;
  onNavigate?: VoidFunction;
} = {}) => {
  const navigate = useNavigate();
  const { pathname } = useLocation();

  const { t } = useTranslation();
  const { platform, strategyPicker, isPending, csrfToken } = useStatus();

  const { tab } = useParams({ strict: false }) as {
    tab?: MainTabsValues;
  };

  const currentTab = /^\/smartdns\/?$/.test(pathname)
    ? 'smartdns'
    : /^\/ip-health\/?$/.test(pathname)
      ? 'ip-health'
      : !tab
        ? 'settings'
        : mainTabsValues.includes(tab)
          ? tab
          : false;

  const dns = useQuery({
    ...smartDnsConfigQuery(csrfToken ?? ''),
    enabled: !!csrfToken,
    refetchInterval: currentTab === 'smartdns' ? false : 30_000,
  });
  const dnsState = smartDnsConnectionState(dns.isError ? undefined : dns.data);

  return (
    <>
      <Box
        sx={{
          display: 'flex',
          alignItems: 'stretch',
          borderBottom: inPanelNavigation ? 0 : '1px solid',
          borderColor: 'divider',
        }}
      >
        <Tabs
          key={vertical ? 'vertical' : 'horizontal'}
          value={currentTab}
          onChange={(_, value) => {
            if ([deviceProfilesHref, strategyPickerHref, dpiTerminalValue].includes(value))
              return;
            onNavigate?.();
            void navigate({ to: value === 'settings' ? '/' : `/${value}` });
          }}
          orientation={vertical ? 'vertical' : 'horizontal'}
          variant={vertical ? 'standard' : 'scrollable'}
          scrollButtons={vertical ? false : 'auto'}
          sx={{
            minHeight: 50,
            flex: 1,
            minWidth: 0,
            ...(vertical && {
              px: 1,
              '& .MuiTabs-list': { gap: 0.5 },
              '& .MuiTab-root': {
                display: 'flex', justifyContent: 'flex-start', width: '100%', maxWidth: 'none',
                textAlign: 'start', borderRadius: 2, px: 1.5, minHeight: 44,
              },
              '& .MuiTab-root.Mui-selected': { bgcolor: 'primary.main', color: 'primary.contrastText' },
              '& .MuiTabs-indicator': { display: 'none' },
            }),
          }}
        >
          <Tab
            key="settings"
            value="settings"
            onClick={currentTab === 'settings' ? onNavigate : undefined}
            icon={<DisplaySettingsIcon fontSize="small" />}
            iconPosition="start"
            label={t('tabs.settings')}
            sx={{
              minHeight: '50px',
              fontSize: 14,
              transition: 'color 0.1s ease-in-out',
              '&.Mui-selected': {
                color: 'text.primary',
              },
              '&:hover': {
                color: 'text.primary',
              },
            }}
          />

          <Tab
            key="lists"
            value="lists"
            onClick={currentTab === 'lists' ? onNavigate : undefined}
            icon={<DescriptionOutlinedIcon fontSize="small" />}
            iconPosition="start"
            label={t('tabs.lists')}
            sx={{
              minHeight: '50px',
              fontSize: 14,
              transition: 'color 0.1s ease-in-out',
              '&.Mui-selected': {
                color: 'text.primary',
              },
              '&:hover': {
                color: 'text.primary',
              },
            }}
          />

          <Tab
            value="smartdns"
            onClick={currentTab === 'smartdns' ? onNavigate : undefined}
            icon={
              <DnsOutlinedIcon
                fontSize="small"
                color={
                  ['on', 'running', 'external'].includes(dnsState)
                    ? 'success'
                    : 'inherit'
                }
              />
            }
            iconPosition="start"
            label={`SmartDNS · ${t(`smartdns.connection_state.${dnsState}`)}`}
            sx={{ minHeight: 50, fontSize: 14 }}
          />

          {onOpenDpiTerminal && (
            <Tab
              value={dpiTerminalValue}
              icon={<TerminalIcon fontSize="small" />}
              iconPosition="start"
              label={t('dpi_terminal.title')}
              aria-haspopup="dialog"
              aria-expanded={dpiTerminalOpen}
              onClick={onOpenDpiTerminal}
              sx={{ minHeight: 50, fontSize: 14 }}
            />
          )}

          {platform !== 'keenetic-entware' && (
            <Tab
              component="a"
              href={deviceProfilesHref}
              value={deviceProfilesHref}
              onClick={onNavigate}
              icon={<DevicesOtherOutlinedIcon fontSize="small" />}
              iconPosition="start"
              label={t('tabs.devices_beta')}
              sx={{ minHeight: 50, fontSize: 14 }}
            />
          )}

          {platform === 'asus-entware' && !isPending && (
            <Tab
              value="ip-health"
              onClick={currentTab === 'ip-health' ? onNavigate : undefined}
              icon={<ShieldOutlinedIcon fontSize="small" />}
              iconPosition="start"
              label={t('tabs.ip_health')}
              sx={{ minHeight: 50, fontSize: 14 }}
            />
          )}

          <Tab
            key="logs"
            value="logs"
            onClick={currentTab === 'logs' ? onNavigate : undefined}
            icon={<ArticleOutlinedIcon fontSize="small" />}
            iconPosition="start"
            label={t('tabs.logs')}
            sx={{
              minHeight: '50px',
              fontSize: 14,
              transition: 'color 0.1s ease-in-out',
              '&.Mui-selected': {
                color: 'text.primary',
              },
              '&:hover': {
                color: 'text.primary',
              },
            }}
          />

          {strategyPicker && (
            <Tab
              component="a"
              href={strategyPickerHref}
              value={strategyPickerHref}
              onClick={onNavigate}
              icon={<TuneOutlinedIcon fontSize="small" />}
              iconPosition="start"
              label={t('tabs.strategy_picker_beta')}
              sx={{ minHeight: 50, fontSize: 14 }}
            />
          )}
          {strategyPicker && (
            <Tab
              component="a"
              href={orchestratorHref}
              value={orchestratorHref}
              onClick={onNavigate}
              icon={<TuneOutlinedIcon fontSize="small" />}
              iconPosition="start"
              label={t('tabs.orchestrator_beta')}
              sx={{ minHeight: 50, fontSize: 14 }}
            />
          )}
        </Tabs>
      </Box>
    </>
  );
};

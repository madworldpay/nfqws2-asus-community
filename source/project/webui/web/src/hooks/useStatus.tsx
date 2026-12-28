import { useMemo } from 'react';
import { useConfig } from '@/config/useConfig';
import { useQuery } from '@tanstack/react-query';

import { API } from '@/api/client';
import type { StatusResponse } from '@/api/schema';

import { authPlatform, authFailureCode } from '@/utils/authError';
import { parsePackageVersion, type Version } from '@/utils/packageVersion';

export const useVersionCheck = (url: string, enabled = true) => {
  return useQuery({
    queryKey: ['version', url],
    enabled,
    queryFn: async () => {
      const res = await fetch(url);
      if (!res.ok) {
        return { tag_name: 'v0.0.0', html_url: '' };
      }
      return res.json();
    },
    select: (data: { tag_name?: string; html_url?: string }) => {
      return {
        url: data.html_url,
        version: parsePackageVersion(data.tag_name).version,
      };
    },
  });
};

type UseStatusResult = {
  platform: NonNullable<StatusResponse['platform']>;
  strategyPicker: boolean;
  strategyAutomation: boolean;
  authUnavailable?: boolean;
  authErrorCode?: 'auth_unconfigured' | 'platform_profile_unavailable';
  status: boolean;
  nfqws2: boolean;
  service: boolean;
  arkLoaded?: boolean | null;
  strategyTitle?: string;
  strategyRef?: StatusResponse['strategy_ref'];
  version?: Version;
  packageVersion?: string;
  buildNumber?: string;
  anonym: boolean;
  authenticated: boolean;
  csrfToken?: string;
  username?: string;
  webVersion?: Version;
  latest?: Version;
  webLatest?: Version;
  url?: string;
  webUrl?: string;
  isPending: boolean;
  isReady: boolean;
};

export const useStatus = (): UseStatusResult => {
  const { data: status, isPending, isError, error } = API.status();

  const { updateUrl, webUpdateUrl } = useConfig(status?.nfqws2 ?? false);

  const { data: latest } = useVersionCheck(
    updateUrl,
    false, // ASUS packages have no public update feed yet.
  );

  const { data: latestWeb } = useVersionCheck(webUpdateUrl, false);

  return useMemo(() => {
    if (!isError && !isPending && status?.status === 0) {
      const current = parsePackageVersion(status.version);
      const currentWeb = parsePackageVersion(process.env.APP_VERSION).version;

      return {
        platform:
          status.platform === 'openwrt' || status.platform === 'keenetic-entware'
            ? status.platform
            : 'asus-entware',
        strategyPicker: status.strategy_picker === true,
        strategyAutomation: status.strategy_automation === true,
        status: true,
        nfqws2: status.nfqws2,
        service: status.service,
        strategyTitle: typeof status.strategy_title === 'string'
          ? status.strategy_title.trim() || undefined
          : undefined,
        strategyRef: typeof status.strategy_ref?.id === 'string' &&
          ((status.strategy_ref.source === 'library' && /^[a-f0-9]{24}$/.test(status.strategy_ref.id)) ||
            (status.strategy_ref.source === 'package' && /^[a-z0-9][a-z0-9-]{0,63}$/.test(status.strategy_ref.id)))
          ? status.strategy_ref
          : undefined,
        arkLoaded:
          typeof status.ark_loaded === 'boolean' ? status.ark_loaded : null,
        ...current,
        anonym: status.anonym,
        authenticated: status.authenticated ?? !status.anonym,
        csrfToken: status.csrf_token,
        username: status.username,
        webVersion: currentWeb,
        latest: latest?.version,
        webLatest: latestWeb?.version,
        url: latest?.url,
        webUrl: latestWeb?.url,
        isPending,
        isReady: true,
      };
    }

    return {
      platform: authPlatform(error),
      strategyPicker: false,
      strategyAutomation: false,
      authUnavailable: isError && !!authFailureCode(error),
      authErrorCode: isError ? authFailureCode(error) : undefined,
      status: isError || isPending,
      nfqws2: true,
      service: false,
      anonym: true,
      authenticated: false,
      isPending,
      isReady: false,
    };
  }, [error, isError, isPending, latest, latestWeb, status]);
};

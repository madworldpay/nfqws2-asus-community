import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type ReactNode,
} from 'react';
import { Chip, Stack, Tooltip, useMediaQuery } from '@mui/material';
import type { SxProps } from '@mui/system/styleFunctionSx';
import { useQuery } from '@tanstack/react-query';
import { createPortal } from 'react-dom';

import { API } from '@/api/client';
import { getKeeneticPanelUpdate } from '@/api/packageUpdateNotes';
import {
  packageUpdateBadges,
  type PackageOperation,
} from '@/api/packageUpdates';

import { LoginDialog } from '@/components/LoginDialog';
import { PackageUpdateDialog } from '@/components/PackageUpdateDialog';
import {
  RabbitBuildBadge,
  type RabbitBuildState,
} from '@/components/RabbitBuildBadge';

import { useAppStore } from '@/store/useAppStore';

import { usePackageRollback } from '@/hooks/usePackageRollback';
import { usePackageUpdates } from '@/hooks/usePackageUpdates';
import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

import { formatPackageVersion } from '@/utils/packageVersion';

const UPDATE_RESULT = 'nfqws-update-result-v1';
const UPDATE_RESULT_TTL_MS = 5 * 60_000;
type UpdateResult = {
  id: string;
  revision: string;
  version: string;
  username: string;
  expires: number;
};

function forgetUpdateResult() {
  try {
    sessionStorage.removeItem(UPDATE_RESULT);
  } catch {
    // The panel remains usable when session storage is disabled.
  }
}

export const CurrentVersion = ({
  sx,
  rabbitSlot,
  badgeSlot,
}: {
  sx?: SxProps;
  rabbitSlot?: HTMLDivElement | null;
  badgeSlot?: HTMLDivElement | null;
}) => {
  const {
    platform,
    packageVersion,
    buildNumber,
    webVersion,
    csrfToken,
    username,
    anonym,
    authenticated,
    service,
    isReady,
  } = useStatus();
  const { t } = useTranslation();
  const [open, setOpen] = useState(false);
  const [updateResult, setUpdateResult] = useState(() => {
    try {
      return sessionStorage.getItem(UPDATE_RESULT);
    } catch {
      return null;
    }
  });
  const { auth } = useAppStore();
  const { refetch: refreshStatus } = API.status(auth !== false);
  const compact = useMediaQuery('(max-width: 599.95px), (max-height: 600px)');
  const [refreshingSession, setRefreshingSession] = useState(false);
  const [sessionError, setSessionError] = useState<string>();
  const [loginOpen, setLoginOpen] = useState(false);
  const [intent, setIntent] = useState<{
    id: number;
    token: string;
    check: boolean;
  }>();
  const request = useRef(0);
  const started = useRef(0);
  const waitingForLogin = useRef(false);
  const keenetic = platform === 'keenetic-entware';
  const arch =
    typeof document === 'undefined'
      ? ''
      : (document.documentElement.dataset.entwareArch ?? '');
  const keeneticUpdate = useQuery({
    queryKey: ['keenetic-panel-release', packageVersion, arch],
    queryFn: ({ signal }) =>
      getKeeneticPanelUpdate(packageVersion ?? '', arch, signal),
    enabled: keenetic && isReady && !!packageVersion && !!arch,
    staleTime: (query) => (query.state.data === null ? 30_000 : 3_600_000),
    refetchOnWindowFocus: (query) => !query.state.data,
    refetchOnReconnect: (query) => !query.state.data,
    retry: false,
  });
  const rememberUpdateResult = useCallback(
    (operation: PackageOperation) => {
      if (
        !open ||
        auth !== true ||
        !authenticated ||
        anonym ||
        platform !== 'asus-entware' ||
        !username ||
        operation.installed_version !== operation.package_version
      )
        return;
      try {
        sessionStorage.setItem(
          UPDATE_RESULT,
          JSON.stringify({
            id: operation.id,
            revision: operation.revision,
            version: operation.installed_version,
            username,
            expires: Date.now() + UPDATE_RESULT_TTL_MS,
          }),
        );
      } catch {
        // Reload still applies the installed panel files.
      }
    },
    [anonym, auth, authenticated, open, platform, username],
  );
  const updates = usePackageUpdates(
    csrfToken,
    keenetic ? authenticated : anonym || authenticated,
    open,
    refreshingSession || !!intent,
    rememberUpdateResult,
  );
  const rollback = usePackageRollback(
    csrfToken,
    open && authenticated && !anonym && platform === 'asus-entware',
  );
  const overview = updates.data;
  useEffect(() => {
    if (!updateResult || (!isReady && auth !== false)) return;
    const discard = () => {
      forgetUpdateResult();
      setUpdateResult(null);
    };
    try {
      const receipt: Partial<UpdateResult> | null =
        updateResult.length <= 512 ? JSON.parse(updateResult) : null;
      const now = Date.now();
      if (
        auth !== true ||
        !authenticated ||
        anonym ||
        platform !== 'asus-entware' ||
        !username ||
        receipt?.username !== username ||
        receipt?.version !== packageVersion ||
        typeof receipt.expires !== 'number' ||
        receipt.expires <= now ||
        receipt.expires > now + UPDATE_RESULT_TTL_MS
      ) {
        discard();
        return;
      }
      if (!overview) return;
      discard();
      const operation = overview.operation;
      // The authenticated status above already matched the installed version.
      // A busy release check can omit its version while the receipt is valid.
      const channelVersion = overview.check.installed_version;
      if (
        operation?.state === 'succeeded' &&
        operation.id === receipt.id &&
        operation.revision === receipt.revision &&
        operation.installed_version === receipt.version &&
        (channelVersion === null || channelVersion === receipt.version)
      )
        setOpen(true);
    } catch {
      discard();
    }
  }, [
    anonym,
    auth,
    authenticated,
    isReady,
    overview,
    packageVersion,
    platform,
    updateResult,
    username,
  ]);
  const { recoverSession, refresh } = updates;
  const close = () => {
    forgetUpdateResult();
    setUpdateResult(null);
    request.current++;
    waitingForLogin.current = false;
    setIntent(undefined);
    setRefreshingSession(false);
    setLoginOpen(false);
    setOpen(false);
  };
  const confirmServiceOff = useCallback(async () => {
    const fresh = await refreshStatus();
    return (
      fresh.isSuccess &&
      fresh.data?.status === 0 &&
      fresh.data.service === false &&
      useAppStore.getState().auth === true
    );
  }, [refreshStatus]);
  useEffect(
    () => () => {
      request.current++;
    },
    [],
  );
  useEffect(() => {
    if (auth === false && open) {
      setLoginOpen(false);
      waitingForLogin.current = true;
    }
  }, [auth, open]);
  const refreshSession = useCallback(
    async (check = false) => {
      const id = ++request.current;
      setRefreshingSession(true);
      try {
        const fresh = await refreshStatus();
        if (request.current !== id) return;
        if (
          !fresh.isSuccess ||
          useAppStore.getState().auth === false ||
          !fresh.data ||
          fresh.data.status !== 0
        ) {
          waitingForLogin.current = useAppStore.getState().auth === false;
          setSessionError(
            waitingForLogin.current ? 'auth_required' : 'request_failed',
          );
          return;
        }
        if (
          !(fresh.data.authenticated ?? !fresh.data.anonym) &&
          !fresh.data.anonym
        ) {
          setSessionError('auth_required');
          setLoginOpen(true);
          return;
        }
        if (!fresh.data.csrf_token) {
          setSessionError('request_failed');
          return;
        }
        setLoginOpen(false);
        setSessionError(undefined);
        setIntent({ id, token: fresh.data.csrf_token, check });
      } catch {
        if (request.current === id) setSessionError('request_failed');
      } finally {
        if (request.current === id) setRefreshingSession(false);
      }
    },
    [refreshStatus],
  );
  useEffect(() => {
    if (waitingForLogin.current && auth === true) {
      waitingForLogin.current = false;
      // Login first updates the shared auth flag. Read status again rather
      // than accepting the cached pre-login token during that transition.
      void refreshSession();
    }
  }, [auth, refreshSession]);
  useEffect(() => {
    if (!intent || intent.token !== csrfToken || started.current === intent.id)
      return;
    started.current = intent.id;
    // Wait for the refreshed nonce to reach this hook. Recovery only reads;
    // preparing and applying always require another explicit button click.
    void (async () => {
      await recoverSession();
      if (request.current === intent.id && intent.check) await refresh(true);
      if (request.current === intent.id) setIntent(undefined);
    })();
  }, [intent, csrfToken, recoverSession, refresh]);
  const web = webVersion?.join('.') ?? '0.0.0';
  const badges = packageUpdateBadges(
    updates.data?.check,
    packageVersion,
    web,
    buildNumber,
  );
  const availableUpdate = keenetic
    ? !!keeneticUpdate.data || updates.data?.check.state === 'available'
    : badges.core || badges.web || badges.build;
  const rabbitState: RabbitBuildState =
    !isReady || typeof service !== 'boolean'
      ? 'unknown'
      : !service
        ? 'off'
        : availableUpdate
          ? 'update'
          : 'idle';
  const badge = (label: ReactNode, available: boolean) =>
    keenetic &&
    (!authenticated ||
      (keeneticUpdate.data && updates.data?.check.state !== 'available')) ? (
      keeneticUpdate.data ? (
        <Chip
          component="a"
          href={keeneticUpdate.data}
          target="_blank"
          rel="noopener noreferrer"
          clickable
          label={label}
          size="small"
          variant="outlined"
          color="warning"
          title={t('package_update.badge_available')}
        />
      ) : (
        <Chip label={label} size="small" variant="outlined" />
      )
    ) : (
      <Tooltip
        key={String(label)}
        title={t(
          available ? 'package_update.badge_available' : 'package_update.check',
        )}
        enterTouchDelay={0}
      >
        <Chip
          label={label}
          size="small"
          variant="outlined"
          color={available ? 'warning' : 'primary'}
          onClick={() => setOpen(true)}
          sx={{ cursor: 'pointer' }}
        />
      </Tooltip>
    );
  const panelRevision = platform === 'asus-entware' && typeof document !== 'undefined'
    ? document.documentElement.dataset.panelRevision
    : undefined;
  const displayVersion = formatPackageVersion(packageVersion);
  const revisionMatchesBuild =
    buildNumber &&
    panelRevision?.startsWith(`${buildNumber}-`) &&
    /^[1-9]\d*-(?:[2-9]|[1-9]\d+)$/.test(panelRevision);
  const versionBadge = packageVersion && badge(
    keenetic
      ? packageVersion.replace(/\+b(\d+)-(\d+)$/, ' — Build $1-$2')
      : revisionMatchesBuild
        ? displayVersion?.replace(/ — Build \d+$/, ` — Build ${panelRevision}`)
        : displayVersion,
    badges.core || badges.web || badges.build,
  );
  return (
    <>
      {badgeSlot ? createPortal(versionBadge, badgeSlot) : (
        <Stack
          direction="row"
          spacing={0.7}
          useFlexGap
          flexWrap="wrap"
          sx={{ fontSize: 14, lineHeight: 1, ...sx }}
        >
          {versionBadge}
        </Stack>
      )}
      {!compact &&
        rabbitSlot &&
        packageVersion &&
        rabbitState !== 'unknown' &&
        createPortal(
          <RabbitBuildBadge
            state={rabbitState}
            updateAvailable={availableUpdate}
            serviceOff={auth === true && isReady && service === false}
            confirmServiceOff={confirmServiceOff}
          />,
          rabbitSlot,
        )}
      <PackageUpdateDialog
        open={open && !loginOpen && auth !== false}
        onClose={close}
        onCheck={() => void refreshSession(true)}
        onRecover={() => void refreshSession()}
        recovering={refreshingSession || !!intent}
        sessionError={sessionError}
        updates={updates}
        rollback={rollback}
        installed={packageVersion}
      />
      {open && loginOpen && auth !== false && (
        <LoginDialog
          onSuccess={() => refreshSession()}
          onCancel={() => {
            request.current++;
            setLoginOpen(false);
          }}
        />
      )}
    </>
  );
};

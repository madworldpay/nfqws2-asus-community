import { useCallback, useEffect, useRef, useState } from 'react';
import { Alert, Box, Button, Divider, Stack, Typography } from '@mui/material';
import { useQueryClient } from '@tanstack/react-query';

import { DpiError } from '@/api/dpiClient';
import {
  applySmartDnsLivePreview,
  applySmartDnsPreview,
  confirmSmartDns,
  getSmartDnsConfigStatus,
  getSmartDnsLivePreview,
  getSmartDnsPreview,
  repairSmartDnsHook,
  retrySmartDnsLiveApply,
  rollbackSmartDns,
  saveSmartDnsCacheWarmup,
  saveSmartDnsDraft,
  saveSmartDnsLayout,
  smartDnsConfigQuery,
  smartDnsVerifiedActiveHash,
  validateSmartDnsDraft,
  validateSmartDnsLiveDraft,
  type ConfigStatus,
  type ConfigView,
  type SmartDnsLiveOperation,
} from '@/api/smartDnsConfigClient';
import type { SmartDnsLayout } from '@/api/smartDnsLayout';
import {
  acceptPreview,
  canonicalDnsCacheWarmupDomains,
  dnsCacheWarmupDomains,
  editProfile,
  emptyProfile,
  isDnsCategoryOverlapField,
  remainingSeconds,
  withDnsCacheWarmupDomains,
  type DnsPreview,
  type EditorState,
  type Profile,
} from '@/api/smartDnsProfile';
import { newSupportSubmissionId } from '@/api/supportReport';

import { InlineHelp } from '@/components/InlineHelp';
import { SmartDnsGroupHealth } from '@/components/SmartDnsGroupHealth';
import { SmartDnsIpv6Check } from '@/components/SmartDnsIpv6Check';
import { SmartDnsLink } from '@/components/SmartDnsLink';
import { SmartDnsPreview } from '@/components/SmartDnsPreview';
import { SmartDnsProfileForm } from '@/components/SmartDnsProfileForm';
import { smartDnsUpstreamCheckLabel } from '@/components/smartDnsUpstreamCheck';

import { useTranslation } from '@/hooks/useTranslation';

type ActiveObservation = {
  statusRequestId: string;
  runtimeRequestId: string;
  revision: number;
};

type LiveValidation = {
  id: string;
  profileHash: string;
  activeHash: string;
  observation?: ActiveObservation;
};

function matchesObservation(
  data: ConfigView,
  validation: LiveValidation,
  revision: number,
) {
  const observation = validation.observation;
  return (
    observation &&
    revision === observation.revision &&
    smartDnsVerifiedActiveHash(data) === validation.activeHash &&
    data.live_capability?.active_profile_hash === validation.activeHash &&
    data.live_capability.runtime_request_id === observation.runtimeRequestId &&
    data.status.request_id === observation.statusRequestId
  );
}

function matchesLivePreview(
  operation: SmartDnsLiveOperation | undefined,
  validation: LiveValidation,
) {
  return (
    operation?.state === 'preview_ready' &&
    operation.request_id === validation.id &&
    operation.active_profile_hash === validation.activeHash &&
    operation.profile_hash === validation.profileHash
  );
}

export const SmartDnsConfigurator = ({
  csrf,
  external,
  canFilterAnswers = false,
  canStoreWarmupDomains = false,
}: {
  csrf: string;
  external: boolean;
  canFilterAnswers?: boolean;
  canStoreWarmupDomains?: boolean;
}) => {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const [editor, setEditor] = useState<EditorState>({
    profile: emptyProfile(),
    revision: 0,
    preview: null,
  });
  const current = useRef(editor);
  current.current = editor;
  const [status, setStatus] = useState<ConfigStatus>();
  const [statusUnavailable, setStatusUnavailable] = useState(false);
  const [storedDraft, setStoredDraft] = useState<Profile | null>(null);
  const [savedProfile, setSavedProfile] = useState<Profile | null>(null);
  const [resumeInfo, setResumeInfo] = useState<string | null>(null);
  const [routing, setRouting] = useState('unknown');
  const [dnsObservation, setDns] = useState<ConfigView['dns']>();
  const [activeProfile, setActiveProfile] = useState<Profile | null>(null);
  const [warmupSupported, setWarmupSupported] = useState(false);
  const [ipv6StatusSupported, setIpv6StatusSupported] = useState(false);
  const [smartDnsLinkSupported, setSmartDnsLinkSupported] = useState(false);
  const [warmupSaved, setWarmupSaved] = useState<
    ActiveObservation & { profileHash: string; domains: string[] }
  >();
  const [liveBase, setLiveBase] = useState<string | null>(null);
  const [liveRuntimeRequestId, setLiveRuntimeRequestId] = useState<string>();
  const [verifiedActiveHash, setVerifiedActiveHash] = useState<string | null>(
    null,
  );
  const [liveOperation, setLiveOperation] = useState<SmartDnsLiveOperation>();
  const [liveRetry, setLiveRetry] = useState<string>();
  const [livePreview, setLivePreview] = useState<{
    validation: LiveValidation;
    revision: number;
    preview: DnsPreview;
  }>();
  const liveValidation = useRef<LiveValidation | undefined>(undefined);
  const [layout, setLayout] = useState<SmartDnsLayout>();
  const [layoutBusy, setLayoutBusy] = useState(false);
  const [layoutError, setLayoutError] = useState(false);
  const savingLayout = useRef(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [pollError, setPollError] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [clock, setClock] = useState({
    server: null as number | null,
    received: 0,
  });
  const [, setTick] = useState(0);
  const alive = useRef(true),
    initialized = useRef(false),
    inFlight = useRef(false),
    dirty = useRef(false);
  const reply = useRef(0),
    validatedRevision = useRef(0),
    validatedHash = useRef<string | null>(null);
  const updateStatus = useCallback((s: ConfigStatus) => {
    setStatus(s);
    setClock({ server: s.deadline_remaining_s, received: performance.now() });
  }, []);
  const load = useCallback(async () => {
    if (inFlight.current) return;
    inFlight.current = true;
    const seq = ++reply.current;
    let statusLoaded = false;
    try {
      const data = await queryClient.fetchQuery(smartDnsConfigQuery(csrf));
      if (!alive.current || seq !== reply.current) return;
      statusLoaded = true;
      setStatusUnavailable(false);
      updateStatus(data.status);
      setStoredDraft(data.draft);
      setSavedProfile(data.confirmed_profile || null);
      setResumeInfo(data.resume_code || null);
      setRouting(data.routing || 'unknown');
      setDns(data.dns);
      setActiveProfile(data.active_profile);
      setWarmupSupported(data.warmup_supported === true);
      setIpv6StatusSupported(data.ipv6_status_supported === true);
      setSmartDnsLinkSupported(data.smartdns_link_supported === true);
      const activeHash = smartDnsVerifiedActiveHash(data);
      const base =
        data.live_capability?.active_profile_hash === activeHash
          ? activeHash
          : null;
      const runtimeRequestId = base
        ? data.live_capability?.runtime_request_id
        : undefined;
      const operation = data.live_operation;
      setLiveBase(base);
      setLiveRuntimeRequestId(runtimeRequestId);
      setLiveOperation(operation);
      setLiveRetry(data.live_retryable_request_id);
      setVerifiedActiveHash(activeHash);
      setWarmupSaved((saved) =>
        saved &&
        base === saved.profileHash &&
        data.status.request_id === saved.statusRequestId &&
        runtimeRequestId === saved.runtimeRequestId &&
        data.active_profile &&
        JSON.stringify(dnsCacheWarmupDomains(data.active_profile)) ===
          JSON.stringify(saved.domains)
          ? saved
          : undefined,
      );
      if (!savingLayout.current) setLayout(data.layout);
      const profile = data.draft || data.active_profile || emptyProfile();
      if (
        !initialized.current ||
        (!dirty.current &&
          JSON.stringify(profile) !== JSON.stringify(current.current.profile))
      ) {
        const next = initialized.current
          ? editProfile(current.current, profile)
          : { profile, revision: 0, preview: null };
        initialized.current = true;
        current.current = next;
        setEditor(next);
      }
      const revision = current.current.revision;
      let validation = liveValidation.current;
      if (
        validation?.observation &&
        (external || !matchesObservation(data, validation, revision))
      ) {
        liveValidation.current = undefined;
        validation = undefined;
      }
      if (
        base &&
        validation &&
        base === validation.activeHash &&
        operation?.preview_id &&
        matchesLivePreview(operation, validation) &&
        (!dirty.current || validation.observation)
      ) {
        const preview = await getSmartDnsLivePreview(
          csrf,
          operation.preview_id,
          base,
        );
        // The resolver can be replaced while its preview response is in transit.
        let fresh: ConfigView | undefined;
        if (validation.observation) {
          statusLoaded = false;
          fresh = await getSmartDnsConfigStatus(csrf);
          statusLoaded = true;
        }
        if (
          alive.current &&
          seq === reply.current &&
          (!dirty.current || validation.observation) &&
          liveValidation.current === validation &&
          current.current.revision === revision
        ) {
          if (
            fresh &&
            (!matchesObservation(fresh, validation, revision) ||
              !matchesLivePreview(fresh.live_operation, validation) ||
              fresh.live_operation?.preview_id !== preview.id)
          ) {
            liveValidation.current = undefined;
            setLivePreview(undefined);
            updateStatus(fresh.status);
            setLiveOperation(fresh.live_operation);
            setLiveBase(null);
            setLiveRuntimeRequestId(undefined);
            setVerifiedActiveHash(null);
            setLiveRetry(undefined);
            return;
          }
          setLivePreview(
            preview.profile_hash === validation.profileHash
              ? { validation, revision, preview }
              : undefined,
          );
        }
      } else setLivePreview(undefined);
      if (
        data.status.state === 'preview_ready' &&
        data.status.preview_id &&
        !dirty.current &&
        (validatedRevision.current === revision ||
          validatedHash.current !== null)
      ) {
        const preview = await getSmartDnsPreview(csrf, data.status.preview_id);
        // Normalization can change the loaded representation after our save.
        // The server checks the preview against its draft; bind that preview to
        // our submitted hash before accepting it across the new revision.
        if (alive.current && seq === reply.current && !dirty.current) {
          const matchingPreview =
            preview.id === data.status.preview_id &&
            (validatedHash.current === null
              ? validatedRevision.current === revision
              : preview.profile_hash === validatedHash.current);
          setEditor((s) =>
            matchingPreview
              ? acceptPreview(s, revision, preview)
              : s.revision === revision && s.preview
                ? { ...s, preview: null }
                : s,
          );
        }
      }
      if (alive.current && seq === reply.current) setPollError('');
    } catch (e) {
      if (alive.current && seq === reply.current) {
        if (!statusLoaded) {
          setStatusUnavailable(true);
          setVerifiedActiveHash(null);
          setLiveBase(null);
          setLiveRuntimeRequestId(undefined);
          setLiveRetry(undefined);
        }
        if (
          liveValidation.current?.observation &&
          e instanceof DpiError &&
          ['stale_preview', 'stale_state', 'unauthorized', 'forbidden'].includes(
            e.code,
          )
        )
          liveValidation.current = undefined;
        setLivePreview(undefined);
        setEditor((s) => (s.preview ? { ...s, preview: null } : s));
        setPollError(e instanceof DpiError ? e.code : 'request_failed');
      }
    } finally {
      inFlight.current = false;
    }
  }, [csrf, external, queryClient, updateStatus]);
  useEffect(() => {
    const tracker = reply;
    alive.current = true;
    void load();
    const timer = setInterval(() => void load(), 2000);
    return () => {
      alive.current = false;
      tracker.current++;
      clearInterval(timer);
    };
  }, [load]);
  useEffect(() => {
    if (status?.state !== 'awaiting_confirmation') return;
    const timer = setInterval(() => setTick((v) => v + 1), 1000);
    return () => clearInterval(timer);
  }, [status?.state]);
  const left = remainingSeconds(
    clock.server,
    clock.received,
    performance.now(),
  );
  const change = (profile: Profile) => {
    dirty.current = true;
    if (liveValidation.current?.observation) {
      liveValidation.current = undefined;
      setLivePreview(undefined);
    }
    setErrors({});
    setError('');
    setEditor((s) => editProfile(s, profile));
  };
  const changeLayout = async (value: SmartDnsLayout) => {
    if (savingLayout.current) return false;
    savingLayout.current = true;
    setLayoutBusy(true);
    setLayoutError(false);
    reply.current++;
    try {
      const saved = await saveSmartDnsLayout(csrf, value);
      if (alive.current) setLayout(saved);
      return true;
    } catch {
      if (alive.current) setLayoutError(true);
      return false;
    } finally {
      savingLayout.current = false;
      reply.current++;
      if (alive.current) setLayoutBusy(false);
    }
  };
  const perform = async (action: () => Promise<ConfigStatus | void>) => {
    if (busy) return;
    setBusy(true);
    setError('');
    setErrors({});
    reply.current++;
    try {
      const s = await action();
      if (alive.current && s) updateStatus(s);
    } catch (e) {
      if (alive.current) {
        const field = e instanceof DpiError ? e.field : undefined;
        const overlap = field && isDnsCategoryOverlapField(field);
        setError(
          overlap
            ? 'category_route_overlap'
            : e instanceof DpiError
              ? e.code
              : 'request_failed',
        );
        if (field)
          setErrors({
            [field]: t(
              overlap
                ? 'smartdns.category_routes.overlap'
                : 'smartdns.form.invalid',
            ),
          });
      }
    } finally {
      if (alive.current) {
        setBusy(false);
        await load();
      }
    }
  };
  const saveForValidation = async () => {
    const snapshot = current.current;
    const hash = await saveSmartDnsDraft(
      csrf,
      snapshot.profile,
      canStoreWarmupDomains,
    );
    if (current.current.revision !== snapshot.revision)
      throw new DpiError('stale_draft');
    dirty.current = false;
    return { hash, revision: snapshot.revision };
  };
  const startValidation = async () => {
    const { hash, revision } = await saveForValidation();
    validatedRevision.current = revision;
    validatedHash.current = hash;
    return validateSmartDnsDraft(
      csrf,
      newSupportSubmissionId().replace(/-/g, ''),
      hash,
    );
  };
  const startLiveValidation = async (
    activeHash: string,
    activeSource: ActiveObservation | undefined,
    source: 'active' | 'draft',
  ) => {
    liveValidation.current = undefined;
    setLivePreview(undefined);
    const hash =
      source === 'active' ? activeHash : (await saveForValidation()).hash;
    let observation: ActiveObservation | undefined;
    if (hash === activeHash) {
      if (!activeSource || !activeProfile) return;
      observation = activeSource;
      if (source === 'draft') {
        // The save returned the exact active hash, so use its canonical profile.
        const draftDomains = canonicalDnsCacheWarmupDomains(
          canStoreWarmupDomains
            ? dnsCacheWarmupDomains(current.current.profile)
            : [],
        );
        const canonical = editProfile(
          current.current,
          withDnsCacheWarmupDomains(activeProfile, draftDomains),
        );
        current.current = canonical;
        setEditor(canonical);
        observation = { ...activeSource, revision: canonical.revision };
      }
    }
    const id = newSupportSubmissionId().replace(/-/g, '');
    const validation = { id, profileHash: hash, activeHash, observation };
    liveValidation.current = validation;
    try {
      const operation = await validateSmartDnsLiveDraft(
        csrf,
        id,
        hash,
        activeHash,
      );
      if (alive.current && liveValidation.current === validation) {
        reply.current++;
        setLiveOperation(operation);
      }
    } catch (e) {
      if (liveValidation.current === validation)
        liveValidation.current = undefined;
      throw e;
    }
  };
  const reloadDraft = () =>
    void perform(async () => {
      const data = await queryClient.fetchQuery(smartDnsConfigQuery(csrf));
      if (alive.current) {
        setStoredDraft(data.draft);
        if (data.draft) {
          change(data.draft);
          dirty.current = false;
        }
      }
      return data.status;
    });
  const explanation = (code: string) => {
    if (code === 'hook_permissions')
      return t('smartdns.errors.hook_permissions');
    if (
      [
        'native_fallback_unavailable',
        'primary_dns_unverified',
        'baseline_unavailable',
      ].includes(code)
    )
      return t('smartdns.errors.native');
    if (
      [
        'hook_conflict',
        'existing_dns_rules',
        'invalid_state',
        'recovery_unavailable',
      ].includes(code)
    )
      return t('smartdns.errors.conflict');
    if (
      [
        'stale_draft',
        'stale_preview',
        'stale_baseline',
        'stale_state',
      ].includes(code)
    )
      return t('smartdns.errors.stale');
    if (
      [
        'dns_validation_failed',
        'invalid_configuration',
        'validation_failed',
      ].includes(code)
    )
      return t('smartdns.errors.validation');
    if (code === 'dns_restore_failed' || code === 'runtime_stop_failed')
      return t('smartdns.errors.restore_failed');
    if (code === 'dns_restart_failed') return t('smartdns.errors.restart');
    if (code === 'insufficient_memory') return t('smartdns.errors.memory');
    if (code === 'invalid_profile') return t('smartdns.form.invalid');
    if (code === 'category_route_overlap')
      return t('smartdns.category_routes.overlap');
    if (code === 'restore_required') return t('smartdns.restore_first');
    if (code === 'busy') return t('smartdns.errors.busy');
    if (code === 'timed_out') return t('smartdns.errors.timed_out');
    return t('smartdns.request_error');
  };
  const livePending =
    liveOperation?.state === 'validating' ||
    liveOperation?.state === 'applying';
  const canRetryLive =
    !external &&
    liveOperation?.state === 'applying' &&
    liveRetry === liveOperation.request_id &&
    liveBase === liveOperation.active_profile_hash;
  const pending =
    livePending ||
    [
      'validating',
      'applying',
      'awaiting_confirmation',
      'rolling_back',
    ].includes(status?.state || '');
  const connected = status?.state === 'confirmed';
  const freshStatus = initialized.current && !statusUnavailable;
  const dns = freshStatus ? dnsObservation : undefined;
  const activeCategoryRoutes =
    activeProfile?.category_routes?.filter((route) => route.enabled) ?? [];
  const editedCategoryRoutes =
    editor.profile.category_routes?.filter((route) => route.enabled) ?? [];
  const categoryRoutingChanged =
    JSON.stringify(activeCategoryRoutes) !==
    JSON.stringify(editedCategoryRoutes);
  const activeEdit =
    liveBase !== null && !external && liveOperation?.state !== 'conflict';
  const liveChanged =
    activeEdit &&
    activeProfile !== null &&
    JSON.stringify(withDnsCacheWarmupDomains(editor.profile, [])) !==
      JSON.stringify(withDnsCacheWarmupDomains(activeProfile, []));
  const activeCheck =
    activeEdit &&
    status?.state === 'confirmed' &&
    routing === 'managed' &&
    status.active_profile_hash === liveBase &&
    status.request_id &&
    liveRuntimeRequestId
      ? {
          statusRequestId: status.request_id,
          runtimeRequestId: liveRuntimeRequestId,
          revision: editor.revision,
        }
      : undefined;
  const canWarmupCache = canStoreWarmupDomains && warmupSupported;
  const startupDomains = dnsCacheWarmupDomains(editor.profile);
  const startupDomainsKey = JSON.stringify(
    canonicalDnsCacheWarmupDomains(startupDomains),
  );
  const savedStartupDomains = Boolean(
    activeCheck &&
      warmupSaved &&
      warmupSaved.profileHash === liveBase &&
      warmupSaved.statusRequestId === activeCheck.statusRequestId &&
      warmupSaved.runtimeRequestId === activeCheck.runtimeRequestId &&
      warmupSaved.revision === activeCheck.revision &&
      JSON.stringify(warmupSaved.domains) === startupDomainsKey,
  );
  const warmupAction =
    canWarmupCache &&
    liveBase &&
    activeProfile &&
    activeCheck &&
    !liveChanged &&
    activeProfile.performance?.cache === true &&
    editor.profile.performance?.cache === true
      ? {
          saved: savedStartupDomains,
          disabled:
            pending ||
            savedStartupDomains ||
            JSON.stringify(dnsCacheWarmupDomains(activeProfile)) ===
              startupDomainsKey,
          onSave: () =>
            void perform(async () => {
              const saved = await saveSmartDnsCacheWarmup(
                csrf,
                liveBase,
                activeCheck.runtimeRequestId,
                startupDomains,
              );
              if (
                alive.current &&
                current.current.revision === activeCheck.revision
              ) {
                reply.current++;
                setWarmupSaved({
                  ...activeCheck,
                  profileHash: saved.profile_hash,
                  domains: saved.domains,
                });
              }
            }),
        }
      : undefined;
  const matchedLivePreview =
    activeEdit &&
    livePreview?.validation.activeHash === liveBase &&
    livePreview.revision === editor.revision &&
    liveOperation?.state === 'preview_ready' &&
    liveOperation.request_id === livePreview.validation.id &&
    liveOperation.preview_id === livePreview.preview.id &&
    liveOperation.profile_hash === livePreview.preview.profile_hash &&
    liveOperation.active_profile_hash === liveBase
      ? livePreview.preview
      : null;
  const observation = livePreview?.validation.observation;
  const checkedActivePreview =
    observation &&
    observation.statusRequestId === activeCheck?.statusRequestId &&
    observation.runtimeRequestId === activeCheck?.runtimeRequestId
      ? matchedLivePreview
      : null;
  const checkedLivePreview =
    matchedLivePreview && matchedLivePreview.profile_hash !== liveBase
      ? matchedLivePreview
      : null;
  const checkedLegacyPreview =
    status?.state === 'preview_ready' && status.preview_id === editor.preview?.id
      ? editor.preview
      : null;
  const checkedPreview = checkedLivePreview || checkedLegacyPreview;
  const cardObservation = liveChanged ? null : checkedActivePreview;
  const checkInDetails = liveChanged ? activeCheck : undefined;
  const activeGroupHealth =
    freshStatus &&
    !busy &&
    activeProfile &&
    checkedActivePreview &&
    checkedActivePreview.profile_hash === liveBase ? (
      <SmartDnsGroupHealth
        preview={checkedActivePreview}
        profile={activeProfile}
        layout={liveChanged ? undefined : layout}
      />
    ) : null;
  const draftReadyToApply =
    !dirty.current && checkedLivePreview?.dns_answered === true;
  const liveConflict = liveOperation?.state === 'conflict';
  const verifiedConnection =
    freshStatus &&
    connected &&
    routing === 'managed' &&
    verifiedActiveHash !== null &&
    status?.active_profile_hash === verifiedActiveHash &&
    !external &&
    !liveConflict &&
    liveOperation?.state !== 'applying';
  const confirmedCategoryProfile = verifiedConnection
    ? activeProfile ?? undefined
    : undefined;
  const draftDiffers =
    verifiedConnection &&
    storedDraft !== null &&
    JSON.stringify(storedDraft) !== JSON.stringify(activeProfile);
  const restoreRequest = [
    'applying',
    'awaiting_confirmation',
    'confirmed',
    'rolling_back',
    'conflict',
  ].includes(status?.state || '') ? status?.request_id : null;
  const canRetryRestore = freshStatus && status?.state === 'conflict';
  const alertCode = pollError || error || status?.code;
  const blockedIncludes =
    dns?.state === 'partial' && Array.isArray(dns.blocked_includes)
      ? (['conf-dir', 'conf-script'] as const).filter((name) =>
          dns.blocked_includes?.includes(name),
        )
      : [];
  return (
    <Stack spacing={2}>
      <Divider />
      <Typography component="h2" variant="h6">
        {t('smartdns.configure')}
      </Typography>
      <Stack
        direction="row"
        spacing={1}
        alignItems="center"
        useFlexGap
        flexWrap="wrap"
      >
        <Typography variant="body2">
          {t(activeEdit ? 'smartdns.live.sequence' : 'smartdns.short_sequence')}
        </Typography>
        <InlineHelp title={t('smartdns.guide')}>
          <Stack spacing={2}>
            <Typography>
              {t(
                activeEdit
                  ? 'smartdns.live.preview_scope'
                  : 'smartdns.sequence',
              )}
            </Typography>
            {!activeEdit && (
              <Typography>{t('smartdns.browser_close')}</Typography>
            )}
            <Typography>{t('smartdns.restore_guidance')}</Typography>
          </Stack>
        </InlineHelp>
        <Button
          size="small"
          disabled={busy || pending || connected || !freshStatus || !storedDraft}
          onClick={reloadDraft}
        >
          {t('smartdns.reload_draft')}
        </Button>
      </Stack>
      {verifiedConnection && (
        <Alert severity="success">{t('smartdns.confirmed')}</Alert>
      )}
      {freshStatus && (
        <Typography variant="body2" role="status">
          {t(
            draftDiffers
              ? 'smartdns.profile_state.draft_differs'
              : storedDraft
                ? 'smartdns.profile_state.draft_saved'
                : 'smartdns.profile_state.no_draft',
          )}
        </Typography>
      )}
      {dirty.current && (
        <Typography variant="body2" color="text.secondary">
          {t('smartdns.profile_state.unsaved')}
        </Typography>
      )}
      <Box component="details">
        <Box
          component="summary"
          sx={{ cursor: 'pointer', typography: 'body2' }}
        >
          {t('smartdns.current_dns')}
        </Box>
        <Stack spacing={1} sx={{ mt: 1 }}>
          {dns?.default_servers.length ? (
            <Typography variant="body2">
              {t('smartdns.router_dns')}{' '}
              <strong>{dns.default_servers.join(', ')}</strong>
            </Typography>
          ) : (
            <Typography variant="body2">
              {t('smartdns.current_dns_unknown')}
            </Typography>
          )}
          {dns?.state === 'partial' && (
            <Typography variant="body2">
              {t('smartdns.current_dns_partial')}
            </Typography>
          )}
          {activeProfile &&
            (checkInDetails ||
              (routing === 'managed' &&
                dns?.state === 'available' &&
                dns.default_servers.length === 1 &&
                ['127.0.0.1#6054', '127.0.0.1#6055'].includes(dns.default_servers[0]) &&
                JSON.stringify(activeProfile.upstreams) !==
                  JSON.stringify(editor.profile.upstreams))) && (
              <>
                <Typography variant="body2">
                  {t('smartdns.connected_resolvers')}
                </Typography>
                <Stack component="ul" spacing={0.5} sx={{ pl: 3, m: 0 }}>
                  {activeProfile.upstreams.map((server) => {
                    const check = smartDnsUpstreamCheckLabel(
                      checkInDetails ? checkedActivePreview : null,
                      server.id,
                      t,
                    );
                    return (
                      <Typography
                        component="li"
                        variant="body2"
                        key={server.id}
                      >
                        {server.label ? `${server.label}: ` : ''}
                        {server.protocol.toUpperCase()} ·{' '}
                        {server.protocol === 'doh'
                          ? server.url
                          : `${server.address}:${server.port}`}
                        {server.protocol === 'dot' && server.tls_name
                          ? ` (${server.tls_name})`
                          : ''}
                        {server.default
                          ? ` · ${t('smartdns.form.default')}`
                          : ''}
                        {server.domains.length > 0
                          ? ` · ${server.domains.map((d) => d.name).join(', ')}`
                          : ''}
                        {check ? ` · ${check}` : ''}
                      </Typography>
                    );
                  })}
                </Stack>
                {checkInDetails && liveBase && (
                  <Button
                    size="small"
                    sx={{ alignSelf: 'flex-start' }}
                    disabled={busy || pending || draftReadyToApply}
                    onClick={() =>
                      void perform(() =>
                        startLiveValidation(liveBase, checkInDetails, 'active'),
                      )
                    }
                  >
                    {t('smartdns.check_active')}
                  </Button>
                )}
                {checkInDetails && activeGroupHealth}
              </>
            )}
          {dns && dns.conditional_servers.length > 0 && (
            <Typography variant="body2">
              {t('smartdns.domain_dns')} {dns.conditional_servers.join('; ')}
            </Typography>
          )}
          {verifiedConnection &&
            categoryRoutingChanged &&
            activeCategoryRoutes.length > 0 && (
              <Box>
                <Typography variant="body2">
                  {t('smartdns.category_routes.current')}
                </Typography>
                {activeCategoryRoutes.map((route) => (
                  <Typography
                    key={route.id}
                    variant="body2"
                    sx={{ overflowWrap: 'anywhere' }}
                  >
                    {route.domains
                      .map((domain) =>
                        domain.include_subdomains
                          ? `${domain.name} + *`
                          : domain.name,
                      )
                      .join(', ')}
                    {' → '}
                    {route.upstreams
                      .map((id) => {
                        const server = activeProfile?.upstreams.find(
                          (s) => s.id === id,
                        );
                        return server?.label || server?.address || id;
                      })
                      .join(', ')}
                  </Typography>
                ))}
              </Box>
            )}
          {dns?.dhcp_dns.length ? (
            dns.dhcp_dns.map((rule, index) => (
              <Typography variant="body2" key={`${rule.scope}-${index}`}>
                DHCP{rule.scope ? ` (${rule.scope})` : ''}:{' '}
                {rule.servers.join(', ')}
              </Typography>
            ))
          ) : (
            <Typography variant="body2">
              {t('smartdns.dhcp_dns_unspecified')}
            </Typography>
          )}
          <Typography variant="body2" color="text.secondary">
            {t('smartdns.client_dns_scope')}
          </Typography>
        </Stack>
      </Box>
      {external && <Alert severity="info">{t('smartdns.external')}</Alert>}
      {freshStatus && resumeInfo && (
        <Alert severity="warning">
          <Stack spacing={1}>
            <Typography variant="body2">
              {t(
                resumeInfo === 'routing_lost'
                  ? 'smartdns.routing_lost'
                  : resumeInfo === 'routing_unknown'
                    ? 'smartdns.routing_unknown'
                    : 'smartdns.resume_info',
              )}
            </Typography>
            {savedProfile && !connected && (
              <Button
                disabled={busy || pending || connected}
                onClick={() => change(savedProfile)}
              >
                {t('smartdns.use_saved')}
              </Button>
            )}
          </Stack>
        </Alert>
      )}
      {freshStatus && status?.state === 'rolled_back' && (
        <Alert severity="info">{t('smartdns.rolled_back')}</Alert>
      )}
      {freshStatus && status?.state === 'validating' && (
        <Alert severity="info">{t('smartdns.validating')}</Alert>
      )}
      {freshStatus && ['applying', 'rolling_back'].includes(status?.state || '') && (
        <Alert severity="info">{t('smartdns.switching')}</Alert>
      )}
      {freshStatus && livePending && (
        <Alert severity="info">
          {canRetryLive ? (
            <Stack spacing={1} alignItems="flex-start">
              <Typography variant="body2">
                {t('smartdns.live.retry_hint')}
              </Typography>
              <Button
                disabled={busy}
                onClick={() =>
                  void perform(async () => {
                    const result = await retrySmartDnsLiveApply(
                      csrf,
                      liveOperation,
                    );
                    if (alive.current) {
                      setLiveOperation(result);
                      setLiveRetry(undefined);
                    }
                  })
                }
              >
                {t('smartdns.live.retry')}
              </Button>
            </Stack>
          ) : (
            t(
              liveOperation.state === 'validating'
                ? 'smartdns.live.validating'
                : 'smartdns.live.applying',
            )
          )}
        </Alert>
      )}
      {freshStatus && liveOperation?.state === 'applied' &&
        (!external && verifiedActiveHash === liveOperation.profile_hash ? (
          <Alert severity="success">{t('smartdns.live.applied')}</Alert>
        ) : (
          <Alert severity="warning">{t('smartdns.live.unverified')}</Alert>
        ))}
      {freshStatus && liveOperation?.state === 'rolled_back' &&
        (!external &&
        verifiedActiveHash === liveOperation.active_profile_hash ? (
          <Alert severity="info">{t('smartdns.live.rolled_back')}</Alert>
        ) : (
          <Alert severity="warning">{t('smartdns.live.unverified')}</Alert>
        ))}
      {freshStatus && liveConflict && (
        <Alert severity="warning">{t('smartdns.live.unverified')}</Alert>
      )}
      {freshStatus && liveOperation?.state === 'failed' && (
        <Alert severity="warning">{t('smartdns.live.failed')}</Alert>
      )}
      {freshStatus && status?.state === 'awaiting_confirmation' && (
        <Alert severity="info" role="status">
          <Stack spacing={1}>
            <Typography variant="body2">
              {t('smartdns.confirm_hint')}
            </Typography>
            <Typography variant="h6">
              {left ?? '…'} {t('smartdns.seconds')}
            </Typography>
            <Button
              autoFocus
              variant="contained"
              disabled={busy || left === 0}
              onClick={() =>
                void perform(() => confirmSmartDns(csrf, status.request_id!))
              }
            >
              {t('smartdns.confirm')}
            </Button>
          </Stack>
        </Alert>
      )}
      {blockedIncludes.length > 0 && (
        <Alert severity="warning">
          {t('smartdns.dynamic_sources', { sources: blockedIncludes.join(', ') })}
        </Alert>
      )}
      {statusUnavailable ? (
        <Alert severity="warning">{t('smartdns.request_error')}</Alert>
      ) : alertCode && !(blockedIncludes.length && alertCode === 'existing_dns_rules') && (
        <Alert severity="info">{explanation(alertCode)}</Alert>
      )}
      {freshStatus && alertCode === 'hook_permissions' && !connected && (
        <Stack spacing={1}>
          <Typography variant="body2">
            {t('smartdns.repair_hook_hint')}
          </Typography>
          <Button
            variant="outlined"
            disabled={busy || pending}
            onClick={() =>
              void perform(async () => {
                await repairSmartDnsHook(csrf);
                return startValidation();
              })
            }
          >
            {t('smartdns.repair_hook')}
          </Button>
        </Stack>
      )}
      {restoreRequest && (
        <Button
          color="warning"
          variant="outlined"
          disabled={
            busy ||
            livePending ||
            (liveConflict && !canRetryRestore) ||
            status?.state === 'rolling_back'
          }
          onClick={() =>
            void perform(async () => {
              const s = await rollbackSmartDns(csrf, restoreRequest);
              if (s.state === 'rolled_back')
                setEditor((v) => ({ ...v, preview: null }));
              return s;
            })
          }
        >
          {t('smartdns.restore')}
        </Button>
      )}
      {freshStatus && connected && !activeEdit && !liveConflict && (
        <Typography variant="body2">{t('smartdns.restore_first')}</Typography>
      )}
      {freshStatus &&
        status?.state === 'idle' &&
        routing === 'inactive' &&
        !external &&
        !storedDraft &&
        !savedProfile &&
        !activeProfile &&
        editor.profile.upstreams.length === 0 &&
        editor.profile.records.length === 0 && (
          <Alert severity="info">{t('smartdns.first_profile')}</Alert>
        )}
      {ipv6StatusSupported && <SmartDnsIpv6Check csrf={csrf} />}
      {smartDnsLinkSupported && verifiedActiveHash && confirmedCategoryProfile && (
        <SmartDnsLink
          key={verifiedActiveHash}
          csrf={csrf}
          activeHash={verifiedActiveHash}
          profile={confirmedCategoryProfile}
          layout={layout}
        />
      )}
      <SmartDnsProfileForm
        value={editor.profile}
        activeProfile={confirmedCategoryProfile}
        onChange={change}
        checkedPreview={
          busy
            ? null
            : cardObservation || (dirty.current ? null : checkedPreview)
        }
        canFilterAnswers={canFilterAnswers}
        canWarmupCache={canWarmupCache}
        warmupAction={warmupAction}
        layout={layout}
        layoutBusy={layoutBusy}
        onLayoutChange={changeLayout}
        disabled={
          busy ||
          !initialized.current ||
          liveOperation?.state === 'applying' ||
          ['applying', 'awaiting_confirmation', 'rolling_back'].includes(
            status?.state || '',
          )
        }
        errors={errors}
      />
      {layoutError && (
        <Alert severity="error">{t('smartdns.categories.save_error')}</Alert>
      )}
      <Button
        variant="outlined"
        disabled={
          busy ||
          pending ||
          liveConflict ||
          (connected && !liveChanged && !activeCheck) ||
          !freshStatus ||
          editor.profile.upstreams.length === 0
        }
        onClick={() =>
          void perform(
            activeEdit && (liveChanged || activeCheck)
              ? () =>
                  startLiveValidation(
                    liveBase,
                    activeCheck,
                    liveChanged ? 'draft' : 'active',
                  )
              : startValidation,
          )
        }
      >
        {t('smartdns.validate')}
      </Button>
      {dirty.current && (!activeEdit || liveChanged) && (
        <Typography variant="caption">
          {t(activeEdit ? 'smartdns.live.edited' : 'smartdns.edited')}
        </Typography>
      )}
      {!liveChanged && activeGroupHealth}
      {freshStatus && checkedPreview && !dirty.current && (
        <SmartDnsPreview
          profile={editor.profile}
          preview={checkedPreview}
          layout={layout}
          liveEdit={Boolean(checkedLivePreview)}
          disabled={busy || external || livePending}
          onApply={() =>
            void perform(async () => {
              if (checkedLivePreview && liveBase) {
                if (
                  dirty.current ||
                  checkedLivePreview.dns_answered !== true ||
                  !liveValidation.current ||
                  liveValidation.current !== livePreview?.validation
                )
                  throw new DpiError('stale_preview');
                liveValidation.current = undefined;
                setLivePreview(undefined);
                await applySmartDnsLivePreview(
                  csrf,
                  newSupportSubmissionId().replace(/-/g, ''),
                  checkedLivePreview,
                  liveBase,
                );
                return;
              }
              const preview = current.current.preview;
              if (!preview) throw new DpiError('stale_preview');
              return applySmartDnsPreview(
                csrf,
                newSupportSubmissionId().replace(/-/g, ''),
                preview,
              );
            })
          }
        />
      )}
    </Stack>
  );
};

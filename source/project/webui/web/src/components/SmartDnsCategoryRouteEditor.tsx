import {
  Alert,
  Button,
  Checkbox,
  FormControlLabel,
  Stack,
  TextField,
  Typography,
} from '@mui/material';

import {
  MAX_DNS_CATEGORY_ROUTE_DOMAINS,
  MAX_DNS_CATEGORY_IGNORED_ADDRESSES,
  type DnsCategoryRoute,
  type DnsUpstream,
  type DomainRule,
} from '@/api/smartDnsProfile';

import { useTranslation } from '@/hooks/useTranslation';

const options = ['suppress_aaaa', 'suppress_https', 'tcp_443'] as const;

export const SmartDnsCategoryRouteEditor = ({
  id,
  route,
  memberIds,
  upstreams,
  errors,
  routePath,
  globalSpeedcheck,
  canFilterAnswers,
  disabled,
  atLimit,
  onChange,
  onRestrictSpeedcheck,
}: {
  id: string;
  route?: DnsCategoryRoute;
  memberIds?: string[];
  upstreams: DnsUpstream[];
  errors: Record<string, string>;
  routePath: string;
  globalSpeedcheck: boolean;
  canFilterAnswers: boolean;
  disabled: boolean;
  atLimit?: boolean;
  onChange: (route: DnsCategoryRoute | null) => void;
  onRestrictSpeedcheck?: () => void;
}) => {
  const { t } = useTranslation();
  const members = memberIds ?? route?.upstreams ?? [];
  const ignoredAddresses = route?.ignore_addresses ?? [];
  const ignoredPaths = `${routePath}.ignore_addresses`;
  const differentMembers =
    route &&
    memberIds &&
    (route.upstreams.length !== members.length ||
      members.some((member) => !route.upstreams.includes(member)));
  const canEnable = members.length > 0 && (Boolean(route) || !atLimit) &&
    !(route?.tcp_443 && globalSpeedcheck);
  const memberNames = route?.upstreams.map((member) => {
    const server = upstreams.find((upstream) => upstream.id === member);
    return server?.label || server?.address || member;
  });
  const emptyDomain = { name: '', include_subdomains: false };
  const changeEnabled = (enabled: boolean) => {
    const entered = route?.domains.filter((domain) => domain.name.trim()) ?? [];
    if (!enabled && !entered.length && !ignoredAddresses.length) {
      onChange(null);
      return;
    }
    onChange({
      ...route,
      id,
      enabled,
      upstreams: enabled ? members : (route?.upstreams ?? []),
      domains: enabled && !entered.length ? [emptyDomain] : entered,
    });
  };
  const updateDomain = (index: number, patch: Partial<DomainRule>) => {
    if (!route) return;
    onChange({
      ...route,
      domains: route.domains.map((domain, i) =>
        i === index ? { ...domain, ...patch } : domain,
      ),
    });
  };
  const setIgnoredAddresses = (addresses: string[]) => {
    if (!route) return;
    const next = { ...route };
    if (addresses.length) next.ignore_addresses = addresses;
    else delete next.ignore_addresses;
    onChange(next);
  };
  const groupError =
    errors[routePath] ||
    errors[`${routePath}.upstreams`] ||
    errors[`${routePath}.domains`] ||
    errors[ignoredPaths] ||
    options.map((option) => errors[`${routePath}.${option}`]).find(Boolean);
  return (
    <Stack spacing={1}>
      <FormControlLabel
        disabled={disabled || (!route?.enabled && !canEnable)}
        control={
          <Checkbox
            checked={route?.enabled === true}
            onChange={(_, enabled) => changeEnabled(enabled)}
          />
        }
        label={t('smartdns.category_routes.enable')}
      />
      {!canEnable && !route?.enabled && (
        <Typography variant="caption" color="text.secondary">
          {t(
            route?.tcp_443 && globalSpeedcheck
              ? 'smartdns.category_routes.disable_global'
              : !route && atLimit
              ? 'smartdns.category_routes.limit'
              : 'smartdns.category_routes.members_needed',
          )}
        </Typography>
      )}
      {route && (
        <>
          {options.map((option) => (
            <FormControlLabel
              key={option}
              disabled={
                disabled ||
                !route.enabled ||
                (option === 'tcp_443' && globalSpeedcheck && !route.tcp_443)
              }
              control={
                <Checkbox
                  checked={route[option] === true}
                  onChange={(_, checked) => {
                    const next = { ...route };
                    if (checked) next[option] = true;
                    else delete next[option];
                    onChange(next);
                  }}
                />
              }
              label={t(`smartdns.category_routes.${option}`)}
            />
          ))}
          {route.enabled && globalSpeedcheck && onRestrictSpeedcheck &&
            route.domains.some(({ name }) => name.trim()) && (
              <Button
                size="small"
                sx={{ alignSelf: 'flex-start' }}
                disabled={disabled}
                onClick={onRestrictSpeedcheck}
              >
                {t('smartdns.category_routes.restrict_speedcheck')}
              </Button>
            )}
          {route.enabled && route.suppress_aaaa && (
            <Typography variant="caption" color="text.secondary">
              {t('smartdns.category_routes.suppress_aaaa_scope')}
            </Typography>
          )}
          {memberNames && memberNames.length > 0 && (
            <Typography
              variant="caption"
              color="text.secondary"
              sx={{ overflowWrap: 'anywhere' }}
            >
              {t('smartdns.category_routes.selected_servers')}{' '}
              {memberNames.join(', ')}
            </Typography>
          )}
          {differentMembers && (
            <Alert severity="info">
              <Stack spacing={1} alignItems="flex-start">
                {t('smartdns.category_routes.members_changed')}
                <Button
                  size="small"
                  disabled={disabled || !members.length}
                  onClick={() => onChange({ ...route, upstreams: members })}
                >
                  {t('smartdns.category_routes.update_members')}
                </Button>
              </Stack>
            </Alert>
          )}
          {groupError && <Alert severity="error">{groupError}</Alert>}
          {route.domains.map((domain, index) => {
            const path = `${routePath}.domains.${index}`;
            const message =
              errors[path] ||
              Object.entries(errors).find(([key]) =>
                key.startsWith(path + '.'),
              )?.[1];
            return (
              <Stack key={index} spacing={0.5}>
                <TextField
                  disabled={disabled}
                  size="small"
                  label={t('smartdns.form.domain')}
                  placeholder="example.org"
                  value={domain.name}
                  error={Boolean(message)}
                  helperText={message}
                  onChange={(event) =>
                    updateDomain(index, { name: event.target.value })
                  }
                />
                <Stack direction="row" flexWrap="wrap" alignItems="center">
                  <FormControlLabel
                    disabled={disabled}
                    control={
                      <Checkbox
                        checked={domain.include_subdomains}
                        onChange={(_, checked) =>
                          updateDomain(index, { include_subdomains: checked })
                        }
                      />
                    }
                    label={t('smartdns.form.subdomains')}
                  />
                  <Button
                    size="small"
                    disabled={disabled}
                    onClick={() =>
                      onChange({
                        ...route,
                        domains: route.domains.filter((_, i) => i !== index),
                      })
                    }
                  >
                    {t('smartdns.performance.speedcheck_remove_domain')}
                  </Button>
                </Stack>
              </Stack>
            );
          })}
          <Stack direction="row" flexWrap="wrap" gap={1}>
            <Button
              size="small"
              disabled={
                disabled ||
                route.domains.length >= MAX_DNS_CATEGORY_ROUTE_DOMAINS
              }
              onClick={() =>
                onChange({ ...route, domains: [...route.domains, emptyDomain] })
              }
            >
              {t('smartdns.performance.speedcheck_add_domain')}
            </Button>
            <Button
              size="small"
              color="error"
              disabled={disabled}
              onClick={() => onChange(null)}
            >
              {t('smartdns.category_routes.remove')}
            </Button>
          </Stack>
          {canFilterAnswers && (
            <Stack spacing={1} alignItems="flex-start">
              {ignoredAddresses.length > 0 && (
                <Typography variant="caption" color="text.secondary">
                  {t('smartdns.category_routes.ignore_address_help')}
                </Typography>
              )}
              {ignoredAddresses.map((address, index) => {
                const message = errors[`${ignoredPaths}.${index}`];
                return (
                  <Stack key={index} direction="row" alignItems="center" gap={1}>
                    <TextField
                      disabled={disabled}
                      size="small"
                      label={t('smartdns.category_routes.ignore_address')}
                      value={address}
                      error={Boolean(message)}
                      helperText={message}
                      onChange={(event) =>
                        setIgnoredAddresses(
                          ignoredAddresses.map((current, position) =>
                            position === index ? event.target.value.trim() : current,
                          ),
                        )
                      }
                    />
                    <Button
                      size="small"
                      disabled={disabled}
                      onClick={() =>
                        setIgnoredAddresses(ignoredAddresses.filter((_, position) => position !== index))
                      }
                    >
                      {t('smartdns.category_routes.remove_ignored_address')}
                    </Button>
                  </Stack>
                );
              })}
              <Button
                size="small"
                disabled={disabled || ignoredAddresses.length >= MAX_DNS_CATEGORY_IGNORED_ADDRESSES}
                onClick={() => setIgnoredAddresses([...ignoredAddresses, ''])}
              >
                {t('smartdns.category_routes.add_ignored_address')}
              </Button>
            </Stack>
          )}
        </>
      )}
    </Stack>
  );
};

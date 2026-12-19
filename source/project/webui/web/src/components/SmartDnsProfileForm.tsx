import { useId, useState } from 'react';
import ExpandMoreIcon from '@mui/icons-material/ExpandMore';
import {
  Accordion,
  AccordionDetails,
  AccordionSummary,
  Alert,
  Box,
  Button,
  Checkbox,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  FormControlLabel,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';

import {
  groupSmartDnsUpstreams,
  MAX_DNS_CATEGORIES,
  moveSmartDnsUpstream,
  type SmartDnsLayout,
} from '@/api/smartDnsLayout';
import {
  applyDnsPreset,
  DNS_PRESETS,
  selectedDnsPreset,
} from '@/api/smartDnsPresets';
import {
  DEFAULT_DNS_CACHE_SIZE,
  DNS_CACHE_SIZES,
  MAX_DNS_CACHE_WARMUP_DOMAINS,
  MAX_DNS_SPEEDCHECK_DOMAINS,
  newUpstream,
  restrictDnsSpeedcheckToCategory,
  withDnsCacheSize,
  withDnsCacheWarmupDomains,
  withDnsCategoryRoute,
  withDnsPerformance,
  withDnsSpeedcheckDomains,
  withDomain,
  withoutDnsUpstream,
  type DnsPreview,
  type DnsUpstream,
  type DomainRule,
  type Profile,
} from '@/api/smartDnsProfile';
import { newSupportSubmissionId } from '@/api/supportReport';

import { FieldHelp } from '@/components/FieldHelp';
import { InlineHelp } from '@/components/InlineHelp';
import { SmartDnsCategoryRouteEditor } from '@/components/SmartDnsCategoryRouteEditor';
import { SmartDnsRegionalResolvers } from '@/components/SmartDnsRegionalResolvers';
import { smartDnsUpstreamCheckLabel } from '@/components/smartDnsUpstreamCheck';

import { useTranslation } from '@/hooks/useTranslation';

const AddressListField = ({
  value,
  onChange,
  label,
  helperText,
  error,
  disabled,
}: {
  value: string[];
  onChange: (v: string[]) => void;
  label: string;
  helperText?: string;
  error?: boolean;
  disabled?: boolean;
}) => {
  const [input, setInput] = useState({
    text: value.join(', '),
    signature: value.join('|'),
  });
  const text =
    input.signature === value.join('|') ? input.text : value.join(', ');
  return (
    <TextField
      disabled={disabled}
      label={label}
      value={text}
      helperText={helperText}
      error={error}
      onChange={(e) => {
        const values = e.target.value.split(/[\s,]+/).filter(Boolean);
        setInput({ text: e.target.value, signature: values.join('|') });
        onChange(values);
      }}
    />
  );
};

const countSites = (domains: DomainRule[]) =>
  new Set(
    domains
      .map(({ name }) => name.trim().toLowerCase().replace(/\.$/, ''))
      .filter(Boolean),
  ).size;

export const SmartDnsProfileForm = ({
  value,
  activeProfile,
  onChange,
  checkedPreview = null,
  disabled,
  errors = {},
  canFilterAnswers = false,
  canWarmupCache = false,
  warmupAction,
  layout,
  layoutBusy,
  onLayoutChange,
}: {
  value: Profile;
  activeProfile?: Profile;
  onChange: (p: Profile) => void;
  checkedPreview?: DnsPreview | null;
  disabled: boolean;
  errors?: Record<string, string>;
  canFilterAnswers?: boolean;
  canWarmupCache?: boolean;
  warmupAction?: { onSave: () => void; disabled: boolean; saved: boolean };
  layout?: SmartDnsLayout;
  layoutBusy?: boolean;
  onLayoutChange?: (layout: SmartDnsLayout) => Promise<boolean>;
}) => {
  const { t } = useTranslation();
  const performanceHint = useId();
  const warmupDomains = value.performance?.cache_warmup_domains ?? [];
  const speedcheckDomains = value.performance?.speedcheck_domains ?? [];
  const globalSpeedcheck = value.performance?.fastest_ip === true;
  const speedcheckDisabled = disabled || globalSpeedcheck;
  const speedcheckPath = 'performance.speedcheck_domains';
  const [manual, setManual] = useState<Record<string, boolean>>({});
  const [categoryEditor, setCategoryEditor] = useState<{
    id: string;
    name: string;
  }>();
  const groups = groupSmartDnsUpstreams(
    layout ?? { version: 1, groups: [] },
    value.upstreams,
  );
  const checkLabels =
    checkedPreview &&
    new Map(
      value.upstreams.map(({ id }) => [
        id,
        smartDnsUpstreamCheckLabel(checkedPreview, id, t),
      ]),
    );
  const categoryRoutes = value.category_routes ?? [];
  const activeUpstreamIds = new Set(
    activeProfile?.upstreams.map(({ id }) => id),
  );
  const categorySpeedcheck = categoryRoutes.some((route) => route.enabled && route.tcp_443);
  const routedUpstreams = new Set(
    categoryRoutes
      .filter((route) => route.enabled)
      .flatMap((route) => route.upstreams),
  );
  const orphanedRoutes = categoryRoutes.filter(
    (route) => !groups.some((group) => group.id === route.id),
  );
  const hasNamedCategories = groups.length > 1;
  const categoryControlsDisabled = disabled || layoutBusy;
  const categoryName = categoryEditor?.name.trim() ?? '';
  const categoryNameTaken = layout?.groups.some(
    (group) =>
      group.id !== categoryEditor?.id &&
      group.name.toLowerCase() === categoryName.toLowerCase(),
  );
  const saveCategory = async () => {
    if (
      !categoryEditor ||
      !categoryName ||
      categoryNameTaken ||
      !layout ||
      !onLayoutChange
    )
      return;
    const groups = categoryEditor.id
      ? layout.groups.map((group) =>
          group.id === categoryEditor.id
            ? { ...group, name: categoryName }
            : group,
        )
      : [
          ...layout.groups,
          {
            id: newSupportSubmissionId().replace(/-/g, ''),
            name: categoryName,
            upstreams: [],
          },
        ];
    if (await onLayoutChange({ version: 1, groups }))
      setCategoryEditor(undefined);
  };
  const assignCategory = (upstreamId: string, categoryId: string) => {
    if (!layout || !onLayoutChange) return;
    void onLayoutChange(
      moveSmartDnsUpstream(layout, upstreamId, categoryId, [
        ...value.upstreams.map((server) => server.id),
        upstreamId,
      ]),
    );
  };
  const addResolver = (categoryId: string) => {
    const server = newUpstream(
      'dns_' + newSupportSubmissionId().replace(/-/g, '').slice(0, 12),
    );
    server.default = value.upstreams.length === 0;
    onChange({ ...value, upstreams: [...value.upstreams, server] });
    if (categoryId) assignCategory(server.id, categoryId);
  };
  const update = (i: number, patch: Partial<DnsUpstream>) =>
    onChange({
      ...value,
      upstreams: value.upstreams.map((s, n) =>
        n === i ? { ...s, ...patch } : s,
      ),
    });
  const setSpeedcheckDomains = (domains: DomainRule[]) =>
    onChange(withDnsSpeedcheckDomains(value, domains));
  const setWarmupDomains = (domains: string[]) =>
    onChange(withDnsCacheWarmupDomains(value, domains));
  const updateSpeedcheckDomain = (index: number, patch: Partial<DomainRule>) =>
    setSpeedcheckDomains(
      speedcheckDomains.map((domain, i) =>
        i === index ? { ...domain, ...patch } : domain,
      ),
    );
  const field = (path: string) => {
    const message =
      errors[path] ||
      Object.entries(errors).find(([key]) => key.startsWith(path + '.'))?.[1];
    return { error: Boolean(message), helperText: message };
  };
  const warmupError = field('performance.cache_warmup_domains').helperText;
  const categoryRouteEditor = (id: string, memberIds?: string[]) => {
    const index = categoryRoutes.findIndex((route) => route.id === id);
    return (
      <SmartDnsCategoryRouteEditor
        id={id}
        route={categoryRoutes[index]}
        routePath={`category_routes.${index}`}
        globalSpeedcheck={globalSpeedcheck}
        memberIds={memberIds}
        upstreams={value.upstreams}
        errors={errors}
        canFilterAnswers={canFilterAnswers}
        disabled={Boolean(categoryControlsDisabled)}
        atLimit={categoryRoutes.length >= MAX_DNS_CATEGORIES}
        onChange={(route) => onChange(withDnsCategoryRoute(value, id, route))}
        onRestrictSpeedcheck={() => onChange(restrictDnsSpeedcheckToCategory(value, id))}
      />
    );
  };
  return (
    <Box
      component="fieldset"
      disabled={disabled}
      sx={{ border: 0, p: 0, m: 0, minWidth: 0 }}
    >
      <Stack spacing={2}>
        <Stack direction="row" alignItems="center">
          <Typography variant="body2">
            {t('smartdns.form.short_intro')}
          </Typography>
          <InlineHelp title={t('smartdns.configure')}>
            <Stack spacing={2}>
              <Typography>{t('smartdns.form.intro')}</Typography>
              <Typography>{t('smartdns.form.default_hint')}</Typography>
              <Typography>{t('smartdns.form.preset_hint')}</Typography>
              <Typography>{t('smartdns.form.bootstrap_hint')}</Typography>
            </Stack>
          </InlineHelp>
        </Stack>
        <SmartDnsRegionalResolvers value={value} onChange={onChange} disabled={disabled} />
        <Accordion disableGutters>
          <AccordionSummary expandIcon={<ExpandMoreIcon />}>
            {t('smartdns.performance.title')}
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={2}>
              {(['cache', 'fastest_ip'] as const).map((key) => (
                <Box key={key}>
                  <FormControlLabel
                    disabled={
                      disabled ||
                      (key === 'fastest_ip' &&
                        !globalSpeedcheck &&
                        (speedcheckDomains.length > 0 || categorySpeedcheck))
                    }
                    control={
                      <Checkbox
                        checked={value.performance?.[key] === true}
                        onChange={(_, checked) =>
                          onChange(withDnsPerformance(value, key, checked))
                        }
                        slotProps={{
                          input: {
                            'aria-describedby': `${performanceHint}-${key}`,
                          },
                        }}
                      />
                    }
                    label={t(`smartdns.performance.${key}`)}
                  />
                  <Typography
                    component="p"
                    variant="caption"
                    color="text.secondary"
                    id={`${performanceHint}-${key}`}
                  >
                    {t(`smartdns.performance.${key}_hint`)}
                  </Typography>
                  {key === 'cache' && value.performance?.cache && (
                    <Stack spacing={2} sx={{ mt: 1.5 }}>
                      <TextField
                        select
                        size="small"
                        disabled={disabled}
                        id={`${performanceHint}-cache-size`}
                        label={t('smartdns.performance.cache_size')}
                        value={
                          value.performance.cache_size ?? DEFAULT_DNS_CACHE_SIZE
                        }
                        slotProps={{ select: { native: true } }}
                        sx={{ alignSelf: 'flex-start', minWidth: 160 }}
                        {...field('performance.cache_size')}
                        onChange={(event) => {
                          const size = DNS_CACHE_SIZES.find(
                            (option) => String(option) === event.target.value,
                          );
                          if (size !== undefined)
                            onChange(withDnsCacheSize(value, size));
                        }}
                      >
                        {DNS_CACHE_SIZES.map((size) => (
                          <option key={size} value={size}>
                            {size}
                          </option>
                        ))}
                      </TextField>
                      {canWarmupCache && (
                        <Stack
                          spacing={1}
                          role="group"
                          aria-labelledby={`${performanceHint}-warmup`}
                        >
                          <Typography
                            id={`${performanceHint}-warmup`}
                            variant="subtitle2"
                          >
                            {t('smartdns.performance.cache_warmup_domains')}
                          </Typography>
                          <Typography variant="caption" color="text.secondary">
                            {t('smartdns.performance.cache_warmup_hint')}
                          </Typography>
                          {warmupError && (
                            <Alert severity="error">{warmupError}</Alert>
                          )}
                          {warmupDomains.map((domain, index) => (
                            <Stack
                              key={index}
                              direction={{ xs: 'column', sm: 'row' }}
                              spacing={1}
                              alignItems={{ xs: 'flex-start', sm: 'center' }}
                            >
                              <TextField
                                size="small"
                                disabled={disabled}
                                label={t('smartdns.form.domain')}
                                placeholder="cdn.example.org"
                                slotProps={{ htmlInput: { maxLength: 254 } }}
                                value={domain}
                                onChange={(event) =>
                                  setWarmupDomains(
                                    warmupDomains.map((name, i) =>
                                      i === index ? event.target.value : name,
                                    ),
                                  )
                                }
                              />
                              <Button
                                size="small"
                                disabled={disabled}
                                onClick={() =>
                                  setWarmupDomains(
                                    warmupDomains.filter((_, i) => i !== index),
                                  )
                                }
                              >
                                {t('smartdns.performance.cache_warmup_remove')}
                              </Button>
                            </Stack>
                          ))}
                          <Button
                            size="small"
                            disabled={
                              disabled ||
                              warmupDomains.length >= MAX_DNS_CACHE_WARMUP_DOMAINS
                            }
                            sx={{ alignSelf: 'flex-start' }}
                            onClick={() => setWarmupDomains([...warmupDomains, ''])}
                          >
                            {t('smartdns.performance.cache_warmup_add')}
                          </Button>
                          {warmupAction && (
                            <>
                              <Button
                                size="small"
                                disabled={disabled || warmupAction.disabled}
                                sx={{ alignSelf: 'flex-start' }}
                                onClick={warmupAction.onSave}
                              >
                                {t('smartdns.performance.cache_warmup_save')}
                              </Button>
                              {warmupAction.saved && (
                                <Typography variant="caption" role="status">
                                  {t('smartdns.performance.cache_warmup_saved')}
                                </Typography>
                              )}
                            </>
                          )}
                        </Stack>
                      )}
                    </Stack>
                  )}
                </Box>
              ))}
              <Stack spacing={1}>
                <Typography variant="subtitle2">
                  {t('smartdns.performance.speedcheck_domains')}
                </Typography>
                <Typography variant="caption" color="text.secondary">
                  {t(
                    globalSpeedcheck
                      ? 'smartdns.performance.speedcheck_disable_global'
                      : speedcheckDomains.length > 0
                        ? 'smartdns.performance.speedcheck_clear_domains'
                        : 'smartdns.performance.speedcheck_domains_hint',
                  )}
                </Typography>
                {errors[speedcheckPath] && (
                  <Alert severity="error">{errors[speedcheckPath]}</Alert>
                )}
                {speedcheckDomains.map((domain, index) => (
                  <Stack key={index} spacing={0.5}>
                    <TextField
                      disabled={speedcheckDisabled}
                      size="small"
                      label={t('smartdns.form.domain')}
                      placeholder="example.org"
                      value={domain.name}
                      onChange={(event) =>
                        updateSpeedcheckDomain(index, {
                          name: event.target.value,
                        })
                      }
                      {...field(`${speedcheckPath}.${index}`)}
                    />
                    <Stack direction="row" flexWrap="wrap" alignItems="center">
                      <FormControlLabel
                        disabled={speedcheckDisabled}
                        control={
                          <Checkbox
                            checked={domain.include_subdomains}
                            onChange={(_, checked) =>
                              updateSpeedcheckDomain(index, {
                                include_subdomains: checked,
                              })
                            }
                          />
                        }
                        label={t('smartdns.form.subdomains')}
                      />
                      <Button
                        disabled={speedcheckDisabled}
                        size="small"
                        onClick={() =>
                          setSpeedcheckDomains(
                            speedcheckDomains.filter((_, i) => i !== index),
                          )
                        }
                      >
                        {t('smartdns.performance.speedcheck_remove_domain')}
                      </Button>
                    </Stack>
                  </Stack>
                ))}
                {speedcheckDomains.length >= MAX_DNS_SPEEDCHECK_DOMAINS && (
                  <Typography variant="caption" color="text.secondary">
                    {t('smartdns.performance.speedcheck_limit')}
                  </Typography>
                )}
                <Button
                  disabled={
                    speedcheckDisabled ||
                    speedcheckDomains.length >= MAX_DNS_SPEEDCHECK_DOMAINS
                  }
                  size="small"
                  sx={{ alignSelf: 'flex-start' }}
                  onClick={() =>
                    setSpeedcheckDomains([
                      ...speedcheckDomains,
                      { name: '', include_subdomains: false },
                    ])
                  }
                >
                  {t('smartdns.performance.speedcheck_add_domain')}
                </Button>
              </Stack>
            </Stack>
          </AccordionDetails>
        </Accordion>
        {errors['upstreams.default'] && (
          <Alert severity="info">{t('smartdns.form.default_needed')}</Alert>
        )}
        {layout && onLayoutChange && (
          <Button
            size="small"
            sx={{ alignSelf: 'flex-start' }}
            disabled={
              categoryControlsDisabled ||
              layout.groups.length >= MAX_DNS_CATEGORIES
            }
            onClick={() => setCategoryEditor({ id: '', name: '' })}
          >
            {t('smartdns.categories.add')}
          </Button>
        )}
        {groups.map((group) => {
          if (hasNamedCategories && !group.id && !group.upstreams.length)
            return null;
          const resolvers = group.upstreams.map(({ server: s, index: i }) => (
            <Accordion disableGutters key={s.id} defaultExpanded={!s.address}>
              <AccordionSummary expandIcon={<ExpandMoreIcon />}>
                <Stack component="span" spacing={0.25}>
                  <Typography component="span" sx={{ overflowWrap: 'anywhere' }}>
                    {s.label || s.address || `DNS ${i + 1}`} ·{' '}
                    {s.protocol.toUpperCase()}
                    {s.default ? ` · ${t('smartdns.form.default')}` : ''}
                    {s.domains.length
                      ? ` · ${s.domains.length} ${t('smartdns.form.site_count')}`
                      : ''}
                  </Typography>
                  {checkLabels?.get(s.id) && (
                    <Typography
                      component="span"
                      variant="caption"
                      color="text.secondary"
                    >
                      {checkLabels.get(s.id)}
                    </Typography>
                  )}
                </Stack>
              </AccordionSummary>
              <AccordionDetails>
                <Stack spacing={2}>
                  <Typography component="h3" variant="subtitle1">
                    DNS {i + 1}
                  </Typography>
                  {layout && onLayoutChange && layout.groups.length > 0 && (
                    <TextField
                      disabled={categoryControlsDisabled}
                      select
                      fullWidth
                      label={t('smartdns.categories.field')}
                      value={group.id}
                      slotProps={{
                        inputLabel: { shrink: true },
                        select: { displayEmpty: true },
                      }}
                      onChange={(e) => assignCategory(s.id, e.target.value)}
                    >
                      <MenuItem value="">
                        {t('smartdns.categories.uncategorized')}
                      </MenuItem>
                      {layout.groups.map((category) => (
                        <MenuItem value={category.id} key={category.id}>
                          {category.name}
                        </MenuItem>
                      ))}
                    </TextField>
                  )}
                  <TextField
                    disabled={disabled}
                    select
                    fullWidth
                    label={t('smartdns.form.preset')}
                    value={selectedDnsPreset(s, manual[s.id] === true)}
                    onChange={(e) => {
                      setManual((v) => ({
                        ...v,
                        [s.id]: e.target.value === 'custom',
                      }));
                      if (e.target.value !== 'custom')
                        update(i, applyDnsPreset(s, e.target.value));
                    }}
                  >
                    <MenuItem value="custom">
                      {t('smartdns.form.custom')}
                    </MenuItem>
                    {DNS_PRESETS.map((p) => (
                      <MenuItem value={p.id} key={p.id}>
                        {p.label}
                      </MenuItem>
                    ))}
                  </TextField>
                  <TextField
                    disabled={disabled}
                    label={t('smartdns.form.label')}
                    value={s.label}
                    onChange={(e) => update(i, { label: e.target.value })}
                    {...field(`upstreams.${i}.label`)}
                    slotProps={{ htmlInput: { maxLength: 80 } }}
                  />
                  <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
                    <FieldHelp
                      title={t('smartdns.form.protocol')}
                      hint={t('smartdns.form.protocol_hint')}
                    >
                      <TextField
                        disabled={disabled}
                        select
                        fullWidth
                        label={t('smartdns.form.protocol')}
                        value={s.protocol}
                        onChange={(e) => {
                          const protocol = e.target
                            .value as DnsUpstream['protocol'];
                          update(i, {
                            protocol,
                            port:
                              protocol === 'doh'
                                ? 443
                                : protocol === 'dot'
                                  ? 853
                                  : 53,
                            tls_name: ['doh', 'dot'].includes(protocol)
                              ? s.tls_name
                              : '',
                            url: protocol === 'doh' ? s.url : '',
                          });
                        }}
                      >
                        {['udp', 'tcp', 'dot', 'doh'].map((p) => (
                          <MenuItem key={p} value={p}>
                            {p.toUpperCase()}
                          </MenuItem>
                        ))}
                      </TextField>
                    </FieldHelp>
                    <FieldHelp
                      title={t('smartdns.form.port')}
                      hint={t('smartdns.form.port_hint')}
                    >
                      <TextField
                        disabled={disabled}
                        fullWidth
                        label={t('smartdns.form.port')}
                        type="number"
                        value={s.port || ''}
                        onChange={(e) =>
                          update(i, { port: Number(e.target.value) })
                        }
                        {...field(`upstreams.${i}.port`)}
                      />
                    </FieldHelp>
                  </Stack>
                  <FieldHelp
                    title={t('smartdns.form.address')}
                    hint={t('smartdns.form.address_hint')}
                  >
                    <TextField
                      disabled={disabled}
                      label={t('smartdns.form.address')}
                      value={s.address}
                      onChange={(e) => update(i, { address: e.target.value })}
                      {...field(`upstreams.${i}.address`)}
                    />
                  </FieldHelp>
                  <Stack direction="row" alignItems="center">
                    <FormControlLabel
                      control={
                        <Checkbox
                          disabled={disabled}
                          checked={s.default}
                          onChange={(_, v) => update(i, { default: v })}
                        />
                      }
                      label={t('smartdns.form.default')}
                    />
                    <InlineHelp title={t('smartdns.form.default')}>
                      <Typography>{t('smartdns.form.default_hint')}</Typography>
                    </InlineHelp>
                  </Stack>
                  <Stack direction="row" alignItems="center">
                    <Typography variant="subtitle2">
                      {t('smartdns.form.sites')}
                    </Typography>
                    <InlineHelp title={t('smartdns.form.sites')}>
                      <Typography>{t('smartdns.form.sites_hint')}</Typography>
                    </InlineHelp>
                  </Stack>
                  {s.domains.map((d, j) => (
                    <Stack key={j} spacing={1}>
                      <TextField
                        disabled={disabled}
                        label={t('smartdns.form.domain')}
                        value={d.name}
                        onChange={(e) =>
                          update(i, {
                            domains: s.domains.map((v, n) =>
                              n === j ? { ...v, name: e.target.value } : v,
                            ),
                          })
                        }
                        {...field(`upstreams.${i}.domains.${j}.name`)}
                      />
                      <Stack
                        direction="row"
                        flexWrap="wrap"
                        alignItems="center"
                      >
                        <FormControlLabel
                          control={
                            <Checkbox
                              disabled={disabled}
                              checked={d.include_subdomains}
                              onChange={(_, v) =>
                                update(i, {
                                  domains: s.domains.map((x, n) =>
                                    n === j
                                      ? { ...x, include_subdomains: v }
                                      : x,
                                  ),
                                })
                              }
                            />
                          }
                          label={t('smartdns.form.subdomains')}
                        />
                        <Button
                          disabled={disabled}
                          size="small"
                          onClick={() =>
                            update(i, {
                              domains: s.domains.filter((_, n) => n !== j),
                            })
                          }
                        >
                          {t('smartdns.form.remove_site')}
                        </Button>
                      </Stack>
                    </Stack>
                  ))}
                  <Button
                    disabled={
                      disabled ||
                      value.upstreams.reduce(
                        (n, v) => n + v.domains.length,
                        0,
                      ) >= 256
                    }
                    onClick={() =>
                      onChange(
                        withDomain(value, i, {
                          name: '',
                          include_subdomains: false,
                        }),
                      )
                    }
                  >
                    {t('smartdns.form.add_site')}
                  </Button>
                  <Accordion
                    disabled={disabled}
                    disableGutters
                    defaultExpanded={
                      !!Object.keys(errors).find(
                        (k) =>
                          k.startsWith(`upstreams.${i}.tls`) ||
                          k.startsWith(`upstreams.${i}.bootstrap`) ||
                          k.startsWith(`upstreams.${i}.url`),
                      )
                    }
                  >
                    <AccordionSummary expandIcon={<ExpandMoreIcon />}>
                      {t('smartdns.form.connection')}
                    </AccordionSummary>
                    <AccordionDetails>
                      <Stack spacing={2}>
                        {['dot', 'doh'].includes(s.protocol) && (
                          <FieldHelp
                            title={t('smartdns.form.tls_name')}
                            hint={t('smartdns.form.tls_hint')}
                          >
                            <TextField
                              disabled={disabled}
                              required
                              label={t('smartdns.form.tls_name')}
                              value={s.tls_name}
                              onChange={(e) =>
                                update(i, { tls_name: e.target.value })
                              }
                              {...field(`upstreams.${i}.tls_name`)}
                            />
                          </FieldHelp>
                        )}
                        {s.protocol === 'doh' && (
                          <TextField
                            disabled={disabled}
                            required
                            label="DoH URL"
                            value={s.url}
                            onChange={(e) => update(i, { url: e.target.value })}
                            {...field(`upstreams.${i}.url`)}
                            slotProps={{ htmlInput: { maxLength: 2048 } }}
                          />
                        )}
                        <FieldHelp
                          title={t('smartdns.form.bootstrap')}
                          hint={t('smartdns.form.bootstrap_hint')}
                        >
                          <AddressListField
                            disabled={disabled}
                            label={t('smartdns.form.bootstrap')}
                            value={s.bootstrap}
                            onChange={(bootstrap) => update(i, { bootstrap })}
                            {...field(`upstreams.${i}.bootstrap`)}
                            helperText={
                              field(`upstreams.${i}.bootstrap`).helperText
                            }
                          />
                        </FieldHelp>
                      </Stack>
                    </AccordionDetails>
                  </Accordion>
                  <Button
                    disabled={disabled || routedUpstreams.has(s.id)}
                    color="error"
                    size="small"
                    onClick={() => onChange(withoutDnsUpstream(value, s.id))}
                  >
                    {t('smartdns.form.remove_dns')}
                  </Button>
                  {routedUpstreams.has(s.id) && (
                    <Typography variant="caption" color="text.secondary">
                      {t('smartdns.category_routes.remove_dns_hint')}
                    </Typography>
                  )}
                </Stack>
              </AccordionDetails>
            </Accordion>
          ));
          const content = (
            <Stack spacing={2}>
              {resolvers}
              <Button
                disabled={
                  disabled ||
                  value.upstreams.length >= 32 ||
                  (group.id !== '' && layoutBusy)
                }
                onClick={() => addResolver(group.id)}
              >
                {t('smartdns.form.add_dns')}
              </Button>
            </Stack>
          );
          if (!group.id) {
            return groups.length === 1 ? (
              <Box key="uncategorized">{content}</Box>
            ) : (
              <Accordion disableGutters defaultExpanded key="uncategorized">
                <AccordionSummary expandIcon={<ExpandMoreIcon />}>
                  {t('smartdns.categories.uncategorized')}
                </AccordionSummary>
                <AccordionDetails>{content}</AccordionDetails>
              </Accordion>
            );
          }
          const routeIndex = categoryRoutes.findIndex(
            (route) => route.id === group.id,
          );
          const sites = countSites([
            ...group.upstreams.flatMap(({ server }) => server.domains),
            ...(categoryRoutes[routeIndex]?.domains ?? []),
          ]);
          const activeRoute = activeProfile?.category_routes?.find(
            (route) => route.id === group.id && route.enabled,
          );
          const activeSites = countSites(activeRoute?.domains ?? []);
          const activeServers = activeRoute?.upstreams ?? [];
          const showActiveCount =
            activeSites > 0 &&
            activeServers.length > 0 &&
            activeServers.every((id) => activeUpstreamIds.has(id));
          const invalid =
            group.upstreams.some(({ index }) =>
              Object.keys(errors).some((field) =>
                field.startsWith(`upstreams.${index}.`),
              ),
            ) ||
            Object.keys(errors).some((field) =>
              field.startsWith(`category_routes.${routeIndex}.`),
            );
          return (
            <Accordion
              disableGutters
              key={group.id}
              defaultExpanded={group.upstreams.length === 0 || invalid}
            >
              <AccordionSummary expandIcon={<ExpandMoreIcon />}>
                <Stack component="span">
                  <Typography
                    component="span"
                    color={invalid ? 'error' : undefined}
                    sx={{ overflowWrap: 'anywhere' }}
                  >
                    {group.name}
                  </Typography>
                  <Typography
                    component="span"
                    variant="caption"
                    color="text.secondary"
                  >
                    {t('smartdns.categories.draft_count')} ·{' '}
                    {group.upstreams.length} DNS · {sites}{' '}
                    {t('smartdns.form.site_count')}
                  </Typography>
                  {showActiveCount && (
                    <Typography
                      component="span"
                      variant="caption"
                      color="text.secondary"
                    >
                      {t('smartdns.categories.active_count')} ·{' '}
                      {activeServers.length} DNS · {activeSites}{' '}
                      {t('smartdns.form.site_count')}
                    </Typography>
                  )}
                </Stack>
              </AccordionSummary>
              <AccordionDetails>
                <Stack spacing={2}>
                  {content}
                  {categoryRouteEditor(
                    group.id,
                    group.upstreams.map(({ server }) => server.id),
                  )}
                  <Stack direction="row" flexWrap="wrap">
                    <Button
                      size="small"
                      disabled={categoryControlsDisabled}
                      onClick={() =>
                        setCategoryEditor({ id: group.id, name: group.name })
                      }
                    >
                      {t('smartdns.categories.rename')}
                    </Button>
                    <Button
                      size="small"
                      disabled={categoryControlsDisabled}
                      onClick={() => {
                        if (layout && onLayoutChange)
                          void onLayoutChange({
                            version: 1,
                            groups: layout.groups.filter(
                              (category) => category.id !== group.id,
                            ),
                          });
                      }}
                    >
                      {t('smartdns.categories.remove')}
                    </Button>
                  </Stack>
                </Stack>
              </AccordionDetails>
            </Accordion>
          );
        })}
        {orphanedRoutes.map((route) => (
          <Accordion key={route.id} disableGutters defaultExpanded>
            <AccordionSummary expandIcon={<ExpandMoreIcon />}>
              {t('smartdns.category_routes.orphan')}
            </AccordionSummary>
            <AccordionDetails>{categoryRouteEditor(route.id)}</AccordionDetails>
          </Accordion>
        ))}
        <Dialog
          open={Boolean(categoryEditor)}
          onClose={() => {
            if (!layoutBusy) setCategoryEditor(undefined);
          }}
          aria-labelledby="smartdns-category-title"
        >
          <Box
            component="form"
            onSubmit={(event) => {
              event.preventDefault();
              if (!categoryControlsDisabled) void saveCategory();
            }}
          >
            <DialogTitle id="smartdns-category-title">
              {t(
                categoryEditor?.id
                  ? 'smartdns.categories.rename'
                  : 'smartdns.categories.add',
              )}
            </DialogTitle>
            <DialogContent>
              <TextField
                autoFocus
                fullWidth
                margin="dense"
                required
                disabled={categoryControlsDisabled}
                label={t('smartdns.categories.name')}
                value={categoryEditor?.name ?? ''}
                error={Boolean(categoryNameTaken)}
                helperText={
                  categoryNameTaken
                    ? t('smartdns.categories.name_used')
                    : undefined
                }
                slotProps={{ htmlInput: { maxLength: 60 } }}
                onChange={(event) => {
                  if (categoryEditor)
                    setCategoryEditor({
                      ...categoryEditor,
                      name: event.target.value,
                    });
                }}
              />
            </DialogContent>
            <DialogActions>
              <Button
                disabled={layoutBusy}
                onClick={() => setCategoryEditor(undefined)}
              >
                {t('smartdns.categories.cancel')}
              </Button>
              <Button
                type="submit"
                disabled={
                  categoryControlsDisabled || !categoryName || categoryNameTaken
                }
              >
                {t('smartdns.categories.save')}
              </Button>
            </DialogActions>
          </Box>
        </Dialog>
        <Accordion
          key={hasNamedCategories ? 'categorized-records' : 'records'}
          disableGutters
          defaultExpanded={!hasNamedCategories}
        >
          <AccordionSummary expandIcon={<ExpandMoreIcon />}>
            {t('smartdns.form.records')}
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={2}>
              <Typography variant="body2">
                {t('smartdns.form.records_hint')}
              </Typography>
              {value.records.map((r, i) => {
                const updateRecord = (patch: Partial<typeof r>) =>
                  onChange({
                    ...value,
                    records: value.records.map((v, n) =>
                      n === i ? { ...v, ...patch } : v,
                    ),
                  });
                return (
                  <Accordion
                    disableGutters
                    key={i}
                    defaultExpanded={
                      !r.name ||
                      Object.keys(errors).some((k) =>
                        k.startsWith(`records.${i}.`),
                      )
                    }
                  >
                    <AccordionSummary expandIcon={<ExpandMoreIcon />}>
                      <Typography sx={{ overflowWrap: 'anywhere' }}>
                        {r.name || t('smartdns.form.add_record')}
                        {r.addresses.length
                          ? ` → ${r.addresses.join(', ')}`
                          : ''}
                      </Typography>
                    </AccordionSummary>
                    <AccordionDetails>
                      <Stack spacing={2}>
                        <TextField
                          disabled={disabled}
                          label={t('smartdns.form.domain')}
                          value={r.name}
                          onChange={(e) =>
                            updateRecord({ name: e.target.value })
                          }
                          {...field(`records.${i}.name`)}
                        />
                        <FieldHelp
                          title={t('smartdns.form.addresses')}
                          hint={t('smartdns.form.records_hint')}
                        >
                          <AddressListField
                            disabled={disabled}
                            label={t('smartdns.form.addresses')}
                            value={r.addresses}
                            onChange={(addresses) =>
                              updateRecord({ addresses })
                            }
                            {...field(`records.${i}.addresses`)}
                          />
                        </FieldHelp>
                        <FormControlLabel
                          control={
                            <Checkbox
                              disabled={disabled}
                              checked={r.include_subdomains}
                              onChange={(_, v) =>
                                updateRecord({ include_subdomains: v })
                              }
                            />
                          }
                          label={t('smartdns.form.subdomains')}
                        />
                        <TextField
                          disabled={disabled}
                          type="date"
                          label={t('smartdns.form.checked_at')}
                          value={r.checked_at || ''}
                          onChange={(e) =>
                            updateRecord({ checked_at: e.target.value || null })
                          }
                          slotProps={{ inputLabel: { shrink: true } }}
                          {...field(`records.${i}.checked_at`)}
                        />
                        <Button
                          disabled={disabled}
                          size="small"
                          color="error"
                          onClick={() =>
                            onChange({
                              ...value,
                              records: value.records.filter((_, n) => n !== i),
                            })
                          }
                        >
                          {t('smartdns.form.remove_record')}
                        </Button>
                      </Stack>
                    </AccordionDetails>
                  </Accordion>
                );
              })}
              <Button
                sx={{ alignSelf: 'flex-start' }}
                disabled={disabled || value.records.length >= 64}
                onClick={() =>
                  onChange({
                    ...value,
                    records: [
                      ...value.records,
                      {
                        name: '',
                        include_subdomains: false,
                        addresses: [],
                        checked_at: null,
                      },
                    ],
                  })
                }
              >
                {t('smartdns.form.add_record')}
              </Button>
            </Stack>
          </AccordionDetails>
        </Accordion>
      </Stack>
    </Box>
  );
};

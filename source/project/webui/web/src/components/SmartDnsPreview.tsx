import { useEffect, useRef } from 'react';
import ExpandMoreIcon from '@mui/icons-material/ExpandMore';
import {
  Accordion,
  AccordionDetails,
  AccordionSummary,
  Alert,
  Button,
  Stack,
  TextField,
  Typography,
} from '@mui/material';

import type { SmartDnsLayout } from '@/api/smartDnsLayout';
import type { DnsPreview, Profile } from '@/api/smartDnsProfile';

import { InlineHelp } from '@/components/InlineHelp';
import { SmartDnsGroupHealth } from '@/components/SmartDnsGroupHealth';
import { SmartDnsIpSetPlan } from '@/components/SmartDnsIpSetPlan';
import { smartDnsUpstreamCheckLabel } from '@/components/smartDnsUpstreamCheck';

import { useTranslation } from '@/hooks/useTranslation';

export const SmartDnsPreview = ({
  preview,
  profile,
  layout,
  onApply,
  disabled,
  liveEdit = false,
}: {
  preview: DnsPreview;
  profile: Profile;
  layout?: SmartDnsLayout;
  onApply: VoidFunction;
  disabled: boolean;
  liveEdit?: boolean;
}) => {
  const { t } = useTranslation();
  const checks = Array.isArray(preview.checks) ? preview.checks : [];
  const upstreamChecks = profile.upstreams.flatMap((server) => {
    const label = smartDnsUpstreamCheckLabel(preview, server.id, t);
    return label ? [{ server, label }] : [];
  });
  const selectedChecks = checks.filter(
    (check) => check?.selected_domain && check.name,
  );
  const readiness = checks.find(
    (check) => check?.stage === 'profile' && check.name === 'example.com',
  );
  const describeFamilies = ({
    A,
    AAAA,
  }: NonNullable<DnsPreview['checks'][number]['family_status']>) =>
    `IPv4 · ${t(`smartdns.preview.family.${A}`)}, IPv6 · ${t(`smartdns.preview.family.${AAAA}`)}`;
  const heading = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    heading.current?.focus();
  }, [preview.id]);
  return (
    <Stack spacing={2}>
      <Typography component="h3" variant="h6" ref={heading} tabIndex={-1}>
        {t('smartdns.preview.title')}
      </Typography>
      <Stack direction="row" alignItems="center">
        <Typography variant="body2">
          {t(
            liveEdit
              ? 'smartdns.live.preview_ready'
              : preview.dns_answered === true
                ? 'smartdns.preview.checked'
                : 'smartdns.preview.configuration_checked',
          )}
        </Typography>
        <InlineHelp title={t('smartdns.preview.details')}>
          <Stack spacing={2}>
            <Typography>
              {t(
                liveEdit
                  ? 'smartdns.live.preview_scope'
                  : 'smartdns.preview.scope',
              )}
            </Typography>
            {!liveEdit && (
              <Typography>{t('smartdns.preview.change')}</Typography>
            )}
          </Stack>
        </InlineHelp>
      </Stack>
      <Typography variant="body2">
        {t('smartdns.form.default')}:{' '}
        {profile.upstreams
          .filter((s) => s.default)
          .map((s) => s.label || s.address)
          .join(', ')}
      </Typography>
      {preview.groups.map((g, i) => (
        <Typography variant="body2" key={i} sx={{ overflowWrap: 'anywhere' }}>
          {g.domain}
          {g.include_subdomains ? ' + *' : ''} →{' '}
          {g.servers
            .map((id) => {
              const s = profile.upstreams.find((s) => s.id === id);
              return s?.label || s?.address || id;
            })
            .join(', ')}
        </Typography>
      ))}
      {preview.overlaps.length > 0 && (
        <Alert severity="info">
          {t('smartdns.preview.overlap')}{' '}
          {preview.overlaps
            .map((v) => `${v.record} → ${v.dns_domain}`)
            .join('; ')}
        </Alert>
      )}
      <SmartDnsGroupHealth preview={preview} profile={profile} layout={layout} />
      <SmartDnsIpSetPlan key={preview.id} preview={preview} profile={profile} layout={layout} />
      {upstreamChecks.length > 0 && (
        <Accordion disableGutters>
          <AccordionSummary expandIcon={<ExpandMoreIcon />}>
            {t('smartdns.preview.upstream_checks')}
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={0.75}>
              <Typography variant="caption" color="text.secondary">
                {t('smartdns.preview.upstream_checks_hint')}
              </Typography>
              {upstreamChecks.map(({ server, label }) => (
                <Typography
                  key={server.id}
                  variant="body2"
                  sx={{ overflowWrap: 'anywhere' }}
                >
                  {server.label || server.address} · {label}
                </Typography>
              ))}
            </Stack>
          </AccordionDetails>
        </Accordion>
      )}
      {selectedChecks.length > 0 && (
        <Accordion disableGutters>
          <AccordionSummary expandIcon={<ExpandMoreIcon />}>
            {t('smartdns.preview.selected_checks')}
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={0.75}>
              <Typography variant="caption" color="text.secondary">
                {t('smartdns.preview.selected_checks_hint')}
              </Typography>
              {selectedChecks.map((check) => (
                <Typography
                  key={check.name}
                  variant="body2"
                  sx={{ overflowWrap: 'anywhere' }}
                >
                  {check.name} ·{' '}
                  {check.family_status
                    ? describeFamilies(check.family_status)
                    : t(
                        `smartdns.preview.family.${check.code === 'timed_out' ? 'timeout' : 'not_checked'}`,
                      )}
                  {typeof check.response_ms === 'number' &&
                    ` · ${check.response_ms} ${t('smartdns.preview.milliseconds')}`}
                </Typography>
              ))}
            </Stack>
          </AccordionDetails>
        </Accordion>
      )}
      <Accordion disableGutters>
        <AccordionSummary expandIcon={<ExpandMoreIcon />}>
          {t('smartdns.preview.config')}
        </AccordionSummary>
        <AccordionDetails>
          <TextField
            fullWidth
            multiline
            minRows={8}
            maxRows={18}
            value={preview.config}
            slotProps={{
              input: { readOnly: true },
              htmlInput: { 'aria-label': t('smartdns.preview.config') },
            }}
            sx={{ '& textarea': { fontFamily: 'monospace', fontSize: 12 } }}
          />
        </AccordionDetails>
      </Accordion>
      {preview.dns_answered !== true && (
        <Alert severity="warning">
          {t('smartdns.preview.no_dns_answer')}
          {readiness?.family_status && (
            <Typography variant="body2">
              {describeFamilies(readiness.family_status)}
            </Typography>
          )}
        </Alert>
      )}
      <Button
        variant="contained"
        disabled={disabled || preview.dns_answered !== true}
        onClick={onApply}
      >
        {t(liveEdit ? 'smartdns.live.apply' : 'smartdns.connect')}
      </Button>
    </Stack>
  );
};

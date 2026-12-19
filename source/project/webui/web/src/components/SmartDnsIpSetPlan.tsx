import { useState } from 'react';
import ExpandMoreIcon from '@mui/icons-material/ExpandMore';
import {
  Accordion,
  AccordionDetails,
  AccordionSummary,
  Alert,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';

import { dnsIpSetPlan, type ListTarget } from '@/api/smartDnsIpSetPlan';
import type { SmartDnsLayout } from '@/api/smartDnsLayout';
import type { DnsPreview, Profile } from '@/api/smartDnsProfile';

import { useTranslation } from '@/hooks/useTranslation';

/** A read-only interpretation of the checked profile. No command, draft or file writes. */
export const SmartDnsIpSetPlan = ({
  preview,
  profile,
  layout,
}: {
  preview: DnsPreview;
  profile: Profile;
  layout?: SmartDnsLayout;
}) => {
  const { t } = useTranslation();
  const [selected, setSelected] = useState('');
  const [target, setTarget] = useState<ListTarget>('include');
  const routes = profile.category_routes?.filter(
    (route) => route.enabled && route.domains.length,
  );
  if (!routes?.length) return null;
  const id = selected || routes[0].id;
  const plan = dnsIpSetPlan(preview, profile, id, target);
  if (!plan) return null;
  return (
    <Accordion disableGutters>
      <AccordionSummary expandIcon={<ExpandMoreIcon />}>
        {t('smartdns.preview.ip_plan.title')}
      </AccordionSummary>
      <AccordionDetails>
        <Stack spacing={1.5} sx={{ overflowWrap: 'anywhere' }}>
          <Typography variant="body2">
            {t('smartdns.preview.ip_plan.scope')}
          </Typography>
          <Stack direction={{ xs: 'column', md: 'row' }} gap={1.5}>
            <TextField
              select
              size="small"
              fullWidth
              label={t('smartdns.preview.ip_plan.group')}
              value={id}
              onChange={(event) => setSelected(event.target.value)}
            >
              {routes.map((route) => (
                <MenuItem key={route.id} value={route.id}>
                  {layout?.groups.find((group) => group.id === route.id)
                    ?.name || route.domains[0].name}
                </MenuItem>
              ))}
            </TextField>
            <TextField
              select
              size="small"
              fullWidth
              label={t('smartdns.preview.ip_plan.target')}
              value={target}
              onChange={(event) =>
                setTarget(
                  event.target.value === 'exclude' ? 'exclude' : 'include',
                )
              }
            >
              <MenuItem value="include">
                {t('smartdns.preview.ip_plan.include')}
              </MenuItem>
              <MenuItem value="exclude">
                {t('smartdns.preview.ip_plan.exclude')}
              </MenuItem>
            </TextField>
          </Stack>
          <Typography variant="body2" color="text.secondary">
            {t(`smartdns.preview.ip_plan.${plan.target}_hint`)}
          </Typography>
          <Typography variant="subtitle2">
            {t('smartdns.preview.ip_plan.counts', {
              ipv4: plan.ipv4.length,
              ipv6: plan.ipv6.length,
              unchecked: plan.unchecked,
            })}
          </Typography>
          {plan.shared.length > 0 && (
            <Alert severity="warning">
              {t('smartdns.preview.ip_plan.shared')}
              {plan.shared.map(({ ip, names }) => (
                <Typography key={ip} variant="body2">
                  {ip} · {names.join(', ')}
                </Typography>
              ))}
            </Alert>
          )}
          {plan.rows.map((row) => (
            <Stack key={row.name}>
              <Typography variant="body2" fontWeight={600}>
                {row.name}
                {row.subdomains &&
                  ' · ' + t('smartdns.preview.ip_plan.subdomains')}
              </Typography>
              {row.A.state === 'not_checked' &&
              row.AAAA.state === 'not_checked' ? (
                <Typography variant="body2" color="text.secondary">
                  {t('smartdns.preview.ip_plan.unchecked')}
                </Typography>
              ) : (
                (['A', 'AAAA'] as const).map((family) => {
                  const { addresses, state, ttlSeconds } = row[family];
                  return (
                    <Typography key={family} variant="body2">
                      {family} ·{' '}
                      {addresses.length
                        ? addresses.map((ip) => {
                            const ttl = ttlSeconds[ip];
                            return ttl > 0
                              ? t('smartdns.preview.ip_plan.address_ttl', { ip, ttl })
                              : ip;
                          }).join(', ')
                        : state === 'inconsistent' || state === 'suppressed'
                          ? t(`smartdns.preview.ip_plan.${state}`)
                          : t(`smartdns.preview.family.${state}`)}
                    </Typography>
                  );
                })
              )}
            </Stack>
          ))}
        </Stack>
      </AccordionDetails>
    </Accordion>
  );
};

import { Stack, Typography } from '@mui/material';

import type { SmartDnsLayout } from '@/api/smartDnsLayout';
import {
  dnsGroupResults,
  type DnsPreview,
  type Profile,
} from '@/api/smartDnsProfile';

import { useTranslation } from '@/hooks/useTranslation';

export const SmartDnsGroupHealth = ({
  preview,
  profile,
  layout,
}: {
  preview: DnsPreview;
  profile: Profile;
  layout?: SmartDnsLayout;
}) => {
  const { t } = useTranslation();
  const groups = dnsGroupResults(preview, profile);
  if (!groups.length) return null;
  return (
    <Stack spacing={0.75}>
      <Typography component="h4" variant="subtitle2">
        {t('smartdns.preview.group_checks')}
      </Typography>
      <Typography variant="caption" color="text.secondary">
        {t('smartdns.preview.group_checks_hint')}
      </Typography>
      <Stack component="ul" spacing={0.75} sx={{ p: 0 }}>
        {groups.map(({ id, domains, state, answered, failed, unchecked }) => {
          const name = layout?.groups.find((group) => group.id === id)?.name;
          const domainLabel =
            (domains[0] || id) +
            (domains.length > 1 ? ` +${domains.length - 1}` : '');
          return (
            <Stack
              component="li"
              key={id}
              direction={{ xs: 'column', md: 'row' }}
              justifyContent="space-between"
              gap={{ md: 1 }}
              sx={{ overflowWrap: 'anywhere' }}
            >
              <Typography variant="body2" title={domains.join(', ')}>
                {id === 'default'
                  ? t('smartdns.preview.default_group')
                  : name || domainLabel}{' '}
                · <strong>{t(`smartdns.preview.group_state.${state}`)}</strong>
              </Typography>
              <Stack spacing={0.25}>
                <Typography variant="body2" color="text.secondary">
                  {t('smartdns.preview.group_counts', {
                    answered,
                    failed,
                    unchecked,
                  })}
                </Typography>
                {answered + failed + unchecked === 1 && (
                  <Typography variant="caption" color="text.secondary">
                    {t('smartdns.preview.group_no_fallback')}
                  </Typography>
                )}
              </Stack>
            </Stack>
          );
        })}
      </Stack>
    </Stack>
  );
};

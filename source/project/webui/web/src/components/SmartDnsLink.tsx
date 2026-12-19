import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Alert, Button, MenuItem, Stack, TextField, Typography } from '@mui/material';

import { DpiError } from '@/api/dpiClient';
import { getSmartDnsLinkState, saveSmartDnsLink } from '@/api/smartDnsConfigClient';
import type { SmartDnsLayout } from '@/api/smartDnsLayout';
import { MAX_DNS_CATEGORY_ROUTE_DOMAINS, type Profile } from '@/api/smartDnsProfile';
import { useTranslation } from '@/hooks/useTranslation';

export const SmartDnsLink = ({
  csrf,
  activeHash,
  profile,
  layout,
}: {
  csrf: string;
  activeHash: string;
  profile: Profile;
  layout?: SmartDnsLayout;
}) => {
  const { t } = useTranslation();
  const client = useQueryClient();
  const queryKey = ['smartdns-nfqws-link', csrf] as const;
  const [picked, setPicked] = useState('');
  const status = useQuery({
    queryKey,
    queryFn: () => getSmartDnsLinkState(csrf),
    retry: false,
    refetchInterval: 10000,
  });
  const save = useMutation({
    mutationFn: (id: string) => saveSmartDnsLink(csrf, id, activeHash),
    onSuccess: (value) => {
      client.setQueryData(queryKey, value);
      setPicked('');
    },
  });
  const groups = (profile.category_routes ?? []).filter(
    (route) => route.enabled && route.domains.length <= MAX_DNS_CATEGORY_ROUTE_DOMAINS && route.domains.length > 0,
  );
  const prior = status.data?.selection;
  if (!groups.length && !prior) return null;
  const group = picked || (prior?.profile_hash === activeHash ? prior.group_id : '') || '';
  const eligible = groups.some(({ id }) => id === group);
  const knownError = save.error instanceof DpiError &&
    save.error.code === 'unsupported_link_strategy';
  return (
    <Stack spacing={1.25}>
      <Typography variant="subtitle2">{t('smartdns.nfqws_link.title')}</Typography>
      <Typography variant="caption" color="text.secondary">
        {t('smartdns.nfqws_link.help')}
      </Typography>
      {status.isError || save.isError ? (
        <Alert severity="warning">
          {t(knownError ? 'smartdns.nfqws_link.unsupported_strategy' : 'smartdns.nfqws_link.error')}
        </Alert>
      ) : null}
      {prior && (
        <Alert severity="info">
          {t(
            prior.profile_hash !== activeHash
              ? 'smartdns.nfqws_link.stale'
              : status.data?.prepared
                ? 'smartdns.nfqws_link.prepared'
                : 'smartdns.nfqws_link.pending',
          )}
        </Alert>
      )}
      {groups.length > 0 && (
        <TextField
          size="small"
          select
          label={t('smartdns.nfqws_link.group')}
          value={eligible ? group : ''}
          onChange={(event) => setPicked(event.target.value)}
          disabled={save.isPending}
          SelectProps={{ displayEmpty: false }}
        >
          <MenuItem value="" disabled>{t('smartdns.nfqws_link.group')}</MenuItem>
          {groups.map(({ id, domains }) => (
            <MenuItem key={id} value={id}>
              {layout?.groups.find((item) => item.id === id)?.name || domains[0].name}
            </MenuItem>
          ))}
        </TextField>
      )}
      <Stack direction="row" gap={1} flexWrap="wrap">
        <Button
          onClick={() => save.mutate(group)}
          disabled={!eligible || status.isPending || save.isPending ||
            (prior?.group_id === group && prior.profile_hash === activeHash)}
        >
          {t('smartdns.nfqws_link.save')}
        </Button>
        {prior && (
          <Button disabled={save.isPending} onClick={() => save.mutate('')}>
            {t('smartdns.nfqws_link.disable')}
          </Button>
        )}
      </Stack>
    </Stack>
  );
};

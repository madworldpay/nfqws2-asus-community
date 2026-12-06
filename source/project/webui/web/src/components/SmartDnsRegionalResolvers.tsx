import { useState } from 'react';
import { Button, MenuItem, Stack, TextField } from '@mui/material';

import {
  appendRegionalResolvers,
  REGIONAL_DNS_PRESET_IDS,
  type RegionalDnsPresetId,
} from '@/api/smartDnsPresets';
import type { Profile } from '@/api/smartDnsProfile';

import { useTranslation } from '@/hooks/useTranslation';

export const SmartDnsRegionalResolvers = ({
  value,
  onChange,
  disabled,
}: {
  value: Profile;
  onChange: (profile: Profile) => void;
  disabled: boolean;
}) => {
  const { t } = useTranslation();
  const [region, setRegion] = useState<RegionalDnsPresetId | ''>('');
  const next = region ? appendRegionalResolvers(value, region) : value;
  const hasDefault = value.upstreams.some((server) => server.default);
  return (
    <Stack
      direction={{ xs: 'column', sm: 'row' }}
      spacing={1}
      alignItems={{ sm: 'flex-start' }}
    >
      <TextField
        select
        fullWidth
        size="small"
        value={region}
        label={t('smartdns.form.regional_dns')}
        helperText={t('smartdns.form.regional_hint')}
        disabled={disabled}
        onChange={(event) => {
          const picked = REGIONAL_DNS_PRESET_IDS.find(
            (id) => id === event.target.value,
          );
          setRegion(picked ?? '');
        }}
      >
        <MenuItem value="">{t('smartdns.form.regional_choose')}</MenuItem>
        {REGIONAL_DNS_PRESET_IDS.map((id) => (
          <MenuItem
            key={id}
            value={id}
            disabled={id === 'china' && !hasDefault}
          >
            {t(`smartdns.form.regional_${id}`)}
          </MenuItem>
        ))}
      </TextField>
      <Button
        variant="outlined"
        sx={{ flexShrink: 0 }}
        disabled={disabled || next === value}
        onClick={() => {
          onChange(next);
          setRegion('');
        }}
      >
        {t('smartdns.form.regional_add')}
      </Button>
    </Stack>
  );
};

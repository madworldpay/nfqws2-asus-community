import { useState } from 'react';
import { Alert, Button, Stack, Typography } from '@mui/material';

import { getSmartDnsIpv6Status, type SmartDnsIpv6Status } from '@/api/smartDnsConfigClient';
import { useTranslation } from '@/hooks/useTranslation';

export const SmartDnsIpv6Check = ({ csrf }: { csrf: string }) => {
  const { t } = useTranslation();
  const [state, setState] = useState<SmartDnsIpv6Status | 'pending' | 'failed'>();

  const check = async () => {
    setState('pending');
    try {
      setState(await getSmartDnsIpv6Status(csrf));
    } catch {
      setState('failed');
    }
  };

  return (
    <Stack spacing={0.75}>
      <Button
        onClick={() => void check()}
        disabled={state === 'pending'}
        sx={{ alignSelf: 'flex-start' }}
      >
        {t('smartdns.ipv6_status.check')}
      </Button>
      <Stack role="status" spacing={0.5}>
        {state === 'failed' && <Alert severity="warning">{t('smartdns.ipv6_status.failed')}</Alert>}
        {state && typeof state === 'object' && (
          <>
            <Typography variant="body2">{t(`smartdns.ipv6_status.route_${state.default_route}`)}</Typography>
            <Typography variant="body2">{t(`smartdns.ipv6_status.nfqws_${state.nfqws2_setting}`)}</Typography>
            <Typography variant="caption" color="text.secondary">{t('smartdns.ipv6_status.hint')}</Typography>
          </>
        )}
      </Stack>
    </Stack>
  );
};

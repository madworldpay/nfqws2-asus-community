import { useCallback, useEffect, useState } from 'react';
import { panelBase } from '@/api/panelPaths.js';
import ExpandMoreIcon from '@mui/icons-material/ExpandMore';
import {
  Accordion,
  AccordionDetails,
  AccordionSummary,
  Box,
  Button,
  Chip,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Link,
  Stack,
  Typography,
} from '@mui/material';

import { getStrategyDraft } from '@/api/shareClient';
import {
  getSmartDnsConfigStatus,
  type Checkup,
  type ConfigView,
} from '@/api/smartDnsConfigClient';
import { startProgress } from '@/api/startProgress';

import { InlineHelp } from '@/components/InlineHelp';
import { RouterCheckup } from '@/components/RouterCheckup';

import { useAppStore } from '@/store/useAppStore';

import { useStatus } from '@/hooks/useStatus';
import { useTranslation } from '@/hooks/useTranslation';

export const RequirementsDialog = ({
  onClose,
  onOpenSmartDns,
  onOpenArk,
  embedded = false,
}: {
  onClose: VoidFunction;
  onOpenSmartDns?: VoidFunction;
  onOpenArk?: VoidFunction;
  embedded?: boolean;
}) => {
  const { t } = useTranslation();
  const { csrfToken, platform, isReady } = useStatus();
  const native = platform === 'openwrt';
  const keenetic = platform === 'keenetic-entware';
  const dirty = useAppStore((s) => s.needSave);
  const pendingRestart = useAppStore((s) => s.needReload);
  const [checkup, setCheckup] = useState<Checkup>();
  const [dns, setDns] = useState<{ checkup: Checkup; value: ConfigView }>();
  const [hasStrategy, setHasStrategy] = useState<{
    checkup: Checkup;
    value: boolean;
  }>();
  const onCheckupResult = useCallback(
    (data: Checkup | undefined, current: boolean) => {
      setCheckup(current ? data : undefined);
    },
    [],
  );
  useEffect(() => {
    if (!csrfToken || !checkup) return;
    let active = true;
    void getStrategyDraft(csrfToken)
      .then((draft) => {
        if (active)
          setHasStrategy({
            checkup,
            value: draft.blocks.some((block) => block.value.trim()),
          });
      })
      .catch(() => {});
    void getSmartDnsConfigStatus(csrfToken)
      .then((value) => {
        if (active) setDns({ checkup, value });
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, [csrfToken, checkup]);
  const progress = startProgress({
    checkup,
    dns: dns?.checkup === checkup ? dns?.value : undefined,
    hasStrategy:
      hasStrategy?.checkup === checkup ? hasStrategy?.value : undefined,
    dirty,
    pendingRestart,
  });
  const ark = checkup?.items.find((item) => item.id === 'ark')?.facts;
  const arkAbsent = ark?.present === false && ark.loaded === false;
  const content = (
    <>
      <DialogTitle>{t('requirements.title')}</DialogTitle>
      <DialogContent>
        <Typography variant="body2">{t('requirements.intro')}</Typography>
        {csrfToken && (
          <RouterCheckup
            csrf={csrfToken}
            onOpenSmartDns={onOpenSmartDns}
            onResult={onCheckupResult}
          />
        )}
        {onOpenArk && checkup && !arkAbsent && (
          <Button onClick={onOpenArk}>{t('requirements.open_ark')}</Button>
        )}
        <Stack direction="row" alignItems="center" spacing={1}>
          <Typography variant="subtitle2">
            {t('requirements.progress.title')}
          </Typography>
          <InlineHelp title={t('requirements.progress.title')}>
            <Typography>{t('requirements.progress.explanation')}</Typography>
          </InlineHelp>
        </Stack>
        <Stack component="ol" spacing={2} sx={{ pl: 3, mb: 3 }}>
          {progress
            .filter(
              ({ id }) => id !== 'ark' || (!arkAbsent && !native && !keenetic),
            )
            .map(({ id, state }) => (
              <Typography component="li" variant="body2" key={id}>
                <Stack
                  direction="row"
                  alignItems="center"
                  spacing={1}
                  useFlexGap
                  flexWrap="wrap"
                >
                  <Typography variant="subtitle2">
                    {t(`requirements.progress.steps.${id}`)}
                  </Typography>
                  <Chip
                    size="small"
                    variant="outlined"
                    color={
                      state === 'done'
                        ? 'success'
                        : state === 'partial'
                          ? 'warning'
                          : 'default'
                    }
                    label={t(`requirements.progress.states.${state}`)}
                  />
                </Stack>
                {state !== 'done' &&
                  id !== 'install' &&
                  t(
                    id === 'dns' && state === 'partial'
                      ? 'requirements.quick.dns_attention'
                      : `requirements.quick.${id}`,
                  )}
              </Typography>
            ))}
        </Stack>
        <Typography variant="body2" sx={{ mb: 2 }}>
          {t('requirements.quick.recover')}
        </Typography>
        <Typography variant="body2" sx={{ mb: 2 }}>
          {t('requirements.quick.keenetic_import')}
        </Typography>
        <Typography variant="body2" sx={{ mb: 2 }}>
          {t('requirements.quick.keenetic_help')}{' '}
          <Link href="https://t.me/nfqws" target="_blank" rel="noreferrer">
            {t('requirements.quick.keenetic_chat')}
          </Link>
          .
        </Typography>
        <Typography variant="body2" sx={{ mb: 2 }}>
          {t('requirements.quick.detector')}
        </Typography>
        <Accordion disableGutters sx={{ mb: 2 }}>
          <AccordionSummary expandIcon={<ExpandMoreIcon />}>
            <Typography variant="body2">
              {t('requirements.device_profiles.title')}
            </Typography>
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={2}>
              {(
                [
                  'intro',
                  'setup',
                  'apply',
                  'limits',
                  'devices',
                  'recover',
                ] as const
              ).map((item) => (
                <Typography variant="body2" key={item}>
                  {t(`requirements.device_profiles.${item}`)}
                </Typography>
              ))}
              <Link href={panelBase === '/' ? '/tools/devices' : panelBase + '#/tools/devices'}>
                {t('requirements.device_profiles.open')}
              </Link>
            </Stack>
          </AccordionDetails>
        </Accordion>
        <Accordion disableGutters sx={{ mb: 3 }}>
          <AccordionSummary expandIcon={<ExpandMoreIcon />}>
            <Typography variant="body2">{t('requirements.details')}</Typography>
          </AccordionSummary>
          <AccordionDetails>
            <Stack spacing={2}>
              {(
                [
                  'access',
                  'storage',
                  'dns',
                  'transit',
                  'ark',
                  'traffic',
                  'health',
                  'schedule',
                  'updates',
                ] as const
              )
                .filter(
                  (item) =>
                    (item !== 'ark' || !arkAbsent) &&
                    (item !== 'health' || (!native && isReady)),
                )
                .map((item) => (
                  <Typography variant="body2" key={item}>
                    {t(
                      native &&
                        (item === 'storage' ||
                          item === 'transit' ||
                          item === 'updates')
                        ? `openwrt.${item}`
                        : `requirements.items.${item}`,
                    )}
                  </Typography>
                ))}
            </Stack>
          </AccordionDetails>
        </Accordion>
        <Typography variant="body2">{t('requirements.sources')}:</Typography>
        <Stack spacing={1}>
          <Link
            href="https://github.com/madworldpay/nfqws2-asus-community#readme"
            target="_blank"
            rel="noreferrer"
          >
            NFQWS2 Community
          </Link>
          {!keenetic && (
            <Link
              href={
                native
                  ? 'https://github.com/madworldpay/nfqws2-asus-community/blob/main/OPENWRT.md'
                  : 'https://www.asuswrt-merlin.net/download'
              }
              target="_blank"
              rel="noreferrer"
            >
              {native ? 'OpenWrt' : 'Asuswrt-Merlin'}
            </Link>
          )}
          <Link
            href="https://github.com/nfqws/nfqws2-keenetic#подготовка-keeneticnetcraze"
            target="_blank"
            rel="noreferrer"
          >
            NFQWS2
          </Link>
          {platform === 'asus-entware' && (
            <Link
              href="https://www.asus.com/support/faq/1045253/"
              target="_blank"
              rel="noreferrer"
            >
              ASUS DNS
            </Link>
          )}
          {platform === 'asus-entware' && (
            <Link
              href="https://github.com/RMerl/asuswrt-merlin.ng/wiki/DNS-Director"
              target="_blank"
              rel="noreferrer"
            >
              Merlin DNS Director
            </Link>
          )}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose}>{t('common.close')}</Button>
      </DialogActions>
    </>
  );
  if (embedded) return (
    <Box component="section" sx={{ minWidth: 0, width: '100%', maxWidth: 800, mx: 'auto', alignSelf: 'flex-start', py: 1 }}>
      {content}
    </Box>
  );
  return (
    <Dialog open maxWidth="sm" fullWidth onClose={onClose}>
      {content}
    </Dialog>
  );
};

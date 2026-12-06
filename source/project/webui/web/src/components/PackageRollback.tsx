import {
  Alert,
  Button,
  LinearProgress,
  Stack,
  Typography,
} from '@mui/material';

import type { usePackageRollback } from '@/hooks/usePackageRollback';
import { useTranslation } from '@/hooks/useTranslation';

import { formatPackageVersion } from '@/utils/packageVersion';

export function PackageRollback({
  rollback,
  blocked,
}: {
  rollback: ReturnType<typeof usePackageRollback>;
  blocked: boolean;
}) {
  const { t } = useTranslation();
  const { candidate, operation, working, error } = rollback;
  if (!candidate && !operation && !working && !error) return null;
  const actionable =
    candidate && !working && operation?.state !== 'recovery_required';
  const state = operation?.state ?? 'queued';
  const displayed =
    working && !['queued', 'preparing', 'applying'].includes(state)
      ? 'queued'
      : state;
  return (
    <Stack spacing={0.75} sx={{ alignItems: 'flex-start' }}>
      {actionable && (
        <>
          <Typography variant="caption" color="text.secondary">
            {t('package_rollback.preserve')}
          </Typography>
          <Button
            variant="outlined"
            disabled={blocked}
            onClick={() => void rollback.start(candidate.revision)}
          >
            {t('package_rollback.restore', {
              version: formatPackageVersion(candidate.version),
            })}
          </Button>
        </>
      )}
      {working && (
        <LinearProgress
          sx={{ alignSelf: 'stretch' }}
          aria-label={t('package_rollback.applying')}
        />
      )}
      {(working || operation) && (
        <Alert
          role="status"
          severity={
            operation?.state === 'restored'
              ? 'success'
              : working
                ? 'info'
                : 'warning'
          }
        >
          {t(`package_rollback.${displayed}` as const, {
            version: formatPackageVersion(operation?.installed_version),
          })}
        </Alert>
      )}
      {error && (
        <Alert severity="warning">
          {t(
            error === 'stale_revision'
              ? 'package_rollback.stale_revision'
              : 'package_rollback.request_failed',
          )}
        </Alert>
      )}
    </Stack>
  );
}

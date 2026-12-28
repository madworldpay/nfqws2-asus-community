import {
  Alert,
  Button,
  LinearProgress,
  Stack,
  Typography,
} from '@mui/material';

import type { usePackageRollback } from '@/hooks/usePackageRollback';
import { useTranslation } from '@/hooks/useTranslation';

import { errorKey, operationId } from '@/utils/errorCatalog';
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
  const failed =
    !working &&
    operation &&
    ['failed', 'reverted', 'recovery_required'].includes(operation.state);
  const primary = failed ? errorKey('revert', operation.code) : undefined;
  const current = errorKey('revert', error);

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
          {failed && (
            <>
              <Typography variant="body2" sx={{ overflowWrap: 'anywhere' }}>
                {primary && <code>{operation.code} </code>}
                {t(primary ?? 'diagnosis.unknown')}
              </Typography>
              {operationId(operation.id) && (
                <code style={{ overflowWrap: 'anywhere' }}>
                  ID · {operation.id}
                </code>
              )}
            </>
          )}
        </Alert>
      )}
      {error && (
        <Alert severity="warning">
          <span>{t(current ?? 'diagnosis.unknown')}</span>
          {current && <code> {error}</code>}
        </Alert>
      )}
    </Stack>
  );
}

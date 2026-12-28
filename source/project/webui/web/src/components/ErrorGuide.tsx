import { useState } from 'react';
import {
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  TextField,
  Typography,
} from '@mui/material';

import { useTranslation } from '@/hooks/useTranslation';

import { errorMatches } from '@/utils/errorCatalog';

export function ErrorGuide({
  onClose,
  initial = '',
}: {
  onClose: () => void;
  initial?: string;
}) {
  const { t, langcode = 'en' } = useTranslation();
  const [query, setQuery] = useState(initial);
  const items = errorMatches(query, langcode);
  return (
    <Dialog
      open
      onClose={onClose}
      fullWidth
      maxWidth="sm"
      aria-labelledby="error-guide-title"
    >
      <DialogTitle id="error-guide-title">{t('diagnosis.title')}</DialogTitle>
      <DialogContent dividers>
        <TextField
          autoFocus
          fullWidth
          size="small"
          type="search"
          label={t('diagnosis.query')}
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          sx={{ mt: 1, mb: 2 }}
        />
        <Stack spacing={2} role="list">
          {items.map(({ scope, code, key }) => (
            <Stack
              key={scope + code}
              role="listitem"
              sx={{ overflowWrap: 'anywhere' }}
            >
              <Typography variant="caption" color="text.secondary">
                {scope}
              </Typography>
              <Typography
                component="code"
                sx={{ fontFamily: 'monospace', userSelect: 'all' }}
              >
                {code}
              </Typography>
              <Typography variant="body2">{t(key)}</Typography>
            </Stack>
          ))}
        </Stack>
        {!items.length && (
          <Typography role="status">{t('diagnosis.unknown')}</Typography>
        )}
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose}>{t('diagnosis.close')}</Button>
      </DialogActions>
    </Dialog>
  );
}

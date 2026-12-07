import PaletteOutlinedIcon from '@mui/icons-material/PaletteOutlined';
import { IconButton, Tooltip, useColorScheme } from '@mui/material';

import { useTranslation } from '@/hooks/useTranslation';

export const ThemeCycleButton = () => {
  const { t } = useTranslation();
  const { mode, systemMode, setMode } = useColorScheme();
  const current = (mode === 'system' ? systemMode : mode) === 'light' ? 'light' : 'dark';
  const next = current === 'light' ? 'dark' : 'light';
  return (
    <Tooltip title={t(next === 'light' ? 'system.theme_light' : 'system.theme_dark')} enterTouchDelay={0}>
      <IconButton
        size="small"
        aria-label={t('system.change_theme')}
        data-current-theme={current}
        onClick={() => setMode(next)}
        sx={{ width: 36, height: 36 }}
      >
        <PaletteOutlinedIcon fontSize="small" />
      </IconButton>
    </Tooltip>
  );
};

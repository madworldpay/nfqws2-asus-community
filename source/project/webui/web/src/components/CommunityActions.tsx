import FileDownloadOutlinedIcon from '@mui/icons-material/FileDownloadOutlined';
import FileUploadOutlinedIcon from '@mui/icons-material/FileUploadOutlined';
import { useState } from 'react';
import ArrowDropDownIcon from '@mui/icons-material/ArrowDropDown';
import { Box, Button, Checkbox, FormControlLabel, Popover, Stack, Tooltip } from '@mui/material';

import { useTranslation } from '@/hooks/useTranslation';

export const CommunityActions = ({
  onExport,
  exportBusy = false,
  onImport,
  importDisabled = false,
  inToolbar = false,
}: {
  onExport: (includeDns: boolean) => void;
  exportBusy?: boolean;
  onImport: VoidFunction;
  importDisabled?: boolean;
  inToolbar?: boolean;
}) => {
  const { t } = useTranslation();
  const [anchor, setAnchor] = useState<HTMLElement | null>(null);
  const [includeDns, setIncludeDns] = useState(false);
  const dismiss = () => { setAnchor(null); setIncludeDns(false); };
  const buttonStyle = {
    minWidth: 0,
    height: 34,
    px: 0.7,
    gap: 0.5,
    borderColor: 'divider',
    '&.Mui-disabled img': { opacity: 0.55 },
  };
  const artworkSize = inToolbar ? 19 : 28;
  const artwork = (src: string) => (
    <Box
      component="img"
      src={src.replace(/^\//, '')}
      alt=""
      aria-hidden="true"
      draggable={false}
      width={artworkSize}
      height={artworkSize}
      style={{ width: artworkSize, height: artworkSize, flexShrink: 0 }}
      sx={{ display: 'block', objectFit: 'contain', borderRadius: '50%' }}
    />
  );
  return (
    <Stack direction="row" spacing={inToolbar ? 0 : 0.75} alignItems="center" sx={inToolbar ? { display: 'contents' } : undefined}>
      <Stack direction="row" data-export-actions="" sx={{
        minWidth: 0,
        ...(inToolbar && {
          containerType: 'inline-size',
          '@container (max-width: 119px)': { '& .panel-action-label': { display: 'none' } },
        }),
        '&.MuiStack-root .MuiButton-root': { px: 0.5 },
        '&.MuiStack-root .MuiButton-root:last-of-type': { width: 26, minWidth: 26, maxWidth: 26 },
      }}>
        <Tooltip title={t('community.export_help')} enterTouchDelay={0}>
          <Button
            variant="outlined"
            size="small"
            aria-label={t('community.export')}
            onClick={() => onExport(false)}
            disabled={exportBusy}
            aria-busy={exportBusy}
            sx={{ ...buttonStyle, flex: inToolbar ? 1 : undefined, '&&': { borderTopRightRadius: 0, borderBottomRightRadius: 0 } }}
          >
            {artwork('/community/export-e9a226cd.png')}
            {inToolbar ? (
              <Box component="span" className="panel-action-label">{t('community.export_short')}</Box>
            ) : null}
          </Button>
        </Tooltip>
        <Tooltip title={t('community.export_dns')}>
          <Button
            aria-label={t('community.export_options')}
            aria-expanded={Boolean(anchor)}
            aria-haspopup="dialog"
            onClick={(event) => setAnchor(event.currentTarget)}
            disabled={exportBusy}
            variant="outlined"
            size="small"
            sx={{ ...buttonStyle, '&&': { borderLeft: 0,
              borderTopLeftRadius: 0, borderBottomLeftRadius: 0 } }}
          >
            <ArrowDropDownIcon fontSize="small" />
          </Button>
        </Tooltip>
      </Stack>
      <Popover open={Boolean(anchor)} anchorEl={anchor} onClose={dismiss}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        transformOrigin={{ vertical: 'top', horizontal: 'right' }}>
        <Stack role="dialog" aria-label={t('community.export_options')} spacing={1} sx={{ p: 1.5 }}>
          <FormControlLabel label={t('community.export_dns')}
            control={<Checkbox size="small" checked={includeDns}
              onChange={(_, checked) => setIncludeDns(checked)} />} />
          <Button variant="contained" size="small" startIcon={<FileDownloadOutlinedIcon />}
            onClick={() => { onExport(includeDns); dismiss(); }}>{t('community.export')}</Button>
        </Stack>
      </Popover>
      <Tooltip
        title={t(
          importDisabled ? 'import.save_first' : 'community.import_help',
        )}
        enterTouchDelay={0}
      >
        <span tabIndex={0}>
          <Button
            variant="contained"
            size="small"
            disabled={importDisabled}
            onClick={onImport}
            aria-label={t('community.import')}
            aria-haspopup="dialog"
            sx={{ ...buttonStyle, px: inToolbar ? 0.75 : 1.25, gap: inToolbar ? 0.5 : 0.75 }}
          >
            {artwork('/community/import-937c2946.png')}
            {inToolbar ? (
              <Box component="span" className="panel-action-label">{t('community.import_short')}</Box>
            ) : <><FileUploadOutlinedIcon fontSize="small" />{t('community.import')}</>}
          </Button>
        </span>
      </Tooltip>
    </Stack>
  );
};

import FileDownloadOutlinedIcon from '@mui/icons-material/FileDownloadOutlined';
import FileUploadOutlinedIcon from '@mui/icons-material/FileUploadOutlined';
import { Box, Button, Stack, Tooltip } from '@mui/material';

import { useTranslation } from '@/hooks/useTranslation';

export const CommunityActions = ({
  onShare,
  onImport,
  importDisabled = false,
  inToolbar = false,
}: {
  onShare: VoidFunction;
  onImport: VoidFunction;
  importDisabled?: boolean;
  inToolbar?: boolean;
}) => {
  const { t } = useTranslation();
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
      <Tooltip title={t('community.export_help')} enterTouchDelay={0}>
        <Button
          variant="outlined"
          size="small"
          aria-label={t('community.export')}
          onClick={onShare}
          sx={buttonStyle}
        >
          {artwork('/community/export-e9a226cd.png')}
          {inToolbar ? (
            <Box component="span" className="panel-action-label">{t('community.export_short')}</Box>
          ) : <FileUploadOutlinedIcon fontSize="small" />}
        </Button>
      </Tooltip>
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
            ) : <><FileDownloadOutlinedIcon fontSize="small" />{t('community.import')}</>}
          </Button>
        </span>
      </Tooltip>
    </Stack>
  );
};

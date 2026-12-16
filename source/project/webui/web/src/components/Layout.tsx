import { type ReactNode } from 'react';
import { TranslationProvider } from '@/context/TranslationProvider';
import { Box, Container, CssBaseline, ThemeProvider } from '@mui/material';
import { createTheme } from '@mui/material/styles';

const theme = createTheme({
  colorSchemes: {
    light: {
      palette: {
        primary: { main: '#245b89' },
        secondary: { main: '#765d9d' },

        background: {
          default: '#dcdee2',
          paper: '#e6e6e6',
        },

        text: {
          primary: '#0f172a',
          secondary: '#495e76',
          disabled: 'rgba(0, 0, 0, 0.23)',
        },

        divider: '#b7c2d0',

        success: { main: '#16a34a' },
        error: { main: '#dc2626' },
        warning: { main: '#d97706' },
        info: { main: '#0284c7' },
      },
    },
    dark: {
      palette: {
        primary: { main: '#91b9df' },
        secondary: { main: '#b6a7d7' },
        background: { default: '#0a101a', paper: '#131e2e' },
        text: { primary: '#e8edf5', secondary: '#a9b9cd', disabled: '#728198' },
        divider: '#2b3a50',
        success: { main: '#81c6a4' },
        error: { main: '#ff9d9d' },
        warning: { main: '#efb575' },
        info: { main: '#91b9df' },
      },
    },
  },

  typography: {
    fontSize: 14,
    fontFamily:
      "-apple-system, BlinkMacSystemFont, 'Segoe UI', 'Inter', 'SF Pro Display', system-ui, sans-serif",
    button: {
      textTransform: 'none',
      fontWeight: 500,
    },
    mono: {
      fontFamily:
        'Menlo, Monaco, Consolas, "Andale Mono", "Ubuntu Mono", "Courier New", monospace',
      fontSize: '0.8125rem',
      lineHeight: '1.5em',
    },
  },

  shape: { borderRadius: 10 },
  components: {
    MuiCssBaseline: {
      styleOverrides: (activeTheme) => ({
        ...activeTheme.applyStyles('light', {
          // Keep the outline inside scrollable tabs and the navigation drawer.
          '.MuiButtonBase-root:is(.MuiButton-root,.MuiTab-root,.MuiIconButton-root,.MuiListItemButton-root,.MuiMenuItem-root,.MuiToggleButton-root):not(.Mui-disabled):not([aria-disabled="true"])': {
            '--control-ring': '#15558c',
            '&.MuiButton-contained, nav &.MuiTab-root.Mui-selected': {
              '--control-ring': '#ffffff',
            },
            '@media (hover: hover)': {
              '&:hover': {
                outline: '2px solid var(--control-ring)',
                outlineOffset: '-2px',
              },
              'nav &:hover:not(.Mui-selected):not(.MuiButton-contained)': {
                backgroundColor: '#c7daee',
                color: '#113c60',
              },
            },
            '&:focus-visible, &.Mui-focusVisible': {
              outline: '2px solid var(--control-ring)',
              outlineOffset: '-3px',
            },
          },
        }),
        body: {
          backgroundImage:
            activeTheme.palette.mode === 'dark'
              ? 'radial-gradient(ellipse at 75% 0%, #1c2c44 0%, #0a101a 65%)'
              : 'radial-gradient(ellipse at 75% 0%, #cbd5e0 0%, #dcdee2 65%)',
          backgroundAttachment: 'fixed',
        },
      }),
    },
    MuiPaper: { styleOverrides: { root: { backgroundImage: 'none' } } },
    MuiOutlinedInput: {
      styleOverrides: {
        root: ({ theme: activeTheme }) => ({
          backgroundColor: activeTheme.palette.mode === 'dark' ? '#0e1827' : '#dde0e4',
          '&:hover .MuiOutlinedInput-notchedOutline': {
            borderColor: activeTheme.palette.mode === 'dark' ? '#8ca2bc' : activeTheme.palette.primary.main,
          },
        }),
        notchedOutline: ({ theme: activeTheme }) => ({
          borderColor: activeTheme.palette.mode === 'dark' ? '#41526a' : activeTheme.palette.divider,
        }),
      },
    },
    MuiTab: { styleOverrides: { root: { fontWeight: 500 } } },
    MuiButton: { styleOverrides: { root: { borderRadius: 8 } } },
  },
});

export function Layout({ children }: { children: ReactNode }) {
  return (
    <ThemeProvider theme={theme} modeStorageKey="theme" defaultMode="dark">
      <CssBaseline />

      <TranslationProvider>
        <Container disableGutters sx={{ m: 0, px: 0 }} maxWidth={false}>
          <Box
            sx={{
              display: 'flex',
              flexDirection: 'column',
              minHeight: '100svh',
              width: '100%',
              maxWidth: 1620,
              mx: 'auto',
              '@media (min-width: 1621px)': {
                borderRight: '1px solid',
                borderLeft: '1px solid',
                borderColor: 'divider',
              },
            }}
          >
            {children}
          </Box>
        </Container>
      </TranslationProvider>
    </ThemeProvider>
  );
}

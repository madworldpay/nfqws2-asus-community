import { useEffect, useRef, useState } from 'react';
import ThumbDownOutlined from '@mui/icons-material/ThumbDownOutlined';
import ThumbUpOutlined from '@mui/icons-material/ThumbUpOutlined';
import { Button, MenuItem, Stack, TextField, Typography } from '@mui/material';

import { panelApi } from '@/api/panelPaths';

import { useTranslation } from '@/hooks/useTranslation';

import { errorKey } from '@/utils/errorCatalog';
import {
  problemLifetime,
  recentProblem,
  removalHint,
} from '@/utils/feedbackProblem';

type Preview = {
  build: number;
  platform: string;
  model: string | null;
  firmware: string | null;
  available: boolean;
};

const topics = [
  '',
  'update',
  'install',
  'remove',
  'rollback',
  'engine',
  'panel',
  'config',
  'lists',
  'import',
  'blobs',
  'devices',
  'generator',
  'picker',
  'orchestrator',
  'automation',
  'video',
  'dns',
  'mtproto',
  'ark',
  'dpi',
  'sites',
  'ip_health',
  'restart',
  'logs',
  'share',
  'diagnostics',
  'other',
] as const;

async function request(fields: Record<string, string>, signal: AbortSignal) {
  const response = await fetch(panelApi, {
    method: 'POST',
    credentials: 'same-origin',
    signal,
    body: new URLSearchParams(fields),
  });
  const reply = await response.json();
  if (!response.ok || reply?.error)
    throw new Error(reply?.error || 'unavailable');
  return reply;
}

// Mounted only while the dialog displays a verified local package version.
// Never use the update candidate or a previous operation as the rating target.
export function BuildFeedback({
  installed,
  token,
}: {
  installed: string;
  token: string;
}) {
  const { t } = useTranslation();
  const [info, setInfo] = useState<Preview>();
  const [details, setDetails] = useState(false);
  const [extended, setExtended] = useState(false);
  const [, refresh] = useState(0);
  const recent = recentProblem();
  useEffect(() => {
    if (!recent || !details || !extended) return;
    const timer = setTimeout(
      () => refresh((i) => i + 1),
      problemLifetime() + 1,
    );
    return () => clearTimeout(timer);
  }, [recent, details, extended]);
  const [topic, setTopic] = useState<string>('');
  const [comment, setComment] = useState('');
  const [vote, setVote] = useState('');
  const [error, setError] = useState('');
  const [sending, setSending] = useState(false);
  const active = useRef<AbortController | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 12000);
    request(
      { cmd: 'buildfeedbackinfo', installed, csrf_token: token },
      controller.signal,
    )
      .then((data) => {
        if (
          !controller.signal.aborted &&
          data?.available === true &&
          Number.isSafeInteger(data.build) &&
          data.build > 0
        )
          setInfo(data);
      })
      .catch(() => {
        /* An unavailable feedback channel must not block updates. */
      })
      .finally(() => clearTimeout(timer));
    return () => {
      controller.abort();
      clearTimeout(timer);
      active.current?.abort();
    };
  }, [installed, token]);

  if (!info) return null;
  const build = String(info.build);
  function suggestion() {
    if (!recent) return '';
    const diagnostic =
      recent.topic === 'mtproto' ? errorKey('mtproto', recent.code) : undefined;
    const message =
      recent.topic === 'dpi'
        ? t(`build_feedback.${removalHint(recent.code)}`)
        : t(`build_feedback.mt_${recent.action}`) +
          ' · ' +
          (diagnostic
            ? t(diagnostic)
            : t('build_feedback.diagnosis_unavailable'));
    return message + (recent.code ? ' [' + recent.code + ']' : '');
  }
  const hint = suggestion();

  const unavailable = t('build_feedback.unknown');

  async function send(value: 'up' | 'down') {
    if (active.current) return;
    const controller = new AbortController();
    active.current = controller;
    setSending(true);
    setError('');
    const timer = setTimeout(() => controller.abort(), 22000);
    try {
      const result = await request(
        {
          cmd: 'buildfeedbacksend',
          csrf_token: token,
          installed,
          build,
          vote: value,
          topic: value === 'down' && extended ? topic : '',
          comment: value === 'down' && extended ? comment : '',
        },
        controller.signal,
      );
      if (
        result?.accepted !== true ||
        result.build !== Number(build) ||
        result.vote !== value
      )
        throw new Error('unknown');
      setVote(value);
      setDetails(false);
      setExtended(false);
      setComment('');
      setTopic('');
    } catch (e) {
      setError(
        e instanceof Error && e.message === 'version_changed'
          ? t('build_feedback.changed')
          : t('build_feedback.failed'),
      );
    } finally {
      clearTimeout(timer);
      active.current = null;
      setSending(false);
    }
  }

  return (
    <Stack
      spacing={1}
      sx={{ border: 1, borderRadius: 2, borderColor: 'divider', p: 1.5 }}
    >
      <Typography variant="body2" fontWeight={600}>
        {t('build_feedback.title', { build })}
      </Typography>
      <Typography variant="caption" color="text.secondary">
        {t('build_feedback.disclosure', {
          model: info.model || unavailable,
          firmware: info.firmware || unavailable,
        })}
      </Typography>
      <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap">
        <Button
          size="small"
          variant={vote === 'up' && !details ? 'contained' : 'outlined'}
          color="primary"
          startIcon={<ThumbUpOutlined />}
          sx={{ minHeight: 40, textTransform: 'none' }}
          disabled={sending}
          aria-pressed={vote === 'up' && !details}
          onClick={() => void send('up')}
        >
          {t('build_feedback.up')}
        </Button>
        <Button
          size="small"
          variant={details || vote === 'down' ? 'contained' : 'outlined'}
          color="primary"
          startIcon={<ThumbDownOutlined />}
          sx={{ minHeight: 40, textTransform: 'none' }}
          disabled={sending}
          aria-expanded={details}
          aria-pressed={vote === 'down'}
          onClick={() => {
            setDetails(!details);
            setError('');
          }}
        >
          {t('build_feedback.down')}
        </Button>
      </Stack>
      {details && (
        <Stack spacing={1}>
          <Stack direction="row" useFlexGap flexWrap="wrap" spacing={1}>
            <Button
              size="small"
              variant="contained"
              disabled={sending}
              onClick={() => void send('down')}
            >
              {t('build_feedback.submit', { build })}
            </Button>
            <Button
              size="small"
              aria-expanded={extended}
              disabled={sending}
              onClick={() => setExtended(!extended)}
            >
              {extended ? t('build_feedback.hide') : t('build_feedback.more')}
            </Button>
          </Stack>
          {!extended && (comment || topic) && (
            <Typography variant="caption" color="text.secondary">
              {t('build_feedback.unsent')}
            </Typography>
          )}
          {extended && (
            <>
              {recent &&
                !comment &&
                (!topic ||
                  topic === recent.topic ||
                  (topic === 'remove' && recent.action === 'remove')) && (
                  <Stack spacing={0.5} alignItems="flex-start">
                    <Typography variant="caption" color="text.secondary">
                      {t('build_feedback.recent')} · {hint}
                    </Typography>
                    <Button
                      size="small"
                      disabled={sending}
                      onClick={() => {
                        if (recentProblem() !== recent) {
                          refresh((i) => i + 1);
                          return;
                        }
                        if (!topic) setTopic(recent.topic);
                        setComment(hint.slice(0, 500));
                      }}
                    >
                      {t('build_feedback.include')}
                    </Button>
                  </Stack>
                )}
              <TextField
                select
                size="small"
                disabled={sending}
                label={t('build_feedback.issue')}
                slotProps={{
                  select: {
                    MenuProps: {
                      slotProps: {
                        paper: { sx: { maxHeight: 'min(50vh, 360px)' } },
                      },
                    },
                  },
                }}
                value={topic}
                onChange={(event) => setTopic(event.target.value)}
              >
                {topics.map((key) => (
                  <MenuItem key={key} value={key}>
                    {t(`build_feedback.topic_${key || 'none'}`)}
                  </MenuItem>
                ))}
              </TextField>
              <TextField
                size="small"
                multiline
                minRows={2}
                disabled={sending}
                value={comment}
                label={t('build_feedback.comment')}
                helperText={t('build_feedback.hint')}
                slotProps={{ htmlInput: { maxLength: 500 } }}
                onChange={(event) => setComment(event.target.value)}
              />
            </>
          )}
        </Stack>
      )}
      <Typography variant="caption" color="text.secondary">
        {t('build_feedback.privacy')}
      </Typography>
      <Typography
        variant="caption"
        role="status"
        sx={{ '&:empty': { display: 'none' } }}
        color={error ? 'error' : 'text.secondary'}
      >
        {sending
          ? t('build_feedback.sending')
          : error ||
            (vote &&
              t('build_feedback.saved', {
                build,
                rating: vote === 'up' ? '👍' : '👎',
              }))}
      </Typography>
    </Stack>
  );
}

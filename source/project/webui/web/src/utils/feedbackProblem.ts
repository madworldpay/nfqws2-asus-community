import { errorKey } from '@/utils/errorCatalog';

// Ephemeral and local to this tab. Store only known codes, never a request,
// a raw exception string, an address, a terminal log or a proxy secret.
type Problem =
  | { topic: 'dpi'; action: 'remove'; code: string }
  | {
      topic: 'mtproto';
      action: 'install' | 'update' | 'rollback';
      code: string;
    };

let latest: { value: Problem; expires: number } | undefined;

export function rememberProblem(value: Problem) {
  const valid =
    value.topic === 'dpi'
      ? Object.prototype.hasOwnProperty.call(removalHints, value.code)
      : Boolean(errorKey('mtproto', value.code));
  latest = {
    value: { ...value, code: valid ? value.code : '' },
    expires: Date.now() + 15 * 60 * 1000,
  };
}

export function forgetProblem(topic: Problem['topic']) {
  if (latest?.value.topic === topic) latest = undefined;
}

export function recentProblem() {
  if (latest && latest.expires <= Date.now()) latest = undefined;
  return latest?.value;
}

export function problemLifetime() {
  return latest ? Math.max(0, latest.expires - Date.now()) : 0;
}

const removalHints = {
  busy: 'remove_busy',
  reports_not_removed: 'remove_reports',
  invalid_state: 'remove_state',
  remove_failed: 'remove_file',
  auth_required: 'remove_session',
  unauthorized: 'remove_session',
  csrf_failed: 'remove_session',
  timeout: 'remove_timeout',
  request_failed: 'remove_unknown',
  invalid_response: 'remove_unknown',
  terminal_failed: 'remove_unknown',
} as const;

export function removalHint(code: string) {
  return Object.prototype.hasOwnProperty.call(removalHints, code)
    ? removalHints[code as keyof typeof removalHints]
    : 'remove_unknown';
}

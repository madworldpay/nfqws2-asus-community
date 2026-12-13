import { DpiError, request } from '@/api/dpiClient';

import { validateMtproto, type MtprotoAddresses } from '@/utils/mtprotoInstall';

export async function getMtprotoAddresses(
  csrf: string,
): Promise<MtprotoAddresses> {
  const { value } = await request(csrf, 'mtprotoaddresses', {}, 1024);
  const data = value as MtprotoAddresses;
  if (
    !data ||
    Object.keys(data).sort().join(',') !== 'docker,router' ||
    [data.router, data.docker].some(
      (host) =>
        host !== null &&
        (typeof host !== 'string' ||
          validateMtproto({
            server: host,
            port: '1443',
            secret: 'dd' + '0'.repeat(32),
          }).server),
    )
  )
    throw new Error('invalid_response');
  return data;
}

const JOB_ID = /^[a-f0-9]{32}$/;

type InstallJobState = {
  id: string;
  state: 'queued' | 'running' | 'failed' | 'completed';
  code: string | null;
};

export type RouterInstallJob = InstallJobState &
  ({ action: 'install'; port: number } | { action: 'update' | 'rollback' });

export type RouterInstallStatus = {
  job: RouterInstallJob | null;
  managed: boolean | null;
  rollback_id: string | null;
  recovery_pending: boolean;
};

export type RouterInstallRequest = { request_id: string } & (
  | { action: 'install'; port: string; secret: string }
  | { action: 'update' }
  | { action: 'rollback'; rollback_id: string }
);

function parseJob(value: unknown): RouterInstallJob | null {
  if (value === null) return null;
  const job = value as Partial<InstallJobState> & {
    action?: unknown;
    port?: unknown;
  };
  if (
    !job ||
    typeof job.id !== 'string' ||
    !JOB_ID.test(job.id) ||
    !job.state ||
    !['queued', 'running', 'failed', 'completed'].includes(job.state) ||
    (job.code !== null && typeof job.code !== 'string')
  )
    throw new DpiError('invalid_response');
  const { id, state, code, port } = job;
  const action = job.action === undefined ? 'install' : job.action;
  if (action === 'update' || action === 'rollback')
    return { id, state, code, action };
  if (
    action !== 'install' ||
    typeof port !== 'number' ||
    !Number.isInteger(port) ||
    port < 1024 ||
    port > 65535
  )
    throw new DpiError('invalid_response');
  return { id, state, code, action, port };
}

export async function routerInstallStatus(
  csrf: string,
  start?: RouterInstallRequest,
): Promise<RouterInstallStatus> {
  const commands = {
    install: 'mtprotoinstall',
    update: 'mtprotoinstallupdate',
    rollback: 'mtprotoinstallrollback',
  };
  const params: Record<string, string> = {};
  if (start) params.request_id = start.request_id;
  if (start?.action === 'install') {
    params.port = start.port;
    params.secret = start.secret;
  }
  if (start?.action === 'rollback') params.rollback_id = start.rollback_id;
  const command = start ? commands[start.action] : 'mtprotoinstallstatus';
  const { value } = await request(csrf, command, params, 1024);
  if (typeof value !== 'object' || value === null || !('job' in value))
    throw new DpiError('invalid_response');
  const job = parseJob(value.job);
  if (start && (job?.id !== start.request_id || job.action !== start.action))
    throw new DpiError('invalid_response');
  if (
    !('managed' in value) &&
    !('rollback_id' in value) &&
    !('recovery_pending' in value) &&
    (!job || job.action === 'install')
  )
    return { job, managed: null, rollback_id: null, recovery_pending: false };
  if (
    !('managed' in value) ||
    typeof value.managed !== 'boolean' ||
    !('rollback_id' in value) ||
    (value.rollback_id !== null &&
      (typeof value.rollback_id !== 'string' ||
        !JOB_ID.test(value.rollback_id))) ||
    !('recovery_pending' in value) ||
    typeof value.recovery_pending !== 'boolean'
  )
    throw new DpiError('invalid_response');
  return {
    job,
    managed: value.managed,
    rollback_id: value.rollback_id,
    recovery_pending: value.recovery_pending,
  };
}

export async function routerInstallConnection(csrf: string, id: string) {
  const { value } = await request(
    csrf,
    'mtprotoinstalllink',
    { request_id: id },
    512,
  );
  const data = value as { port: number; secret: string };
  if (
    !data ||
    !Number.isInteger(data.port) ||
    data.port < 1024 ||
    data.port > 65535 ||
    typeof data.secret !== 'string' ||
    !/^dd[a-f0-9]{32}$/.test(data.secret)
  )
    throw new Error('invalid_response');
  return { port: String(data.port), secret: data.secret };
}

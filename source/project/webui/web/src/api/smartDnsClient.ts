import { DpiError, request } from '@/api/dpiClient';

export type SmartDnsEngineAction = 'upgrade' | 'rollback';

export type SmartDnsStatus = {
  version: string;
  installed: { installed: boolean; version: string | null };
  available: { available: boolean; code: string };
  external_detected: boolean;
  engine_actions?: Record<SmartDnsEngineAction, boolean>;
  engine_active?: boolean;
  job: {
    id: string;
    state: 'queued' | 'running' | 'completed' | 'failed' | 'interrupted';
    code: string | null;
    action?: SmartDnsEngineAction;
  } | null;
};

export async function getSmartDnsStatus(csrf: string): Promise<SmartDnsStatus> {
  const { value } = await request(csrf, 'smartdnsstatus', {}, 4096);
  const v = value as SmartDnsStatus;
  if (
    !v ||
    typeof v.version !== 'string' ||
    typeof v.installed?.installed !== 'boolean' ||
    typeof v.available?.available !== 'boolean' ||
    typeof v.external_detected !== 'boolean' ||
    (v.engine_active !== undefined && typeof v.engine_active !== 'boolean') ||
    (v.engine_actions !== undefined &&
      (typeof v.engine_actions?.upgrade !== 'boolean' ||
        typeof v.engine_actions?.rollback !== 'boolean')) ||
    (v.job !== null &&
      (!/^[a-f0-9]{32}$/.test(v.job?.id ?? '') ||
        (v.job.action !== undefined &&
          v.job.action !== 'upgrade' &&
          v.job.action !== 'rollback') ||
        !['queued', 'running', 'completed', 'failed', 'interrupted'].includes(
          v.job?.state,
        )))
  )
    throw new DpiError('invalid_response');
  return v;
}

export async function installSmartDns(csrf: string, id: string) {
  await request(csrf, 'smartdnsinstall', {
    request_id: id,
    consent: 'install',
  });
}

export async function changeSmartDnsEngine(
  csrf: string,
  id: string,
  action: SmartDnsEngineAction,
) {
  await request(
    csrf,
    action === 'upgrade' ? 'smartdnsengineupgrade' : 'smartdnsenginerollback',
    { request_id: id, consent: action },
  );
}

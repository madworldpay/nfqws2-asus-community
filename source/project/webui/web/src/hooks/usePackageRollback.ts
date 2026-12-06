import { useEffect, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';

import { API } from '@/api/client';
import {
  getPackageRollback,
  type PackageRollbackOperation,
  PackageUpdateError,
  packageUpdateRequestId,
  startPackageRollback,
} from '@/api/packageUpdates';

const active = (state?: string) =>
  state === 'queued' || state === 'preparing' || state === 'applying';

export function usePackageRollback(csrf: string | undefined, enabled: boolean) {
  const client = useQueryClient();
  const key = ['package-rollback', csrf];
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string>();
  const request = useRef<
    { csrf: string; revision: string; id: string } | undefined
  >(undefined);
  const observed = useRef<
    { csrf: string; operation: PackageRollbackOperation } | undefined
  >(undefined);
  const submitting = useRef(false);
  const session = useRef(0);
  useEffect(() => {
    setPending(false);
    setError(undefined);
    return () => {
      session.current++;
      submitting.current = false;
    };
  }, [csrf, enabled]);
  const query = useQuery({
    queryKey: key,
    queryFn: () => getPackageRollback(csrf!),
    enabled: enabled && !!csrf,
    retry: false,
    refetchInterval: (q) =>
      pending || active(q.state.data?.operation?.state)
        ? 1000
        : q.state.data?.checkpoint_pending
          ? 2000
          : false,
  });
  const information = enabled ? query.data : undefined;
  const operation = information?.operation;
  useEffect(() => {
    if (!csrf || !operation) return;
    if (active(operation.state)) {
      observed.current = { csrf, operation };
      return;
    }
    const previous = observed.current;
    if (
      previous?.csrf !== csrf ||
      previous.operation.id !== operation.id ||
      previous.operation.revision !== operation.revision ||
      previous.operation.version !== operation.version
    )
      return;
    observed.current = undefined;
    if (
      operation.state === 'restored' &&
      operation.installed_version === operation.version
    )
      void API.invalidateStatus();
  }, [csrf, operation]);
  return {
    candidate: information?.candidate,
    operation,
    working: pending || active(operation?.state),
    error,
    start: async (revision: string) => {
      if (
        !csrf ||
        !enabled ||
        submitting.current ||
        active(operation?.state)
      )
        return;
      if (
        request.current?.csrf !== csrf ||
        request.current.revision !== revision
      )
        request.current = { csrf, revision, id: packageUpdateRequestId() };
      const requestId = request.current.id;
      const epoch = session.current;
      submitting.current = true;
      setPending(true);
      setError(undefined);
      try {
        const result = await startPackageRollback(csrf, revision, requestId);
        if (session.current !== epoch) return;
        await client.cancelQueries({ queryKey: key });
        if (session.current !== epoch) return;
        if (
          result.operation &&
          information?.candidate?.revision === revision &&
          result.operation.version === information.candidate.version
        )
          observed.current = { csrf, operation: result.operation };
        client.setQueryData(key, result);
        request.current = undefined;
      } catch (failure) {
        if (session.current !== epoch) return;
        const code =
          failure instanceof PackageUpdateError
            ? failure.code
            : 'request_failed';
        setError(code);
        if (code !== 'request_failed' && code !== 'invalid_response')
          request.current = undefined;
      } finally {
        if (session.current === epoch) {
          submitting.current = false;
          setPending(false);
          void query.refetch();
        }
      }
    },
  };
}

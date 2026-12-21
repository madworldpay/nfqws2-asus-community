const key = 'nfqws-site-check-targets-v1';

export function readSiteCheckTargets(): string[] | undefined {
  try {
    const raw = sessionStorage.getItem(key);
    if (!raw || raw.length > 4096) return;
    const targets: unknown = JSON.parse(raw);
    if (
      Array.isArray(targets) &&
      targets.length >= 1 &&
      targets.length <= 10 &&
      targets.every(
        (value) =>
          typeof value === 'string' &&
          value.length <= 253 &&
          /^[a-z0-9.-]+$/.test(value),
      )
    )
      return targets;
  } catch {
    /* Optional input, never a request to start a job. */
  }
}

export function clearSiteCheckTargets() {
  try {
    sessionStorage.removeItem(key);
  } catch {
    /* Storage can be disabled. */
  }
}

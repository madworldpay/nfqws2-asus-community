/** A failed request may carry an empty/string body, including a normal HTTP 401. */
export function authFailureCode(error: unknown) {
  if (
    !error ||
    typeof error !== 'object' ||
    Array.isArray(error) ||
    !('error' in error)
  ) {
    return undefined;
  }
  return error.error === 'auth_unconfigured' ||
    error.error === 'platform_profile_unavailable'
    ? error.error
    : undefined;
}

export const isAuthUnconfigured = (error: unknown): boolean =>
  !!authFailureCode(error);

export function authPlatform(error: unknown) {
  if (!isAuthUnconfigured(error)) return 'asus-entware';
  if (!error || typeof error !== 'object' || !('platform' in error))
    return 'openwrt';
  return error.platform === 'keenetic-entware'
    ? 'keenetic-entware'
    : 'asus-entware';
}

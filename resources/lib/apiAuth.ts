/** Same-origin Laravel session/CSRF helpers for browser API requests. */

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);
let csrfBootstrap: Promise<void> | null = null;

/** Read Laravel's non-HttpOnly XSRF cookie without exposing the session cookie. */
export function readXsrfToken(): string | null {
  if (typeof document === 'undefined') return null;
  const entry = (document.cookie ?? '')
    .split(';')
    .map((part) => part.trim())
    .find((part) => part.startsWith('XSRF-TOKEN='));
  if (!entry) return null;
  const value = entry.slice('XSRF-TOKEN='.length);
  if (!value) return null;
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

export function requiresCsrf(method?: string): boolean {
  return !SAFE_METHODS.has((method ?? 'GET').toUpperCase());
}

/**
 * Prepare the anonymous browser session before the first unsafe request.
 * Laravel's project middleware sets the XSRF cookie; no account or login call is
 * involved. Concurrent writes share one bootstrap request.
 */
export async function ensureCsrfToken(): Promise<void> {
  if (readXsrfToken() !== null || typeof document === 'undefined' || typeof fetch === 'undefined') {
    return;
  }

  if (csrfBootstrap === null) {
    csrfBootstrap = (async () => {
      const response = await fetch('/api/csrf', {
        credentials: 'same-origin',
        headers: { accept: 'application/json' },
      });
      if (!response.ok) throw new Error('The workspace session could not be prepared.');
      if (readXsrfToken() === null) throw new Error('The workspace CSRF cookie was not set.');
    })().finally(() => {
      csrfBootstrap = null;
    });
  }

  return csrfBootstrap;
}

/**
 * Laravel accepts the encrypted XSRF cookie in X-XSRF-TOKEN and decrypts it in
 * the CSRF middleware. Unsafe requests without a token are left to the server,
 * which returns 419 rather than silently disabling protection.
 */
export function csrfHeaders(method?: string): Record<string, string> {
  if (!requiresCsrf(method)) return {};
  const token = readXsrfToken();
  return token ? { 'X-XSRF-TOKEN': token } : {};
}

import { useEffect, useMemo } from 'react';
import { configureApi, type BootstrapData } from '../lib/api';

declare global {
  interface Window {
    HMCC_BOOTSTRAP?: BootstrapData;
  }
}

/**
 * Resolve the bootstrap payload from an explicit prop or window.HMCC_BOOTSTRAP
 * and keep the API client configured with its CSRF token and plugin URL.
 */
export function useBootstrap(provided?: BootstrapData | null): BootstrapData | null {
  const bootstrap = useMemo(() => {
    if (provided) {
      return provided;
    }
    if (typeof window === 'undefined') {
      return null;
    }
    return window.HMCC_BOOTSTRAP ?? null;
  }, [provided]);

  useEffect(() => {
    if (bootstrap) {
      configureApi({
        csrfToken: bootstrap.csrf_token,
        apiBaseUrl: bootstrap.plugin_url,
      });
    }
  }, [bootstrap]);

  return bootstrap;
}

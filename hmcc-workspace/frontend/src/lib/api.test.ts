import { describe, it, expect, vi, afterEach } from 'vitest';
import { apiCall, configureApi } from './api';

const originalFetch = globalThis.fetch;

afterEach(() => {
  globalThis.fetch = originalFetch;
});

function mockFetch(body: unknown, status = 200) {
  const fn = vi.fn().mockResolvedValue({
    ok: status < 400,
    status,
    json: async () => body,
  });
  globalThis.fetch = fn as unknown as typeof fetch;
  return fn;
}

describe('apiCall', () => {
  it('posts JSON with the X-HMCC-CSRF header and returns data on success', async () => {
    configureApi({ csrfToken: 'csrf-123', apiBaseUrl: '/plugins/hmcc_workspace' });
    const fn = mockFetch({ ok: true, data: { hello: 'world' } });

    const result = await apiCall<{ hello: string }>('bootstrap');

    expect(fn).toHaveBeenCalledTimes(1);
    const [url, init] = fn.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/plugins/hmcc_workspace/pages/api.php');
    expect(init.headers).toMatchObject({
      'X-HMCC-CSRF': 'csrf-123',
      'Content-Type': 'application/json',
    });
    expect(JSON.parse(init.body as string)).toEqual({ action: 'bootstrap' });
    expect(result).toEqual({ hello: 'world' });
  });

  it('throws an ApiRequestError carrying the server error envelope', async () => {
    configureApi({ csrfToken: 'csrf-123', apiBaseUrl: '/plugins/hmcc_workspace' });
    mockFetch(
      {
        ok: false,
        status: 403,
        error: { code: 'forbidden', message: 'Invalid or missing CSRF token' },
      },
      403,
    );

    await expect(apiCall('hmcc_test_mutation')).rejects.toMatchObject({
      name: 'ApiRequestError',
      code: 'forbidden',
      status: 403,
      message: 'Invalid or missing CSRF token',
    });
  });
});

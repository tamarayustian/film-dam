export interface ApiError {
  code: string;
  message: string;
}

export interface ApiEnvelope<T> {
  ok: boolean;
  status?: number;
  data?: T;
  error?: ApiError;
}

export interface BootstrapCapabilities {
  library: boolean;
  review: boolean;
  people: boolean;
  actions: boolean;
  jobs?: boolean;
  manage_events?: boolean;
}

export interface BootstrapFieldIds {
  person_field: number;
  action_field: number;
  view_title_field: number;
  filename_field: number;
}

export interface BootstrapData {
  user: {
    ref: number;
    username: string;
    fullname: string;
  };
  csrf_token: string;
  base_url: string;
  plugin_url: string;
  capabilities: BootstrapCapabilities;
  field_ids: BootstrapFieldIds;
}

let csrfToken: string | null = null;
let apiBaseUrl: string | null = null;

export function configureApi(opts: { csrfToken: string; apiBaseUrl: string }): void {
  csrfToken = opts.csrfToken;
  apiBaseUrl = opts.apiBaseUrl;
}

export function getApiBaseUrl(): string {
  return apiBaseUrl ?? '/plugins/hmcc_workspace';
}

export class ApiRequestError extends Error {
  code: string;
  status: number;

  constructor(code: string, message: string, status: number) {
    super(message);
    this.name = 'ApiRequestError';
    this.code = code;
    this.status = status;
  }
}

/**
 * POST a JSON action to the HMCC Workspace API. The CSRF token is sent in the
 * X-HMCC-CSRF header (set via configureApi). A non-ok envelope is raised as an
 * ApiRequestError carrying the server error code/message/status.
 */
export async function apiCall<T>(action: string, input: Record<string, unknown> = {}): Promise<T> {
  const url = `${getApiBaseUrl()}/pages/api.php`;
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  if (csrfToken) {
    headers['X-HMCC-CSRF'] = csrfToken;
  }

  const response = await fetch(url, {
    method: 'POST',
    headers,
    body: JSON.stringify({ action, ...input }),
  });

  const envelope = (await response.json()) as ApiEnvelope<T>;
  if (!envelope.ok) {
    const error = envelope.error ?? { code: 'unknown', message: 'Request failed' };
    throw new ApiRequestError(error.code, error.message, envelope.status ?? response.status);
  }
  return envelope.data as T;
}

/**
 * POST a multipart action (currently only review.batches.upload). The browser
 * sets the multipart boundary; only the CSRF header is added explicitly.
 */
export async function apiUpload<T>(action: string, formData: FormData): Promise<T> {
  const url = `${getApiBaseUrl()}/pages/api.php`;
  const headers: Record<string, string> = {};
  if (csrfToken) {
    headers['X-HMCC-CSRF'] = csrfToken;
  }
  formData.set('action', action);

  const response = await fetch(url, {
    method: 'POST',
    headers,
    body: formData,
  });

  const envelope = (await response.json()) as ApiEnvelope<T>;
  if (!envelope.ok) {
    const error = envelope.error ?? { code: 'unknown', message: 'Request failed' };
    throw new ApiRequestError(error.code, error.message, envelope.status ?? response.status);
  }
  return envelope.data as T;
}

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type { BootstrapData, JobsListResult, JobSummary } from '../lib/types';
import JobsPage from './JobsPage';

vi.mock('../lib/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../lib/api')>();
  return { ...actual, apiCall: vi.fn() };
});

const mockedApiCall = vi.mocked(apiCall);

const bootstrap: BootstrapData = {
  user: { ref: 1, username: 'admin', fullname: 'Admin user' },
  csrf_token: 'csrf-token',
  base_url: 'http://localhost:8082',
  plugin_url: '/plugins/hmcc_workspace',
  capabilities: { library: true, review: true, people: true, actions: true, jobs: true },
  field_ids: { person_field: 29, action_field: 5, view_title_field: 8, filename_field: 51 },
};

function makeJob(overrides: Partial<JobSummary> = {}): JobSummary {
  return {
    id: 1,
    type: 'analyze_item',
    status: 'queued',
    dedupe_key: 'analyze_item:101',
    payload: { item_id: 11, resource_id: 101 },
    priority: 50,
    attempts: 0,
    max_attempts: 3,
    available_at: '2026-12-19 10:00:00',
    locked_at: null,
    locked_by: null,
    last_error: null,
    result: null,
    result_json: null,
    created_at: '2026-12-19 09:59:00',
    updated_at: '2026-12-19 09:59:00',
    finished_at: null,
    ...overrides,
  };
}

function makeListResult(
  items: JobSummary[],
  overrides: Partial<JobsListResult> = {},
): JobsListResult {
  return {
    items,
    total: items.length,
    page: 1,
    per_page: 25,
    total_pages: 1,
    counts: { queued: 0, running: 0, succeeded: 0, failed: 0, cancelled: 0 },
    ...overrides,
  };
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

afterEach(() => {
  cleanup();
});

beforeEach(() => {
  mockedApiCall.mockReset();
});

describe('JobsPage', () => {
  it('renders jobs, counts, metadata, errors and results with retry only on failed/cancelled rows', async () => {
    const queued = makeJob({
      id: 1,
      type: 'analyze_item',
      status: 'queued',
      dedupe_key: 'analyze_item:101',
      attempts: 1,
      max_attempts: 3,
    });
    const running = makeJob({
      id: 2,
      type: 'group_duplicates',
      status: 'running',
      dedupe_key: 'group_duplicates:7',
      attempts: 2,
      max_attempts: 3,
      priority: 40,
      locked_at: '2026-12-19 10:01:00',
      locked_by: 'worker-a',
    });
    const succeeded = makeJob({
      id: 3,
      type: 'detect_faces_item',
      status: 'succeeded',
      dedupe_key: 'detect_faces_item:103',
      attempts: 1,
      result: { faces: 2, ok: true },
      result_json: '{"faces":2,"ok":true}',
      finished_at: '2026-12-19 10:02:05',
    });
    const failed = makeJob({
      id: 4,
      type: 'suggest_actions',
      status: 'failed',
      dedupe_key: 'suggest_actions:104',
      attempts: 3,
      max_attempts: 3,
      last_error: 'Ollama timeout',
      result_json: '{"partial":true}',
      result: { partial: true },
      finished_at: '2026-12-19 10:05:00',
    });
    const cancelled = makeJob({
      id: 5,
      type: 'cluster_faces',
      status: 'cancelled',
      dedupe_key: 'cluster_faces:7',
      attempts: 0,
      max_attempts: 4,
      last_error: 'cancelled by operator',
      finished_at: '2026-12-19 10:04:10',
    });
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'jobs.list') {
        return makeListResult([queued, running, succeeded, failed, cancelled], {
          total: 5,
          counts: { queued: 1, running: 1, succeeded: 1, failed: 1, cancelled: 1 },
        });
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<JobsPage bootstrap={bootstrap} />);

    expect(await screen.findByRole('heading', { name: 'Jobs' })).toBeInTheDocument();
    expect(mockedApiCall).toHaveBeenCalledWith('jobs.list', { page: 1, per_page: 25 });
    expect(screen.getByTestId('job-count-all')).toHaveTextContent('5');
    expect(screen.getByTestId('job-count-queued')).toHaveTextContent('1');
    expect(screen.getByTestId('job-count-failed')).toHaveTextContent('1');
    expect(screen.getByTestId('job-count-cancelled')).toHaveTextContent('1');

    const queuedCard = screen.getByTestId('job-1');
    expect(within(queuedCard).getByText('analyze_item')).toBeInTheDocument();
    expect(within(queuedCard).getByText('Queued')).toBeInTheDocument();
    expect(within(queuedCard).getByText('1 / 3')).toBeInTheDocument();
    expect(within(queuedCard).getByText('2026-12-19 10:00:00')).toBeInTheDocument();
    expect(within(queuedCard).getByText('2026-12-19 09:59:00')).toBeInTheDocument();
    expect(within(queuedCard).queryByRole('button', { name: /retry/i })).not.toBeInTheDocument();

    const runningCard = screen.getByTestId('job-2');
    expect(within(runningCard).getByText('Running')).toBeInTheDocument();
    expect(within(runningCard).getByText('group_duplicates')).toBeInTheDocument();
    expect(within(runningCard).queryByRole('button', { name: /retry/i })).not.toBeInTheDocument();

    const succeededCard = screen.getByTestId('job-3');
    expect(within(succeededCard).getByText('Succeeded')).toBeInTheDocument();
    expect(within(succeededCard).getByText(/\{"faces":2,"ok":true\}/)).toBeInTheDocument();
    expect(within(succeededCard).getByText('2026-12-19 10:02:05')).toBeInTheDocument();
    expect(within(succeededCard).queryByRole('button', { name: /retry/i })).not.toBeInTheDocument();

    const failedCard = screen.getByTestId('job-4');
    expect(within(failedCard).getByText('Failed')).toBeInTheDocument();
    expect(within(failedCard).getByText(/ollama timeout/i)).toBeInTheDocument();
    expect(within(failedCard).getByText(/\{"partial":true\}/)).toBeInTheDocument();
    expect(within(failedCard).getByRole('button', { name: /retry job 4/i })).toBeEnabled();

    const cancelledCard = screen.getByTestId('job-5');
    expect(within(cancelledCard).getByText('Cancelled')).toBeInTheDocument();
    expect(within(cancelledCard).getByText(/cancelled by operator/i)).toBeInTheDocument();
    expect(within(cancelledCard).getByRole('button', { name: /retry job 5/i })).toBeEnabled();
  });

  it('sends the status filter and refresh reloads the first page', async () => {
    mockedApiCall.mockImplementation(async () => makeListResult([makeJob()]));

    render(<JobsPage bootstrap={bootstrap} />);
    await screen.findByTestId('job-1');

    fireEvent.change(screen.getByLabelText(/^status$/i), { target: { value: 'failed' } });

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('jobs.list', {
        page: 1,
        per_page: 25,
        status: 'failed',
      });
    });

    const callsBefore = mockedApiCall.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: /refresh/i }));
    await waitFor(() => {
      expect(mockedApiCall.mock.calls.length).toBeGreaterThan(callsBefore);
    });
    expect(mockedApiCall).toHaveBeenLastCalledWith('jobs.list', {
      page: 1,
      per_page: 25,
      status: 'failed',
    });
  });

  it('retries explicitly, updates optimistically, refreshes and rolls back on error', async () => {
    const failedJob = makeJob({
      id: 4,
      type: 'suggest_actions',
      status: 'failed',
      attempts: 3,
      max_attempts: 3,
      last_error: 'Ollama timeout',
      finished_at: '2026-12-19 10:05:00',
    });
    let listCalls = 0;
    const retryDeferred = deferred<JobSummary>();
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'jobs.list') {
        listCalls += 1;
        if (listCalls === 1) {
          return makeListResult([failedJob], {
            counts: { queued: 0, running: 0, succeeded: 0, failed: 1, cancelled: 0 },
          });
        }
        return makeListResult(
          [{ ...failedJob, status: 'queued', attempts: 0, last_error: null, finished_at: null }],
          { counts: { queued: 1, running: 0, succeeded: 0, failed: 0, cancelled: 0 } },
        );
      }
      if (action === 'jobs.retry') {
        return retryDeferred.promise;
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<JobsPage bootstrap={bootstrap} />);
    const card = await screen.findByTestId('job-4');
    expect(within(card).getByText('Failed')).toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('jobs.retry', expect.anything());

    fireEvent.click(within(card).getByRole('button', { name: /retry job 4/i }));
    expect(mockedApiCall).toHaveBeenCalledWith('jobs.retry', { job_id: 4 });
    expect(within(card).getByText('Queued')).toBeInTheDocument();
    expect(within(card).queryByRole('button', { name: /retry/i })).not.toBeInTheDocument();

    retryDeferred.resolve({ ...failedJob, status: 'queued', attempts: 0, last_error: null, finished_at: null });
    await waitFor(() => {
      expect(listCalls).toBeGreaterThanOrEqual(2);
    });
    expect(await screen.findByText(/job #4 queued for retry/i)).toBeInTheDocument();

    // Error rollback path with a fresh render.
    cleanup();
    mockedApiCall.mockReset();
    const rejectedRetry = deferred<JobSummary>();
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'jobs.list') {
        return makeListResult([failedJob], {
          counts: { queued: 0, running: 0, succeeded: 0, failed: 1, cancelled: 0 },
        });
      }
      if (action === 'jobs.retry') {
        return rejectedRetry.promise;
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<JobsPage bootstrap={bootstrap} />);
    const rollbackCard = await screen.findByTestId('job-4');
    fireEvent.click(within(rollbackCard).getByRole('button', { name: /retry job 4/i }));
    expect(within(rollbackCard).getByText('Queued')).toBeInTheDocument();

    rejectedRetry.reject(new Error('Permission denied'));
    expect(await screen.findByRole('alert')).toHaveTextContent(/permission denied/i);
    await waitFor(() => {
      expect(within(rollbackCard).getByText('Failed')).toBeInTheDocument();
    });
    expect(within(rollbackCard).getByRole('button', { name: /retry job 4/i })).toBeEnabled();
    expect(within(rollbackCard).getByText(/ollama timeout/i)).toBeInTheDocument();
  });

  it('loads more jobs with pagination and appends without duplicates', async () => {
    const first = makeJob({ id: 1, type: 'analyze_item' });
    const second = makeJob({ id: 2, type: 'group_duplicates', status: 'succeeded' });
    const third = makeJob({ id: 3, type: 'cluster_faces', status: 'succeeded' });
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'jobs.list') {
        const page = (input as { page?: number }).page ?? 1;
        if (page === 1) {
          return makeListResult([first, second], { total: 3, per_page: 2, total_pages: 2 });
        }
        return makeListResult([second, third], { total: 3, page: 2, per_page: 2, total_pages: 2 });
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<JobsPage bootstrap={bootstrap} />);
    await screen.findByTestId('job-1');
    expect(screen.queryByTestId('job-3')).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /load more/i }));

    expect(await screen.findByTestId('job-3')).toBeInTheDocument();
    expect(screen.getAllByTestId(/^job-\d+$/)).toHaveLength(3);
    expect(mockedApiCall).toHaveBeenCalledWith('jobs.list', { page: 2, per_page: 25 });
    await waitFor(() => {
      expect(screen.queryByRole('button', { name: /load more/i })).not.toBeInTheDocument();
    });
  });

  it('keeps loaded pages when retrying a job and uses total_pages for pagination', async () => {
    const failed = makeJob({ id: 4, type: 'suggest_actions', status: 'failed', attempts: 3, max_attempts: 3 });
    const running = makeJob({ id: 5, type: 'analyze_item', status: 'succeeded' });
    const page2Job = makeJob({ id: 9, type: 'cluster_faces', status: 'succeeded' });
    let retried = false;
    const listCalls: number[] = [];
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'jobs.list') {
        const requestedPage = (input as { page?: number }).page ?? 1;
        listCalls.push(requestedPage);
        if (requestedPage === 1) {
          return makeListResult(
            [retried ? { ...failed, status: 'queued', attempts: 0 } : failed, running],
            { total: 3, page: 1, per_page: 2, total_pages: 2 },
          );
        }
        return makeListResult([page2Job], { total: 3, page: 2, per_page: 2, total_pages: 2 });
      }
      if (action === 'jobs.retry') {
        retried = true;
        return { ...failed, status: 'queued', attempts: 0 };
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<JobsPage bootstrap={bootstrap} />);
    await screen.findByTestId('job-4');
    fireEvent.click(screen.getByRole('button', { name: /load more/i }));
    expect(await screen.findByTestId('job-9')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /load more/i })).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /retry job 4/i }));
    await waitFor(() => {
      expect(listCalls.filter((p) => p === 1).length).toBeGreaterThanOrEqual(2);
      expect(listCalls.filter((p) => p === 2).length).toBeGreaterThanOrEqual(2);
    });
    expect(mockedApiCall).toHaveBeenCalledWith('jobs.retry', { job_id: 4 });
    expect(screen.getByTestId('job-9')).toBeInTheDocument();
    expect(screen.getAllByTestId(/^job-\d+$/)).toHaveLength(3);
    await waitFor(() => {
      expect(within(screen.getByTestId('job-4')).getByText('Queued')).toBeInTheDocument();
    });
  });

  it('shows an unavailable state with no API calls or controls for non-job-admins', async () => {
    render(
      <JobsPage
        bootstrap={{
          ...bootstrap,
          capabilities: { ...bootstrap.capabilities, jobs: false },
        }}
      />,
    );

    expect(screen.getByText(/job status is not available for your account/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /retry/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /refresh/i })).not.toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalled();
  });

  it('shows loading, error with retry and empty states', async () => {
    const loading = deferred<JobsListResult>();
    mockedApiCall.mockImplementationOnce(() => loading.promise);
    render(<JobsPage bootstrap={bootstrap} />);
    expect(screen.getByText(/loading jobs/i)).toBeInTheDocument();
    loading.resolve(
      makeListResult([], {
        counts: { queued: 0, running: 0, succeeded: 0, failed: 0, cancelled: 0 },
      }),
    );
    expect(await screen.findByText('No jobs')).toBeInTheDocument();
    cleanup();

    mockedApiCall.mockReset();
    mockedApiCall.mockRejectedValueOnce(new Error('Service unavailable'));
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'jobs.list') {
        return makeListResult([makeJob({ id: 9, type: 'analyze_item' })]);
      }
      throw new Error(`unexpected action ${action}`);
    });
    render(<JobsPage bootstrap={bootstrap} />);
    expect(await screen.findByRole('alert')).toHaveTextContent(/service unavailable/i);
    fireEvent.click(screen.getByRole('button', { name: /try again/i }));
    expect(await screen.findByTestId('job-9')).toBeInTheDocument();

    cleanup();
    mockedApiCall.mockReset();
    mockedApiCall.mockImplementation(async () =>
      makeListResult([], {
        counts: { queued: 0, running: 0, succeeded: 0, failed: 1, cancelled: 0 },
      }),
    );
    render(<JobsPage bootstrap={bootstrap} />);
    await screen.findByText('No jobs');
    fireEvent.change(screen.getByLabelText(/^status$/i), { target: { value: 'failed' } });
    expect(await screen.findByText(/there are no failed jobs/i)).toBeInTheDocument();
  });
});

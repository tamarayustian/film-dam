import { useEffect, useRef, useState } from 'react';
import { apiCall } from '../lib/api';
import type { BootstrapData, JobStatus, JobsListResult, JobSummary } from '../lib/types';
import { useBootstrap } from '../hooks/useBootstrap';

const PAGE_SIZE = 25;

const STATUS_ORDER: JobStatus[] = ['queued', 'running', 'succeeded', 'failed', 'cancelled'];

interface JobsPageProps {
  bootstrap?: BootstrapData | null;
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

function capitalize(value: string): string {
  if (!value) {
    return '';
  }
  return value.charAt(0).toUpperCase() + value.slice(1);
}

function emptyCounts(): Record<JobStatus, number> {
  return { queued: 0, running: 0, succeeded: 0, failed: 0, cancelled: 0 };
}

function normalizeCounts(raw: Partial<Record<JobStatus, number>> | undefined): Record<JobStatus, number> {
  const counts = emptyCounts();
  if (!raw) {
    return counts;
  }
  for (const status of STATUS_ORDER) {
    const value = raw[status];
    if (typeof value === 'number' && Number.isFinite(value)) {
      counts[status] = value;
    }
  }
  return counts;
}

function truncate(value: string, max = 160): string {
  return value.length > max ? `${value.slice(0, max)}…` : value;
}

function summarizeResult(job: JobSummary): string | null {
  if (job.result !== null && job.result !== undefined) {
    if (typeof job.result === 'string') {
      return truncate(job.result);
    }
    try {
      return truncate(JSON.stringify(job.result));
    } catch {
      return null;
    }
  }
  if (job.result_json) {
    return truncate(job.result_json);
  }
  return null;
}

function canRetry(job: JobSummary): boolean {
  return job.status === 'failed' || job.status === 'cancelled';
}

function totalPagesFromResult(result: JobsListResult, fallbackPerPage: number): number {
  if (
    typeof result.total_pages === 'number' &&
    Number.isFinite(result.total_pages) &&
    result.total_pages >= 0
  ) {
    return result.total_pages;
  }
  const total = typeof result.total === 'number' && Number.isFinite(result.total) ? result.total : 0;
  const perPage =
    typeof result.per_page === 'number' && Number.isFinite(result.per_page) && result.per_page > 0
      ? result.per_page
      : fallbackPerPage;
  const pages = Math.ceil(total / perPage);
  return pages > 0 ? pages : 0;
}

export default function JobsPage({ bootstrap: bootstrapProp = null }: JobsPageProps) {
  const bootstrap = useBootstrap(bootstrapProp);
  const canAdmin = Boolean(bootstrap?.capabilities?.jobs);

  const [statusFilter, setStatusFilter] = useState('');
  const [items, setItems] = useState<JobSummary[]>([]);
  const [total, setTotal] = useState(0);
  const [totalPages, setTotalPages] = useState(0);
  const [counts, setCounts] = useState<Record<JobStatus, number>>(() => emptyCounts());
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  const [retryingIds, setRetryingIds] = useState<Set<number>>(() => new Set());
  const [actionError, setActionError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const searchGenerationRef = useRef(0);
  const loadMoreRequestRef = useRef(0);

  useEffect(() => {
    if (!canAdmin) {
      return;
    }
    let cancelled = false;
    const generation = ++searchGenerationRef.current;
    loadMoreRequestRef.current += 1;
    setLoadingMore(false);
    async function loadFirstPage() {
      setLoading(true);
      setError(null);
      try {
        const input: Record<string, unknown> = { page: 1, per_page: PAGE_SIZE };
        if (statusFilter) {
          input.status = statusFilter;
        }
        const result = await apiCall<JobsListResult>('jobs.list', input);
        if (cancelled || generation !== searchGenerationRef.current) {
          return;
        }
        setItems(Array.isArray(result.items) ? result.items : []);
        setTotal(typeof result.total === 'number' ? result.total : 0);
        setCounts(normalizeCounts(result.counts));
        setTotalPages(totalPagesFromResult(result, PAGE_SIZE));
        setPage(1);
      } catch (err) {
        if (cancelled || generation !== searchGenerationRef.current) {
          return;
        }
        setItems([]);
        setTotal(0);
        setTotalPages(0);
        setCounts(emptyCounts());
        setError(errorMessage(err, 'Could not load background jobs.'));
      } finally {
        if (!cancelled && generation === searchGenerationRef.current) {
          setLoading(false);
        }
      }
    }
    void loadFirstPage();
    return () => {
      cancelled = true;
    };
  }, [canAdmin, statusFilter, reloadKey]);

  async function loadMore() {
    if (loadingMore || loading) {
      return;
    }
    const generation = searchGenerationRef.current;
    const requestId = ++loadMoreRequestRef.current;
    const nextPage = page + 1;
    setLoadingMore(true);
    setActionError(null);
    try {
      const input: Record<string, unknown> = { page: nextPage, per_page: PAGE_SIZE };
      if (statusFilter) {
        input.status = statusFilter;
      }
      const result = await apiCall<JobsListResult>('jobs.list', input);
      if (generation !== searchGenerationRef.current || requestId !== loadMoreRequestRef.current) {
        return;
      }
      setItems((current) => {
        const seen = new Set(current.map((entry) => entry.id));
        const additions = (result.items ?? []).filter((entry) => !seen.has(entry.id));
        return [...current, ...additions];
      });
      setTotal((current) => (typeof result.total === 'number' ? result.total : current));
      if (result.counts) {
        setCounts(normalizeCounts(result.counts));
      }
      setTotalPages(totalPagesFromResult(result, PAGE_SIZE));
      setPage(nextPage);
    } catch (err) {
      if (generation !== searchGenerationRef.current || requestId !== loadMoreRequestRef.current) {
        return;
      }
      setActionError(errorMessage(err, 'Could not load more jobs.'));
    } finally {
      if (requestId === loadMoreRequestRef.current) {
        setLoadingMore(false);
      }
    }
  }

  async function retryJob(job: JobSummary) {
    if (!canAdmin || !canRetry(job) || retryingIds.has(job.id)) {
      return;
    }
    const previous = job;
    setActionError(null);
    setNotice(null);
    setRetryingIds((current) => new Set(current).add(job.id));
    setItems((current) =>
      current.map((entry) =>
        entry.id === job.id
          ? {
              ...entry,
              status: 'queued',
              attempts: 0,
              locked_at: null,
              locked_by: null,
              last_error: null,
              result: null,
              result_json: null,
              finished_at: null,
            }
          : entry,
      ),
    );
    try {
      const updated = await apiCall<JobSummary>('jobs.retry', { job_id: job.id });
      setItems((current) =>
        current.map((entry) => (entry.id === job.id ? { ...entry, ...updated } : entry)),
      );
      setNotice(`Job #${job.id} queued for retry.`);
      // Refresh every currently loaded page instead of resetting to page 1 so
      // a retry on a later page never discards already-loaded jobs.
      const refreshGeneration = searchGenerationRef.current;
      try {
        const refreshPageCount = page;
        const refreshFilter = statusFilter;
        const refreshed: JobSummary[] = [];
        const seen = new Set<number>();
        let latestTotal = total;
        let latestCounts = counts;
        let latestTotalPages = totalPages;
        for (let p = 1; p <= refreshPageCount; p += 1) {
          const input: Record<string, unknown> = { page: p, per_page: PAGE_SIZE };
          if (refreshFilter) {
            input.status = refreshFilter;
          }
          const result = await apiCall<JobsListResult>('jobs.list', input);
          if (refreshGeneration !== searchGenerationRef.current) {
            return;
          }
          for (const entry of result.items ?? []) {
            if (!seen.has(entry.id)) {
              seen.add(entry.id);
              refreshed.push(entry);
            }
          }
          if (typeof result.total === 'number') {
            latestTotal = result.total;
          }
          if (result.counts) {
            latestCounts = normalizeCounts(result.counts);
          }
          latestTotalPages = totalPagesFromResult(result, PAGE_SIZE);
        }
        setItems(refreshed);
        setTotal(latestTotal);
        setCounts(latestCounts);
        setTotalPages(latestTotalPages);
      } catch (refreshErr) {
        if (refreshGeneration !== searchGenerationRef.current) {
          return;
        }
        setActionError(
          errorMessage(refreshErr, 'Job was retried, but the job list could not be refreshed.'),
        );
      }
    } catch (err) {
      setItems((current) =>
        current.map((entry) => (entry.id === job.id ? previous : entry)),
      );
      setActionError(errorMessage(err, 'Could not retry the job.'));
    } finally {
      setRetryingIds((current) => {
        const next = new Set(current);
        next.delete(job.id);
        return next;
      });
    }
  }

  if (!canAdmin) {
    return (
      <section className="hmcc-jobs" aria-labelledby="hmcc-jobs-heading">
        <div className="hmcc-library-heading-row">
          <div>
            <h1 id="hmcc-jobs-heading">Jobs</h1>
            <p className="hmcc-muted">Background analysis and enrichment queue status.</p>
          </div>
        </div>
        <div className="hmcc-empty">
          <h2>Job status unavailable</h2>
          <p className="hmcc-muted">Job status is not available for your account.</p>
        </div>
      </section>
    );
  }

  const hasMore = page < totalPages;
  const allCount = STATUS_ORDER.reduce((sum, status) => sum + (counts[status] ?? 0), 0);

  return (
    <section className="hmcc-jobs" aria-labelledby="hmcc-jobs-heading">
      <div className="hmcc-library-heading-row">
        <div>
          <h1 id="hmcc-jobs-heading">Jobs</h1>
          <p className="hmcc-muted">
            Background analysis, duplicate grouping, face and action enrichment queue status.
            Failed and cancelled jobs stay visible until an admin retries them.
          </p>
        </div>
        <div className="hmcc-jobs-toolbar">
          <label className="hmcc-jobs-filter" htmlFor="hmcc-jobs-status">
            <span>Status</span>
            <select
              id="hmcc-jobs-status"
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
            >
              <option value="">All statuses</option>
              {STATUS_ORDER.map((status) => (
                <option key={status} value={status}>
                  {capitalize(status)}
                </option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="hmcc-button"
            onClick={() => setReloadKey((key) => key + 1)}
            disabled={loading}
          >
            Refresh
          </button>
        </div>
      </div>

      <dl className="hmcc-job-counts" aria-label="Job counts by status">
        <div className="hmcc-job-count">
          <dt>All</dt>
          <dd data-testid="job-count-all">{allCount}</dd>
        </div>
        {STATUS_ORDER.map((status) => (
          <div key={status} className={`hmcc-job-count hmcc-job-count-${status}`}>
            <dt>{capitalize(status)}</dt>
            <dd data-testid={`job-count-${status}`}>{counts[status] ?? 0}</dd>
          </div>
        ))}
      </dl>

      {notice ? (
        <div className="hmcc-action-notice" role="status" aria-live="polite">
          <span>{notice}</span>
        </div>
      ) : null}

      {actionError ? (
        <div className="hmcc-review-notice hmcc-review-notice-error" role="alert">
          <p>{actionError}</p>
        </div>
      ) : null}

      {loading ? (
        <p className="hmcc-state" role="status">
          Loading jobs…
        </p>
      ) : error ? (
        <div className="hmcc-state hmcc-error" role="alert">
          <p>{error}</p>
          <button type="button" className="hmcc-button" onClick={() => setReloadKey((key) => key + 1)}>
            Try again
          </button>
        </div>
      ) : items.length === 0 ? (
        <div className="hmcc-empty">
          <h2>No jobs</h2>
          <p className="hmcc-muted">
            {statusFilter
              ? `There are no ${statusFilter} jobs in the queue.`
              : 'There are no background jobs in the queue.'}
          </p>
        </div>
      ) : (
        <>
          <p className="hmcc-jobs-summary hmcc-muted" role="status">
            Showing {items.length} of {total} {total === 1 ? 'job' : 'jobs'}
            {statusFilter ? ` (${statusFilter})` : ''}.
          </p>
          <ul className="hmcc-job-list" aria-label="Background jobs">
            {items.map((job) => {
              const retryable = canRetry(job);
              const busy = retryingIds.has(job.id);
              const resultSummary = summarizeResult(job);
              return (
                <li key={job.id} className="hmcc-job-card" data-testid={`job-${job.id}`}>
                  <div className="hmcc-job-card-head">
                    <div>
                      <h2 className="hmcc-job-title">
                        <span className="hmcc-job-type">{job.type}</span>
                        <span className="hmcc-job-id hmcc-muted"> #{job.id}</span>
                      </h2>
                      {job.dedupe_key ? (
                        <p className="hmcc-job-key hmcc-muted">Key: {job.dedupe_key}</p>
                      ) : null}
                    </div>
                    <div className="hmcc-job-card-actions">
                      <span
                        className={`hmcc-status-badge hmcc-job-status hmcc-job-status-${job.status}`}
                        data-status={job.status}
                      >
                        {capitalize(job.status)}
                      </span>
                      {retryable ? (
                        <button
                          type="button"
                          className="hmcc-button hmcc-jobs-retry"
                          onClick={() => retryJob(job)}
                          disabled={busy}
                          aria-label={`Retry job ${job.id}`}
                        >
                          {busy ? 'Retrying…' : 'Retry'}
                        </button>
                      ) : null}
                    </div>
                  </div>

                  <dl className="hmcc-job-meta">
                    <div>
                      <dt>Attempts</dt>
                      <dd>
                        {job.attempts} / {job.max_attempts}
                      </dd>
                    </div>
                    <div>
                      <dt>Priority</dt>
                      <dd>{job.priority}</dd>
                    </div>
                    <div>
                      <dt>Available</dt>
                      <dd>{job.available_at || '—'}</dd>
                    </div>
                    <div>
                      <dt>Created</dt>
                      <dd>{job.created_at || '—'}</dd>
                    </div>
                    <div>
                      <dt>Finished</dt>
                      <dd>{job.finished_at || '—'}</dd>
                    </div>
                  </dl>

                  {job.last_error ? (
                    <p className="hmcc-job-error">
                      <strong>Last error:</strong> {job.last_error}
                    </p>
                  ) : null}
                  {resultSummary ? (
                    <p className="hmcc-job-result">
                      <strong>Result:</strong> {resultSummary}
                    </p>
                  ) : null}
                </li>
              );
            })}
          </ul>
          {hasMore ? (
            <div className="hmcc-load-more">
              <button
                type="button"
                className="hmcc-button"
                onClick={loadMore}
                disabled={loadingMore}
              >
                {loadingMore ? 'Loading…' : 'Load more'}
              </button>
            </div>
          ) : null}
        </>
      )}
    </section>
  );
}

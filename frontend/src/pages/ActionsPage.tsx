import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { apiCall } from '../lib/api';
import type {
  ActionBackfillResult,
  ActionDecisionResult,
  ActionPendingFilters,
  ActionPendingResult,
  ActionSuggestion,
  BootstrapData,
} from '../lib/types';
import { useBootstrap } from '../hooks/useBootstrap';
import { ACTION_LABELS } from './AssetPanel';

const PAGE_SIZE = 20;

interface ActionsPageProps {
  bootstrap?: BootstrapData | null;
}

type BulkDecision = 'approved' | 'rejected';

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

function humanizeLabel(label: string): string {
  if (!label) {
    return '';
  }
  const spaced = label.replace(/_/g, ' ');
  return spaced.charAt(0).toUpperCase() + spaced.slice(1);
}

function capitalizeStatus(status: string): string {
  if (!status) {
    return '';
  }
  return status.charAt(0).toUpperCase() + status.slice(1);
}

function formatConfidence(confidence: number | null | undefined): string {
  if (typeof confidence !== 'number' || !Number.isFinite(confidence)) {
    return '—';
  }
  return `${Math.round(confidence * 100)}%`;
}

function parsePositiveInteger(value: string): number | null {
  const trimmed = value.trim();
  if (!/^\d+$/.test(trimmed)) {
    return null;
  }
  const parsed = Number(trimmed);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
}

function buildPendingFilters(
  eventFilter: string,
  minConfidenceFilter: string,
  labelFilter: string,
): ActionPendingFilters {
  const filters: ActionPendingFilters = {};
  const eventId = parsePositiveInteger(eventFilter);
  if (eventId !== null) {
    filters.event_id = eventId;
  }
  const confidenceTrimmed = minConfidenceFilter.trim();
  if (confidenceTrimmed !== '') {
    const min = Number(confidenceTrimmed);
    if (Number.isFinite(min) && min >= 0 && min <= 1) {
      filters.min_confidence = min;
    }
  }
  if (labelFilter !== '') {
    filters.label = labelFilter;
  }
  return filters;
}

interface BulkDialogProps {
  decision: BulkDecision;
  count: number;
  submitting: boolean;
  onCancel: () => void;
  onConfirm: () => void;
}

function BulkDecisionDialog({ decision, count, submitting, onCancel, onConfirm }: BulkDialogProps) {
  const approving = decision === 'approved';
  const title = approving ? 'Approve selected suggestions' : 'Reject selected suggestions';
  return (
    <div className="hmcc-modal-backdrop">
      <div
        className="hmcc-modal hmcc-actions-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="hmcc-bulk-dialog-title"
      >
        <div className="hmcc-modal-header">
          <h2 id="hmcc-bulk-dialog-title">{title}</h2>
        </div>
        <p className="hmcc-muted">
          {approving
            ? `Approve ${count} selected ${count === 1 ? 'suggestion' : 'suggestions'}? Approved labels are written to the resource and become searchable immediately.`
            : `Reject ${count} selected ${count === 1 ? 'suggestion' : 'suggestions'}? Rejected labels are not searchable; manually added tags are never removed.`}
        </p>
        <p className="hmcc-muted">
          Nothing changes until you confirm this human review decision.
        </p>
        <div className="hmcc-modal-actions">
          <button type="button" className="hmcc-button" onClick={onCancel} disabled={submitting}>
            Cancel
          </button>
          <button
            type="button"
            className="hmcc-button hmcc-button-primary"
            onClick={onConfirm}
            disabled={submitting}
          >
            {submitting ? 'Saving…' : approving ? 'Confirm approve' : 'Confirm reject'}
          </button>
        </div>
      </div>
    </div>
  );
}

interface BackfillDialogProps {
  eventId: number | null;
  collectionId: number | null;
  limit: number | null;
  submitting: boolean;
  onCancel: () => void;
  onConfirm: () => void;
}

function BackfillDialog({
  eventId,
  collectionId,
  limit,
  submitting,
  onCancel,
  onConfirm,
}: BackfillDialogProps) {
  const scopeParts: string[] = [];
  if (eventId !== null) {
    scopeParts.push(`event #${eventId}`);
  }
  if (collectionId !== null) {
    scopeParts.push(`collection #${collectionId}`);
  }
  return (
    <div className="hmcc-modal-backdrop">
      <div
        className="hmcc-modal hmcc-actions-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="hmcc-backfill-dialog-title"
      >
        <div className="hmcc-modal-header">
          <h2 id="hmcc-backfill-dialog-title">Confirm action analysis backfill</h2>
        </div>
        <p className="hmcc-muted">
          This queues local Ollama action suggestions for accepted assets in {scopeParts.join(' and ')}
          {limit !== null ? `, limited to ${limit} resources` : ''}. Local vision inference can use
          significant compute and take time; suggestions stay pending until a human reviews them.
        </p>
        <p className="hmcc-muted">
          No media leaves church infrastructure and nothing is auto-approved.
        </p>
        <div className="hmcc-modal-actions">
          <button type="button" className="hmcc-button" onClick={onCancel} disabled={submitting}>
            Cancel
          </button>
          <button
            type="button"
            className="hmcc-button hmcc-button-primary"
            onClick={onConfirm}
            disabled={submitting}
          >
            {submitting ? 'Starting…' : 'Confirm backfill'}
          </button>
        </div>
      </div>
    </div>
  );
}

export default function ActionsPage({ bootstrap: bootstrapProp = null }: ActionsPageProps) {
  const bootstrap = useBootstrap(bootstrapProp);
  const canReview = Boolean(bootstrap?.capabilities?.actions);

  const [eventFilter, setEventFilter] = useState('');
  const [minConfidenceFilter, setMinConfidenceFilter] = useState('');
  const [labelFilter, setLabelFilter] = useState('');

  const [items, setItems] = useState<ActionSuggestion[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  const [selectedIds, setSelectedIds] = useState<Set<number>>(() => new Set());
  const [bulkDialog, setBulkDialog] = useState<BulkDecision | null>(null);
  const [bulkSubmitting, setBulkSubmitting] = useState(false);
  const [bulkError, setBulkError] = useState<string | null>(null);

  const [decidingIds, setDecidingIds] = useState<Set<number>>(() => new Set());
  const [localStatuses, setLocalStatuses] = useState<Record<number, string>>({});
  const [decisionError, setDecisionError] = useState<string | null>(null);
  const [resetting, setResetting] = useState(false);
  const [lastDecision, setLastDecision] = useState<{
    suggestion: ActionSuggestion;
    decision: BulkDecision;
  } | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const [backfillEvent, setBackfillEvent] = useState('');
  const [backfillCollection, setBackfillCollection] = useState('');
  const [backfillLimit, setBackfillLimit] = useState('');
  const [backfillDialog, setBackfillDialog] = useState(false);
  const [backfillLoading, setBackfillLoading] = useState(false);
  const [backfillError, setBackfillError] = useState<string | null>(null);
  const [backfillResult, setBackfillResult] = useState<ActionBackfillResult | null>(null);
  const searchGenerationRef = useRef(0);
  const loadMoreRequestRef = useRef(0);

  useEffect(() => {
    if (!canReview) {
      return;
    }
    let cancelled = false;
    const generation = ++searchGenerationRef.current;
    loadMoreRequestRef.current += 1;
    setLoadingMore(false);
    setSelectedIds(new Set());
    async function loadFirstPage() {
      setLoading(true);
      setError(null);
      try {
        const filters = buildPendingFilters(eventFilter, minConfidenceFilter, labelFilter);
        const result = await apiCall<ActionPendingResult>('actions.pending', {
          filters,
          page: 1,
          per_page: PAGE_SIZE,
        });
        if (cancelled || generation !== searchGenerationRef.current) {
          return;
        }
        setItems(Array.isArray(result.items) ? result.items : []);
        setTotal(typeof result.total === 'number' ? result.total : 0);
        setPage(1);
      } catch (err) {
        if (cancelled || generation !== searchGenerationRef.current) {
          return;
        }
        setSelectedIds(new Set());
        setItems([]);
        setTotal(0);
        setError(errorMessage(err, 'Could not load pending action suggestions.'));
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
  }, [canReview, eventFilter, minConfidenceFilter, labelFilter, reloadKey]);

  const isSelected = (id: number) => selectedIds.has(id);
  const setSelected = (id: number, checked: boolean) => {
    setSelectedIds((current) => {
      const next = new Set(current);
      if (checked) {
        next.add(id);
      } else {
        next.delete(id);
      }
      return next;
    });
  };

  async function decideSuggestion(suggestion: ActionSuggestion, decision: 'approved' | 'rejected') {
    if (decidingIds.has(suggestion.id)) {
      return;
    }
    setDecisionError(null);
    setNotice(null);
    setDecidingIds((current) => new Set(current).add(suggestion.id));
    setLocalStatuses((current) => ({ ...current, [suggestion.id]: decision }));
    try {
      await apiCall<ActionDecisionResult>('actions.decide', {
        suggestion_id: suggestion.id,
        decision,
      });
      setLocalStatuses((current) => {
        const next = { ...current };
        delete next[suggestion.id];
        return next;
      });
      setLastDecision({ suggestion, decision });
      setNotice(
        `${decision === 'approved' ? 'Approved' : 'Rejected'} ${humanizeLabel(suggestion.label)} for asset #${suggestion.resource_id}.`,
      );
      setReloadKey((key) => key + 1);
    } catch (err) {
      setLocalStatuses((current) => {
        const next = { ...current };
        delete next[suggestion.id];
        return next;
      });
      setDecisionError(errorMessage(err, 'Could not update the suggestion.'));
    } finally {
      setDecidingIds((current) => {
        const next = new Set(current);
        next.delete(suggestion.id);
        return next;
      });
    }
  }

  async function resetLastDecision() {
    if (!lastDecision || resetting) {
      return;
    }
    const suggestion = lastDecision.suggestion;
    setDecisionError(null);
    setResetting(true);
    try {
      await apiCall<ActionDecisionResult>('actions.decide', {
        suggestion_id: suggestion.id,
        decision: 'pending',
      });
      setNotice(
        `Reset ${humanizeLabel(suggestion.label)} for asset #${suggestion.resource_id} to pending.`,
      );
      setLastDecision(null);
      setReloadKey((key) => key + 1);
    } catch (err) {
      setDecisionError(errorMessage(err, 'Could not reset the suggestion.'));
    } finally {
      setResetting(false);
    }
  }

  async function confirmBulkDecision() {
    if (bulkDialog === null || bulkSubmitting) {
      return;
    }
    const decision = bulkDialog;
    const ids = Array.from(selectedIds);
    setBulkSubmitting(true);
    setBulkError(null);
    setDecisionError(null);
    let succeeded = 0;
    const failures: string[] = [];
    for (const id of ids) {
      try {
        await apiCall<ActionDecisionResult>('actions.decide', {
          suggestion_id: id,
          decision,
        });
        succeeded += 1;
      } catch (err) {
        failures.push(errorMessage(err, 'Request failed'));
      }
    }
    setBulkSubmitting(false);
    setBulkDialog(null);
    setSelectedIds(new Set());
    setLastDecision(null);
    if (failures.length === 0) {
      setNotice(
        `${decision === 'approved' ? 'Approved' : 'Rejected'} ${succeeded} ${succeeded === 1 ? 'suggestion' : 'suggestions'}.`,
      );
    } else {
      setBulkError(
        `${succeeded} ${succeeded === 1 ? 'suggestion' : 'suggestions'} succeeded, ${failures.length} failed: ${failures[0]}`,
      );
    }
    setReloadKey((key) => key + 1);
  }

  async function handleLoadMore() {
    if (loadingMore || loading) {
      return;
    }
    const generation = searchGenerationRef.current;
    const requestId = ++loadMoreRequestRef.current;
    const nextPage = page + 1;
    const filters = buildPendingFilters(eventFilter, minConfidenceFilter, labelFilter);
    setLoadingMore(true);
    setError(null);
    try {
      const result = await apiCall<ActionPendingResult>('actions.pending', {
        filters,
        page: nextPage,
        per_page: PAGE_SIZE,
      });
      if (generation !== searchGenerationRef.current || requestId !== loadMoreRequestRef.current) {
        return;
      }
      setItems((current) => {
        const seen = new Set(current.map((entry) => entry.id));
        const additions = (result.items ?? []).filter((entry) => !seen.has(entry.id));
        return [...current, ...additions];
      });
      setTotal((current) => (typeof result.total === 'number' ? result.total : current));
      setPage(nextPage);
    } catch (err) {
      if (generation !== searchGenerationRef.current || requestId !== loadMoreRequestRef.current) {
        return;
      }
      setError(errorMessage(err, 'Could not load more suggestions.'));
    } finally {
      if (requestId === loadMoreRequestRef.current) {
        setLoadingMore(false);
      }
    }
  }

  const eventScope = parsePositiveInteger(backfillEvent);
  const collectionScope = parsePositiveInteger(backfillCollection);
  const limitScope = parsePositiveInteger(backfillLimit);
  const canRunBackfill =
    canReview && (eventScope !== null || collectionScope !== null) && !backfillLoading;

  function handleBackfillRequest(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!canRunBackfill) {
      return;
    }
    setBackfillError(null);
    setBackfillDialog(true);
  }

  async function confirmBackfill() {
    if (backfillLoading || (eventScope === null && collectionScope === null)) {
      return;
    }
    setBackfillLoading(true);
    setBackfillError(null);
    const payload: Record<string, unknown> = {};
    if (eventScope !== null) {
      payload.event_id = eventScope;
    }
    if (collectionScope !== null) {
      payload.collection_id = collectionScope;
    }
    if (limitScope !== null) {
      payload.limit = limitScope;
    }
    try {
      const result = await apiCall<ActionBackfillResult>('actions.backfill', payload);
      setBackfillResult(result);
      setBackfillDialog(false);
    } catch (err) {
      setBackfillError(errorMessage(err, 'Could not start action analysis backfill.'));
      setBackfillDialog(false);
    } finally {
      setBackfillLoading(false);
    }
  }

  const hasScope = eventScope !== null || collectionScope !== null;
  const hasMore = items.length < total;
  const labelOptions = useMemo(() => ['', ...ACTION_LABELS], []);

  if (!canReview) {
    return (
      <section className="hmcc-actions" aria-labelledby="hmcc-actions-heading">
        <div className="hmcc-library-heading-row">
          <div>
            <h1 id="hmcc-actions-heading">Action Review</h1>
            <p className="hmcc-muted">Review automatic action-tag suggestions before they become searchable.</p>
          </div>
        </div>
        <div className="hmcc-empty">
          <h2>Action review unavailable</h2>
          <p className="hmcc-muted">Action review is not available for your account.</p>
        </div>
      </section>
    );
  }

  return (
    <section className="hmcc-actions" aria-labelledby="hmcc-actions-heading">
      <div className="hmcc-library-heading-row">
        <div>
          <h1 id="hmcc-actions-heading">Action Review</h1>
          <p className="hmcc-muted">
            Approve or reject AI action-tag suggestions. Nothing becomes searchable until a human approves it.
          </p>
        </div>
      </div>

      <section className="hmcc-actions-pending" aria-labelledby="hmcc-pending-heading">
        <h2 id="hmcc-pending-heading">Pending Suggestions</h2>

        <div className="hmcc-filters" aria-label="Action suggestion filters">
          <div className="hmcc-facet-row">
            <label className="hmcc-facet">
              <span>Event</span>
              <input
                type="number"
                min="1"
                value={eventFilter}
                onChange={(event) => setEventFilter(event.target.value)}
                placeholder="Any event"
              />
            </label>
            <label className="hmcc-facet">
              <span>Min confidence</span>
              <input
                type="number"
                min="0"
                max="1"
                step="0.01"
                value={minConfidenceFilter}
                onChange={(event) => setMinConfidenceFilter(event.target.value)}
                placeholder="0 to 1"
              />
            </label>
            <label className="hmcc-facet">
              <span>Label</span>
              <select
                value={labelFilter}
                onChange={(event) => setLabelFilter(event.target.value)}
              >
                {labelOptions.map((label) => (
                  <option key={label || 'all'} value={label}>
                    {label === '' ? 'All labels' : humanizeLabel(label)}
                  </option>
                ))}
              </select>
            </label>
          </div>
        </div>

        {notice || lastDecision ? (
          <div className="hmcc-action-notice" role="status" aria-live="polite">
            {notice ? <span>{notice}</span> : null}
            {lastDecision ? (
              <button
                type="button"
                className="hmcc-button"
                onClick={resetLastDecision}
                disabled={resetting}
              >
                {resetting ? 'Resetting…' : 'Reset pending (undo)'}
              </button>
            ) : null}
          </div>
        ) : null}

        {decisionError ? (
          <div className="hmcc-review-notice hmcc-review-notice-error" role="alert">
            <p>{decisionError}</p>
          </div>
        ) : null}

        {bulkError ? (
          <div className="hmcc-review-notice hmcc-review-notice-error" role="alert">
            <p>{bulkError}</p>
          </div>
        ) : null}

        {selectedIds.size > 0 ? (
          <div className="hmcc-actions-selection" role="group" aria-label="Bulk decisions">
            <span>{selectedIds.size} selected</span>
            <button
              type="button"
              className="hmcc-button hmcc-button-primary"
              onClick={() => setBulkDialog('approved')}
              disabled={bulkSubmitting}
            >
              Approve selected
            </button>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setBulkDialog('rejected')}
              disabled={bulkSubmitting}
            >
              Reject selected
            </button>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setSelectedIds(new Set())}
              disabled={bulkSubmitting}
            >
              Clear selection
            </button>
          </div>
        ) : null}

        {loading ? (
          <p className="hmcc-state" role="status">
            Loading pending action suggestions…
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
            <h2>No pending suggestions</h2>
            <p className="hmcc-muted">
              There are no pending action suggestions matching these filters.
            </p>
          </div>
        ) : (
          <>
            <ul className="hmcc-action-list" aria-label="Pending action suggestions">
              {items.map((suggestion) => {
                const displayStatus = localStatuses[suggestion.id] ?? suggestion.status;
                const busy = decidingIds.has(suggestion.id);
                const label = humanizeLabel(suggestion.label);
                const title = suggestion.title?.trim() || `Asset #${suggestion.resource_id}`;
                const actionsLocked = busy || displayStatus !== 'pending';
                const frameTime =
                  typeof suggestion.frame_time_seconds === 'number' &&
                  Number.isFinite(suggestion.frame_time_seconds)
                    ? suggestion.frame_time_seconds
                    : null;
                return (
                  <li
                    key={suggestion.id}
                    className="hmcc-action-card"
                    data-testid={`action-suggestion-${suggestion.id}`}
                  >
                    <div className="hmcc-action-card-media">
                      {suggestion.media_type === 'video' ? (
                        <video
                          className="hmcc-action-video"
                          controls
                          preload="metadata"
                          src={suggestion.preview_url}
                          poster={suggestion.thumb_url}
                          aria-label={`Preview of ${title}`}
                        />
                      ) : (
                        <img
                          src={suggestion.thumb_url || suggestion.preview_url}
                          alt={title}
                        />
                      )}
                    </div>
                    <div className="hmcc-action-card-body">
                      <div className="hmcc-action-card-top">
                        <label className="hmcc-checkbox hmcc-action-select">
                          <input
                            type="checkbox"
                            checked={isSelected(suggestion.id)}
                            disabled={actionsLocked}
                            onChange={(event) => setSelected(suggestion.id, event.target.checked)}
                            aria-label={`Select ${label} suggestion for asset ${suggestion.resource_id}`}
                          />
                          <span>Select</span>
                        </label>
                        <h3 className="hmcc-action-title">{title}</h3>
                      </div>

                      <div className="hmcc-action-badges">
                        <span className="hmcc-action-label">{label}</span>
                        <span className="hmcc-action-confidence">
                          {formatConfidence(suggestion.confidence)}
                        </span>
                        <span className={`hmcc-status-badge hmcc-action-status-${displayStatus}`}>
                          {capitalizeStatus(displayStatus)}
                        </span>
                      </div>

                      {suggestion.evidence_note ? (
                        <p className="hmcc-action-evidence">{suggestion.evidence_note}</p>
                      ) : null}

                      {frameTime !== null ? (
                        <p className="hmcc-action-frame">
                          Video frame at {frameTime.toFixed(2)}s
                        </p>
                      ) : null}

                      <p className="hmcc-action-meta hmcc-muted">
                        {suggestion.event_name ? `${suggestion.event_name} · ` : ''}
                        Asset #{suggestion.resource_id} · Model: {suggestion.model || 'unknown'} · Prompt{' '}
                        {suggestion.prompt_version || 'v1'}
                        {suggestion.analysis_run ? ` · Run ${suggestion.analysis_run}` : ''}
                      </p>

                      <div className="hmcc-action-buttons">
                        <button
                          type="button"
                          className="hmcc-button hmcc-button-primary"
                          onClick={() => decideSuggestion(suggestion, 'approved')}
                          disabled={actionsLocked}
                          aria-label={`Approve ${label} for asset ${suggestion.resource_id}`}
                        >
                          Approve
                        </button>
                        <button
                          type="button"
                          className="hmcc-button hmcc-action-reject"
                          onClick={() => decideSuggestion(suggestion, 'rejected')}
                          disabled={actionsLocked}
                          aria-label={`Reject ${label} for asset ${suggestion.resource_id}`}
                        >
                          Reject
                        </button>
                        <a
                          className="hmcc-button"
                          href={suggestion.native_url || '#library'}
                          target="_blank"
                          rel="noreferrer"
                        >
                          Open asset
                        </a>
                      </div>
                    </div>
                  </li>
                );
              })}
            </ul>

            {hasMore ? (
              <div className="hmcc-load-more">
                <button
                  type="button"
                  className="hmcc-button"
                  onClick={handleLoadMore}
                  disabled={loadingMore}
                >
                  {loadingMore ? 'Loading…' : 'Load more'}
                </button>
              </div>
            ) : null}
          </>
        )}
      </section>

      <section className="hmcc-backfill" aria-labelledby="hmcc-backfill-heading">
        <div className="hmcc-people-section-header">
          <div>
            <h2 id="hmcc-backfill-heading">Backfill Action Analysis</h2>
            <p className="hmcc-muted">
              Queue local Ollama action suggestions for accepted assets in one event and/or collection.
              Nothing runs until you confirm.
            </p>
          </div>
        </div>

        <form className="hmcc-filters" onSubmit={handleBackfillRequest} aria-label="Action backfill scope">
          <div className="hmcc-facet-row">
            <label className="hmcc-facet">
              <span>Event ID</span>
              <input
                type="number"
                min="1"
                value={backfillEvent}
                onChange={(event) => setBackfillEvent(event.target.value)}
                placeholder="Optional"
              />
            </label>
            <label className="hmcc-facet">
              <span>Collection ID</span>
              <input
                type="number"
                min="1"
                value={backfillCollection}
                onChange={(event) => setBackfillCollection(event.target.value)}
                placeholder="Optional"
              />
            </label>
            <label className="hmcc-facet">
              <span>Limit (optional)</span>
              <input
                type="number"
                min="1"
                max="50"
                value={backfillLimit}
                onChange={(event) => setBackfillLimit(event.target.value)}
                placeholder="Up to 50"
              />
            </label>
          </div>
          <div className="hmcc-action-buttons">
            <button
              type="submit"
              className="hmcc-button hmcc-button-primary"
              disabled={!hasScope || backfillLoading}
            >
              {backfillLoading ? 'Starting…' : 'Run backfill'}
            </button>
            <span className="hmcc-muted">Enter an event ID or collection ID to enable backfill.</span>
          </div>
        </form>

        {backfillError ? (
          <div className="hmcc-review-notice hmcc-review-notice-error" role="alert">
            <p>{backfillError}</p>
          </div>
        ) : null}

        {backfillResult ? (
          <div className="hmcc-backfill-result" role="status">
            <h3>Backfill queued</h3>
            <ul>
              <li>Created {backfillResult.created}</li>
              <li>Requeued {backfillResult.requeued}</li>
              <li>Existing {backfillResult.existing}</li>
              <li>Skipped {backfillResult.skipped}</li>
              <li>Limit {backfillResult.limit}</li>
              <li>
                {backfillResult.limited
                  ? `Limited — ${backfillResult.remaining} remaining`
                  : 'Not limited'}
              </li>
            </ul>
          </div>
        ) : null}
      </section>

      {bulkDialog !== null ? (
        <BulkDecisionDialog
          decision={bulkDialog}
          count={selectedIds.size}
          submitting={bulkSubmitting}
          onCancel={() => setBulkDialog(null)}
          onConfirm={confirmBulkDecision}
        />
      ) : null}

      {backfillDialog ? (
        <BackfillDialog
          eventId={eventScope}
          collectionId={collectionScope}
          limit={limitScope}
          submitting={backfillLoading}
          onCancel={() => setBackfillDialog(false)}
          onConfirm={confirmBackfill}
        />
      ) : null}
    </section>
  );
}

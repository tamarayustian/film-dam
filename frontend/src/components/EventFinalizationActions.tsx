import { useState } from 'react';
import { apiCall } from '../lib/api';
import type {
  BatchSummary,
  BootstrapData,
  ReviewEvent,
  ReviewItem,
  ReviewListResult,
} from '../lib/types';

interface EventFinalizationActionsProps {
  event: ReviewEvent;
  bootstrap: BootstrapData | null;
  onChanged?: () => void;
}

interface FinalizeSummary {
  event?: ReviewEvent;
  event_id?: number;
  status?: string;
  final_collection_id?: number;
  final_collection_name?: string;
  kept_count?: number;
  rejected_count?: number;
  kept?: Array<{
    item_id?: number;
    resource_id?: number;
    sequence?: number;
    final_filename?: string;
  }>;
  filenames?: Record<string, string>;
}

interface Blocker {
  code: string;
  message: string;
}

interface NamingPreviewEntry {
  itemId: number;
  filename: string;
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

function isDeferred(value: boolean | number | string | null | undefined): boolean {
  return value === true || value === 1 || value === '1' || value === 'true';
}

function hasValidCapturedAt(value: string | null | undefined): boolean {
  return typeof value === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value.trim());
}

function deadlineTimestamp(value: string): number | null {
  const trimmed = value.trim();
  if (!trimmed) {
    return null;
  }
  const normalized = trimmed.replace(' ', 'T');
  // Honour an explicit UTC/offset timestamp when supplied; bare DB DATETIME
  // values from the server are UTC in this deployment (MariaDB NOW()).
  const hasExplicitZone = /(Z|[+-]\d{2}:?\d{2})$/i.test(normalized);
  const parsed = Date.parse(hasExplicitZone ? normalized : `${normalized}Z`);
  return Number.isNaN(parsed) ? null : parsed;
}

function deadlinePassed(value: string | null | undefined): boolean {
  if (!value) {
    return false;
  }
  const timestamp = deadlineTimestamp(value);
  if (timestamp === null) {
    return false;
  }
  return Date.now() >= timestamp;
}

/**
 * Client-side naming preview using the same deterministic rules as
 * Hmcc\Review\Finalizer::buildSequence(): captured_at ASC, card_label,
 * original_filename, resource_id; contiguous 1..N; lowercased extension.
 */
export function previewFinalNames(event: ReviewEvent, items: ReviewItem[]): NamingPreviewEntry[] {
  const kept = items.filter((item) => item.review_state === 'keep' && hasValidCapturedAt(item.captured_at));
  const sorted = [...kept].sort((a, b) => {
    const capturedA = (a.captured_at ?? '').trim();
    const capturedB = (b.captured_at ?? '').trim();
    if (capturedA !== capturedB) {
      return capturedA < capturedB ? -1 : 1;
    }
    const cardA = a.card_label ?? '';
    const cardB = b.card_label ?? '';
    if (cardA !== cardB) {
      return cardA < cardB ? -1 : 1;
    }
    const fileA = a.original_filename ?? '';
    const fileB = b.original_filename ?? '';
    if (fileA !== fileB) {
      return fileA < fileB ? -1 : 1;
    }
    if (a.resource_id !== b.resource_id) {
      return a.resource_id - b.resource_id;
    }
    return a.id - b.id;
  });
  const compactDate = event.event_date.replace(/-/g, '');
  return sorted.map((item, index) => {
    const filename = item.original_filename ?? '';
    const dot = filename.lastIndexOf('.');
    const extension = dot >= 0 ? filename.slice(dot + 1).toLowerCase() : '';
    const base = `${compactDate}_${event.event_slug}_${index + 1}`;
    return {
      itemId: item.id,
      filename: extension ? `${base}.${extension}` : base,
    };
  });
}

export default function EventFinalizationActions({
  event,
  bootstrap,
  onChanged,
}: EventFinalizationActionsProps) {
  const isLead = bootstrap?.capabilities.manage_events === true;
  const [finalizeOpen, setFinalizeOpen] = useState(false);
  const [loadingFinalize, setLoadingFinalize] = useState(false);
  const [detailEvent, setDetailEvent] = useState<ReviewEvent | null>(null);
  const [batches, setBatches] = useState<BatchSummary[]>([]);
  const [items, setItems] = useState<ReviewItem[]>([]);
  const [actionError, setActionError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [finalizeResult, setFinalizeResult] = useState<FinalizeSummary | null>(null);
  const [reopenOpen, setReopenOpen] = useState(false);
  const [reopenSubmitting, setReopenSubmitting] = useState(false);
  const [reopenError, setReopenError] = useState<string | null>(null);
  const [reopenMessage, setReopenMessage] = useState<string | null>(null);

  if (!isLead) {
    return null;
  }

  const status = event.status;
  const canFinalize = ['collecting', 'reviewing', 'ready', 'reopened'].includes(status);
  const canReopen = status === 'finalized';
  if (!canFinalize && !canReopen) {
    return null;
  }

  const effectiveEvent = detailEvent ?? event;
  const keptItems = items.filter((item) => item.review_state === 'keep');
  const rejectedItems = items.filter((item) => item.review_state === 'reject');
  const deferredItems = items.filter((item) => isDeferred(item.deferred));
  const pendingItems = items.filter(
    (item) => item.review_state === 'pending' && !isDeferred(item.deferred),
  );
  const unreviewedBatches = batches.filter(
    (batch) => batch.status !== 'void' && batch.status !== 'reviewed',
  );
  const notReadyKept = keptItems.filter((item) => item.analysis_state !== 'ready');
  const missingTimeKept = keptItems.filter((item) => !hasValidCapturedAt(item.captured_at));

  const blockers: Blocker[] = [];
  if (effectiveEvent.status === 'finalized') {
    blockers.push({ code: 'invalid_state', message: 'Event is already finalized.' });
  } else if (effectiveEvent.status === 'cancelled') {
    blockers.push({ code: 'invalid_state', message: 'Cancelled events cannot be finalized.' });
  }
  if (!effectiveEvent.cards_closed_at) {
    blockers.push({
      code: 'cards_not_closed',
      message: 'Cards are not closed yet. Close cards once all cards are accounted for.',
    });
  }
  if (unreviewedBatches.length > 0) {
    const labels = unreviewedBatches
      .map((batch) => `${batch.card_label || `Batch #${batch.id}`} (${batch.status})`)
      .join(', ');
    blockers.push({
      code: 'batches_not_reviewed',
      message: `${unreviewedBatches.length} batch(es) not reviewed: ${labels}.`,
    });
  } else if (batches.length === 0 && (effectiveEvent.open_batch_count ?? 0) > 0) {
    blockers.push({
      code: 'batches_not_reviewed',
      message: `${effectiveEvent.open_batch_count} batch(es) are still open and not reviewed.`,
    });
  }
  if (pendingItems.length > 0) {
    blockers.push({
      code: 'unresolved_items',
      message: `${pendingItems.length} item(s) remain pending review.`,
    });
  }
  if (deferredItems.length > 0) {
    blockers.push({
      code: 'unresolved_items',
      message: `${deferredItems.length} deferred item(s) must be resolved.`,
    });
  }
  if (notReadyKept.length > 0) {
    blockers.push({
      code: 'analysis_not_ready',
      message: `${notReadyKept.length} kept item(s) are not analysis-ready (analysis pending or failed).`,
    });
  }
  if (missingTimeKept.length > 0) {
    blockers.push({
      code: 'missing_captured_at',
      message: `${missingTimeKept.length} kept item(s) are missing a valid capture timestamp.`,
    });
  }
  if (keptItems.length === 0) {
    blockers.push({
      code: 'no_kept_items',
      message: 'At least one item must be kept before finalizing.',
    });
  }

  const namingPreview = previewFinalNames(effectiveEvent, items);
  const reopenDeadline = event.quarantine_deadline ?? event.earliest_purge_after ?? null;
  const revisitDeadlinePassed = deadlinePassed(reopenDeadline);

  async function openFinalizeDialog(): Promise<void> {
    if (loadingFinalize || submitting) {
      return;
    }
    setLoadingFinalize(true);
    setActionError(null);
    setFinalizeResult(null);
    setReopenMessage(null);
    try {
      const [detail, list] = await Promise.all([
        apiCall<ReviewEvent>('review.events.get', { event_id: event.id }),
        apiCall<ReviewListResult>('review.items.list', { event_id: event.id, filters: {} }),
      ]);
      setDetailEvent(detail && typeof detail === 'object' ? detail : event);
      setBatches(Array.isArray(detail?.batches) ? detail.batches : []);
      setItems(Array.isArray(list?.items) ? list.items : []);
      setFinalizeOpen(true);
    } catch (error) {
      setActionError(errorMessage(error, 'Could not load event details for finalization.'));
    } finally {
      setLoadingFinalize(false);
    }
  }

  async function confirmFinalize(): Promise<void> {
    if (submitting || blockers.length > 0) {
      return;
    }
    setSubmitting(true);
    setActionError(null);
    try {
      const summary = await apiCall<FinalizeSummary>('review.events.finalize', { event_id: event.id });
      setFinalizeResult(summary ?? {});
      setFinalizeOpen(false);
      onChanged?.();
    } catch (error) {
      setActionError(errorMessage(error, 'Could not finalize the event.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function confirmReopen(): Promise<void> {
    if (reopenSubmitting || revisitDeadlinePassed) {
      return;
    }
    setReopenSubmitting(true);
    setReopenError(null);
    setFinalizeResult(null);
    try {
      await apiCall('review.events.reopen', { event_id: event.id });
      setReopenOpen(false);
      setReopenMessage(
        'Event reopened. Finalize again to apply changes; exported filenames may change.',
      );
      onChanged?.();
    } catch (error) {
      setReopenError(errorMessage(error, 'Could not reopen the event.'));
    } finally {
      setReopenSubmitting(false);
    }
  }

  const resultEntries: string[] = (() => {
    if (!finalizeResult) {
      return [];
    }
    if (Array.isArray(finalizeResult.kept) && finalizeResult.kept.length > 0) {
      return finalizeResult.kept
        .map((entry) => entry.final_filename ?? '')
        .filter((name) => name !== '');
    }
    if (finalizeResult.filenames && typeof finalizeResult.filenames === 'object') {
      return Object.values(finalizeResult.filenames).filter(
        (name): name is string => typeof name === 'string' && name !== '',
      );
    }
    return [];
  })();

  return (
    <div className="hmcc-event-finalization" data-testid="event-finalization">
      <div className="hmcc-event-finalization-actions">
        {canFinalize ? (
          <button
            type="button"
            className="hmcc-button hmcc-button-primary"
            onClick={() => void openFinalizeDialog()}
            disabled={loadingFinalize || submitting}
          >
            {loadingFinalize ? 'Loading…' : 'Finalize event'}
          </button>
        ) : null}
        {canReopen ? (
          <button
            type="button"
            className="hmcc-button"
            onClick={() => {
              setReopenError(null);
              setReopenOpen(true);
            }}
            disabled={revisitDeadlinePassed || reopenSubmitting}
          >
            Reopen event
          </button>
        ) : null}
        {canReopen && revisitDeadlinePassed ? (
          <span className="hmcc-muted hmcc-event-finalization-note">
            Quarantine purge deadline has passed; this event can no longer be reopened.
          </span>
        ) : null}
      </div>

      {actionError && !finalizeOpen ? (
        <p className="hmcc-error" role="alert">
          {actionError}
        </p>
      ) : null}

      {reopenMessage ? (
        <p className="hmcc-event-finalization-status" role="status">
          {reopenMessage}
        </p>
      ) : status === 'reopened' ? (
        <p className="hmcc-event-finalization-status" role="status">
          Event is reopened. Lead decisions and re-finalization are enabled.
        </p>
      ) : null}

      {finalizeResult ? (
        <div className="hmcc-finalize-result" role="status">
          <p>
            Final collection #{finalizeResult.final_collection_id}:{' '}
            {finalizeResult.final_collection_name}. Finalized {finalizeResult.kept_count ?? 0}{' '}
            kept and {finalizeResult.rejected_count ?? 0} rejected item(s).
          </p>
          {resultEntries.length > 0 ? (
            <ul className="hmcc-finalize-filenames" aria-label="Final filenames">
              {resultEntries.map((filename) => (
                <li key={filename}>{filename}</li>
              ))}
            </ul>
          ) : null}
        </div>
      ) : null}

      {finalizeOpen ? (
        <div className="hmcc-modal-backdrop">
          <div
            className="hmcc-modal hmcc-finalize-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="hmcc-finalize-title"
          >
            <div className="hmcc-modal-header">
              <h2 id="hmcc-finalize-title">Finalize event</h2>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setFinalizeOpen(false)}
                disabled={submitting}
              >
                Close
              </button>
            </div>
            <p className="hmcc-muted">
              {effectiveEvent.event_date} · {effectiveEvent.display_name}
            </p>
            <div className="hmcc-finalize-summary">
              <h3>Summary</h3>
              <ul>
                <li>Kept: {keptItems.length}</li>
                <li>Rejected: {rejectedItems.length}</li>
                <li>Pending: {pendingItems.length}</li>
                <li>Deferred: {deferredItems.length}</li>
                <li>Missing timestamps: {items.filter((item) => !hasValidCapturedAt(item.captured_at)).length}</li>
                <li>Unresolved: {pendingItems.length + deferredItems.length}</li>
              </ul>
            </div>

            {blockers.length > 0 ? (
              <div className="hmcc-finalize-blockers" role="alert">
                <h3>Finalization is blocked</h3>
                <ul>
                  {blockers.map((blocker) => (
                    <li key={`${blocker.code}-${blocker.message}`}>{blocker.message}</li>
                  ))}
                </ul>
              </div>
            ) : null}

            <div className="hmcc-finalize-preview">
              <h3>Naming preview</h3>
              {namingPreview.length > 0 ? (
                <ol aria-label="Naming preview">
                  {namingPreview.map((entry) => (
                    <li key={entry.itemId}>{entry.filename}</li>
                  ))}
                </ol>
              ) : (
                <p className="hmcc-muted">No kept items with valid capture timestamps to preview.</p>
              )}
              <p className="hmcc-muted">
                Filenames may change if this event is reopened later; names are assigned by capture
                time, then card, original filename and resource.
              </p>
            </div>

            {actionError ? (
              <p className="hmcc-error" role="alert">
                {actionError}
              </p>
            ) : null}

            <div className="hmcc-modal-actions">
              <button
                type="button"
                className="hmcc-button hmcc-button-primary"
                onClick={() => void confirmFinalize()}
                disabled={submitting || blockers.length > 0}
              >
                {submitting ? 'Finalizing…' : 'Confirm finalize'}
              </button>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setFinalizeOpen(false)}
                disabled={submitting}
              >
                Cancel
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {reopenOpen ? (
        <div className="hmcc-modal-backdrop">
          <div
            className="hmcc-modal hmcc-reopen-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="hmcc-reopen-title"
          >
            <div className="hmcc-modal-header">
              <h2 id="hmcc-reopen-title">Reopen event</h2>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setReopenOpen(false)}
                disabled={reopenSubmitting}
              >
                Close
              </button>
            </div>
            <p>
              Reopening pauses quarantine purge and lets leads change decisions and re-finalize.
              Filenames may change for exported or shared copies after re-finalization.
            </p>
            {reopenDeadline ? (
              <p className="hmcc-muted">Quarantine purge deadline: {reopenDeadline}</p>
            ) : null}
            {reopenError ? (
              <p className="hmcc-error" role="alert">
                {reopenError}
              </p>
            ) : null}
            <div className="hmcc-modal-actions">
              <button
                type="button"
                className="hmcc-button hmcc-button-primary"
                onClick={() => void confirmReopen()}
                disabled={reopenSubmitting || revisitDeadlinePassed}
              >
                {reopenSubmitting ? 'Reopening…' : 'Confirm reopen'}
              </button>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setReopenOpen(false)}
                disabled={reopenSubmitting}
              >
                Cancel
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  );
}

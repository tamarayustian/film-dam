import { useEffect, useRef, useState } from 'react';
import { apiCall } from '../lib/api';
import type {
  BatchSummary,
  BootstrapData,
  ReviewEvent,
  ReviewItem,
  ReviewListResult,
} from '../lib/types';
import Dialog from './Dialog';

interface EventFinalizationActionsProps {
  event: ReviewEvent;
  bootstrap: BootstrapData | null;
  onChanged?: () => void;
  onDialogOpenChange?: (open: boolean) => void;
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

const DEFAULT_TIMEZONE = 'Asia/Hong_Kong';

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

/**
 * Parse a legacy bare DB DATETIME as wall-clock time in the event's timezone.
 * Never treats it as browser-local and never appends Z (which would wrongly
 * assume UTC). Prefer the epoch *_ts fields wherever the backend provides them.
 */
function parseNaiveInTimeZone(value: string, timeZone: string): number | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/.exec(value.trim());
  if (!match) {
    return null;
  }
  const targetUtc = Date.UTC(
    Number(match[1]),
    Number(match[2]) - 1,
    Number(match[3]),
    Number(match[4]),
    Number(match[5]),
    Number(match[6] ?? '0'),
  );
  let ts = targetUtc;
  try {
    const formatter = new Intl.DateTimeFormat('en-US', {
      timeZone: timeZone || DEFAULT_TIMEZONE,
      hourCycle: 'h23',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    });
    for (let attempt = 0; attempt < 3; attempt += 1) {
      const values: Record<string, number> = {};
      for (const part of formatter.formatToParts(new Date(ts))) {
        if (part.type !== 'literal') {
          values[part.type] = Number(part.value);
        }
      }
      const representedUtc = Date.UTC(
        values.year,
        values.month - 1,
        values.day,
        values.hour,
        values.minute,
        values.second,
      );
      const offset = representedUtc - ts;
      const next = targetUtc - offset;
      if (next === ts) {
        break;
      }
      ts = next;
    }
    return ts;
  } catch {
    return null;
  }
}

function parseDeadlineString(value: string | null | undefined, timeZone: string): number | null {
  if (typeof value !== 'string') {
    return null;
  }
  const trimmed = value.trim();
  if (!trimmed) {
    return null;
  }
  const normalized = trimmed.replace(' ', 'T');
  if (/(Z|[+-]\d{2}:?\d{2})$/i.test(normalized)) {
    const parsed = Date.parse(normalized);
    return Number.isNaN(parsed) ? null : parsed;
  }
  const naive = parseNaiveInTimeZone(trimmed, timeZone);
  if (naive !== null) {
    return naive;
  }
  const parsed = Date.parse(normalized);
  return Number.isNaN(parsed) ? null : parsed;
}

/** Deadline epoch in milliseconds from explicit *_ts fields, with legacy string fallback. */
function eventDeadlineMs(event: ReviewEvent): number | null {
  const timeZone = event.timezone || DEFAULT_TIMEZONE;
  for (const candidate of [event.quarantine_deadline_ts, event.earliest_purge_after_ts]) {
    if (typeof candidate === 'number' && Number.isFinite(candidate)) {
      return candidate * 1000;
    }
  }
  const fallback = event.quarantine_deadline ?? event.earliest_purge_after ?? null;
  return parseDeadlineString(fallback, timeZone);
}

function formatDeadline(ms: number | null, raw: string | null, timeZone: string): string | null {
  const zone = timeZone || DEFAULT_TIMEZONE;
  if (ms !== null) {
    try {
      return new Intl.DateTimeFormat('en-GB', {
        timeZone: zone,
        dateStyle: 'medium',
        timeStyle: 'short',
      }).format(new Date(ms));
    } catch {
      return new Date(ms).toISOString();
    }
  }
  return raw && raw.trim() ? raw.trim() : null;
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
  onDialogOpenChange,
}: EventFinalizationActionsProps) {
  const isLead = bootstrap?.capabilities.manage_events === true;
  const [localEvent, setLocalEvent] = useState<ReviewEvent>(event);
  const [finalizeOpen, setFinalizeOpen] = useState(false);
  const [loadingFinalize, setLoadingFinalize] = useState(false);
  const [batches, setBatches] = useState<BatchSummary[]>([]);
  const [items, setItems] = useState<ReviewItem[]>([]);
  const [actionError, setActionError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [finalizeResult, setFinalizeResult] = useState<FinalizeSummary | null>(null);
  const [reopenOpen, setReopenOpen] = useState(false);
  const [reopenSubmitting, setReopenSubmitting] = useState(false);
  const [reopenError, setReopenError] = useState<string | null>(null);
  const [reopenMessage, setReopenMessage] = useState<string | null>(null);

  const [closeOpen, setCloseOpen] = useState(false);
  const [closeSubmitting, setCloseSubmitting] = useState(false);
  const [closeError, setCloseError] = useState<string | null>(null);
  const [closeMessage, setCloseMessage] = useState<string | null>(null);

  const [cancelOpen, setCancelOpen] = useState(false);
  const [cancelSubmitting, setCancelSubmitting] = useState(false);
  const [cancelError, setCancelError] = useState<string | null>(null);
  const [cancelMessage, setCancelMessage] = useState<string | null>(null);

  const eventIdRef = useRef(event.id);
  const detailRequestRef = useRef(0);

  useEffect(() => {
    const changed = eventIdRef.current !== event.id;
    eventIdRef.current = event.id;
    setLocalEvent(event);
    if (changed) {
      detailRequestRef.current += 1;
      setFinalizeOpen(false);
      setLoadingFinalize(false);
      setBatches([]);
      setItems([]);
      setActionError(null);
      setSubmitting(false);
      setFinalizeResult(null);
      setReopenOpen(false);
      setReopenSubmitting(false);
      setReopenError(null);
      setReopenMessage(null);
      setCloseOpen(false);
      setCloseSubmitting(false);
      setCloseError(null);
      setCloseMessage(null);
      setCancelOpen(false);
      setCancelSubmitting(false);
      setCancelError(null);
      setCancelMessage(null);
    }
  }, [event]);

  const anyDialogOpen = finalizeOpen || reopenOpen || closeOpen || cancelOpen;
  useEffect(() => {
    onDialogOpenChange?.(anyDialogOpen);
  }, [anyDialogOpen, onDialogOpenChange]);
  useEffect(
    () => () => {
      onDialogOpenChange?.(false);
    },
    [onDialogOpenChange],
  );

  if (!isLead) {
    return null;
  }

  const status = localEvent.status;
  const canFinalize = ['collecting', 'reviewing', 'ready', 'reopened'].includes(status);
  const canReopen = status === 'finalized';
  const canCloseCards =
    ['collecting', 'reviewing', 'ready'].includes(status) && !localEvent.cards_closed_at;
  const canCancel = ['collecting', 'reviewing', 'ready'].includes(status);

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
  if (localEvent.status === 'finalized') {
    blockers.push({ code: 'invalid_state', message: 'Event is already finalized.' });
  } else if (localEvent.status === 'cancelled') {
    blockers.push({ code: 'invalid_state', message: 'Cancelled events cannot be finalized.' });
  }
  if (!localEvent.cards_closed_at) {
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
  } else if (batches.length === 0 && (localEvent.open_batch_count ?? 0) > 0) {
    blockers.push({
      code: 'batches_not_reviewed',
      message: `${localEvent.open_batch_count} batch(es) are still open and not reviewed.`,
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

  const namingPreview = previewFinalNames(localEvent, items);
  const timeZone = localEvent.timezone || DEFAULT_TIMEZONE;
  const deadlineRaw = localEvent.quarantine_deadline ?? localEvent.earliest_purge_after ?? null;
  const deadlineMs = eventDeadlineMs(localEvent);
  const deadlineDisplay = formatDeadline(deadlineMs, deadlineRaw, timeZone);
  const revisitDeadlinePassed = deadlineMs !== null && Date.now() >= deadlineMs;

  async function openFinalizeDialog(): Promise<void> {
    if (loadingFinalize || submitting) {
      return;
    }
    const requestEventId = eventIdRef.current;
    const requestId = ++detailRequestRef.current;
    setLoadingFinalize(true);
    setActionError(null);
    setFinalizeResult(null);
    setReopenMessage(null);
    try {
      const [detail, list] = await Promise.all([
        apiCall<ReviewEvent>('review.events.get', { event_id: requestEventId }),
        apiCall<ReviewListResult>('review.items.list', { event_id: requestEventId, filters: {} }),
      ]);
      if (requestId !== detailRequestRef.current || eventIdRef.current !== requestEventId) {
        return;
      }
      const freshDetail =
        detail && typeof detail === 'object' && detail.id === requestEventId ? detail : null;
      if (freshDetail) {
        setLocalEvent(freshDetail);
      }
      setBatches(Array.isArray(freshDetail?.batches) ? freshDetail.batches : []);
      setItems(Array.isArray(list?.items) ? list.items : []);
      setFinalizeOpen(true);
    } catch (error) {
      if (requestId !== detailRequestRef.current || eventIdRef.current !== requestEventId) {
        return;
      }
      setActionError(errorMessage(error, 'Could not load event details for finalization.'));
    } finally {
      if (requestId === detailRequestRef.current && eventIdRef.current === requestEventId) {
        setLoadingFinalize(false);
      }
    }
  }

  async function confirmFinalize(): Promise<void> {
    if (submitting || blockers.length > 0) {
      return;
    }
    const requestEventId = eventIdRef.current;
    setSubmitting(true);
    setActionError(null);
    try {
      const summary = await apiCall<FinalizeSummary>('review.events.finalize', {
        event_id: requestEventId,
      });
      if (eventIdRef.current === requestEventId) {
        setFinalizeResult(summary ?? {});
        setFinalizeOpen(false);
        if (
          summary?.event &&
          typeof summary.event === 'object' &&
          summary.event.id === requestEventId
        ) {
          setLocalEvent(summary.event);
        } else {
          setLocalEvent((current) =>
            current.id === requestEventId
              ? {
                  ...current,
                  status: summary?.status ?? 'finalized',
                  final_collection_id:
                    summary?.final_collection_id ?? current.final_collection_id,
                }
              : current,
          );
        }
      }
      onChanged?.();
    } catch (error) {
      if (eventIdRef.current === requestEventId) {
        setActionError(errorMessage(error, 'Could not finalize the event.'));
      }
    } finally {
      if (eventIdRef.current === requestEventId) {
        setSubmitting(false);
      }
    }
  }

  async function confirmReopen(): Promise<void> {
    if (reopenSubmitting || revisitDeadlinePassed) {
      return;
    }
    const requestEventId = eventIdRef.current;
    setReopenSubmitting(true);
    setReopenError(null);
    setFinalizeResult(null);
    try {
      const updated = await apiCall<ReviewEvent | { event?: ReviewEvent; status?: string }>(
        'review.events.reopen',
        { event_id: requestEventId },
      );
      if (eventIdRef.current === requestEventId) {
        setReopenOpen(false);
        const updatedEvent =
          updated && typeof updated === 'object' && 'id' in updated && updated.id === requestEventId
            ? (updated as ReviewEvent)
            : updated &&
                typeof updated === 'object' &&
                'event' in updated &&
                updated.event &&
                typeof updated.event === 'object' &&
                updated.event.id === requestEventId
              ? updated.event
              : null;
        if (updatedEvent) {
          setLocalEvent(updatedEvent);
        } else {
          setLocalEvent((current) =>
            current.id === requestEventId
              ? { ...current, status: 'reopened', reopen_count: (current.reopen_count ?? 0) + 1 }
              : current,
          );
        }
        setReopenMessage(
          'Event reopened. Finalize again to apply changes; exported filenames may change.',
        );
      }
      onChanged?.();
    } catch (error) {
      if (eventIdRef.current === requestEventId) {
        setReopenError(errorMessage(error, 'Could not reopen the event.'));
      }
    } finally {
      if (eventIdRef.current === requestEventId) {
        setReopenSubmitting(false);
      }
    }
  }

  async function confirmCloseCards(): Promise<void> {
    if (closeSubmitting) {
      return;
    }
    const requestEventId = eventIdRef.current;
    setCloseSubmitting(true);
    setCloseError(null);
    try {
      const updated = await apiCall<ReviewEvent>('review.events.close_cards', {
        event_id: requestEventId,
      });
      if (eventIdRef.current === requestEventId) {
        setCloseOpen(false);
        if (updated && typeof updated === 'object' && updated.id === requestEventId) {
          setLocalEvent(updated);
        } else {
          setLocalEvent((current) =>
            current.id === requestEventId
              ? {
                  ...current,
                  status: current.status === 'collecting' ? 'reviewing' : current.status,
                  cards_closed_at: current.cards_closed_at ?? 'closed',
                }
              : current,
          );
        }
        setCloseMessage('Cards are closed. No more cards can be uploaded for this event.');
      }
      onChanged?.();
    } catch (error) {
      if (eventIdRef.current === requestEventId) {
        setCloseError(errorMessage(error, 'Could not close cards for the event.'));
      }
    } finally {
      if (eventIdRef.current === requestEventId) {
        setCloseSubmitting(false);
      }
    }
  }

  async function confirmCancel(): Promise<void> {
    if (cancelSubmitting) {
      return;
    }
    const requestEventId = eventIdRef.current;
    setCancelSubmitting(true);
    setCancelError(null);
    try {
      const updated = await apiCall<ReviewEvent>('review.events.cancel', {
        event_id: requestEventId,
      });
      if (eventIdRef.current === requestEventId) {
        setCancelOpen(false);
        if (updated && typeof updated === 'object' && updated.id === requestEventId) {
          setLocalEvent(updated);
        } else {
          setLocalEvent((current) =>
            current.id === requestEventId ? { ...current, status: 'cancelled' } : current,
          );
        }
        setCancelMessage('Event cancelled. It can no longer be finalized or receive uploads.');
      }
      onChanged?.();
    } catch (error) {
      if (eventIdRef.current === requestEventId) {
        setCancelError(errorMessage(error, 'Could not cancel the event.'));
      }
    } finally {
      if (eventIdRef.current === requestEventId) {
        setCancelSubmitting(false);
      }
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
        {canCloseCards ? (
          <button
            type="button"
            className="hmcc-button"
            onClick={() => {
              setCloseError(null);
              setCloseOpen(true);
            }}
            disabled={closeSubmitting}
          >
            Close cards
          </button>
        ) : null}
        {canCancel ? (
          <button
            type="button"
            className="hmcc-button hmcc-button-danger"
            onClick={() => {
              setCancelError(null);
              setCancelOpen(true);
            }}
            disabled={cancelSubmitting}
          >
            Cancel event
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
        {localEvent.cards_closed_at && canFinalize ? (
          <span className="hmcc-muted hmcc-event-finalization-note">
            Cards are closed; no more cards can be uploaded.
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

      {closeMessage ? (
        <p className="hmcc-event-finalization-status" role="status">
          {closeMessage}
        </p>
      ) : null}

      {cancelMessage || status === 'cancelled' ? (
        <p className="hmcc-event-finalization-status" role="status">
          {cancelMessage ?? 'Event cancelled. It can no longer be finalized or receive uploads.'}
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
        <Dialog
          labelledBy="hmcc-finalize-title"
          className="hmcc-modal hmcc-finalize-modal"
          onClose={() => {
            if (!submitting) {
              setFinalizeOpen(false);
            }
          }}
          closeDisabled={submitting}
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
            {localEvent.event_date} · {localEvent.display_name}
          </p>
          <div className="hmcc-finalize-summary">
            <h3>Summary</h3>
            <ul>
              <li>Kept: {keptItems.length}</li>
              <li>Rejected: {rejectedItems.length}</li>
              <li>Pending: {pendingItems.length}</li>
              <li>Deferred: {deferredItems.length}</li>
              <li>
                Missing timestamps: {items.filter((item) => !hasValidCapturedAt(item.captured_at)).length}
              </li>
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
        </Dialog>
      ) : null}

      {reopenOpen ? (
        <Dialog
          labelledBy="hmcc-reopen-title"
          className="hmcc-modal hmcc-reopen-modal"
          onClose={() => {
            if (!reopenSubmitting) {
              setReopenOpen(false);
            }
          }}
          closeDisabled={reopenSubmitting}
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
          {deadlineDisplay ? (
            <p className="hmcc-muted">
              Quarantine purge deadline: {deadlineDisplay} ({timeZone})
            </p>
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
        </Dialog>
      ) : null}

      {closeOpen ? (
        <Dialog
          labelledBy="hmcc-close-cards-title"
          className="hmcc-modal hmcc-close-cards-modal"
          onClose={() => {
            if (!closeSubmitting) {
              setCloseOpen(false);
            }
          }}
          closeDisabled={closeSubmitting}
        >
          <div className="hmcc-modal-header">
            <h2 id="hmcc-close-cards-title">Close cards</h2>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setCloseOpen(false)}
              disabled={closeSubmitting}
            >
              Close
            </button>
          </div>
          <p>
            Close cards for {localEvent.display_name}? Once cards are closed, no more cards can be
            uploaded for this event. Finalization becomes available after all batches are reviewed.
          </p>
          {closeError ? (
            <p className="hmcc-error" role="alert">
              {closeError}
            </p>
          ) : null}
          <div className="hmcc-modal-actions">
            <button
              type="button"
              className="hmcc-button hmcc-button-primary"
              onClick={() => void confirmCloseCards()}
              disabled={closeSubmitting}
            >
              {closeSubmitting ? 'Closing cards…' : 'Confirm close cards'}
            </button>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setCloseOpen(false)}
              disabled={closeSubmitting}
            >
              Cancel
            </button>
          </div>
        </Dialog>
      ) : null}

      {cancelOpen ? (
        <Dialog
          labelledBy="hmcc-cancel-event-title"
          className="hmcc-modal hmcc-cancel-event-modal"
          onClose={() => {
            if (!cancelSubmitting) {
              setCancelOpen(false);
            }
          }}
          closeDisabled={cancelSubmitting}
        >
          <div className="hmcc-modal-header">
            <h2 id="hmcc-cancel-event-title">Cancel event</h2>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setCancelOpen(false)}
              disabled={cancelSubmitting}
            >
              Close
            </button>
          </div>
          <p>
            Cancel {localEvent.display_name}? This is irreversible. A cancelled event cannot be
            finalized, reopened or receive further uploads.
          </p>
          {cancelError ? (
            <p className="hmcc-error" role="alert">
              {cancelError}
            </p>
          ) : null}
          <div className="hmcc-modal-actions">
            <button
              type="button"
              className="hmcc-button hmcc-button-danger"
              onClick={() => void confirmCancel()}
              disabled={cancelSubmitting}
            >
              {cancelSubmitting ? 'Cancelling…' : 'Confirm cancel event'}
            </button>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setCancelOpen(false)}
              disabled={cancelSubmitting}
            >
              Keep event
            </button>
          </div>
        </Dialog>
      ) : null}
    </div>
  );
}

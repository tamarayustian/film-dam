import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiRequestError, apiCall } from '../lib/api';
import type {
  BatchSummary,
  BootstrapData,
  ReviewCounts,
  ReviewDecision,
  ReviewEvent,
  ReviewItem,
  ReviewListResult,
  ReviewReason,
} from '../lib/types';
import { useBootstrap } from '../hooks/useBootstrap';
import { useReviewKeyboard } from '../hooks/useReviewKeyboard';
import ReviewGrid, { isItemDeferred, itemDisplayTitle } from '../components/ReviewGrid';
import CompareOverlay from '../components/CompareOverlay';
import ReviewToolbar, { REVIEW_FILTERS, batchStatusLabel, type ReviewFilterId } from '../components/ReviewToolbar';
import EventFinalizationActions from '../components/EventFinalizationActions';
import UploadCardModal from './UploadCardModal';

interface ReviewNotice {
  kind: 'conflict' | 'error' | 'success';
  message: string;
}

export interface ReviewPageProps {
  bootstrap?: BootstrapData | null;
  eventId?: number | null;
  batchId?: number | null;
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

function isConflictError(error: unknown): boolean {
  if (error instanceof ApiRequestError) {
    return error.status === 409 || error.code === 'conflict';
  }
  if (error && typeof error === 'object') {
    const candidate = error as { status?: unknown; code?: unknown };
    return candidate.status === 409 || candidate.code === 'conflict';
  }
  return false;
}

function normalizeDeferred(value: boolean | number | string | null | undefined): boolean {
  return value === true || value === 1 || value === '1' || value === 'true';
}

function emptyCounts(): ReviewCounts {
  return {
    total: 0,
    pending: 0,
    keep: 0,
    reject: 0,
    deferred: 0,
    flagged: 0,
    missing_time: 0,
    video_issues: 0,
    analysis_pending: 0,
    analysis_ready: 0,
    analysis_failed: 0,
    duplicate_items: 0,
    blocking: 0,
    resolved: 0,
  };
}

function computeLocalCounts(items: ReviewItem[]): ReviewCounts {
  const counts = emptyCounts();
  for (const item of items) {
    counts.total += 1;
    if (item.review_state === 'pending' || item.review_state === 'keep' || item.review_state === 'reject') {
      counts[item.review_state] += 1;
    }
    const deferred = isItemDeferred(item);
    if (deferred) {
      counts.deferred += 1;
    }
    if (item.flags.length > 0) {
      counts.flagged += 1;
    }
    if (!item.captured_at || item.flags.includes('missing_time')) {
      counts.missing_time += 1;
    }
    if (item.flags.some((flag) => flag.startsWith('video_'))) {
      counts.video_issues += 1;
    }
    if (item.analysis_state === 'pending') {
      counts.analysis_pending += 1;
    } else if (item.analysis_state === 'ready') {
      counts.analysis_ready += 1;
    } else if (item.analysis_state === 'failed') {
      counts.analysis_failed += 1;
    }
    if (item.duplicate_group_id != null) {
      counts.duplicate_items += 1;
    }
    if (item.review_state === 'pending' || deferred) {
      counts.blocking += 1;
    }
    if ((item.review_state === 'keep' || item.review_state === 'reject') && !deferred) {
      counts.resolved += 1;
    }
  }
  return counts;
}

function normalizeCounts(raw: Partial<ReviewCounts> | null | undefined, items: ReviewItem[]): ReviewCounts {
  const computed = computeLocalCounts(items);
  if (!raw) {
    return computed;
  }
  const countKeys: Array<keyof ReviewCounts> = [
    'total',
    'pending',
    'keep',
    'reject',
    'deferred',
    'flagged',
    'missing_time',
    'video_issues',
    'analysis_pending',
    'analysis_ready',
    'analysis_failed',
    'duplicate_items',
    'blocking',
    'resolved',
  ];
  const normalized = emptyCounts();
  for (const key of countKeys) {
    const value = raw[key];
    normalized[key] = typeof value === 'number' && Number.isFinite(value) ? value : computed[key];
  }
  return normalized;
}

function adjustCounts(
  counts: ReviewCounts,
  before: { review_state: ReviewDecision; deferred: boolean },
  after: { review_state: ReviewDecision; deferred: boolean },
): ReviewCounts {
  const next: ReviewCounts = { ...counts };
  if (before.review_state !== after.review_state) {
    next[before.review_state] = Math.max(0, next[before.review_state] - 1);
    next[after.review_state] = next[after.review_state] + 1;
  }
  if (before.deferred !== after.deferred) {
    next.deferred = Math.max(0, next.deferred + (after.deferred ? 1 : -1));
  }
  const blockedBefore = before.review_state === 'pending' || before.deferred;
  const blockedAfter = after.review_state === 'pending' || after.deferred;
  if (blockedBefore !== blockedAfter) {
    next.blocking = Math.max(0, next.blocking + (blockedAfter ? 1 : -1));
  }
  const resolvedBefore =
    (before.review_state === 'keep' || before.review_state === 'reject') && !before.deferred;
  const resolvedAfter =
    (after.review_state === 'keep' || after.review_state === 'reject') && !after.deferred;
  if (resolvedBefore !== resolvedAfter) {
    next.resolved = Math.max(0, next.resolved + (resolvedAfter ? 1 : -1));
  }
  return next;
}

function matchesReviewFilter(item: ReviewItem, filterId: ReviewFilterId): boolean {
  switch (filterId) {
    case 'unreviewed':
      return item.review_state === 'pending';
    case 'deferred':
      return isItemDeferred(item);
    case 'duplicates':
      return item.duplicate_group_id != null;
    case 'quality':
      return item.flags.some((flag) => flag !== 'missing_time' && !flag.startsWith('video_'));
    case 'video':
      return item.flags.some((flag) => flag.startsWith('video_'));
    case 'missing_time':
      return !item.captured_at || item.flags.includes('missing_time');
    case 'all':
    default:
      return true;
  }
}

function mergeReturnedItem(current: ReviewItem, returned: Partial<ReviewItem>): ReviewItem {
  return {
    ...current,
    review_state: returned.review_state ?? current.review_state,
    deferred: returned.deferred ?? current.deferred,
    decided_by: returned.decided_by !== undefined ? returned.decided_by : current.decided_by,
    decided_at: returned.decided_at !== undefined ? returned.decided_at : current.decided_at,
    decision_note: returned.decision_note !== undefined ? returned.decision_note : current.decision_note,
    updated_at: returned.updated_at ?? current.updated_at,
    can_decide: returned.can_decide ?? current.can_decide,
  };
}

function buildItemsPayload(
  eventId: number,
  batchId: number | null,
  filterId: ReviewFilterId,
): Record<string, unknown> {
  const filter = REVIEW_FILTERS.find((option) => option.id === filterId) ?? REVIEW_FILTERS[0];
  const payload: Record<string, unknown> = {
    event_id: eventId,
    filters: { ...filter.filters },
  };
  if (batchId != null) {
    payload.batch_id = batchId;
  }
  return payload;
}

function mergeBatch(batches: BatchSummary[], updated: BatchSummary): BatchSummary[] {
  const existing = batches.find((batch) => batch.id === updated.id);
  if (!existing) {
    return [...batches, updated];
  }
  const merged: BatchSummary = {
    ...existing,
    ...updated,
    item_count: updated.item_count ?? existing.item_count,
  };
  return batches.map((batch) => (batch.id === updated.id ? merged : batch));
}

function scopeTokenFor(eventId: number | null, batchId: number | null, filterId: ReviewFilterId): string {
  return `${eventId ?? 'none'}:${batchId ?? 'all'}:${filterId}`;
}

export default function ReviewPage({
  bootstrap: bootstrapProp = null,
  eventId = null,
  batchId = null,
}: ReviewPageProps) {
  const bootstrap = useBootstrap(bootstrapProp);
  const reviewAllowed = bootstrap ? bootstrap.capabilities.review : true;

  const [events, setEvents] = useState<ReviewEvent[]>([]);
  const [eventsLoading, setEventsLoading] = useState(true);
  const [eventsError, setEventsError] = useState<string | null>(null);
  const [eventsReloadKey, setEventsReloadKey] = useState(0);
  const [selectedEventId, setSelectedEventId] = useState<number | null>(eventId);
  const [selectedBatchId, setSelectedBatchId] = useState<number | null>(batchId);
  const [eventDetail, setEventDetail] = useState<ReviewEvent | null>(null);
  const [batches, setBatches] = useState<BatchSummary[]>([]);

  const [items, setItems] = useState<ReviewItem[]>([]);
  const [counts, setCounts] = useState<ReviewCounts>(emptyCounts);
  const [itemsLoading, setItemsLoading] = useState(true);
  const [itemsError, setItemsError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [backgroundError, setBackgroundError] = useState<string | null>(null);
  const [itemsReloadKey, setItemsReloadKey] = useState(0);
  const [eventStatus, setEventStatus] = useState('');
  const [scopeCanDecide, setScopeCanDecide] = useState<boolean | null>(null);
  const [eventDetailError, setEventDetailError] = useState<string | null>(null);
  const [eventDetailLoading, setEventDetailLoading] = useState(false);
  const [eventDetailReloadKey, setEventDetailReloadKey] = useState(0);

  const [activeFilter, setActiveFilter] = useState<ReviewFilterId>('all');
  const [selectedResourceId, setSelectedResourceId] = useState<number | null>(null);
  const [reason, setReason] = useState<ReviewReason | ''>('');
  const [savingId, setSavingId] = useState<number | null>(null);
  const [notice, setNotice] = useState<ReviewNotice | null>(null);
  const [completing, setCompleting] = useState(false);
  const [showUpload, setShowUpload] = useState(false);
  const [overlay, setOverlay] = useState<{ mode: 'compare' | 'preview'; resourceId: number } | null>(null);
  const [finalizationDialogOpen, setFinalizationDialogOpen] = useState(false);

  const scopeToken = scopeTokenFor(selectedEventId, selectedBatchId, activeFilter);
  const scopeTokenRef = useRef<string>(scopeToken);
  scopeTokenRef.current = scopeToken;
  const selectedEventIdRef = useRef<number | null>(selectedEventId);
  selectedEventIdRef.current = selectedEventId;
  const itemsScopeRef = useRef<string | null>(null);
  const batchesRequestRef = useRef(0);
  const eventsRequestRef = useRef(0);
  const eventDetailRequestRef = useRef(0);
  const itemsRequestRef = useRef(0);
  const saveRequestRef = useRef(0);
  const completeRequestRef = useRef(0);
  const savingIdRef = useRef<number | null>(null);
  const completingRef = useRef(false);

  function mutationBusy(): boolean {
    return savingIdRef.current !== null || completingRef.current;
  }

  useEffect(() => {
    setSelectedEventId(eventId ?? null);
    setSelectedBatchId(batchId ?? null);
    setSelectedResourceId(null);
    setActiveFilter('all');
    setReason('');
    setNotice(null);
    setScopeCanDecide(null);
    setEventDetail(null);
    setEventDetailError(null);
    setBatches([]);
    setOverlay(null);
    setFinalizationDialogOpen(false);
    batchesRequestRef.current += 1;
    eventDetailRequestRef.current += 1;
    itemsRequestRef.current += 1;
  }, [eventId, batchId]);

  useEffect(() => {
    if (!reviewAllowed) {
      return;
    }
    let cancelled = false;
    const requestId = ++eventsRequestRef.current;
    async function loadEvents() {
      setEventsLoading(true);
      setEventsError(null);
      try {
        const result = await apiCall<ReviewEvent[]>('review.events.list', {});
        if (cancelled || requestId !== eventsRequestRef.current) {
          return;
        }
        const list = Array.isArray(result) ? result : [];
        setEvents(list);
        setSelectedEventId((current) => {
          if (current != null) {
            return current;
          }
          return list.length > 0 ? list[0].id : null;
        });
      } catch (error) {
        if (cancelled || requestId !== eventsRequestRef.current) {
          return;
        }
        setEvents([]);
        setEventsError(errorMessage(error, 'Could not load events.'));
      } finally {
        if (!cancelled && requestId === eventsRequestRef.current) {
          setEventsLoading(false);
        }
      }
    }
    void loadEvents();
    return () => {
      cancelled = true;
    };
  }, [reviewAllowed, eventsReloadKey]);

  function applyItemsResult(result: ReviewListResult): void {
    const list = Array.isArray(result.items) ? result.items : [];
    const nextCounts = normalizeCounts(result.counts, list);
    setItems(list);
    setCounts(nextCounts);
    if (list.length > 0) {
      setScopeCanDecide(list.some((item) => item.can_decide));
    }
    setEventStatus(typeof result.event_status === 'string' ? result.event_status : '');
    if (result.batch) {
      const partial = result.batch;
      const enriched: BatchSummary =
        partial.item_count != null ? partial : { ...partial, item_count: nextCounts.total };
      setBatches((current) => mergeBatch(current, enriched));
    }
  }

  useEffect(() => {
    if (!reviewAllowed || selectedEventId == null) {
      setEventDetail(null);
      setBatches([]);
      setEventDetailError(null);
      setEventDetailLoading(false);
      return;
    }
    let cancelled = false;
    const targetEventId = selectedEventId;
    const detailRequestId = ++eventDetailRequestRef.current;
    const batchesRequestId = ++batchesRequestRef.current;
    setEventDetailLoading(true);
    setEventDetailError(null);
    setEventDetail((current) => (current && current.id === targetEventId ? current : null));
    setBatches([]);
    async function loadEventDetail() {
      const [detailResult, batchesResult] = await Promise.allSettled([
        apiCall<ReviewEvent>('review.events.get', { event_id: targetEventId }),
        apiCall<BatchSummary[]>('review.batches.list', { event_id: targetEventId }),
      ]);
      if (
        cancelled ||
        selectedEventIdRef.current !== targetEventId ||
        detailRequestId !== eventDetailRequestRef.current
      ) {
        return;
      }
      if (detailResult.status === 'fulfilled') {
        setEventDetail(detailResult.value);
      }
      let loadedBatches: BatchSummary[] | null = null;
      if (batchesResult.status === 'fulfilled' && Array.isArray(batchesResult.value)) {
        loadedBatches = batchesResult.value;
      } else if (detailResult.status === 'fulfilled' && Array.isArray(detailResult.value.batches)) {
        loadedBatches = detailResult.value.batches;
      }
      if (loadedBatches && batchesRequestId === batchesRequestRef.current) {
        setBatches(loadedBatches);
      }
      const errors: string[] = [];
      if (detailResult.status === 'rejected') {
        errors.push(
          `Could not load event details: ${errorMessage(detailResult.reason, 'Unknown error')}`,
        );
      }
      if (batchesResult.status === 'rejected' && !loadedBatches) {
        errors.push(
          `Could not load batches: ${errorMessage(batchesResult.reason, 'Unknown error')}`,
        );
      }
      setEventDetailError(errors.length > 0 ? errors.join(' · ') : null);
      setEventDetailLoading(false);
    }
    void loadEventDetail();
    return () => {
      cancelled = true;
    };
  }, [reviewAllowed, selectedEventId, eventDetailReloadKey]);

  useEffect(() => {
    if (!reviewAllowed || selectedEventId == null) {
      itemsRequestRef.current += 1;
      itemsScopeRef.current = null;
      setItems([]);
      setCounts(emptyCounts());
      setItemsLoading(false);
      setItemsError(null);
      setRefreshing(false);
      setBackgroundError(null);
      setScopeCanDecide(null);
      return;
    }
    const currentScopeKey = scopeTokenFor(selectedEventId, selectedBatchId, activeFilter);
    const fullLoad = itemsScopeRef.current !== currentScopeKey || itemsError !== null;
    itemsScopeRef.current = currentScopeKey;
    if (!fullLoad && mutationBusy()) {
      // Never start a background refresh while a decision/complete mutation is
      // in flight: its response could be older than the mutation's result.
      return;
    }
    let cancelled = false;
    const requestId = ++itemsRequestRef.current;
    const requestScope = currentScopeKey;
    const payload = buildItemsPayload(selectedEventId, selectedBatchId, activeFilter);
    async function loadItems() {
      if (fullLoad) {
        setItemsLoading(true);
        setItemsError(null);
        setRefreshing(false);
        setBackgroundError(null);
      } else {
        setRefreshing(true);
        setBackgroundError(null);
      }
      try {
        const result = await apiCall<ReviewListResult>('review.items.list', payload);
        if (
          cancelled ||
          requestId !== itemsRequestRef.current ||
          scopeTokenRef.current !== requestScope
        ) {
          return;
        }
        applyItemsResult(result);
      } catch (error) {
        if (
          cancelled ||
          requestId !== itemsRequestRef.current ||
          scopeTokenRef.current !== requestScope
        ) {
          return;
        }
        if (fullLoad) {
          setItems([]);
          setCounts(emptyCounts());
          setScopeCanDecide(null);
          setItemsError(errorMessage(error, 'Could not load review items.'));
        } else {
          setBackgroundError(errorMessage(error, 'Could not refresh review items.'));
        }
      } finally {
        if (requestId === itemsRequestRef.current) {
          if (fullLoad) {
            setItemsLoading(false);
          } else {
            setRefreshing(false);
          }
        }
      }
    }
    void loadItems();
    return () => {
      cancelled = true;
    };
  }, [reviewAllowed, selectedEventId, selectedBatchId, activeFilter, itemsReloadKey]);

  const visibleItems = useMemo(
    () => items.filter((item) => matchesReviewFilter(item, activeFilter)),
    [items, activeFilter],
  );

  const selectedIndex = visibleItems.findIndex((item) => item.resource_id === selectedResourceId);
  const effectiveIndex = selectedIndex >= 0 ? selectedIndex : visibleItems.length > 0 ? 0 : -1;
  const selectedItem = effectiveIndex >= 0 ? visibleItems[effectiveIndex] : null;

  const selectedEvent = useMemo(() => {
    if (eventDetail) {
      return eventDetail;
    }
    return events.find((event) => event.id === selectedEventId) ?? null;
  }, [eventDetail, events, selectedEventId]);

  const selectedBatch = useMemo(
    () => (selectedBatchId == null ? null : batches.find((batch) => batch.id === selectedBatchId) ?? null),
    [batches, selectedBatchId],
  );

  const progress = useMemo(() => {
    const percent = counts.total > 0 ? Math.floor((counts.resolved / counts.total) * 100) : 0;
    return {
      total: counts.total,
      resolved: counts.resolved,
      remaining: Math.max(0, counts.total - counts.resolved),
      percent,
    };
  }, [counts.total, counts.resolved]);

  const failedItems = useMemo(
    () => items.filter((item) => item.analysis_state === 'failed'),
    [items],
  );

  const needsPolling = useMemo(
    () =>
      batches.some((batch) => batch.status === 'uploading' || batch.status === 'analyzing') ||
      items.some((item) => item.analysis_state === 'pending'),
    [batches, items],
  );

  useEffect(() => {
    if (!reviewAllowed || selectedEventId == null || !needsPolling) {
      return;
    }
    let cancelled = false;
    const timer = window.setInterval(() => {
      if (cancelled || mutationBusy()) {
        return;
      }
      const targetEventId = selectedEventId;
      const requestId = ++batchesRequestRef.current;
      apiCall<BatchSummary[]>('review.batches.list', { event_id: targetEventId })
        .then((list) => {
          if (
            !cancelled &&
            !mutationBusy() &&
            requestId === batchesRequestRef.current &&
            selectedEventIdRef.current === targetEventId &&
            Array.isArray(list)
          ) {
            setBatches(list);
          }
        })
        .catch(() => undefined);
      if (!cancelled && !mutationBusy()) {
        setItemsReloadKey((key) => key + 1);
      }
    }, 5000);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
    };
  }, [reviewAllowed, selectedEventId, needsPolling]);

  const overlayItem = overlay ? items.find((item) => item.resource_id === overlay.resourceId) ?? null : null;
  const effectiveEventStatus = eventStatus || eventDetail?.status || selectedEvent?.status || '';
  const isLead = bootstrap?.capabilities.manage_events === true;
  const eventReviewOpen =
    ['collecting', 'reviewing', 'ready'].includes(effectiveEventStatus) ||
    (isLead && effectiveEventStatus === 'reopened');
  const eventLocked = effectiveEventStatus !== '' && !eventReviewOpen;
  const selectedBatchOpen =
    selectedBatch != null && selectedBatch.status !== 'reviewed' && selectedBatch.status !== 'void';
  const scopeReady = selectedEventId != null && !itemsLoading && itemsError === null;
  const defaultScopeDecidable =
    reviewAllowed && selectedBatch != null && selectedBatchOpen && !eventLocked;
  const scopeDecidable = scopeReady && (scopeCanDecide ?? defaultScopeDecidable);
  const cardsClosed =
    Boolean(selectedEvent?.cards_closed_at) || Boolean(eventDetail?.cards_closed_at);
  const uploadEventOpen =
    (effectiveEventStatus === 'collecting' || effectiveEventStatus === 'reviewing') && !cardsClosed;
  const selectedBatchWritable =
    selectedBatchId == null || (selectedBatch != null && selectedBatchOpen);
  const uploadAllowed =
    reviewAllowed &&
    uploadEventOpen &&
    (selectedBatchId == null
      ? scopeCanDecide !== false
      : selectedBatchWritable && scopeDecidable);
  let uploadDisabledReason: string | undefined;
  if (!uploadAllowed) {
    if (!uploadEventOpen) {
      uploadDisabledReason = cardsClosed
        ? 'Cards are closed for this event.'
        : 'Uploads are only available while an event is collecting or reviewing.';
    } else if (selectedBatchId != null && !selectedBatchWritable) {
      uploadDisabledReason = 'The selected batch is locked and cannot accept uploads.';
    } else if (selectedBatchId != null && !scopeReady) {
      uploadDisabledReason = 'Waiting for review items to load before uploading.';
    } else {
      uploadDisabledReason = 'You do not have permission to upload in this context.';
    }
  }

  const uploadEvents = useMemo(() => {
    const merged = events.map((event) =>
      event.id === selectedEventId && selectedEvent ? { ...event, ...selectedEvent } : event,
    );
    if (selectedEvent && !merged.some((event) => event.id === selectedEvent.id)) {
      merged.push(selectedEvent);
    }
    return merged.filter(
      (event) =>
        (event.status === 'collecting' || event.status === 'reviewing') && !event.cards_closed_at,
    );
  }, [events, selectedEvent, selectedEventId]);

  let completeDisabledReason = 'Complete review';
  if (completing) {
    completeDisabledReason = 'Completing review…';
  } else if (savingId !== null) {
    completeDisabledReason = 'Wait for the current decision to save.';
  } else if (selectedBatchId == null) {
    completeDisabledReason = 'Select a batch to complete its review.';
  } else if (!selectedBatch) {
    completeDisabledReason = 'Batch details are still loading.';
  } else if (selectedBatch.status === 'reviewed') {
    completeDisabledReason = 'This batch is already reviewed.';
  } else if (selectedBatch.status === 'void') {
    completeDisabledReason = 'This batch has been voided.';
  } else if (eventLocked) {
    completeDisabledReason = 'This event is locked.';
  } else if (!scopeReady) {
    completeDisabledReason = itemsLoading
      ? 'Review items are still loading.'
      : 'Review items could not be loaded.';
  } else if (!scopeDecidable) {
    completeDisabledReason = 'You cannot complete review for this batch.';
  } else if (counts.blocking > 0) {
    completeDisabledReason = 'Resolve every pending and deferred item first.';
  }

  const completeDisabled =
    completing ||
    savingId !== null ||
    selectedBatchId == null ||
    selectedBatch == null ||
    counts.blocking > 0 ||
    !scopeDecidable ||
    eventLocked ||
    selectedBatch.status === 'reviewed' ||
    selectedBatch.status === 'void';

  async function refreshBatches(options: { eventId?: number; silent?: boolean } = {}): Promise<boolean> {
    const targetEventId = options.eventId ?? selectedEventIdRef.current;
    if (!reviewAllowed || targetEventId == null) {
      return false;
    }
    const requestId = ++batchesRequestRef.current;
    try {
      const list = await apiCall<BatchSummary[]>('review.batches.list', { event_id: targetEventId });
      if (requestId !== batchesRequestRef.current || selectedEventIdRef.current !== targetEventId) {
        return false;
      }
      if (Array.isArray(list)) {
        setBatches(list);
      }
      return true;
    } catch (error) {
      if (requestId !== batchesRequestRef.current || selectedEventIdRef.current !== targetEventId) {
        return false;
      }
      if (!options.silent) {
        setNotice({
          kind: 'error',
          message: `Could not refresh batch statuses. ${errorMessage(error, 'Please try again.')}`,
        });
      }
      return false;
    }
  }

  function handleSelectEvent(nextEventId: number | null): void {
    batchesRequestRef.current += 1;
    eventDetailRequestRef.current += 1;
    itemsRequestRef.current += 1;
    setSelectedEventId(nextEventId);
    setSelectedBatchId(null);
    setSelectedResourceId(null);
    setActiveFilter('all');
    setReason('');
    setNotice(null);
    setScopeCanDecide(null);
    setEventDetail(null);
    setEventDetailError(null);
    setEventDetailLoading(false);
    setBatches([]);
    setBackgroundError(null);
    setRefreshing(false);
    setOverlay(null);
    setFinalizationDialogOpen(false);
  }

  function handleSelectBatch(nextBatchId: number | null): void {
    itemsRequestRef.current += 1;
    setSelectedBatchId(nextBatchId);
    setSelectedResourceId(null);
    setActiveFilter('all');
    setNotice(null);
    setScopeCanDecide(null);
    setBackgroundError(null);
    setRefreshing(false);
    setOverlay(null);
  }

  function handleFilterChange(nextFilter: ReviewFilterId): void {
    itemsRequestRef.current += 1;
    setActiveFilter(nextFilter);
    setSelectedResourceId(null);
    setBackgroundError(null);
    setRefreshing(false);
    setOverlay(null);
  }

  function handleUploadClose(): void {
    setShowUpload(false);
    void refreshBatches();
    setItemsReloadKey((key) => key + 1);
  }

  function handleBatchClosed(): void {
    void refreshBatches();
    setItemsReloadKey((key) => key + 1);
  }

  function reloadCurrentScopeAfterMutation(): void {
    // A successful mutation completed after the user switched event/batch/filter.
    // Drop any in-flight list response for the new scope and reload it so the
    // committed server state is reflected.
    itemsRequestRef.current += 1;
    itemsScopeRef.current = null;
    setRefreshing(false);
    setItemsReloadKey((key) => key + 1);
    void refreshBatches({ silent: true });
  }

  async function reloadAfterConflict(
    requestScope: string,
    reloadPayload: Record<string, unknown>,
    rollback: () => void,
  ): Promise<void> {
    itemsRequestRef.current += 1;
    const requestId = itemsRequestRef.current;
    const conflictScope = scopeTokenRef.current;
    try {
      const result = await apiCall<ReviewListResult>('review.items.list', reloadPayload);
      if (scopeTokenRef.current !== requestScope || scopeTokenRef.current !== conflictScope) {
        if (scopeTokenRef.current !== requestScope) {
          reloadCurrentScopeAfterMutation();
        }
        return;
      }
      if (requestId !== itemsRequestRef.current) {
        return;
      }
      applyItemsResult(result);
      setRefreshing(false);
      setNotice({
        kind: 'conflict',
        message:
          'Conflict: this item changed since it was loaded. The list has been refreshed; review the current decision and try again.',
      });
    } catch (reloadError) {
      if (scopeTokenRef.current !== requestScope) {
        reloadCurrentScopeAfterMutation();
        return;
      }
      if (requestId !== itemsRequestRef.current) {
        return;
      }
      rollback();
      setNotice({
        kind: 'error',
        message: `Conflict: this item changed since it was loaded. Could not refresh the list: ${errorMessage(
          reloadError,
          'Please refresh and try again.',
        )}`,
      });
    }
  }

  async function runDecision(item: ReviewItem, decision: ReviewDecision): Promise<void> {
    if (!reviewAllowed || !item.can_decide || savingId !== null || selectedEventId == null) {
      return;
    }
    const requestScope = scopeTokenRef.current;
    const reloadPayload = buildItemsPayload(selectedEventId, selectedBatchId, activeFilter);
    const saveRequest = ++saveRequestRef.current;
    const previous = { review_state: item.review_state, deferred: isItemDeferred(item) };
    const optimistic = { review_state: decision, deferred: previous.deferred };
    const rollback = () => {
      setItems((current) =>
        current.map((candidate) =>
          candidate.resource_id === item.resource_id ? item : candidate,
        ),
      );
      setCounts((current) => adjustCounts(current, optimistic, previous));
    };
    savingIdRef.current = item.resource_id;
    // Invalidate any in-flight background/polling list response so it cannot
    // overwrite the optimistic state below.
    itemsRequestRef.current += 1;
    setRefreshing(false);
    setSelectedResourceId(item.resource_id);
    setSavingId(item.resource_id);
    setNotice(null);
    setItems((current) =>
      current.map((candidate) =>
        candidate.resource_id === item.resource_id
          ? { ...candidate, review_state: decision }
          : candidate,
      ),
    );
    setCounts((current) => adjustCounts(current, previous, optimistic));

    const payload: Record<string, unknown> = {
      resource_id: item.resource_id,
      decision,
      expected_updated_at: item.updated_at,
    };
    if (reason && decision !== 'pending') {
      payload.reason = reason;
    }

    try {
      const returned = await apiCall<ReviewItem>('review.items.decide', payload);
      if (scopeTokenRef.current !== requestScope) {
        reloadCurrentScopeAfterMutation();
        return;
      }
      if (returned && typeof returned === 'object') {
        setItems((current) =>
          current.map((candidate) =>
            candidate.resource_id === item.resource_id
              ? mergeReturnedItem(candidate, returned)
              : candidate,
          ),
        );
        const returnedState = returned.review_state ?? decision;
        const returnedDeferred =
          returned.deferred !== undefined ? normalizeDeferred(returned.deferred) : optimistic.deferred;
        if (returnedState !== optimistic.review_state || returnedDeferred !== optimistic.deferred) {
          setCounts((current) =>
            adjustCounts(current, optimistic, {
              review_state: returnedState,
              deferred: returnedDeferred,
            }),
          );
        }
      }
      setReason('');
    } catch (error) {
      if (scopeTokenRef.current !== requestScope) {
        return;
      }
      if (isConflictError(error)) {
        await reloadAfterConflict(requestScope, reloadPayload, rollback);
      } else {
        rollback();
        setNotice({
          kind: 'error',
          message: `Could not save the decision. ${errorMessage(error, 'Please try again.')}`,
        });
      }
    } finally {
      if (saveRequestRef.current === saveRequest) {
        savingIdRef.current = null;
        setSavingId(null);
      }
    }
  }

  async function runDefer(item: ReviewItem): Promise<void> {
    if (!reviewAllowed || !item.can_decide || savingId !== null || selectedEventId == null) {
      return;
    }
    const requestScope = scopeTokenRef.current;
    const reloadPayload = buildItemsPayload(selectedEventId, selectedBatchId, activeFilter);
    const saveRequest = ++saveRequestRef.current;
    const beforeDeferred = isItemDeferred(item);
    const nextDeferred = !beforeDeferred;
    const previous = { review_state: item.review_state, deferred: beforeDeferred };
    const optimistic = { review_state: item.review_state, deferred: nextDeferred };
    const rollback = () => {
      setItems((current) =>
        current.map((candidate) =>
          candidate.resource_id === item.resource_id ? item : candidate,
        ),
      );
      setCounts((current) => adjustCounts(current, optimistic, previous));
    };
    savingIdRef.current = item.resource_id;
    itemsRequestRef.current += 1;
    setRefreshing(false);
    setSelectedResourceId(item.resource_id);
    setSavingId(item.resource_id);
    setNotice(null);
    setReason('');
    setItems((current) =>
      current.map((candidate) =>
        candidate.resource_id === item.resource_id
          ? { ...candidate, deferred: nextDeferred }
          : candidate,
      ),
    );
    setCounts((current) => adjustCounts(current, previous, optimistic));

    try {
      const returned = await apiCall<ReviewItem>('review.items.defer', {
        resource_id: item.resource_id,
        deferred: nextDeferred,
        expected_updated_at: item.updated_at,
      });
      if (scopeTokenRef.current !== requestScope) {
        reloadCurrentScopeAfterMutation();
        return;
      }
      if (returned && typeof returned === 'object') {
        setItems((current) =>
          current.map((candidate) =>
            candidate.resource_id === item.resource_id
              ? mergeReturnedItem(candidate, returned)
              : candidate,
          ),
        );
        if (returned.deferred !== undefined) {
          const returnedDeferred = normalizeDeferred(returned.deferred);
          if (returnedDeferred !== nextDeferred) {
            setCounts((current) =>
              adjustCounts(current, optimistic, {
                review_state: returned.review_state ?? item.review_state,
                deferred: returnedDeferred,
              }),
            );
          }
        }
      }
    } catch (error) {
      if (scopeTokenRef.current !== requestScope) {
        return;
      }
      if (isConflictError(error)) {
        await reloadAfterConflict(requestScope, reloadPayload, rollback);
      } else {
        rollback();
        setNotice({
          kind: 'error',
          message: `Could not save the bookmark. ${errorMessage(error, 'Please try again.')}`,
        });
      }
    } finally {
      if (saveRequestRef.current === saveRequest) {
        savingIdRef.current = null;
        setSavingId(null);
      }
    }
  }

  async function handleComplete(): Promise<void> {
    if (completeDisabled || selectedBatchId == null) {
      return;
    }
    const requestScope = scopeTokenRef.current;
    const requestBatchId = selectedBatchId;
    const requestEventId = selectedEventId;
    const request = ++completeRequestRef.current;
    const previousBatch = selectedBatch
      ? batches.find((batch) => batch.id === requestBatchId) ?? null
      : null;
    completingRef.current = true;
    itemsRequestRef.current += 1;
    batchesRequestRef.current += 1;
    setRefreshing(false);
    setCompleting(true);
    if (previousBatch) {
      setBatches((current) =>
        mergeBatch(current, { ...previousBatch, status: 'reviewed' }),
      );
      setItems((current) =>
        current.map((item) =>
          item.batch_id === requestBatchId ? { ...item, can_decide: false } : item,
        ),
      );
      setScopeCanDecide(false);
    }
    setNotice(null);
    try {
      const completed = await apiCall<BatchSummary>('review.batches.complete', {
        batch_id: requestBatchId,
      });
      if (scopeTokenRef.current !== requestScope) {
        reloadCurrentScopeAfterMutation();
        return;
      }
      if (completed && typeof completed === 'object') {
        setBatches((current) => mergeBatch(current, completed));
      } else if (previousBatch) {
        setBatches((current) => mergeBatch(current, previousBatch));
        void refreshBatches({ eventId: requestEventId ?? undefined });
      } else {
        void refreshBatches({ eventId: requestEventId ?? undefined });
      }
      setItems((current) =>
        current.map((item) =>
          item.batch_id === requestBatchId ? { ...item, can_decide: false } : item,
        ),
      );
      setScopeCanDecide(false);
      const label =
        (completed && typeof completed.card_label === 'string' && completed.card_label) ||
        previousBatch?.card_label ||
        'this batch';
      setNotice({ kind: 'success', message: `Review completed for ${label}.` });
    } catch (error) {
      if (scopeTokenRef.current !== requestScope) {
        reloadCurrentScopeAfterMutation();
        return;
      }
      if (previousBatch) {
        setBatches((current) => mergeBatch(current, previousBatch));
        setItemsReloadKey((key) => key + 1);
      }
      if (isConflictError(error)) {
        setNotice({
          kind: 'error',
          message: `Could not complete review. ${errorMessage(error, 'The batch changed; refreshing.')}`,
        });
        void refreshBatches({ eventId: requestEventId ?? undefined });
        setItemsReloadKey((key) => key + 1);
      } else {
        setNotice({
          kind: 'error',
          message: `Could not complete review. ${errorMessage(error, 'Please try again.')}`,
        });
      }
    } finally {
      if (completeRequestRef.current === request) {
        completingRef.current = false;
        setCompleting(false);
      }
    }
  }

  useReviewKeyboard<ReviewItem>({
    items: visibleItems,
    selectedIndex: effectiveIndex,
    enabled:
      reviewAllowed &&
      overlay === null &&
      !showUpload &&
      !finalizationDialogOpen &&
      !completing &&
      !itemsLoading,
    onSelectIndex: (index) => {
      const item = visibleItems[index];
      if (item) {
        setSelectedResourceId(item.resource_id);
      }
    },
    onKeep: (item) => {
      void runDecision(item, 'keep');
    },
    onReject: (item) => {
      void runDecision(item, 'reject');
    },
    onDefer: (item) => {
      void runDefer(item);
    },
    onUndo: (item) => {
      void runDecision(item, 'pending');
    },
    onCompare: (item) => {
      setOverlay({ mode: 'compare', resourceId: item.resource_id });
    },
  });

  if (!reviewAllowed) {
    return (
      <section className="hmcc-review hmcc-review-unavailable" aria-labelledby="hmcc-review-unavailable">
        <div className="hmcc-empty">
          <h1 id="hmcc-review-unavailable">Review unavailable</h1>
          <p className="hmcc-muted">You do not have permission to review media in this workspace.</p>
        </div>
      </section>
    );
  }

  return (
    <section className="hmcc-review" aria-labelledby="hmcc-review-heading">
      {notice ? (
        <div
          className={`hmcc-review-notice hmcc-review-notice-${notice.kind}`}
          role={notice.kind === 'success' ? 'status' : 'alert'}
          data-testid="review-notice"
        >
          <p>{notice.message}</p>
          <button
            type="button"
            className="hmcc-button"
            aria-label="Dismiss notice"
            onClick={() => setNotice(null)}
          >
            Dismiss
          </button>
        </div>
      ) : null}

      <ReviewToolbar
        events={events}
        selectedEventId={selectedEventId}
        onEventChange={handleSelectEvent}
        selectedBatchLabel={selectedBatch?.card_label ?? null}
        selectedBatchStatus={selectedBatch?.status ?? null}
        counts={counts}
        progress={progress}
        activeFilter={activeFilter}
        onFilterChange={handleFilterChange}
        selectedItem={selectedItem}
        saving={savingId !== null}
        reason={reason}
        onReasonChange={setReason}
        onKeep={() => {
          if (selectedItem) {
            void runDecision(selectedItem, 'keep');
          }
        }}
        onReject={() => {
          if (selectedItem) {
            void runDecision(selectedItem, 'reject');
          }
        }}
        onDefer={() => {
          if (selectedItem) {
            void runDefer(selectedItem);
          }
        }}
        onUndo={() => {
          if (selectedItem) {
            void runDecision(selectedItem, 'pending');
          }
        }}
        onPreview={() => {
          if (selectedItem) {
            setOverlay({ mode: 'preview', resourceId: selectedItem.resource_id });
          }
        }}
        onCompare={() => {
          if (selectedItem) {
            setOverlay({ mode: 'compare', resourceId: selectedItem.resource_id });
          }
        }}
        onOpenUpload={() => {
          if (uploadAllowed) {
            setShowUpload(true);
          }
        }}
        uploadDisabled={!uploadAllowed}
        uploadDisabledReason={uploadDisabledReason}
        onComplete={() => {
          void handleComplete();
        }}
        completeDisabled={completeDisabled}
        completeDisabledReason={completeDisabledReason}
        completing={completing}
      />

      {selectedEvent ? (
        <EventFinalizationActions
          key={selectedEvent.id}
          event={selectedEvent}
          bootstrap={bootstrap}
          onDialogOpenChange={setFinalizationDialogOpen}
          onChanged={() => {
            setEventsReloadKey((key) => key + 1);
            setEventDetailReloadKey((key) => key + 1);
            setItemsReloadKey((key) => key + 1);
          }}
        />
      ) : null}

      <div className="hmcc-review-layout">
        <aside className="hmcc-review-sidebar" aria-label="Batches">
          <div className="hmcc-sidebar-header">
            <div>
              <h2>Card batches</h2>
              {selectedEvent ? (
                <p className="hmcc-muted">
                  {selectedEvent.event_date} · {selectedEvent.display_name}
                </p>
              ) : eventsLoading ? (
                <p className="hmcc-muted">Loading events…</p>
              ) : null}
            </div>
            <button
              type="button"
              className="hmcc-button hmcc-button-small"
              aria-label="Refresh statuses"
              onClick={() => {
                void refreshBatches();
                setItemsReloadKey((key) => key + 1);
              }}
            >
              Refresh
            </button>
          </div>

          {eventsError ? (
            <div className="hmcc-sidebar-error hmcc-error" role="alert">
              <p>{eventsError}</p>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setEventsReloadKey((key) => key + 1)}
              >
                Try again
              </button>
            </div>
          ) : null}

          {eventDetailError ? (
            <div className="hmcc-sidebar-error hmcc-error" role="alert">
              <p>{eventDetailError}</p>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setEventDetailReloadKey((key) => key + 1)}
              >
                Retry
              </button>
            </div>
          ) : null}

          {selectedEventId != null ? (
            <ul className="hmcc-batch-list" aria-label="Batch list">
              <li>
                <button
                  type="button"
                  className={`hmcc-batch-item${selectedBatchId === null ? ' hmcc-batch-item-active' : ''}`}
                  aria-pressed={selectedBatchId === null}
                  onClick={() => handleSelectBatch(null)}
                >
                  <span className="hmcc-batch-top">
                    <span className="hmcc-batch-label">All batches</span>
                  </span>
                  <span className="hmcc-batch-count">
                    {selectedEvent?.item_count != null
                      ? `${selectedEvent.item_count} ${selectedEvent.item_count === 1 ? 'item' : 'items'}`
                      : 'All items'}
                  </span>
                </button>
              </li>
              {batches.map((batch) => (
                <li key={batch.id}>
                  <button
                    type="button"
                    className={`hmcc-batch-item${selectedBatchId === batch.id ? ' hmcc-batch-item-active' : ''}`}
                    aria-pressed={selectedBatchId === batch.id}
                    onClick={() => handleSelectBatch(batch.id)}
                  >
                    <span className="hmcc-batch-top">
                      <span className="hmcc-batch-label">{batch.card_label}</span>
                      <span
                        className={`hmcc-batch-status hmcc-batch-status-${batch.status}`}
                        data-status={batch.status}
                      >
                        {batchStatusLabel(batch.status)}
                      </span>
                    </span>
                    <span className="hmcc-batch-count">
                      {batch.item_count != null
                        ? `${batch.item_count} ${batch.item_count === 1 ? 'item' : 'items'}`
                        : selectedBatchId === batch.id
                          ? `${counts.total} ${counts.total === 1 ? 'item' : 'items'}`
                          : 'Items pending'}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          ) : (
            <p className="hmcc-muted">Choose an event to see its batches.</p>
          )}

          {selectedEventId != null &&
          !eventDetailLoading &&
          !eventsLoading &&
          batches.length === 0 &&
          !eventsError &&
          !eventDetailError ? (
            <p className="hmcc-muted hmcc-sidebar-empty">
              No card batches yet. Upload a card to start collecting captures.
            </p>
          ) : null}
          <p className="hmcc-sidebar-hint hmcc-muted">
            Statuses update while uploads and analysis are in progress. Upload retries and per-file
            errors appear in the Upload card dialog.
          </p>
        </aside>

        <div className="hmcc-review-content">
          {failedItems.length > 0 ? (
            <section className="hmcc-analysis-errors" aria-label="Analysis issues">
              <h2>Analysis issues</h2>
              <ul>
                {failedItems.map((item) => (
                  <li key={item.id ?? item.resource_id}>
                    <strong>{itemDisplayTitle(item)}</strong>: {item.analysis_error || 'Analysis failed'}
                  </li>
                ))}
              </ul>
            </section>
          ) : null}

          {refreshing && !itemsLoading && !itemsError ? (
            <p
              className="hmcc-review-refreshing hmcc-muted"
              role="status"
              aria-live="polite"
              data-testid="review-refreshing"
            >
              Refreshing…
            </p>
          ) : null}

          {backgroundError && !itemsLoading && !itemsError ? (
            <div className="hmcc-review-refresh-error hmcc-error" role="alert">
              <p>{backgroundError}</p>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setItemsReloadKey((key) => key + 1)}
              >
                Retry refresh
              </button>
            </div>
          ) : null}

          {itemsLoading ? (
            <p className="hmcc-state" role="status">
              Loading review…
            </p>
          ) : itemsError ? (
            <div className="hmcc-state hmcc-error" role="alert">
              <p>{itemsError}</p>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setItemsReloadKey((key) => key + 1)}
              >
                Try again
              </button>
            </div>
          ) : visibleItems.length === 0 ? (
            <div className="hmcc-empty">
              <h2>Review queue is empty</h2>
              <p className="hmcc-muted">
                {selectedEventId == null
                  ? 'Choose an event to begin reviewing.'
                  : 'No items match this view or filter.'}
              </p>
            </div>
          ) : (
            <ReviewGrid
              items={visibleItems}
              selectedResourceId={selectedItem?.resource_id ?? null}
              onSelect={(item) => setSelectedResourceId(item.resource_id)}
            />
          )}
        </div>
      </div>

      {showUpload ? (
        <UploadCardModal
          events={
            uploadEvents.length > 0
              ? uploadEvents
              : uploadEventOpen && selectedEvent
                ? [{ ...selectedEvent, status: effectiveEventStatus || selectedEvent.status }]
                : []
          }
          initialEventId={selectedEventId}
          onClose={handleUploadClose}
          onBatchClosed={handleBatchClosed}
        />
      ) : null}

      {overlay && overlayItem ? (
        <CompareOverlay
          primary={overlayItem}
          mode={overlay.mode}
          onClose={() => setOverlay(null)}
        />
      ) : null}
    </section>
  );
}

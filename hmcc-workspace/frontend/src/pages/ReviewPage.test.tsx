import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { ApiRequestError, apiCall } from '../lib/api';
import type {
  BatchSummary,
  BootstrapData,
  ReviewCounts,
  ReviewEvent,
  ReviewItem,
  ReviewListResponse,
  ReviewPeer,
  ReviewProgress,
} from '../lib/types';
import ReviewPage from './ReviewPage';

vi.mock('../lib/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../lib/api')>();
  return { ...actual, apiCall: vi.fn(), apiUpload: vi.fn() };
});

const mockedApiCall = vi.mocked(apiCall);

const bootstrap: BootstrapData = {
  user: { ref: 1, username: 'admin', fullname: 'Admin user' },
  csrf_token: 'csrf-token',
  base_url: 'http://localhost:8082',
  plugin_url: '/plugins/hmcc_workspace',
  capabilities: { library: true, review: true, people: true, actions: true },
  field_ids: { person_field: 29, action_field: 5, view_title_field: 8, filename_field: 51 },
};

const BASE_UPDATED = '2026-12-17 09:01:00';

function isDeferredValue(value: boolean | number | string | null | undefined): boolean {
  return value === true || value === 1 || value === '1' || value === 'true';
}

function makePeer(overrides: Partial<ReviewPeer> = {}): ReviewPeer {
  return {
    id: 201,
    item_id: 201,
    resource_id: 201,
    batch_id: 56,
    card_label: 'Camera B',
    original_filename: 'IMG_0001_copy.jpg',
    captured_at: '2026-12-17 09:00:03',
    review_state: 'pending',
    deferred: 0,
    can_decide: false,
    title: 'Opening worship copy.jpg',
    thumb_url: '/thumb/201',
    preview_url: '/preview/201',
    media_type: 'image',
    flags: ['preview_low_res'],
    ...overrides,
  };
}

function makeItem(overrides: Partial<ReviewItem> = {}): ReviewItem {
  return {
    id: 11,
    resource_id: 101,
    event_id: 7,
    batch_id: 55,
    original_filename: 'IMG_0001.jpg',
    captured_at: '2026-12-17 09:00:00',
    analysis_state: 'ready',
    analysis_error: null,
    flags: [],
    metrics: {},
    video: null,
    time: null,
    review_state: 'pending',
    deferred: false,
    decided_by: null,
    decided_at: null,
    decision_note: null,
    updated_at: BASE_UPDATED,
    card_label: 'Camera A',
    can_decide: true,
    title: 'Opening worship.jpg',
    thumb_url: '/thumb/101',
    preview_url: '/preview/101',
    media_type: 'image',
    duplicate_group_id: null,
    duplicate_group_size: 0,
    duplicate_similarity: null,
    duplicate_peers: [],
    ...overrides,
  };
}

function makeBatch(overrides: Partial<BatchSummary> = {}): BatchSummary {
  return {
    id: 55,
    event_id: 7,
    card_label: 'Camera A',
    reviewer_user_id: 1,
    clock_offset_seconds: 0,
    status: 'in_review',
    upload_closed_at: '2026-12-17 09:10:00',
    created_by: 1,
    created_at: '2026-12-17 09:00:00',
    updated_at: '2026-12-17 09:10:00',
    item_count: 4,
    ...overrides,
  };
}

function makeEvent(overrides: Partial<ReviewEvent> = {}): ReviewEvent {
  return {
    id: 7,
    event_date: '2026-12-17',
    display_name: 'Sunday Celebration',
    event_slug: 'SundayCelebration',
    library_workspace_id: 1,
    final_collection_id: null,
    timezone: 'Asia/Hong_Kong',
    status: 'reviewing',
    cards_closed_at: null,
    created_by: 1,
    created_at: '2026-12-17 09:00:00',
    updated_at: '2026-12-17 09:00:00',
    batch_count: 3,
    item_count: 4,
    pending_count: 3,
    keep_count: 1,
    reject_count: 0,
    ...overrides,
  };
}

function defaultItems(): ReviewItem[] {
  return [
    makeItem({
      id: 11,
      resource_id: 101,
      title: 'Opening worship.jpg',
      flags: ['blur_review'],
      duplicate_group_id: 9,
      duplicate_group_size: 2,
      duplicate_similarity: 0.93,
      duplicate_peers: [makePeer()],
    }),
    makeItem({
      id: 12,
      resource_id: 102,
      title: 'Sermon wide.jpg',
      original_filename: 'sermon.mov',
      captured_at: null,
      flags: ['video_short', 'missing_time'],
      media_type: 'video',
      preview_url: '/preview/video-102',
      analysis_state: 'failed',
      analysis_error: 'Preview unavailable for video',
    }),
    makeItem({
      id: 13,
      resource_id: 103,
      title: 'Deferred photo.jpg',
      original_filename: 'IMG_0003.jpg',
      deferred: true,
    }),
    makeItem({
      id: 14,
      resource_id: 104,
      title: 'Kept photo.jpg',
      original_filename: 'IMG_0004.jpg',
      review_state: 'keep',
    }),
  ];
}

function defaultBatches(): BatchSummary[] {
  return [
    makeBatch(),
    makeBatch({ id: 56, card_label: 'Camera B', status: 'analyzing', item_count: 2 }),
    makeBatch({ id: 57, card_label: 'Camera C', status: 'uploading', item_count: 0 }),
    makeBatch({ id: 58, card_label: 'Camera D', status: 'ready', item_count: 1 }),
  ];
}

function computeCounts(items: ReviewItem[]): ReviewCounts {
  const counts: ReviewCounts = {
    total: items.length,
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
  for (const item of items) {
    if (item.review_state === 'pending' || item.review_state === 'keep' || item.review_state === 'reject') {
      counts[item.review_state] += 1;
    }
    const deferred = isDeferredValue(item.deferred);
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

function computeProgress(items: ReviewItem[]): ReviewProgress {
  const counts = computeCounts(items);
  return {
    total: counts.total,
    resolved: counts.resolved,
    remaining: Math.max(0, counts.total - counts.resolved),
    percent: counts.total > 0 ? Math.floor((counts.resolved / counts.total) * 100) : 0,
  };
}

function matchesFilters(item: ReviewItem, filters: Record<string, unknown>): boolean {
  if (typeof filters.review_state === 'string') {
    const target = filters.review_state === 'unreviewed' ? 'pending' : filters.review_state;
    if (target !== 'all' && item.review_state !== target) {
      return false;
    }
  }
  if (filters.deferred === true && !isDeferredValue(item.deferred)) {
    return false;
  }
  if ((filters.duplicate_only === true || filters.duplicate_group === true) && item.duplicate_group_id == null) {
    return false;
  }
  if (typeof filters.duplicate_group_id === 'number' && item.duplicate_group_id !== filters.duplicate_group_id) {
    return false;
  }
  if (
    filters.quality_flags === true &&
    !item.flags.some((flag) => flag !== 'missing_time' && !flag.startsWith('video_'))
  ) {
    return false;
  }
  if (filters.video_issues === true && !item.flags.some((flag) => flag.startsWith('video_'))) {
    return false;
  }
  if (
    filters.missing_time === true &&
    item.captured_at != null &&
    !item.flags.includes('missing_time')
  ) {
    return false;
  }
  if (typeof filters.analysis_state === 'string' && item.analysis_state !== filters.analysis_state) {
    return false;
  }
  return true;
}

interface HarnessOptions {
  items?: ReviewItem[];
  batches?: BatchSummary[];
  event?: ReviewEvent;
}

function createHarness(options: HarnessOptions = {}) {
  let items = (options.items ?? defaultItems()).map((item) => ({ ...item }));
  let batches = (options.batches ?? defaultBatches()).map((batch) => ({ ...batch }));
  const event = options.event ?? makeEvent();
  let updateCounter = 0;
  const listCalls: Record<string, unknown>[] = [];

  function nextUpdated(previous: string): string {
    updateCounter += 1;
    return `${previous}~${updateCounter}`;
  }

  function makeListResponse(input: Record<string, unknown>): ReviewListResponse {
    const batchId = typeof input.batch_id === 'number' ? input.batch_id : null;
    const filters = (input.filters as Record<string, unknown> | undefined) ?? {};
    const scoped = batchId != null ? items.filter((item) => item.batch_id === batchId) : items;
    const filtered = scoped.filter((item) => matchesFilters(item, filters));
    return {
      event_id: event.id,
      event_status: event.status,
      event,
      batch_id: batchId,
      batch: batchId != null ? batches.find((batch) => batch.id === batchId) ?? null : null,
      items: filtered.map((item) => ({ ...item })),
      counts: computeCounts(scoped),
      progress: computeProgress(scoped),
      filtered_total: filtered.length,
    };
  }

  async function handler(action: string, input: Record<string, unknown> = {}): Promise<unknown> {
    switch (action) {
      case 'review.events.list':
        return [event];
      case 'review.events.get':
        return { ...event, batches };
      case 'review.batches.list':
        return batches;
      case 'review.items.list': {
        listCalls.push(input);
        return makeListResponse(input);
      }
      case 'review.items.decide': {
        const resourceId = Number(input.resource_id);
        const item = items.find((candidate) => candidate.resource_id === resourceId);
        if (!item) {
          throw new ApiRequestError('not_found', 'Item not found', 404);
        }
        if (input.expected_updated_at !== item.updated_at) {
          throw new ApiRequestError('conflict', 'Item has changed since it was loaded; refresh and try again', 409);
        }
        const decision = String(input.decision) as ReviewItem['review_state'];
        const decisionNote =
          input.reason != null && String(input.reason) !== ''
            ? String(input.reason)
            : decision === 'pending'
              ? null
              : item.decision_note;
        const updated: ReviewItem = {
          ...item,
          review_state: decision,
          decision_note: decisionNote,
          decided_by: 1,
          decided_at: '2026-12-17 11:00:00',
          updated_at: nextUpdated(item.updated_at),
        };
        items = items.map((candidate) => (candidate.resource_id === resourceId ? updated : candidate));
        return { ...updated };
      }
      case 'review.items.defer': {
        const resourceId = Number(input.resource_id);
        const item = items.find((candidate) => candidate.resource_id === resourceId);
        if (!item) {
          throw new ApiRequestError('not_found', 'Item not found', 404);
        }
        if (input.expected_updated_at !== item.updated_at) {
          throw new ApiRequestError('conflict', 'Item has changed since it was loaded; refresh and try again', 409);
        }
        const updated: ReviewItem = {
          ...item,
          deferred: Boolean(input.deferred),
          updated_at: nextUpdated(item.updated_at),
        };
        items = items.map((candidate) => (candidate.resource_id === resourceId ? updated : candidate));
        return { ...updated };
      }
      case 'review.batches.complete': {
        const batchId = Number(input.batch_id);
        const batch = batches.find((candidate) => candidate.id === batchId);
        if (!batch) {
          throw new ApiRequestError('not_found', 'Batch not found', 404);
        }
        const scoped = items.filter((item) => item.batch_id === batchId);
        const pending = scoped.filter((item) => item.review_state === 'pending').length;
        const deferred = scoped.filter((item) => isDeferredValue(item.deferred)).length;
        if (pending > 0 || deferred > 0) {
          throw new ApiRequestError(
            'invalid_state',
            `Cannot complete review: ${pending} pending and ${deferred} deferred item(s) remain unresolved`,
            409,
          );
        }
        const updated: BatchSummary = {
          ...batch,
          status: 'reviewed',
          reviewed_by: 1,
          reviewed_at: '2026-12-17 12:00:00',
        };
        batches = batches.map((candidate) => (candidate.id === batchId ? updated : candidate));
        return { ...updated };
      }
      default:
        throw new Error(`unexpected action ${action}`);
    }
  }

  return {
    handler,
    listCalls,
    event,
    makeListResponse,
    getItems: () => items,
    getBatches: () => batches,
    item: (resourceId: number) => {
      const found = items.find((candidate) => candidate.resource_id === resourceId);
      if (!found) {
        throw new Error(`missing item ${resourceId}`);
      }
      return found;
    },
    setItem: (resourceId: number, patch: Partial<ReviewItem>) => {
      items = items.map((candidate) =>
        candidate.resource_id === resourceId ? { ...candidate, ...patch } : candidate,
      );
    },
  };
}

function renderReview(
  harness: ReturnType<typeof createHarness>,
  props: { eventId?: number | null; batchId?: number | null; bootstrap?: BootstrapData | null } = {},
) {
  mockedApiCall.mockImplementation(
    harness.handler as (action: string, input?: Record<string, unknown>) => Promise<unknown>,
  );
  return render(
    <ReviewPage
      bootstrap={props.bootstrap === undefined ? bootstrap : props.bootstrap}
      eventId={props.eventId === undefined ? 7 : props.eventId}
      batchId={props.batchId}
    />,
  );
}

beforeEach(() => {
  mockedApiCall.mockReset();
});

afterEach(() => {
  cleanup();
});

describe('ReviewPage', () => {
  it('renders photo grid items with status chips, plain-language flags and duplicate group info', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });

    expect(await screen.findByText('Opening worship.jpg')).toBeInTheDocument();
    const firstCard = screen.getByTestId('review-item-101');
    expect(within(firstCard).getByText('Pending')).toBeInTheDocument();
    expect(within(firstCard).getAllByText(/possibly blurry/i).length).toBeGreaterThanOrEqual(1);
    expect(within(firstCard).getByText(/duplicate/i)).toBeInTheDocument();

    const secondCard = screen.getByTestId('review-item-102');
    expect(within(secondCard).getByText(/video too short/i)).toBeInTheDocument();
    expect(within(secondCard).getByText(/missing time/i)).toBeInTheDocument();

    const deferredCard = screen.getByTestId('review-item-103');
    expect(within(deferredCard).getByText('Deferred')).toBeInTheDocument();

    const keptCard = screen.getByTestId('review-item-104');
    expect(within(keptCard).getByText('Keep')).toBeInTheDocument();

    const progress = screen.getByTestId('review-progress');
    expect(progress).toHaveTextContent(/unreviewed/i);
    expect(progress).toHaveTextContent(/kept/i);
    expect(progress).toHaveTextContent(/rejected/i);
    expect(progress).toHaveTextContent(/deferred/i);
    expect(progress).toHaveTextContent(/flagged/i);

    expect(screen.getByRole('button', { name: 'All' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Unreviewed' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Deferred' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Duplicate groups' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Quality flags' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Video issues' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Missing time' })).toBeInTheDocument();
  });

  it('applies server-side filters and renders only matching items', async () => {
    const harness = createHarness();
    renderReview(harness, { eventId: 7 });
    await screen.findByText('Opening worship.jpg');

    const clickFilterAndExpect = async (label: string, expectedFilters: Record<string, unknown>) => {
      fireEvent.click(screen.getByRole('button', { name: label }));
      await waitFor(() => {
        expect(mockedApiCall).toHaveBeenCalledWith(
          'review.items.list',
          expect.objectContaining({ event_id: 7, filters: expectedFilters }),
        );
      });
    };

    await clickFilterAndExpect('Deferred', { deferred: true });
    await waitFor(() => {
      expect(screen.getByRole('button', { name: 'Deferred' })).toHaveAttribute('aria-pressed', 'true');
      expect(screen.getByTestId('review-item-103')).toBeInTheDocument();
      expect(screen.queryByTestId('review-item-101')).not.toBeInTheDocument();
    });

    await clickFilterAndExpect('Duplicate groups', { duplicate_only: true });
    await waitFor(() => {
      expect(screen.getByTestId('review-item-101')).toBeInTheDocument();
      expect(screen.queryByTestId('review-item-102')).not.toBeInTheDocument();
    });

    await clickFilterAndExpect('Quality flags', { quality_flags: true });
    await waitFor(() => {
      expect(screen.getByTestId('review-item-101')).toBeInTheDocument();
      expect(screen.queryByTestId('review-item-104')).not.toBeInTheDocument();
    });

    await clickFilterAndExpect('Video issues', { video_issues: true });
    await waitFor(() => {
      expect(screen.getByTestId('review-item-102')).toBeInTheDocument();
      expect(screen.queryByTestId('review-item-101')).not.toBeInTheDocument();
    });

    await clickFilterAndExpect('Missing time', { missing_time: true });
    await waitFor(() => {
      expect(screen.getByTestId('review-item-102')).toBeInTheDocument();
      expect(screen.queryByTestId('review-item-103')).not.toBeInTheDocument();
    });

    await clickFilterAndExpect('Unreviewed', { review_state: 'pending' });
    await waitFor(() => {
      expect(screen.getByTestId('review-item-101')).toBeInTheDocument();
      expect(screen.queryByTestId('review-item-104')).not.toBeInTheDocument();
    });

    await clickFilterAndExpect('All', {});
    await waitFor(() => {
      expect(screen.getByRole('button', { name: 'All' })).toHaveAttribute('aria-pressed', 'true');
      expect(screen.getByTestId('review-item-104')).toBeInTheDocument();
    });
  });

  it('opens a side-by-side compare overlay with peers, capture times, flags and read-only indicator', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Compare' }));
    const dialog = await screen.findByRole('dialog', { name: /compare/i });
    expect(dialog).toBeInTheDocument();
    expect(screen.getByTestId('compare-overlay')).toBeInTheDocument();

    const primary = within(dialog).getByTestId('compare-item-101');
    expect(within(primary).getByText('Opening worship.jpg')).toBeInTheDocument();
    expect(within(primary).getByText(/2026-12-17 09:00:00/)).toBeInTheDocument();
    expect(within(primary).getAllByText(/possibly blurry/i).length).toBeGreaterThanOrEqual(1);

    const peer = within(dialog).getByTestId('compare-item-201');
    expect(within(peer).getByText('Opening worship copy.jpg')).toBeInTheDocument();
    expect(within(peer).getByText(/2026-12-17 09:00:03/)).toBeInTheDocument();
    expect(within(peer).getByText(/Camera B/)).toBeInTheDocument();
    expect(within(peer).getByText(/low-resolution preview/i)).toBeInTheDocument();
    expect(within(peer).getByText(/read-only/i)).toBeInTheDocument();

    expect(within(dialog).queryByRole('button', { name: /keep|reject|defer|undo/i })).not.toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.decide', expect.anything());

    fireEvent.keyDown(window, { key: 'Escape' });
    await waitFor(() => {
      expect(screen.queryByRole('dialog', { name: /compare/i })).not.toBeInTheDocument();
    });
  });

  it('opens a larger asset preview for the selected item', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
    const dialog = await screen.findByRole('dialog', { name: /preview/i });
    expect(within(dialog).getByText('Opening worship.jpg')).toBeInTheDocument();
    expect(within(dialog).getByText(/IMG_0001\.jpg/)).toBeInTheDocument();
    expect(within(dialog).getByText(/Camera A/)).toBeInTheDocument();
    expect(within(dialog).queryByTestId('compare-item-201')).not.toBeInTheDocument();

    fireEvent.click(within(dialog).getByRole('button', { name: /close/i }));
    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
  });

  it('sends keep, reject with reason, defer toggle and undo with expected_updated_at', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
        resource_id: 101,
        decision: 'keep',
        expected_updated_at: BASE_UPDATED,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Keep')).toBeInTheDocument();
    });

    fireEvent.change(screen.getByLabelText(/reason/i), { target: { value: 'blurry' } });
    const beforeReject = harness.item(101).updated_at;
    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
        resource_id: 101,
        decision: 'reject',
        reason: 'blurry',
        expected_updated_at: beforeReject,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Reject')).toBeInTheDocument();
    });

    const beforeDefer = harness.item(101).updated_at;
    fireEvent.click(screen.getByRole('button', { name: 'Defer' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.defer', {
        resource_id: 101,
        deferred: true,
        expected_updated_at: beforeDefer,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Deferred')).toBeInTheDocument();
    });

    const beforeUndefer = harness.item(101).updated_at;
    fireEvent.click(screen.getByRole('button', { name: 'Defer' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.defer', {
        resource_id: 101,
        deferred: false,
        expected_updated_at: beforeUndefer,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).queryByText('Deferred')).not.toBeInTheDocument();
    });

    const beforeUndo = harness.item(101).updated_at;
    fireEvent.click(screen.getByRole('button', { name: 'Undo' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
        resource_id: 101,
        decision: 'pending',
        expected_updated_at: beforeUndo,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Pending')).toBeInTheDocument();
    });
  });

  it('applies keyboard decisions to the selected item with arrow navigation', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    fireEvent.keyDown(window, { key: 'k' });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Keep')).toBeInTheDocument();
    });
    expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
      resource_id: 101,
      decision: 'keep',
      expected_updated_at: BASE_UPDATED,
    });

    fireEvent.keyDown(window, { key: 'ArrowRight' });
    const beforeReject = harness.item(102).updated_at;
    fireEvent.keyDown(window, { key: 'r' });
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
        resource_id: 102,
        decision: 'reject',
        expected_updated_at: beforeReject,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-102')).getByText('Reject')).toBeInTheDocument();
    });

    const beforeDefer = harness.item(102).updated_at;
    fireEvent.keyDown(window, { key: 'd' });
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.defer', {
        resource_id: 102,
        deferred: true,
        expected_updated_at: beforeDefer,
      });
    });

    const beforeUndo = harness.item(102).updated_at;
    fireEvent.keyDown(window, { key: 'u' });
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
        resource_id: 102,
        decision: 'pending',
        expected_updated_at: beforeUndo,
      });
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-102')).getByText('Pending')).toBeInTheDocument();
    });
  });

  it('hides decision controls for read-only items and disables completion', async () => {
    const items = defaultItems().map((item) => ({ ...item, can_decide: false }));
    const harness = createHarness({ items });
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    expect(screen.queryByRole('button', { name: 'Keep' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Reject' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Defer' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Undo' })).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/reason/i)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Complete review' })).toBeDisabled();
    const uploadButton = screen.getByRole('button', { name: 'Upload card' });
    expect(uploadButton).toBeDisabled();
    fireEvent.click(uploadButton);
    expect(screen.queryByRole('dialog', { name: /upload card/i })).not.toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.decide', expect.anything());
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.defer', expect.anything());
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.batches.create', expect.anything());
  });

  it('shows an unavailable state when the user lacks the review capability', () => {
    const limited: BootstrapData = {
      ...bootstrap,
      capabilities: { ...bootstrap.capabilities, review: false },
    };
    const harness = createHarness();
    renderReview(harness, { bootstrap: limited });
    expect(screen.getByRole('heading', { name: /review unavailable/i })).toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalled();
  });

  it('keeps Complete review disabled while pending or deferred items exist, then completes once all are resolved', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    const completeButton = () => screen.getByRole('button', { name: 'Complete review' });
    expect(completeButton()).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Keep')).toBeInTheDocument();
    });
    expect(completeButton()).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Select Sermon wide.jpg' }));
    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-102')).getByText('Reject')).toBeInTheDocument();
    });
    expect(completeButton()).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Select Deferred photo.jpg' }));
    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-103')).getByText('Keep')).toBeInTheDocument();
    });
    // Keep preserves the deferred bookmark, so completion must still be blocked.
    expect(completeButton()).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Defer' }));
    await waitFor(() => {
      expect(completeButton()).toBeEnabled();
    });

    fireEvent.click(completeButton());
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.batches.complete', { batch_id: 55 });
    });
    expect(await screen.findByText(/review completed/i)).toBeInTheDocument();
    await waitFor(() => {
      expect(completeButton()).toBeDisabled();
      expect(harness.getBatches().find((batch) => batch.id === 55)?.status).toBe('reviewed');
    });
  });

  it('requires a selected batch before Complete review can be enabled', async () => {
    const resolvedItems = defaultItems().map((item) => ({
      ...item,
      review_state: item.resource_id === 102 ? ('reject' as const) : ('keep' as const),
      deferred: false,
    }));
    const harness = createHarness({ items: resolvedItems });
    renderReview(harness, { eventId: 7 });
    await screen.findByText('Opening worship.jpg');

    expect(screen.getByRole('button', { name: 'Complete review' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: /Camera A/i }));
    await waitFor(() => {
      expect(screen.getByRole('button', { name: 'Complete review' })).toBeEnabled();
    });
    expect(mockedApiCall).toHaveBeenCalledWith(
      'review.items.list',
      expect.objectContaining({ event_id: 7, batch_id: 55 }),
    );
  });

  it('shows batch upload/analyzing/ready statuses, analysis errors and opens the upload modal', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    const sidebar = screen.getByRole('complementary', { name: /batches/i });
    expect(within(sidebar).getByRole('button', { name: /all batches/i })).toBeInTheDocument();
    expect(within(sidebar).getByText('Camera A')).toBeInTheDocument();
    expect(within(sidebar).getByText('Camera B')).toBeInTheDocument();
    expect(within(sidebar).getByText('Camera C')).toBeInTheDocument();
    expect(within(sidebar).getByText(/analyzing/i)).toBeInTheDocument();
    expect(within(sidebar).getByText(/uploading/i)).toBeInTheDocument();
    expect(within(sidebar).getByText(/ready/i)).toBeInTheDocument();
    expect(within(sidebar).getByText(/in review/i)).toBeInTheDocument();

    expect(await screen.findByText(/preview unavailable for video/i)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Upload card' }));
    const dialog = await screen.findByRole('dialog', { name: /upload card/i });
    expect(within(dialog).getByLabelText(/card label/i)).toBeInTheDocument();

    const batchListCallsBefore = mockedApiCall.mock.calls.filter(
      (call) => call[0] === 'review.batches.list',
    ).length;
    fireEvent.click(within(dialog).getByRole('button', { name: /^close$/i }));
    await waitFor(() => {
      expect(screen.queryByRole('dialog', { name: /upload card/i })).not.toBeInTheDocument();
      const batchListCallsAfter = mockedApiCall.mock.calls.filter(
        (call) => call[0] === 'review.batches.list',
      ).length;
      expect(batchListCallsAfter).toBeGreaterThan(batchListCallsBefore);
    });
  });

  it('shows a conflict notice and refreshes items on a 409 decision conflict', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    const baseHandler = harness.handler;
    let conflictOnce = true;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.decide' && conflictOnce) {
        conflictOnce = false;
        harness.setItem(101, {
          review_state: 'reject',
          updated_at: '2026-12-17 10:30:00',
          decided_by: 9,
        });
        throw new ApiRequestError(
          'conflict',
          'Item has changed since it was loaded; refresh and try again',
          409,
        );
      }
      return baseHandler(action, input);
    });

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent(/conflict/i);
    expect(alert).toHaveTextContent(/refreshed/i);

    await waitFor(() => {
      expect(harness.listCalls.length).toBeGreaterThanOrEqual(2);
    });
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Reject')).toBeInTheDocument();
    });
    expect(harness.item(101).review_state).toBe('reject');
    expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
      resource_id: 101,
      decision: 'keep',
      expected_updated_at: BASE_UPDATED,
    });
  });

  it('shows save errors and rolls back optimistic decision state', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    const baseHandler = harness.handler;
    let failOnce = true;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.decide' && failOnce) {
        failOnce = false;
        throw new Error('Save failed');
      }
      return baseHandler(action, input);
    });

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/save failed/i);
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Pending')).toBeInTheDocument();
    });
    expect(harness.item(101).review_state).toBe('pending');
  });

  it('shows loading, empty and load-error states with retry', async () => {
    const harness = createHarness();
    let resolveList!: (value: ReviewListResponse) => void;
    const listPromise = new Promise<ReviewListResponse>((resolve) => {
      resolveList = resolve;
    });
    let deferFirstList = true;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.list' && deferFirstList) {
        deferFirstList = false;
        return listPromise;
      }
      return harness.handler(action, input);
    });

    const rendered = render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    expect(await screen.findByText(/loading review/i)).toBeInTheDocument();
    await act(async () => {
      resolveList(harness.makeListResponse({ batch_id: 55, filters: {} }));
      await listPromise;
    });
    expect(await screen.findByText('Opening worship.jpg')).toBeInTheDocument();
    rendered.unmount();

    cleanup();
    mockedApiCall.mockReset();
    const emptyHarness = createHarness({ items: [] });
    renderReview(emptyHarness, { batchId: 55 });
    expect(await screen.findByText(/no items/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'All' })).toBeInTheDocument();
    cleanup();

    mockedApiCall.mockReset();
    const errorHarness = createHarness();
    const errorBase = errorHarness.handler;
    let failListOnce = true;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.list' && failListOnce) {
        failListOnce = false;
        throw new Error('Server unavailable');
      }
      return errorBase(action, input);
    });
    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent(/server unavailable/i);
    fireEvent.click(within(alert).getByRole('button', { name: /try again/i }));
    expect(await screen.findByText('Opening worship.jpg')).toBeInTheDocument();
  });

  it('submits the optional reason for keep decisions when selected', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    fireEvent.change(screen.getByLabelText(/reason/i), { target: { value: 'technical' } });
    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.items.decide', {
        resource_id: 101,
        decision: 'keep',
        reason: 'technical',
        expected_updated_at: BASE_UPDATED,
      });
    });
  });

  it('keeps Complete review enabled on a resolved batch under empty filters', async () => {
    const resolved = defaultItems().map((item) => ({
      ...item,
      review_state: item.resource_id === 102 ? ('reject' as const) : ('keep' as const),
      deferred: false,
    }));
    const harness = createHarness({ items: resolved });
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    const completeButton = () => screen.getByRole('button', { name: 'Complete review' });
    expect(completeButton()).toBeEnabled();

    fireEvent.click(screen.getByRole('button', { name: 'Unreviewed' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'review.items.list',
        expect.objectContaining({ filters: { review_state: 'pending' } }),
      );
    });
    expect(await screen.findByText(/no items/i)).toBeInTheDocument();
    expect(completeButton()).toBeEnabled();

    fireEvent.click(screen.getByRole('button', { name: 'Deferred' }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'review.items.list',
        expect.objectContaining({ filters: { deferred: true } }),
      );
    });
    expect(await screen.findByText(/no items/i)).toBeInTheDocument();
    expect(completeButton()).toBeEnabled();

    fireEvent.click(completeButton());
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.batches.complete', { batch_id: 55 });
    });
  });

  it('silently refreshes during polling without unmounting the grid, selection, focus or video', async () => {
    const harness = createHarness();
    let itemListCalls = 0;
    let resolveRefresh: ((value: ReviewListResponse) => void) | null = null;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.list') {
        itemListCalls += 1;
        if (itemListCalls === 2) {
          return new Promise<ReviewListResponse>((resolve) => {
            resolveRefresh = resolve;
          });
        }
      }
      return harness.handler(action, input);
    });

    let intervalHandler: (() => void) | null = null;
    const setIntervalSpy = vi.spyOn(window, 'setInterval').mockImplementation(((handler: TimerHandler) => {
      if (typeof handler === 'function') {
        intervalHandler = handler as () => void;
      }
      return 4242;
    }) as unknown as typeof window.setInterval);
    const clearIntervalSpy = vi.spyOn(window, 'clearInterval').mockImplementation(() => undefined);

    let rendered: ReturnType<typeof render> | null = null;
    try {
      rendered = render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
      await screen.findByText('Opening worship.jpg');
      expect(intervalHandler).not.toBeNull();

      const selectButton = () => screen.getByRole('button', { name: 'Select Sermon wide.jpg' });
      fireEvent.click(selectButton());
      selectButton().focus();
      expect(selectButton()).toHaveAttribute('aria-pressed', 'true');
      const videoBefore = screen.getByLabelText('Video preview for Sermon wide.jpg');

      await act(async () => {
        intervalHandler?.();
        await Promise.resolve();
        await Promise.resolve();
      });
      await waitFor(() => expect(itemListCalls).toBeGreaterThanOrEqual(2));
      await waitFor(() => expect(screen.getByTestId('review-refreshing')).toBeInTheDocument());

      expect(screen.getByTestId('review-item-102')).toBeInTheDocument();
      expect(screen.queryByText(/loading review/i)).not.toBeInTheDocument();
      expect(screen.getByLabelText('Video preview for Sermon wide.jpg')).toBe(videoBefore);
      expect(selectButton()).toHaveAttribute('aria-pressed', 'true');
      expect(document.activeElement).toBe(selectButton());

      await act(async () => {
        resolveRefresh?.(harness.makeListResponse({ batch_id: 55, filters: {} }));
        await Promise.resolve();
        await Promise.resolve();
      });
      await waitFor(() => {
        expect(screen.queryByTestId('review-refreshing')).not.toBeInTheDocument();
      });
      expect(screen.getByLabelText('Video preview for Sermon wide.jpg')).toBe(videoBefore);
      expect(selectButton()).toHaveAttribute('aria-pressed', 'true');
      expect(document.activeElement).toBe(selectButton());

      rendered.unmount();
      rendered = null;
      expect(clearIntervalSpy).toHaveBeenCalled();
    } finally {
      rendered?.unmount();
      setIntervalSpy.mockRestore();
      clearIntervalSpy.mockRestore();
    }
  });

  it('ignores a stale save failure after the filter scope changes', async () => {
    const harness = createHarness();
    let rejectDecision: ((error: unknown) => void) | null = null;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.decide') {
        return new Promise<ReviewItem>((_resolve, reject) => {
          rejectDecision = reject;
        });
      }
      return harness.handler(action, input);
    });
    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    await waitFor(() => expect(rejectDecision).not.toBeNull());

    fireEvent.click(screen.getByRole('button', { name: 'Deferred' }));
    await waitFor(() => expect(screen.getByTestId('review-item-103')).toBeInTheDocument());
    await waitFor(() => {
      expect(screen.queryByText(/loading review/i)).not.toBeInTheDocument();
    });

    await act(async () => {
      rejectDecision?.(new Error('Stale save failed'));
      await Promise.resolve();
      await Promise.resolve();
    });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Keep' })).toBeEnabled());

    expect(screen.queryByTestId('review-notice')).not.toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(screen.getByTestId('review-item-103')).toBeInTheDocument();
    expect(screen.queryByTestId('review-item-101')).not.toBeInTheDocument();
    const progress = screen.getByTestId('review-progress');
    expect(progress).toHaveTextContent('Unreviewed 3');
    expect(progress).toHaveTextContent('Kept 1');
  });

  it('does not claim a refresh when a conflict reload fails and rolls back optimistic state', async () => {
    const harness = createHarness();
    const baseHandler = harness.handler;
    let listCalls = 0;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.decide') {
        harness.setItem(101, {
          review_state: 'reject',
          updated_at: '2026-12-17 10:30:00',
        });
        throw new ApiRequestError('conflict', 'Item has changed since it was loaded', 409);
      }
      if (action === 'review.items.list') {
        listCalls += 1;
        if (listCalls === 2) {
          throw new Error('Reload network down');
        }
      }
      return baseHandler(action, input);
    });
    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent(/conflict/i);
    expect(alert).toHaveTextContent(/could not refresh/i);
    expect(alert).not.toHaveTextContent(/list has been refreshed/i);
    await waitFor(() => {
      expect(within(screen.getByTestId('review-item-101')).getByText('Pending')).toBeInTheDocument();
    });
    const progress = screen.getByTestId('review-progress');
    expect(progress).toHaveTextContent('Unreviewed 3');
    expect(progress).toHaveTextContent('Kept 1');
    expect(listCalls).toBe(2);
  });

  it('surfaces event and batch detail load errors with retry and keeps correct partial batch counts', async () => {
    const harness = createHarness();
    const baseHandler = harness.handler;
    let failDetail = true;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (failDetail && (action === 'review.events.get' || action === 'review.batches.list')) {
        throw new Error('Detail service down');
      }
      if (action === 'review.items.list') {
        const response = (await baseHandler(action, input)) as ReviewListResponse;
        return {
          ...response,
          batch: response.batch ? { ...response.batch, item_count: undefined } : null,
        };
      }
      return baseHandler(action, input);
    });
    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    await screen.findByText('Opening worship.jpg');

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent(/could not load event details/i);
    expect(alert).toHaveTextContent(/could not load batches/i);
    const sidebar = screen.getByRole('complementary', { name: /batches/i });
    expect(within(sidebar).getByText('Camera A')).toBeInTheDocument();
    const cameraAButton = within(sidebar).getByRole('button', { name: /Camera A/i });
    expect(within(cameraAButton).getByText('4 items')).toBeInTheDocument();
    expect(within(sidebar).queryByText('0 items')).not.toBeInTheDocument();

    failDetail = false;
    fireEvent.click(within(alert).getByRole('button', { name: /retry/i }));
    await waitFor(() => {
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
      expect(
        within(screen.getByRole('complementary', { name: /batches/i })).getByText('Camera B'),
      ).toBeInTheDocument();
    });
  });

  it('merges partial batch results from items list with known batch counts', async () => {
    const harness = createHarness();
    const baseHandler = harness.handler;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.list') {
        const response = (await baseHandler(action, input)) as ReviewListResponse;
        return {
          ...response,
          batch: response.batch ? { ...response.batch, item_count: undefined } : null,
        };
      }
      return baseHandler(action, input);
    });
    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    await screen.findByText('Opening worship.jpg');

    const sidebar = await screen.findByRole('complementary', { name: /batches/i });
    await waitFor(() => {
      expect(within(sidebar).getByText('Camera A')).toBeInTheDocument();
      const cameraAButton = within(sidebar).getByRole('button', { name: /Camera A/i });
      expect(within(cameraAButton).getByText('4 items')).toBeInTheDocument();
      expect(within(cameraAButton).queryByText('0 items')).not.toBeInTheDocument();
    });
  });

  it('disables Upload card in locked batch or event contexts without calling upload mutations', async () => {
    const reviewedBatchHarness = createHarness({
      event: makeEvent({ status: 'reviewing' }),
      batches: [makeBatch({ id: 55, status: 'reviewed', item_count: 4 })],
    });
    renderReview(reviewedBatchHarness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');
    let uploadButton = screen.getByRole('button', { name: 'Upload card' });
    expect(uploadButton).toBeDisabled();
    fireEvent.click(uploadButton);
    expect(screen.queryByRole('dialog', { name: /upload card/i })).not.toBeInTheDocument();

    cleanup();
    mockedApiCall.mockReset();

    const closedEventHarness = createHarness({
      event: makeEvent({ status: 'finalized' }),
      batches: [makeBatch({ id: 55, status: 'in_review', item_count: 4 })],
    });
    renderReview(closedEventHarness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');
    uploadButton = screen.getByRole('button', { name: 'Upload card' });
    expect(uploadButton).toBeDisabled();
    fireEvent.click(uploadButton);
    expect(screen.queryByRole('dialog', { name: /upload card/i })).not.toBeInTheDocument();

    const mutationActions = mockedApiCall.mock.calls
      .map((call) => call[0])
      .filter((action) =>
        ['review.batches.create', 'review.batches.upload', 'review.batches.close'].includes(action),
      );
    expect(mutationActions).toHaveLength(0);
  });

  it('keeps Complete review disabled while items load and after an items load error', async () => {
    const harness = createHarness();
    let rejectFirstList: ((error: unknown) => void) | null = null;
    let firstList = true;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.list' && firstList) {
        firstList = false;
        return new Promise<ReviewListResponse>((_resolve, reject) => {
          rejectFirstList = reject;
        });
      }
      return harness.handler(action, input);
    });
    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);

    await screen.findByRole('button', { name: /Camera A/i });
    await waitFor(() => expect(rejectFirstList).not.toBeNull());
    const completeButton = () => screen.getByRole('button', { name: 'Complete review' });
    expect(completeButton()).toBeDisabled();

    await act(async () => {
      rejectFirstList?.(new Error('Items failed'));
      await Promise.resolve();
      await Promise.resolve();
    });
    expect(await screen.findByRole('alert')).toHaveTextContent(/items failed/i);
    await waitFor(() => expect(screen.queryByText(/loading review/i)).not.toBeInTheDocument());
    expect(completeButton()).toBeDisabled();
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.batches.complete', expect.anything());
  });

  it('enables Upload card on an open event with no batches or items', async () => {
    const harness = createHarness({
      event: makeEvent({
        status: 'collecting',
        batch_count: 0,
        item_count: 0,
        pending_count: 0,
        keep_count: 0,
        reject_count: 0,
      }),
      batches: [],
      items: [],
    });
    renderReview(harness, { eventId: 7 });
    expect(await screen.findByText(/no items/i)).toBeInTheDocument();

    const uploadButton = screen.getByRole('button', { name: 'Upload card' });
    await waitFor(() => expect(uploadButton).toBeEnabled());
    fireEvent.click(uploadButton);
    const dialog = await screen.findByRole('dialog', { name: /upload card/i });
    expect(within(dialog).getByLabelText(/event/i)).toHaveValue('7');
  });

  it('disables review shortcuts while compare overlay is open and restores them after Escape', async () => {
    const harness = createHarness();
    renderReview(harness, { batchId: 55 });
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Compare' }));
    const dialog = await screen.findByRole('dialog', { name: /compare/i });
    fireEvent.keyDown(window, { key: 'k' });
    fireEvent.keyDown(window, { key: 'r' });
    fireEvent.keyDown(window, { key: 'd' });
    fireEvent.keyDown(window, { key: 'u' });
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.decide', expect.anything());
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.defer', expect.anything());

    fireEvent.keyDown(window, { key: 'Escape' });
    await waitFor(() => {
      expect(screen.queryByRole('dialog', { name: /compare/i })).not.toBeInTheDocument();
    });
    expect(dialog).not.toBeInTheDocument();
    fireEvent.keyDown(window, { key: 'k' });
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'review.items.decide',
        expect.objectContaining({ resource_id: 101, decision: 'keep' }),
      );
    });
  });

  it('ignores a polling refresh that resolves after an optimistic decision', async () => {
    const harness = createHarness();
    let itemListCalls = 0;
    let resolveRefresh: ((value: ReviewListResponse) => void) | null = null;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.items.list') {
        itemListCalls += 1;
        if (itemListCalls === 2) {
          return new Promise<ReviewListResponse>((resolve) => {
            resolveRefresh = resolve;
          });
        }
      }
      return harness.handler(action, input);
    });
    let intervalHandler: (() => void) | null = null;
    const setIntervalSpy = vi.spyOn(window, 'setInterval').mockImplementation(((handler: TimerHandler) => {
      if (typeof handler === 'function') {
        intervalHandler = handler as () => void;
      }
      return 4243;
    }) as unknown as typeof window.setInterval);
    const clearIntervalSpy = vi.spyOn(window, 'clearInterval').mockImplementation(() => undefined);

    try {
      render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
      await screen.findByText('Opening worship.jpg');
      expect(intervalHandler).not.toBeNull();
      const staleRefresh = harness.makeListResponse({ batch_id: 55, filters: {} });

      await act(async () => {
        intervalHandler?.();
        await Promise.resolve();
        await Promise.resolve();
      });
      await waitFor(() => expect(itemListCalls).toBeGreaterThanOrEqual(2));
      await waitFor(() => expect(screen.getByTestId('review-refreshing')).toBeInTheDocument());

      fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
      await waitFor(() => {
        expect(mockedApiCall).toHaveBeenCalledWith(
          'review.items.decide',
          expect.objectContaining({ resource_id: 101, decision: 'keep' }),
        );
      });
      await waitFor(() => {
        expect(within(screen.getByTestId('review-item-101')).getByText('Keep')).toBeInTheDocument();
        expect(screen.getByTestId('review-progress')).toHaveTextContent('Kept 2');
      });

      await act(async () => {
        resolveRefresh?.(staleRefresh);
        await Promise.resolve();
        await Promise.resolve();
      });
      await waitFor(() => {
        expect(screen.queryByTestId('review-refreshing')).not.toBeInTheDocument();
      });
      expect(within(screen.getByTestId('review-item-101')).getByText('Keep')).toBeInTheDocument();
      const progress = screen.getByTestId('review-progress');
      expect(progress).toHaveTextContent('Kept 2');
      expect(progress).toHaveTextContent('Unreviewed 2');
    } finally {
      setIntervalSpy.mockRestore();
      clearIntervalSpy.mockRestore();
    }
  });

  it('reloads the current scope after a save succeeds for a previous scope', async () => {
    const harness = createHarness();
    let resolveDecision: (() => void) | null = null;
    const listPayloads: Record<string, unknown>[] = [];
    mockedApiCall.mockImplementation(async (action, input) => {
      const inputRecord = (input ?? {}) as Record<string, unknown>;
      if (action === 'review.items.decide') {
        return new Promise<ReviewItem>((resolve, reject) => {
          resolveDecision = () => {
            Promise.resolve(harness.handler(action, inputRecord)).then(
              (value) => resolve(value as ReviewItem),
              reject,
            );
          };
        });
      }
      if (action === 'review.items.list') {
        listPayloads.push(inputRecord);
      }
      return harness.handler(action, inputRecord);
    });

    render(<ReviewPage bootstrap={bootstrap} eventId={7} batchId={55} />);
    await screen.findByText('Opening worship.jpg');

    fireEvent.click(screen.getByRole('button', { name: 'Keep' }));
    await waitFor(() => expect(resolveDecision).not.toBeNull());

    fireEvent.click(screen.getByRole('button', { name: 'Unreviewed' }));
    await waitFor(() => {
      expect(
        listPayloads.some(
          (payload) =>
            (payload.filters as { review_state?: string } | undefined)?.review_state === 'pending',
        ),
      ).toBe(true);
    });
    await waitFor(() => {
      expect(screen.queryByText(/loading review/i)).not.toBeInTheDocument();
      expect(screen.getByTestId('review-item-101')).toBeInTheDocument();
    });
    const pendingCallsBeforeResolve = listPayloads.filter(
      (payload) =>
        (payload.filters as { review_state?: string } | undefined)?.review_state === 'pending',
    ).length;

    await act(async () => {
      resolveDecision?.();
      await Promise.resolve();
      await Promise.resolve();
    });

    await waitFor(() => {
      expect(screen.queryByTestId('review-item-101')).not.toBeInTheDocument();
      const pendingCalls = listPayloads.filter(
        (payload) =>
          (payload.filters as { review_state?: string } | undefined)?.review_state === 'pending',
      ).length;
      expect(pendingCalls).toBeGreaterThan(pendingCallsBeforeResolve);
    });
    expect(screen.getByTestId('review-item-102')).toBeInTheDocument();
    expect(screen.getByTestId('review-progress')).toHaveTextContent('Unreviewed 2');
  });
});

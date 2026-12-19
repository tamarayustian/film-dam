import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type {
  BatchSummary,
  BootstrapData,
  ReviewCounts,
  ReviewEvent,
  ReviewItem,
  ReviewListResult,
} from '../lib/types';
import ReviewPage from './ReviewPage';
import EventsPage from './EventsPage';
import EventFinalizationActions from '../components/EventFinalizationActions';

vi.mock('../lib/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../lib/api')>();
  return { ...actual, apiCall: vi.fn(), apiUpload: vi.fn() };
});

const mockedApiCall = vi.mocked(apiCall);

const leadBootstrap: BootstrapData = {
  user: { ref: 2, username: 'lead', fullname: 'Lead user' },
  csrf_token: 'csrf-token',
  base_url: 'http://localhost:8082',
  plugin_url: '/plugins/hmcc_workspace',
  capabilities: { library: true, review: true, people: false, actions: false, manage_events: true },
  field_ids: { person_field: 29, action_field: 5, view_title_field: 8, filename_field: 51 },
};

const reviewerBootstrap: BootstrapData = {
  ...leadBootstrap,
  user: { ref: 3, username: 'reviewer', fullname: 'Reviewer' },
  capabilities: { library: true, review: true, people: false, actions: false },
};

const viewerBootstrap: BootstrapData = {
  ...leadBootstrap,
  user: { ref: 4, username: 'viewer', fullname: 'Viewer' },
  capabilities: { library: true, review: false, people: false, actions: false },
};

function makeBatch(overrides: Partial<BatchSummary> = {}): BatchSummary {
  return {
    id: 55,
    event_id: 7,
    card_label: 'Camera A',
    reviewer_user_id: 3,
    clock_offset_seconds: 0,
    status: 'reviewed',
    upload_closed_at: '2026-12-17 10:00:00',
    reviewed_by: 3,
    reviewed_at: '2026-12-17 11:00:00',
    created_by: 3,
    created_at: '2026-12-17 09:00:00',
    updated_at: '2026-12-17 11:00:00',
    item_count: 3,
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
    cards_closed_at: '2026-12-17 12:00:00',
    finalized_by: null,
    finalized_at: null,
    reopen_count: 0,
    earliest_purge_after: null,
    created_by: 2,
    created_at: '2026-12-17 08:00:00',
    updated_at: '2026-12-17 12:00:00',
    batch_count: 1,
    item_count: 3,
    pending_count: 0,
    keep_count: 2,
    reject_count: 1,
    ...overrides,
  };
}

function makeItem(overrides: Partial<ReviewItem> = {}): ReviewItem {
  return {
    id: 11,
    resource_id: 101,
    event_id: 7,
    batch_id: 55,
    original_filename: 'B.JPG',
    captured_at: '2026-12-17 09:00:00',
    analysis_state: 'ready',
    analysis_error: null,
    flags: [],
    metrics: null,
    video: null,
    time: null,
    review_state: 'keep',
    deferred: 0,
    decided_by: 3,
    decided_at: '2026-12-17 11:00:00',
    decision_note: null,
    updated_at: '2026-12-17 11:00:00',
    card_label: 'Camera A',
    can_decide: false,
    title: 'B.JPG',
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

function defaultItems(): ReviewItem[] {
  return [
    makeItem({ id: 11, resource_id: 101, original_filename: 'B.JPG' }),
    makeItem({ id: 12, resource_id: 100, original_filename: 'A.jpg', title: 'A.jpg' }),
    makeItem({
      id: 13,
      resource_id: 102,
      original_filename: 'C.jpg',
      captured_at: '2026-12-17 09:01:00',
      review_state: 'reject',
      title: 'C.jpg',
    }),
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
    const deferred = item.deferred === true || item.deferred === 1 || String(item.deferred) === '1';
    if (deferred) counts.deferred += 1;
    if (item.review_state === 'pending' || deferred) counts.blocking += 1;
    if ((item.review_state === 'keep' || item.review_state === 'reject') && !deferred) counts.resolved += 1;
    if (!item.captured_at || item.flags.includes('missing_time')) counts.missing_time += 1;
    if (item.analysis_state === 'pending') counts.analysis_pending += 1;
    else if (item.analysis_state === 'ready') counts.analysis_ready += 1;
    else if (item.analysis_state === 'failed') counts.analysis_failed += 1;
  }
  return counts;
}

interface HarnessOptions {
  event?: Partial<ReviewEvent>;
  batches?: BatchSummary[];
  items?: ReviewItem[];
  failFinalize?: Error;
}

function createHarness(options: HarnessOptions = {}) {
  let event: ReviewEvent = makeEvent(options.event);
  let batches: BatchSummary[] = options.batches ?? [makeBatch()];
  let items: ReviewItem[] = options.items ?? defaultItems();

  function buildList(input: Record<string, unknown>): ReviewListResult {
    const scoped = Array.isArray(input.batch_id)
      ? items
      : typeof input.batch_id === 'number'
        ? items.filter((item) => item.batch_id === input.batch_id)
        : items;
    const counts = computeCounts(scoped);
    return {
      event_id: event.id,
      event_status: event.status,
      event,
      batch_id: typeof input.batch_id === 'number' ? input.batch_id : null,
      batch:
        typeof input.batch_id === 'number'
          ? batches.find((batch) => batch.id === input.batch_id) ?? null
          : null,
      items: scoped.map((item) => ({ ...item })),
      counts,
      progress: {
        total: counts.total,
        resolved: counts.resolved,
        remaining: Math.max(0, counts.total - counts.resolved),
        percent: counts.total > 0 ? Math.floor((counts.resolved / counts.total) * 100) : 0,
      },
      filtered_total: scoped.length,
    };
  }

  const handler = async (action: string, input: Record<string, unknown> = {}): Promise<unknown> => {
    switch (action) {
      case 'review.events.list':
        return [{ ...event }];
      case 'review.events.get':
        return { ...event, batches: batches.map((batch) => ({ ...batch })) };
      case 'review.batches.list':
        return batches.map((batch) => ({ ...batch }));
      case 'review.items.list':
        return buildList(input);
      case 'review.events.finalize': {
        if (options.failFinalize) {
          throw options.failFinalize;
        }
        event = {
          ...event,
          status: 'finalized',
          final_collection_id: 555,
          finalized_by: 2,
          finalized_at: '2026-12-17 13:00:00',
        };
        const kept = items.filter((item) => item.review_state === 'keep');
        return {
          event: { ...event },
          event_id: event.id,
          status: 'finalized',
          final_collection_id: 555,
          final_collection_name: '20261217_Sunday Celebration',
          kept_count: kept.length,
          rejected_count: items.filter((item) => item.review_state === 'reject').length,
          kept: kept.map((item, index) => ({
            item_id: item.id,
            resource_id: item.resource_id,
            final_sequence: index + 1,
            final_filename: `20261217_SundayCelebration_${index + 1}.jpg`,
          })),
          rejected: [],
        };
      }
      case 'review.events.reopen': {
        event = { ...event, status: 'reopened', reopen_count: (event.reopen_count ?? 0) + 1 };
        return {
          event: { ...event },
          event_id: event.id,
          status: 'reopened',
          reopen_count: event.reopen_count,
        };
      }
      case 'review.events.close_cards': {
        event = {
          ...event,
          status: event.status === 'collecting' ? 'reviewing' : event.status,
          cards_closed_at: '2026-12-17 12:00:00',
        };
        return { ...event, batches: batches.map((batch) => ({ ...batch })) };
      }
      case 'review.events.cancel': {
        event = { ...event, status: 'cancelled' };
        return { ...event, batches: batches.map((batch) => ({ ...batch })) };
      }
      default:
        throw new Error(`unexpected action ${action}`);
    }
  };

  return {
    handler,
    getEvent: () => event,
    setEvent: (patch: Partial<ReviewEvent>) => {
      event = { ...event, ...patch };
    },
    setItems: (next: ReviewItem[]) => {
      items = next;
    },
  };
}

function renderReview(harness: ReturnType<typeof createHarness>, bootstrap: BootstrapData) {
  mockedApiCall.mockImplementation(
    harness.handler as (action: string, input?: Record<string, unknown>) => Promise<unknown>,
  );
  return render(<ReviewPage bootstrap={bootstrap} eventId={7} />);
}

beforeEach(() => {
  mockedApiCall.mockReset();
});

afterEach(() => {
  cleanup();
});

describe('Event finalization and reopen UI', () => {
  it('shows finalize/reopen controls only for lead capability', async () => {
    const leadHarness = createHarness({ event: { cards_closed_at: null } });
    renderReview(leadHarness, leadBootstrap);
    expect(await screen.findByRole('button', { name: /^finalize event$/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^close cards$/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^cancel event$/i })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /reopen event/i })).not.toBeInTheDocument();

    cleanup();
    const reviewerHarness = createHarness();
    renderReview(reviewerHarness, reviewerBootstrap);
    expect((await screen.findAllByText('B.JPG')).length).toBeGreaterThan(0);
    expect(screen.queryByRole('button', { name: /finalize event/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /close cards/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /cancel event/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /reopen event/i })).not.toBeInTheDocument();

    cleanup();
    const viewerHarness = createHarness();
    renderReview(viewerHarness, viewerBootstrap);
    expect(await screen.findByText(/review unavailable/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /finalize event/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /close cards/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /cancel event/i })).not.toBeInTheDocument();
  });

  it('closes cards after confirmation and unlocks finalization', async () => {
    const harness = createHarness({
      event: { status: 'collecting', cards_closed_at: null },
    });
    renderReview(harness, leadBootstrap);
    fireEvent.click(await screen.findByRole('button', { name: /^close cards$/i }));

    const dialog = await screen.findByRole('dialog', { name: /close cards/i });
    expect(within(dialog).getByText(/no more cards can be uploaded/i)).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm close cards/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.events.close_cards', { event_id: 7 });
    });
    expect((await screen.findAllByText(/cards are closed/i)).length).toBeGreaterThanOrEqual(1);
    expect(screen.queryByRole('button', { name: /^close cards$/i })).not.toBeInTheDocument();

    fireEvent.click(await screen.findByRole('button', { name: /^finalize event$/i }));
    const finalizeDialog = await screen.findByRole('dialog', { name: /finalize event/i });
    await waitFor(() => {
      expect(
        within(finalizeDialog).getByRole('button', { name: /confirm finalize/i }),
      ).not.toBeDisabled();
    });
    expect(within(finalizeDialog).queryByText(/cards are not closed yet/i)).not.toBeInTheDocument();
  });

  it('cancels an event after an irreversible warning confirmation', async () => {
    const harness = createHarness({ event: { status: 'collecting', cards_closed_at: null } });
    renderReview(harness, leadBootstrap);
    fireEvent.click(await screen.findByRole('button', { name: /^cancel event$/i }));

    const dialog = await screen.findByRole('dialog', { name: /cancel event/i });
    expect(within(dialog).getByText(/irreversible|cannot be undone/i)).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm cancel event/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.events.cancel', { event_id: 7 });
    });
    expect(await screen.findByText(/event cancelled/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^finalize event$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^close cards$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^cancel event$/i })).not.toBeInTheDocument();
  });

  it('closes finalize with Escape, traps focus and disables review keyboard shortcuts while open', async () => {
    const items = defaultItems().map((item) => ({ ...item, can_decide: true }));
    const harness = createHarness({ items });
    renderReview(harness, leadBootstrap);
    const finalizeButton = await screen.findByRole('button', { name: /^finalize event$/i });
    finalizeButton.focus();
    fireEvent.click(finalizeButton);

    const dialog = await screen.findByRole('dialog', { name: /finalize event/i });
    await waitFor(() => {
      expect(dialog.contains(document.activeElement)).toBe(true);
    });
    const dialogButtons = within(dialog).getAllByRole('button');
    const firstButton = dialogButtons[0];
    const lastButton = dialogButtons[dialogButtons.length - 1];
    lastButton.focus();
    fireEvent.keyDown(window, { key: 'Tab' });
    expect(document.activeElement).toBe(firstButton);

    fireEvent.keyDown(window, { key: 'k' });
    fireEvent.keyDown(window, { key: 'r' });
    fireEvent.keyDown(window, { key: 'd' });
    fireEvent.keyDown(window, { key: 'u' });
    expect(screen.getByRole('dialog', { name: /finalize event/i })).toBeInTheDocument();
    fireEvent.keyDown(window, { key: 'Escape' });
    await waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.decide', expect.anything());
    expect(mockedApiCall).not.toHaveBeenCalledWith('review.items.defer', expect.anything());
    expect(document.activeElement).toBe(finalizeButton);
  });

  it('shows precise blockers and disables finalization when preconditions fail', async () => {
    const blockedItems = [
      makeItem({
        id: 21,
        resource_id: 301,
        original_filename: 'missing-time.jpg',
        captured_at: null,
        analysis_state: 'pending',
        flags: ['missing_time'],
        review_state: 'keep',
      }),
      makeItem({
        id: 22,
        resource_id: 302,
        original_filename: 'deferred.jpg',
        captured_at: '2026-12-17 09:00:00',
        analysis_state: 'ready',
        review_state: 'pending',
        deferred: 1,
      }),
      makeItem({
        id: 23,
        resource_id: 303,
        original_filename: 'pending.jpg',
        captured_at: '2026-12-17 09:00:00',
        analysis_state: 'ready',
        review_state: 'pending',
        deferred: 0,
      }),
    ];
    const harness = createHarness({
      event: { cards_closed_at: null },
      batches: [makeBatch({ status: 'in_review' })],
      items: blockedItems,
    });
    renderReview(harness, leadBootstrap);
    fireEvent.click(await screen.findByRole('button', { name: /^finalize event$/i }));

    const dialog = await screen.findByRole('dialog', { name: /finalize event/i });
    expect(within(dialog).getByText(/cards.*not closed|close cards/i)).toBeInTheDocument();
    expect(within(dialog).getByText(/batch.*not reviewed|review.*batch/i)).toBeInTheDocument();
    expect(within(dialog).getByText(/pending review/i)).toBeInTheDocument();
    expect(within(dialog).getAllByText(/deferred/i).length).toBeGreaterThan(0);
    expect(within(dialog).getAllByText(/analysis.*not ready|analysis-ready/i).length).toBeGreaterThan(0);
    expect(within(dialog).getAllByText(/missing.*timestamp|missing.*capture/i).length).toBeGreaterThan(0);
    expect(within(dialog).getByText('Unresolved: 2')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: /confirm finalize/i })).toBeDisabled();
  });

  it('blocks finalization when no items are kept', async () => {
    const allRejected = defaultItems().map((item) => ({
      ...item,
      review_state: 'reject' as const,
    }));
    const harness = createHarness({ items: allRejected });
    renderReview(harness, leadBootstrap);
    fireEvent.click(await screen.findByRole('button', { name: /^finalize event$/i }));
    const dialog = await screen.findByRole('dialog', { name: /finalize event/i });
    expect(within(dialog).getByText(/at least one item must be kept/i)).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: /confirm finalize/i })).toBeDisabled();
  });

  it('shows summary counts, deterministic naming preview, calls finalize and shows the result', async () => {
    const harness = createHarness();
    renderReview(harness, leadBootstrap);
    fireEvent.click(await screen.findByRole('button', { name: /^finalize event$/i }));

    const dialog = await screen.findByRole('dialog', { name: /finalize event/i });
    await waitFor(() => {
      expect(within(dialog).getByText(/2 kept|kept.*2/i)).toBeInTheDocument();
    });
    expect(within(dialog).getByText(/1 rejected|rejected.*1/i)).toBeInTheDocument();
    // Tie-break original_filename A.jpg before B.JPG; lowercase extension.
    const first = within(dialog).getByText('20261217_SundayCelebration_1.jpg');
    const second = within(dialog).getByText('20261217_SundayCelebration_2.jpg');
    expect(first.compareDocumentPosition(second) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(within(dialog).getByText(/filenames.*may change|may change/i)).toBeInTheDocument();

    const confirm = within(dialog).getByRole('button', { name: /confirm finalize/i });
    expect(confirm).not.toBeDisabled();
    fireEvent.click(confirm);

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.events.finalize', expect.objectContaining({ event_id: 7 }));
    });
    expect(await screen.findByText(/20261217_Sunday Celebration/)).toBeInTheDocument();
    expect(screen.getByText(/555|final collection #555/i)).toBeInTheDocument();
    expect(screen.getByText('20261217_SundayCelebration_1.jpg')).toBeInTheDocument();
    const listCalls = mockedApiCall.mock.calls.filter((call) => call[0] === 'review.events.list');
    await waitFor(() => {
      expect(listCalls.length).toBeGreaterThanOrEqual(2);
    });
    expect(screen.getByRole('button', { name: /reopen event/i })).toBeInTheDocument();
  });

  it('reopens a finalized event before deadline after warning about changed filenames', async () => {
    const futureMs = Date.UTC(2099, 0, 15, 5, 0, 0); // 13:00 in Asia/Hong_Kong
    const harness = createHarness({
      event: {
        status: 'finalized',
        final_collection_id: 555,
        finalized_by: 2,
        finalized_at: '2026-12-17 13:00:00',
        timezone: 'Asia/Hong_Kong',
        quarantine_deadline: '2099-01-15 13:00:00',
        quarantine_deadline_ts: Math.floor(futureMs / 1000),
      },
    });
    renderReview(harness, leadBootstrap);
    const reopenButton = await screen.findByRole('button', { name: /^reopen event$/i });
    expect(reopenButton).not.toBeDisabled();
    fireEvent.click(reopenButton);

    const dialog = await screen.findByRole('dialog', { name: /reopen event/i });
    expect(within(dialog).getByText(/filenames may change|exported.*change/i)).toBeInTheDocument();
    expect(within(dialog).getByText(/quarantine purge deadline/i)).toHaveTextContent(/15 Jan 2099/);
    expect(within(dialog).getByText(/quarantine purge deadline/i)).toHaveTextContent(/13:00/);
    expect(within(dialog).getByText(/quarantine purge deadline/i)).toHaveTextContent(
      /Asia\/Hong_Kong/,
    );
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm reopen/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.events.reopen', expect.objectContaining({ event_id: 7 }));
    });
    expect(await screen.findByRole('button', { name: /^finalize event$/i })).toBeInTheDocument();
    expect(screen.getAllByText(/reopened/i).length).toBeGreaterThan(0);
  });

  it('disables reopen after the quarantine purge deadline and hides controls from non-leads on EventsPage', async () => {
    const pastMs = Date.UTC(2000, 0, 1, 0, 0, 0);
    const harness = createHarness({
      event: {
        status: 'finalized',
        final_collection_id: 555,
        timezone: 'Asia/Hong_Kong',
        quarantine_deadline: '2000-01-01 00:00:00',
        quarantine_deadline_ts: Math.floor(pastMs / 1000),
      },
    });
    renderReview(harness, leadBootstrap);
    const reopenButton = await screen.findByRole('button', { name: /^reopen event$/i });
    expect(reopenButton).toBeDisabled();
    expect(screen.getByText(/deadline.*passed|no longer.*reopen/i)).toBeInTheDocument();

    cleanup();
    const futureMs = Date.UTC(2099, 0, 15, 5, 0, 0);
    const eventsHarness = createHarness({
      event: {
        status: 'finalized',
        final_collection_id: 555,
        timezone: 'Asia/Hong_Kong',
        earliest_purge_after: '2099-01-15 13:00:00',
        earliest_purge_after_ts: Math.floor(futureMs / 1000),
      },
    });
    mockedApiCall.mockImplementation(
      eventsHarness.handler as (action: string, input?: Record<string, unknown>) => Promise<unknown>,
    );
    render(<EventsPage bootstrap={leadBootstrap} />);
    expect(await screen.findByRole('button', { name: /^reopen event$/i })).toBeInTheDocument();

    cleanup();
    mockedApiCall.mockImplementation(
      eventsHarness.handler as (action: string, input?: Record<string, unknown>) => Promise<unknown>,
    );
    render(<EventsPage bootstrap={reviewerBootstrap} />);
    await screen.findByText('Sunday Celebration');
    expect(screen.queryByRole('button', { name: /reopen event|finalize event/i })).not.toBeInTheDocument();
  });

  it('clears dialog and result state when the selected event changes', async () => {
    const eventA = makeEvent({ id: 7, display_name: 'Sunday Celebration' });
    const eventB = makeEvent({ id: 8, display_name: 'Christmas Service', event_date: '2026-12-24' });
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.events.get') {
        return { ...eventA, batches: [makeBatch()] };
      }
      if (action === 'review.items.list') {
        const items = defaultItems();
        return {
          event_id: 7,
          event_status: 'reviewing',
          event: eventA,
          batch_id: null,
          batch: null,
          items,
          counts: computeCounts(items),
          progress: { total: 3, resolved: 3, remaining: 0, percent: 100 },
          filtered_total: 3,
        };
      }
      if (action === 'review.events.finalize') {
        return {
          event: { ...eventA, status: 'finalized', final_collection_id: 555 },
          event_id: 7,
          status: 'finalized',
          final_collection_id: 555,
          final_collection_name: 'A Final Collection',
          kept_count: 2,
          rejected_count: 1,
          kept: [{ final_filename: 'a-final.jpg' }],
        };
      }
      throw new Error(`unexpected action ${action}`);
    });

    const { rerender } = render(
      <EventFinalizationActions event={eventA} bootstrap={leadBootstrap} />,
    );
    fireEvent.click(await screen.findByRole('button', { name: /^finalize event$/i }));
    const dialog = await screen.findByRole('dialog', { name: /finalize event/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm finalize/i }));
    expect(await screen.findByText(/a-final\.jpg/i)).toBeInTheDocument();

    rerender(<EventFinalizationActions event={eventB} bootstrap={leadBootstrap} />);
    await waitFor(() => {
      expect(screen.queryByText(/a-final\.jpg/i)).not.toBeInTheDocument();
      expect(screen.queryByText(/final collection #555/i)).not.toBeInTheDocument();
    });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('ignores stale finalize detail responses from a previously selected event', async () => {
    const eventA = makeEvent({ id: 7, display_name: 'Sunday Celebration' });
    const eventB = makeEvent({ id: 8, display_name: 'Christmas Service', event_date: '2026-12-24' });
    let resolveDetailA!: (value: unknown) => void;
    const detailA = new Promise((resolve) => {
      resolveDetailA = resolve;
    });
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.events.get') {
        if ((input as { event_id?: number }).event_id === 7) {
          return detailA;
        }
        return { ...eventB, batches: [makeBatch({ event_id: 8, card_label: 'Event B Batch' })] };
      }
      if (action === 'review.items.list') {
        const items = defaultItems();
        return {
          event_id: (input as { event_id?: number }).event_id ?? 7,
          event_status: 'reviewing',
          event: (input as { event_id?: number }).event_id === 8 ? eventB : eventA,
          batch_id: null,
          batch: null,
          items,
          counts: computeCounts(items),
          progress: { total: 3, resolved: 3, remaining: 0, percent: 100 },
          filtered_total: 3,
        };
      }
      throw new Error(`unexpected action ${action}`);
    });

    const { rerender } = render(
      <EventFinalizationActions event={eventA} bootstrap={leadBootstrap} />,
    );
    fireEvent.click(await screen.findByRole('button', { name: /^finalize event$/i }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.events.get', { event_id: 7 });
    });

    rerender(<EventFinalizationActions event={eventB} bootstrap={leadBootstrap} />);
    expect(await screen.findByRole('button', { name: /^finalize event$/i })).toBeInTheDocument();
    resolveDetailA({ ...eventA, batches: [makeBatch()] });
    await Promise.resolve();
    await Promise.resolve();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /^finalize event$/i }));
    const dialog = await screen.findByRole('dialog', { name: /finalize event/i });
    expect(within(dialog).getByText(/2026-12-24/)).toBeInTheDocument();
    expect(within(dialog).queryByText(/2026-12-17/)).not.toBeInTheDocument();
  });
});

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type {
  ActionBackfillResult,
  ActionPendingResult,
  ActionSuggestion,
  BootstrapData,
} from '../lib/types';
import ActionsPage from './ActionsPage';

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
  capabilities: { library: true, review: true, people: true, actions: true },
  field_ids: { person_field: 29, action_field: 5, view_title_field: 8, filename_field: 51 },
};

function makeSuggestion(overrides: Partial<ActionSuggestion> = {}): ActionSuggestion {
  return {
    id: 1,
    suggestion_id: 1,
    resource_id: 101,
    label: 'smiling',
    status: 'pending',
    confidence: 0.872,
    provider: 'ollama',
    model: 'llava-test',
    prompt_version: 'v2',
    frame_time_seconds: null,
    evidence_note: 'A clear smile during worship.',
    analysis_run: 'run-1',
    reviewed_by: null,
    reviewed_at: null,
    created_at: '2026-12-19 10:00:00',
    title: 'Sunday photo',
    media_type: 'image',
    preview_url: '/preview/101.jpg',
    thumb_url: '/thumb/101.jpg',
    native_url: 'http://localhost:8082/pages/view.php?ref=101',
    event_id: 7,
    event_name: 'Sunday Celebration',
    ...overrides,
  };
}

function makePendingResult(
  items: ActionSuggestion[],
  total = items.length,
  page = 1,
  perPage = 20,
): ActionPendingResult {
  return { items, total, page, per_page: perPage };
}

function backfillResult(overrides: Partial<ActionBackfillResult> = {}): ActionBackfillResult {
  return {
    created: 2,
    requeued: 1,
    existing: 0,
    skipped: 3,
    limited: true,
    remaining: 4,
    limit: 50,
    requested_limit: 50,
    resources: [101, 102],
    skip_reasons: { 103: 'item_rejected' },
    audit_id: 9,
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

describe('ActionsPage', () => {
  it('renders the pending queue with previews, metadata and video evidence frame time', async () => {
    const photo = makeSuggestion();
    const video = makeSuggestion({
      id: 2,
      suggestion_id: 2,
      resource_id: 102,
      label: 'talking',
      confidence: 0.75,
      media_type: 'video',
      title: 'Sunday clip',
      preview_url: '/preview/102.mp4',
      thumb_url: '/thumb/102.jpg',
      frame_time_seconds: 2.5,
      evidence_note: 'Two people talking at the front.',
      model: 'llava-video',
      prompt_version: 'v3',
      native_url: 'http://localhost:8082/pages/view.php?ref=102',
      event_name: 'Sunday Celebration',
    });
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([photo, video]);
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);

    expect(await screen.findByRole('heading', { name: 'Action Review' })).toBeInTheDocument();

    const photoCard = screen.getByTestId('action-suggestion-1');
    expect(within(photoCard).getByText('Smiling')).toBeInTheDocument();
    expect(within(photoCard).getByText('87%')).toBeInTheDocument();
    expect(within(photoCard).getByText(/a clear smile during worship/i)).toBeInTheDocument();
    expect(within(photoCard).getByText(/llava-test/i)).toBeInTheDocument();
    expect(within(photoCard).getByText(/prompt v2/i)).toBeInTheDocument();
    expect(within(photoCard).getByAltText(/sunday photo/i)).toHaveAttribute('src', '/thumb/101.jpg');
    expect(within(photoCard).getByRole('link', { name: /open asset/i })).toHaveAttribute(
      'href',
      'http://localhost:8082/pages/view.php?ref=101',
    );
    expect(within(photoCard).getByRole('button', { name: /approve/i })).toBeInTheDocument();
    expect(within(photoCard).getByRole('button', { name: /reject/i })).toBeInTheDocument();

    const videoCard = screen.getByTestId('action-suggestion-2');
    expect(within(videoCard).getByText('Talking')).toBeInTheDocument();
    expect(within(videoCard).getByText('75%')).toBeInTheDocument();
    expect(within(videoCard).getByText(/video frame at 2\.50s/i)).toBeInTheDocument();
    expect(within(videoCard).getByText(/two people talking/i)).toBeInTheDocument();
    expect(within(videoCard).getByText(/llava-video/i)).toBeInTheDocument();
    expect(within(videoCard).getByText(/prompt v3/i)).toBeInTheDocument();
    const player = within(videoCard).getByLabelText(/preview of sunday clip/i);
    expect(player.tagName).toBe('VIDEO');
    expect(player).toHaveAttribute('src', '/preview/102.mp4');
    expect(within(videoCard).getByRole('button', { name: /approve/i })).toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('actions.decide', expect.anything());
  });

  it('sends event, confidence and label filters to actions.pending', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([makeSuggestion()]);
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    await screen.findByTestId('action-suggestion-1');

    fireEvent.change(screen.getByLabelText(/^event$/i), { target: { value: '7' } });
    fireEvent.change(screen.getByLabelText(/min confidence/i), { target: { value: '0.8' } });
    fireEvent.change(screen.getByLabelText(/^label$/i), { target: { value: 'praying' } });

    await waitFor(() => {
      const calls = mockedApiCall.mock.calls.filter((call) => call[0] === 'actions.pending');
      const last = calls[calls.length - 1];
      expect(last?.[1]).toEqual(
        expect.objectContaining({
          page: 1,
          filters: expect.objectContaining({
            event_id: 7,
            min_confidence: 0.8,
            label: 'praying',
          }),
        }),
      );
    });
  });

  it('approves optimistically, refreshes, supports reset pending undo and rolls back on error', async () => {
    let pendingCalls = 0;
    const approveDeferred = deferred<{ status: string }>();
    const resetDeferred = deferred<{ status: string }>();
    const rejectDeferred = deferred<{ status: string }>();
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'actions.pending') {
        pendingCalls += 1;
        return makePendingResult([makeSuggestion()]);
      }
      if (action === 'actions.decide') {
        const decision = (input as { decision?: string }).decision;
        if (decision === 'approved') {
          return approveDeferred.promise;
        }
        if (decision === 'pending') {
          return resetDeferred.promise;
        }
        if (decision === 'rejected') {
          return rejectDeferred.promise;
        }
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    const card = await screen.findByTestId('action-suggestion-1');
    expect(within(card).getByText('Pending')).toBeInTheDocument();

    fireEvent.click(within(card).getByRole('button', { name: /approve/i }));
    expect(mockedApiCall).toHaveBeenCalledWith('actions.decide', {
      suggestion_id: 1,
      decision: 'approved',
    });
    expect(within(card).getByText('Approved')).toBeInTheDocument();
    expect(within(card).getByRole('button', { name: /approve/i })).toBeDisabled();

    approveDeferred.resolve({ status: 'approved' });
    await waitFor(() => {
      expect(pendingCalls).toBeGreaterThanOrEqual(2);
    });
    expect(await screen.findByRole('button', { name: /reset pending/i })).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /reset pending/i }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('actions.decide', {
        suggestion_id: 1,
        decision: 'pending',
      });
    });
    resetDeferred.resolve({ status: 'pending' });
    await waitFor(() => {
      expect(pendingCalls).toBeGreaterThanOrEqual(3);
    });

    cleanup();
    mockedApiCall.mockReset();
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([makeSuggestion()]);
      }
      if (action === 'actions.decide') {
        return rejectDeferred.promise;
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    const rollbackCard = await screen.findByTestId('action-suggestion-1');
    fireEvent.click(within(rollbackCard).getByRole('button', { name: /reject/i }));
    expect(within(rollbackCard).getByText('Rejected')).toBeInTheDocument();

    rejectDeferred.reject(new Error('Permission denied'));
    expect(await screen.findByRole('alert')).toHaveTextContent(/permission denied/i);
    await waitFor(() => {
      expect(within(rollbackCard).getByText('Pending')).toBeInTheDocument();
    });
    expect(within(rollbackCard).getByRole('button', { name: /reject/i })).toBeEnabled();
    expect(within(rollbackCard).getByRole('button', { name: /approve/i })).toBeEnabled();
  });

  it('shows an unavailable state with no API calls or controls for non-reviewers', async () => {
    render(
      <ActionsPage
        bootstrap={{
          ...bootstrap,
          capabilities: { ...bootstrap.capabilities, actions: false },
        }}
      />,
    );

    expect(
      screen.getByText(/action review is not available for your account/i),
    ).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /approve/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /reject/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /run backfill/i })).not.toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalled();
  });

  it('shows loading, error with retry and empty states', async () => {
    const loading = deferred<ActionPendingResult>();
    mockedApiCall.mockImplementationOnce(() => loading.promise);
    render(<ActionsPage bootstrap={bootstrap} />);
    expect(screen.getByText(/loading pending action suggestions/i)).toBeInTheDocument();
    loading.resolve(makePendingResult([], 0));
    expect(await screen.findByText(/no pending suggestions/i)).toBeInTheDocument();
    cleanup();

    mockedApiCall.mockReset();
    mockedApiCall.mockRejectedValueOnce(new Error('Service unavailable'));
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([makeSuggestion({ title: 'Recovered photo' })]);
      }
      throw new Error(`unexpected action ${action}`);
    });
    render(<ActionsPage bootstrap={bootstrap} />);
    expect(await screen.findByRole('alert')).toHaveTextContent(/service unavailable/i);
    fireEvent.click(screen.getByRole('button', { name: /try again/i }));
    expect(await screen.findByText('Recovered photo')).toBeInTheDocument();
  });

  it('requires explicit selection confirmation for bulk decisions', async () => {
    const first = makeSuggestion({ id: 1, suggestion_id: 1, label: 'smiling', resource_id: 101 });
    const second = makeSuggestion({
      id: 2,
      suggestion_id: 2,
      label: 'praying',
      resource_id: 102,
      title: 'Prayer photo',
      confidence: 0.6,
    });
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'actions.pending') {
        return makePendingResult([first, second]);
      }
      if (action === 'actions.decide') {
        return { status: (input as { decision: string }).decision };
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    await screen.findByTestId('action-suggestion-1');

    expect(screen.queryByRole('button', { name: /approve selected/i })).not.toBeInTheDocument();
    fireEvent.click(screen.getByLabelText(/select smiling suggestion for asset 101/i));
    fireEvent.click(screen.getByLabelText(/select praying suggestion for asset 102/i));
    expect(screen.getByText(/2 selected/i)).toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('actions.decide', expect.anything());

    fireEvent.click(screen.getByRole('button', { name: /approve selected/i }));
    let dialog = await screen.findByRole('dialog', { name: /approve selected suggestions/i });
    expect(mockedApiCall).not.toHaveBeenCalledWith('actions.decide', expect.anything());

    fireEvent.click(within(dialog).getByRole('button', { name: /cancel/i }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('actions.decide', expect.anything());

    fireEvent.click(screen.getByRole('button', { name: /reject selected/i }));
    dialog = await screen.findByRole('dialog', { name: /reject selected suggestions/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm reject/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('actions.decide', {
        suggestion_id: 1,
        decision: 'rejected',
      });
      expect(mockedApiCall).toHaveBeenCalledWith('actions.decide', {
        suggestion_id: 2,
        decision: 'rejected',
      });
    });
    expect(await screen.findByText(/rejected 2 suggestions/i)).toBeInTheDocument();
  });

  it('requires scope and explicit confirmation for backfill and displays the summary', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([]);
      }
      if (action === 'actions.backfill') {
        return backfillResult();
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    await screen.findByText(/no pending suggestions/i);

    const backfillRegion = screen.getByRole('region', { name: /backfill action analysis/i });
    const runButton = within(backfillRegion).getByRole('button', { name: /run backfill/i });
    expect(runButton).toBeDisabled();

    fireEvent.change(within(backfillRegion).getByLabelText(/^event id$/i), {
      target: { value: '9' },
    });
    expect(runButton).toBeEnabled();
    fireEvent.click(runButton);

    let dialog = await screen.findByRole('dialog', { name: /confirm action analysis backfill/i });
    expect(within(dialog).getByText(/local ollama/i)).toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalledWith('actions.backfill', expect.anything());
    fireEvent.click(within(dialog).getByRole('button', { name: /cancel/i }));

    fireEvent.click(runButton);
    dialog = await screen.findByRole('dialog', { name: /confirm action analysis backfill/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm backfill/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'actions.backfill',
        expect.objectContaining({ event_id: 9 }),
      );
    });
    expect(await within(backfillRegion).findByText(/created 2/i)).toBeInTheDocument();
    expect(within(backfillRegion).getByText(/requeued 1/i)).toBeInTheDocument();
    expect(within(backfillRegion).getByText(/skipped 3/i)).toBeInTheDocument();
    expect(within(backfillRegion).getByText(/limited/i)).toBeInTheDocument();
    expect(within(backfillRegion).getByText(/4 remaining/i)).toBeInTheDocument();

    cleanup();
    mockedApiCall.mockReset();
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([]);
      }
      if (action === 'actions.backfill') {
        return backfillResult({ limited: false, remaining: 0 });
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    await screen.findByText(/no pending suggestions/i);
    const secondRegion = screen.getByRole('region', { name: /backfill action analysis/i });
    fireEvent.change(within(secondRegion).getByLabelText(/^collection id$/i), {
      target: { value: '12' },
    });
    fireEvent.change(within(secondRegion).getByLabelText(/limit/i), {
      target: { value: '15' },
    });
    fireEvent.click(within(secondRegion).getByRole('button', { name: /run backfill/i }));
    dialog = await screen.findByRole('dialog', { name: /confirm action analysis backfill/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm backfill/i }));
    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('actions.backfill', {
        collection_id: 12,
        limit: 15,
      });
    });
  });

  it('shows backfill errors from the server', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'actions.pending') {
        return makePendingResult([]);
      }
      if (action === 'actions.backfill') {
        throw new Error('Category selection required');
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    await screen.findByText(/no pending suggestions/i);
    const region = screen.getByRole('region', { name: /backfill action analysis/i });
    fireEvent.change(within(region).getByLabelText(/^event id$/i), { target: { value: '3' } });
    fireEvent.click(within(region).getByRole('button', { name: /run backfill/i }));
    const dialog = await screen.findByRole('dialog', { name: /confirm action analysis backfill/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /confirm backfill/i }));
    expect(await within(region).findByRole('alert')).toHaveTextContent(/category selection required/i);
  });

  it('loads more pending suggestions with pagination', async () => {
    const first = makeSuggestion({ id: 1, suggestion_id: 1, resource_id: 101 });
    const second = makeSuggestion({
      id: 2,
      suggestion_id: 2,
      resource_id: 102,
      title: 'Second photo',
      label: 'praying',
      confidence: 0.7,
    });
    const third = makeSuggestion({
      id: 3,
      suggestion_id: 3,
      resource_id: 103,
      title: 'Third photo',
      label: 'worship',
      confidence: 0.6,
    });
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'actions.pending') {
        const page = (input as { page?: number }).page ?? 1;
        return page === 1
          ? makePendingResult([first, second], 3, 1, 2)
          : makePendingResult([third], 3, 2, 2);
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<ActionsPage bootstrap={bootstrap} />);
    await screen.findByTestId('action-suggestion-1');
    expect(screen.queryByTestId('action-suggestion-3')).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /load more/i }));

    expect(await screen.findByTestId('action-suggestion-3')).toBeInTheDocument();
    expect(mockedApiCall).toHaveBeenCalledWith(
      'actions.pending',
      expect.objectContaining({ page: 2 }),
    );
    await waitFor(() => {
      expect(screen.queryByRole('button', { name: /load more/i })).not.toBeInTheDocument();
    });
  });
});

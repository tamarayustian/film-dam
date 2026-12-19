import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, within, fireEvent, waitFor } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type { BootstrapData } from '../lib/types';
import type { ReviewEvent } from '../lib/types';
import EventsPage from './EventsPage';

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

function makeEvent(overrides: Partial<ReviewEvent> = {}): ReviewEvent {
  return {
    id: 1,
    event_date: '2026-12-17',
    display_name: 'Sunday Celebration',
    event_slug: 'SundayCelebration',
    library_workspace_id: 1,
    final_collection_id: null,
    timezone: 'Asia/Hong_Kong',
    status: 'collecting',
    cards_closed_at: null,
    created_by: 1,
    created_at: '2026-12-17 09:00:00',
    updated_at: '2026-12-17 09:00:00',
    batch_count: 2,
    item_count: 34,
    pending_count: 10,
    keep_count: 20,
    reject_count: 4,
    ...overrides,
  };
}

describe('EventsPage', () => {
  beforeEach(() => {
    mockedApiCall.mockReset();
  });

  it('lists events with counts and status', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.events.list') {
        return [makeEvent()];
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<EventsPage bootstrap={bootstrap} />);

    expect(await screen.findByText('Sunday Celebration')).toBeInTheDocument();
    expect(screen.getByText(/2026-12-17/)).toBeInTheDocument();
    expect(screen.getByText(/collecting/i)).toBeInTheDocument();
    expect(screen.getByText(/2 cards|2 batches/i)).toBeInTheDocument();
    expect(screen.getByText(/34 (items|assets)/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /upload card/i })).toBeInTheDocument();
  });

  it('shows the empty state when there are no events', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.events.list') {
        return [];
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<EventsPage bootstrap={bootstrap} />);

    expect(await screen.findByText(/no events yet/i)).toBeInTheDocument();
  });

  it('creates a new event and reloads the list', async () => {
    let events: ReviewEvent[] = [];
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'review.events.list') {
        return events;
      }
      if (action === 'review.events.create') {
        const created = makeEvent({
          id: 9,
          event_date: (input as { event_date: string }).event_date,
          display_name: (input as { display_name: string }).display_name,
          event_slug: 'ChristmasService',
          status: 'collecting',
          batch_count: 0,
          item_count: 0,
          pending_count: 0,
          keep_count: 0,
          reject_count: 0,
        });
        events = [created];
        return created;
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<EventsPage bootstrap={bootstrap} />);
    await screen.findByText(/no events yet/i);

    fireEvent.click(screen.getByRole('button', { name: /new event/i }));
    fireEvent.change(screen.getByLabelText(/event date/i), { target: { value: '2026-12-24' } });
    fireEvent.change(screen.getByLabelText(/event name/i), { target: { value: 'Christmas Service' } });
    fireEvent.click(screen.getByRole('button', { name: /create event/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'review.events.create',
        expect.objectContaining({ event_date: '2026-12-24', display_name: 'Christmas Service' }),
      );
    });
    expect(await screen.findByText('Christmas Service')).toBeInTheDocument();
    const listCalls = mockedApiCall.mock.calls.filter((call) => call[0] === 'review.events.list');
    expect(listCalls.length).toBeGreaterThanOrEqual(2);
  });

  it('opens the Upload Card modal for an event', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.events.list') {
        return [makeEvent()];
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<EventsPage bootstrap={bootstrap} />);
    fireEvent.click(await screen.findByRole('button', { name: /upload card/i }));

    const dialog = await screen.findByRole('dialog', { name: /upload card/i });
    expect(dialog).toBeInTheDocument();
    expect(within(dialog).getByLabelText(/^event$/i)).toHaveValue('1');
    expect(within(dialog).getByLabelText(/card label/i)).toBeInTheDocument();
    expect(within(dialog).getByLabelText(/clock offset/i)).toBeInTheDocument();
  });

  it('links events to the review workspace', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.events.list') {
        return [
          makeEvent(),
          makeEvent({
            id: 2,
            display_name: 'New Event',
            item_count: 0,
            pending_count: 0,
            keep_count: 0,
            reject_count: 0,
          }),
        ];
      }
      throw new Error(`unexpected action ${action}`);
    });

    render(<EventsPage bootstrap={bootstrap} />);

    const continueLink = await screen.findByRole('link', { name: /continue review/i });
    expect(continueLink).toHaveAttribute('href', '#review/event/1');
    const newLink = screen.getByRole('link', { name: /review event/i });
    expect(newLink).toHaveAttribute('href', '#review/event/2');
  });

  it('shows a load error with a retry action', async () => {
    mockedApiCall.mockRejectedValueOnce(new Error('Server unavailable'));
    mockedApiCall.mockResolvedValueOnce([makeEvent({ display_name: 'Recovered Event' })]);

    render(<EventsPage bootstrap={bootstrap} />);

    expect(await screen.findByRole('alert')).toHaveTextContent(/server unavailable/i);
    fireEvent.click(screen.getByRole('button', { name: /try again/i }));
    expect(await screen.findByText('Recovered Event')).toBeInTheDocument();
  });
});

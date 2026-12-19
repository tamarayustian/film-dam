import { describe, it, expect, vi, beforeEach } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type {
  AssetDetail,
  BootstrapData,
  FaceObservationSummary,
  LibraryItem,
  LibrarySearchResult,
} from '../lib/types';
import LibraryPage from './LibraryPage';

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

function makeItem(overrides: Partial<LibraryItem> = {}): LibraryItem {
  return {
    ref: 101,
    title: 'Demo Photo',
    thumb_url: '/plugins/hmcc_workspace/pages/download.php?ref=101&size=thm',
    preview_url: '/plugins/hmcc_workspace/pages/download.php?ref=101&size=scr',
    media_type: 'image',
    event_id: null,
    people: ['Alice'],
    actions: ['smiling'],
    can_edit: true,
    ...overrides,
  };
}

function makeAsset(overrides: Partial<AssetDetail> = {}): AssetDetail {
  return {
    ref: 101,
    title: 'Demo Photo',
    description: 'A demo photo',
    media_type: 'image',
    preview_url: '/plugins/hmcc_workspace/pages/download.php?ref=101&size=scr',
    download_url: '/plugins/hmcc_workspace/pages/download.php?ref=101',
    native_url: 'http://localhost:8082/pages/view.php?ref=101',
    people: ['Alice'],
    actions: ['smiling'],
    event_name: null,
    can_edit: true,
    editable_fields: ['title', 'actions', 'people'],
    ...overrides,
  };
}

function makeResult(items: LibraryItem[], total = items.length): LibrarySearchResult {
  return { items, total, page: 1, per_page: 48 };
}

describe('LibraryPage', () => {
  beforeEach(() => {
    mockedApiCall.mockReset();
  });

  it('renders the thumbnail grid from library.search', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'library.search') {
        return makeResult([makeItem({ ref: 101, title: 'Demo Photo' })]);
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);

    expect(await screen.findByText('Demo Photo')).toBeInTheDocument();
    expect(mockedApiCall).toHaveBeenCalledWith(
      'library.search',
      expect.objectContaining({ page: 1 }),
    );
    const grid = screen.getByRole('list', { name: /media results/i });
    expect(grid).toBeInTheDocument();
  });

  it('opens the asset panel when a grid item is selected', async () => {
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'library.search') {
        return makeResult([makeItem()]);
      }
      if (action === 'library.asset') {
        expect(input).toEqual({ ref: 101 });
        return makeAsset({ description: 'Panel description text' });
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);

    const card = await screen.findByRole('button', { name: /demo photo/i });
    fireEvent.click(card);

    expect(await screen.findByText('Panel description text')).toBeInTheDocument();
    expect(mockedApiCall).toHaveBeenCalledWith('library.asset', { ref: 101 });
  });

  it('hides Edit controls when can_edit is false', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'library.search') {
        return makeResult([makeItem({ can_edit: false })]);
      }
      if (action === 'library.asset') {
        return makeAsset({ can_edit: false, editable_fields: [] });
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);

    fireEvent.click(await screen.findByRole('button', { name: /demo photo/i }));
    await screen.findByText('A demo photo');

    expect(screen.queryByRole('button', { name: /edit/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /save/i })).not.toBeInTheDocument();
  });

  it('shows the empty state when search returns no results', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'library.search') {
        return makeResult([]);
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);

    expect(await screen.findByText(/no media matches/i)).toBeInTheDocument();
    expect(screen.queryByRole('list', { name: /media results/i })).not.toBeInTheDocument();
  });

  it('lets an editor update the title when can_edit is true', async () => {
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'library.search') {
        return makeResult([makeItem()]);
      }
      if (action === 'library.asset') {
        return makeAsset();
      }
      if (action === 'library.update_meta') {
        const patch = (input as { patch: { title: string } }).patch;
        return makeAsset({ title: patch.title });
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);

    fireEvent.click(await screen.findByRole('button', { name: /demo photo/i }));
    fireEvent.click(await screen.findByRole('button', { name: /edit/i }));

    const titleInput = screen.getByLabelText(/title/i);
    fireEvent.change(titleInput, { target: { value: 'Renamed Photo' } });
    fireEvent.click(screen.getByRole('button', { name: /save/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('library.update_meta', {
        ref: 101,
        patch: expect.objectContaining({ title: 'Renamed Photo' }),
      });
    });
    const grid = screen.getByRole('list', { name: /media results/i });
    await waitFor(() => {
      expect(within(grid).getByText('Renamed Photo')).toBeInTheDocument();
    });
    expect(screen.getByRole('heading', { name: 'Renamed Photo' })).toBeInTheDocument();
  });

  it('sends the search query through library.search filters', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'library.search') {
        return makeResult([]);
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);
    await screen.findByText(/no media matches/i);

    fireEvent.change(screen.getByPlaceholderText(/search library/i), {
      target: { value: 'Dunking' },
    });
    fireEvent.click(screen.getByRole('button', { name: /^search$/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'library.search',
        expect.objectContaining({
          filters: expect.objectContaining({ q: 'Dunking' }),
        }),
      );
    });
  });

  it('renders confirmed, pending and video face evidence without exposing pending names', async () => {
    const faces: FaceObservationSummary[] = [
      {
        id: 201,
        resource_id: 101,
        source: 'resource_face',
        source_ref: null,
        frame_time_seconds: null,
        bbox: [1, 2, 3, 4],
        det_score: 0.99,
        crop_url: '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=201',
        cluster_id: 10,
        cluster_status: 'confirmed',
        status: 'confirmed',
        pending_suggestion: false,
        person_id: 5,
        person_name: 'Alice Wong',
      },
      {
        id: 202,
        resource_id: 101,
        source: 'video_frame',
        source_ref: 3,
        frame_time_seconds: 12.34,
        bbox: [5, 6, 7, 8],
        det_score: 0.91,
        crop_url: '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=202',
        cluster_id: 11,
        cluster_status: 'candidate',
        status: 'candidate',
        pending_suggestion: true,
        person_id: null,
        // Defensive: even if a pending name somehow appears it must never render.
        person_name: 'Should Not Appear',
      },
    ];
    let assetCalls = 0;
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'library.search') {
        return makeResult([makeItem()]);
      }
      if (action === 'library.asset') {
        assetCalls += 1;
        return makeAsset({ face_observations: faces });
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);
    fireEvent.click(await screen.findByRole('button', { name: /demo photo/i }));

    expect(await screen.findByText(/2 faces detected/i)).toBeInTheDocument();
    expect(screen.getByText('Alice Wong')).toBeInTheDocument();
    expect(screen.getByText('Unnamed suggestion')).toBeInTheDocument();
    expect(screen.queryByText('Should Not Appear')).not.toBeInTheDocument();
    expect(screen.getByText(/video frame at 12\.34s/i)).toBeInTheDocument();
    expect(screen.getByText(/bounding box: 5, 6, 7, 8/i)).toBeInTheDocument();
    expect(screen.getByText(/resource_face/i)).toBeInTheDocument();
    const confirmedImg = screen.getByAltText(/face of alice wong on demo photo/i);
    expect(confirmedImg).toHaveAttribute(
      'src',
      '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=201',
    );
    const pendingImg = screen.getByAltText(/unnamed face suggestion on demo photo/i);
    expect(pendingImg).toHaveAttribute(
      'src',
      '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=202',
    );
    expect(assetCalls).toBe(1);
  });

  it('shows an empty face state when the asset has no face observations', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'library.search') {
        return makeResult([makeItem()]);
      }
      if (action === 'library.asset') {
        return makeAsset({ face_observations: [] });
      }
      throw new Error(`unexpected ${action}`);
    });
    render(<LibraryPage bootstrap={bootstrap} />);
    fireEvent.click(await screen.findByRole('button', { name: /demo photo/i }));
    expect(await screen.findByText(/no faces detected for this asset/i)).toBeInTheDocument();
  });

  it('ignores a stale asset response after selecting another asset', async () => {
    let resolveFirst!: (asset: AssetDetail) => void;
    const firstPromise = new Promise<AssetDetail>((resolve) => {
      resolveFirst = resolve;
    });
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action === 'library.search') {
        return makeResult([
          makeItem({ ref: 101, title: 'First Asset' }),
          makeItem({ ref: 102, title: 'Second Asset' }),
        ]);
      }
      if (action === 'library.asset') {
        const ref = (input as { ref: number }).ref;
        if (ref === 101) {
          return firstPromise;
        }
        return makeAsset({ ref: 102, title: 'Second Asset', description: 'Second panel description' });
      }
      throw new Error(`unexpected ${action}`);
    });

    render(<LibraryPage bootstrap={bootstrap} />);
    fireEvent.click(await screen.findByRole('button', { name: /open first asset/i }));
    fireEvent.click(screen.getByRole('button', { name: /open second asset/i }));

    expect(await screen.findByText('Second panel description')).toBeInTheDocument();
    await act(async () => {
      resolveFirst(
        makeAsset({ ref: 101, title: 'First Asset', description: 'Stale first panel description' }),
      );
      await firstPromise;
    });
    expect(screen.queryByText('Stale first panel description')).not.toBeInTheDocument();
    expect(screen.getByText('Second panel description')).toBeInTheDocument();
  });

  it('ignores a stale load-more response after filters change', async () => {
    let resolveLoadMore!: (result: LibrarySearchResult) => void;
    const loadMorePromise = new Promise<LibrarySearchResult>((resolve) => {
      resolveLoadMore = resolve;
    });
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action !== 'library.search') {
        throw new Error(`unexpected ${action}`);
      }
      const payload = input as { filters?: { q?: string }; page?: number };
      if (payload.filters?.q === 'Fresh') {
        return makeResult([makeItem({ ref: 201, title: 'Fresh Asset' })]);
      }
      if (payload.page === 2) {
        return loadMorePromise;
      }
      return makeResult([makeItem({ ref: 101, title: 'Initial Asset' })], 2);
    });

    render(<LibraryPage bootstrap={bootstrap} />);
    expect(await screen.findByText('Initial Asset')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /load more/i }));

    fireEvent.change(screen.getByPlaceholderText(/search library/i), {
      target: { value: 'Fresh' },
    });
    fireEvent.click(screen.getByRole('button', { name: /^search$/i }));
    expect(await screen.findByText('Fresh Asset')).toBeInTheDocument();

    await act(async () => {
      resolveLoadMore(makeResult([makeItem({ ref: 102, title: 'Stale Page Two' })], 3));
      await loadMorePromise;
    });
    expect(screen.queryByText('Stale Page Two')).not.toBeInTheDocument();
    expect(screen.getByText('Fresh Asset')).toBeInTheDocument();
  });

  it('retries the last submitted filters rather than unsubmitted form edits', async () => {
    let searchCalls = 0;
    mockedApiCall.mockImplementation(async (action, input) => {
      if (action !== 'library.search') {
        throw new Error(`unexpected ${action}`);
      }
      searchCalls += 1;
      const payload = input as { filters?: { q?: string } };
      if (searchCalls === 1) {
        return makeResult([]);
      }
      if (searchCalls === 2) {
        throw new Error('Search failed');
      }
      if (payload.filters?.q === 'Submitted') {
        return makeResult([makeItem({ ref: 301, title: 'Recovered Submitted Asset' })]);
      }
      return makeResult([]);
    });

    render(<LibraryPage bootstrap={bootstrap} />);
    await screen.findByText(/no media matches/i);

    fireEvent.change(screen.getByPlaceholderText(/search library/i), {
      target: { value: 'Submitted' },
    });
    fireEvent.click(screen.getByRole('button', { name: /^search$/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/search failed/i);

    fireEvent.change(screen.getByPlaceholderText(/search library/i), {
      target: { value: 'Unsubmitted draft' },
    });
    fireEvent.click(screen.getByRole('button', { name: /try again/i }));

    expect(await screen.findByText('Recovered Submitted Asset')).toBeInTheDocument();
    const lastSearch = mockedApiCall.mock.calls[mockedApiCall.mock.calls.length - 1];
    expect(lastSearch[0]).toBe('library.search');
    expect((lastSearch[1] as { filters: { q?: string } }).filters.q).toBe('Submitted');
  });
});

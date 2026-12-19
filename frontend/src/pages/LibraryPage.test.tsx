import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type { AssetDetail, BootstrapData, LibraryItem, LibrarySearchResult } from '../lib/types';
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
    expect(await screen.findByText('Renamed Photo')).toBeInTheDocument();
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
});

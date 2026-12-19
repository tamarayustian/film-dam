import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { apiCall } from '../lib/api';
import type { BootstrapData, FaceObservationSummary, PersonSuggestion, PersonSummary } from '../lib/types';
import PeoplePage from './PeoplePage';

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

function makePerson(overrides: Partial<PersonSummary> = {}): PersonSummary {
  return {
    id: 10,
    display_name: 'Alice Chen',
    node_ref: 501,
    status: 'active',
    face_count: 4,
    asset_count: 3,
    cover_url: '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=101',
    ...overrides,
  };
}

function makeMember(overrides: Partial<FaceObservationSummary> = {}): FaceObservationSummary {
  return {
    id: 101,
    resource_id: 55,
    source: 'resource_face',
    source_ref: 7,
    frame_time_seconds: null,
    bbox: [10, 10, 50, 50],
    det_score: 0.9,
    crop_url: '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=101',
    cluster_id: 1,
    cluster_status: 'candidate',
    person_id: null,
    person_name: null,
    resource_title: 'Sunday photo',
    resource_thumb_url: '/thumb.jpg',
    ...overrides,
  };
}

function makeSuggestion(overrides: Partial<PersonSuggestion> = {}): PersonSuggestion {
  return {
    id: 1,
    status: 'candidate',
    suggested_person_id: null,
    suggested_person_name: null,
    face_count: 2,
    asset_count: 2,
    resources: [55, 56],
    cover_url: '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=101',
    members: [
      makeMember(),
      makeMember({
        id: 102,
        resource_id: 56,
        source: 'video_frame',
        source_ref: null,
        frame_time_seconds: 1.25,
        crop_url: '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=102',
        resource_title: 'Sunday video',
      }),
    ],
    ...overrides,
  };
}

function mockLists(people: PersonSummary[], suggestions: PersonSuggestion[]) {
  mockedApiCall.mockImplementation(async (action) => {
    if (action === 'people.list') {
      return people;
    }
    if (action === 'people.suggestions') {
      return suggestions;
    }
    if (
      action === 'people.confirm' ||
      action === 'people.assign' ||
      action === 'people.merge' ||
      action === 'people.split' ||
      action === 'people.rename' ||
      action === 'people.ignore'
    ) {
      return { ok: true };
    }
    throw new Error(`unexpected action ${action}`);
  });
}

afterEach(() => {
  cleanup();
});

beforeEach(() => {
  mockedApiCall.mockReset();
});

describe('PeoplePage', () => {
  it('renders named people and suggested groups with face crops and video evidence', async () => {
    mockLists(
      [makePerson(), makePerson({ id: 11, display_name: 'Bob Wong', face_count: 2, asset_count: 1 })],
      [makeSuggestion(), makeSuggestion({ id: 2, suggested_person_name: 'Alice Chen', suggested_person_id: 10 })],
    );

    render(<PeoplePage bootstrap={bootstrap} />);

    expect(await screen.findByRole('heading', { name: 'Named People' })).toBeInTheDocument();
    expect(screen.getByText('Alice Chen')).toBeInTheDocument();
    expect(screen.getByText('Bob Wong')).toBeInTheDocument();

    const aliceImage = screen.getByAltText('Alice Chen cover');
    expect(aliceImage).toHaveAttribute(
      'src',
      '/plugins/hmcc_workspace/pages/face_crop.php?observation_id=101',
    );
    expect(screen.getAllByText(/4 faces/i).length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByText(/3 assets/i).length).toBeGreaterThanOrEqual(1);

    expect(screen.getByRole('heading', { name: 'Suggested Groups' })).toBeInTheDocument();
    expect(screen.getByText(/looks like alice chen/i)).toBeInTheDocument();

    // Suggested group members render crop thumbnails and video frame/time.
    expect(screen.getAllByText(/video frame at 1\.25s/i).length).toBeGreaterThanOrEqual(1);
    const faceImages = screen.getAllByAltText(/face on sunday/i);
    expect(faceImages.length).toBeGreaterThanOrEqual(3);
    for (const img of faceImages) {
      expect(img.getAttribute('src')).toContain('face_crop.php');
    }
  });

  it('shows an unavailable state for non-managers and hides mutation controls', async () => {
    render(
      <PeoplePage
        bootstrap={{
          ...bootstrap,
          capabilities: { ...bootstrap.capabilities, people: false },
        }}
      />,
    );

    expect(screen.getByText(/people management is not available for your account/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /approve as new person/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /merge people/i })).not.toBeInTheDocument();
    expect(mockedApiCall).not.toHaveBeenCalled();
  });

  it('requires an explicit non-empty name when approving a cluster as a new person', async () => {
    mockLists([makePerson()], [makeSuggestion()]);

    render(<PeoplePage bootstrap={bootstrap} />);
    await screen.findByText(/2 faces/i);

    fireEvent.click(screen.getByRole('button', { name: /approve as new person/i }));
    const dialog = await screen.findByRole('dialog', { name: /approve as new person/i });
    const confirm = within(dialog).getByRole('button', { name: /approve person/i });
    expect(confirm).toBeDisabled();

    fireEvent.change(within(dialog).getByLabelText(/person name/i), { target: { value: '   ' } });
    expect(confirm).toBeDisabled();

    fireEvent.change(within(dialog).getByLabelText(/person name/i), { target: { value: 'Grace Lee' } });
    expect(confirm).toBeEnabled();
    fireEvent.click(confirm);

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'people.confirm',
        expect.objectContaining({ cluster_id: 1, display_name: 'Grace Lee' }),
      );
    });
    await waitFor(() => {
      const listCalls = mockedApiCall.mock.calls.filter((call) => call[0] === 'people.list');
      expect(listCalls.length).toBeGreaterThanOrEqual(2);
    });
  });

  it('assigns a suggestion to an existing named person', async () => {
    mockLists([makePerson()], [makeSuggestion()]);

    render(<PeoplePage bootstrap={bootstrap} />);
    await screen.findByText(/2 faces/i);

    fireEvent.click(screen.getByRole('button', { name: /assign to existing person/i }));
    const dialog = await screen.findByRole('dialog', { name: /assign to existing person/i });
    fireEvent.change(within(dialog).getByLabelText(/existing person/i), { target: { value: '10' } });
    fireEvent.click(within(dialog).getByRole('button', { name: /assign person/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'people.assign',
        expect.objectContaining({ cluster_id: 1, person_id: 10 }),
      );
    });
  });

  it('splits selected faces with explicit confirmation', async () => {
    mockLists([makePerson()], [makeSuggestion()]);

    render(<PeoplePage bootstrap={bootstrap} />);
    await screen.findByText(/2 faces/i);

    fireEvent.click(screen.getByLabelText('Select face 102'));
    fireEvent.click(screen.getByRole('button', { name: /split selected faces/i }));
    const dialog = await screen.findByRole('dialog', { name: /split selected faces/i });
    expect(within(dialog).getByText(/1 selected face/i)).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: /split faces/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'people.split',
        expect.objectContaining({ cluster_id: 1, observation_ids: [102] }),
      );
    });
  });

  it('ignores a cluster after confirmation without writing a name', async () => {
    mockLists([makePerson()], [makeSuggestion()]);

    render(<PeoplePage bootstrap={bootstrap} />);
    await screen.findByText(/2 faces/i);

    fireEvent.click(screen.getByRole('button', { name: /ignore cluster/i }));
    const dialog = await screen.findByRole('dialog', { name: /ignore cluster/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /ignore suggestion/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'people.ignore',
        expect.objectContaining({ cluster_id: 1 }),
      );
    });
  });

  it('renames a person and merges two people', async () => {
    mockLists([makePerson(), makePerson({ id: 11, display_name: 'Bob Wong' })], [makeSuggestion()]);

    render(<PeoplePage bootstrap={bootstrap} />);
    await screen.findByText('Alice Chen');

    fireEvent.click(screen.getAllByRole('button', { name: /^rename$/i })[0]);
    let dialog = await screen.findByRole('dialog', { name: /rename person/i });
    fireEvent.change(within(dialog).getByLabelText(/new name/i), {
      target: { value: 'Alice C.' },
    });
    fireEvent.click(within(dialog).getByRole('button', { name: /save name/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'people.rename',
        expect.objectContaining({ person_id: 10, display_name: 'Alice C.' }),
      );
    });

    fireEvent.click(screen.getByRole('button', { name: /merge people/i }));
    dialog = await screen.findByRole('dialog', { name: /merge people/i });
    fireEvent.change(within(dialog).getByLabelText(/source person/i), { target: { value: '11' } });
    fireEvent.change(within(dialog).getByLabelText(/target person/i), { target: { value: '10' } });
    fireEvent.click(within(dialog).getByRole('button', { name: /merge people/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'people.merge',
        expect.objectContaining({ source_person_id: 11, target_person_id: 10 }),
      );
    });
  });

  it('shows empty states for both sections', async () => {
    mockLists([], []);

    render(<PeoplePage bootstrap={bootstrap} />);

    expect(await screen.findByText(/no named people yet/i)).toBeInTheDocument();
    expect(screen.getByText(/no suggested groups/i)).toBeInTheDocument();
  });

  it('shows a load error with retry and surfaces mutation conflicts', async () => {
    mockedApiCall.mockRejectedValueOnce(new Error('Network down'));
    render(<PeoplePage bootstrap={bootstrap} />);
    expect(await screen.findByRole('alert')).toHaveTextContent(/network down/i);
    expect(screen.getByRole('button', { name: /try again/i })).toBeInTheDocument();

    cleanup();
    mockedApiCall.mockReset();
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'people.list') {
        return [makePerson()];
      }
      if (action === 'people.suggestions') {
        return [makeSuggestion()];
      }
      if (action === 'people.ignore') {
        throw new Error('Cluster was already confirmed');
      }
      throw new Error(`unexpected action ${action}`);
    });
    render(<PeoplePage bootstrap={bootstrap} />);
    await screen.findByText(/2 faces/i);
    fireEvent.click(screen.getByRole('button', { name: /ignore cluster/i }));
    const dialog = await screen.findByRole('dialog', { name: /ignore cluster/i });
    fireEvent.click(within(dialog).getByRole('button', { name: /ignore suggestion/i }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent(/already confirmed/i);
  });
});

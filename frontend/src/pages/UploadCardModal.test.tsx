import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { apiCall, apiUpload } from '../lib/api';
import type { BatchSummary, ReviewEvent, UploadedItem } from '../lib/types';
import UploadCardModal from './UploadCardModal';

vi.mock('../lib/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../lib/api')>();
  return { ...actual, apiCall: vi.fn(), apiUpload: vi.fn() };
});

const mockedApiCall = vi.mocked(apiCall);
const mockedApiUpload = vi.mocked(apiUpload);

const event: ReviewEvent = {
  id: 7,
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
  batch_count: 0,
  item_count: 0,
  pending_count: 0,
  keep_count: 0,
  reject_count: 0,
};

const batch: BatchSummary = {
  id: 55,
  event_id: 7,
  card_label: 'Camera A',
  reviewer_user_id: 2,
  clock_offset_seconds: 90,
  status: 'uploading',
  upload_closed_at: null,
  created_by: 2,
  created_at: '2026-12-17 09:00:00',
  updated_at: '2026-12-17 09:00:00',
  item_count: 0,
};

function uploaded(name: string, id = 1, resourceId = 101): UploadedItem {
  return {
    id,
    resource_id: resourceId,
    event_id: 7,
    batch_id: 55,
    original_filename: name,
    file_sha256: 'a'.repeat(64),
    file_size: 12,
    mime: 'image/jpeg',
    analysis_state: 'pending',
    review_state: 'pending',
    uploaded_by: 2,
    created_at: '2026-12-17 09:00:00',
    updated_at: '2026-12-17 09:00:00',
  };
}

function chooseFiles(files: File[]) {
  const input = screen.getByLabelText(/choose files|add files/i);
  fireEvent.change(input, { target: { files } });
}

describe('UploadCardModal', () => {
  beforeEach(() => {
    mockedApiCall.mockReset();
    mockedApiUpload.mockReset();
  });

  it('validates file types and flags unsupported files before upload', async () => {
    render(
      <UploadCardModal
        events={[event]}
        initialEventId={event.id}
        onClose={() => undefined}
      />,
    );

    expect(screen.getByLabelText(/event/i)).toHaveValue(String(event.id));

    const good = new File(['jpeg-bytes'], 'photo.jpg', { type: 'image/jpeg' });
    const bad = new File(['notes'], 'notes.txt', { type: 'text/plain' });
    chooseFiles([good, bad]);

    expect(await screen.findByText('photo.jpg')).toBeInTheDocument();
    expect(screen.getByText('notes.txt')).toBeInTheDocument();
    expect(screen.getByText(/unsupported file type/i)).toBeInTheDocument();
    expect(screen.queryByText(/uploaded/i)).not.toBeInTheDocument();
    expect(mockedApiUpload).not.toHaveBeenCalled();
  });

  it('uploads accepted files, shows per-file status, then closes the batch', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.batches.create') {
        return batch;
      }
      if (action === 'review.batches.close') {
        return { ...batch, status: 'analyzing', upload_closed_at: '2026-12-17 09:10:00' };
      }
      throw new Error(`unexpected action ${action}`);
    });
    mockedApiUpload.mockImplementation(async (_action, formData) => {
      const file = formData.get('file') as File;
      return uploaded(file.name);
    });

    render(
      <UploadCardModal
        events={[event]}
        initialEventId={event.id}
        onClose={() => undefined}
        onBatchClosed={() => undefined}
      />,
    );

    fireEvent.change(screen.getByLabelText(/card label/i), { target: { value: 'Camera A' } });
    fireEvent.change(screen.getByLabelText(/clock offset/i), { target: { value: '1.5' } });
    chooseFiles([
      new File(['one'], 'first.jpg', { type: 'image/jpeg' }),
      new File(['two'], 'second.mov', { type: 'video/quicktime' }),
    ]);

    fireEvent.click(screen.getByRole('button', { name: /upload files/i }));

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith(
        'review.batches.create',
        expect.objectContaining({
          event_id: 7,
          card_label: 'Camera A',
          clock_offset_seconds: 90,
        }),
      );
    });
    await waitFor(() => {
      expect(mockedApiUpload).toHaveBeenCalledTimes(2);
    });
    expect(mockedApiUpload.mock.calls.map((call) => call[0])).toEqual([
      'review.batches.upload',
      'review.batches.upload',
    ]);
    const forms = mockedApiUpload.mock.calls.map((call) => call[1] as FormData);
    expect(forms.map((form) => form.get('batch_id'))).toEqual(['55', '55']);
    expect((forms[0].get('file') as File).name).toBe('first.jpg');
    expect((forms[1].get('file') as File).name).toBe('second.mov');

    expect(await screen.findByText(/done uploading/i)).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.getAllByText(/uploaded/i).length).toBeGreaterThanOrEqual(2);
    });

    const closeButton = screen.getByRole('button', { name: /done uploading/i });
    await waitFor(() => expect(closeButton).toBeEnabled());
    fireEvent.click(closeButton);

    await waitFor(() => {
      expect(mockedApiCall).toHaveBeenCalledWith('review.batches.close', { batch_id: 55 });
    });

    const createOrder = mockedApiCall.mock.invocationCallOrder[0];
    const uploadOrder = mockedApiUpload.mock.invocationCallOrder[0];
    const closeCallIndex = mockedApiCall.mock.calls.findIndex((call) => call[0] === 'review.batches.close');
    const closeOrder = mockedApiCall.mock.invocationCallOrder[closeCallIndex];
    expect(createOrder).toBeLessThan(uploadOrder);
    expect(uploadOrder).toBeLessThan(closeOrder);
  });

  it('shows a failed file and retries it without creating a second batch', async () => {
    mockedApiCall.mockImplementation(async (action) => {
      if (action === 'review.batches.create') {
        return batch;
      }
      if (action === 'review.batches.close') {
        return { ...batch, status: 'analyzing', upload_closed_at: '2026-12-17 09:10:00' };
      }
      throw new Error(`unexpected action ${action}`);
    });
    mockedApiUpload
      .mockRejectedValueOnce(new Error('Network error'))
      .mockResolvedValueOnce(uploaded('retry.jpg'));

    render(
      <UploadCardModal
        events={[event]}
        initialEventId={event.id}
        onClose={() => undefined}
      />,
    );

    fireEvent.change(screen.getByLabelText(/card label/i), { target: { value: 'Camera B' } });
    chooseFiles([new File(['retry'], 'retry.jpg', { type: 'image/jpeg' })]);
    fireEvent.click(screen.getByRole('button', { name: /upload files/i }));

    expect(await screen.findByText(/network error/i)).toBeInTheDocument();
    const retryButtons = await screen.findAllByRole('button', { name: /retry/i });
    fireEvent.click(retryButtons[0]);

    await waitFor(() => {
      expect(screen.getByText(/uploaded/i)).toBeInTheDocument();
    });
    expect(mockedApiUpload).toHaveBeenCalledTimes(2);
    const createCalls = mockedApiCall.mock.calls.filter((call) => call[0] === 'review.batches.create');
    expect(createCalls).toHaveLength(1);
  });
});

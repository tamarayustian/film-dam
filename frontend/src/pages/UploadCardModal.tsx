import { useEffect, useMemo, useRef, useState, type DragEvent } from 'react';
import { apiCall, apiUpload } from '../lib/api';
import { isEventWritableForUpload } from '../lib/events';
import type { BatchSummary, ReviewEvent, UploadedItem } from '../lib/types';
import Dialog from '../components/Dialog';

export const ACCEPTED_EXTENSIONS = [
  'jpg',
  'jpeg',
  'heic',
  'heif',
  'arw',
  'cr2',
  'cr3',
  'nef',
  'dng',
  'raf',
  'rw2',
  'orf',
  'pef',
  'srw',
  'raw',
  'mp4',
  'mov',
] as const;

const ACCEPT_ATTR = ACCEPTED_EXTENSIONS.map((ext) => `.${ext}`).join(',');

export function isAcceptedFilename(filename: string): boolean {
  const dot = filename.lastIndexOf('.');
  if (dot < 0) {
    return false;
  }
  const ext = filename.slice(dot + 1).toLowerCase();
  return (ACCEPTED_EXTENSIONS as readonly string[]).includes(ext);
}

function fileExtension(filename: string): string {
  const dot = filename.lastIndexOf('.');
  return dot >= 0 ? filename.slice(dot + 1).toLowerCase() : '';
}

type QueueStatus = 'queued' | 'uploading' | 'done' | 'error' | 'invalid';

interface QueueEntry {
  id: string;
  file: File;
  name: string;
  status: QueueStatus;
  message?: string;
  resourceId?: number;
}

interface UploadCardModalProps {
  events: ReviewEvent[];
  initialEventId?: number | null;
  onClose: () => void;
  onBatchClosed?: (batch: BatchSummary) => void;
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

function offsetSecondsFromMinutes(value: string): number {
  const minutes = Number(value.trim() === '' ? '0' : value.trim());
  if (!Number.isFinite(minutes)) {
    throw new Error('Clock offset must be a number of minutes.');
  }
  return Math.round(minutes * 60);
}

function statusLabel(entry: QueueEntry): string {
  switch (entry.status) {
    case 'queued':
      return 'Queued';
    case 'uploading':
      return 'Uploading…';
    case 'done':
      return 'Uploaded';
    case 'error':
      return `Failed: ${entry.message ?? 'Upload failed'}`;
    case 'invalid':
      return entry.message ?? 'Unsupported file type';
    default:
      return '';
  }
}

export default function UploadCardModal({
  events,
  initialEventId = null,
  onClose,
  onBatchClosed,
}: UploadCardModalProps) {
  const writableEvents = useMemo(
    () => events.filter((candidate) => isEventWritableForUpload(candidate)),
    [events],
  );
  const [eventId, setEventId] = useState<string>(() => {
    if (initialEventId !== null && writableEvents.some((ev) => ev.id === initialEventId)) {
      return String(initialEventId);
    }
    return writableEvents.length > 0 ? String(writableEvents[0].id) : '';
  });
  const [cardLabel, setCardLabel] = useState('');
  const [offsetMinutes, setOffsetMinutes] = useState('0');
  const [queue, setQueue] = useState<QueueEntry[]>([]);
  const [batchId, setBatchId] = useState<number | null>(null);
  const [working, setWorking] = useState(false);
  const [closing, setClosing] = useState(false);
  const [closed, setClosed] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [closeConfirmOpen, setCloseConfirmOpen] = useState(false);
  const counter = useRef(0);

  useEffect(() => {
    if (batchId !== null) {
      return;
    }
    if (writableEvents.some((ev) => String(ev.id) === eventId)) {
      return;
    }
    setEventId(writableEvents.length > 0 ? String(writableEvents[0].id) : '');
  }, [batchId, eventId, writableEvents]);

  const hasQueued = useMemo(() => queue.some((entry) => entry.status === 'queued'), [queue]);
  const canClose = useMemo(() => {
    if (batchId === null || queue.length === 0 || closed) {
      return false;
    }
    return queue.every((entry) => entry.status === 'done' || entry.status === 'invalid');
  }, [batchId, queue, closed]);

  function addFiles(fileList: FileList | File[] | null) {
    if (!fileList || working || closed) {
      return;
    }
    const files = Array.from(fileList);
    if (files.length === 0) {
      return;
    }
    setQueue((current) => [
      ...current,
      ...files.map((file) => {
        counter.current += 1;
        const id = `${counter.current}-${file.name}`;
        const accepted = isAcceptedFilename(file.name);
        const extension = fileExtension(file.name);
        return {
          id,
          file,
          name: file.name,
          status: accepted ? 'queued' : 'invalid',
          message: accepted
            ? undefined
            : `Unsupported file type${extension ? ` (.${extension})` : ''}`,
        } as QueueEntry;
      }),
    ]);
    setError(null);
  }

  function handleDrop(event: DragEvent<HTMLDivElement>) {
    event.preventDefault();
    addFiles(event.dataTransfer?.files ?? null);
  }

  function updateEntry(id: string, patch: Partial<QueueEntry>) {
    setQueue((current) => current.map((entry) => (entry.id === id ? { ...entry, ...patch } : entry)));
  }

  async function uploadEntry(entry: QueueEntry, targetBatchId: number) {
    updateEntry(entry.id, { status: 'uploading', message: undefined });
    try {
      const formData = new FormData();
      formData.append('batch_id', String(targetBatchId));
      formData.append('original_filename', entry.file.name);
      formData.append('file', entry.file, entry.file.name);
      const item = await apiUpload<UploadedItem>('review.batches.upload', formData);
      updateEntry(entry.id, {
        status: 'done',
        message: undefined,
        resourceId: item.resource_id,
      });
    } catch (err) {
      updateEntry(entry.id, {
        status: 'error',
        message: errorMessage(err, 'Upload failed'),
      });
    }
  }

  async function handleUpload() {
    if (working || closing) {
      return;
    }
    const pending = queue.filter((entry) => entry.status === 'queued');
    if (pending.length === 0) {
      return;
    }
    setWorking(true);
    setError(null);
    let currentBatchId = batchId;
    try {
      if (currentBatchId === null) {
        if (!eventId || !writableEvents.some((ev) => String(ev.id) === eventId)) {
          throw new Error('Select an event before uploading.');
        }
        if (!cardLabel.trim()) {
          throw new Error('Enter a card label before uploading.');
        }
        const offset = offsetSecondsFromMinutes(offsetMinutes);
        const batch = await apiCall<BatchSummary>('review.batches.create', {
          event_id: Number(eventId),
          card_label: cardLabel.trim(),
          clock_offset_seconds: offset,
        });
        currentBatchId = batch.id;
        setBatchId(batch.id);
      }
      for (const entry of pending) {
        await uploadEntry(entry, currentBatchId);
      }
    } catch (err) {
      setError(errorMessage(err, 'Could not start the upload.'));
    } finally {
      setWorking(false);
    }
  }

  async function handleRetry(entry: QueueEntry) {
    if (batchId === null || working || closing) {
      return;
    }
    setError(null);
    setWorking(true);
    try {
      await uploadEntry(entry, batchId);
    } finally {
      setWorking(false);
    }
  }

  async function handleCloseBatch() {
    if (batchId === null || closing || !canClose || working) {
      return;
    }
    setClosing(true);
    setError(null);
    try {
      const batch = await apiCall<BatchSummary>('review.batches.close', { batch_id: batchId });
      setClosed(true);
      onBatchClosed?.(batch);
    } catch (err) {
      setError(errorMessage(err, 'Could not close the upload batch.'));
    } finally {
      setClosing(false);
    }
  }

  function requestClose() {
    if (working || closing) {
      return;
    }
    if (batchId !== null && !closed) {
      setError(null);
      setCloseConfirmOpen(true);
      return;
    }
    onClose();
  }

  async function confirmCloseWithoutFinishing() {
    if (working || closing) {
      return;
    }
    if (batchId === null || closed) {
      setCloseConfirmOpen(false);
      onClose();
      return;
    }
    setClosing(true);
    setError(null);
    try {
      const batch = await apiCall<BatchSummary>('review.batches.close', { batch_id: batchId });
      setClosed(true);
      onBatchClosed?.(batch);
      setCloseConfirmOpen(false);
      onClose();
    } catch (err) {
      setError(errorMessage(err, 'Could not close the upload batch.'));
      setCloseConfirmOpen(false);
    } finally {
      setClosing(false);
    }
  }

  return (
    <>
      <Dialog
        labelledBy="hmcc-upload-card-title"
        className="hmcc-modal"
        onClose={requestClose}
        closeDisabled={working || closing}
      >
        <div className="hmcc-modal-header">
          <h2 id="hmcc-upload-card-title">Upload Card</h2>
          <button
            type="button"
            className="hmcc-button"
            onClick={requestClose}
            disabled={working || closing}
          >
            Close
          </button>
        </div>

        <div className="hmcc-upload-fields">
          <label className="hmcc-field">
            <span>Event</span>
            <select
              value={eventId}
              onChange={(event) => setEventId(event.target.value)}
              disabled={batchId !== null || working}
            >
              {writableEvents.length === 0 ? (
                <option value="">No events available for upload</option>
              ) : (
                writableEvents.map((ev) => (
                  <option key={ev.id} value={String(ev.id)}>
                    {ev.event_date} — {ev.display_name}
                  </option>
                ))
              )}
            </select>
            {writableEvents.length === 0 ? (
              <small className="hmcc-muted">No open events are accepting card uploads.</small>
            ) : null}
          </label>

          <label className="hmcc-field">
            <span>Card label</span>
            <input
              type="text"
              value={cardLabel}
              maxLength={80}
              placeholder="Camera A, Card 2…"
              onChange={(event) => setCardLabel(event.target.value)}
              disabled={batchId !== null || working}
            />
          </label>

          <label className="hmcc-field">
            <span>Clock offset (minutes)</span>
            <input
              type="number"
              step="any"
              value={offsetMinutes}
              onChange={(event) => setOffsetMinutes(event.target.value)}
              disabled={batchId !== null || working}
            />
            <small className="hmcc-muted">Sent to the server in seconds; added to capture times.</small>
          </label>
        </div>

        <div
          className="hmcc-dropzone"
          onDragOver={(event) => event.preventDefault()}
          onDrop={handleDrop}
        >
          <p>Drag and drop files here, or choose files from your copied card.</p>
          <p className="hmcc-muted">
            Accepted: JPEG/JPG, HEIC/HEIF, camera RAW (arw, cr2, cr3, nef, dng, raf, rw2, orf, pef,
            srw, raw), MP4/MOV.
          </p>
          <label htmlFor="hmcc-upload-files" className="hmcc-button">
            Choose files
          </label>
          <input
            id="hmcc-upload-files"
            type="file"
            multiple
            accept={ACCEPT_ATTR}
            onChange={(event) => {
              addFiles(event.target.files);
              event.target.value = '';
            }}
            disabled={working || closed}
          />
        </div>

        {error ? (
          <p className="hmcc-error" role="alert">
            {error}
          </p>
        ) : null}

        {queue.length > 0 ? (
          <ul className="hmcc-upload-queue" aria-label="Upload queue">
            {queue.map((entry) => (
              <li key={entry.id} className={`hmcc-queue-item hmcc-queue-${entry.status}`}>
                <span className="hmcc-queue-name">{entry.name}</span>
                <span className="hmcc-queue-status" aria-live="polite">
                  {statusLabel(entry)}
                </span>
                <span className="hmcc-queue-actions">
                  {entry.status === 'error' ? (
                    <button
                      type="button"
                      className="hmcc-button"
                      onClick={() => void handleRetry(entry)}
                      disabled={working || batchId === null}
                    >
                      Retry
                    </button>
                  ) : null}
                  {entry.status === 'error' || entry.status === 'invalid' ? (
                    <button
                      type="button"
                      className="hmcc-button"
                      onClick={() =>
                        setQueue((current) => current.filter((item) => item.id !== entry.id))
                      }
                      disabled={working}
                    >
                      Remove
                    </button>
                  ) : null}
                </span>
              </li>
            ))}
          </ul>
        ) : null}

        {closed ? (
          <p className="hmcc-upload-closed" role="status">
            Upload closed. This batch is now analyzing.
          </p>
        ) : null}

        <div className="hmcc-modal-actions">
          <button
            type="button"
            className="hmcc-button hmcc-button-primary"
            onClick={() => void handleUpload()}
            disabled={working || closed || !hasQueued}
          >
            {working ? 'Uploading…' : 'Upload files'}
          </button>
          <button
            type="button"
            className="hmcc-button"
            onClick={() => void handleCloseBatch()}
            disabled={!canClose || closing || working}
          >
            {closing ? 'Closing…' : 'Done uploading'}
          </button>
        </div>
      </Dialog>

      {closeConfirmOpen ? (
        <Dialog
          labelledBy="hmcc-upload-close-title"
          className="hmcc-modal hmcc-upload-close-modal"
          onClose={() => {
            if (!closing) {
              setCloseConfirmOpen(false);
            }
          }}
          closeDisabled={closing}
        >
          <div className="hmcc-modal-header">
            <h2 id="hmcc-upload-close-title">Batch is still open</h2>
            <button
              type="button"
              className="hmcc-button"
              onClick={() => setCloseConfirmOpen(false)}
              disabled={closing}
            >
              Close
            </button>
          </div>
          <p>
            This card batch has not been closed yet. Keep uploading and use Done uploading when
            finished, or close without finishing.
          </p>
          <p className="hmcc-muted">
            Closing without finishing closes the batch on the server with the files already uploaded
            so it can be analyzed. Any remaining files will not be uploaded.
          </p>
          {error ? (
            <p className="hmcc-error" role="alert">
              {error}
            </p>
          ) : null}
          <div className="hmcc-modal-actions">
            <button
              type="button"
              className="hmcc-button hmcc-button-primary"
              onClick={() => setCloseConfirmOpen(false)}
              disabled={closing}
            >
              Keep uploading
            </button>
            <button
              type="button"
              className="hmcc-button hmcc-button-danger"
              onClick={() => void confirmCloseWithoutFinishing()}
              disabled={closing || working}
            >
              {closing ? 'Closing…' : 'Close without finishing'}
            </button>
          </div>
        </Dialog>
      ) : null}
    </>
  );
}

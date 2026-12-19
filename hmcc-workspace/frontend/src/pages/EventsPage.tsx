import { useEffect, useState, type FormEvent } from 'react';
import { apiCall } from '../lib/api';
import { isEventWritableForUpload } from '../lib/events';
import type { BootstrapData, ReviewEvent } from '../lib/types';
import { useBootstrap } from '../hooks/useBootstrap';
import EventFinalizationActions from '../components/EventFinalizationActions';
import UploadCardModal from './UploadCardModal';

interface EventsPageProps {
  bootstrap?: BootstrapData | null;
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

export default function EventsPage({ bootstrap: bootstrapProp = null }: EventsPageProps) {
  const bootstrap = useBootstrap(bootstrapProp);

  const [events, setEvents] = useState<ReviewEvent[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);

  const [showNewEvent, setShowNewEvent] = useState(false);
  const [eventDate, setEventDate] = useState('');
  const [displayName, setDisplayName] = useState('');
  const [expectedCards, setExpectedCards] = useState('');
  const [creating, setCreating] = useState(false);
  const [createError, setCreateError] = useState<string | null>(null);
  const [modalEventId, setModalEventId] = useState<number | null>(null);
  const isLead = bootstrap?.capabilities.manage_events === true;
  const canUpload = bootstrap?.capabilities.review === true || isLead;
  const writableEvents = events.filter((ev) => isEventWritableForUpload(ev));

  useEffect(() => {
    if (modalEventId !== null && !canUpload) {
      setModalEventId(null);
    }
  }, [canUpload, modalEventId]);

  useEffect(() => {
    let cancelled = false;
    async function loadEvents() {
      setLoading(true);
      setError(null);
      try {
        const result = await apiCall<ReviewEvent[]>('review.events.list', {});
        if (cancelled) {
          return;
        }
        setEvents(Array.isArray(result) ? result : []);
      } catch (err) {
        if (cancelled) {
          return;
        }
        setEvents([]);
        setError(errorMessage(err, 'Could not load events.'));
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    }
    void loadEvents();
    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  async function handleCreateEvent(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (creating) {
      return;
    }
    setCreating(true);
    setCreateError(null);
    try {
      const payload: Record<string, unknown> = {
        event_date: eventDate,
        display_name: displayName,
      };
      if (expectedCards.trim() !== '') {
        payload.expected_cards = Number(expectedCards);
      }
      await apiCall<ReviewEvent>('review.events.create', payload);
      setShowNewEvent(false);
      setEventDate('');
      setDisplayName('');
      setExpectedCards('');
      setReloadKey((key) => key + 1);
    } catch (err) {
      setCreateError(errorMessage(err, 'Could not create the event.'));
    } finally {
      setCreating(false);
    }
  }

  return (
    <section className="hmcc-events" aria-labelledby="hmcc-events-heading">
      <div className="hmcc-library-heading-row">
        <div>
          <h1 id="hmcc-events-heading">Events</h1>
          <p className="hmcc-muted">Review events, upload captured cards and track review progress.</p>
        </div>
        {isLead ? (
          <button
            type="button"
            className="hmcc-button hmcc-button-primary"
            onClick={() => {
              setShowNewEvent((value) => !value);
              setCreateError(null);
            }}
          >
            {showNewEvent ? 'Cancel new event' : 'New Event'}
          </button>
        ) : null}
      </div>

      {isLead && showNewEvent ? (
        <form className="hmcc-new-event" onSubmit={handleCreateEvent} aria-label="New event">
          <label className="hmcc-field">
            <span>Event date</span>
            <input
              type="date"
              value={eventDate}
              onChange={(event) => setEventDate(event.target.value)}
              required
            />
          </label>
          <label className="hmcc-field">
            <span>Event name</span>
            <input
              type="text"
              value={displayName}
              maxLength={120}
              placeholder="Sunday Celebration"
              onChange={(event) => setDisplayName(event.target.value)}
              required
            />
          </label>
          <label className="hmcc-field">
            <span>Expected cards</span>
            <input
              type="number"
              min="1"
              value={expectedCards}
              onChange={(event) => setExpectedCards(event.target.value)}
              placeholder="Optional"
            />
          </label>
          {createError ? (
            <p className="hmcc-error" role="alert">
              {createError}
            </p>
          ) : null}
          <div className="hmcc-modal-actions">
            <button
              type="submit"
              className="hmcc-button hmcc-button-primary"
              disabled={creating}
            >
              {creating ? 'Creating…' : 'Create event'}
            </button>
          </div>
        </form>
      ) : null}

      {loading ? (
        <p className="hmcc-state" role="status">
          Loading events…
        </p>
      ) : error ? (
        <div className="hmcc-state hmcc-error" role="alert">
          <p>{error}</p>
          <button type="button" className="hmcc-button" onClick={() => setReloadKey((key) => key + 1)}>
            Try again
          </button>
        </div>
      ) : events.length === 0 ? (
        <div className="hmcc-empty">
          <h2>No events yet</h2>
          <p className="hmcc-muted">Create an event to start uploading card batches into review.</p>
        </div>
      ) : (
        <ul className="hmcc-events-list" aria-label="Events">
          {events.map((ev) => (
            <li key={ev.id} className="hmcc-event-card">
              <div className="hmcc-event-main">
                <h2 className="hmcc-event-title">{ev.display_name}</h2>
                <p className="hmcc-event-meta">
                  <span>{ev.event_date}</span>
                  <span className={`hmcc-status-badge hmcc-status-${ev.status}`}>{ev.status}</span>
                </p>
                <p className="hmcc-event-counts">
                  <span>
                    {ev.batch_count} {ev.batch_count === 1 ? 'card' : 'cards'}
                  </span>
                  <span>
                    {ev.item_count} {ev.item_count === 1 ? 'item' : 'items'}
                  </span>
                  <span>{ev.keep_count + ev.reject_count} reviewed</span>
                </p>
              </div>
              <div className="hmcc-event-actions">
                <a
                  className="hmcc-button hmcc-button-primary"
                  href={`#review/event/${ev.id}`}
                >
                  {ev.item_count > 0 || ev.keep_count + ev.reject_count > 0
                    ? 'Continue review'
                    : 'Review event'}
                </a>
                {canUpload && isEventWritableForUpload(ev) ? (
                  <button
                    type="button"
                    className="hmcc-button"
                    onClick={() => setModalEventId(ev.id)}
                  >
                    Upload card
                  </button>
                ) : null}
                <EventFinalizationActions
                  key={ev.id}
                  event={ev}
                  bootstrap={bootstrap}
                  onChanged={() => setReloadKey((key) => key + 1)}
                />
              </div>
            </li>
          ))}
        </ul>
      )}

      {modalEventId !== null && canUpload ? (
        <UploadCardModal
          events={writableEvents}
          initialEventId={modalEventId}
          onClose={() => setModalEventId(null)}
          onBatchClosed={() => setReloadKey((key) => key + 1)}
        />
      ) : null}
    </section>
  );
}

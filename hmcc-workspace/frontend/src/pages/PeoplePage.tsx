import { useEffect, useState, type FormEvent } from 'react';
import { apiCall } from '../lib/api';
import type {
  BootstrapData,
  FaceObservationSummary,
  PersonSuggestion,
  PersonSummary,
} from '../lib/types';
import { useBootstrap } from '../hooks/useBootstrap';

interface PeoplePageProps {
  bootstrap?: BootstrapData | null;
}

type DialogState =
  | { kind: 'approve'; cluster: PersonSuggestion }
  | { kind: 'assign'; cluster: PersonSuggestion }
  | { kind: 'split'; cluster: PersonSuggestion; observationIds: number[] }
  | { kind: 'ignore'; cluster: PersonSuggestion }
  | { kind: 'rename'; person: PersonSummary }
  | { kind: 'merge'; sourceId?: number };

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}

function countLabel(count: number, singular: string): string {
  return `${count} ${count === 1 ? singular : `${singular}s`}`;
}

function evidenceLabel(member: FaceObservationSummary): string {
  if (
    member.source === 'video_frame' &&
    typeof member.frame_time_seconds === 'number' &&
    Number.isFinite(member.frame_time_seconds)
  ) {
    return `Video frame at ${member.frame_time_seconds.toFixed(2)}s`;
  }
  return 'Photo';
}

function resourceLabel(member: FaceObservationSummary): string {
  return member.resource_title && member.resource_title.trim() !== ''
    ? member.resource_title
    : `asset ${member.resource_id}`;
}

interface PeopleDialogProps {
  dialog: DialogState;
  people: PersonSummary[];
  onClose: () => void;
  onSuccess: () => void;
}

function PeopleDialog({ dialog, people, onClose, onSuccess }: PeopleDialogProps) {
  const [name, setName] = useState(dialog.kind === 'rename' ? dialog.person.display_name : '');
  const [personId, setPersonId] = useState('');
  const [sourceId, setSourceId] = useState(
    dialog.kind === 'merge' && dialog.sourceId !== undefined ? String(dialog.sourceId) : '',
  );
  const [targetId, setTargetId] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const titles: Record<DialogState['kind'], string> = {
    approve: 'Approve as new person',
    assign: 'Assign to existing person',
    split: 'Split selected faces',
    ignore: 'Ignore cluster',
    rename: 'Rename person',
    merge: 'Merge people',
  };
  const title = titles[dialog.kind];

  const trimmedName = name.trim();
  const canSubmit = (() => {
    if (submitting) {
      return false;
    }
    switch (dialog.kind) {
      case 'approve':
      case 'rename':
        return trimmedName !== '';
      case 'assign':
        return personId !== '';
      case 'merge':
        return sourceId !== '' && targetId !== '' && sourceId !== targetId;
      case 'split':
        return dialog.observationIds.length > 0;
      case 'ignore':
        return true;
    }
  })();

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!canSubmit) {
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      switch (dialog.kind) {
        case 'approve':
          await apiCall('people.confirm', {
            cluster_id: dialog.cluster.id,
            display_name: trimmedName,
          });
          break;
        case 'assign':
          await apiCall('people.assign', {
            cluster_id: dialog.cluster.id,
            person_id: Number(personId),
          });
          break;
        case 'split':
          await apiCall('people.split', {
            cluster_id: dialog.cluster.id,
            observation_ids: dialog.observationIds,
          });
          break;
        case 'ignore':
          await apiCall('people.ignore', { cluster_id: dialog.cluster.id });
          break;
        case 'rename':
          await apiCall('people.rename', {
            person_id: dialog.person.id,
            display_name: trimmedName,
          });
          break;
        case 'merge':
          await apiCall('people.merge', {
            source_person_id: Number(sourceId),
            target_person_id: Number(targetId),
          });
          break;
      }
      onSuccess();
    } catch (err) {
      setError(errorMessage(err, 'The action could not be completed.'));
      setSubmitting(false);
    }
  }

  return (
    <div className="hmcc-modal-backdrop">
      <form
        className="hmcc-modal hmcc-people-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="hmcc-people-dialog-title"
        onSubmit={handleSubmit}
      >
        <div className="hmcc-modal-header">
          <h2 id="hmcc-people-dialog-title">{title}</h2>
        </div>

        {dialog.kind === 'approve' ? (
          <>
            <p className="hmcc-muted">
              Enter a name to confirm this suggested group as a named person. Nothing is written
              until you approve it.
            </p>
            <label className="hmcc-field" htmlFor="hmcc-approve-name">
              <span>Person name</span>
              <input
                id="hmcc-approve-name"
                type="text"
                maxLength={200}
                value={name}
                onChange={(event) => setName(event.target.value)}
                placeholder="Full name"
                autoFocus
                required
              />
            </label>
          </>
        ) : null}

        {dialog.kind === 'assign' ? (
          <>
            <p className="hmcc-muted">
              Assign this suggested group to an existing named person. No new person is created.
            </p>
            <label className="hmcc-field" htmlFor="hmcc-assign-person">
              <span>Existing person</span>
              <select
                id="hmcc-assign-person"
                value={personId}
                onChange={(event) => setPersonId(event.target.value)}
                required
              >
                <option value="">Select a person</option>
                {people.map((person) => (
                  <option key={person.id} value={String(person.id)}>
                    {person.display_name}
                  </option>
                ))}
              </select>
            </label>
          </>
        ) : null}

        {dialog.kind === 'split' ? (
          <p className="hmcc-muted">
            Move {countLabel(dialog.observationIds.length, 'selected face')} into a new suggested
            group. If this group is already named, the name is removed from assets that lose all
            of that person&apos;s confirmed faces.
          </p>
        ) : null}

        {dialog.kind === 'ignore' ? (
          <p className="hmcc-muted">
            Ignore this suggested group? No name or person field value will be written.
          </p>
        ) : null}

        {dialog.kind === 'rename' ? (
          <label className="hmcc-field" htmlFor="hmcc-rename-name">
            <span>New name</span>
            <input
              id="hmcc-rename-name"
              type="text"
              maxLength={200}
              value={name}
              onChange={(event) => setName(event.target.value)}
              autoFocus
              required
            />
          </label>
        ) : null}

        {dialog.kind === 'merge' ? (
          <>
            <p className="hmcc-muted">
              Move all confirmed faces and assets from the source person into the target person.
              The source person is retired.
            </p>
            <label className="hmcc-field" htmlFor="hmcc-merge-source">
              <span>Source person</span>
              <select
                id="hmcc-merge-source"
                value={sourceId}
                onChange={(event) => setSourceId(event.target.value)}
                required
              >
                <option value="">Select source person</option>
                {people.map((person) => (
                  <option key={person.id} value={String(person.id)}>
                    {person.display_name}
                  </option>
                ))}
              </select>
            </label>
            <label className="hmcc-field" htmlFor="hmcc-merge-target">
              <span>Target person</span>
              <select
                id="hmcc-merge-target"
                value={targetId}
                onChange={(event) => setTargetId(event.target.value)}
                required
              >
                <option value="">Select target person</option>
                {people.map((person) => (
                  <option key={person.id} value={String(person.id)}>
                    {person.display_name}
                  </option>
                ))}
              </select>
            </label>
          </>
        ) : null}

        {error ? (
          <p className="hmcc-error" role="alert">
            {error}
          </p>
        ) : null}

        <div className="hmcc-modal-actions">
          <button type="button" className="hmcc-button" onClick={onClose} disabled={submitting}>
            Cancel
          </button>
          <button type="submit" className="hmcc-button hmcc-button-primary" disabled={!canSubmit}>
            {submitting
              ? 'Working…'
              : dialog.kind === 'approve'
                ? 'Approve person'
                : dialog.kind === 'assign'
                  ? 'Assign person'
                  : dialog.kind === 'split'
                    ? 'Split faces'
                    : dialog.kind === 'ignore'
                      ? 'Ignore suggestion'
                      : dialog.kind === 'rename'
                        ? 'Save name'
                        : 'Merge people'}
          </button>
        </div>
      </form>
    </div>
  );
}

export default function PeoplePage({ bootstrap: bootstrapProp = null }: PeoplePageProps) {
  const bootstrap = useBootstrap(bootstrapProp);
  const canManage = bootstrap?.capabilities.people === true;

  const [people, setPeople] = useState<PersonSummary[]>([]);
  const [suggestions, setSuggestions] = useState<PersonSuggestion[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [dialog, setDialog] = useState<DialogState | null>(null);
  const [selectedFaces, setSelectedFaces] = useState<Record<number, number[]>>({});

  useEffect(() => {
    if (!canManage) {
      setLoading(false);
      return;
    }
    let cancelled = false;
    async function loadPeople() {
      setLoading(true);
      setError(null);
      try {
        const [peopleResult, suggestionResult] = await Promise.all([
          apiCall<PersonSummary[]>('people.list', {}),
          apiCall<PersonSuggestion[]>('people.suggestions', {}),
        ]);
        if (cancelled) {
          return;
        }
        setPeople(Array.isArray(peopleResult) ? peopleResult : []);
        setSuggestions(Array.isArray(suggestionResult) ? suggestionResult : []);
      } catch (err) {
        if (cancelled) {
          return;
        }
        setPeople([]);
        setSuggestions([]);
        setError(errorMessage(err, 'Could not load people.'));
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    }
    void loadPeople();
    return () => {
      cancelled = true;
    };
  }, [canManage, reloadKey]);

  if (!canManage) {
    return (
      <section className="hmcc-people" aria-labelledby="hmcc-people-heading">
        <div className="hmcc-library-heading-row">
          <div>
            <h1 id="hmcc-people-heading">People</h1>
            <p className="hmcc-muted">Named people and suggested face groups.</p>
          </div>
        </div>
        <div className="hmcc-empty">
          <p className="hmcc-muted" role="status">
            People management is not available for your account.
          </p>
        </div>
      </section>
    );
  }

  function toggleFace(clusterId: number, observationId: number) {
    setSelectedFaces((current) => {
      const existing = current[clusterId] ?? [];
      const next = existing.includes(observationId)
        ? existing.filter((id) => id !== observationId)
        : [...existing, observationId];
      return { ...current, [clusterId]: next };
    });
  }

  function handleSuccess() {
    setDialog(null);
    setSelectedFaces({});
    setReloadKey((key) => key + 1);
  }

  return (
    <section className="hmcc-people" aria-labelledby="hmcc-people-heading">
      <div className="hmcc-library-heading-row">
        <div>
          <h1 id="hmcc-people-heading">People</h1>
          <p className="hmcc-muted">
            Review suggested face groups and confirm names only when a person explicitly approves
            them.
          </p>
        </div>
      </div>

      {loading ? (
        <p className="hmcc-state" role="status">
          Loading people…
        </p>
      ) : error ? (
        <div className="hmcc-state hmcc-error" role="alert">
          <p>{error}</p>
          <button
            type="button"
            className="hmcc-button"
            onClick={() => setReloadKey((key) => key + 1)}
          >
            Try again
          </button>
        </div>
      ) : (
        <>
          <section className="hmcc-people-section" aria-labelledby="hmcc-named-people-heading">
            <div className="hmcc-people-section-header">
              <div>
                <h2 id="hmcc-named-people-heading">Named People</h2>
                <p className="hmcc-muted">
                  Confirmed people whose names are written to the person field.
                </p>
              </div>
              <button
                type="button"
                className="hmcc-button"
                disabled={people.length < 2}
                onClick={() => setDialog({ kind: 'merge' })}
              >
                Merge people
              </button>
            </div>

            {people.length === 0 ? (
              <div className="hmcc-empty">
                <h3>No named people yet</h3>
                <p className="hmcc-muted">
                  Approve a suggested group below to create the first named person.
                </p>
              </div>
            ) : (
              <ul className="hmcc-people-grid" aria-label="Named people">
                {people.map((person) => (
                  <li key={person.id} className="hmcc-person-card">
                    <div className="hmcc-person-cover">
                      {person.cover_url ? (
                        <img src={person.cover_url} alt={`${person.display_name} cover`} loading="lazy" />
                      ) : (
                        <span aria-hidden="true">{person.display_name.slice(0, 1)}</span>
                      )}
                    </div>
                    <div className="hmcc-person-body">
                      <h3 className="hmcc-person-name">{person.display_name}</h3>
                      <p className="hmcc-person-meta">
                        <span>{countLabel(person.face_count, 'face')}</span>
                        <span>{countLabel(person.asset_count, 'asset')}</span>
                      </p>
                      <div className="hmcc-person-actions">
                        <button
                          type="button"
                          className="hmcc-button hmcc-button-small"
                          onClick={() => setDialog({ kind: 'rename', person })}
                        >
                          Rename
                        </button>
                        <button
                          type="button"
                          className="hmcc-button hmcc-button-small"
                          onClick={() => setDialog({ kind: 'merge', sourceId: person.id })}
                        >
                          Merge
                        </button>
                      </div>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className="hmcc-people-section" aria-labelledby="hmcc-suggested-groups-heading">
            <div className="hmcc-people-section-header">
              <div>
                <h2 id="hmcc-suggested-groups-heading">Suggested Groups</h2>
                <p className="hmcc-muted">
                  Unnamed candidate groups. Review the face evidence before approving, assigning,
                  splitting or ignoring.
                </p>
              </div>
            </div>

            {suggestions.length === 0 ? (
              <div className="hmcc-empty">
                <h3>No suggested groups</h3>
                <p className="hmcc-muted">
                  New face suggestions will appear here after face analysis runs.
                </p>
              </div>
            ) : (
              <ul className="hmcc-suggestion-list" aria-label="Suggested groups">
                {suggestions.map((suggestion) => {
                  const selected = selectedFaces[suggestion.id] ?? [];
                  return (
                    <li
                      key={suggestion.id}
                      className="hmcc-suggestion-card"
                      data-testid={`suggestion-${suggestion.id}`}
                    >
                      <div className="hmcc-suggestion-header">
                        <div>
                          <h3>Suggested group #{suggestion.id}</h3>
                          <p className="hmcc-suggestion-meta">
                            <span>{countLabel(suggestion.face_count, 'face')}</span>
                            <span>{countLabel(suggestion.asset_count, 'asset')}</span>
                          </p>
                          {suggestion.suggested_person_name ? (
                            <p className="hmcc-suggestion-hint">
                              Looks like {suggestion.suggested_person_name}
                            </p>
                          ) : null}
                        </div>
                      </div>

                      <ul className="hmcc-face-grid" aria-label={`Faces in suggestion ${suggestion.id}`}>
                        {suggestion.members.map((member) => {
                          const checked = selected.includes(member.id);
                          return (
                            <li
                              key={member.id}
                              className={`hmcc-face-evidence${checked ? ' hmcc-face-evidence-selected' : ''}`}
                            >
                              <label className="hmcc-face-select">
                                <input
                                  type="checkbox"
                                  checked={checked}
                                  aria-label={`Select face ${member.id}`}
                                  onChange={() => toggleFace(suggestion.id, member.id)}
                                />
                                <span className="hmcc-face-crop">
                                  {member.crop_url ? (
                                    <img
                                      src={member.crop_url}
                                      alt={`Face on ${resourceLabel(member)}`}
                                      loading="lazy"
                                    />
                                  ) : (
                                    <span className="hmcc-face-placeholder" aria-hidden="true">
                                      ?
                                    </span>
                                  )}
                                </span>
                              </label>
                              <p className="hmcc-face-caption">{evidenceLabel(member)}</p>
                              <p className="hmcc-face-source">{resourceLabel(member)}</p>
                            </li>
                          );
                        })}
                      </ul>

                      <div className="hmcc-suggestion-actions">
                        <button
                          type="button"
                          className="hmcc-button hmcc-button-primary"
                          onClick={() => setDialog({ kind: 'approve', cluster: suggestion })}
                        >
                          Approve as new person
                        </button>
                        <button
                          type="button"
                          className="hmcc-button"
                          disabled={people.length === 0}
                          onClick={() => setDialog({ kind: 'assign', cluster: suggestion })}
                        >
                          Assign to existing person
                        </button>
                        <button
                          type="button"
                          className="hmcc-button"
                          disabled={selected.length === 0}
                          onClick={() =>
                            setDialog({ kind: 'split', cluster: suggestion, observationIds: selected })
                          }
                        >
                          Split selected faces
                        </button>
                        <button
                          type="button"
                          className="hmcc-button"
                          onClick={() => setDialog({ kind: 'ignore', cluster: suggestion })}
                        >
                          Ignore cluster
                        </button>
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </section>
        </>
      )}

      {dialog ? (
        <PeopleDialog
          key={
            dialog.kind === 'rename'
              ? `rename-${dialog.person.id}`
              : dialog.kind === 'merge'
                ? `merge-${dialog.sourceId ?? 'any'}`
                : `${dialog.kind}-${dialog.cluster.id}`
          }
          dialog={dialog}
          people={people}
          onClose={() => setDialog(null)}
          onSuccess={handleSuccess}
        />
      ) : null}
    </section>
  );
}

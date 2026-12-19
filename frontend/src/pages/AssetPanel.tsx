import { useEffect, useState, type FormEvent } from 'react';
import { apiCall } from '../lib/api';
import type { AssetDetail, UpdateMetaPatch } from '../lib/types';

export const ACTION_LABELS = [
  'smiling',
  'praying',
  'laughing',
  'communion',
  'running',
  'preaching',
  'baptism',
  'worship',
  'talking',
  'chatting',
] as const;

interface AssetPanelProps {
  asset: AssetDetail | null;
  loading: boolean;
  error: string | null;
  onClose: () => void;
  onUpdated: (asset: AssetDetail) => void;
}

function parsePeople(value: string): string[] {
  const seen = new Set<string>();
  for (const part of value.split(',')) {
    const name = part.trim();
    if (name) {
      seen.add(name);
    }
  }
  return Array.from(seen);
}

function sameList(a: string[], b: string[]): boolean {
  if (a.length !== b.length) {
    return false;
  }
  const sortedA = [...a].sort();
  const sortedB = [...b].sort();
  return sortedA.every((value, index) => value === sortedB[index]);
}

export default function AssetPanel({ asset, loading, error, onClose, onUpdated }: AssetPanelProps) {
  const [editing, setEditing] = useState(false);
  const [titleDraft, setTitleDraft] = useState('');
  const [actionsDraft, setActionsDraft] = useState<string[]>([]);
  const [peopleDraft, setPeopleDraft] = useState('');
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);

  const assetRef = asset?.ref ?? null;
  const assetTitle = asset?.title ?? '';
  const assetActions = asset?.actions ?? [];
  const assetPeople = asset?.people ?? [];

  useEffect(() => {
    setTitleDraft(assetTitle);
    setActionsDraft(assetActions);
    setPeopleDraft(assetPeople.join(', '));
    setEditing(false);
    setSaveError(null);
    // Reset drafts whenever a different/updated asset arrives.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [assetRef, assetTitle, assetActions.join('\u0000'), assetPeople.join('\u0000')]);

  if (loading) {
    return (
      <aside className="hmcc-asset-panel" aria-label="Asset details">
        <p className="hmcc-asset-state">Loading asset…</p>
      </aside>
    );
  }

  if (error) {
    return (
      <aside className="hmcc-asset-panel" aria-label="Asset details">
        <button type="button" className="hmcc-panel-close" onClick={onClose}>
          Close
        </button>
        <p className="hmcc-asset-state hmcc-error" role="alert">
          {error}
        </p>
      </aside>
    );
  }

  if (!asset) {
    return null;
  }

  const editable = new Set(asset.editable_fields);
  const canEdit = asset.can_edit;

  function toggleAction(label: string) {
    setActionsDraft((current) =>
      current.includes(label)
        ? current.filter((entry) => entry !== label)
        : [...current, label],
    );
  }

  async function handleSave(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!asset) {
      return;
    }

    const patch: UpdateMetaPatch = {};

    if (editable.has('title')) {
      const nextTitle = titleDraft.trim();
      if (nextTitle !== asset.title) {
        patch.title = nextTitle;
      }
    }
    if (editable.has('actions') && !sameList(actionsDraft, asset.actions)) {
      patch.actions = [...actionsDraft].sort();
    }
    if (editable.has('people')) {
      const nextPeople = parsePeople(peopleDraft);
      if (!sameList(nextPeople, asset.people)) {
        patch.people = [...nextPeople].sort();
      }
    }

    if (Object.keys(patch).length === 0) {
      setEditing(false);
      return;
    }

    setSaving(true);
    setSaveError(null);
    try {
      const updated = await apiCall<AssetDetail>('library.update_meta', {
        ref: asset.ref,
        patch,
      });
      onUpdated(updated);
      setEditing(false);
    } catch (err) {
      setSaveError(err instanceof Error ? err.message : 'Could not save changes.');
    } finally {
      setSaving(false);
    }
  }

  return (
    <aside className="hmcc-asset-panel" aria-label="Asset details">
      <div className="hmcc-asset-panel-header">
        <span className="hmcc-asset-ref">Asset #{asset.ref}</span>
        <button type="button" className="hmcc-panel-close" onClick={onClose}>
          Close
        </button>
      </div>

      <div className="hmcc-asset-preview-wrap">
        {asset.media_type === 'video' ? (
          <video
            className="hmcc-asset-preview"
            controls
            src={asset.preview_url}
            aria-label={asset.title || `Asset ${asset.ref}`}
          />
        ) : asset.media_type === 'image' ? (
          <img
            className="hmcc-asset-preview"
            src={asset.preview_url}
            alt={asset.title || `Asset ${asset.ref}`}
          />
        ) : (
          <div className="hmcc-asset-preview hmcc-asset-preview-file">
            <span>{asset.media_type}</span>
          </div>
        )}
      </div>

      <div className="hmcc-asset-body">
        {editing ? (
          <form className="hmcc-edit-form" onSubmit={handleSave}>
            {editable.has('title') ? (
              <div className="hmcc-field">
                <label htmlFor="hmcc-edit-title">Title</label>
                <input
                  id="hmcc-edit-title"
                  type="text"
                  value={titleDraft}
                  onChange={(event) => setTitleDraft(event.target.value)}
                />
              </div>
            ) : null}

            {editable.has('actions') ? (
              <fieldset className="hmcc-field">
                <legend>Actions</legend>
                <div className="hmcc-action-options">
                  {ACTION_LABELS.map((label) => (
                    <label key={label} className="hmcc-checkbox">
                      <input
                        type="checkbox"
                        checked={actionsDraft.includes(label)}
                        onChange={() => toggleAction(label)}
                      />
                      <span>{label}</span>
                    </label>
                  ))}
                </div>
              </fieldset>
            ) : null}

            {editable.has('people') ? (
              <div className="hmcc-field">
                <label htmlFor="hmcc-edit-people">People</label>
                <input
                  id="hmcc-edit-people"
                  type="text"
                  value={peopleDraft}
                  onChange={(event) => setPeopleDraft(event.target.value)}
                  placeholder="Comma-separated existing people"
                />
              </div>
            ) : null}

            {saveError ? (
              <p className="hmcc-error" role="alert">
                {saveError}
              </p>
            ) : null}

            <div className="hmcc-form-actions">
              <button type="submit" className="hmcc-button hmcc-button-primary" disabled={saving}>
                {saving ? 'Saving…' : 'Save'}
              </button>
              <button
                type="button"
                className="hmcc-button"
                onClick={() => setEditing(false)}
                disabled={saving}
              >
                Cancel
              </button>
            </div>
          </form>
        ) : (
          <>
            <div className="hmcc-asset-title-row">
              <h2 id="hmcc-asset-heading">{asset.title || `Asset #${asset.ref}`}</h2>
              {canEdit ? (
                <button
                  type="button"
                  className="hmcc-button"
                  onClick={() => {
                    setTitleDraft(asset.title);
                    setActionsDraft(asset.actions);
                    setPeopleDraft(asset.people.join(', '));
                    setSaveError(null);
                    setEditing(true);
                  }}
                >
                  Edit
                </button>
              ) : null}
            </div>

            {asset.description ? (
              <p className="hmcc-asset-description">{asset.description}</p>
            ) : null}

            <dl className="hmcc-asset-meta">
              <div>
                <dt>Type</dt>
                <dd>{asset.media_type}</dd>
              </div>
              {asset.event_name ? (
                <div>
                  <dt>Event</dt>
                  <dd>{asset.event_name}</dd>
                </div>
              ) : null}
            </dl>

            <div className="hmcc-tag-section">
              <h3>People</h3>
              {asset.people.length > 0 ? (
                <ul className="hmcc-chips" aria-label="People tags">
                  {asset.people.map((person) => (
                    <li key={person} className="hmcc-chip">
                      {person}
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="hmcc-muted">No people tagged.</p>
              )}
            </div>

            <div className="hmcc-tag-section">
              <h3>Actions</h3>
              {asset.actions.length > 0 ? (
                <ul className="hmcc-chips" aria-label="Action tags">
                  {asset.actions.map((action) => (
                    <li key={action} className="hmcc-chip hmcc-chip-action">
                      {action}
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="hmcc-muted">No actions tagged.</p>
              )}
            </div>

            <div className="hmcc-asset-links">
              <a className="hmcc-button hmcc-button-primary" href={asset.download_url}>
                Download
              </a>
              <a className="hmcc-button" href={asset.native_url} target="_blank" rel="noreferrer">
                Open in ResourceSpace
              </a>
            </div>
          </>
        )}
      </div>
    </aside>
  );
}

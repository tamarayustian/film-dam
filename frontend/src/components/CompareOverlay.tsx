import { useEffect } from 'react';
import { flagLabel, isItemDeferred, itemDisplayTitle, reviewStateLabel } from './ReviewGrid';
import type { ReviewItem } from '../lib/types';

interface OverlayEntry {
  key: string;
  resourceId: number;
  title: string;
  originalFilename: string;
  capturedAt: string | null;
  cardLabel: string;
  reviewState: string;
  deferred: boolean;
  canDecide: boolean;
  mediaType: string;
  thumbUrl: string;
  previewUrl: string;
  flags: string[];
  readOnlyPeer: boolean;
}

export interface CompareOverlayProps {
  primary: ReviewItem;
  mode?: 'compare' | 'preview';
  onClose: () => void;
}

export default function CompareOverlay({ primary, mode = 'compare', onClose }: CompareOverlayProps) {
  useEffect(() => {
    function handleKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') {
        event.preventDefault();
        onClose();
      }
    }
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [onClose]);

  const entries: OverlayEntry[] = [
    {
      key: `item-${primary.resource_id}`,
      resourceId: primary.resource_id,
      title: itemDisplayTitle(primary),
      originalFilename: primary.original_filename,
      capturedAt: primary.captured_at,
      cardLabel: primary.card_label,
      reviewState: primary.review_state,
      deferred: isItemDeferred(primary),
      canDecide: primary.can_decide,
      mediaType: primary.media_type,
      thumbUrl: primary.thumb_url,
      previewUrl: primary.preview_url,
      flags: primary.flags,
      readOnlyPeer: false,
    },
  ];

  if (mode === 'compare') {
    for (const peer of primary.duplicate_peers) {
      entries.push({
        key: `peer-${peer.resource_id}`,
        resourceId: peer.resource_id,
        title: itemDisplayTitle(peer),
        originalFilename: peer.original_filename ?? '',
        capturedAt: peer.captured_at,
        cardLabel: peer.card_label,
        reviewState: peer.review_state,
        deferred: isItemDeferred(peer),
        canDecide: peer.can_decide,
        mediaType: peer.media_type,
        thumbUrl: peer.thumb_url,
        previewUrl: peer.preview_url,
        flags: peer.flags,
        readOnlyPeer: !peer.can_decide,
      });
    }
  }

  const headingId = `hmcc-${mode}-title`;
  const titleText = mode === 'compare' ? 'Compare similar items' : 'Preview';
  const overlayTestId = mode === 'compare' ? 'compare-overlay' : 'preview-overlay';

  return (
    <div className="hmcc-overlay-backdrop" role="presentation">
      <div
        className="hmcc-overlay"
        role="dialog"
        aria-modal="true"
        aria-labelledby={headingId}
        data-testid={overlayTestId}
      >
        <div className="hmcc-overlay-header">
          <div>
            <h2 id={headingId}>{titleText}</h2>
            {mode === 'compare' ? (
              <p className="hmcc-muted">
                {entries.length} {entries.length === 1 ? 'item' : 'items'} in this candidate group
                {primary.duplicate_similarity != null
                  ? ` · Similarity ${Math.round(primary.duplicate_similarity * 100)}%`
                  : ''}
                {' · '}No keeper is selected automatically.
              </p>
            ) : (
              <p className="hmcc-muted">Larger view of the selected item.</p>
            )}
          </div>
          <button type="button" className="hmcc-button" onClick={onClose} aria-label="Close" autoFocus>
            Close
          </button>
        </div>

        <div
          className={`hmcc-overlay-grid${entries.length === 1 ? ' hmcc-overlay-grid-single' : ''}`}
          data-testid="compare-items"
        >
          {entries.map((entry) => (
            <article
              key={entry.key}
              className={`hmcc-compare-item${entry.readOnlyPeer ? ' hmcc-compare-item-readonly' : ''}`}
              data-testid={`compare-item-${entry.resourceId}`}
            >
              <div className="hmcc-compare-media">
                {entry.mediaType === 'video' && entry.previewUrl ? (
                  <video
                    controls
                    muted
                    playsInline
                    preload="metadata"
                    poster={entry.thumbUrl || undefined}
                    src={entry.previewUrl}
                    aria-label={`Video preview for ${entry.title}`}
                  />
                ) : entry.previewUrl || entry.thumbUrl ? (
                  <img
                    src={entry.previewUrl || entry.thumbUrl}
                    alt={entry.title}
                  />
                ) : (
                  <div className="hmcc-review-media-fallback">{entry.mediaType || 'media'}</div>
                )}
              </div>
              <div className="hmcc-compare-body">
                <div className="hmcc-compare-title-row">
                  <h3>{entry.title}</h3>
                  <span className={`hmcc-review-state hmcc-review-state-${entry.reviewState}`}>
                    {reviewStateLabel(entry.reviewState)}
                  </span>
                </div>
                <dl className="hmcc-compare-meta">
                  <div>
                    <dt>Captured</dt>
                    <dd>{entry.capturedAt || 'No capture time'}</dd>
                  </div>
                  <div>
                    <dt>Batch</dt>
                    <dd>{entry.cardLabel || 'Unknown batch'}</dd>
                  </div>
                  <div>
                    <dt>File</dt>
                    <dd>{entry.originalFilename || 'Unknown file'}</dd>
                  </div>
                  {entry.deferred ? (
                    <div>
                      <dt>Bookmark</dt>
                      <dd>Deferred</dd>
                    </div>
                  ) : null}
                </dl>
                {entry.flags.length > 0 || entry.readOnlyPeer ? (
                  <div className="hmcc-compare-hints">
                    {entry.flags.length > 0 ? (
                      <ul className="hmcc-review-flags" aria-label="Review hints">
                        {entry.flags.map((flag) => (
                          <li
                            key={flag}
                            className={`hmcc-review-flag${
                              flag.startsWith('video_') ? ' hmcc-review-flag-video' : ''
                            }`}
                          >
                            {flagLabel(flag)}
                          </li>
                        ))}
                      </ul>
                    ) : null}
                    {!entry.canDecide ? (
                      <span className="hmcc-compare-readonly">
                        {entry.readOnlyPeer ? "Read-only — another reviewer's batch" : 'Read-only'}
                      </span>
                    ) : null}
                  </div>
                ) : null}
              </div>
            </article>
          ))}
        </div>
      </div>
    </div>
  );
}

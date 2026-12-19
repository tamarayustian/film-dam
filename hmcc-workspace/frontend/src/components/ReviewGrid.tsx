import type { ReviewItem } from '../lib/types';

export const FLAG_LABELS: Record<string, string> = {
  blur_review: 'Possibly blurry',
  exposure_clipped_highlights: 'Highlights clipped',
  exposure_clipped_shadows: 'Shadows clipped',
  exposure_bright: 'Bright exposure',
  exposure_dark: 'Dark exposure',
  video_vertical: 'Vertical video',
  video_orientation: 'Vertical video',
  video_under_length: 'Video too short',
  video_short: 'Video too short',
  video_over_length: 'Video too long',
  video_long: 'Video too long',
  video_low_sharpness: 'Soft video',
  video_high_motion: 'High motion',
  blur: 'Possibly blurry',
  original_unavailable: 'Original unavailable',
  video_unreadable: 'Video unreadable',
  missing_time: 'Missing time',
  time_fallback_create_date: 'Estimated capture time',
  preview_unavailable: 'Preview unavailable',
  preview_low_res: 'Low-resolution preview',
  sharpness_low: 'Soft focus',
  high_motion: 'High motion',
  analysis_failed: 'Analysis failed',
};

export function flagLabel(flag: string): string {
  const mapped = FLAG_LABELS[flag];
  if (mapped) {
    return mapped;
  }
  return flag
    .split('_')
    .filter(Boolean)
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ');
}

export function reviewStateLabel(state: string): string {
  switch (state) {
    case 'pending':
      return 'Pending';
    case 'keep':
      return 'Keep';
    case 'reject':
      return 'Reject';
    default:
      return state ? state.charAt(0).toUpperCase() + state.slice(1) : 'Pending';
  }
}

export function isItemDeferred(item: { deferred: boolean | number | string | null | undefined }): boolean {
  return item.deferred === true || item.deferred === 1 || item.deferred === '1' || item.deferred === 'true';
}

export function itemDisplayTitle(item: { title?: string; original_filename?: string; resource_id: number }): string {
  const title = (item.title ?? '').trim();
  if (title) {
    return title;
  }
  const filename = (item.original_filename ?? '').trim();
  if (filename) {
    return filename;
  }
  return `Asset #${item.resource_id}`;
}

export interface ReviewGridProps {
  items: ReviewItem[];
  selectedResourceId: number | null;
  onSelect: (item: ReviewItem) => void;
}

export default function ReviewGrid({ items, selectedResourceId, onSelect }: ReviewGridProps) {
  return (
    <ul className="hmcc-review-grid" role="list" aria-label="Review items">
      {items.map((item) => {
        const title = itemDisplayTitle(item);
        const selected = item.resource_id === selectedResourceId;
        const deferred = isItemDeferred(item);
        const hasDuplicateGroup = item.duplicate_group_id != null;
        const groupSize = item.duplicate_group_size || item.duplicate_peers.length + 1;
        const isVideo = item.media_type === 'video';
        const hintFlags = [...item.flags];
        if (item.analysis_state === 'failed' && !hintFlags.includes('analysis_failed')) {
          hintFlags.push('analysis_failed');
        }
        return (
          <li
            key={item.id ?? item.resource_id}
            className={`hmcc-review-item${selected ? ' hmcc-review-item-selected' : ''}${
              item.review_state === 'reject' ? ' hmcc-review-item-rejected' : ''
            }`}
            data-testid={`review-item-${item.resource_id}`}
            data-resource-id={item.resource_id}
            data-review-state={item.review_state}
          >
            <article className="hmcc-review-card" aria-label={title}>
              <div className="hmcc-review-card-media">
                {isVideo && item.preview_url ? (
                  <video
                    className="hmcc-review-media"
                    controls
                    muted
                    playsInline
                    preload="metadata"
                    poster={item.thumb_url || undefined}
                    src={item.preview_url}
                    aria-label={`Video preview for ${title}`}
                  />
                ) : item.thumb_url || item.preview_url ? (
                  <img
                    className="hmcc-review-media"
                    src={item.thumb_url || item.preview_url}
                    alt={title}
                    loading="lazy"
                  />
                ) : (
                  <div className="hmcc-review-media-fallback">{item.media_type || 'media'}</div>
                )}
                <div className="hmcc-review-card-badges">
                  <span className={`hmcc-review-state hmcc-review-state-${item.review_state}`}>
                    {reviewStateLabel(item.review_state)}
                  </span>
                  {deferred ? <span className="hmcc-review-deferred">Deferred</span> : null}
                  {hasDuplicateGroup ? (
                    <span className="hmcc-review-duplicate">Duplicate group ({groupSize})</span>
                  ) : null}
                </div>
              </div>
              <div className="hmcc-review-card-body">
                <button
                  type="button"
                  className="hmcc-review-select"
                  onClick={() => onSelect(item)}
                  aria-pressed={selected}
                  aria-label={`Select ${title}`}
                >
                  <span className="hmcc-review-title">{title}</span>
                  <span className="hmcc-review-filename">{item.original_filename}</span>
                </button>
                <p className="hmcc-review-meta">
                  <span>{item.captured_at || 'No capture time'}</span>
                  <span>{item.card_label || 'Unknown batch'}</span>
                </p>
                {hintFlags.length > 0 ? (
                  <ul className="hmcc-review-flags" aria-label="Review hints">
                    {hintFlags.map((flag) => (
                      <li
                        key={flag}
                        className={`hmcc-review-flag${
                          flag.startsWith('video_') ? ' hmcc-review-flag-video' : ''
                        }${flag === 'missing_time' ? ' hmcc-review-flag-time' : ''}`}
                      >
                        {flag === 'analysis_failed' ? 'Analysis failed' : flagLabel(flag)}
                      </li>
                    ))}
                  </ul>
                ) : null}
              </div>
            </article>
          </li>
        );
      })}
    </ul>
  );
}

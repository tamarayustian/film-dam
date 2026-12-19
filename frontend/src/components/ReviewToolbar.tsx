import type { ReviewCounts, ReviewEvent, ReviewItem, ReviewProgress, ReviewReason } from '../lib/types';
import { isItemDeferred } from './ReviewGrid';

export type ReviewFilterId =
  | 'all'
  | 'unreviewed'
  | 'deferred'
  | 'duplicates'
  | 'quality'
  | 'video'
  | 'missing_time';

export interface ReviewFilterOption {
  id: ReviewFilterId;
  label: string;
  filters: Record<string, unknown>;
}

export const REVIEW_FILTERS: ReviewFilterOption[] = [
  { id: 'all', label: 'All', filters: {} },
  { id: 'unreviewed', label: 'Unreviewed', filters: { review_state: 'pending' } },
  { id: 'deferred', label: 'Deferred', filters: { deferred: true } },
  { id: 'duplicates', label: 'Duplicate groups', filters: { duplicate_only: true } },
  { id: 'quality', label: 'Quality flags', filters: { quality_flags: true } },
  { id: 'video', label: 'Video issues', filters: { video_issues: true } },
  { id: 'missing_time', label: 'Missing time', filters: { missing_time: true } },
];

export const REVIEW_REASONS: Array<{ value: ReviewReason; label: string }> = [
  { value: 'blurry', label: 'Blurry' },
  { value: 'duplicate', label: 'Duplicate' },
  { value: 'subject unclear', label: 'Subject unclear' },
  { value: 'technical', label: 'Technical' },
  { value: 'other', label: 'Other' },
];

export function batchStatusLabel(status: string): string {
  switch (status) {
    case 'uploading':
      return 'Uploading';
    case 'analyzing':
      return 'Analyzing';
    case 'ready':
      return 'Ready to review';
    case 'in_review':
      return 'In review';
    case 'reviewed':
      return 'Reviewed';
    case 'void':
      return 'Void';
    default:
      return status ? status.replace(/_/g, ' ') : 'Unknown';
  }
}

export interface ReviewToolbarProps {
  events: ReviewEvent[];
  selectedEventId: number | null;
  onEventChange: (eventId: number | null) => void;
  selectedBatchLabel?: string | null;
  selectedBatchStatus?: string | null;
  counts: ReviewCounts;
  progress: ReviewProgress;
  activeFilter: ReviewFilterId;
  onFilterChange: (filter: ReviewFilterId) => void;
  selectedItem: ReviewItem | null;
  saving: boolean;
  reason: ReviewReason | '';
  onReasonChange: (reason: ReviewReason | '') => void;
  onKeep: () => void;
  onReject: () => void;
  onDefer: () => void;
  onUndo: () => void;
  onPreview: () => void;
  onCompare: () => void;
  onOpenUpload: () => void;
  uploadDisabled?: boolean;
  uploadDisabledReason?: string;
  onComplete: () => void;
  completeDisabled: boolean;
  completeDisabledReason?: string;
  completing: boolean;
}

export default function ReviewToolbar({
  events,
  selectedEventId,
  onEventChange,
  selectedBatchLabel,
  selectedBatchStatus,
  counts,
  progress,
  activeFilter,
  onFilterChange,
  selectedItem,
  saving,
  reason,
  onReasonChange,
  onKeep,
  onReject,
  onDefer,
  onUndo,
  onPreview,
  onCompare,
  onOpenUpload,
  uploadDisabled = false,
  uploadDisabledReason,
  onComplete,
  completeDisabled,
  completeDisabledReason,
  completing,
}: ReviewToolbarProps) {
  const showDecisionControls = selectedItem !== null && selectedItem.can_decide;
  const selectedDeferred = selectedItem ? isItemDeferred(selectedItem) : false;
  const percent = Math.max(0, Math.min(100, progress.percent));
  const selectedEventInList = selectedEventId == null || events.some((event) => event.id === selectedEventId);

  return (
    <header className="hmcc-review-header">
      <div className="hmcc-review-heading-row">
        <div>
          <h1 id="hmcc-review-heading">Review</h1>
          <p className="hmcc-muted">
            Cull each capture: keep, reject, or defer with a clear decision trail.
          </p>
          {selectedBatchLabel ? (
            <p className="hmcc-review-batch-context">
              <span className="hmcc-muted">Current batch:</span>{' '}
              <strong>{selectedBatchLabel}</strong>
              {selectedBatchStatus ? (
                <span className="hmcc-batch-status" data-status={selectedBatchStatus}>
                  {batchStatusLabel(selectedBatchStatus)}
                </span>
              ) : null}
            </p>
          ) : (
            <p className="hmcc-review-batch-context hmcc-muted">
              Viewing all batches. Select a batch to complete its review.
            </p>
          )}
        </div>
        <div className="hmcc-review-header-actions">
          <label className="hmcc-field hmcc-review-event-select">
            <span>Event</span>
            <select
              aria-label="Event"
              value={selectedEventId == null ? '' : String(selectedEventId)}
              onChange={(event) => {
                const value = event.target.value;
                onEventChange(value === '' ? null : Number(value));
              }}
            >
              {events.length === 0 ? <option value="">No events available</option> : null}
              {!selectedEventInList && selectedEventId != null ? (
                <option value={String(selectedEventId)}>Event #{selectedEventId}</option>
              ) : null}
              {events.map((event) => (
                <option key={event.id} value={String(event.id)}>
                  {event.event_date} — {event.display_name}
                </option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="hmcc-button"
            aria-label="Upload card"
            onClick={onOpenUpload}
            disabled={events.length === 0 || uploadDisabled}
            title={uploadDisabled ? uploadDisabledReason : undefined}
          >
            Upload card
          </button>
        </div>
      </div>

      <div className="hmcc-review-progress" data-testid="review-progress" aria-label="Review progress">
        <div className="hmcc-review-progress-head">
          <strong>{percent}% reviewed</strong>
          <span className="hmcc-muted">
            {counts.resolved} of {counts.total} resolved
            {counts.blocking > 0 ? ` · ${counts.blocking} blocking` : ''}
          </span>
        </div>
        <div
          className="hmcc-progress-track"
          role="progressbar"
          aria-label="Review completion"
          aria-valuemin={0}
          aria-valuemax={100}
          aria-valuenow={percent}
        >
          <span style={{ width: `${percent}%` }} />
        </div>
        <ul className="hmcc-review-stats">
          <li>
            Unreviewed <strong>{counts.pending}</strong>
          </li>
          <li>
            Kept <strong>{counts.keep}</strong>
          </li>
          <li>
            Rejected <strong>{counts.reject}</strong>
          </li>
          <li>
            Deferred <strong>{counts.deferred}</strong>
          </li>
          <li>
            Flagged <strong>{counts.flagged}</strong>
          </li>
          <li>
            Missing time <strong>{counts.missing_time}</strong>
          </li>
          <li>
            Video issues <strong>{counts.video_issues}</strong>
          </li>
          <li>
            Analysis running <strong>{counts.analysis_pending}</strong>
          </li>
          <li>
            Analysis failed <strong>{counts.analysis_failed}</strong>
          </li>
        </ul>
      </div>

      <div className="hmcc-review-filters" role="group" aria-label="Review filters">
        {REVIEW_FILTERS.map((filter) => (
          <button
            key={filter.id}
            type="button"
            className={`hmcc-filter-button${activeFilter === filter.id ? ' hmcc-filter-button-active' : ''}`}
            aria-pressed={activeFilter === filter.id}
            onClick={() => onFilterChange(filter.id)}
          >
            {filter.label}
          </button>
        ))}
      </div>

      <div className="hmcc-review-actions" role="toolbar" aria-label="Review actions">
        {showDecisionControls && selectedItem ? (
          <div className="hmcc-review-decision-controls">
            <label className="hmcc-field hmcc-review-reason">
              <span>Reason for Keep / Reject (optional)</span>
              <select
                aria-label="Reason for Keep / Reject (optional)"
                value={reason}
                disabled={saving}
                onChange={(event) => onReasonChange(event.target.value as ReviewReason | '')}
              >
                <option value="">No reason</option>
                {REVIEW_REASONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </label>
            <button
              type="button"
              className="hmcc-button hmcc-decision-button hmcc-decision-keep"
              aria-label="Keep"
              onClick={onKeep}
              disabled={saving}
            >
              Keep <kbd aria-hidden="true">K</kbd>
            </button>
            <button
              type="button"
              className="hmcc-button hmcc-decision-button hmcc-decision-reject"
              aria-label="Reject"
              onClick={onReject}
              disabled={saving}
            >
              Reject <kbd aria-hidden="true">R</kbd>
            </button>
            <button
              type="button"
              className={`hmcc-button hmcc-decision-button hmcc-decision-defer${
                selectedDeferred ? ' hmcc-decision-active' : ''
              }`}
              aria-label="Defer"
              aria-pressed={selectedDeferred}
              onClick={onDefer}
              disabled={saving}
            >
              Defer <kbd aria-hidden="true">D</kbd>
            </button>
            <button
              type="button"
              className="hmcc-button hmcc-decision-button hmcc-decision-undo"
              aria-label="Undo"
              onClick={onUndo}
              disabled={saving}
            >
              Undo <kbd aria-hidden="true">U</kbd>
            </button>
          </div>
        ) : null}

        <div className="hmcc-review-view-actions">
          <button
            type="button"
            className="hmcc-button"
            aria-label="Preview"
            onClick={onPreview}
            disabled={selectedItem === null}
          >
            Preview
          </button>
          <button
            type="button"
            className="hmcc-button"
            aria-label="Compare"
            onClick={onCompare}
            disabled={selectedItem === null}
          >
            Compare
          </button>
          <button
            type="button"
            className="hmcc-button hmcc-button-primary"
            aria-label="Complete review"
            onClick={onComplete}
            disabled={completeDisabled}
            title={completeDisabledReason ?? 'Complete this batch review'}
          >
            {completing ? 'Completing…' : 'Complete review'}
          </button>
        </div>
      </div>

      <p className="hmcc-review-shortcuts hmcc-muted">
        <kbd>K</kbd> Keep · <kbd>R</kbd> Reject · <kbd>D</kbd> Defer · <kbd>U</kbd> Undo ·{' '}
        <kbd>←</kbd>/<kbd>→</kbd> Select · <kbd>C</kbd> Compare
      </p>
    </header>
  );
}

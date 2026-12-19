export type {
  ApiEnvelope,
  ApiError,
  BootstrapCapabilities,
  BootstrapData,
  BootstrapFieldIds,
} from './api';

export type MediaType = 'image' | 'video' | 'audio' | 'document' | 'other';

export interface LibraryItem {
  ref: number;
  title: string;
  thumb_url: string;
  preview_url: string;
  media_type: MediaType | string;
  event_id: number | null;
  people: string[];
  actions: string[];
  can_edit: boolean;
}

export interface LibrarySearchResult {
  items: LibraryItem[];
  total: number;
  page: number;
  per_page: number;
}

export interface LibraryFilters {
  q?: string;
  event_id?: number;
  person?: string;
  action?: string;
  media_type?: string;
  sort?: string;
}

export interface FaceObservationSummary {
  id: number;
  resource_id: number;
  source: string;
  source_ref: number | null;
  frame_time_seconds: number | null;
  bbox: number[] | null;
  det_score: number | null;
  crop_url: string;
  cluster_id: number | null;
  cluster_status: string | null;
  status?: string | null;
  pending_suggestion?: boolean;
  person_id: number | null;
  person_name: string | null;
  resource_title?: string;
  resource_thumb_url?: string;
  media_type?: string;
  similarity_score?: number | null;
  is_reference?: boolean;
}

export interface PersonSummary {
  id: number;
  display_name: string;
  node_ref: number | null;
  status: string;
  face_count: number;
  observation_count?: number;
  asset_count: number;
  resource_count?: number;
  cover_observation_id?: number | null;
  cover_url: string | null;
  crop_url?: string | null;
  created_at?: string;
  updated_at?: string;
}

export interface PersonSuggestion {
  id: number;
  cluster_id?: number;
  run_id?: number | null;
  status: string;
  suggested_person_id: number | null;
  suggested_person_name: string | null;
  face_count: number;
  observation_count?: number;
  asset_count: number;
  resource_count?: number;
  resources: number[];
  cover_observation_id?: number | null;
  cover_url: string | null;
  members: FaceObservationSummary[];
}

export interface AssetDetail {
  ref: number;
  title: string;
  description: string;
  media_type: MediaType | string;
  preview_url: string;
  download_url: string;
  native_url: string;
  people: string[];
  actions: string[];
  face_observations?: FaceObservationSummary[];
  event_name: string | null;
  can_edit: boolean;
  editable_fields: string[];
}

export interface UpdateMetaPatch {
  title?: string;
  actions?: string[];
  people?: string[];
}

export interface ReviewEvent {
  id: number;
  event_date: string;
  display_name: string;
  event_slug: string;
  library_workspace_id: number;
  final_collection_id: number | null;
  timezone: string;
  status: string;
  cards_closed_at: string | null;
  finalized_by?: number | null;
  finalized_at?: string | null;
  quarantine_deadline?: string | null;
  quarantine_deadline_ts?: number | null;
  reopen_count?: number;
  earliest_purge_after?: string | null;
  earliest_purge_after_ts?: number | null;
  created_by: number | null;
  created_at: string;
  updated_at: string;
  batch_count: number;
  item_count: number;
  pending_count: number;
  keep_count: number;
  reject_count: number;
  resolved_count?: number;
  open_batch_count?: number;
  batches?: BatchSummary[];
}

export interface BatchSummary {
  id: number;
  event_id: number;
  card_label: string;
  reviewer_user_id: number | null;
  clock_offset_seconds: number;
  status: string;
  upload_closed_at: string | null;
  analyzed_at?: string | null;
  reviewed_by?: number | null;
  reviewed_at?: string | null;
  created_by: number | null;
  created_at: string;
  updated_at: string;
  item_count?: number;
  event_name?: string;
  event_status?: string;
}

export interface UploadedItem {
  id: number;
  resource_id: number;
  event_id: number;
  batch_id: number;
  original_filename: string;
  file_sha256: string;
  file_size: number;
  mime: string;
  analysis_state: string;
  review_state: string;
  uploaded_by: number | null;
  created_at: string;
  updated_at: string;
  deduplicated?: boolean;
}

export type ReviewDecision = 'pending' | 'keep' | 'reject';

export type ReviewReason = 'blurry' | 'duplicate' | 'subject unclear' | 'technical' | 'other';

export interface ReviewPeer {
  id: number;
  item_id?: number;
  resource_id: number;
  batch_id?: number;
  card_label: string;
  original_filename?: string;
  captured_at: string | null;
  review_state: ReviewDecision | string;
  deferred: boolean | number;
  can_decide: boolean;
  title: string;
  thumb_url: string;
  preview_url: string;
  media_type: string;
  flags: string[];
}

export interface ReviewItem {
  id: number;
  resource_id: number;
  event_id: number;
  batch_id: number;
  original_filename: string;
  captured_at: string | null;
  analysis_state: string;
  analysis_error?: string | null;
  flags: string[];
  metrics?: Record<string, unknown> | null;
  video?: Record<string, unknown> | null;
  time?: Record<string, unknown> | null;
  review_state: ReviewDecision;
  deferred: boolean | number;
  decided_by: number | null;
  decided_at: string | null;
  decision_note: string | null;
  updated_at: string;
  card_label: string;
  can_decide: boolean;
  title: string;
  thumb_url: string;
  preview_url: string;
  media_type: string;
  duplicate_group_id: number | null;
  duplicate_group_size: number;
  duplicate_similarity: number | null;
  duplicate_peers: ReviewPeer[];
  resource_exists?: boolean;
  file_size?: number;
  file_sha256?: string;
  mime?: string;
}

export interface ReviewCounts {
  total: number;
  pending: number;
  keep: number;
  reject: number;
  deferred: number;
  flagged: number;
  missing_time: number;
  video_issues: number;
  analysis_pending: number;
  analysis_ready: number;
  analysis_failed: number;
  duplicate_items: number;
  blocking: number;
  resolved: number;
}

export interface ReviewProgress {
  total: number;
  resolved: number;
  remaining: number;
  percent: number;
}

export interface ReviewListResult {
  event_id: number;
  event_status: string;
  event?: ReviewEvent | null;
  batch_id?: number | null;
  batch?: BatchSummary | null;
  items: ReviewItem[];
  counts: ReviewCounts;
  progress: ReviewProgress;
  filtered_total: number;
}

export type ReviewListResponse = ReviewListResult;

export type ActionSuggestionStatus = 'pending' | 'approved' | 'rejected';

export interface ActionSuggestion {
  id: number;
  suggestion_id?: number;
  resource_id: number;
  label: string;
  status: ActionSuggestionStatus | string;
  confidence: number | null;
  provider?: string;
  model: string | null;
  prompt_version?: string;
  frame_time_seconds: number | null;
  evidence_note: string | null;
  analysis_run?: string | null;
  reviewed_by?: number | null;
  reviewed_at?: string | null;
  created_at?: string | null;
  title?: string;
  media_type?: MediaType | string;
  preview_url?: string;
  thumb_url?: string;
  native_url?: string;
  event_id?: number | null;
  event_name?: string | null;
}

export interface ActionPendingResult {
  items: ActionSuggestion[];
  total: number;
  page: number;
  per_page: number;
  total_pages?: number;
}

export interface ActionAssetResult {
  resource_id: number;
  resource?: {
    ref?: number;
    title?: string;
    media_type?: string;
    preview_url?: string;
    thumb_url?: string;
    native_url?: string;
    event_id?: number | null;
    event_name?: string | null;
  };
  actions?: string[];
  suggestions: ActionSuggestion[];
}

export interface ActionDecisionResult {
  id?: number;
  suggestion_id?: number;
  resource_id?: number;
  label?: string;
  status: ActionSuggestionStatus | string;
  previous_status?: string;
  decision?: string;
  node_ref?: number | null;
  node_added?: boolean;
  node_removed?: boolean;
  node_kept?: boolean;
  actions?: string[];
  audit_id?: number;
}

export interface ActionBackfillResult {
  created: number;
  requeued: number;
  existing: number;
  skipped: number;
  limited: boolean;
  remaining: number;
  limit: number;
  requested_limit?: number;
  resources?: number[];
  skip_reasons?: Record<string, string>;
  scope?: Record<string, unknown>;
  job_actions?: Record<string, string>;
  audit_id?: number;
}

export interface ActionPendingFilters {
  event_id?: number;
  collection_id?: number;
  resource_id?: number;
  label?: string;
  min_confidence?: number;
  max_confidence?: number;
}

export type JobStatus = 'queued' | 'running' | 'succeeded' | 'failed' | 'cancelled';

export interface JobSummary {
  id: number;
  type: string;
  status: JobStatus | string;
  dedupe_key: string | null;
  payload_json?: string | null;
  payload?: unknown;
  priority: number;
  attempts: number;
  max_attempts: number;
  available_at: string | null;
  locked_at: string | null;
  locked_by: string | null;
  last_error: string | null;
  result_json?: string | null;
  result?: unknown;
  created_at: string | null;
  updated_at: string | null;
  finished_at: string | null;
  audit_id?: number;
}

export type JobCounts = Record<JobStatus, number>;

export interface JobsListResult {
  items: JobSummary[];
  total: number;
  page: number;
  per_page: number;
  total_pages?: number;
  counts: JobCounts;
}

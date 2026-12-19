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
  reopen_count?: number;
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

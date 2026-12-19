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

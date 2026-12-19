<?php
/**
 * HMCC Workspace plugin configuration defaults (spec §5.8).
 *
 * These are admin-tunable defaults. Stored plugin config (set via the plugin
 * setup page) overrides these at runtime through include_plugin_config().
 */

// ResourceSpace field/collection IDs (0 = "must be configured during setup").
$hmcc_person_field = 29;
$hmcc_action_field = 0;
$hmcc_library_workspace_id = 0;
$hmcc_staging_collection_id = 0;
$hmcc_quarantine_collection_id = 0;
$hmcc_library_collection_id = 0;
$hmcc_view_title_field = 8;
$hmcc_filename_field = 51;

// Duplicate-shot detection.
$hmcc_dup_time_window_s = 15;
$hmcc_dup_cosine_threshold = 0.85;
$hmcc_dup_video_frames = 8;

// Technical-quality hints.
$hmcc_blur_percentile = 15;
$hmcc_min_preview_px = 1000;

// Face detection / clustering.
$hmcc_min_face_det_score = 0.65;
$hmcc_min_face_bbox_px = 48;
$hmcc_face_cluster_threshold = 0.62;
$hmcc_face_video_samples = 6;

// Quarantine.
$hmcc_quarantine_retention_days = 30;

// Action tagging (local Ollama only).
$hmcc_action_provider = 'ollama';
$hmcc_action_endpoint = 'http://ollama:11434';
$hmcc_action_model = '';
$hmcc_action_prompt_version = 'v1';
$hmcc_action_max_frames = 12;
$hmcc_action_backfill_limit = 50;

// Worker / job.
$hmcc_worker_poll_seconds = 2;
$hmcc_job_batch = 4;
// Running jobs with a lock older than this many seconds are treated as stale
// and may be retried by an admin (must be a positive integer; <=0 falls back
// to 1800).
$hmcc_job_stale_seconds = 1800;

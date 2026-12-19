<?php
/**
 * HMCC Review card staging uploader.
 *
 * Validates capture formats/MIME/size, enforces idempotency on
 * (batch_id, original_filename, file_size), creates hidden _Review staging
 * resources through ResourceSpace core upload/collection functions, records
 * hmcc_item, queues an analyze_item hmcc_job and audits the upload.
 */

namespace Hmcc\Review;

use Hmcc\Api;
use Hmcc\ApiException;
use Hmcc\Auth;
use Hmcc\Library;

require_once dirname(__DIR__) . '/Auth.php';
require_once dirname(__DIR__) . '/Library.php';
require_once __DIR__ . '/Setup.php';
require_once __DIR__ . '/Events.php';

class Uploader
{
    public const MAX_FILE_BYTES = 2147483648; // 2 GiB hard ceiling (also PHP upload limits apply)
    public const UPLOAD_LOCK_TIMEOUT_SECONDS = 30;

    public const ALLOWED_EXTENSIONS = array(
        'jpg', 'jpeg', 'heic', 'heif',
        'arw', 'cr2', 'cr3', 'nef', 'dng', 'raf', 'rw2', 'orf', 'pef', 'srw', 'raw',
        'mp4', 'mov',
    );

    public const RAW_EXTENSIONS = array('arw', 'cr2', 'cr3', 'nef', 'dng', 'raf', 'rw2', 'orf', 'pef', 'srw', 'raw');

    private static bool $internalUpload = false;
    private static bool $internalDelete = false;

    /** @var callable|null Test-only hook run after slow staging and before final admission. */
    private static $beforeAdmissionHook = null;

    public static function isInternalUpload(): bool
    {
        return self::$internalUpload;
    }

    public static function isInternalDelete(): bool
    {
        return self::$internalDelete;
    }

    /**
     * Test-only hook (pass null to clear). Lets tests interleave batch
     * completion/closure after the slow upload work but before the final
     * locked admission transaction.
     */
    public static function setBeforeAdmissionHook(?callable $hook): void
    {
        self::$beforeAdmissionHook = $hook;
    }

    /**
     * Copy and validate one uploaded file, then stage it in _Review.
     *
     * @return array item summary
     */
    public static function acceptFile(
        int $batchId,
        int $uploaderId,
        string $tmpPath,
        string $originalFilename,
        int $size
    ): array {
        $GLOBALS['use_error_exception'] = true;
        Events::requireActorWithAny($uploaderId, array('hmcc_review', 'hmcc_manage_events'));

        $batch = Events::findBatch($batchId);
        if ($batch === null) {
            Api::error('not_found', 'Batch not found', 404);
        }
        self::assertBatchAccess($batch, $uploaderId);

        if ($batch['upload_closed_at'] !== null || ($batch['status'] ?? '') !== 'uploading') {
            Api::error('batch_closed', 'This batch is closed and no longer accepts uploads', 409);
        }
        $eventStatus = (string) ($batch['event_status'] ?? '');
        if (!in_array($eventStatus, array('collecting', 'reviewing'), true)) {
            Api::error('event_not_open', 'This event is not open for uploads', 409);
        }

        $safeName = self::sanitizeFilename($originalFilename);
        if ($safeName === '') {
            Api::error('invalid_filename', 'Original filename is empty or invalid', 400);
        }

        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            Api::error('file_not_found', 'The uploaded file was not found', 400);
        }
        $actualSize = filesize($tmpPath);
        if ($actualSize === false || $actualSize <= 0) {
            Api::error('invalid_file_size', 'The uploaded file is empty', 400);
        }
        if ($size > self::MAX_FILE_BYTES || $actualSize > self::MAX_FILE_BYTES) {
            Api::error('file_too_large', 'The uploaded file exceeds the maximum allowed size', 400);
        }
        if ($size < 0) {
            Api::error('invalid_file_size', 'File size must not be negative', 400);
        }
        if ($size > 0 && $size !== $actualSize) {
            Api::error('invalid_file_size', 'File size does not match the uploaded file', 400);
        }
        $fileSize = (int) $actualSize;

        $extension = strtolower((string) pathinfo($safeName, PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            Api::error(
                'unsupported_file_type',
                "Unsupported file type '" . ($extension === '' ? '(none)' : '.' . $extension) . "'. Accepted formats: JPEG/JPG, HEIC/HEIF, camera RAW, MP4/MOV.",
                400
            );
        }

        $mime = self::detectMime($tmpPath, $extension);
        if (!self::mimeAllowedForExtension($extension, $mime)) {
            Api::error(
                'unsupported_file_type',
                'The file content does not match an accepted capture format (' . $extension . ')',
                400
            );
        }

        // Serialize concurrent attempts for the same idempotency key across
        // requests/workers. The DB UNIQUE key on
        // (batch_id, original_filename, file_size) is the final backstop.
        $lockName = self::uploadLockName($batchId, $safeName, $fileSize);
        if (!self::acquireUploadLock($lockName)) {
            Api::error('upload_in_progress', 'Another upload of this file is already in progress for this batch', 409);
        }

        try {
            // Idempotent retry: same batch/filename/size returns the existing item
            // without creating another resource or analysis job.
            $existingRows = ps_query(
                'SELECT * FROM hmcc_item
                  WHERE batch_id = ? AND original_filename = ? AND file_size = ?
                  ORDER BY id ASC LIMIT 1',
                array('i', $batchId, 's', $safeName, 'i', $fileSize)
            );
            if (count($existingRows) > 0) {
                $existing = self::normalizeItem($existingRows[0]);
                $existing['deduplicated'] = true;
                return $existing;
            }

            $reviewCollectionId = self::resolveReviewCollectionId();
            $sha256 = hash_file('sha256', $tmpPath);
            if (!is_string($sha256) || $sha256 === '') {
                Api::error('upload_failed', 'Could not compute the file checksum', 500);
            }

            $stagedPath = '';
            $resourceId = 0;
            $itemId = 0;
            $eventId = (int) $batch['event_id'];
            $savedUseErrorException = $GLOBALS['use_error_exception'] ?? false;
            $duplicateFallback = null;

            try {
                $GLOBALS['use_error_exception'] = true;
                $resourceType = self::resourceTypeForExtension($extension);
                $resourceId = (int) create_resource(
                    $resourceType,
                    0,
                    $uploaderId,
                    'HMCC review upload',
                    $extension,
                    false
                );
                if ($resourceId <= 0) {
                    throw new \RuntimeException('create_resource failed');
                }

                $GLOBALS['use_error_exception'] = true;
                $added = add_resource_to_collection($resourceId, $reviewCollectionId, false, '', $resourceType);
                if ($added !== true) {
                    throw new \RuntimeException('add_resource_to_collection failed');
                }

                $GLOBALS['use_error_exception'] = true;
                self::applyStagingAcl($resourceId, $uploaderId);

                // Stage a copy inside the resource's filestore directory (writable
                // by the web process and allowed by upload_file's path check).
                $GLOBALS['use_error_exception'] = true;
                $stagedPath = self::stageTempCopy($tmpPath, $extension, $resourceId);

                if (!function_exists('upload_file')) {
                    require_once dirname(__DIR__, 4) . '/include/image_processing.php';
                }
                $GLOBALS['use_error_exception'] = true;
                self::$internalUpload = true;
                try {
                    $uploaded = upload_file($resourceId, false, false, false, $stagedPath);
                } finally {
                    self::$internalUpload = false;
                }
                if ($uploaded !== true) {
                    throw new \RuntimeException('upload_file failed');
                }

                $GLOBALS['use_error_exception'] = true;
                $filenameField = Library::configInt('hmcc_filename_field', 0);
                if ($filenameField > 0 && is_array(get_resource_type_field($filenameField))) {
                    $errors = array();
                    $saved = update_field($resourceId, $filenameField, $safeName, $errors, false);
                    if (!$saved) {
                        throw new \RuntimeException('Could not store original filename in field ' . $filenameField);
                    }
                }

                if (self::$beforeAdmissionHook !== null) {
                    $hook = self::$beforeAdmissionHook;
                    $hook();
                }

                // Final admission is one transaction with the item/job/audit
                // inserts, serialized against completeBatch/closeBatch on the
                // event -> batch row locks so a reviewed/closed batch can never
                // gain a new pending item.
                $GLOBALS['use_error_exception'] = true;
                try {
                    $itemId = self::admitItem(
                        $batchId,
                        $eventId,
                        $uploaderId,
                        $resourceId,
                        $safeName,
                        $sha256,
                        $fileSize,
                        $mime
                    );
                } catch (\Throwable $insertError) {
                    if (self::isDuplicateKeyError($insertError)) {
                        $existingRows = ps_query(
                            'SELECT * FROM hmcc_item
                              WHERE batch_id = ? AND original_filename = ? AND file_size = ?
                              ORDER BY id ASC LIMIT 1',
                            array('i', $batchId, 's', $safeName, 'i', $fileSize)
                        );
                        if (count($existingRows) > 0) {
                            $duplicateFallback = self::normalizeItem($existingRows[0]);
                            $duplicateFallback['deduplicated'] = true;
                        }
                    }
                    throw $insertError;
                }

                $GLOBALS['get_resource_data_cache'] = array();
                $GLOBALS['resource_access_cache'] = array();
                clear_query_cache('schema');

                $rows = ps_query('SELECT * FROM hmcc_item WHERE id = ?', array('i', $itemId));
                if (count($rows) === 0) {
                    throw new \RuntimeException('Could not load created hmcc_item');
                }
                $item = self::normalizeItem($rows[0]);
                $item['deduplicated'] = false;
                $GLOBALS['use_error_exception'] = $savedUseErrorException;
                return $item;
            } catch (\Throwable $e) {
                $GLOBALS['use_error_exception'] = true;

                // Remove only this request's staged temp copy (never original or
                // library files); core delete_resource() handles resource files.
                $stagedCleanupFailed = false;
                if ($stagedPath !== '' && is_file($stagedPath)) {
                    @unlink($stagedPath);
                    if (is_file($stagedPath)) {
                        $stagedCleanupFailed = true;
                    }
                }

                // Plugin-owned tables (hmcc_*) are cleaned directly; ResourceSpace
                // core tables/files are only removed through core delete_resource().
                if ($itemId > 0) {
                    ps_query('DELETE FROM hmcc_audit WHERE object_type = ? AND object_id = ?', array('s', 'item', 'i', $itemId));
                    ps_query('DELETE FROM hmcc_item WHERE id = ?', array('i', $itemId));
                }
                if ($resourceId > 0) {
                    ps_query('DELETE FROM hmcc_job WHERE dedupe_key = ?', array('s', 'analyze_item:' . $resourceId));
                    ps_query('DELETE FROM hmcc_item WHERE resource_id = ?', array('i', $resourceId));
                }

                $coreCleanupOk = true;
                if ($resourceId > 0) {
                    $coreCleanupOk = self::cleanupFailedResource($resourceId);
                }
                $GLOBALS['use_error_exception'] = true;

                if (!$coreCleanupOk || $stagedCleanupFailed) {
                    $GLOBALS['use_error_exception'] = $savedUseErrorException;
                    Api::error(
                        'upload_cleanup_failed',
                        'The upload failed and temporary files could not be fully cleaned up automatically'
                            . ($resourceId > 0 ? ' (staging resource ' . $resourceId . ')' : '')
                            . '. Contact an administrator.',
                        500
                    );
                }
                if ($duplicateFallback !== null) {
                    $GLOBALS['use_error_exception'] = $savedUseErrorException;
                    return $duplicateFallback;
                }
                if ($e instanceof ApiException) {
                    $GLOBALS['use_error_exception'] = $savedUseErrorException;
                    throw $e;
                }
                $GLOBALS['use_error_exception'] = $savedUseErrorException;
                Api::error('upload_failed', 'The file could not be uploaded', 500);
            }
        } finally {
            self::releaseUploadLock($lockName);
        }
    }

    /**
     * Atomically re-check batch/event admission under row locks and insert the
     * hmcc_item + queued analyze_item job + upload audit. Serializes with
     * completeBatch/closeBatch so a reviewed/closed batch cannot gain items.
     */
    private static function admitItem(
        int $batchId,
        int $eventId,
        int $uploaderId,
        int $resourceId,
        string $safeName,
        string $sha256,
        int $fileSize,
        string $mime
    ): int {
        return self::runInTransaction(function () use (
            $batchId,
            $eventId,
            $uploaderId,
            $resourceId,
            $safeName,
            $sha256,
            $fileSize,
            $mime
        ): int {
            $eventRows = ps_query('SELECT * FROM hmcc_event WHERE id = ? FOR UPDATE', array('i', $eventId));
            if (count($eventRows) === 0) {
                Api::error('event_not_open', 'This event is not open for uploads', 409);
            }
            $event = $eventRows[0];
            $batchRows = ps_query('SELECT * FROM hmcc_batch WHERE id = ? FOR UPDATE', array('i', $batchId));
            if (count($batchRows) === 0) {
                Api::error('not_found', 'Batch not found', 404);
            }
            $batch = $batchRows[0];
            if ((int) $batch['event_id'] !== (int) $event['id']) {
                Api::error('not_found', 'Batch not found', 404);
            }
            self::assertBatchAccess($batch, $uploaderId);
            if (($batch['upload_closed_at'] ?? null) !== null || (string) ($batch['status'] ?? '') !== 'uploading') {
                Api::error('batch_closed', 'This batch is closed and no longer accepts uploads', 409);
            }
            $eventStatus = (string) ($event['status'] ?? '');
            if (!in_array($eventStatus, array('collecting', 'reviewing'), true)) {
                Api::error('event_not_open', 'This event is not open for uploads', 409);
            }

            ps_query(
                'INSERT INTO hmcc_item
                    (resource_id, event_id, batch_id, original_filename, file_sha256, file_size, mime,
                     analysis_state, review_state, deferred, uploaded_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
                array(
                    'i', $resourceId,
                    'i', $eventId,
                    'i', $batchId,
                    's', $safeName,
                    's', $sha256,
                    'i', $fileSize,
                    's', mb_substr($mime, 0, 100, 'UTF-8'),
                    's', 'pending',
                    's', 'pending',
                    'i', 0,
                    'i', $uploaderId,
                )
            );
            $itemId = (int) sql_insert_id();
            if ($itemId <= 0) {
                throw new \RuntimeException('Could not create hmcc_item');
            }

            $payload = array(
                'item_id' => $itemId,
                'resource_id' => $resourceId,
                'event_id' => $eventId,
                'batch_id' => $batchId,
            );
            ps_query(
                'INSERT INTO hmcc_job
                    (type, payload_json, dedupe_key, status, priority, attempts, max_attempts,
                     available_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())',
                array(
                    's', 'analyze_item',
                    's', json_encode($payload, JSON_UNESCAPED_SLASHES),
                    's', 'analyze_item:' . $resourceId,
                    's', 'queued',
                    'i', 50,
                    'i', 0,
                    'i', 3,
                )
            );

            Events::audit($uploaderId, 'item.upload', 'item', $itemId, $eventId, array(
                'resource_id' => $resourceId,
                'batch_id' => $batchId,
                'original_filename' => $safeName,
                'file_size' => $fileSize,
                'mime' => $mime,
                'file_sha256' => $sha256,
            ));

            return $itemId;
        });
    }

    /**
     * Run $callback in a DB transaction, consistent with ReviewService locks.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    private static function runInTransaction(callable $callback)
    {
        $useCoreTransactions = !empty($GLOBALS['use_db_transaction']) && function_exists('db_begin_transaction');
        $previousFlag = $GLOBALS['sql_transaction_in_progress'] ?? null;
        $previousUseError = $GLOBALS['use_error_exception'] ?? false;
        $GLOBALS['use_error_exception'] = true;

        if ($useCoreTransactions) {
            if (!db_begin_transaction('hmcc_upload')) {
                $GLOBALS['use_error_exception'] = $previousUseError;
                Api::error('transaction_failed', 'Could not start a database transaction', 500);
            }
        } else {
            $GLOBALS['sql_transaction_in_progress'] = true;
            ps_query('START TRANSACTION', array(), '', -1, false, 0);
        }

        try {
            $result = $callback();
            if ($useCoreTransactions) {
                if (!db_end_transaction('hmcc_upload')) {
                    Api::error('transaction_failed', 'Could not commit the database transaction', 500);
                }
            } else {
                ps_query('COMMIT', array(), '', -1, false, 0);
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                if ($useCoreTransactions) {
                    db_rollback_transaction('hmcc_upload');
                } else {
                    ps_query('ROLLBACK', array(), '', -1, false, 0);
                }
            } catch (\Throwable $ignore) {
                // Preserve the original failure.
            }
            throw $e;
        } finally {
            $GLOBALS['use_error_exception'] = $previousUseError;
            if (!$useCoreTransactions) {
                if ($previousFlag === null) {
                    unset($GLOBALS['sql_transaction_in_progress']);
                } else {
                    $GLOBALS['sql_transaction_in_progress'] = $previousFlag;
                }
            }
        }
    }

    private static function uploadLockName(int $batchId, string $safeName, int $fileSize): string
    {
        return 'hmcc_upload_' . sha1($batchId . '|' . $safeName . '|' . $fileSize);
    }

    private static function acquireUploadLock(string $lockName): bool
    {
        $rows = ps_query(
            'SELECT GET_LOCK(?, ?) AS value',
            array('s', $lockName, 'i', self::UPLOAD_LOCK_TIMEOUT_SECONDS),
            '',
            -1,
            true,
            0
        );
        $value = $rows[0]['value'] ?? null;
        return $value !== null && (int) $value === 1;
    }

    private static function releaseUploadLock(string $lockName): void
    {
        try {
            ps_query('SELECT RELEASE_LOCK(?) AS value', array('s', $lockName), '', -1, true, 0);
        } catch (\Throwable $ignore) {
            // The lock is also released automatically when the DB connection closes.
        }
    }

    private static function isDuplicateKeyError(\Throwable $e): bool
    {
        $message = $e->getMessage();
        return (int) $e->getCode() === 1062
            || stripos($message, 'Duplicate entry') !== false
            || stripos($message, '1062') !== false;
    }

    /**
     * Close upload for a batch (assigned reviewer or FILM lead/admin).
     */
    public static function closeBatch(int $batchId, int $userId): array
    {
        Events::requireActorWithAny($userId, array('hmcc_review', 'hmcc_manage_events'));
        if ($batchId <= 0) {
            Api::error('not_found', 'Batch not found', 404);
        }
        $preBatch = Events::findBatch($batchId);
        if ($preBatch === null) {
            Api::error('not_found', 'Batch not found', 404);
        }
        $eventId = (int) $preBatch['event_id'];

        return self::runInTransaction(function () use ($batchId, $eventId, $userId): array {
            $eventRows = ps_query('SELECT * FROM hmcc_event WHERE id = ? FOR UPDATE', array('i', $eventId));
            if (count($eventRows) === 0) {
                Api::error('not_found', 'Event not found', 404);
            }
            $event = $eventRows[0];
            $batchRows = ps_query('SELECT * FROM hmcc_batch WHERE id = ? FOR UPDATE', array('i', $batchId));
            if (count($batchRows) === 0) {
                Api::error('not_found', 'Batch not found', 404);
            }
            $batchRow = $batchRows[0];
            if ((int) $batchRow['event_id'] !== (int) $event['id']) {
                Api::error('not_found', 'Batch not found', 404);
            }
            self::assertBatchAccess($batchRow, $userId);

            if (($batchRow['upload_closed_at'] ?? null) !== null) {
                $existing = Events::findBatch($batchId);
                if ($existing === null) {
                    Api::error('not_found', 'Batch not found', 404);
                }
                return $existing;
            }
            $batchStatus = (string) ($batchRow['status'] ?? '');
            if ($batchStatus === 'void') {
                Api::error('invalid_state', 'A voided batch cannot be closed', 409);
            }
            if ($batchStatus === 'reviewed') {
                Api::error('invalid_state', 'A reviewed batch cannot be closed', 409);
            }
            $eventStatus = (string) ($event['status'] ?? '');
            if (in_array($eventStatus, array('cancelled', 'finalized', 'reopened'), true)) {
                Api::error('invalid_state', 'The event is not open for batch uploads', 409);
            }

            // Lock the batch's items too so concurrent worker completion of the
            // last pending analysis cannot race past closure: with zero pending
            // items the closed batch is immediately ready/analyzed, otherwise
            // the worker promotes it once the last item finishes.
            $itemRows = ps_query(
                'SELECT id, analysis_state FROM hmcc_item WHERE batch_id = ? FOR UPDATE',
                array('i', $batchId)
            );
            $pendingCount = 0;
            foreach ($itemRows as $itemRow) {
                if ((string) ($itemRow['analysis_state'] ?? '') === 'pending') {
                    $pendingCount++;
                }
            }
            $newStatus = $pendingCount > 0 ? 'analyzing' : 'ready';
            if ($newStatus === 'ready') {
                ps_query(
                    "UPDATE hmcc_batch
                        SET upload_closed_at = NOW(), status = 'ready', analyzed_at = NOW(), updated_at = NOW()
                      WHERE id = ? AND upload_closed_at IS NULL",
                    array('i', $batchId)
                );
            } else {
                ps_query(
                    "UPDATE hmcc_batch
                        SET upload_closed_at = NOW(), status = 'analyzing', analyzed_at = NULL, updated_at = NOW()
                      WHERE id = ? AND upload_closed_at IS NULL",
                    array('i', $batchId)
                );
            }
            if (sql_affected_rows() !== 1) {
                Api::error('invalid_state', 'Batch was closed concurrently; refresh and try again', 409);
            }

            Events::audit($userId, 'batch.close', 'batch', $batchId, $eventId, array(
                'card_label' => (string) ($batchRow['card_label'] ?? ''),
                'previous_status' => $batchStatus,
                'status' => $newStatus,
                'pending_analysis_count' => $pendingCount,
            ));

            $fresh = Events::findBatch($batchId);
            if ($fresh === null) {
                Api::error('not_found', 'Batch not found', 404);
            }
            return $fresh;
        });
    }

    public static function sanitizeFilename(string $originalFilename): string
    {
        $name = str_replace('\\', '/', $originalFilename);
        $name = basename($name);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
        if (!is_string($clean)) {
            // Invalid UTF-8: drop invalid bytes.
            $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $name);
        }
        $name = trim((string) $clean);
        if ($name === '' || $name === '.' || $name === '..') {
            return '';
        }
        if (strlen($name) > 255) {
            $ext = (string) pathinfo($name, PATHINFO_EXTENSION);
            $suffix = $ext !== '' ? '.' . $ext : '';
            $stem = $suffix !== '' && strlen($name) > strlen($suffix)
                ? substr($name, 0, -strlen($suffix))
                : $name;
            $name = mb_strcut($stem, 0, max(1, 255 - strlen($suffix)), 'UTF-8') . $suffix;
        }
        return $name;
    }

    private static function assertBatchAccess(array $batch, int $userId): void
    {
        if (Auth::can('hmcc_manage_events')) {
            return;
        }
        $assigned = (int) ($batch['reviewer_user_id'] ?? 0);
        $createdBy = (int) ($batch['created_by'] ?? 0);
        if ($assigned !== $userId && $createdBy !== $userId) {
            Api::error('forbidden', 'You are not assigned to this batch', 403);
        }
    }

    private static function resolveReviewCollectionId(): int
    {
        $reviewId = Library::configInt('hmcc_staging_collection_id', 0);
        if ($reviewId <= 0) {
            $reviewId = Library::configInt('hmcc_review_collection_id', 0);
        }
        if ($reviewId <= 0) {
            $rows = ps_query(
                'SELECT ref FROM collection WHERE name = ? ORDER BY ref ASC LIMIT 1',
                array('s', Setup::REVIEW_COLLECTION)
            );
            if (count($rows) > 0) {
                $reviewId = (int) $rows[0]['ref'];
            }
        }
        if ($reviewId <= 0 || !is_array(get_collection($reviewId, true))) {
            Api::error('review_collection_unavailable', 'The review staging collection is not configured; run setup first', 400);
        }
        return $reviewId;
    }

    private static function stageTempCopy(string $tmpPath, string $extension, int $resourceId): string
    {
        // get_resource_path() creates the writable (0777) filestore directory
        // for this resource using ResourceSpace's normal scramble/even-spread layout.
        $finalPath = get_resource_path($resourceId, true, '', true, $extension);
        $directory = dirname($finalPath);
        if (!is_dir($directory) || !is_writable($directory)) {
            Api::error('upload_failed', 'The upload directory is not writable', 500);
        }
        $stagedPath = $directory . '/hmcc_stage_' . bin2hex(random_bytes(8)) . '.' . $extension;
        if (!copy($tmpPath, $stagedPath)) {
            Api::error('upload_failed', 'The uploaded file could not be staged', 500);
        }
        @chmod($stagedPath, 0777);
        return $stagedPath;
    }

    private static function applyStagingAcl(int $resourceId, int $uploaderId): void
    {
        ps_query(
            'UPDATE resource SET access = ? WHERE ref = ?',
            array('i', RESOURCE_ACCESS_CUSTOM_GROUP, 'i', $resourceId)
        );
        ps_query('DELETE FROM resource_custom_access WHERE resource = ? AND usergroup IS NOT NULL', array('i', $resourceId));

        $groupIds = Setup::reviewerGroupIds();
        $user = get_user($uploaderId);
        $uploaderGroup = is_array($user) ? (int) ($user['usergroup'] ?? 0) : 0;
        if ($uploaderGroup > 0 && !in_array($uploaderGroup, $groupIds, true)) {
            $groupIds[] = $uploaderGroup;
        }
        foreach (array_values(array_unique($groupIds)) as $groupId) {
            ps_query(
                'INSERT INTO resource_custom_access (resource, usergroup, access) VALUES (?, ?, ?)',
                array('i', $resourceId, 'i', $groupId, 'i', RESOURCE_ACCESS_FULL)
            );
        }
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();
    }

    private static function cleanupFailedResource(int $resourceId): bool
    {
        $savedDeletionState = $GLOBALS['resource_deletion_state'] ?? null;
        $GLOBALS['resource_deletion_state'] = null;
        $GLOBALS['use_error_exception'] = true;
        self::$internalDelete = true;
        $deleted = false;
        $error = '';
        try {
            $deleted = delete_resource($resourceId);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        } finally {
            self::$internalDelete = false;
            $GLOBALS['resource_deletion_state'] = $savedDeletionState;
        }

        unset($GLOBALS['get_resource_data_cache'][$resourceId]);
        unset($GLOBALS['resource_access_cache'][$resourceId]);
        $stillExists = is_array(get_resource_data($resourceId));
        $GLOBALS['get_resource_data_cache'] = array();
        $GLOBALS['resource_access_cache'] = array();

        if ($deleted !== true || $stillExists) {
            $reason = $error !== ''
                ? $error
                : ($deleted === false ? 'delete_resource() returned false' : 'resource row still exists');
            error_log('HMCC upload cleanup failed for staging resource ' . $resourceId . ': ' . $reason);
            return false;
        }
        return true;
    }

    private static function detectMime(string $path, string $extension): string
    {
        $candidates = array();
        if (function_exists('get_mime_type')) {
            $coreMime = get_mime_type($path, $extension, true);
            if (is_array($coreMime)) {
                foreach ($coreMime as $value) {
                    if (is_string($value) && trim($value) !== '') {
                        $candidates[] = strtolower(trim($value));
                    }
                }
            }
        }
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_file($finfo, $path);
                finfo_close($finfo);
                if (is_string($detected) && trim($detected) !== '') {
                    $candidates[] = strtolower(trim($detected));
                }
            }
        }
        foreach ($candidates as $candidate) {
            if ($candidate !== 'application/octet-stream') {
                return $candidate;
            }
        }
        return $candidates[0] ?? 'application/octet-stream';
    }

    private static function mimeAllowedForExtension(string $extension, string $mime): bool
    {
        $mime = strtolower(trim($mime));
        if ($extension === 'jpg' || $extension === 'jpeg') {
            return in_array($mime, array('image/jpeg', 'image/pjpeg'), true);
        }
        if ($extension === 'heic' || $extension === 'heif') {
            return in_array($mime, array(
                'image/heic', 'image/heic-sequence', 'image/heif', 'image/heif-sequence',
            ), true);
        }
        if ($extension === 'mp4') {
            return str_starts_with($mime, 'video/mp4');
        }
        if ($extension === 'mov') {
            return $mime === 'video/quicktime';
        }
        if (in_array($extension, self::RAW_EXTENSIONS, true)) {
            return preg_match('/^image\/(x-|tiff|dng|.*raw|.*cr|.*nef|.*arw|.*raf|.*rw|.*orf|.*pef|.*srw)/', $mime) === 1;
        }
        return false;
    }

    private static function resourceTypeForExtension(string $extension): int
    {
        $type = in_array($extension, array('mp4', 'mov'), true) ? 3 : 1;
        $available = array_map(
            static fn($row) => is_array($row) ? (int) ($row['ref'] ?? 0) : (int) $row,
            get_resource_types('', false, false, false)
        );
        if (!in_array($type, $available, true)) {
            Api::error('upload_failed', 'Resource type is unavailable for this file', 500);
        }
        return $type;
    }

    private static function normalizeItem(array $row): array
    {
        foreach (array(
            'id', 'resource_id', 'event_id', 'batch_id', 'file_size', 'deferred',
            'decided_by', 'final_sequence', 'uploaded_by',
        ) as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        return $row;
    }
}

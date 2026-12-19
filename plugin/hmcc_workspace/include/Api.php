<?php
/**
 * HMCC Workspace JSON API core.
 *
 * Defines the ApiException type and the Api dispatcher used by
 * pages/api.php (the only HTTP entry point) and by the PHP unit tests.
 *
 * Envelope contract (see plan R5):
 *   success: ['ok' => true,  'data' => ...]
 *   error:   ['ok' => false, 'status' => int,
 *             'error' => ['code' => string, 'message' => string]]
 */

namespace Hmcc;

require_once __DIR__ . '/Library.php';
require_once __DIR__ . '/Review/Setup.php';
require_once __DIR__ . '/Review/Events.php';
require_once __DIR__ . '/Review/Uploader.php';
require_once __DIR__ . '/Review/ReviewService.php';
require_once __DIR__ . '/Review/Finalizer.php';
require_once __DIR__ . '/People/PeopleService.php';
require_once __DIR__ . '/Actions/ActionRun.php';
require_once __DIR__ . '/Actions/ActionService.php';
require_once __DIR__ . '/Jobs.php';

class ApiException extends \RuntimeException
{
    /** HTTP status to return to the client. */
    public int $status;

    /** Stable machine-readable error code. */
    public string $errorCode;

    public function __construct(string $errorCode, string $message, int $status = 400)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->status = $status;
    }
}

class Api
{
    /** @var array<string, array{handler: callable, mutation: bool}> */
    private static array $handlers = array();

    /**
     * Throw a typed ApiException. Never returns.
     */
    public static function error(string $code, string $message, int $status = 400): never
    {
        throw new ApiException($code, $message, $status);
    }

    /**
     * Register an action handler. Mutation handlers are gated on an
     * authenticated session and a valid CSRF token before dispatch.
     */
    public static function register(string $action, callable $handler, bool $mutation = false): void
    {
        self::$handlers[$action] = array('handler' => $handler, 'mutation' => $mutation);
    }

    /**
     * Dispatch an action and return the envelope. Catches ApiException (and
     * only ApiException) and folds it into the error envelope. Unexpected
     * Throwables are left to the front controller so it can emit a generic
     * 500 without leaking internals.
     */
    public static function handle(string $action, array $input = array()): array
    {
        try {
            self::ensureRegistered();

            if (!isset(self::$handlers[$action])) {
                self::error('unknown_action', "Unknown action '$action'", 400);
            }

            $def = self::$handlers[$action];
            if ($def['mutation']) {
                if (!Auth::isAuthenticated()) {
                    self::error('unauthenticated', 'Authentication required', 401);
                }
                $csrfToken = $input['csrf_token'] ?? null;
                if ($csrfToken === null && isset($input['input']) && is_array($input['input'])) {
                    $csrfToken = $input['input']['csrf_token'] ?? null;
                }
                if (!Auth::verifyCsrf($csrfToken)) {
                    self::error('forbidden', 'Invalid or missing CSRF token', 403);
                }
            }

            $data = call_user_func($def['handler'], $input);
            return array('ok' => true, 'data' => $data);
        } catch (ApiException $e) {
            return array(
                'ok' => false,
                'status' => $e->status,
                'error' => array(
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                ),
            );
        }
    }

    /**
     * Build the SPA bootstrap payload: current user, capabilities, configured
     * field IDs, CSRF token and URLs. Shared by pages/index.php (rendered into
     * window.HMCC_BOOTSTRAP) and the `bootstrap` API action so both expose the
     * exact same CSRF token source.
     */
    public static function bootstrapData(): array
    {
        $plugin_url = ($GLOBALS['baseurl_short'] ?? '') . 'plugins/hmcc_workspace';

        return array(
            'user' => array(
                'ref' => (int) ($GLOBALS['userref'] ?? 0),
                'username' => $GLOBALS['username'] ?? '',
                'fullname' => $GLOBALS['userfullname'] ?? '',
            ),
            'csrf_token' => Auth::csrfToken(),
            'base_url' => $GLOBALS['baseurl'] ?? '',
            'plugin_url' => $plugin_url,
            'capabilities' => Auth::capabilities(),
            'field_ids' => self::fieldIds(),
        );
    }

    /**
     * Registered actions are seeded lazily so the unit tests can call
     * Api::register() before Api::handle().
     */
    private static function ensureRegistered(): void
    {
        if (isset(self::$handlers['bootstrap'])) {
            return;
        }
        self::register('bootstrap', array(self::class, 'bootstrap'));
        self::register('library.search', array(self::class, 'librarySearch'));
        self::register('library.asset', array(self::class, 'libraryAsset'));
        self::register('library.update_meta', array(self::class, 'libraryUpdateMeta'), true);
        self::register('review.setup.run', array(self::class, 'reviewSetupRun'), true);
        self::register('review.events.create', array(self::class, 'reviewEventsCreate'), true);
        self::register('review.events.list', array(self::class, 'reviewEventsList'));
        self::register('review.events.get', array(self::class, 'reviewEventsGet'));
        self::register('review.events.close_cards', array(self::class, 'reviewEventsCloseCards'), true);
        self::register('review.events.cancel', array(self::class, 'reviewEventsCancel'), true);
        self::register('review.events.finalize', array(self::class, 'reviewEventsFinalize'), true);
        self::register('review.events.reopen', array(self::class, 'reviewEventsReopen'), true);
        self::register('review.batches.create', array(self::class, 'reviewBatchesCreate'), true);
        self::register('review.batches.list', array(self::class, 'reviewBatchesList'));
        self::register('review.batches.upload', array(self::class, 'reviewBatchesUpload'), true);
        self::register('review.batches.close', array(self::class, 'reviewBatchesClose'), true);
        self::register('review.items.list', array(self::class, 'reviewItemsList'));
        self::register('review.items.decide', array(self::class, 'reviewItemsDecide'), true);
        self::register('review.items.defer', array(self::class, 'reviewItemsDefer'), true);
        self::register('review.batches.complete', array(self::class, 'reviewBatchesComplete'), true);
        self::register('people.list', array(self::class, 'peopleList'));
        self::register('people.suggestions', array(self::class, 'peopleSuggestions'));
        self::register('people.confirm', array(self::class, 'peopleConfirm'), true);
        self::register('people.assign', array(self::class, 'peopleAssign'), true);
        self::register('people.merge', array(self::class, 'peopleMerge'), true);
        self::register('people.split', array(self::class, 'peopleSplit'), true);
        self::register('people.rename', array(self::class, 'peopleRename'), true);
        self::register('people.ignore', array(self::class, 'peopleIgnore'), true);
        self::register('people.face_crop', array(self::class, 'peopleFaceCrop'));
        self::register('actions.pending', array(self::class, 'actionsPending'));
        self::register('actions.asset', array(self::class, 'actionsAsset'));
        self::register('actions.decide', array(self::class, 'actionsDecide'), true);
        self::register('actions.backfill', array(self::class, 'actionsBackfill'), true);
        self::register('jobs.list', array(self::class, 'jobsList'));
        self::register('jobs.retry', array(self::class, 'jobsRetry'), true);
    }

    /**
     * `bootstrap` action: probe for the current session. Unauthenticated
     * callers receive a 401 envelope; authenticated callers receive the full
     * bootstrap payload.
     */
    private static function bootstrap(array $input): array
    {
        self::requireAuthenticated();
        return self::bootstrapData();
    }

    private static function requireAuthenticated(): void
    {
        if (!Auth::isAuthenticated()) {
            self::error('unauthenticated', 'Authentication required', 401);
        }
    }

    /**
     * `library.search` action. Accepts nested `filters` and/or top-level
     * filter keys, plus `page` and `per_page`.
     */
    private static function librarySearch(array $input): array
    {
        self::requireAuthenticated();

        $filters = isset($input['filters']) && is_array($input['filters'])
            ? $input['filters']
            : array();
        // Top-level `action` is the API route name, so only flattened
        // filter keys other than `action` are copied. The action-label filter
        // must be passed as filters.action.
        foreach (array('q', 'event_id', 'person', 'media_type', 'sort') as $key) {
            if (!array_key_exists($key, $filters) && array_key_exists($key, $input)) {
                $filters[$key] = $input[$key];
            }
        }

        $page = isset($input['page']) && is_numeric($input['page']) ? (int) $input['page'] : 1;
        $perPage = isset($input['per_page']) && is_numeric($input['per_page'])
            ? (int) $input['per_page']
            : Library::DEFAULT_PER_PAGE;

        return Library::search($filters, $page, $perPage);
    }

    /**
     * `library.asset` action: fetch one readable asset by resource ref.
     */
    private static function libraryAsset(array $input): array
    {
        self::requireAuthenticated();
        $ref = isset($input['ref']) && is_numeric($input['ref']) ? (int) $input['ref'] : 0;
        return Library::asset($ref);
    }

    /**
     * `library.update_meta` mutation: accepts nested `patch` and/or top-level
     * title/actions/people values.
     */
    private static function libraryUpdateMeta(array $input): array
    {
        self::requireAuthenticated();
        $ref = isset($input['ref']) && is_numeric($input['ref']) ? (int) $input['ref'] : 0;

        $patch = isset($input['patch']) && is_array($input['patch']) ? $input['patch'] : array();
        foreach (array('title', 'actions', 'people') as $key) {
            if (!array_key_exists($key, $patch) && array_key_exists($key, $input)) {
                $patch[$key] = $input[$key];
            }
        }

        return Library::updateMeta($ref, $patch);
    }

    /**
     * `review.setup.run` mutation: create/find Library/_Review/_Quarantine
     * collections under the workspace, validate fields and store config.
     */
    private static function reviewSetupRun(array $input): array
    {
        self::requireAuthenticated();
        $workspaceId = Library::configInt('hmcc_library_workspace_id', 0);
        if (array_key_exists('workspace_id', $input) && $input['workspace_id'] !== null && $input['workspace_id'] !== '') {
            if (!is_numeric($input['workspace_id'])) {
                self::error('invalid_workspace_id', 'workspace_id must be a numeric collection ID', 400);
            }
            $workspaceId = (int) $input['workspace_id'];
        }
        return \Hmcc\Review\Setup::ensureStructure($workspaceId);
    }

    private static function reviewEventsCreate(array $input): array
    {
        self::requireAuthenticated();
        $userId = self::currentUserId();
        $eventDate = isset($input['event_date']) && is_scalar($input['event_date']) ? (string) $input['event_date'] : '';
        $displayName = isset($input['display_name']) && is_scalar($input['display_name']) ? (string) $input['display_name'] : '';
        $expectedCards = null;
        if (array_key_exists('expected_cards', $input) && $input['expected_cards'] !== null && $input['expected_cards'] !== '') {
            if (!is_numeric($input['expected_cards']) || (int) $input['expected_cards'] != $input['expected_cards']) {
                self::error('invalid_expected_cards', 'expected_cards must be a positive integer', 400);
            }
            $expectedCards = (int) $input['expected_cards'];
        }
        return \Hmcc\Review\Events::create($userId, $eventDate, $displayName, $expectedCards);
    }

    private static function reviewEventsList(array $input): array
    {
        self::requireAuthenticated();
        return \Hmcc\Review\Events::list();
    }

    private static function reviewEventsGet(array $input): array
    {
        self::requireAuthenticated();
        $eventId = self::requirePositiveInt($input, 'event_id');
        return \Hmcc\Review\Events::get($eventId);
    }

    private static function reviewEventsCloseCards(array $input): array
    {
        self::requireAuthenticated();
        $eventId = self::requirePositiveInt($input, 'event_id');
        return \Hmcc\Review\Events::closeCards($eventId, self::currentUserId());
    }

    private static function reviewEventsCancel(array $input): array
    {
        self::requireAuthenticated();
        $eventId = self::requirePositiveInt($input, 'event_id');
        return \Hmcc\Review\Events::cancel($eventId, self::currentUserId());
    }

    private static function reviewEventsFinalize(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $eventId = self::requirePositiveInt($payload, 'event_id');
        return \Hmcc\Review\Finalizer::finalize($eventId, self::currentUserId());
    }

    private static function reviewEventsReopen(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $eventId = self::requirePositiveInt($payload, 'event_id');
        return \Hmcc\Review\Finalizer::reopen($eventId, self::currentUserId());
    }

    private static function reviewBatchesCreate(array $input): array
    {
        self::requireAuthenticated();
        $eventId = self::requirePositiveInt($input, 'event_id');
        $cardLabel = isset($input['card_label']) && is_scalar($input['card_label']) ? (string) $input['card_label'] : '';
        $clockOffset = 0;
        if (array_key_exists('clock_offset_seconds', $input) && $input['clock_offset_seconds'] !== null && $input['clock_offset_seconds'] !== '') {
            if (!is_numeric($input['clock_offset_seconds']) || (int) $input['clock_offset_seconds'] != $input['clock_offset_seconds']) {
                self::error('invalid_clock_offset', 'clock_offset_seconds must be an integer', 400);
            }
            $clockOffset = (int) $input['clock_offset_seconds'];
        }
        $reviewerUserId = null;
        if (array_key_exists('reviewer_user_id', $input) && $input['reviewer_user_id'] !== null && $input['reviewer_user_id'] !== '') {
            $reviewerUserId = self::requirePositiveInt($input, 'reviewer_user_id');
        }
        return \Hmcc\Review\Events::createBatch(
            $eventId,
            $cardLabel,
            self::currentUserId(),
            $clockOffset,
            $reviewerUserId
        );
    }

    private static function reviewBatchesList(array $input): array
    {
        self::requireAuthenticated();
        $eventId = null;
        if (array_key_exists('event_id', $input) && $input['event_id'] !== null && $input['event_id'] !== '') {
            $eventId = self::requirePositiveInt($input, 'event_id');
        }
        return \Hmcc\Review\Events::listBatches($eventId);
    }

    private static function reviewBatchesUpload(array $input): array
    {
        self::requireAuthenticated();
        $batchId = self::requirePositiveInt($input, 'batch_id');
        $file = isset($input['file']) && is_array($input['file']) ? $input['file'] : null;
        if ($file === null || !isset($file['tmp_name']) || !is_string($file['tmp_name']) || $file['tmp_name'] === '') {
            self::error('missing_file', 'No file was uploaded', 400);
        }
        $uploadError = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_OK;
        if ($uploadError !== UPLOAD_ERR_OK) {
            if (in_array($uploadError, array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
                self::error('file_too_large', 'The uploaded file exceeds the server upload limit', 413);
            }
            self::error('upload_error', 'The file upload did not complete', 400);
        }

        $originalFilename = '';
        if (isset($input['original_filename']) && is_string($input['original_filename']) && trim($input['original_filename']) !== '') {
            $originalFilename = $input['original_filename'];
        } elseif (isset($file['name']) && is_string($file['name'])) {
            $originalFilename = $file['name'];
        }

        $size = 0;
        if (isset($input['size']) && is_numeric($input['size'])) {
            $size = (int) $input['size'];
        } elseif (isset($file['size']) && is_numeric($file['size'])) {
            $size = (int) $file['size'];
        }

        return \Hmcc\Review\Uploader::acceptFile(
            $batchId,
            self::currentUserId(),
            $file['tmp_name'],
            $originalFilename,
            $size
        );
    }

    private static function reviewBatchesClose(array $input): array
    {
        self::requireAuthenticated();
        $batchId = self::requirePositiveInt($input, 'batch_id');
        return \Hmcc\Review\Uploader::closeBatch($batchId, self::currentUserId());
    }

    /**
     * Accept either a nested `input` object or flat top-level fields; top-level
     * keys win (so csrf_token is never lost).
     */
    private static function reviewPayload(array $input): array
    {
        $payload = array();
        if (isset($input['input']) && is_array($input['input'])) {
            $payload = $input['input'];
        }
        foreach ($input as $key => $value) {
            if ($key === 'input') {
                continue;
            }
            $payload[$key] = $value;
        }
        return $payload;
    }

    private static function reviewOptions(array $payload): array
    {
        $allowed = array('expected_updated_at', 'expected_review_state', 'expected_deferred');
        $options = array();
        if (isset($payload['options']) && is_array($payload['options'])) {
            foreach ($allowed as $key) {
                if (array_key_exists($key, $payload['options'])) {
                    $options[$key] = $payload['options'][$key];
                }
            }
        }
        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload)) {
                $options[$key] = $payload[$key];
            }
        }
        return $options;
    }

    private static function parseBooleanInput($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            if ((float) $value === 1.0) {
                return true;
            }
            if ((float) $value === 0.0) {
                return false;
            }
            return null;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, array('1', 'true', 'yes', 'on'), true)) {
                return true;
            }
            if (in_array($normalized, array('0', 'false', 'no', 'off'), true)) {
                return false;
            }
        }
        return null;
    }

    private static function reviewItemsList(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $eventId = self::requirePositiveInt($payload, 'event_id');
        $batchId = null;
        if (array_key_exists('batch_id', $payload) && $payload['batch_id'] !== null && $payload['batch_id'] !== '') {
            $batchId = self::requirePositiveInt($payload, 'batch_id');
        }
        $filters = isset($payload['filters']) && is_array($payload['filters'])
            ? $payload['filters']
            : array();
        foreach (array(
            'review_state', 'deferred', 'duplicate_group', 'duplicate_only', 'duplicate_group_id',
            'flags', 'quality_flags', 'video_issues', 'missing_time', 'analysis_state',
        ) as $key) {
            if (!array_key_exists($key, $filters) && array_key_exists($key, $payload)) {
                $filters[$key] = $payload[$key];
            }
        }
        return \Hmcc\Review\ReviewService::listItems($eventId, $batchId, $filters, self::currentUserId());
    }

    private static function reviewItemsDecide(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $resourceId = self::requirePositiveInt($payload, 'resource_id');
        $decision = array_key_exists('decision', $payload) && is_scalar($payload['decision'])
            ? (string) $payload['decision']
            : '';
        $note = null;
        if (array_key_exists('note', $payload) && $payload['note'] !== null) {
            if (!is_scalar($payload['note'])) {
                self::error('invalid_note', 'Decision note must be a string', 400);
            }
            $note = (string) $payload['note'];
        }
        $reason = null;
        if (array_key_exists('reason', $payload) && $payload['reason'] !== null) {
            if (!is_scalar($payload['reason'])) {
                self::error('invalid_reason', 'Reason must be a string', 400);
            }
            $reason = (string) $payload['reason'];
        }
        return \Hmcc\Review\ReviewService::decide(
            $resourceId,
            $decision,
            self::currentUserId(),
            $note,
            $reason,
            self::reviewOptions($payload)
        );
    }

    private static function reviewItemsDefer(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $resourceId = self::requirePositiveInt($payload, 'resource_id');
        if (!array_key_exists('deferred', $payload)) {
            self::error('invalid_deferred', 'deferred is required', 400);
        }
        $deferred = self::parseBooleanInput($payload['deferred']);
        if ($deferred === null) {
            self::error('invalid_deferred', 'deferred must be true or false', 400);
        }
        return \Hmcc\Review\ReviewService::defer(
            $resourceId,
            $deferred,
            self::currentUserId(),
            self::reviewOptions($payload)
        );
    }

    private static function reviewBatchesComplete(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $batchId = self::requirePositiveInt($payload, 'batch_id');
        return \Hmcc\Review\ReviewService::completeBatch($batchId, self::currentUserId(), self::reviewOptions($payload));
    }

    private static function peoplePayload(array $input): array
    {
        return self::reviewPayload($input);
    }

    private static function peopleList(array $input): array
    {
        self::requireAuthenticated();
        return \Hmcc\People\PeopleService::listPeople();
    }

    private static function peopleSuggestions(array $input): array
    {
        self::requireAuthenticated();
        return \Hmcc\People\PeopleService::listSuggestions();
    }

    private static function peopleConfirm(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $clusterId = self::requirePositiveInt($payload, 'cluster_id');
        $displayName = '';
        if (array_key_exists('display_name', $payload) && $payload['display_name'] !== null) {
            if (!is_scalar($payload['display_name'])) {
                self::error('invalid_display_name', 'display_name must be a string', 400);
            }
            $displayName = (string) $payload['display_name'];
        }
        $existingPersonId = null;
        if (array_key_exists('existing_person_id', $payload) && $payload['existing_person_id'] !== null && $payload['existing_person_id'] !== '') {
            if (!is_numeric($payload['existing_person_id']) || (int) $payload['existing_person_id'] <= 0 || (int) $payload['existing_person_id'] != $payload['existing_person_id']) {
                self::error('invalid_existing_person_id', 'existing_person_id must be a positive integer', 400);
            }
            $existingPersonId = (int) $payload['existing_person_id'];
        }
        return \Hmcc\People\PeopleService::confirmCluster(
            $clusterId,
            $displayName,
            $existingPersonId,
            self::currentUserId()
        );
    }

    private static function peopleAssign(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $clusterId = self::requirePositiveInt($payload, 'cluster_id');
        $personId = self::requirePositiveInt($payload, 'person_id');
        return \Hmcc\People\PeopleService::assignToPerson($clusterId, $personId, self::currentUserId());
    }

    private static function peopleMerge(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $sourceId = self::requirePositiveInt($payload, 'source_person_id');
        $targetId = self::requirePositiveInt($payload, 'target_person_id');
        return \Hmcc\People\PeopleService::mergePeople($sourceId, $targetId, self::currentUserId());
    }

    private static function peopleSplit(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $clusterId = self::requirePositiveInt($payload, 'cluster_id');
        $observationIds = $payload['observation_ids'] ?? null;
        if (!is_array($observationIds)) {
            self::error('invalid_observations', 'observation_ids must be a list of observation IDs', 400);
        }
        return \Hmcc\People\PeopleService::splitFaces($clusterId, $observationIds, self::currentUserId());
    }

    private static function peopleRename(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $personId = self::requirePositiveInt($payload, 'person_id');
        $displayName = array_key_exists('display_name', $payload) && is_scalar($payload['display_name'])
            ? (string) $payload['display_name']
            : '';
        return \Hmcc\People\PeopleService::renamePerson($personId, $displayName, self::currentUserId());
    }

    private static function peopleIgnore(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $clusterId = self::requirePositiveInt($payload, 'cluster_id');
        return \Hmcc\People\PeopleService::ignoreCluster($clusterId, self::currentUserId());
    }

    private static function peopleFaceCrop(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::peoplePayload($input);
        $observationId = self::requirePositiveInt($payload, 'observation_id');
        $crop = \Hmcc\People\PeopleService::faceCrop($observationId);
        $bytesLength = isset($crop['bytes']) && is_string($crop['bytes']) ? strlen($crop['bytes']) : 0;
        unset($crop['bytes']);
        $crop['size_bytes'] = $bytesLength;
        return $crop;
    }

    /**
     * `actions.pending` read: pending action-suggestion review queue.
     * Accepts nested `filters` and/or top-level filter fields plus page/per_page.
     */
    private static function actionsPending(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $filters = isset($payload['filters']) && is_array($payload['filters'])
            ? $payload['filters']
            : array();
        foreach (array(
            'event_id', 'collection_id', 'resource_id', 'label',
            'min_confidence', 'confidence_min', 'max_confidence',
        ) as $key) {
            if (array_key_exists($key, $payload)) {
                $filters[$key] = $payload[$key];
            }
        }
        $page = self::parseActionPagination($payload['page'] ?? null, 1, 'invalid_page');
        $perPage = self::parseActionPagination(
            $payload['per_page'] ?? null,
            \Hmcc\Actions\ActionService::DEFAULT_PER_PAGE,
            'invalid_per_page'
        );
        return \Hmcc\Actions\ActionService::listPending($filters, $page, $perPage, self::currentUserId());
    }

    /**
     * `actions.asset` read: all suggestions and current action tags for one
     * readable asset.
     */
    private static function actionsAsset(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $resourceId = self::requirePositiveInt($payload, 'resource_id');
        return \Hmcc\Actions\ActionService::listForAsset($resourceId, self::currentUserId());
    }

    /**
     * `actions.decide` mutation: explicit human approve/reject/reset pending.
     * CSRF is enforced by Api::handle and capability/actor by ActionService.
     */
    private static function actionsDecide(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $suggestionId = self::requirePositiveInt($payload, 'suggestion_id');
        $decision = array_key_exists('decision', $payload) && is_scalar($payload['decision'])
            ? (string) $payload['decision']
            : '';
        return \Hmcc\Actions\ActionService::decide($suggestionId, $decision, self::currentUserId());
    }

    private static function parseActionPagination($value, int $default, string $code): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/', trim($value))) {
            $parsed = (int) trim($value);
            if ($parsed > 0) {
                return $parsed;
            }
        }
        self::error($code, str_replace('_', ' ', $code) . ' must be a positive integer', 400);
    }

    /**
     * `actions.backfill` mutation: enqueue deduped suggest_actions jobs for an
     * explicit scope (event_id / collection_id / resource_ids). Mutations are
     * CSRF-gated by Api::handle; ActionRun re-checks the actor capability.
     */
    private static function actionsBackfill(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $scope = array();
        if (array_key_exists('scope', $payload) && $payload['scope'] !== null) {
            if (!is_array($payload['scope'])) {
                self::error('invalid_scope', 'scope must be an object', 400);
            }
            $scope = $payload['scope'];
        }
        foreach (array('event_id', 'collection_id', 'resource_ids', 'limit') as $key) {
            if (array_key_exists($key, $payload)) {
                $scope[$key] = $payload[$key];
            }
        }
        return \Hmcc\Actions\ActionRun::backfill(self::currentUserId(), $scope);
    }

    /**
     * `jobs.list` read: paginated background job queue for hmcc_job_admin.
     * Service enforces auth/capability and input validation.
     */
    private static function jobsList(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $page = self::parseJobPagination($payload['page'] ?? null, 1, 'invalid_page');
        $perPage = self::parseJobPagination(
            $payload['per_page'] ?? null,
            \Hmcc\Jobs::DEFAULT_PER_PAGE,
            'invalid_per_page'
        );
        $status = null;
        if (array_key_exists('status', $payload) && $payload['status'] !== null) {
            if (!is_scalar($payload['status']) || is_bool($payload['status'])) {
                self::error('invalid_status', 'status must be a string', 400);
            }
            $status = (string) $payload['status'];
        }
        return \Hmcc\Jobs::list($page, $perPage, $status, self::currentUserId());
    }

    /**
     * `jobs.retry` mutation: requeue one failed/cancelled job (CSRF-gated by
     * Api::handle; capability/actor enforced by Jobs::retry).
     */
    private static function jobsRetry(array $input): array
    {
        self::requireAuthenticated();
        $payload = self::reviewPayload($input);
        $jobId = self::requirePositiveInt($payload, 'job_id');
        return \Hmcc\Jobs::retry($jobId, self::currentUserId());
    }

    private static function parseJobPagination($value, int $default, string $code): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/', trim($value))) {
            return (int) trim($value);
        }
        self::error($code, str_replace('_', ' ', $code) . ' must be a positive integer', 400);
    }

    private static function currentUserId(): int
    {
        $userId = (int) ($GLOBALS['userref'] ?? 0);
        if ($userId <= 0) {
            self::error('unauthenticated', 'Authentication required', 401);
        }
        return $userId;
    }

    private static function requirePositiveInt(array $input, string $key): int
    {
        if (!array_key_exists($key, $input) || !is_numeric($input[$key]) || (int) $input[$key] <= 0) {
            self::error('invalid_' . $key, "$key must be a positive integer", 400);
        }
        return (int) $input[$key];
    }

    /**
     * Configured field/collection IDs exposed to the frontend.
     */
    private static function fieldIds(): array
    {
        return array(
            'person_field' => Library::configInt('hmcc_person_field', 0),
            'action_field' => Library::configInt('hmcc_action_field', 0),
            'view_title_field' => Library::configInt('hmcc_view_title_field', 0),
            'filename_field' => Library::configInt('hmcc_filename_field', 0),
        );
    }
}

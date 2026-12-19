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
                if (!Auth::verifyCsrf($input['csrf_token'] ?? null)) {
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

<?php
/**
 * HMCC Workspace authentication and authorisation helpers.
 *
 * Built entirely on ResourceSpace core sessions, permissions and CSRF tokens:
 * no parallel auth/session system. Admin users (checkperm('a')) implicitly
 * hold every HMCC capability.
 */

namespace Hmcc;

class Auth
{
    /** Form id used for all HMCC Workspace CSRF tokens (spec §5.8). */
    public const CSRF_FORM_ID = 'hmcc_workspace';

    /**
     * Resolve the current ResourceSpace user session from the request cookie
     * (or `user` query param), mirroring authenticate.php's valid path but
     * returning a boolean instead of redirecting. On success calls
     * setup_user() so $userref/$usersession/$userpermissions are populated.
     */
    public static function resolveSession(): bool
    {
        $session_hash = isset($_COOKIE['user']) ? $_COOKIE['user'] : (isset($_GET['user']) ? $_GET['user'] : '');
        if (!is_string($session_hash) || $session_hash === '') {
            return false;
        }

        $select = new \PreparedStatementQuery();
        $select->sql = 'u.session = ?';
        $select->parameters = array('s', $session_hash);

        $userdata = validate_user($select, true);
        if (!is_array($userdata) || count($userdata) === 0) {
            return false;
        }

        setup_user($userdata[0]);
        return true;
    }

    /**
     * Is a ResourceSpace user currently authenticated?
     */
    public static function isAuthenticated(): bool
    {
        return isset($GLOBALS['userref']) && (int) $GLOBALS['userref'] > 0;
    }

    /**
     * Does the logged-in user hold a capability? Admin (checkperm('a'))
     * implicitly holds every HMCC capability.
     */
    public static function can(string $capability): bool
    {
        if (!self::isAuthenticated()) {
            return false;
        }
        if (checkperm('a')) {
            return true;
        }
        return checkperm($capability);
    }

    /**
     * Throw a 403 ApiException unless the user holds $capability.
     */
    public static function requireCapability(string $capability): void
    {
        if (!self::can($capability)) {
            Api::error('forbidden', 'You do not have permission to perform this action', 403);
        }
    }

    /**
     * Verify a ResourceSpace CSRF token against the current user session.
     */
    public static function verifyCsrf(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $session = $GLOBALS['usersession'] ?? null;
        if (!is_string($session) || $session === '') {
            return false;
        }
        return isValidCSRFToken($token, $session);
    }

    /**
     * Issue a ResourceSpace CSRF token for the current user session.
     */
    public static function csrfToken(): string
    {
        $session = $GLOBALS['usersession'] ?? '';
        return generateCSRFToken($session, self::CSRF_FORM_ID);
    }

    /**
     * Capability booleans exposed to the SPA bootstrap.
     */
    public static function capabilities(): array
    {
        return array(
            'library' => self::isAuthenticated(),
            'review'  => self::can('hmcc_review'),
            'manage_events' => self::can('hmcc_manage_events'),
            'people'  => self::can('hmcc_people_manage'),
            'actions' => self::can('hmcc_action_review'),
            'jobs'    => self::can('hmcc_job_admin'),
        );
    }
}

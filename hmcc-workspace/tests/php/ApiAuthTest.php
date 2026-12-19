<?php
/**
 * Auth/CSRF + JSON API envelope tests.
 *
 * Exercises Hmcc\Api::handle() directly (no HTTP), covering the Task 2
 * contract:
 *   - unauthenticated bootstrap -> 401 error envelope
 *   - admin bootstrap -> ok=true with a csrf_token string and capabilities
 *   - mutation without CSRF -> forbidden (403)
 *   - mutation with a valid CSRF token -> ok=true
 *
 * Read-only with respect to the demo database: the dummy mutation handler is
 * registered in memory only and performs no DB writes.
 */
function test_apiauth()
{
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Api.php';
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Auth.php';

    // Load plugin config so bootstrap field_ids reflect config.php defaults.
    include_plugin_config('hmcc_workspace');

    // Register a dummy mutation handler (no DB writes).
    Hmcc\Api::register(
        'hmcc_test_mutation',
        static function (array $input): array {
            return array('mutated' => true);
        },
        true
    );

    // Save the current (admin) session globals so we can simulate an
    // unauthenticated request and then restore the admin login.
    $saved = array(
        'userref' => $GLOBALS['userref'] ?? null,
        'username' => $GLOBALS['username'] ?? null,
        'userpermissions' => $GLOBALS['userpermissions'] ?? null,
        'usersession' => $GLOBALS['usersession'] ?? null,
    );

    // 1. Unauthenticated bootstrap -> 401 envelope.
    unset(
        $GLOBALS['userref'],
        $GLOBALS['username'],
        $GLOBALS['userpermissions'],
        $GLOBALS['usersession']
    );

    $unauth = Hmcc\Api::handle('bootstrap', array());
    test_assert(
        is_array($unauth)
            && ($unauth['ok'] ?? null) === false
            && ($unauth['status'] ?? null) === 401,
        'unauthenticated bootstrap should return ok=false status=401, got '
            . var_export($unauth, true)
    );

    // Restore the admin login.
    $GLOBALS['userref'] = $saved['userref'];
    $GLOBALS['username'] = $saved['username'];
    $GLOBALS['userpermissions'] = $saved['userpermissions'];
    $GLOBALS['usersession'] = $saved['usersession'];
    setup_user(get_user(1));

    // 2. Admin bootstrap -> ok=true, csrf_token string, capabilities + field ids.
    $boot = Hmcc\Api::handle('bootstrap', array());
    test_assert(
        is_array($boot) && ($boot['ok'] ?? null) === true,
        'admin bootstrap should be ok=true, got ' . var_export($boot, true)
    );
    test_assert(
        isset($boot['data']['csrf_token'])
            && is_string($boot['data']['csrf_token'])
            && $boot['data']['csrf_token'] !== '',
        'bootstrap should include a non-empty csrf_token string'
    );
    test_assert(
        isset($boot['data']['capabilities']['review'])
            && $boot['data']['capabilities']['review'] === true,
        'admin bootstrap should report capabilities.review=true'
    );
    test_assert(
        isset($boot['data']['field_ids']['person_field']),
        'bootstrap should include field_ids.person_field'
    );

    // 3. Mutation without CSRF -> forbidden.
    $noCsrf = Hmcc\Api::handle('hmcc_test_mutation', array());
    test_assert(
        is_array($noCsrf)
            && ($noCsrf['ok'] ?? null) === false
            && ($noCsrf['status'] ?? null) === 403
            && ($noCsrf['error']['code'] ?? null) === 'forbidden',
        'mutation without CSRF should be forbidden (403), got '
            . var_export($noCsrf, true)
    );

    // 4. Mutation with the valid token from bootstrap -> ok.
    $token = $boot['data']['csrf_token'];
    $withCsrf = Hmcc\Api::handle('hmcc_test_mutation', array('csrf_token' => $token));
    test_assert(
        is_array($withCsrf)
            && ($withCsrf['ok'] ?? null) === true
            && ($withCsrf['data']['mutated'] ?? null) === true,
        'mutation with a valid CSRF token should succeed, got '
            . var_export($withCsrf, true)
    );
}

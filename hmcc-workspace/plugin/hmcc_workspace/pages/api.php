<?php
/**
 * HMCC Workspace JSON API front controller (the only HTTP entry point).
 *
 * - Reads a JSON request body (multipart arrives in a later task).
 * - Resolves the ResourceSpace session; unauthenticated callers get a 401
 *   envelope rather than an HTML login redirect.
 * - Attaches the CSRF token from the X-HMCC-CSRF header and dispatches.
 * - Always emits JSON with a matching HTTP status; never leaks stack traces.
 */

require_once dirname(__DIR__) . '/include/Api.php';
require_once dirname(__DIR__) . '/include/Auth.php';

include __DIR__ . '/../../../include/boot.php';

// Ensure plugin config (field IDs) and language strings are loaded.
include_plugin_config('hmcc_workspace');

// Surface SQL errors as catchable exceptions rather than HTML output so the
// API always emits JSON. (We deliberately do NOT define core API_CALL here:
// it would make setup_user() reject download-limited users, which is wrong for
// an internal workflow API. ResourceSpace ACL checks are applied per action.)
$GLOBALS['use_error_exception'] = true;

// Read request input: multipart is accepted only for review.batches.upload;
// all other actions keep the JSON request contract.
$raw = '';
$input = array();
$action = '';
$multipartError = null;
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isMultipart = str_contains($contentType, 'multipart/form-data');

if ($isMultipart) {
    $postAction = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $getAction = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
    $action = $postAction !== '' ? $postAction : $getAction;

    if ($action !== 'review.batches.upload') {
        $multipartError = 'Multipart requests are only supported for review.batches.upload';
    } else {
        foreach ($_POST as $key => $value) {
            if (is_string($key) && $key !== 'action' && is_scalar($value)) {
                $input[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }
        $input['action'] = $action;

        if (isset($_FILES['file']) && is_array($_FILES['file'])) {
            $file = $_FILES['file'];
            if (is_array($file['tmp_name'] ?? null)) {
                // Only one file per request is accepted by this endpoint.
                $input['file'] = array('name' => '', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE, 'type' => '');
            } else {
                $tmpName = (string) ($file['tmp_name'] ?? '');
                $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($error === UPLOAD_ERR_OK && ($tmpName === '' || !is_uploaded_file($tmpName))) {
                    $error = UPLOAD_ERR_NO_FILE;
                }
                $input['file'] = array(
                    'name' => (string) ($file['name'] ?? ''),
                    'tmp_name' => $tmpName,
                    'size' => (int) ($file['size'] ?? 0),
                    'error' => $error,
                    'type' => (string) ($file['type'] ?? ''),
                );
            }
        }
    }
} else {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }

    if (isset($input['action']) && is_string($input['action'])) {
        $action = $input['action'];
    } elseif (isset($_GET['action']) && is_string($_GET['action'])) {
        $action = $_GET['action'];
    }
}

// Attach the CSRF token from the X-HMCC-CSRF header for mutation actions.
if (isset($_SERVER['HTTP_X_HMCC_CSRF'])) {
    $input['csrf_token'] = (string) $_SERVER['HTTP_X_HMCC_CSRF'];
}

try {
    if ($multipartError !== null) {
        throw new \Hmcc\ApiException('unsupported_media_type', $multipartError, 415);
    }

    // Resolve the ResourceSpace session (no HTML redirect here).
    \Hmcc\Auth::resolveSession();

    $envelope = \Hmcc\Api::handle($action, $input);
    $status = ($envelope['ok'] ?? false) ? 200 : (int) ($envelope['status'] ?? 500);
} catch (\Hmcc\ApiException $e) {
    $envelope = array(
        'ok' => false,
        'status' => $e->status,
        'error' => array('code' => $e->errorCode, 'message' => $e->getMessage()),
    );
    $status = $e->status;
} catch (\Throwable $e) {
    // Never expose internals to API clients.
    debug('HMCC API uncaught error: ' . $e->getMessage());
    $envelope = array(
        'ok' => false,
        'status' => 500,
        'error' => array('code' => 'internal_error', 'message' => 'Internal server error'),
    );
    $status = 500;
}

http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($envelope);

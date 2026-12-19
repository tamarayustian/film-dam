<?php
/**
 * Authenticated face crop endpoint (binary JPEG).
 *
 * GET /plugins/hmcc_workspace/pages/face_crop.php?observation_id=<id>
 *
 * Resolves the ResourceSpace session from the cookie, verifies the caller has
 * a face-review capability (people/review/manage events; admin implicit),
 * validates the observation and readable resource, clamps the stored bbox
 * against the ResourceSpace preview image and returns image/jpeg. Errors use
 * matching HTTP status codes with safe plain-text messages; no filesystem
 * paths are ever returned.
 */

$pluginRoot = dirname(__DIR__);
require_once $pluginRoot . '/include/Auth.php';
require_once $pluginRoot . '/include/Api.php';
require_once $pluginRoot . '/include/People/PeopleService.php';

$suppress_headers = true;
require_once __DIR__ . '/../../../include/boot.php';
include_plugin_config('hmcc_workspace');

$GLOBALS['use_error_exception'] = true;

function hmcc_face_crop_error(int $status, string $code, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $code . ': ' . $message;
    exit;
}

try {
    \Hmcc\Auth::resolveSession();

    $rawId = $_GET['observation_id'] ?? ($_GET['id'] ?? '');
    if (!is_string($rawId) && !is_int($rawId)) {
        hmcc_face_crop_error(400, 'invalid_observation_id', 'observation_id must be a positive integer');
    }
    if (!is_numeric($rawId) || (int) $rawId <= 0 || (string) (int) $rawId !== trim((string) $rawId)) {
        hmcc_face_crop_error(400, 'invalid_observation_id', 'observation_id must be a positive integer');
    }

    $crop = \Hmcc\People\PeopleService::faceCrop((int) $rawId);
    $bytes = $crop['bytes'] ?? '';
    if (!is_string($bytes) || $bytes === '') {
        hmcc_face_crop_error(404, 'crop_unavailable', 'Face crop is not available');
    }

    http_response_code(200);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="face.jpg"');
    echo $bytes;
    exit;
} catch (\Hmcc\ApiException $e) {
    hmcc_face_crop_error($e->status, $e->errorCode, $e->getMessage());
} catch (\Throwable $e) {
    debug('HMCC face crop error: ' . $e->getMessage());
    hmcc_face_crop_error(500, 'internal_error', 'Could not generate face crop');
}

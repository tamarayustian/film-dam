<?php
// Upload a synthetic fixture via ResourceSpace core create_resource/upload_file
// and invoke the upload_original_extra hook (same path as pages/upload_batch.php)
// so the adapted s3_storage plugin moves the original to MinIO and leaves a
// zero-byte placeholder + local previews in the filestore.
// Usage: php upload_fixture.php <fixture_path> [title]
declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "usage: upload_fixture.php <fixture_path> [title]\n");
    exit(2);
}
$fixture = $argv[1];
$title = $argv[2] ?? 'HMCC staging smoke fixture';
if (!is_file($fixture)) {
    fwrite(STDERR, "fixture not found: $fixture\n");
    exit(1);
}

$suppress_headers = true;
require '/var/www/resourcespace/include/boot.php';
require_once '/var/www/resourcespace/include/image_processing.php';
setup_user(get_user(1));
$GLOBALS['use_error_exception'] = true;

$ref = (int) create_resource(1, 0, 1, 'hmcc_staging_smoke', 'jpg', false);
if ($ref <= 0) {
    fwrite(STDERR, "create_resource failed\n");
    exit(1);
}
update_field($ref, 8, $title);

$uploaded = upload_file($ref, true, false, false, $fixture, false, false);
if (!$uploaded) {
    fwrite(STDERR, "upload_file failed for ref $ref\n");
    exit(1);
}

$resource = get_resource_data($ref);
$extension = (string) ($resource['file_extension'] ?? '');
$original_path = get_resource_path($ref, true, '', false, $extension);
$s3_object = s3_object_path($original_path);
$before_size = is_file($original_path) ? filesize_unlimited($original_path) : -1;

$hook_result = hook('upload_original_extra', '', array($ref));
if ($hook_result !== true) {
    fwrite(STDERR, "upload_original_extra hook did not upload ref $ref (result=" . var_export($hook_result, true) . ")\n");
    exit(1);
}

clearstatcache(true, $original_path);
$after_size = is_file($original_path) ? filesize_unlimited($original_path) : -1;
$preview_scr = get_resource_path($ref, true, 'scr', false, 'jpg');
$preview_thm = get_resource_path($ref, true, 'thm', false, 'jpg');
$s3_exists = s3_object_exists($s3_object);
$s3_head = $s3_exists ? s3_object_head($s3_object) : false;
$s3_remote_size = $s3_head ? (int) $s3_head['ContentLength'] : -1;

// Local files in the resource directory (previews + original placeholder).
$dir = dirname($original_path);
$local_files = array();
if (is_dir($dir)) {
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_file($full)) {
            $local_files[$entry] = filesize_unlimited($full);
        }
    }
}
ksort($local_files);

echo json_encode(array(
    'ref' => $ref,
    'extension' => $extension,
    'title' => $title,
    'file_size' => (int) ($resource['file_size'] ?? 0),
    's3_key' => $s3_object,
    's3_exists' => $s3_exists,
    's3_remote_size' => $s3_remote_size,
    'local_original_path' => $original_path,
    'local_original_size_before_upload_hook' => $before_size,
    'local_original_size_after_upload_hook' => $after_size,
    'preview_scr_path' => $preview_scr,
    'preview_scr_exists' => is_file($preview_scr) && filesize_unlimited($preview_scr) > 1,
    'preview_thm_path' => $preview_thm,
    'preview_thm_exists' => is_file($preview_thm) && filesize_unlimited($preview_thm) > 1,
    'local_files' => $local_files,
)) . "\n";

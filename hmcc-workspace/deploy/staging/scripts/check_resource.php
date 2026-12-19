<?php
// Inspect a staging resource: DB row, local filestore placeholder/previews and
// whether the expected S3 object exists. Also exercises the plugin download
// hooks in a synthetic pagename=download context (in addition to HTTP download
// in smoke.sh) and verifies byte equality via SHA-256.
// Usage: php check_resource.php <ref>
declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "usage: check_resource.php <ref>\n");
    exit(2);
}
$ref = (int) $argv[1];
$suppress_headers = true;
require '/var/www/resourcespace/include/boot.php';
setup_user(get_user(1));

$resource = get_resource_data($ref);
if (!is_array($resource)) {
    echo json_encode(array('ref' => $ref, 'resource_exists' => false)) . "\n";
    exit(1);
}
$extension = (string) $resource['file_extension'];
$original_path = get_resource_path($ref, true, '', false, $extension);
$s3_key = s3_object_path($original_path);
$preview_scr = get_resource_path($ref, true, 'scr', false, 'jpg');
$dir = dirname($original_path);
$local_files = array();
if (is_dir($dir)) {
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $full = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_file($full)) $local_files[$entry] = filesize_unlimited($full);
    }
}
ksort($local_files);

// Simulate download.php's plugin hooks (download_resource_extra +
// modifydownloadpath2) in the 'download' page context.
$pagename = 'download';
$GLOBALS['pagename'] = 'download';
require_once '/var/www/resourcespace/plugins/s3_storage/hooks/download.php';
$download_extra = hook('download_resource_extra', '', array($original_path));
$modified = hook('modifydownloadpath2', '', array($download_extra));
$download_sha = null;
$download_bytes = null;
if (is_string($modified) && $modified !== '' && is_file($modified)) {
    $download_bytes = filesize_unlimited($modified);
    $download_sha = hash_file('sha256', $modified);
    hook('beforedownloadresourceexit', '', array($download_extra));
}

$head = s3_object_exists($s3_key) ? s3_object_head($s3_key) : false;
echo json_encode(array(
    'ref' => $ref,
    'resource_exists' => true,
    'file_extension' => $extension,
    'file_size' => (int)$resource['file_size'],
    's3_key' => $s3_key,
    's3_exists' => s3_object_exists($s3_key),
    's3_remote_size' => $head ? (int)$head['ContentLength'] : -1,
    'local_original_path' => $original_path,
    'local_original_size' => is_file($original_path) ? filesize_unlimited($original_path) : -1,
    'preview_scr_path' => $preview_scr,
    'preview_scr_exists' => is_file($preview_scr) && filesize_unlimited($preview_scr) > 1,
    'local_files' => $local_files,
    'download_hook_status' => is_array($download_extra) ? ($download_extra['status'] ?? null) : null,
    'download_hook_modified_path' => $modified,
    'download_hook_bytes' => $download_bytes,
    'download_hook_sha256' => $download_sha,
)) . "\n";

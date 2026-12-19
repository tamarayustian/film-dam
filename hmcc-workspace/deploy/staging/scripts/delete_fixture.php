<?php
// Delete a disposable staging resource via ResourceSpace core delete_resource()
// and verify the S3 original and local resource directory/previews are removed.
// Usage: php delete_fixture.php <ref>
declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "usage: delete_fixture.php <ref>\n");
    exit(2);
}
$ref = (int) $argv[1];
$suppress_headers = true;
require '/var/www/resourcespace/include/boot.php';
setup_user(get_user(1));
$GLOBALS['use_error_exception'] = true;

$resource = get_resource_data($ref);
if (!is_array($resource)) {
    echo json_encode(array(
        'ref' => $ref,
        'resource_existed' => false,
        'deleted' => true,
        'row_exists_after' => false,
        's3_exists_after_delete' => false,
        'resource_dir_exists_after' => false,
        'preview_exists_after' => false,
        'local_files_before' => array(),
        'local_files_after' => array(),
    )) . "\n";
    exit(0);
}
$extension = (string) $resource['file_extension'];
$original_path = get_resource_path($ref, true, '', false, $extension);
$s3_key = s3_object_path($original_path);
$resource_dir = dirname($original_path);
$preview_scr = get_resource_path($ref, true, 'scr', false, 'jpg');
$local_files_before = is_dir($resource_dir) ? array_values(array_diff(scandir($resource_dir), array('.', '..'))) : array();

// ResourceSpace core delete_resource() first moves a resource to the configured
// deletion state; a second call permanently deletes it (purge semantics).
$deleted = delete_resource($ref);
$still_present = (int) ps_value(
    'SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?',
    array('i', $ref),
    0
);
if ($still_present > 0) {
    // The first delete_resource() updated archive state; drop the cached row
    // so the second call takes the permanent-deletion branch.
    unset($GLOBALS['get_resource_data_cache'][$ref]);
    $deleted = delete_resource($ref) && $deleted;
}
clearstatcache();
$row_exists = (int) ps_value(
    'SELECT COUNT(*) AS `value` FROM resource WHERE ref = ?',
    array('i', $ref),
    0
) > 0;
$s3_exists_after = s3_object_exists($s3_key);
$dir_exists = is_dir($resource_dir);
$preview_exists = is_file($preview_scr);
$local_files_after = is_dir($resource_dir) ? array_values(array_diff(scandir($resource_dir), array('.', '..'))) : array();

echo json_encode(array(
    'ref' => $ref,
    's3_key' => $s3_key,
    'resource_existed' => true,
    'delete_returned' => (bool)$deleted,
    'row_exists_after' => $row_exists,
    's3_exists_after_delete' => $s3_exists_after,
    'resource_dir_exists_after' => $dir_exists,
    'preview_exists_after' => $preview_exists,
    'local_files_before' => array_values($local_files_before),
    'local_files_after' => array_values($local_files_after),
)) . "\n";
exit(($deleted && !$row_exists && !$s3_exists_after && !$dir_exists) ? 0 : 1);

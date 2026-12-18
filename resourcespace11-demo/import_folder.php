<?php
/**
 * Bulk-import a folder of files as ResourceSpace resources.
 *
 * Usage (inside the container):
 *   php /tmp/rs_import.php [--dir=/import] [--limit=N] [--dry-run] [--quiet]
 *
 * Idempotent-ish: skips files already imported, matched on the "originalfilename"
 * field (51), so re-running after a partial failure does not create duplicates.
 * Checksums cannot be used: resource.file_checksum stays empty unless
 * $file_upload_block_duplicates is enabled (it is not, by default), so
 * check_duplicate_checksum() always returns nothing.
 */
include "/var/www/resourcespace/include/boot.php";
include_once "/var/www/resourcespace/include/image_processing.php";

// ---- CLI options -----------------------------------------------------------
$dir      = "/import";
$limit    = 0;
$dryrun   = false;
$quiet    = false;
foreach (array_slice($argv, 1) as $a) {
    if (strpos($a, "--dir=")     === 0) $dir    = substr($a, 6);
    if (strpos($a, "--limit=")   === 0) $limit  = (int) substr($a, 8);
    if ($a === "--dry-run")             $dryrun = true;
    if ($a === "--quiet")               $quiet  = true;
}

function logline($msg, $quiet) {
    if (!$quiet) echo $msg . "\n";
}

// ---- user context ----------------------------------------------------------
setup_user(get_user(1));
if (!checkperm("c")) {
    fwrite(STDERR, "FATAL: user 1 lacks resource-create permission\n");
    exit(1);
}

// ---- extension -> resource type -------------------------------------------
$types = array("jpg" => 1, "jpeg" => 1, "png" => 1, "gif" => 1, "tif" => 1, "tiff" => 1,
               "webp" => 1, "psd" => 1, "ai" => 1, "eps" => 1,
               "mp4" => 3, "mov" => 3, "avi" => 3, "mkv" => 3, "m4v" => 3, "webm" => 3);

// already-imported filenames, so a re-run does not duplicate work
$existing = array();
foreach (ps_query("SELECT value FROM resource_data WHERE resource_type_field=? AND value IS NOT NULL AND value<>''", array("i", 51)) as $r) {
    $existing[strtolower($r["value"])] = true;
}

// ---- scan ------------------------------------------------------------------
$files = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $name = $f->getBasename();
    if ($name[0] === "." || strtolower($name) === ".ds_store") continue;
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset($types[$ext])) {
        logline("SKIP (unsupported type): " . $f->getPathname(), $quiet);
        continue;
    }
    $files[] = $f->getPathname();
}
sort($files);

$total = count($files);
if ($limit > 0) $files = array_slice($files, 0, $limit);
logline(sprintf("Found %d importable file(s) in %s (processing %d)", $total, $dir, count($files)), $quiet);

if ($dryrun) {
    foreach ($files as $f) echo "DRY: $f\n";
    exit(0);
}

// ---- import ----------------------------------------------------------------
$created = 0;
$skipped = 0;
$failed  = 0;
$t0      = microtime(true);

foreach ($files as $path) {
    $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $type = $types[$ext];
    $key  = strtolower(basename($path));

    if (isset($existing[$key])) {
        logline("SKIP (already imported): $path", $quiet);
        $skipped++;
        continue;
    }

    // archive=0 (Active) explicitly: with archive=999 create_resource() scans
    // checkperm("e-2") upwards and lands on -2 (pending submission) because the
    // admin group carries e-2. That would leave imports invisible in search.
    $ref = create_resource($type, 0, 1);
    if ($ref === false) {
        fwrite(STDERR, "FAIL (create_resource): $path\n");
        $failed++;
        continue;
    }

    // deletesource=false: the folder is a read-only bind mount, and we never
    // want an import to destroy the user's originals.
    $ok = upload_file($ref, false, false, false, $path, false, false);
    if ($ok === false || $ok === 0) {
        fwrite(STDERR, "FAIL (upload_file) resource $ref: $path\n");
        ps_query("DELETE FROM resource WHERE ref=?", array("i", $ref));
        $failed++;
        continue;
    }

    // upload_file only fills the "originalfilename" field (51); it never sets
    // the title field, so every resource would otherwise display blank.
    global $view_title_field;
    $title = pathinfo(basename($path), PATHINFO_FILENAME);
    if (!update_field($ref, $view_title_field, $title)) {
        fwrite(STDERR, "WARN (title) resource $ref: could not set title\n");
    }

    $existing[$key] = true;
    $created++;
    logline(sprintf("OK  %-6d %s", $ref, substr($path, strlen($dir) + 1)), $quiet);
}

$elapsed = round(microtime(true) - $t0, 1);
logline(sprintf("\nDone in %ss. created=%d skipped=%d failed=%d", $elapsed, $created, $skipped, $failed), $quiet);
exit($failed > 0 ? 1 : 0);

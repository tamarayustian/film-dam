<?php
/**
 * HMCC Workspace PHP test runner (TDD).
 *
 * Runs inside the ResourceSpace 11 container. Boots ResourceSpace, activates
 * the hmcc_workspace plugin, installs its schema (idempotently), then runs
 * one or more *Test.php files and reports PASS/FAIL per test.
 *
 * Usage (from the container, with cwd /var/www/resourcespace):
 *   php run.php [TestFile.php]
 */

// Avoid header()/browser noise when running from the CLI.
$suppress_headers = true;

require '/var/www/resourcespace/include/boot.php';

// Run as the admin user so plugin activation and schema install have a
// valid actor/context.
setup_user(get_user(1));

// Surface SQL errors as catchable exceptions (ResourceSpace's errorhandler
// otherwise prints and exits 0, masking setup failures).
$GLOBALS['use_error_exception'] = true;

try {
    // Activate the plugin (idempotent) and install its schema + seed rows
    // (idempotent). Explicit path so we don't depend on the boot-time plugin
    // list.
    activate_plugin('hmcc_workspace');
    CheckDBStruct('/var/www/resourcespace/plugins/hmcc_workspace/dbstruct', false);

    // Apply UNIQUE + NOT NULL constraints that CheckDBStruct cannot express.
    require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Schema.php';
    hmcc_apply_schema_constraints();
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL setup: " . $e->getMessage() . "\n");
    exit(1);
}

// ---- tiny assertion harness -----------------------------------------------
$GLOBALS['__hmcc_failures'] = array();

function test_assert($condition, $message)
{
    if (!$condition) {
        $GLOBALS['__hmcc_failures'][] = $message;
    }
}

// ---- discover tests --------------------------------------------------------
$requested = (isset($argv[1]) && $argv[1] !== '') ? basename($argv[1]) : null;
$files = array();
if ($requested !== null) {
    $files[] = $requested;
} else {
    foreach (glob(__DIR__ . '/*Test.php') as $path) {
        $files[] = basename($path);
    }
    sort($files);
}

$failed = false;
foreach ($files as $file) {
    $name = basename($file, '.php'); // e.g. "BootstrapTest"
    // Convention: BootstrapTest.php defines test_bootstrap().
    $func = 'test_' . strtolower(substr($name, 0, strlen($name) - 4));

    $path = __DIR__ . '/' . $file;
    if (!is_file($path)) {
        echo "FAIL $name: test file not found\n";
        $failed = true;
        continue;
    }

    require_once $path;
    if (!function_exists($func)) {
        echo "FAIL $name: function $func() not defined\n";
        $failed = true;
        continue;
    }

    $GLOBALS['__hmcc_failures'] = array();
    try {
        $func();
    } catch (Throwable $e) {
        $GLOBALS['__hmcc_failures'][] = 'exception: ' . $e->getMessage();
    }

    if (count($GLOBALS['__hmcc_failures']) === 0) {
        echo "PASS $name\n";
    } else {
        echo "FAIL $name: " . implode('; ', $GLOBALS['__hmcc_failures']) . "\n";
        $failed = true;
    }
}

exit($failed ? 1 : 0);

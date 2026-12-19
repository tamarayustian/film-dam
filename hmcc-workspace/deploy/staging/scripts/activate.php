<?php
// Activate hmcc_workspace + adapted s3_storage plugins and install the HMCC
// schema in the local staging ResourceSpace database. Idempotent.
declare(strict_types=1);

$suppress_headers = true;
require '/var/www/resourcespace/include/boot.php';
setup_user(get_user(1));
$GLOBALS['use_error_exception'] = true;

foreach (array('s3_storage', 'hmcc_workspace') as $plugin) {
    if (!activate_plugin($plugin)) {
        fwrite(STDERR, "staging_activate: failed to activate plugin $plugin\n");
        exit(1);
    }
    $version = ps_value(
        'SELECT inst_version AS `value` FROM plugins WHERE name = ?',
        array('s', $plugin),
        null
    );
    if ($version === null || $version === '') {
        fwrite(STDERR, "staging_activate: plugin $plugin is not active after activation\n");
        exit(1);
    }
}

// Local staging convenience/idempotency: bootstrap patches the generated
// scramble key after setup.php created the admin password hash with the
// setup-time key, so re-hash the admin password with the current config key.
$admin_user = getenv('HMCC_STAGING_ADMIN_USER') ?: 'admin';
$admin_password = getenv('HMCC_STAGING_ADMIN_PASSWORD') ?: '';
if ($admin_password !== '') {
    $user_ref = get_user_by_username($admin_user);
    if ($user_ref !== false) {
        $user_data = get_user($user_ref);
        if (
            !is_array($user_data)
            || !rs_password_verify($admin_password, (string) $user_data['password'], array('username' => $user_data['username']))
        ) {
            $username = is_array($user_data) ? $user_data['username'] : $admin_user;
            ps_query(
                'UPDATE user SET password = ? WHERE ref = ?',
                array('s', rs_password_hash("RS{$username}{$admin_password}"), 'i', $user_ref)
            );
        }
    }
}

CheckDBStruct('/var/www/resourcespace/plugins/hmcc_workspace/dbstruct', true);
require_once '/var/www/resourcespace/plugins/hmcc_workspace/include/Schema.php';
hmcc_apply_schema_constraints();

$tables = array(
    'hmcc_event', 'hmcc_batch', 'hmcc_item',
    'hmcc_duplicate_run', 'hmcc_duplicate_group', 'hmcc_duplicate_member',
    'hmcc_action_label', 'hmcc_action_suggestion',
    'hmcc_person', 'hmcc_face_observation', 'hmcc_face_cluster', 'hmcc_face_cluster_member',
    'hmcc_job', 'hmcc_audit',
);
$rows = ps_query("SHOW TABLES LIKE 'hmcc\\_%'", array(), '', -1, false);
$found = array();
foreach ($rows as $row) {
    $found[] = reset($row);
}
$missing = array_diff($tables, $found);
if (count($missing) > 0) {
    fwrite(STDERR, 'staging_activate: missing tables: ' . implode(', ', $missing) . "\n");
    exit(1);
}
$labels = (int) ps_value('SELECT COUNT(*) AS `value` FROM hmcc_action_label', array(), 0);
echo "staging_activate: plugins=s3_storage,hmcc_workspace active; 14 hmcc_* tables present; action_labels=$labels\n";

<?php
/**
 * HMCC Workspace review setup/config page.
 *
 * Admin/lead page for mapping the library workspace and required metadata
 * fields, then running Setup::ensureStructure() to create/find Library,
 * _Review and _Quarantine collections and seed action-label nodes.
 */

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';
include_plugin_config('hmcc_workspace');

require_once dirname(__DIR__) . '/include/Api.php';
require_once dirname(__DIR__) . '/include/Auth.php';
require_once dirname(__DIR__) . '/include/Library.php';
require_once dirname(__DIR__) . '/include/Review/Setup.php';

$GLOBALS['use_error_exception'] = true;

$message = null;
$error = null;
$result = null;

$workspaceId = \Hmcc\Library::configInt('hmcc_library_workspace_id', 0);
$personField = \Hmcc\Library::configInt('hmcc_person_field', 29);
$actionField = \Hmcc\Library::configInt('hmcc_action_field', 0);

if (!\Hmcc\Auth::isAuthenticated() || !\Hmcc\Auth::can('hmcc_manage_events')) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>HMCC Review Setup</title></head><body>';
    echo '<h1>HMCC Review Setup</h1><p>You do not have permission to manage HMCC event setup.</p></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!\Hmcc\Auth::verifyCsrf($csrf)) {
        http_response_code(403);
        $error = 'Invalid or missing CSRF token. Reload the page and try again.';
    } else {
        $workspaceId = isset($_POST['workspace_id']) && is_numeric($_POST['workspace_id']) ? (int) $_POST['workspace_id'] : 0;
        $personField = isset($_POST['person_field']) && is_numeric($_POST['person_field']) ? (int) $_POST['person_field'] : 0;
        $actionField = isset($_POST['action_field']) && is_numeric($_POST['action_field']) ? (int) $_POST['action_field'] : 0;

        $stored = get_plugin_config('hmcc_workspace');
        $config = is_array($stored) ? $stored : array();
        $config['hmcc_library_workspace_id'] = $workspaceId;
        $config['hmcc_person_field'] = $personField;
        $config['hmcc_action_field'] = $actionField;
        set_plugin_config('hmcc_workspace', $config);
        $GLOBALS['hmcc_library_workspace_id'] = $workspaceId;
        $GLOBALS['hmcc_person_field'] = $personField;
        $GLOBALS['hmcc_action_field'] = $actionField;
        clear_query_cache('plugins');
        clear_query_cache('schema');

        try {
            $result = \Hmcc\Review\Setup::ensureStructure($workspaceId);
            $message = 'Review setup complete.';
        } catch (\Hmcc\ApiException $e) {
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            $error = 'Setup failed. Check the ResourceSpace error log for details.';
        }
    }
}

$kwFields = ps_query(
    'SELECT ref, name FROM resource_type_field WHERE type = ? ORDER BY ref ASC',
    array('i', FIELD_TYPE_DYNAMIC_KEYWORDS_LIST)
);
$csrfToken = \Hmcc\Auth::csrfToken();
$pluginUrl = ($GLOBALS['baseurl_short'] ?? '') . 'plugins/hmcc_workspace/pages/index.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>HMCC Review Setup</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 24px; color: #1a1a1a; background: #f4f6f8; }
    .hmcc-setup { max-width: 760px; background: #fff; padding: 24px; border-radius: 10px; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
    h1 { margin-top: 0; color: #00558c; }
    label { display: block; font-weight: 600; margin: 16px 0 4px; }
    input[type=number] { width: 220px; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; }
    button { margin-top: 20px; padding: 10px 18px; background: #00558c; color: #fff; border: 0; border-radius: 6px; font-weight: 600; cursor: pointer; }
    .hmcc-msg { padding: 12px; border-radius: 6px; margin: 16px 0; }
    .hmcc-ok { background: #e7f6ec; color: #14532d; }
    .hmcc-err { background: #fdecec; color: #7f1d1d; }
    .hmcc-muted { color: #5a6572; font-size: .92rem; }
    code { background: #eef3f8; padding: 1px 4px; border-radius: 4px; }
    table { border-collapse: collapse; margin-top: 8px; width: 100%; }
    th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e3e8ee; }
  </style>
</head>
<body>
  <div class="hmcc-setup">
    <h1>HMCC Review Setup</h1>
    <p class="hmcc-muted">Map the library workspace and required metadata fields, then create/find the
      <code>Library</code>, <code>_Review</code> and <code>_Quarantine</code> collections with FILM-role ACLs.</p>

    <?php if ($message !== null): ?>
      <p class="hmcc-msg hmcc-ok" role="status"><?php echo escape($message); ?>
        <a href="<?php echo escape($pluginUrl); ?>">Open the HMCC Workspace</a>
      </p>
    <?php endif; ?>
    <?php if ($error !== null): ?>
      <p class="hmcc-msg hmcc-err" role="alert"><?php echo escape($error); ?></p>
    <?php endif; ?>

    <form method="post" action="">
      <input type="hidden" name="csrf_token" value="<?php echo escape($csrfToken); ?>">

      <label for="workspace_id">Library workspace collection ID</label>
      <input id="workspace_id" name="workspace_id" type="number" min="0" value="<?php echo (int) $workspaceId; ?>">
      <p class="hmcc-muted">Enter the ResourceSpace collection ID of the library workspace (leave 0 to find/create <code>HMCC FILM Library</code>).</p>

      <label for="person_field">Person metadata field ID</label>
      <input id="person_field" name="person_field" type="number" min="1" value="<?php echo (int) $personField; ?>">
      <p class="hmcc-muted">Must be a text or fixed-list field (default 29, the personal-data person field).</p>

      <label for="action_field">Actions metadata field ID</label>
      <input id="action_field" name="action_field" type="number" min="0" value="<?php echo (int) $actionField; ?>">
      <p class="hmcc-muted">Must be an existing Dynamic Keywords List field. The ten action labels are mapped to nodes in this field.</p>

      <table aria-label="Available Dynamic Keywords List fields">
        <thead><tr><th>Field ID</th><th>Name</th></tr></thead>
        <tbody>
          <?php foreach ($kwFields as $field): ?>
            <tr>
              <td><?php echo (int) $field['ref']; ?></td>
              <td><?php echo escape((string) $field['name']); ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (count($kwFields) === 0): ?>
            <tr><td colspan="2">No Dynamic Keywords List fields exist yet. Create one in ResourceSpace metadata setup first.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>

      <button type="submit">Run review setup</button>
    </form>

    <h2>Current mapping</h2>
    <ul>
      <li>Workspace: <code><?php echo (int) \Hmcc\Library::configInt('hmcc_library_workspace_id', 0); ?></code></li>
      <li>Library collection: <code><?php echo (int) \Hmcc\Library::configInt('hmcc_library_collection_id', 0); ?></code></li>
      <li>_Review (staging) collection: <code><?php echo (int) \Hmcc\Library::configInt('hmcc_staging_collection_id', 0); ?></code></li>
      <li>_Quarantine collection: <code><?php echo (int) \Hmcc\Library::configInt('hmcc_quarantine_collection_id', 0); ?></code></li>
    </ul>
    <?php if (is_array($result)): ?>
      <p class="hmcc-muted">Last run IDs:
        Library <?php echo (int) ($result['library_id'] ?? 0); ?>,
        _Review <?php echo (int) ($result['review_id'] ?? 0); ?>,
        _Quarantine <?php echo (int) ($result['quarantine_id'] ?? 0); ?>.</p>
    <?php endif; ?>
  </div>
</body>
</html>

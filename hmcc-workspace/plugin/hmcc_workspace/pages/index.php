<?php
/**
 * HMCC Workspace SPA shell.
 *
 * Requires an authenticated ResourceSpace session (authenticate.php redirects
 * anonymous visitors to the login page with a return URL back here). Renders a
 * minimal standalone shell — no ResourceSpace legacy header/footer — that
 * bootstraps the React/Vite bundle from gfx/frontend/ with cache-busting.
 */

include __DIR__ . '/../../../include/boot.php';
include __DIR__ . '/../../../include/authenticate.php';

include_plugin_config('hmcc_workspace');
register_plugin_language('hmcc_workspace');

require_once dirname(__DIR__) . '/include/Api.php';
require_once dirname(__DIR__) . '/include/Auth.php';

// Shared bootstrap payload (same CSRF token source as the `bootstrap` action).
$bootstrap = \Hmcc\Api::bootstrapData();

// Locate the Vite build manifest to resolve hashed asset filenames.
$frontend_dir = __DIR__ . '/../gfx/frontend';
$manifest = null;
foreach (array("$frontend_dir/manifest.json", "$frontend_dir/.vite/manifest.json") as $candidate) {
    if (is_file($candidate)) {
        $decoded = json_decode((string) file_get_contents($candidate), true);
        if (is_array($decoded)) {
            $manifest = $decoded;
        }
        break;
    }
}

$entry_js = '';
$entry_css = array();
if (is_array($manifest)) {
    $entry = isset($manifest['index.html']) ? $manifest['index.html'] : reset($manifest);
    if (is_array($entry)) {
        if (isset($entry['file']) && is_string($entry['file'])) {
            $entry_js = $entry['file'];
        }
        if (isset($entry['css']) && is_array($entry['css'])) {
            $entry_css = $entry['css'];
        }
    }
}

$plugin_url = ($baseurl_short ?? '') . 'plugins/hmcc_workspace';
$reload_key = (int) ($css_reload_key ?? 0);
$title = $lang['hmcc-workspace-title'] ?? 'HMCC Workspace';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?php echo escape($title); ?></title>
<?php foreach ($entry_css as $css): ?>
  <link rel="stylesheet" href="<?php echo $plugin_url . '/gfx/frontend/' . $css; ?>?css_reload_key=<?php echo $reload_key; ?>">
<?php endforeach; ?>
</head>
<body>
  <div id="hmcc-root"></div>
  <script>
    window.HMCC_BOOTSTRAP = <?php echo json_encode($bootstrap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
  </script>
<?php if ($entry_js !== ''): ?>
  <script type="module" src="<?php echo $plugin_url . '/gfx/frontend/' . $entry_js; ?>?css_reload_key=<?php echo $reload_key; ?>"></script>
<?php endif; ?>
</body>
</html>

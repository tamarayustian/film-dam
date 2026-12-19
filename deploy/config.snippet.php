<?php
/**
 * HMCC FILM Workspace top navigation link (config-only snippet).
 *
 * Paste into the running ResourceSpace instance's `include/config.php`
 * (never modify ResourceSpace core files). ResourceSpace renders this link
 * in the legacy top navigation and opens the modern workspace shell at
 * /plugins/hmcc_workspace/pages/index.php using the current session.
 *
 * If config.php already defines custom top-nav entries, append this entry
 * with the next free numeric index instead of 0.
 */

$custom_top_nav = isset($custom_top_nav) && is_array($custom_top_nav) ? $custom_top_nav : array();

$custom_top_nav[0] = array(
    "title" => "FILM Workspace",
    "link" => "$baseurl/plugins/hmcc_workspace/pages/index.php",
    "modal" => false,
);

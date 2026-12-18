<?php
###############################
## ResourceSpace
## Local Configuration Script
###############################

# All custom settings should be entered in this file.
# Options may be copied from config.default.php and configured here.

# MySQL database settings
$mysql_server = 'db';
$mysql_username = 'resourcespace';
$mysql_password = 'admin123';
$mysql_db = 'resourcespace';

$mysql_bin_path = '/usr/bin';

# Base URL of the installation
$baseurl = 'http://localhost:8082';

# Email settings
$email_notify = 'tamara@example.com';
$email_from = 'dam@example.org';
# Secure keys
$spider_password = '8570957e30eceeb136e850712ee135e7a88951cdb2bcabe093270efa32e6235e';
$scramble_key = '257770a21666d0bb5b7b752218a20178c96d30a2ad9e1c5d941d3a90cbc141ff';
$api_scramble_key = 'd8589a60d7760efeed9f5024d307142c7be118c4f2bd590641bffc175d597e8a';

# Paths
$imagemagick_path = '/usr/bin';
$ghostscript_path = '/usr/bin';
$ffmpeg_path = '/usr/bin';
$exiftool_path = '/usr/bin';
$homeanim_folder = 'filestore/system/slideshow_2a1aef4d2de6f6a';

/*

New Installation Defaults
-------------------------

The following configuration options are set for new installations only.
This provides a mechanism for enabling new features for new installations without affecting existing installations (as would occur with changes to config.default.php)

*/
                                
// Set imagemagick default for new installs to expect the newer version with the sRGB bug fixed.
$imagemagick_colorspace = "sRGB";

$contact_link=false;

$slideshow_big=true;
$home_slideshow_width=1920;
$home_slideshow_height=1080;

$themes_simple_view=true;
$themes_category_split_pages=true;
$theme_category_levels=8;

$stemming=true;
$case_insensitive_username=true;
$user_pref_user_management_notifications=true;
$themes_show_background_image = true;

$use_zip_extension=true;
$collection_download=true;

$ffmpeg_preview_force = true;
$ffmpeg_preview_extension = 'mp4';
$ffmpeg_preview_options = '-f mp4 -b:v 1200k -b:a 64k -ac 1 -c:v h264 -c:a aac -strict -2';

$daterange_search = true;
$upload_then_edit = true;
$search_filter_nodes = true;

$purge_temp_folder_age=90;
$filestore_evenspread=true;

# The image's Apache config denies /filestore (see KB "Configuring Apache"),
# which is only correct when previews are served via download.php instead of
# direct filestore paths. New 10.4+ installs set this true (config.new_installs.php);
# our config.php predates that (carried over from 9.2) so it fell back to
# config.default.php's false -> every thumbnail 403'd.
$hide_real_filepath=true;
# Plugins (overrides $plugins from config.default.php).
# clip    - local CLIP embeddings: natural-language/visual search + auto keyword tags.
# faces   - InsightFace detection: person nodes + !face<id> similarity search.
$plugins = array(
    'transform',
    'rse_version',
    'lightbox_preview',
    'rse_search_notifications',
    'rse_workflow',
    'licensemanager',
    'consentmanager',
    'clip',
    'faces',
);

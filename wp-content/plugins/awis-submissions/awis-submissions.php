<?php
/**
 * Plugin Name: AWIS Student Writing
 * Plugin URI:  https://example.com/awis-submissions
 * Description: Chief Editor and Editorial Admin management portal for student writing submissions.
 * Version:     1.0.0
 * Author:      AWIS Editorial Team
 * Text Domain: awis-submissions
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AWIS_PLUGIN_VERSION', '1.0.0');
define('AWIS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('AWIS_PLUGIN_URL', plugin_dir_url(__FILE__));

// Load includes
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-db.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-roles.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-admin-menu.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-list-table.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-detail-view.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-importer.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-dashboard.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-sync.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-featured.php';
require_once AWIS_PLUGIN_DIR . 'includes/class-awis-authors.php';

// Auto-sync submissions from JSONL on admin load
add_action('admin_init', 'awis_auto_sync_on_admin_load');
function awis_auto_sync_on_admin_load(): void {
    if (is_admin() && current_user_can('awis_review_submissions')) {
        awis_sync_submissions_from_file(false);
    }
}

// Activation hook
register_activation_hook(__FILE__, 'awis_plugin_activate');
function awis_plugin_activate() {
    awis_install_db();
    awis_setup_roles_and_caps();
    awis_sync_submissions_from_file(true);
}

// Deactivation hook (tables must NOT be dropped)
register_deactivation_hook(__FILE__, 'awis_plugin_deactivate');
function awis_plugin_deactivate() {
    // Intentionally keep database tables and role data intact.
}

// Check database version on plugins_loaded
add_action('plugins_loaded', 'awis_check_db_version');



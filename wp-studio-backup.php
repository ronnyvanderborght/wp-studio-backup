<?php
/**
 * Plugin Name: WP Studio Backup
 * Plugin URI: https://lookout.be
 * Description: Create WordPress Studio-compatible backup zip files that can be imported into WordPress Studio
 * Version: 1.1.1
 * Author: Lookout
 * Author URI: https://lookout.be
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-studio-backup
 * Domain Path: /languages
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('WP_STUDIO_BACKUP_VERSION', '1.0.0');
define('WP_STUDIO_BACKUP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WP_STUDIO_BACKUP_PLUGIN_URL', plugin_dir_url(__FILE__));

// Include required files
require_once WP_STUDIO_BACKUP_PLUGIN_DIR . 'includes/class-backup-creator.php';
require_once WP_STUDIO_BACKUP_PLUGIN_DIR . 'includes/class-admin-page.php';

// Initialize plugin
add_action('plugins_loaded', 'wp_studio_backup_init');
function wp_studio_backup_init() {
    // Text domain is loaded automatically since WordPress 4.6+ from the languages folder
    // based on the "Text Domain" and "Domain Path" headers in the plugin file
    
    // Initialize admin page
    if (is_admin()) {
        new WP_Studio_Backup_Admin_Page();
    }
}

// Add settings link on plugin page
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'wp_studio_backup_action_links');
function wp_studio_backup_action_links($links) {
    $settings_link = '<a href="' . admin_url('tools.php?page=wp-studio-backup') . '">' . __('Create Backup', 'wp-studio-backup') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
}

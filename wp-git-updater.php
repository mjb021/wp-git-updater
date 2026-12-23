<?php
/* 
 * Plugin Name: Wordpress Github updater
 * Plugin URI:        https://github.com/mjb021/wp-git-updater
 * GitHub Plugin URI: https://github.com/mjb021/wp-git-updater
 * GitHub Updater Source: release
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Tested up to: 6.8.9
 * Description: Update WordPress plugins from GitHub.
 * Version: 0.1.1b
 * Author: Mark Blom
 * License: GPL-3.0+
 * License URI: http://www.gnu.org/licenses/gpl-3.0.txt
 */

// Load the plugin only within a WordPress request.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Resolve includes independently of the current working directory.
define( 'GU_CORE_UPDATER_PATH', plugin_dir_path( __FILE__ ) );

// Update hooks must also be available outside the administrative interface.
require_once GU_CORE_UPDATER_PATH . 'includes/functions.php';
require_once GU_CORE_UPDATER_PATH . 'includes/class-df-transient-handler.php';
require_once GU_CORE_UPDATER_PATH . 'includes/class-df-zip-handler.php';

// Register settings only in admin requests made by users who can manage them.
if ( is_admin() ) {
    add_action( 'init', function() {
        if ( current_user_can( 'manage_options' ) ) {
            require_once GU_CORE_UPDATER_PATH . 'includes/admin-menu.php';
        }
    } );
}
// Make the custom repository and archive headers visible to get_plugins().
add_filter( 'extra_plugin_headers', function( $extra_headers ) {
    $extra_headers[] = 'GitHub Plugin URI';
    $extra_headers[] = 'GitHub Updater Source';
    $extra_headers[] = 'GitHub Plugin Subdirectory';
    return $extra_headers;
} );

?>
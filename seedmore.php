<?php
/*
Plugin Name: Seedmore by Georgia Appleseed
Plugin URI: https://gaappleseed.org
Description: AI-powered child advocacy chatbot helping Georgia families navigate school discipline.
Version: 1.3.9
Author: Georgia Appleseed
Text Domain: seedmore
License: GPLv2 or later
*/

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'SEEDMORE_VERSION', '1.5.1' );
define( 'SEEDMORE_PATH', plugin_dir_path( __FILE__ ) );
define( 'SEEDMORE_URL', plugin_dir_url( __FILE__ ) );

require_once SEEDMORE_PATH . 'includes/class-settings.php';
require_once SEEDMORE_PATH . 'includes/class-db.php';
require_once SEEDMORE_PATH . 'includes/class-chatbot.php';
require_once SEEDMORE_PATH . 'includes/class-rest-api.php';
require_once SEEDMORE_PATH . 'includes/class-admin.php';

add_action( 'plugins_loaded', function() {
    Seedmore_Settings::instance();
    Seedmore_DB::instance();
    Seedmore_Chatbot::instance();
    Seedmore_REST_API::instance();

    if ( get_option( 'seedmore_db_version' ) !== SEEDMORE_VERSION ) {
        Seedmore_DB::create_tables();
        update_option( 'seedmore_db_version', SEEDMORE_VERSION );
    }

    if ( is_admin() ) {
        Seedmore_Admin::instance();
    }
} );

register_activation_hook( __FILE__, function() {
    if ( ! get_option( 'seedmore_settings' ) ) {
        update_option( 'seedmore_settings', Seedmore_Settings::defaults() );
    }
    Seedmore_DB::create_tables();
    if ( ! wp_next_scheduled( 'seedmore_auto_delete_conversations' ) ) {
        wp_schedule_event( time(), 'daily', 'seedmore_auto_delete_conversations' );
    }
    // Schedule monthly archive to fire on the 1st of next month at midnight UTC.
    if ( ! wp_next_scheduled( 'seedmore_monthly_archive' ) ) {
        $next_first = gmmktime( 0, 0, 0, (int) gmdate( 'n' ) + 1, 1, (int) gmdate( 'Y' ) );
        wp_schedule_single_event( $next_first, 'seedmore_monthly_archive' );
    }
    $upload = wp_upload_dir();
    $arch_dir = $upload['basedir'] . '/seedmore/archives';
    if ( wp_mkdir_p( $arch_dir ) && ! file_exists( $arch_dir . '/.htaccess' ) ) {
        file_put_contents( $arch_dir . '/.htaccess', "deny from all\n" );
    }
} );

register_deactivation_hook( __FILE__, function() {
    wp_clear_scheduled_hook( 'seedmore_auto_delete_conversations' );
    wp_clear_scheduled_hook( 'seedmore_monthly_archive' );
} );

add_action( 'seedmore_auto_delete_conversations', function() {
    Seedmore_DB::delete_old_conversations( 90 );
} );

// Archive the previous month on the 1st of each month, then re-schedule for the next month.
add_action( 'seedmore_monthly_archive', function() {
    $prev_month = gmdate( 'Y-m', gmmktime( 0, 0, 0, (int) gmdate( 'n' ) - 1, 1, (int) gmdate( 'Y' ) ) );
    Seedmore_DB::archive_previous_month( $prev_month );
    $next_first = gmmktime( 0, 0, 0, (int) gmdate( 'n' ) + 1, 1, (int) gmdate( 'Y' ) );
    wp_schedule_single_event( $next_first, 'seedmore_monthly_archive' );
} );

add_filter( 'upload_size_limit', function( $size ) {
    if ( is_admin() && isset( $_POST['action'] ) && 'seedmore_import_json' === $_POST['action'] ) {
        return wp_convert_hr_to_bytes( '256M' );
    }
    return $size;
} );

<?php
/**
 * Plugin Name: Pagetester PRO
 * Description: Cliente SaaS para redirecionamentos A/B split URL. Sincroniza regras via API e distribui tráfego com base nos pesos configurados.
 * Version:     2.1.0
 * Author:      Leoni Oliveira
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PT_PRO_VERSION', '2.1.0' );
define( 'PT_PRO_DIR', plugin_dir_path( __FILE__ ) );
define( 'PT_PRO_URL', plugin_dir_url( __FILE__ ) );
define( 'PT_PRO_API_URL', 'https://snnljiykkuwbbcduuvll.supabase.co/functions/v1/get-rules' );
define( 'PT_PRO_SUPABASE_ANON_KEY', 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InNubmxqaXlra3V3YmJjZHV1dmxsIiwicm9sZSI6ImFub24iLCJpYXQiOjE3NzQyNzk3ODgsImV4cCI6MjA4OTg1NTc4OH0.M6DFA8QsIzICWbHDRczMyiKQoINdUxWGcS8h7h7dKLQ' );

// Includes
require_once PT_PRO_DIR . 'includes/class-sync.php';
require_once PT_PRO_DIR . 'includes/class-redirects.php';
require_once PT_PRO_DIR . 'includes/class-logs.php';

if ( is_admin() ) {
	require_once PT_PRO_DIR . 'includes/class-settings.php';
}

require_once PT_PRO_DIR . 'libs/plugin-update-checker/plugin-update-checker.php';

$updateChecker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
    'https://github.com/LeoniOliveira/pagetesterpro',
    __FILE__,
    'pagetester-pro'
);

$updateChecker->getVcsApi()->enableReleaseAssets();

/**
 * Activation Hook
 */
function pt_pro_activate() {
	global $wpdb;

	$charset_collate = $wpdb->get_charset_collate();
	$logs_table      = $wpdb->prefix . 'pagetester_logs';

	$sql = "CREATE TABLE $logs_table (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		rule_id varchar(36) NOT NULL,
		url_accessed text NOT NULL,
		destination_url text NOT NULL,
		anonymized_ip varchar(45) NOT NULL,
		user_agent text,
		created_at datetime DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY rule_id (rule_id),
		KEY created_at (created_at)
	) $charset_collate;";

	require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
	dbDelta( $sql );

	// Schedule log cleanup
	if ( ! wp_next_scheduled( 'pt_pro_daily_cleanup' ) ) {
		wp_schedule_event( time(), 'daily', 'pt_pro_daily_cleanup' );
	}

	// Schedule sync cron
	if ( ! wp_next_scheduled( 'pt_pro_sync_cron' ) ) {
		wp_schedule_event( time(), 'pt_pro_five_minutes', 'pt_pro_sync_cron' );
	}
}
register_activation_hook( __FILE__, 'pt_pro_activate' );

/**
 * Deactivation Hook
 */
function pt_pro_deactivate() {
	wp_clear_scheduled_hook( 'pt_pro_daily_cleanup' );
	wp_clear_scheduled_hook( 'pt_pro_sync_cron' );
}
register_deactivation_hook( __FILE__, 'pt_pro_deactivate' );

/**
 * Register custom cron interval: every 5 minutes
 */
add_filter( 'cron_schedules', 'pt_pro_cron_schedules' );
function pt_pro_cron_schedules( $schedules ) {
	$schedules['pt_pro_five_minutes'] = array(
		'interval' => 5 * MINUTE_IN_SECONDS,
		'display'  => __( 'A cada 5 minutos' ),
	);
	return $schedules;
}

/**
 * Cron callback: sync rules from API
 */
add_action( 'pt_pro_sync_cron', 'pt_pro_sync_rules' );

// Initialize components
new PT_PRO_Redirects();
new PT_PRO_Logs();

if ( is_admin() ) {
	new PT_PRO_Settings();
}

/**
 * Check for plugin updates to run DB schema upgrades
 */
add_action( 'plugins_loaded', 'pt_pro_update_db_check' );
function pt_pro_update_db_check() {
	if ( get_option( 'pt_pro_db_version' ) !== PT_PRO_VERSION ) {
		global $wpdb;
		$logs_table = $wpdb->prefix . 'pagetester_logs';
		
		// Update rule_id to support UUIDs if table exists
		if ( $wpdb->get_var( "SHOW TABLES LIKE '$logs_table'" ) === $logs_table ) {
			$wpdb->query( "ALTER TABLE $logs_table MODIFY rule_id varchar(36) NOT NULL" );
		}

		pt_pro_activate();
		update_option( 'pt_pro_db_version', PT_PRO_VERSION );
	}
}

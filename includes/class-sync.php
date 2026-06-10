<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sync rules from the SaaS API and cache them locally.
 *
 * @return bool True on success, false on failure.
 */
function pt_pro_sync_rules() {
	$license_key = get_option( 'pt_pro_license_key', '' );

	if ( empty( $license_key ) ) {
		return false;
	}

	$site_url = get_site_url();
	$url = PT_PRO_API_URL . '?license_key=' . urlencode( $license_key ) . '&site_url=' . urlencode( $site_url );

	$response = wp_remote_get( $url, array(
		'timeout' => 15,
		'headers' => array(
			'Accept' => 'application/json',
		),
	) );

	if ( is_wp_error( $response ) ) {
		return false;
	}

	$status_code = wp_remote_retrieve_response_code( $response );
	$body = wp_remote_retrieve_body( $response );
	$data = json_decode( $body, true );

	if ( $status_code === 401 ) {
		update_option( 'pt_pro_sync_status', 'invalid', false );
		update_option( 'pt_pro_sync_error', 'Licença inválida. Verifique sua license key.', false );
		return false;
	}

	if ( $status_code === 403 ) {
		$error_msg = isset( $data['error'] ) ? $data['error'] : 'Acesso negado.';
		update_option( 'pt_pro_sync_status', 'forbidden', false );
		update_option( 'pt_pro_sync_error', $error_msg, false );
		return false;
	}

	if ( $status_code !== 200 ) {
		update_option( 'pt_pro_sync_status', 'invalid', false );
		return false;
	}

	update_option( 'pt_pro_sync_error', '', false );

	if ( ! is_array( $data ) ) {
		return false;
	}

	$rules = isset( $data['rules'] ) ? $data['rules'] : $data;

	if ( ! is_array( $rules ) ) {
		return false;
	}

	// Cache rules for 5 minutes
	set_transient( 'pt_pro_rules_cache', $rules, 5 * MINUTE_IN_SECONDS );

	// Limpar caches de plugins populares
	if ( function_exists( 'wp_cache_flush' ) ) {
		wp_cache_flush();
	}
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
	}
	if ( function_exists( 'wp_fastest_cache_clear_cache' ) ) {
		wp_fastest_cache_clear_cache();
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	if ( class_exists( 'LiteSpeed_Cache_API' ) ) {
		LiteSpeed_Cache_API::purge_all();
	}

	// Update metadata
	update_option( 'pt_pro_last_sync', current_time( 'mysql' ), false );
	update_option( 'pt_pro_sync_status', 'connected', false );

	return true;
}

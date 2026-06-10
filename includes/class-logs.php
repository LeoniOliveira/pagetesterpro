<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PT_PRO_Logs {
	
	public function __construct() {
		add_action( 'pt_pro_daily_cleanup', array( $this, 'cleanup_old_logs' ) );
	}

	public static function log_hit( $rule_id, $accessed_url, $dest_url ) {
		global $wpdb;
		$logs_table = $wpdb->prefix . 'pagetester_logs';

		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
		$anon_ip = self::anonymize_ip( $ip );
		$user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';

		$wpdb->insert(
			$logs_table,
			array(
				'rule_id'         => $rule_id,
				'url_accessed'    => wp_unslash( $accessed_url ),
				'destination_url' => wp_unslash( $dest_url ),
				'anonymized_ip'   => $anon_ip,
				'user_agent'      => sanitize_text_field( $user_agent ),
				'created_at'      => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' ) // alterado format para aceitar string caso rule_id seja uuid localmente tbm
		);

		// Get site_id from cache
		$site_id = '';
		$rules = get_transient( 'pt_pro_rules_cache' );
		if ( ! empty( $rules ) && is_array( $rules ) ) {
			foreach ( $rules as $rule ) {
				$rule = (object) $rule;
				if ( isset( $rule->id ) && $rule->id == $rule_id && isset( $rule->site_id ) ) {
					$site_id = $rule->site_id;
					break;
				}
			}
		}

		// Send async request to Supabase
		if ( ! empty( $site_id ) && defined( 'PT_PRO_SUPABASE_ANON_KEY' ) && ! empty( PT_PRO_SUPABASE_ANON_KEY ) ) {
			$endpoint = 'https://snnljiykkuwbbcduuvll.supabase.co/rest/v1/access_logs';
			
			$headers = array(
				'Content-Type'  => 'application/json',
				'apikey'        => PT_PRO_SUPABASE_ANON_KEY,
				'Authorization' => 'Bearer ' . PT_PRO_SUPABASE_ANON_KEY,
			);
			
			$body = array(
				'site_id'         => $site_id,
				'rule_id'         => (string) $rule_id,
				'accessed_url'    => wp_unslash( $accessed_url ),
				'destination_url' => wp_unslash( $dest_url ),
				'anonymized_ip'   => $anon_ip,
				'user_agent'      => sanitize_text_field( $user_agent ),
			);
			
			wp_remote_post( $endpoint, array(
				'blocking' => false,
				'headers'  => $headers,
				'body'     => wp_json_encode( $body ),
				'timeout'  => 5,
			) );
		}
	}

	private static function anonymize_ip( $ip ) {
		if ( empty( $ip ) ) return '';
		
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$parts = explode( '.', $ip );
			if ( count( $parts ) === 4 ) {
				$parts[3] = '0';
				return implode( '.', $parts );
			}
		}
		
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$parts = explode( ':', $ip );
			if ( count( $parts ) > 1 ) {
				$parts[ count($parts) - 1 ] = '0000';
				return implode( ':', $parts );
			}
		}

		return $ip;
	}

	public function cleanup_old_logs() {
		global $wpdb;
		$logs_table = $wpdb->prefix . 'pagetester_logs';
		$wpdb->query( "DELETE FROM $logs_table WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)" );
	}

	public static function parse_user_agent( $ua ) {
		if ( empty( $ua ) ) return 'Desconhecido';

		$os = 'Desconhecido';
		if ( preg_match( '/windows nt 10/i', $ua ) ) $os = 'Windows 10/11';
		elseif ( preg_match( '/windows nt 6\.3/i', $ua ) ) $os = 'Windows 8.1';
		elseif ( preg_match( '/windows nt 6\.2/i', $ua ) ) $os = 'Windows 8';
		elseif ( preg_match( '/windows nt 6\.1/i', $ua ) ) $os = 'Windows 7';
		elseif ( preg_match( '/macintosh|mac os x/i', $ua ) ) $os = 'macOS';
		elseif ( preg_match( '/iphone/i', $ua ) ) $os = 'iOS';
		elseif ( preg_match( '/ipad/i', $ua ) ) $os = 'iPadOS';
		elseif ( preg_match( '/android/i', $ua ) ) $os = 'Android';
		elseif ( preg_match( '/linux/i', $ua ) ) $os = 'Linux';
		elseif ( preg_match( '/cros/i', $ua ) ) $os = 'Chrome OS';

		$browser = 'Desconhecido';
		if ( preg_match( '/edg/i', $ua ) ) $browser = 'Edge';
		elseif ( preg_match( '/opr|opera/i', $ua ) ) $browser = 'Opera';
		elseif ( preg_match( '/chrome|crios/i', $ua ) ) $browser = 'Chrome';
		elseif ( preg_match( '/firefox|fxios/i', $ua ) ) $browser = 'Firefox';
		elseif ( preg_match( '/safari/i', $ua ) ) $browser = 'Safari';
		
		return $os . ' &bull; ' . $browser;
	}
}

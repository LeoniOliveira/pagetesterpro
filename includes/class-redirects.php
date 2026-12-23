<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes a URL or path for comparison:
 * - Extracts only the path (ignores protocol and domain)
 * - Converts to lowercase
 * - Removes trailing slash
 */
function pagetester_normalize_path( $url ) {
	$path = parse_url( $url, PHP_URL_PATH );
	if ( ! $path ) $path = $url;
	$path = strtolower( $path );
	$path = rtrim( $path, '/' );
	if ( $path === '' ) $path = '/';
	return $path;
}

class PT_PRO_Redirects {

	public function __construct() {
		// Hook early into init
		add_action( 'init', array( $this, 'process_redirects' ), 1 );
	}

	public function process_redirects() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		$current_url = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
		$path = parse_url( $current_url, PHP_URL_PATH );

		$path_untrailed = untrailingslashit( $path );
		$path_trailed   = trailingslashit( $path );

		// Read rules from transient cache
		$rules = get_transient( 'pt_pro_rules_cache' );

		// If cache is empty or expired, try to sync
		if ( empty( $rules ) || ! is_array( $rules ) ) {
			pt_pro_sync_rules();
			$rules = get_transient( 'pt_pro_rules_cache' );
		}

		if ( empty( $rules ) || ! is_array( $rules ) ) {
			return;
		}

		$matched_rule = null;
		$current_time = current_time( 'mysql' );

		foreach ( $rules as $rule ) {
			// Convert array to object for consistent access
			$rule = (object) $rule;

			// Check if rule is active
			if ( ! isset( $rule->status ) || $rule->status != 1 ) {
				continue;
			}

			if ( ! empty( $rule->start_date ) && $rule->start_date !== '0000-00-00 00:00:00' && $current_time < $rule->start_date ) {
				continue;
			}

			$is_expired = false;
			if ( ! empty( $rule->end_date ) && $rule->end_date !== '0000-00-00 00:00:00' && $current_time > $rule->end_date ) {
				$is_expired = true;
			}

			// Parse sources: API returns a JSON array (e.g. ["/page1", "/page2"])
			$sources_arr = $this->parse_sources( $rule->sources );

			if ( empty( $sources_arr ) ) {
				continue;
			}

			$match_found  = false;
			$request_path = pagetester_normalize_path( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' );

			foreach ( $sources_arr as $source ) {
				if ( pagetester_normalize_path( $source ) === $request_path ) {
					$match_found = true;
					break;
				}
			}

			if ( $match_found ) {
				if ( $is_expired ) {
					if ( ! empty( $rule->fallback_url ) ) {
						$this->do_redirect( $rule, $rule->fallback_url, $current_url );
					}
					continue;
				} else {
					$matched_rule = $rule;
					break;
				}
			}
		}

		if ( $matched_rule ) {
			$destinations = $this->parse_destinations( $matched_rule->destinations );
			if ( empty( $destinations ) || ! is_array( $destinations ) ) {
				return;
			}

			$method = isset( $matched_rule->distribution_method ) ? $matched_rule->distribution_method : 'random';

			if ( $method === 'round_robin' ) {
				$final_dest_url = $this->get_round_robin_destination( $matched_rule, $destinations );
			} else {
				$final_dest_url = $this->get_random_destination( $destinations );
			}

			if ( $final_dest_url ) {
				$this->do_redirect( $matched_rule, $final_dest_url, $current_url );
			}
		}
	}

	/**
	 * Parse sources from API format.
	 * API returns a JSON array like ["/page1", "/page2"].
	 * Falls back to newline-separated text for backwards compat.
	 */
	private function parse_sources( $sources ) {
		$arr = array();

		if ( is_array( $sources ) ) {
			$arr = array_filter( array_map( 'trim', $sources ) );
		} elseif ( is_string( $sources ) ) {
			// Try JSON decode first
			$decoded = json_decode( $sources, true );
			if ( is_array( $decoded ) ) {
				$arr = array_filter( array_map( 'trim', $decoded ) );
			} else {
				// Fallback: newline-separated text
				$sources = str_replace( "\r", '', $sources );
				$parts = explode( "\n", $sources );
				$arr = array_filter( array_map( 'trim', $parts ) );
			}
		}

		return array_map( function( $s ) {
			return '/' . ltrim( $s, '/' );
		}, $arr );
	}

	/**
	 * Parse destinations from API format.
	 * May be a JSON string or already an array.
	 */
	private function parse_destinations( $destinations ) {
		if ( is_array( $destinations ) ) {
			return $destinations;
		}
		if ( is_string( $destinations ) ) {
			return json_decode( $destinations, true );
		}
		return array();
	}

	private function get_random_destination( $destinations ) {
		$rand = mt_rand( 1, 100 );
		$cumulative = 0;
		$url = '';

		foreach ( $destinations as $dest ) {
			$weight = isset( $dest['weight'] ) ? floatval( $dest['weight'] ) : 0;
			if ( $weight <= 0 ) continue;

			$cumulative += $weight;
			if ( $rand <= $cumulative ) {
				$url = $dest['url'];
				break;
			}
		}

		if ( empty( $url ) ) {
			$url = isset( $destinations[0]['url'] ) ? $destinations[0]['url'] : '';
		}

		if ( ! empty( $url ) && strpos( $url, 'http' ) !== 0 ) {
			$url = '/' . ltrim( $url, '/' );
		}

		return $url;
	}

	/**
	 * Round-Robin: sequential distribution that honours the configured weights.
	 * With equal weights the order is the same as before: A, B, A, B.
	 * Uses a WP option to store per-rule indexes since we no longer write to a rules DB table.
	 */
	private function get_round_robin_destination( $rule, $destinations ) {
		$total = count( $destinations );
		if ( $total === 0 ) {
			return '';
		}

		$rule_id = isset( $rule->id ) ? $rule->id : 0;

		// Read indexes map from options
		$indexes = get_option( 'pt_pro_rr_indexes', array() );
		$current_index = isset( $indexes[ $rule_id ] ) ? intval( $indexes[ $rule_id ] ) : 0;

		// The current_index points to the NEXT destination to serve
		list( $dest_index, $cycle ) = $this->get_weighted_rotation( $destinations, $current_index );
		$next_index = ( $current_index + 1 ) % $cycle;

		// Update the index in options for the next request
		$indexes[ $rule_id ] = $next_index;
		update_option( 'pt_pro_rr_indexes', $indexes, false );

		$url = isset( $destinations[ $dest_index ]['url'] ) ? $destinations[ $dest_index ]['url'] : '';

		if ( ! empty( $url ) && strpos( $url, 'http' ) !== 0 ) {
			$url = '/' . ltrim( $url, '/' );
		}

		return $url;
	}

	/**
	 * Smooth weighted rotation: 70/30 serves exactly 7 and 3 out of every 10 visits, interleaved.
	 * Without any positive weight, falls back to the plain rotation.
	 *
	 * @return array Destination index for this visit and the length of the full cycle.
	 */
	private function get_weighted_rotation( $destinations, $counter ) {
		$count   = count( $destinations );
		$counter = max( 0, (int) $counter );
		$raw     = array();
		$whole   = true;

		foreach ( array_values( $destinations ) as $dest ) {
			$weight = isset( $dest['weight'] ) && is_numeric( $dest['weight'] ) ? (float) $dest['weight'] : 0.0;
			$weight = is_finite( $weight ) && $weight > 0 ? $weight : 0.0;
			$whole  = $whole && floor( $weight ) === $weight;
			$raw[]  = $weight;
		}

		$sum = array_sum( $raw );
		if ( $sum <= 0 || ! is_finite( $sum ) ) {
			return array( $counter % $count, $count );
		}

		// Fractional or very large weights become parts per thousand, so the cycle stays short.
		$weights = array();
		$divisor = 0;
		foreach ( $raw as $weight ) {
			if ( $whole && $sum <= 1000 ) {
				$unit = (int) $weight;
			} else {
				$unit = $weight > 0 ? max( 1, (int) round( $weight / $sum * 1000 ) ) : 0;
			}
			$weights[] = $unit;

			$a = $divisor;
			$b = $unit;
			while ( $b ) {
				$rest = $a % $b;
				$a    = $b;
				$b    = $rest;
			}
			$divisor = $a;
		}

		foreach ( $weights as $index => $unit ) {
			$weights[ $index ] = intdiv( $unit, $divisor );
		}

		$cycle   = array_sum( $weights );
		$current = array_fill( 0, $count, 0 );
		$chosen  = 0;
		$last    = $counter % $cycle;

		for ( $step = 0; $step <= $last; $step++ ) {
			$chosen = -1;
			foreach ( $weights as $index => $unit ) {
				if ( ! $unit ) {
					continue;
				}
				$current[ $index ] += $unit;
				if ( $chosen < 0 || $current[ $index ] > $current[ $chosen ] ) {
					$chosen = $index;
				}
			}
			$current[ $chosen ] -= $cycle;
		}

		return array( $chosen, $cycle );
	}

	private function do_redirect( $rule, $dest_url, $accessed_url ) {
		$rule_id = isset( $rule->id ) ? $rule->id : 0;

		$type = isset( $rule->type ) ? $rule->type : '301';
		$status_code = in_array( $type, array( '301', '302' ) ) ? intval( $type ) : 301;

		// Capturar todos os parâmetros da URL de origem
		$query_string = isset( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : '';
		parse_str( $query_string, $source_params );

		// Sanitizar todos os parâmetros
		$utm_params = array();
		foreach ( $source_params as $key => $value ) {
			$utm_params[ sanitize_key( $key ) ] = sanitize_text_field( $value );
		}

		// Anexar parâmetros na URL de destino se existirem
		if ( ! empty( $utm_params ) ) {
			$dest_parts = parse_url( $dest_url );
			$existing_query = array();
			if ( ! empty( $dest_parts['query'] ) ) {
				parse_str( $dest_parts['query'], $existing_query );
			}
			// Parâmetros da origem sobrescrevem os do destino
			$merged = array_merge( $existing_query, $utm_params );

			$is_relative = empty( $dest_parts['scheme'] ) && empty( $dest_parts['host'] );

			if ( $is_relative ) {
				// URL relativa: preserva só o path
				$path     = isset( $dest_parts['path'] ) ? $dest_parts['path'] : '/';
				$fragment = isset( $dest_parts['fragment'] ) ? '#' . $dest_parts['fragment'] : '';
				$dest_url = $path . '?' . http_build_query( $merged ) . $fragment;
			} else {
				// URL absoluta: reconstrói completa
				$scheme   = $dest_parts['scheme'] . '://';
				$host     = $dest_parts['host'];
				$path     = isset( $dest_parts['path'] ) ? $dest_parts['path'] : '';
				$fragment = isset( $dest_parts['fragment'] ) ? '#' . $dest_parts['fragment'] : '';
				$dest_url = $scheme . $host . $path . '?' . http_build_query( $merged ) . $fragment;
			}
		}

		PT_PRO_Logs::log_hit( $rule_id, $accessed_url, $dest_url );

		// Prevent caching issues
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();

		wp_redirect( $dest_url, $status_code, 'Pagetester PRO' );
		exit;
	}
}

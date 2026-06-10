<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PT_PRO_Settings {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_pt_pro_save_settings', array( $this, 'ajax_save_settings' ) );
		add_action( 'wp_ajax_pt_pro_manual_sync', array( $this, 'ajax_manual_sync' ) );
		add_action( 'wp_ajax_pt_pro_clear_cache', array( $this, 'ajax_clear_cache' ) );
	}

	public function add_menu() {
		add_menu_page(
			'Pagetester PRO',
			'Pagetester PRO',
			'manage_options',
			'pagetester-pro',
			array( $this, 'render_page' ),
			'dashicons-randomize',
			80
		);
	}

	public function enqueue_assets( $hook ) {
		if ( $hook !== 'toplevel_page_pagetester-pro' ) {
			return;
		}
		wp_enqueue_style( 'pt-pro-settings', PT_PRO_URL . 'assets/settings.css', array(), PT_PRO_VERSION );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$license_key = get_option( 'pt_pro_license_key', '' );
		$last_sync   = get_option( 'pt_pro_last_sync', '' );
		$sync_status = get_option( 'pt_pro_sync_status', '' );

		// Determine status display
		if ( empty( $license_key ) ) {
			$status_label = 'Não configurado';
			$status_class = 'status-unconfigured';
		} elseif ( $sync_status === 'connected' ) {
			$status_label = 'Conectado';
			$status_class = 'status-connected';
		} elseif ( $sync_status === 'invalid' ) {
			$status_label = 'Licença inválida';
			$status_class = 'status-invalid';
		} elseif ( $sync_status === 'forbidden' ) {
			$status_label = 'Domínio não autorizado';
			$status_class = 'status-invalid';
		} else {
			$status_label = 'Não configurado';
			$status_class = 'status-unconfigured';
		}
		?>
		<div class="wrap pt-pro-settings">
			<?php
			$update_plugins = get_site_transient( 'update_plugins' );
			$plugin_file = 'pagetester-pro/pagetester-pro.php';
			if ( isset( $update_plugins->response[ $plugin_file ] ) ) {
				$new_version = $update_plugins->response[ $plugin_file ]->new_version;
				echo '<div class="notice notice-warning"><p><strong>Pagetester PRO:</strong> Nova versão <strong>' . esc_html( $new_version ) . '</strong> disponível. <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Atualizar agora</a>.</p></div>';
			}
			?>
			<h1>
				<span class="dashicons dashicons-randomize"></span>
				Pagetester PRO
			</h1>
			<p class="pt-pro-version">v<?php echo esc_html( PT_PRO_VERSION ); ?></p>

			<div class="pt-pro-card">
				<h2>Configurações da Licença</h2>

				<div class="pt-pro-field">
					<label for="pt-pro-license-key">License Key</label>
					<div class="pt-pro-input-row">
						<input
							type="text"
							id="pt-pro-license-key"
							value="<?php echo esc_attr( $license_key ); ?>"
							placeholder="Cole sua license key aqui..."
							autocomplete="off"
						/>
						<button type="button" id="pt-pro-save-btn" class="button button-primary">
							Salvar
						</button>
					</div>
				</div>

				<div class="pt-pro-status-row">
					<div class="pt-pro-status">
						<span class="pt-pro-label">Status:</span>
						<span id="pt-pro-status-badge" class="pt-pro-badge <?php echo esc_attr( $status_class ); ?>">
							<?php echo esc_html( $status_label ); ?>
						</span>
						<?php
						$sync_error = get_option( 'pt_pro_sync_error', '' );
						if ( ! empty( $sync_error ) && in_array( $sync_status, array( 'invalid', 'forbidden' ) ) ) {
							echo '<p id="pt-pro-sync-error" style="color:#dc3232;margin-top:8px;">' . esc_html( $sync_error ) . '</p>';
						} else {
							echo '<p id="pt-pro-sync-error" style="color:#dc3232;margin-top:8px;display:none;"></p>';
						}
						?>
					</div>

					<div class="pt-pro-last-sync">
						<span class="pt-pro-label">Última sincronização:</span>
						<span id="pt-pro-last-sync-value">
							<?php echo $last_sync ? esc_html( $last_sync ) : '—'; ?>
						</span>
					</div>
				</div>

				<div class="pt-pro-actions">
					<button type="button" id="pt-pro-sync-btn" class="button button-secondary">
						<span class="dashicons dashicons-update"></span>
						Sincronizar agora
					</button>
					<span id="pt-pro-sync-feedback" class="pt-pro-feedback"></span>
					<button type="button" id="pt-pro-clear-cache-btn" class="button button-secondary">
						<span class="dashicons dashicons-trash"></span>
						Limpar Cache
					</button>
					<span id="pt-pro-clear-cache-feedback" class="pt-pro-feedback"></span>
				</div>
			</div>

			<div class="pt-pro-card pt-pro-info">
				<h3>Como funciona</h3>
				<ul>
					<li>As regras de redirecionamento são sincronizadas automaticamente a cada 5 minutos via API.</li>
					<li>O cache local (transient) garante performance — sem chamadas à API a cada request.</li>
					<li>Use o botão "Sincronizar agora" para forçar uma atualização imediata.</li>
				</ul>
			</div>
		</div>

		<script>
		(function(){
			var nonce = '<?php echo wp_create_nonce( 'pt_pro_settings' ); ?>';

			document.getElementById('pt-pro-save-btn').addEventListener('click', function(){
				var btn = this;
				var key = document.getElementById('pt-pro-license-key').value.trim();
				btn.disabled = true;
				btn.textContent = 'Salvando...';

				var xhr = new XMLHttpRequest();
				xhr.open('POST', ajaxurl);
				xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
				xhr.onload = function(){
					btn.disabled = false;
					btn.textContent = 'Salvar';
					if (xhr.status === 200) {
						var res = JSON.parse(xhr.responseText);
						if (res.success) {
							location.reload();
						} else {
							alert('Erro ao salvar: ' + (res.data || 'Erro desconhecido'));
						}
					}
				};
				xhr.send('action=pt_pro_save_settings&nonce=' + nonce + '&license_key=' + encodeURIComponent(key));
			});

			document.getElementById('pt-pro-sync-btn').addEventListener('click', function(){
				var btn = this;
				var feedback = document.getElementById('pt-pro-sync-feedback');
				btn.disabled = true;
				feedback.textContent = 'Sincronizando...';
				feedback.className = 'pt-pro-feedback';

				var xhr = new XMLHttpRequest();
				xhr.open('POST', ajaxurl);
				xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
				xhr.onload = function(){
					btn.disabled = false;
					if (xhr.status === 200) {
						var res = JSON.parse(xhr.responseText);
						var badge = document.getElementById('pt-pro-status-badge');
						var errEl = document.getElementById('pt-pro-sync-error');

						if (res.success) {
							feedback.textContent = '✓ Sincronizado com sucesso!';
							feedback.className = 'pt-pro-feedback success';
							if (res.data && res.data.last_sync) {
								document.getElementById('pt-pro-last-sync-value').textContent = res.data.last_sync;
							}
							if (badge) {
								badge.className = 'pt-pro-badge status-connected';
								badge.textContent = 'Conectado';
							}
							if (errEl) {
								errEl.style.display = 'none';
								errEl.textContent = '';
							}
						} else {
							var msg = typeof res.data === 'string' ? res.data : (res.data.message || 'Falha na sincronização');
							feedback.textContent = '✗ ' + msg;
							feedback.className = 'pt-pro-feedback error';

							if (typeof res.data === 'object') {
								if (badge && res.data.status) {
									if (res.data.status === 'invalid') {
										badge.className = 'pt-pro-badge status-invalid';
										badge.textContent = 'Licença inválida';
									} else if (res.data.status === 'forbidden') {
										badge.className = 'pt-pro-badge status-invalid';
										badge.textContent = 'Domínio não autorizado';
									} else if (res.data.status === 'unconfigured') {
										badge.className = 'pt-pro-badge status-unconfigured';
										badge.textContent = 'Não configurado';
									}
								}
								if (errEl) {
									if (res.data.error) {
										errEl.style.display = 'block';
										errEl.textContent = res.data.error;
									} else {
										errEl.style.display = 'none';
										errEl.textContent = '';
									}
								}
							}
						}
					}
				};
				xhr.send('action=pt_pro_manual_sync&nonce=' + nonce);
			});

			document.getElementById('pt-pro-clear-cache-btn').addEventListener('click', function(){
				var btn = this;
				var feedback = document.getElementById('pt-pro-clear-cache-feedback');
				btn.disabled = true;
				feedback.textContent = 'Limpando...';
				feedback.className = 'pt-pro-feedback';

				var xhr = new XMLHttpRequest();
				xhr.open('POST', ajaxurl);
				xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
				xhr.onload = function(){
					btn.disabled = false;
					if (xhr.status === 200) {
						var res = JSON.parse(xhr.responseText);
						if (res.success) {
							feedback.textContent = '✓ Cache limpo!';
							feedback.className = 'pt-pro-feedback success';
						} else {
							feedback.textContent = '✗ Erro ao limpar cache.';
							feedback.className = 'pt-pro-feedback error';
						}
					}
				};
				xhr.send('action=pt_pro_clear_cache&nonce=' + nonce);
			});
		})();
		</script>
		<?php
	}

	public function ajax_save_settings() {
		check_ajax_referer( 'pt_pro_settings', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permissão negada.' );
		}

		$license_key = isset( $_POST['license_key'] ) ? sanitize_text_field( $_POST['license_key'] ) : '';
		update_option( 'pt_pro_license_key', $license_key );

		// Reset sync status when key changes
		delete_option( 'pt_pro_sync_status' );
		delete_transient( 'pt_pro_rules_cache' );

		// Sync rules immediately after saving the license key
		pt_pro_sync_rules();

		wp_send_json_success( 'Salvo com sucesso.' );
	}

	public function ajax_manual_sync() {
		check_ajax_referer( 'pt_pro_settings', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permissão negada.' );
		}

		$result = pt_pro_sync_rules();
		$sync_status = get_option( 'pt_pro_sync_status', '' );
		$sync_error = get_option( 'pt_pro_sync_error', '' );

		if ( $result ) {
			wp_send_json_success( array(
				'message'   => 'Sincronizado com sucesso.',
				'last_sync' => get_option( 'pt_pro_last_sync', '' ),
				'status'    => $sync_status,
				'error'     => $sync_error,
			) );
		} else {
			$license_key = get_option( 'pt_pro_license_key', '' );
			if ( empty( $license_key ) ) {
				wp_send_json_error( array(
					'message' => 'License key não configurada.',
					'status'  => 'unconfigured',
					'error'   => ''
				) );
			}
			wp_send_json_error( array(
				'message' => 'Falha ao conectar com a API. Verifique sua license key.',
				'status'  => $sync_status,
				'error'   => $sync_error,
			) );
		}
	}

	public function ajax_clear_cache() {
		check_ajax_referer( 'pt_pro_settings', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permissão negada.' );
		}

		// Limpar transient do plugin
		delete_transient( 'pt_pro_rules_cache' );

		// Limpar object cache nativo do WordPress
		wp_cache_flush();

		// W3 Total Cache
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}

		// WP Fastest Cache
		if ( function_exists( 'wp_fastest_cache_clear_cache' ) ) {
			wp_fastest_cache_clear_cache();
		}

		// WP Rocket
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}

		// LiteSpeed Cache
		if ( class_exists( 'LiteSpeed_Cache_API' ) ) {
			LiteSpeed_Cache_API::purge_all();
		}

		// SG Optimizer (SiteGround)
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}

		// Autoptimize
		if ( class_exists( 'autoptimizeCache' ) ) {
			autoptimizeCache::clearall();
		}

		wp_send_json_success( 'Cache limpo com sucesso.' );
	}
}

<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boot: wire the admin surface and entry points, keep the schema current.
 * Instantiated once from the main file after WPML is confirmed active.
 */
class Plugin {

	/**
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * @var Admin
	 */
	private $admin;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function admin() {
		return $this->admin;
	}

	public function boot() {
		// Cheap option read. Every request, not only admin ones: background
		// runs (WP-Cron), WP-CLI and REST/MCP calls write the new columns too.
		add_action( 'init', array( Db::class, 'maybe_upgrade' ) );

		$this->admin = new Admin();
		$this->admin->register();

		( new BulkAction() )->register();
		( new AdminBar() )->register();

		Background::register();

		// Perxel WP MCP tools (its module API). The action fires only when Perxel
		// WP MCP is active, so Ai_Tools.php is never loaded without it.
		add_action(
			'pxwm_register_tools',
			static function ( $registry ) {
				Ai_Tools::register( $registry );
			}
		);
		add_action(
			'admin_notices',
			static function () {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which screen this is.
				$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
				if ( Admin::PAGE_SETTINGS !== $page || ! did_action( 'pxwm_loaded' ) || ! current_user_can( 'manage_options' ) ) {
					return;
				}
				$notice = Ai_Tools::notice();
				if ( '' !== $notice ) {
					printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $notice ) );
				}
			}
		);

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'perxel-ai-translate', Cli::class );
		}
	}

	/**
	 * Activation: create the custom tables.
	 */
	public static function activate() {
		Db::install();
	}

	/**
	 * Deactivation: no background tick stays scheduled.
	 */
	public static function deactivate() {
		Background::clear_all();
	}
}

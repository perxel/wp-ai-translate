<?php
/**
 * Plugin Name:       Perxel AI Translate
 * Plugin URI:        https://perxel.com/products/perxel-ai-translate
 * Description:        🌐 Bulk-translate posts, pages and custom post types across WPML languages with an AI model of your choice via OpenRouter or Anthropic.
 * Version:           0.0.31
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Perxel
 * Author URI:        https://perxel.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       perxel-ai-translate
 * Domain Path:       /languages
 *
 * @package Perxel_AI_Translate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PXAT_VERSION', '0.0.31' );
define( 'PXAT_FILE', __FILE__ );
define( 'PXAT_DIR', __DIR__ );
define( 'PXAT_URL', untrailingslashit( plugin_dir_url( __FILE__ ) ) );
define( 'PXAT_OPTION_KEY', 'pxat_settings' );

/**
 * Human-readable product name. A brand name, deliberately not translated.
 */
define( 'PXAT_NAME', 'Perxel AI Translate' );

/**
 * Model id used until the site owner sets their own on the Settings screen.
 * The model is a setting, never hard-coded work - this is only a first-run
 * placeholder.
 */
define( 'PXAT_DEFAULT_MODEL', 'google/gemini-3.8-flash' );

/**
 * Model id the Anthropic provider starts on until the site owner sets their own.
 */
define( 'PXAT_DEFAULT_ANTHROPIC_MODEL', 'claude-sonnet-5-5' );

/**
 * Completion-token ceiling assumed for a model whose real limit hasn't been
 * fetched yet (the "Test model" button fills the real one in). Bounds how many
 * posts a batched request groups.
 */
define( 'PXAT_DEFAULT_MAX_OUTPUT', 8192 );

/**
 * PSR-4-ish autoloader for Perxel_Ai_Translate\* -> includes/*.php.
 */
spl_autoload_register(
	static function ( $class_name ) {
		if ( strpos( $class_name, 'Perxel_Ai_Translate\\' ) !== 0 ) {
			return;
		}

		$relative = substr( $class_name, strlen( 'Perxel_Ai_Translate\\' ) );
		$path     = PXAT_DIR . '/includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

/**
 * Shared Perxel admin-UI kit. Standalone, versioned independently of this
 * plugin (github.com/perxel/wp-plugin-ui); vendored into vendor/perxel-ui/ via
 * bin/update-ui.sh. Overwriting it can never change plugin behaviour - the
 * loader keeps the highest registered version across active plugins and a
 * second copy is inert. We host the kit's component showcase as a hidden
 * maintainer-only screen, so suppress its own Tools page. Other Perxel plugins
 * may define the same constant, so only define it once.
 */
if ( ! defined( 'PERXEL_UI_SHOWCASE_HOSTED' ) ) {
	define( 'PERXEL_UI_SHOWCASE_HOSTED', true );
}

if ( is_readable( PXAT_DIR . '/vendor/perxel-ui/loader.php' ) ) {
	require_once PXAT_DIR . '/vendor/perxel-ui/loader.php';
	Perxel_UI_Loader::register( '0.24.0', PXAT_DIR . '/vendor/perxel-ui', PXAT_URL . '/vendor/perxel-ui' );
}

register_activation_hook( __FILE__, array( 'Perxel_Ai_Translate\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Perxel_Ai_Translate\Plugin', 'deactivate' ) );

/**
 * WPML is a regular plugin, so it has not loaded yet on plugins_loaded's early
 * priority. The active check runs after WPML has had its chance to load.
 */
add_action( 'plugins_loaded', 'pxat_maybe_init' );

/**
 * Boot the plugin, or show a notice explaining why it stayed inactive.
 */
function pxat_maybe_init() {
	// Text domain: not loaded here. WordPress.org auto-loads it (slug == domain),
	// and doing it on plugins_loaded is "too early" on WP 6.7+.

	if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
		add_action( 'admin_notices', 'pxat_wpml_missing_notice' );
		return;
	}

	Perxel_Ai_Translate\Plugin::instance()->boot();
}

/**
 * Admin notice shown when WPML is not active.
 */
function pxat_wpml_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: %s: plugin name. */
				__( '%s is inactive because WPML is not installed or activated.', 'perxel-ai-translate' ),
				PXAT_NAME
			)
		)
	);
}

<?php
/**
 * Uninstall cleanup. Runs only when the plugin is deleted from the Plugins
 * screen. Removes the settings option and the custom tables. Translations
 * already written into posts are left alone.
 *
 * @package Perxel_AI_Translate
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pxat_settings' );
delete_option( 'pxat_db_version' );
delete_option( 'pxat_bg_state' );
wp_unschedule_hook( 'pxat_bg_tick' );

require_once __DIR__ . '/includes/Db.php';
require_once __DIR__ . '/includes/Runs.php';

// The Progress screen's short-lived "a browser is driving this run" flags.
foreach ( Perxel_Ai_Translate\Runs::list_runs( 100000 ) as $pxat_run ) {
	delete_transient( 'pxat_browser_' . (int) $pxat_run['id'] );
}

Perxel_Ai_Translate\Db::uninstall();

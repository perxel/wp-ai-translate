<?php
/**
 * Plan 009 (dev only): configure a freshly activated WPML for the tests through its own API:
 * default en, active en + vi, language URLs in directories, post and page translatable, setup
 * marked complete. `wp eval-file tests/wp/wpml-setup.php [verify]`.
 *
 * @package Perxel_AI_Translate
 */

// phpcs:disable -- test script, not shipped.
global $sitepress;

if ( isset( $args[0] ) && 'verify' === $args[0] ) {
	$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
	$ok     = is_array( $active ) && isset( $active['vi'], $active['en'] ) && 'en' === apply_filters( 'wpml_default_language', null )
		&& apply_filters( 'wpml_is_translated_post_type', null, 'page' ) && apply_filters( 'wpml_is_translated_post_type', null, 'post' );
	echo ( $ok ? 'ok' : 'FAIL' ) . ' setup WPML: default en, active ' . implode( ',', array_keys( (array) $active ) ) . ', page/post translatable' . "\n";
	return;
}

if ( ! $sitepress ) {
	echo "FAIL setup WPML is not loaded\n";
	return;
}
$sitepress->set_default_language( 'en' );
$sitepress->set_active_languages( array( 'en', 'vi' ) );
$sitepress->set_setting( 'language_negotiation_type', 1 );
$sync         = (array) $sitepress->get_setting( 'custom_posts_sync_option', array() );
$sync['post'] = 1;
$sync['page'] = 1;
$sitepress->set_setting( 'custom_posts_sync_option', $sync );
$sitepress->set_setting( 'setup_complete', 1 );
$sitepress->set_setting( 'setup_wizard_step', 5 );
$sitepress->set_setting( 'existing_content_language_verified', 1 );
$sitepress->save_settings();
echo "WPML configured\n";

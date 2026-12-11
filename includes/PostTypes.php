<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which post types get the bulk action, detected dynamically via WPML's own
 * setting, never hardcoded. Makes the plugin portable.
 */
class PostTypes {

	public static function get_translatable_post_types() {
		$post_types = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'names'
		);
		$eligible   = array();

		// Reusable blocks / synced patterns are not public, but they hold copy
		// (a footer, a call-to-action) that WPML can translate.
		if ( post_type_exists( 'wp_block' ) ) {
			$post_types['wp_block'] = 'wp_block';
		}

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}
			if ( Wpml::is_post_type_translated( $post_type ) ) {
				$eligible[] = $post_type;
			}
		}

		return $eligible;
	}

	/**
	 * [ post_type slug => plural label ] for every translatable post type - the
	 * Dashboard's "open a list" links.
	 *
	 * @return array<string,string>
	 */
	public static function labelled() {
		$out = array();
		foreach ( self::get_translatable_post_types() as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( $object ) {
				$out[ $post_type ] = $object->labels->name;
			}
		}
		return $out;
	}
}

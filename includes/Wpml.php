<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrappers around WPML's filter/action API. source_lang / dest_lang are
 * never hardcoded anywhere in this plugin, always resolved via these.
 */
class Wpml {

	public static function is_post_type_translated( $post_type ) {
		return (bool) apply_filters( 'wpml_is_translated_post_type', null, $post_type );
	}

	public static function get_active_languages() {
		$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		return is_array( $languages ) ? $languages : array();
	}

	/**
	 * @return string[] Codes of the languages WPML hides from visitors.
	 */
	public static function hidden_languages() {
		$hidden = apply_filters( 'wpml_setting', array(), 'hidden_languages' );
		return is_array( $hidden ) ? array_values( array_map( 'strval', $hidden ) ) : array();
	}

	public static function get_default_language() {
		return apply_filters( 'wpml_default_language', null );
	}

	public static function get_current_language() {
		return apply_filters( 'wpml_current_language', null );
	}

	/**
	 * Switch WPML's query language: 'all' lifts its per-language filtering of
	 * term and post queries; pass the value from get_current_language() back to
	 * restore it.
	 *
	 * @param string|null $language_code Language code, 'all', or null.
	 */
	public static function switch_language( $language_code ) {
		do_action( 'wpml_switch_language', $language_code );
	}

	public static function get_element_trid( $post_id, $post_type ) {
		return apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $post_type );
	}

	/**
	 * The WPML language code a post is actually tagged with right now -
	 * independent of whatever "source_lang" the UI has selected. Callers must
	 * verify a post's real language matches the chosen source_lang before
	 * treating it as a translation source.
	 *
	 * @return string|null Language code, or null if WPML has no record for this post.
	 */
	public static function get_post_language( $post_id ) {
		$details = apply_filters( 'wpml_post_language_details', null, $post_id );
		return is_array( $details ) && ! empty( $details['language_code'] ) ? $details['language_code'] : null;
	}

	/**
	 * @param int    $object_id    Post or term ID in the source language.
	 * @param string $type         Post type slug, or taxonomy slug (unprefixed, WPML's own convention).
	 * @param string $language_code Target language.
	 * @param bool   $return_original_if_missing Whether to fall back to the original.
	 * @return int|null
	 */
	public static function get_object_id( $object_id, $type, $language_code, $return_original_if_missing = false ) {
		$result = apply_filters( 'wpml_object_id', $object_id, $type, $return_original_if_missing, $language_code );
		return $result ? (int) $result : null;
	}

	public static function set_element_language_details( $dest_post_id, $post_type, $trid, $language_code, $source_language_code ) {
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $dest_post_id,
				'element_type'         => 'post_' . $post_type,
				'trid'                 => $trid,
				'language_code'        => $language_code,
				'source_language_code' => $source_language_code,
			)
		);
	}

	public static function is_taxonomy_translated( $taxonomy ) {
		return (bool) apply_filters( 'wpml_is_translated_taxonomy', null, $taxonomy );
	}

	/**
	 * WPML's translation group of a term. Its element id is the term's
	 * term_taxonomy_id (not term_id), its type the taxonomy prefixed `tax_`.
	 *
	 * @param int    $term_taxonomy_id term_taxonomy_id.
	 * @param string $taxonomy         Taxonomy.
	 * @return int|null
	 */
	public static function get_term_trid( $term_taxonomy_id, $taxonomy ) {
		$trid = apply_filters( 'wpml_element_trid', null, $term_taxonomy_id, 'tax_' . $taxonomy );
		return $trid ? (int) $trid : null;
	}

	public static function set_term_language_details( $term_taxonomy_id, $taxonomy, $trid, $language_code, $source_language_code ) {
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $term_taxonomy_id,
				'element_type'         => 'tax_' . $taxonomy,
				'trid'                 => $trid,
				'language_code'        => $language_code,
				'source_language_code' => $source_language_code,
			)
		);
	}

	/**
	 * Best display name for a language code from get_active_languages()'s map.
	 *
	 * @param array  $languages get_active_languages() result.
	 * @param string $code      Language code.
	 * @return string
	 */
	public static function language_label( array $languages, $code ) {
		if ( isset( $languages[ $code ]['translated_name'] ) && '' !== $languages[ $code ]['translated_name'] ) {
			return $languages[ $code ]['translated_name'];
		}
		if ( isset( $languages[ $code ]['native_name'] ) && '' !== $languages[ $code ]['native_name'] ) {
			return $languages[ $code ]['native_name'];
		}
		return $code;
	}

	/**
	 * A post's edit link ('raw'), safe on any request. WPML hooks get_edit_post_link and its
	 * filter calls its translation manager, which WPML doesn't load on every request (Perxel WP
	 * MCP's short MCP addresses /mcp and /editor-mcp): there it throws "Call to a member function
	 * filter_translation_status() on null". Then the plain link is given, to a user who may edit.
	 *
	 * @param int $post_id Post ID.
	 * @return string Empty when the user can't edit the post.
	 */
	public static function edit_link( $post_id ) {
		$post_id = (int) $post_id;
		try {
			return (string) get_edit_post_link( $post_id, 'raw' );
		} catch ( \Throwable $e ) {
			global $wp_current_filter;
			// The failed filter never popped itself off the stack (doing_filter() would lie after).
			if ( is_array( $wp_current_filter ) && 'get_edit_post_link' === end( $wp_current_filter ) ) {
				array_pop( $wp_current_filter );
			}
			return current_user_can( 'edit_post', $post_id ) ? admin_url( 'post.php?post=' . $post_id . '&action=edit' ) : '';
		}
	}
}

<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything that isn't translated by the LLM: finding/creating the destination
 * post, and the three granular "data type" sync functions (thumbnail, ACF,
 * taxonomy) that Translator composes per item based on which types were
 * selected. Each granular function returns {success, message}.
 */
class PostSync {

	/**
	 * Finds the destination post, or - only when $allow_create is true -
	 * creates it. Does NOT copy any data of its own.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param string $post_type      Post type.
	 * @param string $dest_lang      Destination language.
	 * @param string $source_lang    Source language.
	 * @param bool   $allow_create   Full mode may create; Custom mode never does.
	 * @return array{post_id:?int, error:?string}
	 */
	public static function get_or_create_dest_post( $source_post_id, $post_type, $dest_lang, $source_lang, $allow_create ) {
		$existing = Wpml::get_object_id( $source_post_id, $post_type, $dest_lang, false );

		// Hard safety net: WPML should never hand back the source post itself as
		// its own translation. If it does, refuse rather than overwrite the
		// source's own content.
		if ( $existing && (int) $existing === (int) $source_post_id ) {
			return array(
				'post_id' => null,
				'error'   => sprintf(
					/* translators: 1: post ID, 2: destination language code. */
					__( 'WPML returned a destination post (#%1$d, language %2$s) that is the same as the source post - skipped to avoid overwriting the original. Check the translation link (trid) for post #%1$d in WPML.', 'perxel-ai-translate' ),
					$source_post_id,
					$dest_lang
				),
			);
		}

		if ( $existing ) {
			// Detach WPML's "duplicate of" flag every time, same as clicking
			// WPML's own "Translate independently".
			delete_post_meta( $existing, '_icl_lang_duplicate_of' );
			return array(
				'post_id' => $existing,
				'error'   => null,
			);
		}

		if ( ! $allow_create ) {
			return array(
				'post_id' => null,
				'error'   => null,
			);
		}

		$source_post = get_post( $source_post_id );
		if ( ! $source_post ) {
			return array(
				'post_id' => null,
				'error'   => __( 'Source post not found.', 'perxel-ai-translate' ),
			);
		}

		$dest_post_id = wp_insert_post(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_author' => $source_post->post_author,
				'post_title'  => $source_post->post_title,
				'post_name'   => $source_post->post_name,
			),
			true
		);

		if ( is_wp_error( $dest_post_id ) ) {
			return array(
				'post_id' => null,
				'error'   => $dest_post_id->get_error_message(),
			);
		}

		$trid = Wpml::get_element_trid( $source_post_id, $post_type );
		Wpml::set_element_language_details( $dest_post_id, $post_type, $trid, $dest_lang, $source_lang );
		delete_post_meta( $dest_post_id, '_icl_lang_duplicate_of' );

		return array(
			'post_id' => $dest_post_id,
			'error'   => null,
		);
	}

	/**
	 * Sets the destination post's slug from its translated title and reads it
	 * back: a slug that did not stick is reported instead of staying silently in
	 * the source language. A title that is empty after sanitising (a script with
	 * no Latin letters) leaves the slug as it is.
	 *
	 * @param int    $post_id Destination post id.
	 * @param string $title   Translated title.
	 * @return string|null A warning when the slug is not the title's, null when fine.
	 */
	public static function apply_slug( $post_id, $title ) {
		$slug = sanitize_title( $title );
		if ( '' === $slug ) {
			return null;
		}

		$wanted = $slug;
		$post   = get_post( $post_id );
		if ( ! $post ) {
			return null;
		}
		if ( $post->post_name !== $slug ) {
			wp_update_post(
				array(
					'ID'        => $post_id,
					'post_name' => $slug,
				)
			);
		}

		$now = get_post_field( 'post_name', $post_id );
		// A "-2" suffix is WordPress keeping the slug unique, which is fine.
		if ( $now === $wanted || 0 === strpos( (string) $now, $wanted . '-' ) ) {
			return null;
		}

		/* translators: 1: wanted slug, 2: the slug the post has now. */
		return sprintf( __( 'Slug is "%2$s", not "%1$s".', 'perxel-ai-translate' ), $wanted, $now );
	}

	/**
	 * 'thumbnail' data type: sets the destination post's featured image. Points
	 * at the destination language's own copy of the image when WPML media
	 * translation provides one, otherwise the same file as the source.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param int    $dest_post_id   Destination post ID.
	 * @param string $dest_lang      Destination WPML language code.
	 * @param bool   $strict         Whether a partial result fails the type.
	 * @return array{success:bool, message:?string}
	 */
	public static function sync_thumbnail( $source_post_id, $dest_post_id, $dest_lang, $strict ) {
		$thumbnail_id = (int) get_post_thumbnail_id( $source_post_id );

		// Source has no featured image - nothing to do.
		if ( ! $thumbnail_id ) {
			return array(
				'success' => true,
				'message' => null,
			);
		}

		$translated   = Wpml::get_object_id( $thumbnail_id, 'attachment', $dest_lang, true );
		$thumbnail_id = $translated ? (int) $translated : $thumbnail_id;

		// Already correct. set_post_thumbnail() is just update_post_meta(), which
		// returns false when the value is unchanged, so its return value can't
		// tell "no-op" from "failed" - check the stored id directly instead.
		if ( (int) get_post_thumbnail_id( $dest_post_id ) === $thumbnail_id ) {
			return array(
				'success' => true,
				'message' => null,
			);
		}

		set_post_thumbnail( $dest_post_id, $thumbnail_id );

		if ( (int) get_post_thumbnail_id( $dest_post_id ) === $thumbnail_id ) {
			return array(
				'success' => true,
				'message' => null,
			);
		}

		return array(
			'success' => ! $strict,
			'message' => __( 'Could not set the featured image on the destination post.', 'perxel-ai-translate' ),
		);
	}

	/**
	 * 'acf' data type: copies every non-text ACF field from source to dest,
	 * blanking any translatable text nested inside a copied container.
	 *
	 * @param int  $source_post_id Source post ID.
	 * @param int  $dest_post_id   Destination post ID.
	 * @param bool $strict         Whether a partial result fails the type.
	 * @return array{success:bool, message:?string}
	 */
	public static function sync_acf( $source_post_id, $dest_post_id, $strict ) {
		$nested_translate_defs_by_top_key = array();
		foreach ( Fields::get_acf_field_defs( $source_post_id ) as $def ) {
			if ( 'acf_nested' === $def['source'] ) {
				$nested_translate_defs_by_top_key[ $def['top_key'] ][] = $def;
			}
		}

		$mismatches = array();

		foreach ( Fields::get_acf_copy_fields( $source_post_id ) as $field ) {
			$value = get_field( $field['field_key'], $source_post_id, false );

			if ( '' === $value || null === $value || false === $value || array() === $value ) {
				continue;
			}

			update_field( $field['field_key'], $value, $dest_post_id );

			$readback = get_field( $field['field_key'], $dest_post_id, false );
			if ( wp_json_encode( $readback ) !== wp_json_encode( $value ) ) {
				$mismatches[] = $field['name'];
			}

			foreach ( $nested_translate_defs_by_top_key[ $field['field_key'] ] ?? array() as $nested_def ) {
				Fields::set_value( $dest_post_id, $nested_def, '' );
			}
		}

		if ( ! $mismatches ) {
			return array(
				'success' => true,
				'message' => null,
			);
		}

		return array(
			'success' => ! $strict,
			/* translators: %s: comma-separated field names. */
			'message' => sprintf( __( 'ACF fields did not copy correctly: %s.', 'perxel-ai-translate' ), implode( ', ', $mismatches ) ),
		);
	}

	/**
	 * The ids of every term a post has in a taxonomy, whatever language the
	 * terms are in. WPML filters term queries to its current language, so this
	 * reads the relationship rows directly.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	public static function raw_term_ids( $post_id, $taxonomy ) {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WPML hides other languages' terms from the API.
			$wpdb->prepare(
				'SELECT tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tr.term_order, tt.term_id',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$post_id,
				$taxonomy
			)
		);

		return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Writes a destination post's terms in one taxonomy: exactly $dest_term_ids.
	 *
	 * WPML turns the ids handed to wp_set_object_terms() into the current
	 * language's terms, so the write runs with WPML switched to the destination
	 * language. It also hides the other languages' terms from the call's
	 * "replace", so source-language terms left on the post (a translated post
	 * that started as a copy) are removed here, but only those that have a
	 * destination-language counterpart: a term with no translation stays.
	 *
	 * @param int    $dest_post_id  Destination post id.
	 * @param string $taxonomy      Taxonomy.
	 * @param int[]  $dest_term_ids Destination-language term ids.
	 * @param string $dest_lang     Destination language.
	 */
	public static function write_terms( $dest_post_id, $taxonomy, array $dest_term_ids, $dest_lang ) {
		global $wpdb;

		$current = Wpml::get_current_language();
		Wpml::switch_language( $dest_lang );
		wp_set_object_terms( $dest_post_id, $dest_term_ids, $taxonomy, false );

		$left = array_diff( self::raw_term_ids( $dest_post_id, $taxonomy ), $dest_term_ids );
		$gone = array();
		foreach ( $left as $term_id ) {
			$counterpart = Wpml::get_object_id( $term_id, $taxonomy, $dest_lang, false );
			if ( $counterpart && (int) $counterpart !== (int) $term_id ) {
				$gone[] = (int) $term_id;
			}
		}

		if ( $gone ) {
			$tt_ids = array();
			foreach ( $gone as $term_id ) {
				$term = get_term( $term_id, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					$tt_ids[] = (int) $term->term_taxonomy_id;
				}
			}
			foreach ( $tt_ids as $tt_id ) {
				$where = array(
					'object_id'        => $dest_post_id,
					'term_taxonomy_id' => $tt_id,
				);
				// wp_remove_object_terms() does not see another language's terms under WPML.
				$wpdb->delete( $wpdb->term_relationships, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
			clean_object_term_cache( $dest_post_id, get_post_type( $dest_post_id ) );
			wp_update_term_count_now( $tt_ids, $taxonomy );
		}

		Wpml::switch_language( $current );
	}

	/**
	 * 'taxonomy' data type: remaps every taxonomy term on the source post to its
	 * destination-language counterpart via WPML, and Yoast's primary term.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param int    $dest_post_id   Destination post ID.
	 * @param string $post_type      Post type.
	 * @param string $dest_lang      Destination language.
	 * @param bool   $strict         Whether a partial mapping fails the type.
	 * @return array{success:bool, message:?string}
	 */
	public static function sync_taxonomies( $source_post_id, $dest_post_id, $post_type, $dest_lang, $strict ) {
		$taxonomies = get_object_taxonomies( $post_type, 'names' );
		$plan       = array();
		$missing    = array();

		foreach ( $taxonomies as $taxonomy ) {
			$term_ids = self::raw_term_ids( $source_post_id, $taxonomy );
			if ( empty( $term_ids ) ) {
				continue;
			}

			$dest_term_ids = array();
			foreach ( $term_ids as $term_id ) {
				$dest_term_id = Wpml::get_object_id( $term_id, $taxonomy, $dest_lang, false );
				if ( $dest_term_id ) {
					$dest_term_ids[] = $dest_term_id;
				} else {
					$missing[] = sprintf( 'term %d ("%s")', $term_id, $taxonomy );
				}
			}

			if ( $dest_term_ids ) {
				$plan[ $taxonomy ] = array_values( array_unique( $dest_term_ids ) );
			}
		}

		if ( $missing && $strict ) {
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: 1: language code, 2: comma-separated term references. */
					__( 'No %1$s translation for: %2$s - no taxonomy was written.', 'perxel-ai-translate' ),
					$dest_lang,
					implode( ', ', $missing )
				),
			);
		}

		foreach ( $plan as $taxonomy => $dest_term_ids ) {
			self::write_terms( $dest_post_id, $taxonomy, $dest_term_ids, $dest_lang );

			// Yoast's primary category / project type.
			$primary = (int) get_post_meta( $source_post_id, '_yoast_wpseo_primary_' . $taxonomy, true );
			if ( $primary ) {
				$dest_primary = Wpml::get_object_id( $primary, $taxonomy, $dest_lang, false );
				if ( $dest_primary ) {
					update_post_meta( $dest_post_id, '_yoast_wpseo_primary_' . $taxonomy, (int) $dest_primary );
				}
			}
		}

		return array(
			'success' => true,
			'message' => $missing ? sprintf(
				/* translators: 1: language code, 2: comma-separated term references. */
				__( 'No %1$s translation for: %2$s.', 'perxel-ai-translate' ),
				$dest_lang,
				implode( ', ', $missing )
			) : null,
		);
	}
}

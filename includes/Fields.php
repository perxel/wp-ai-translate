<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-field translate/copy decision, made by ACF field type, not by
 * hand-listing every field across the field groups on a site.
 */
class Fields {

	const ACF_TEXT_TYPES      = array( 'text', 'textarea', 'wysiwyg' );
	const ACF_CONTAINER_TYPES = array( 'group', 'repeater', 'flexible_content' );

	// Safety net against runaway recursion (e.g. a misconfigured ACF clone
	// field), not a limit real field groups are expected to approach.
	const MAX_ACF_DEPTH = 10;

	const RANKMATH_KEYS = array(
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
	);

	// Yoast SEO's post meta (a title or description may hold %%variable%% placeholders).
	const YOAST_KEYS = array(
		'_yoast_wpseo_title',
		'_yoast_wpseo_metadesc',
		'_yoast_wpseo_focuskw',
		'_yoast_wpseo_opengraph-title',
		'_yoast_wpseo_opengraph-description',
		'_yoast_wpseo_twitter-title',
		'_yoast_wpseo_twitter-description',
	);

	// Yoast SEO's term meta, stored in the `wpseo_taxonomy_meta` option.
	const YOAST_TERM_KEYS = array(
		'wpseo_title',
		'wpseo_desc',
		'wpseo_focuskw',
		'wpseo_opengraph-title',
		'wpseo_opengraph-description',
		'wpseo_twitter-title',
		'wpseo_twitter-description',
	);

	// The "Data to process" checklist on the confirm page, and the granular
	// per-type apply functions in Translator / PostSync. 'taxonomy' and
	// 'thumbnail' contribute no LLM field defs at all - both are structural.
	const DATA_TYPES = array( 'title', 'content', 'acf', 'rankmath', 'yoast', 'taxonomy', 'thumbnail' );

	public static function get_title_field_defs() {
		return array(
			array(
				'key'    => 'post_title',
				'source' => 'core',
			),
		);
	}

	public static function get_content_field_defs() {
		return array(
			array(
				'key'    => 'post_excerpt',
				'source' => 'core',
			),
			array(
				'key'    => 'post_content',
				'source' => 'core',
			),
		);
	}

	/**
	 * Translatable ACF fields (text/textarea/wysiwyg), found by recursing into
	 * Group, Repeater, and Flexible Content fields at any depth.
	 */
	public static function get_acf_field_defs( $post_id ) {
		$defs = array();

		if ( ! function_exists( 'get_field_objects' ) ) {
			return $defs;
		}

		$fields = get_field_objects( $post_id, false, false );
		if ( ! $fields ) {
			return $defs;
		}

		foreach ( $fields as $field ) {
			$defs = array_merge(
				$defs,
				self::collect_translate_defs( $field, $post_id, $field['key'], array(), 0 )
			);
		}

		return $defs;
	}

	/**
	 * @param array  $field   ACF field-object (schema) node.
	 * @param int    $post_id Source post, used to read repeater/flexible row counts.
	 * @param string $top_key Field key of the nearest top-level ACF field ancestor.
	 * @param array  $path    Path of $field's value within the top-level container's raw value.
	 * @param int    $depth   Recursion guard, see MAX_ACF_DEPTH.
	 * @return array
	 */
	private static function collect_translate_defs( array $field, $post_id, $top_key, array $path, $depth ) {
		if ( in_array( $field['type'], self::ACF_TEXT_TYPES, true ) ) {
			return array(
				array(
					'source'    => empty( $path ) ? 'acf' : 'acf_nested',
					'key'       => empty( $path ) ? $field['name'] : $top_key . ':' . implode( '.', $path ),
					'field_key' => $field['key'],
					'top_key'   => $top_key,
					'path'      => $path,
				),
			);
		}

		if ( $depth >= self::MAX_ACF_DEPTH || ! in_array( $field['type'], self::ACF_CONTAINER_TYPES, true ) ) {
			return array();
		}

		$defs = array();

		if ( 'group' === $field['type'] && ! empty( $field['sub_fields'] ) ) {
			foreach ( $field['sub_fields'] as $sub_field ) {
				$defs = array_merge(
					$defs,
					self::collect_translate_defs( $sub_field, $post_id, $top_key, array_merge( $path, array( $sub_field['key'] ) ), $depth + 1 )
				);
			}
			return $defs;
		}

		if ( 'repeater' === $field['type'] && ! empty( $field['sub_fields'] ) ) {
			$rows = self::read_path( $top_key, $path, $post_id );
			if ( ! is_array( $rows ) ) {
				return $defs;
			}
			foreach ( array_keys( $rows ) as $row_index ) {
				foreach ( $field['sub_fields'] as $sub_field ) {
					$defs = array_merge(
						$defs,
						self::collect_translate_defs( $sub_field, $post_id, $top_key, array_merge( $path, array( $row_index, $sub_field['key'] ) ), $depth + 1 )
					);
				}
			}
			return $defs;
		}

		if ( 'flexible_content' === $field['type'] && ! empty( $field['layouts'] ) ) {
			$rows = self::read_path( $top_key, $path, $post_id );
			if ( ! is_array( $rows ) ) {
				return $defs;
			}
			foreach ( $rows as $row_index => $row ) {
				$layout_name = is_array( $row ) && isset( $row['acf_fc_layout'] ) ? $row['acf_fc_layout'] : null;
				foreach ( $field['layouts'] as $layout ) {
					if ( empty( $layout['sub_fields'] ) || $layout['name'] !== $layout_name ) {
						continue;
					}
					foreach ( $layout['sub_fields'] as $sub_field ) {
						$defs = array_merge(
							$defs,
							self::collect_translate_defs( $sub_field, $post_id, $top_key, array_merge( $path, array( $row_index, $sub_field['key'] ) ), $depth + 1 )
						);
					}
					break;
				}
			}
			return $defs;
		}

		return $defs;
	}

	/**
	 * Reads the raw value of the top-level ACF field $top_key, then walks down
	 * $path to the value that lives there. Returns null if any segment is missing.
	 *
	 * @param string $top_key Top-level ACF field key.
	 * @param array  $path    Path segments.
	 * @param int    $post_id Post ID.
	 * @return mixed
	 */
	private static function read_path( $top_key, array $path, $post_id ) {
		$value = get_field( $top_key, $post_id, false );

		foreach ( $path as $segment ) {
			if ( is_array( $value ) && isset( $value[ $segment ] ) ) {
				$value = $value[ $segment ];
			} else {
				return null;
			}
		}

		return $value;
	}

	/**
	 * Sets $value at $path inside $container (by reference), creating
	 * intermediate arrays as needed.
	 *
	 * @param array $container Container, by reference.
	 * @param array $path      Path segments.
	 * @param mixed $value     Value to write.
	 */
	private static function write_path( &$container, array $path, $value ) {
		$ref  = &$container;
		$last = count( $path ) - 1;

		foreach ( $path as $i => $segment ) {
			if ( $i === $last ) {
				$ref[ $segment ] = $value;
			} else {
				if ( ! isset( $ref[ $segment ] ) || ! is_array( $ref[ $segment ] ) ) {
					$ref[ $segment ] = array();
				}
				$ref = &$ref[ $segment ];
			}
		}
	}

	/**
	 * Non text/textarea/wysiwyg ACF fields on the source post, copied as-is to
	 * the destination post, never sent to the translator.
	 *
	 * @param int $post_id Source post ID.
	 * @return array[] List of ['name' => field name, 'field_key' => ACF field key].
	 */
	public static function get_acf_copy_fields( $post_id ) {
		$out = array();

		if ( ! function_exists( 'get_field_objects' ) ) {
			return $out;
		}

		$fields = get_field_objects( $post_id, false, false );
		if ( ! $fields ) {
			return $out;
		}

		foreach ( $fields as $field_name => $field ) {
			if ( ! in_array( $field['type'], self::ACF_TEXT_TYPES, true ) ) {
				$out[] = array(
					'name'      => $field_name,
					'field_key' => $field['key'],
				);
			}
		}

		return $out;
	}

	public static function get_rankmath_field_defs( $post_id ) {
		$defs = array();

		if ( ! defined( 'RANK_MATH_VERSION' ) ) {
			return $defs;
		}

		foreach ( self::RANKMATH_KEYS as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( '' === $value || false === $value ) {
				continue;
			}
			$defs[] = array(
				'key'    => $key,
				'source' => 'rankmath',
			);
		}

		return $defs;
	}

	/**
	 * Yoast SEO's title / description / focus keyword / social meta of the post
	 * (when not empty), plus the same meta of the terms the post is in. Term
	 * fields are keyed `yoast_term:{taxonomy}:{term_id}:{meta key}`.
	 *
	 * @param int $post_id Source post ID.
	 * @return array
	 */
	public static function get_yoast_field_defs( $post_id ) {
		$defs = array();

		if ( ! defined( 'WPSEO_VERSION' ) ) {
			return $defs;
		}

		foreach ( self::YOAST_KEYS as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( '' === $value || false === $value ) {
				continue;
			}
			$defs[] = array(
				'key'    => $key,
				'source' => 'yoast',
			);
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return $defs;
		}

		$meta = get_option( 'wpseo_taxonomy_meta', array() );
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			if ( empty( $meta[ $taxonomy ] ) || ! is_array( $meta[ $taxonomy ] ) ) {
				continue;
			}
			foreach ( PostSync::raw_term_ids( $post_id, $taxonomy ) as $term_id ) {
				$defs = array_merge( $defs, self::get_yoast_term_field_defs( $term_id, $taxonomy, $meta ) );
			}
		}

		return $defs;
	}

	/**
	 * Yoast's non-empty meta of one term, as field defs keyed
	 * `yoast_term:{taxonomy}:{term_id}:{meta key}`.
	 *
	 * @param int        $term_id  Term id.
	 * @param string     $taxonomy Taxonomy.
	 * @param array|null $meta     The `wpseo_taxonomy_meta` option, when already read.
	 * @return array
	 */
	public static function get_yoast_term_field_defs( $term_id, $taxonomy, $meta = null ) {
		$defs = array();

		if ( ! defined( 'WPSEO_VERSION' ) ) {
			return $defs;
		}
		if ( null === $meta ) {
			$meta = get_option( 'wpseo_taxonomy_meta', array() );
		}

		foreach ( self::YOAST_TERM_KEYS as $key ) {
			if ( isset( $meta[ $taxonomy ][ $term_id ][ $key ] ) && '' !== trim( (string) $meta[ $taxonomy ][ $term_id ][ $key ] ) ) {
				$defs[] = array(
					'key'       => sprintf( 'yoast_term:%s:%d:%s', $taxonomy, $term_id, $key ),
					'source'    => 'yoast_term',
					'taxonomy'  => $taxonomy,
					'term_id'   => (int) $term_id,
					'term_meta' => $key,
				);
			}
		}

		return $defs;
	}

	// Fields that are a title or a name: a model that hands one back unchanged has skipped it.
	const TITLE_KEYS = array( 'post_title', 'name', '_yoast_wpseo_title', 'rank_math_title', 'wpseo_title' );

	/**
	 * Whether a translated title came back as the source text although the
	 * source has words of its own language: a title of two or more words with
	 * letters outside ASCII (accents, other scripts) that is the same text,
	 * whatever the capitals, is the model skipping it (all-caps titles do
	 * that). Names that legitimately stay (a brand in plain ASCII) never match.
	 * %%placeholders%% are ignored.
	 *
	 * @param string $source      Source text.
	 * @param string $translation The model's text.
	 * @return bool
	 */
	public static function looks_untranslated( $source, $translation ) {
		$plain  = static function ( $text ) {
			return trim( preg_replace( '/\s+/u', ' ', preg_replace( '/%%[^%]*%%/', ' ', (string) $text ) ) );
		};
		$source = $plain( $source );
		if ( '' === $source || mb_strtolower( $source ) !== mb_strtolower( $plain( $translation ) ) ) {
			return false;
		}

		$words = preg_split( '/[^\p{L}\p{N}]+/u', $source, -1, PREG_SPLIT_NO_EMPTY );
		return count( $words ) >= 2 && 1 === preg_match( '/[^\x00-\x7F]/u', implode( '', preg_grep( '/\p{L}/u', $words ) ) );
	}

	/**
	 * Yoast's %%variable%% placeholders in a string, sorted.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function placeholders( $text ) {
		preg_match_all( '/%%[A-Za-z0-9_\-]+(?:\([^)%]*\))?%%/', (string) $text, $m );
		$found = $m[0];
		sort( $found );
		return $found;
	}

	/**
	 * Whether a translation kept every %%placeholder%% of its source, no more, no fewer.
	 *
	 * @param string $source      Source text.
	 * @param string $translation Translated text.
	 * @return bool
	 */
	public static function placeholders_intact( $source, $translation ) {
		return self::placeholders( $source ) === self::placeholders( $translation );
	}

	/**
	 * Write one Yoast term meta value into the `wpseo_taxonomy_meta` option.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $key      One of YOAST_TERM_KEYS.
	 * @param string $value    Value.
	 */
	public static function set_yoast_term_meta( $term_id, $taxonomy, $key, $value ) {
		if ( class_exists( 'WPSEO_Taxonomy_Meta' ) && method_exists( 'WPSEO_Taxonomy_Meta', 'set_value' ) ) {
			\WPSEO_Taxonomy_Meta::set_value( $key, $value, $term_id, $taxonomy );
			return;
		}

		$meta = get_option( 'wpseo_taxonomy_meta', array() );
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}
		$meta[ $taxonomy ][ $term_id ][ $key ] = $value;
		update_option( 'wpseo_taxonomy_meta', $meta );
	}

	public static function get_translatable_field_defs( $source_post_id ) {
		return array_merge(
			self::get_title_field_defs(),
			self::get_content_field_defs(),
			self::get_acf_field_defs( $source_post_id ),
			self::get_rankmath_field_defs( $source_post_id ),
			self::get_yoast_field_defs( $source_post_id )
		);
	}

	/**
	 * LLM field defs for one entry of DATA_TYPES. 'taxonomy' and 'thumbnail'
	 * always return empty: both are structural, never sent to the LLM.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param string $type           One of DATA_TYPES.
	 * @return array
	 */
	public static function get_field_defs_for_type( $source_post_id, $type ) {
		switch ( $type ) {
			case 'title':
				return self::get_title_field_defs();
			case 'content':
				return self::get_content_field_defs();
			case 'acf':
				return self::get_acf_field_defs( $source_post_id );
			case 'rankmath':
				return self::get_rankmath_field_defs( $source_post_id );
			case 'yoast':
				return self::get_yoast_field_defs( $source_post_id );
			case 'taxonomy':
			case 'thumbnail':
				return array();
		}
		return array();
	}

	/**
	 * The text to send to the model for a post's fields: field key => text.
	 * Block-editor content is split into its readable segments, keyed
	 * `post_content#s0001`, so markup, block comments and JSON are never sent
	 * (see Blocks). Everything else is sent as is.
	 *
	 * @param int   $post_id Source post ID.
	 * @param array $fields  Field defs.
	 * @return array
	 */
	public static function payload_for( $post_id, array $fields ) {
		$payload = array();
		foreach ( $fields as $field ) {
			$value = self::get_value( $post_id, $field );
			if ( self::is_block_content( $field, $value ) ) {
				foreach ( Blocks::segments( $value ) as $key => $text ) {
					$payload[ 'post_content#' . $key ] = $text;
				}
				continue;
			}
			$payload[ $field['key'] ] = $value;
		}
		return $payload;
	}

	/**
	 * Turn a model reply for payload_for() back into field key => text: the
	 * `post_content#sNNNN` segments are put back into the source markup.
	 *
	 * @param int      $post_id      Source post ID.
	 * @param array    $fields       Field defs.
	 * @param array    $translations The model's reply.
	 * @param string[] $warnings     Segments kept as their source text.
	 * @return array
	 */
	public static function collapse( $post_id, array $fields, array $translations, &$warnings = array() ) {
		foreach ( $fields as $field ) {
			$value = self::get_value( $post_id, $field );
			if ( ! self::is_block_content( $field, $value ) ) {
				continue;
			}

			$segments = array();
			foreach ( $translations as $key => $text ) {
				if ( 0 === strpos( (string) $key, 'post_content#' ) ) {
					$segments[ substr( $key, strlen( 'post_content#' ) ) ] = $text;
					unset( $translations[ $key ] );
				}
			}

			$translations['post_content'] = Blocks::rebuild( $value, $segments, $warnings );
		}
		return $translations;
	}

	protected static function is_block_content( array $field, $value ) {
		return 'core' === $field['source'] && 'post_content' === $field['key'] && Blocks::has_blocks( $value );
	}

	public static function get_value( $post_id, array $field ) {
		switch ( $field['source'] ) {
			case 'core':
				$post = get_post( $post_id );
				return $post ? (string) $post->{$field['key']} : '';

			case 'acf':
				if ( ! function_exists( 'get_field' ) ) {
					return '';
				}
				$selector = ! empty( $field['field_key'] ) ? $field['field_key'] : $field['key'];
				$value    = get_field( $selector, $post_id );
				return is_string( $value ) ? $value : ( $value ? (string) $value : '' );

			case 'acf_nested':
				if ( ! function_exists( 'get_field' ) ) {
					return '';
				}
				$value = self::read_path( $field['top_key'], $field['path'], $post_id );
				return is_string( $value ) ? $value : ( $value ? (string) $value : '' );

			case 'rankmath':
			case 'yoast':
				return (string) get_post_meta( $post_id, $field['key'], true );

			case 'term':
				// $post_id is the term id for a term item (see Terms).
				$term = get_term( (int) $post_id, $field['taxonomy'] );
				return $term && ! is_wp_error( $term ) ? (string) $term->{$field['key']} : '';

			case 'yoast_term':
				$meta = get_option( 'wpseo_taxonomy_meta', array() );
				return (string) ( $meta[ $field['taxonomy'] ][ $field['term_id'] ][ $field['term_meta'] ] ?? '' );
		}

		return '';
	}

	public static function set_value( $post_id, array $field, $value ) {
		switch ( $field['source'] ) {
			case 'core':
				// wp_update_post() expects slashed data (it unslashes): without this the
				// backslashes in block JSON (\u0022) would be stripped.
				wp_update_post(
					array(
						'ID'          => $post_id,
						$field['key'] => wp_slash( $value ),
					)
				);
				break;

			case 'acf':
				if ( ! function_exists( 'update_field' ) ) {
					break;
				}
				$selector = ! empty( $field['field_key'] ) ? $field['field_key'] : $field['key'];
				update_field( $selector, $value, $post_id );
				break;

			case 'acf_nested':
				if ( ! function_exists( 'get_field' ) || ! function_exists( 'update_field' ) ) {
					break;
				}
				$container = get_field( $field['top_key'], $post_id, false );
				if ( ! is_array( $container ) ) {
					$container = array();
				}
				self::write_path( $container, $field['path'], $value );
				update_field( $field['top_key'], $container, $post_id );
				break;

			case 'rankmath':
			case 'yoast':
				// Meta writes expect slashed data.
				update_post_meta( $post_id, $field['key'], wp_slash( $value ) );
				break;

			case 'term':
			case 'yoast_term':
				// A term's own fields are written by Terms::write_item(); a term meta value is written for the destination language's own term.
				// $post_id is not used; see Translator::apply_type().
				break;
		}
	}

	/**
	 * LLM field defs with non-empty source content, unioned across whichever of
	 * DATA_TYPES are selected. Always overwrites; doesn't look at the
	 * destination post at all.
	 *
	 * @param int   $source_post_id Source post ID.
	 * @param array $types          Subset of DATA_TYPES to include.
	 * @return array
	 */
	public static function compute_field_plan( $source_post_id, array $types ) {
		$defs = array();
		foreach ( $types as $type ) {
			$defs = array_merge( $defs, self::get_field_defs_for_type( $source_post_id, $type ) );
		}

		$to_translate = array();

		foreach ( $defs as $field ) {
			if ( '' !== self::get_value( $source_post_id, $field ) ) {
				$to_translate[] = $field;
			}
		}

		return $to_translate;
	}
}

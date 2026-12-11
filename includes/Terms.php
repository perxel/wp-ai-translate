<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Taxonomy terms as run items. A term is one item whose `post_type` is
 * `term:{taxonomy}` and whose `source_post_id` is the term id, so batching,
 * cost, retries and the activity log all work as they do for posts. Its
 * translated name, slug, description and Yoast term meta are written to a new
 * term in the destination language, joined to the source term's WPML
 * translation group (trid).
 *
 * Terms already translated are never touched. A post's own term remap
 * (PostSync::sync_taxonomies) finds the new terms, and a term written after
 * its posts are attached to them (attach_to_written_posts), so the order of
 * items in a run does not matter.
 */
class Terms {

	const PREFIX = 'term:';

	/**
	 * @param array $item Run item.
	 * @return bool
	 */
	public static function is_item( array $item ) {
		return isset( $item['post_type'] ) && 0 === strpos( (string) $item['post_type'], self::PREFIX );
	}

	/**
	 * @param string $post_type An item's post_type.
	 * @return string The taxonomy, '' for a post item.
	 */
	public static function taxonomy_of( $post_type ) {
		return 0 === strpos( (string) $post_type, self::PREFIX ) ? substr( $post_type, strlen( self::PREFIX ) ) : '';
	}

	/**
	 * WPML-translated taxonomies of a post type (every one when none is given).
	 *
	 * @param string $post_type Post type, '' for all.
	 * @return string[]
	 */
	public static function taxonomies( $post_type = '' ) {
		$names = '' === $post_type ? get_taxonomies( array(), 'names' ) : get_object_taxonomies( $post_type, 'names' );
		return array_values(
			array_filter(
				$names,
				static function ( $taxonomy ) {
					return Wpml::is_taxonomy_translated( $taxonomy );
				}
			)
		);
	}

	/**
	 * "Term name (taxonomy #id)" for the activity log.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	public static function label( $term_id, $taxonomy ) {
		$term = get_term( (int) $term_id, $taxonomy );
		$name = $term && ! is_wp_error( $term ) ? $term->name : '(no name)';
		return sprintf( '%s (%s #%d)', $name, $taxonomy, (int) $term_id );
	}

	/**
	 * Name, description and Yoast meta of a term, as field defs.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 * @return array
	 */
	public static function field_defs( $term_id, $taxonomy ) {
		$defs = array();
		foreach ( array( 'name', 'description' ) as $key ) {
			$defs[] = array(
				'key'      => $key,
				'source'   => 'term',
				'taxonomy' => $taxonomy,
			);
		}

		$defs = array_merge( $defs, Fields::get_yoast_term_field_defs( $term_id, $taxonomy ) );

		return array_values(
			array_filter(
				$defs,
				static function ( $field ) use ( $term_id ) {
					return '' !== trim( Fields::get_value( $term_id, $field ) );
				}
			)
		);
	}

	/**
	 * Run items for the terms that still need a translation, parents before
	 * children.
	 *
	 * @param array<string,int[]> $ids_by_taxonomy Taxonomy => source term ids.
	 * @param string              $source_lang      Source language.
	 * @param string              $dest_lang        Destination language.
	 * @return array[] Items for Runs::add_items().
	 */
	public static function items_for( array $ids_by_taxonomy, $source_lang, $dest_lang ) {
		$items = array();

		foreach ( $ids_by_taxonomy as $taxonomy => $ids ) {
			$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );

			// A translated child needs its parent's translation: take the ancestors along.
			if ( is_taxonomy_hierarchical( $taxonomy ) ) {
				foreach ( $ids as $id ) {
					$ids = array_merge( $ids, array_map( 'intval', get_ancestors( $id, $taxonomy, 'taxonomy' ) ) );
				}
				$ids = array_values( array_unique( $ids ) );
				usort(
					$ids,
					static function ( $a, $b ) use ( $taxonomy ) {
						return count( get_ancestors( $a, $taxonomy, 'taxonomy' ) ) - count( get_ancestors( $b, $taxonomy, 'taxonomy' ) );
					}
				);
			}

			foreach ( $ids as $id ) {
				// Only terms that are in the source language and have no translation yet.
				$in_source = Wpml::get_object_id( $id, $taxonomy, $source_lang, false );
				if ( ! $in_source || (int) $in_source !== $id || Wpml::get_object_id( $id, $taxonomy, $dest_lang, false ) ) {
					continue;
				}

				$fields = self::field_defs( $id, $taxonomy );
				$names  = wp_list_pluck( $fields, 'key' );
				if ( ! in_array( 'name', $names, true ) ) {
					continue;
				}

				$before = array();
				foreach ( $fields as $field ) {
					$before[ $field['key'] ] = Fields::get_value( $id, $field );
				}

				$items[] = array(
					'source_post_id' => $id,
					'post_type'      => self::PREFIX . $taxonomy,
					'action'         => 'create',
					'status'         => 'pending',
					'fields'         => $fields,
					'before'         => $before,
				);
			}
		}

		return $items;
	}

	/**
	 * Items for the terms the given source posts are in.
	 *
	 * @param int[]  $post_ids    Source post ids.
	 * @param string $post_type   Their post type.
	 * @param string $source_lang Source language.
	 * @param string $dest_lang   Destination language.
	 * @return array[]
	 */
	public static function items_for_posts( array $post_ids, $post_type, $source_lang, $dest_lang ) {
		$by_taxonomy = array();
		foreach ( self::taxonomies( $post_type ) as $taxonomy ) {
			foreach ( $post_ids as $post_id ) {
				$by_taxonomy[ $taxonomy ] = array_merge( $by_taxonomy[ $taxonomy ] ?? array(), PostSync::raw_term_ids( $post_id, $taxonomy ) );
			}
		}
		return self::items_for( $by_taxonomy, $source_lang, $dest_lang );
	}

	/**
	 * Items for every term of the given taxonomies, used or not.
	 *
	 * @param string[] $taxonomies  Taxonomies.
	 * @param string   $source_lang Source language.
	 * @param string   $dest_lang   Destination language.
	 * @return array[]
	 */
	public static function items_for_taxonomies( array $taxonomies, $source_lang, $dest_lang ) {
		$by_taxonomy = array();
		$current     = Wpml::get_current_language();
		Wpml::switch_language( 'all' );
		foreach ( $taxonomies as $taxonomy ) {
			$ids = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			if ( ! is_wp_error( $ids ) ) {
				$by_taxonomy[ $taxonomy ] = array_map( 'intval', $ids );
			}
		}
		Wpml::switch_language( $current );
		return self::items_for( $by_taxonomy, $source_lang, $dest_lang );
	}

	/**
	 * Estimated tokens and USD for a set of term items (one batched request's worth).
	 *
	 * @param array[] $items       Items from items_for().
	 * @param string  $source_lang Source language.
	 * @param string  $dest_lang   Destination language.
	 * @return array{tokens:int, cost_usd:float}
	 */
	public static function estimate( array $items, $source_lang, $dest_lang ) {
		$model  = Settings::model();
		$system = mb_strlen( Provider::build_batch_system_prompt( Settings::get( 'prompt' ), $source_lang, $dest_lang ) );
		$prompt = 0;
		$output = 0;
		foreach ( $items as $item ) {
			$e       = Provider::estimate_job_tokens( Fields::payload_for( $item['source_post_id'], $item['fields'] ), $system );
			$prompt += $e['prompt_tokens'];
			$output += $e['completion_tokens'];
		}
		return array(
			'tokens'   => $prompt + $output,
			'cost_usd' => Provider::estimate_cost( $prompt, $output, $model['input'], $model['output'] ),
		);
	}

	/**
	 * Row data for the progress screen.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 * @return array|null id, title, status (the taxonomy), edit_url.
	 */
	public static function snapshot( $term_id, $taxonomy ) {
		$term = $term_id ? get_term( (int) $term_id, $taxonomy ) : null;
		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}
		return array(
			'id'       => (int) $term_id,
			'title'    => $term->name,
			'status'   => $taxonomy,
			'edit_url' => get_edit_term_link( (int) $term_id, $taxonomy ),
		);
	}

	/**
	 * Write a translated term item: create (or update) the destination term,
	 * join it to the source term's translation group, write its Yoast meta.
	 * Runs inside the write lock.
	 *
	 * @param array $run  Run row.
	 * @param array $item Item with a stored preview.
	 * @return array Updated item.
	 */
	public static function write_item( array $run, array $item ) {
		$taxonomy = self::taxonomy_of( $item['post_type'] );
		$term_id  = (int) $item['source_post_id'];
		$label    = self::label( $term_id, $taxonomy );
		$fail     = static function ( $message ) use ( $run, $item, $label ) {
			Runs::log( $run['id'], $item['id'], $label . ': ' . $message );
			return Runs::update_item(
				$item['id'],
				array(
					'status'          => 'error',
					'error_message'   => $message,
					'has_apply_error' => 1,
				)
			);
		};

		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return $fail( __( 'Source term not found.', 'perxel-ai-translate' ) );
		}

		$translations = (array) $item['preview'];
		$name         = isset( $translations['name'] ) ? trim( (string) $translations['name'] ) : '';
		if ( '' === $name ) {
			return $fail( __( 'The model returned no name for this term.', 'perxel-ai-translate' ) );
		}
		$description = isset( $translations['description'] ) ? (string) $translations['description'] : '';

		$dest_lang   = $run['dest_lang'];
		$dest_id     = (int) Wpml::get_object_id( $term_id, $taxonomy, $dest_lang, false );
		$was_created = false;

		if ( $dest_id && $dest_id === $term_id ) {
			return $fail( __( 'WPML returned the source term as its own translation - skipped.', 'perxel-ai-translate' ) );
		}

		$current = Wpml::get_current_language();
		Wpml::switch_language( $dest_lang );

		if ( $dest_id ) {
			wp_update_term(
				$dest_id,
				$taxonomy,
				array(
					'name'        => $name,
					'description' => $description,
				)
			);
		} else {
			$trid = Wpml::get_term_trid( $term->term_taxonomy_id, $taxonomy );
			if ( ! $trid ) {
				Wpml::switch_language( $current );
				return $fail( __( 'WPML has no translation group for the source term.', 'perxel-ai-translate' ) );
			}

			$args = array(
				'description' => $description,
				'parent'      => $term->parent ? (int) Wpml::get_object_id( $term->parent, $taxonomy, $dest_lang, false ) : 0,
			);
			$slug = sanitize_title( $name );
			if ( '' !== $slug ) {
				$args['slug'] = $slug;
			}

			$result = wp_insert_term( $name, $taxonomy, $args );
			if ( is_wp_error( $result ) && 'term_exists' === $result->get_error_code() ) {
				// The name or slug is taken (often by the source term itself): keep both terms, tell them apart by the language.
				$args['slug'] = ( '' !== $slug ? $slug : 'term' ) . '-' . $dest_lang;
				$result       = wp_insert_term( $name, $taxonomy, $args );
			}
			if ( is_wp_error( $result ) ) {
				Wpml::switch_language( $current );
				return $fail( $result->get_error_message() );
			}

			$dest_id   = (int) $result['term_id'];
			$dest_term = get_term( $dest_id, $taxonomy );
			Wpml::set_term_language_details( $dest_term->term_taxonomy_id, $taxonomy, $trid, $dest_lang, $run['source_lang'] );
			$was_created = true;
		}

		Wpml::switch_language( $current );

		foreach ( (array) $item['fields'] as $field ) {
			if ( 'yoast_term' === $field['source'] && ! empty( $translations[ $field['key'] ] ) ) {
				Fields::set_yoast_term_meta( $dest_id, $taxonomy, $field['term_meta'], $translations[ $field['key'] ] );
			}
		}

		self::attach_to_written_posts( $run, $term_id, $taxonomy, $dest_id );

		Runs::log( $run['id'], $item['id'], sprintf( '%s: %s %s term #%d', $label, $was_created ? 'created' : 'updated', $dest_lang, $dest_id ) );

		return Runs::update_item(
			$item['id'],
			array(
				'status'          => 'done',
				'dest_post_id'    => $dest_id,
				'results'         => array(
					'taxonomy' => array(
						'success' => true,
						'message' => null,
					),
				),
				'has_warning'     => 0,
				'has_apply_error' => 0,
				'error_message'   => null,
			)
		);
	}

	/**
	 * Posts of this run that were written before this term existed in the
	 * destination language get it now.
	 *
	 * @param array  $run       Run row.
	 * @param int    $term_id   Source term id.
	 * @param string $taxonomy  Taxonomy.
	 * @param int    $dest_term Destination term id.
	 */
	protected static function attach_to_written_posts( array $run, $term_id, $taxonomy, $dest_term ) {
		$current = Wpml::get_current_language();
		foreach ( Runs::items( $run['id'] ) as $other ) {
			if ( self::is_item( $other ) || 'done' !== $other['status'] || empty( $other['dest_post_id'] ) ) {
				continue;
			}
			if ( ! in_array( $term_id, PostSync::raw_term_ids( $other['source_post_id'], $taxonomy ), true ) ) {
				continue;
			}
			Wpml::switch_language( $run['dest_lang'] );
			wp_set_object_terms( $other['dest_post_id'], array( $dest_term ), $taxonomy, true );
		}
		Wpml::switch_language( $current );
	}

	/**
	 * A run of term items only (the `terms` command).
	 *
	 * @param array[] $items  From items_for_taxonomies().
	 * @param array   $config source_lang, dest_lang, batched.
	 * @return int|\WP_Error Run id.
	 */
	public static function create_run( array $items, array $config ) {
		if ( empty( $items ) ) {
			return new \WP_Error( 'pxat_nothing_to_do', __( 'No terms to translate: every term already has a translation.', 'perxel-ai-translate' ) );
		}

		$key_budget = Provider::key_budget();
		if ( $key_budget && $key_budget['remaining'] <= 0 ) {
			return new \WP_Error( 'pxat_no_credit', __( 'The API key has reached its spending limit. Top up your account, then try again.', 'perxel-ai-translate' ) );
		}

		$model  = Settings::model();
		$run_id = Runs::create(
			array(
				'model'        => $model['id'],
				'model_label'  => $model['label'],
				'input_rate'   => $model['input'],
				'output_rate'  => $model['output'],
				'max_output'   => $model['max_output'],
				'source_lang'  => $config['source_lang'],
				'dest_lang'    => $config['dest_lang'],
				'data_mode'    => 'custom',
				'custom_types' => array( 'taxonomy' ),
				'batched'      => ! empty( $config['batched'] ) && count( $items ) > 1,
			)
		);
		Runs::add_items( $run_id, $items );
		Runs::log( $run_id, 0, sprintf( 'Run #%d created - %d term(s), %s to %s', $run_id, count( $items ), $config['source_lang'], $config['dest_lang'] ) );

		return (int) $run_id;
	}
}

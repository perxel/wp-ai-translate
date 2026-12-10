<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs one item of a translation run end to end: translate the text through
 * the AI provider, then write everything (text fields, ACF, taxonomy, featured
 * image) into the WPML destination post. There is no separate "apply" step -
 * a run always writes; review the result in the editor.
 *
 * Full mode's per-type failures are non-blocking warnings (the destination
 * still gets everything that could be written); Custom mode's are hard errors
 * (the item ends 'error', retryable). See $strict.
 */
class Translator {

	// Parallel browser workers for a batched run. The DB claim (Runs::claim_ids)
	// makes running more than one safe. Filterable, kept low: each worker holds a
	// long request open against the host's PHP-FPM pool.
	const BATCH_WORKER_COUNT = 2;

	public static function worker_count( $run ) {
		if ( empty( $run['batched'] ) ) {
			return 1;
		}
		/**
		 * Filters the number of parallel browser workers for a batched run.
		 *
		 * @param int $count Default BATCH_WORKER_COUNT.
		 */
		return max( 1, (int) apply_filters( 'pxat_batch_worker_count', self::BATCH_WORKER_COUNT ) );
	}

	public static function type_label( $type ) {
		$labels = array(
			'title'     => __( 'Title / Slug', 'perxel-ai-translate' ),
			'content'   => __( 'Content', 'perxel-ai-translate' ),
			'acf'       => 'ACF',
			'rankmath'  => 'Rank Math',
			'yoast'     => 'Yoast SEO',
			'taxonomy'  => __( 'Taxonomy', 'perxel-ai-translate' ),
			'thumbnail' => __( 'Featured image', 'perxel-ai-translate' ),
		);
		return $labels[ $type ] ?? $type;
	}

	protected static function resolve_types( array $run ) {
		return 'full' === $run['data_mode'] ? Fields::DATA_TYPES : $run['custom_types'];
	}

	/**
	 * "Post title (#id)" for the activity log - far easier to scan than a bare
	 * id. Title trimmed so one line stays readable.
	 *
	 * @param int    $post_id   Post id (a term id for a term item).
	 * @param string $post_type The item's post type, to tell a term item from a post.
	 * @return string
	 */
	protected static function post_label( $post_id, $post_type = '' ) {
		if ( Terms::taxonomy_of( $post_type ) ) {
			return Terms::label( $post_id, Terms::taxonomy_of( $post_type ) );
		}
		$post  = get_post( (int) $post_id );
		$title = $post && '' !== trim( (string) $post->post_title ) ? trim( $post->post_title ) : '(no title)';
		if ( mb_strlen( $title ) > 50 ) {
			$title = rtrim( mb_substr( $title, 0, 50 ) ) . '…';
		}
		return sprintf( '%s (#%d)', $title, (int) $post_id );
	}

	/**
	 * Cost for a log line: always the exact USD, plus the dong equivalent on a
	 * Vietnamese-default site (the AI providers bill in USD, but that is what the
	 * user thinks in).
	 *
	 * @param float $usd Cost in USD.
	 * @return string
	 */
	protected static function cost_label( $usd ) {
		$out = Format::money_usd( $usd );
		if ( 'VND' === Format::currency() ) {
			$out .= ' (' . Format::cost( $usd ) . ')';
		}
		return $out;
	}

	/**
	 * Subset of $types that need a model call - everything except the
	 * structural-only 'taxonomy' and 'thumbnail'.
	 *
	 * @param array $types Type list.
	 * @return array
	 */
	protected static function llm_types( array $types ) {
		return array_values( array_diff( $types, array( 'taxonomy', 'thumbnail' ) ) );
	}

	/**
	 * The text types an item sends to the model. A term item always sends its
	 * name, description and Yoast meta (it exists only because 'taxonomy' was chosen).
	 *
	 * @param array $run  Run row.
	 * @param array $item Item.
	 * @return array
	 */
	protected static function item_text_types( array $run, array $item ) {
		return Terms::is_item( $item ) ? array( 'taxonomy' ) : self::llm_types( self::resolve_types( $run ) );
	}

	protected static function build_payload( array $item ) {
		return Fields::payload_for( $item['source_post_id'], (array) $item['fields'] );
	}

	/*
	---------------------------------------------------------------------
	 * Single-item flow
	 * ------------------------------------------------------------------- */

	/**
	 * @param array $run  Run row.
	 * @param array $item Claimed item (status 'translating').
	 * @return array Updated item.
	 */
	public static function process_item( array $run, array $item ) {
		$item = self::translate_step( $run, $item );

		if ( in_array( $item['status'], array( 'error', 'skipped' ), true ) ) {
			return $item;
		}

		return self::write_step( $run, $item );
	}

	/**
	 * Translate phase only. On return the item either carries a stored preview
	 * (status still 'translating') or is 'error' / 'skipped'.
	 *
	 * @param array $run  Run row.
	 * @param array $item Item.
	 * @return array Updated item.
	 */
	protected static function translate_step( array $run, array $item ) {
		$label      = self::post_label( $item['source_post_id'], $item['post_type'] );
		$text_types = self::item_text_types( $run, $item );

		if ( empty( $text_types ) ) {
			Runs::log( $run['id'], $item['id'], $label . ': no text field selected, nothing to send to the model' );
			return Runs::update_item(
				$item['id'],
				array(
					'preview'           => array(),
					'prompt_tokens'     => 0,
					'completion_tokens' => 0,
					'cost_usd'          => 0.0,
				)
			);
		}

		if ( empty( $item['fields'] ) ) {
			Runs::log( $run['id'], $item['id'], $label . ': nothing to translate, skipping' );
			return Runs::update_item(
				$item['id'],
				array(
					'status'        => 'skipped',
					'error_message' => __( 'Nothing to translate.', 'perxel-ai-translate' ),
				)
			);
		}

		// An earlier request translated this post but died before (or during)
		// the write - the stored preview is still good, so skip the model and
		// go straight to writing it. Keeps a retried / reclaimed row from being
		// charged twice.
		if ( ! empty( $item['preview'] ) ) {
			Runs::log( $run['id'], $item['id'], $label . ': already translated by an earlier request, writing the stored result' );
			return $item;
		}

		$payload = self::build_payload( $item );

		$type_names = implode( ', ', array_map( array( __CLASS__, 'type_label' ), $text_types ) );
		Runs::log(
			$run['id'],
			$item['id'],
			sprintf( '%s: translating %s - %d text field(s), %s to %s', $label, $type_names, count( $payload ), $run['source_lang'], $run['dest_lang'] )
		);

		// Only block markup and nothing readable in it: nothing to ask the model.
		if ( empty( $payload ) ) {
			$result = array(
				'fields' => array(),
				'usage'  => array(
					'prompt_tokens'     => 0,
					'completion_tokens' => 0,
				),
			);
		} else {
			$result = Provider::translate(
				$payload,
				$run['source_lang'],
				$run['dest_lang'],
				$run['model'],
				static function ( $message ) use ( $run, $item, $label ) {
					Runs::log( $run['id'], $item['id'], $label . ': ' . $message );
				}
			);
		}

		if ( is_wp_error( $result ) ) {
			Runs::log( $run['id'], $item['id'], $label . ': model error: ' . $result->get_error_message() );
			return Runs::update_item(
				$item['id'],
				array(
					'status'        => 'error',
					'error_message' => $result->get_error_message(),
				)
			);
		}

		$usage = $result['usage'];

		$translations = self::collapse_blocks( $run, $item, $result['fields'] );
		$translations = self::guard_placeholders( $run, $item, $translations );
		self::warn_missing_keys( $run, $item, $translations );

		$retry                       = self::retry_unchanged(
			$run,
			array(
				$item['id'] => array(
					'item'         => $item,
					'translations' => $translations,
				),
			)
		)[ $item['id'] ];
		$translations                = $retry['translations'];
		$usage['prompt_tokens']     += $retry['prompt_tokens'];
		$usage['completion_tokens'] += $retry['completion_tokens'];
		$cost                        = Provider::estimate_cost( $usage['prompt_tokens'], $usage['completion_tokens'], $run['input_rate'], $run['output_rate'] );

		Runs::log(
			$run['id'],
			$item['id'],
			sprintf( '%s: translated - %s', $label, self::cost_label( $cost ) )
		);

		return Runs::update_item(
			$item['id'],
			array(
				'error_message'     => null,
				'preview'           => $translations,
				'prompt_tokens'     => $usage['prompt_tokens'],
				'completion_tokens' => $usage['completion_tokens'],
				'cost_usd'          => $cost,
			)
		);
	}

	/**
	 * A title (or term name, SEO title) the model handed back unchanged although
	 * its source has words of its own language - all-caps titles do this - is
	 * asked for once more, alone, with a pointed instruction. The second answer
	 * is used when it differs; otherwise the first stays and the log says so.
	 *
	 * @param array   $run     Run row.
	 * @param array[] $entries Item id => array( 'item' => item, 'translations' => field key => text ).
	 * @return array[] Item id => array( 'translations' => ..., 'prompt_tokens' => int, 'completion_tokens' => int ) of the extra request (0 when none).
	 */
	public static function retry_unchanged( array $run, array $entries ) {
		$payload = array();
		foreach ( $entries as $id => $entry ) {
			foreach ( (array) $entry['item']['fields'] as $field ) {
				if ( ! in_array( $field['key'], Fields::TITLE_KEYS, true ) || ! isset( $entry['translations'][ $field['key'] ] ) ) {
					continue;
				}
				$source = Fields::get_value( $entry['item']['source_post_id'], $field );
				if ( Fields::looks_untranslated( $source, (string) $entry['translations'][ $field['key'] ] ) ) {
					$payload[ (string) $id ][ $field['key'] ] = $source;
				}
			}
		}

		$out = array();
		foreach ( $entries as $id => $entry ) {
			$out[ $id ] = array(
				'translations'      => $entry['translations'],
				'prompt_tokens'     => 0,
				'completion_tokens' => 0,
			);
		}
		if ( ! $payload ) {
			return $out;
		}

		Runs::log( $run['id'], 0, sprintf( '%d title(s) came back unchanged (#%s); asking once more', count( $payload, COUNT_RECURSIVE ) - count( $payload ), implode( ', #', array_keys( $payload ) ) ) );

		$result = Provider::translate_batch(
			$payload,
			$run['source_lang'],
			$run['dest_lang'],
			$run['model'],
			static function ( $message ) use ( $run ) {
				Runs::log( $run['id'], 0, 'retry: ' . $message );
			},
			sprintf( 'Each value below is a title or name written in "%s" that was returned untranslated by mistake. Translate it into "%s" like any other title, keeping capitals if the original is in capitals.', $run['source_lang'], $run['dest_lang'] )
		);

		if ( is_wp_error( $result ) ) {
			Runs::log( $run['id'], 0, 'retry failed, keeping the first answers: ' . $result->get_error_message() );
			return $out;
		}

		$share = 1 / max( 1, count( $payload ) );
		foreach ( $payload as $id => $keys ) {
			$id = (int) $id;
			foreach ( $keys as $key => $source ) {
				$again = $result['results'][ (string) $id ][ $key ] ?? null;
				if ( is_string( $again ) && '' !== trim( $again ) && ! Fields::looks_untranslated( $source, $again ) ) {
					$out[ $id ]['translations'][ $key ] = $again;
				} else {
					Runs::log( $run['id'], $id, sprintf( '%s: %s still unchanged after the retry, keeping it', self::post_label( $entries[ $id ]['item']['source_post_id'], $entries[ $id ]['item']['post_type'] ), $key ) );
				}
			}
			$out[ $id ]['prompt_tokens']     = (int) round( $result['usage']['prompt_tokens'] * $share );
			$out[ $id ]['completion_tokens'] = (int) round( $result['usage']['completion_tokens'] * $share );
		}

		return $out;
	}

	/**
	 * Put block-content segments back into the source markup (see Blocks).
	 *
	 * @param array $run          Run row.
	 * @param array $item         Item.
	 * @param array $translations The model's reply for this item.
	 * @return array Field key => translated text.
	 */
	protected static function collapse_blocks( array $run, array $item, array $translations ) {
		$warnings     = array();
		$translations = Fields::collapse( $item['source_post_id'], (array) $item['fields'], $translations, $warnings );
		foreach ( $warnings as $line ) {
			Runs::log( $run['id'], $item['id'], self::post_label( $item['source_post_id'], $item['post_type'] ) . ': block text ' . $line );
		}
		return $translations;
	}

	/**
	 * Yoast's %%variable%% placeholders must come back exactly as they went in:
	 * when a translated Yoast field lost or changed one, keep that field's
	 * source text instead (a Vietnamese title beats a broken variable).
	 *
	 * @param array $run          Run row.
	 * @param array $item         Item.
	 * @param array $translations Field key => translated text.
	 * @return array The translations, with offending Yoast fields reset to their source.
	 */
	protected static function guard_placeholders( array $run, array $item, array $translations ) {
		foreach ( (array) $item['fields'] as $field ) {
			if ( ! in_array( $field['source'], array( 'yoast', 'yoast_term' ), true ) || ! isset( $translations[ $field['key'] ] ) ) {
				continue;
			}
			$source = Fields::get_value( $item['source_post_id'], $field );
			if ( ! Fields::placeholders_intact( $source, (string) $translations[ $field['key'] ] ) ) {
				Runs::log( $run['id'], $item['id'], self::post_label( $item['source_post_id'], $item['post_type'] ) . ': ' . $field['key'] . ' lost a %%placeholder%% in translation, keeping the source text' );
				$translations[ $field['key'] ] = $source;
			}
		}
		return $translations;
	}

	protected static function warn_missing_keys( array $run, array $item, array $translations ) {
		$missing = array();
		foreach ( (array) $item['fields'] as $field ) {
			if ( ! array_key_exists( $field['key'], $translations ) ) {
				$missing[] = $field['key'];
			}
		}
		if ( $missing ) {
			Runs::log( $run['id'], $item['id'], self::post_label( $item['source_post_id'], $item['post_type'] ) . ': fields missing from the model reply - ' . implode( ', ', $missing ) );
		}
	}

	/**
	 * Write phase: create/find the destination post and write every selected
	 * data type into it. Serialised across workers by the write lock.
	 *
	 * @param array $run  Run row.
	 * @param array $item Item carrying a stored preview.
	 * @return array Updated item.
	 */
	protected static function write_step( array $run, array $item ) {
		return Runs::with_write_lock(
			static function () use ( $run, $item ) {
				if ( Terms::is_item( $item ) ) {
					return Terms::write_item( $run, $item );
				}

				$label        = self::post_label( $item['source_post_id'], $item['post_type'] );
				$types        = self::resolve_types( $run );
				$strict       = 'custom' === $run['data_mode'];
				$allow_create = 'full' === $run['data_mode'];

				$sync = PostSync::get_or_create_dest_post(
					$item['source_post_id'],
					$item['post_type'],
					$run['dest_lang'],
					$run['source_lang'],
					$allow_create
				);

				if ( $sync['error'] ) {
					Runs::log( $run['id'], $item['id'], $label . ': ' . $sync['error'] );
					return Runs::update_item(
						$item['id'],
						array(
							'status'          => 'error',
							'error_message'   => $sync['error'],
							'has_apply_error' => 1,
						)
					);
				}

				if ( ! $sync['post_id'] ) {
					Runs::log( $run['id'], $item['id'], $label . ': no destination post to write to, skipping' );
					return Runs::update_item(
						$item['id'],
						array(
							'status'        => 'skipped',
							'error_message' => __( 'No existing translation to write into.', 'perxel-ai-translate' ),
						)
					);
				}

				$dest_post_id = (int) $sync['post_id'];
				$translations = (array) $item['preview'];
				$results      = array();

				Runs::log(
					$run['id'],
					$item['id'],
					sprintf(
						'%s: writing into %s post #%d (%s)',
						$label,
						$run['dest_lang'],
						$dest_post_id,
						'update' === $item['action'] ? 'existing translation' : 'created'
					)
				);

				foreach ( $types as $type ) {
					$results[ $type ] = self::apply_type( $type, $run, $item, $dest_post_id, $translations, $strict );
				}

				$hard_fail = (bool) array_filter(
					$results,
					static function ( $r ) {
						return ! $r['success'];
					}
				);
				$soft_warn = (bool) array_filter(
					$results,
					static function ( $r ) {
						return $r['success'] && $r['message'];
					}
				);

				$failed_types = array();
				$summary      = array();
				foreach ( $results as $type => $r ) {
					$tl = self::type_label( $type );
					if ( ! $r['success'] ) {
						$failed_types[] = $tl;
						$summary[]      = $tl . ' failed' . ( '' !== (string) $r['message'] ? ' (' . $r['message'] . ')' : '' );
					} elseif ( '' !== (string) $r['message'] ) {
						$summary[] = $tl . ' (' . $r['message'] . ')';
					} else {
						$summary[] = $tl . ' ok';
					}
				}

				Runs::log( $run['id'], $item['id'], $label . ': ' . implode( ' · ', $summary ) );

				$updated = Runs::update_item(
					$item['id'],
					array(
						'status'          => $hard_fail ? 'error' : 'done',
						'dest_post_id'    => $dest_post_id,
						'results'         => $results,
						'has_warning'     => $soft_warn ? 1 : 0,
						'has_apply_error' => $hard_fail ? 1 : 0,
						'error_message'   => $hard_fail
							/* translators: %s: comma-separated data type labels. */
							? sprintf( __( 'Could not write: %s', 'perxel-ai-translate' ), implode( ', ', $failed_types ) )
							: null,
					)
				);

				if ( ! $hard_fail ) {
					self::maybe_sync_dest_status( $run, $updated );
				}

				return $updated;
			},
			static function () use ( $run, $item ) {
				// Another worker held the write lock past the timeout. Write
				// nothing; the stored preview makes a retry free of model cost.
				Runs::log( $run['id'], $item['id'], self::post_label( $item['source_post_id'], $item['post_type'] ) . ': write lock busy, not written - retry this post' );
				return Runs::update_item(
					$item['id'],
					array(
						'status'        => 'error',
						'error_message' => __( 'Another translation was still writing. Retry this post.', 'perxel-ai-translate' ),
					)
				);
			}
		);
	}

	/*
	---------------------------------------------------------------------
	 * Batched flow
	 * ------------------------------------------------------------------- */

	/**
	 * Picks item ids off the front of $pending to translate together, bounded by
	 * MAX_BATCH_JOBS and the model's completion-token budget.
	 *
	 * @param array $pending Pending items, oldest first.
	 * @param array $run     Run row.
	 * @return int[] Item ids to claim.
	 */
	public static function select_batch_ids( array $pending, array $run ) {
		if ( empty( $pending ) ) {
			return array();
		}

		$free = array();
		$llm  = array();

		foreach ( $pending as $item ) {
			if ( empty( $item['fields'] ) ) {
				$free[] = $item;
			} else {
				$llm[] = $item;
			}
		}

		if ( empty( $llm ) ) {
			return wp_list_pluck( $free, 'id' );
		}

		$system_prompt_chars = mb_strlen( Provider::build_batch_system_prompt( Settings::get( 'prompt' ), $run['source_lang'], $run['dest_lang'] ) );
		$token_budget        = Provider::get_batch_output_budget( $run['max_output'] );

		$selected = array();
		$total    = 0;

		foreach ( $llm as $item ) {
			if ( count( $selected ) >= Provider::MAX_BATCH_JOBS ) {
				break;
			}
			$estimate = Provider::estimate_job_tokens( self::build_payload( $item ), $system_prompt_chars );
			if ( $selected && $token_budget > 0 && ( $total + $estimate['completion_tokens'] ) > $token_budget ) {
				break;
			}
			$selected[] = $item;
			$total     += $estimate['completion_tokens'];
		}

		return array_merge( wp_list_pluck( $free, 'id' ), wp_list_pluck( $selected, 'id' ) );
	}

	/**
	 * Translate + write a claimed group of items. Items needing no LLM call are
	 * resolved directly; the rest go in one batch request; then every
	 * item's write phase runs.
	 *
	 * @param array $run   Run row.
	 * @param array $items Claimed items.
	 * @return array Updated items.
	 */
	public static function process_items( array $run, array $items ) {
		if ( empty( $items ) ) {
			return array();
		}

		$no_text = array();
		$skipped = array();
		$llm     = array();

		foreach ( $items as $item ) {
			$text_types = self::item_text_types( $run, $item );
			if ( empty( $text_types ) ) {
				$no_text[] = $item;
			} elseif ( empty( $item['fields'] ) ) {
				$skipped[] = $item;
			} else {
				$llm[] = $item;
			}
		}

		$to_write = array();

		foreach ( $no_text as $item ) {
			$to_write[] = Runs::update_item(
				$item['id'],
				array(
					'preview'           => array(),
					'prompt_tokens'     => 0,
					'completion_tokens' => 0,
					'cost_usd'          => 0.0,
					'error_message'     => null,
				)
			);
		}

		foreach ( $skipped as $item ) {
			Runs::log( $run['id'], $item['id'], self::post_label( $item['source_post_id'], $item['post_type'] ) . ': nothing to translate, skipping' );
			Runs::update_item(
				$item['id'],
				array(
					'status'        => 'skipped',
					'error_message' => __( 'Nothing to translate.', 'perxel-ai-translate' ),
				)
			);
		}

		if ( $llm ) {
			$translated = self::translate_batch_step( $run, $llm );
			foreach ( $translated as $item ) {
				if ( 'translating' === $item['status'] ) {
					$to_write[] = $item;
				}
			}
		}

		$out = array();
		foreach ( $to_write as $item ) {
			$out[] = self::write_step( $run, $item );
		}

		// Skipped items still need reporting back to the browser.
		foreach ( $skipped as $item ) {
			$fresh = Runs::item( $item['id'] );
			if ( $fresh ) {
				$out[] = $fresh;
			}
		}

		return $out;
	}

	/**
	 * Translate a claimed group. Items an earlier request already translated are
	 * kept as-is (their stored preview stands); the rest go to the model. A
	 * whole-group failure is split once and retried in halves so one bad post -
	 * or an over-large group - does not sink the batch.
	 *
	 * @param array $run   Run row.
	 * @param array $items Items with non-empty fields.
	 * @return array Updated items (status 'translating' on success, 'error' on failure).
	 */
	protected static function translate_batch_step( array $run, array $items ) {
		$fresh   = array();
		$already = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['preview'] ) ) {
				$already[] = $item;
			} else {
				$fresh[] = $item;
			}
		}

		if ( $already ) {
			Runs::log( $run['id'], 0, sprintf( 'Already translated by an earlier request (#%s); writing the stored result', implode( ', #', wp_list_pluck( $already, 'id' ) ) ) );
		}

		if ( empty( $fresh ) ) {
			return $already;
		}

		$changes = self::run_batch_call( $run, $fresh );
		$errored = array_filter(
			$changes,
			static function ( $c ) {
				return isset( $c['status'] ) && 'error' === $c['status'];
			}
		);

		// Every item errored with no partial results back: a request-level
		// failure, not a per-post one. Split once and retry each half.
		if ( count( $errored ) === count( $fresh ) && count( $fresh ) > 1 ) {
			$halves  = array_chunk( $fresh, (int) ceil( count( $fresh ) / 2 ) );
			$changes = array();
			foreach ( $halves as $half ) {
				Runs::log( $run['id'], 0, sprintf( 'Retrying a smaller group of %d (#%s) after a batch failure', count( $half ), implode( ', #', wp_list_pluck( $half, 'id' ) ) ) );
				$changes += self::run_batch_call( $run, $half );
			}
		}

		return array_merge( Runs::update_items( $changes ), $already );
	}

	/**
	 * One batch call for $items, returning a raw changes map
	 * (item id => update array); the caller persists. On a request-level failure
	 * every item in the group gets a 'error' change with the same message.
	 *
	 * @param array $run   Run row.
	 * @param array $items Items with non-empty fields and no stored preview.
	 * @return array<int,array> item id => changes.
	 */
	protected static function run_batch_call( array $run, array $items ) {
		$ids = wp_list_pluck( $items, 'id' );

		$payload      = array();
		$job_payloads = array();
		$field_count  = 0;
		foreach ( $items as $item ) {
			$job_payloads[ $item['id'] ]     = self::build_payload( $item );
			$payload[ (string) $item['id'] ] = $job_payloads[ $item['id'] ];
			$field_count                    += count( $job_payloads[ $item['id'] ] );
		}

		$type_names = implode( ', ', array_map( array( __CLASS__, 'type_label' ), self::llm_types( self::resolve_types( $run ) ) ) );
		Runs::log(
			$run['id'],
			0,
			sprintf(
				'Batch of %d posts (#%s): %s - %d text fields, %s to %s',
				count( $items ),
				implode( ', #', $ids ),
				$type_names,
				$field_count,
				$run['source_lang'],
				$run['dest_lang']
			)
		);

		$result = Provider::translate_batch(
			$payload,
			$run['source_lang'],
			$run['dest_lang'],
			$run['model'],
			static function ( $message ) use ( $run ) {
				Runs::log( $run['id'], 0, $message );
			}
		);

		if ( is_wp_error( $result ) ) {
			Runs::log( $run['id'], 0, 'batch model error: ' . $result->get_error_message() );
			$changes = array();
			foreach ( $ids as $id ) {
				$changes[ $id ] = array(
					'status'        => 'error',
					'error_message' => $result->get_error_message(),
				);
			}
			return $changes;
		}

		$results = $result['results'];
		$usage   = $result['usage'];

		// The provider returns one aggregate usage for the batch - split it across
		// items proportional to each item's estimated size so the run total
		// stays exact.
		$system_prompt_chars = mb_strlen( Provider::build_batch_system_prompt( Settings::get( 'prompt' ), $run['source_lang'], $run['dest_lang'] ) );

		$weights = array();
		$sum     = 0;
		foreach ( $items as $item ) {
			$estimate               = Provider::estimate_job_tokens( $job_payloads[ $item['id'] ], $system_prompt_chars );
			$weights[ $item['id'] ] = max( 1, $estimate['completion_tokens'] );
			$sum                   += $weights[ $item['id'] ];
		}

		$changes = array();
		$entries = array();

		foreach ( $items as $item ) {
			$id    = $item['id'];
			$label = self::post_label( $item['source_post_id'], $item['post_type'] );
			$key   = (string) $id;

			if ( ! array_key_exists( $key, $results ) || ! is_array( $results[ $key ] ) ) {
				Runs::log( $run['id'], $id, $label . ': missing from the batch response' );
				$changes[ $id ] = array(
					'status'        => 'error',
					'error_message' => __( 'Missing from the model\'s batch response.', 'perxel-ai-translate' ),
				);
				continue;
			}

			$translations = self::collapse_blocks( $run, $item, $results[ $key ] );
			$translations = self::guard_placeholders( $run, $item, $translations );
			self::warn_missing_keys( $run, $item, $translations );

			$share     = $sum > 0 ? $weights[ $id ] / $sum : 0;
			$job_usage = array(
				'prompt_tokens'     => (int) round( $usage['prompt_tokens'] * $share ),
				'completion_tokens' => (int) round( $usage['completion_tokens'] * $share ),
			);
			$cost      = Provider::estimate_cost( $job_usage['prompt_tokens'], $job_usage['completion_tokens'], $run['input_rate'], $run['output_rate'] );

			Runs::log( $run['id'], $id, sprintf( '%s: translated - batch share %s', $label, self::cost_label( $cost ) ) );

			$entries[ $id ] = array(
				'item'         => $item,
				'translations' => $translations,
			);

			$changes[ $id ] = array(
				'error_message'     => null,
				'preview'           => $translations,
				'prompt_tokens'     => $job_usage['prompt_tokens'],
				'completion_tokens' => $job_usage['completion_tokens'],
				'cost_usd'          => $cost,
			);
		}

		// Titles the model returned unchanged: one extra request for all of them.
		foreach ( self::retry_unchanged( $run, $entries ) as $id => $retry ) {
			$changes[ $id ]['preview']            = $retry['translations'];
			$changes[ $id ]['prompt_tokens']     += $retry['prompt_tokens'];
			$changes[ $id ]['completion_tokens'] += $retry['completion_tokens'];
			$changes[ $id ]['cost_usd']          += Provider::estimate_cost( $retry['prompt_tokens'], $retry['completion_tokens'], $run['input_rate'], $run['output_rate'] );
		}

		return $changes;
	}

	/*
	---------------------------------------------------------------------
	 * Per-type write dispatch (unchanged logic from the two-phase engine)
	 * ------------------------------------------------------------------- */

	/**
	 * @param string $type         Data type.
	 * @param array  $run          Run row.
	 * @param array  $item         Item.
	 * @param int    $dest_post_id Destination post id.
	 * @param array  $translations Preview map.
	 * @param bool   $strict       Custom mode.
	 * @return array{success:bool, message:?string}
	 */
	protected static function apply_type( $type, array $run, array $item, $dest_post_id, array $translations, $strict ) {
		$fields = (array) $item['fields'];

		switch ( $type ) {
			case 'title':
				$result = self::apply_text_field_group( self::field_defs_for_type( $fields, 'title' ), $dest_post_id, $translations, $strict );
				if ( $result['success'] && isset( $translations['post_title'] ) && '' !== $translations['post_title'] ) {
					// The slug follows the translated title, for every post type.
					$slug_note = PostSync::apply_slug( $dest_post_id, $translations['post_title'] );
					if ( $slug_note ) {
						$result['message'] = trim( (string) $result['message'] . ' ' . $slug_note );
					}
				}
				return $result;

			case 'content':
				return self::apply_text_field_group( self::field_defs_for_type( $fields, 'content' ), $dest_post_id, $translations, $strict );

			case 'rankmath':
				return self::apply_text_field_group( self::field_defs_for_type( $fields, 'rankmath' ), $dest_post_id, $translations, $strict );

			case 'yoast':
				return self::apply_yoast( $fields, $run['dest_lang'], $dest_post_id, $translations, $strict );

			case 'acf':
				$text_result       = self::apply_text_field_group( self::field_defs_for_type( $fields, 'acf' ), $dest_post_id, $translations, $strict );
				$structural_result = PostSync::sync_acf( $item['source_post_id'], $dest_post_id, $strict );
				return self::combine_results( array( $text_result, $structural_result ) );

			case 'taxonomy':
				return PostSync::sync_taxonomies( $item['source_post_id'], $dest_post_id, $item['post_type'], $run['dest_lang'], $strict );

			case 'thumbnail':
				return PostSync::sync_thumbnail( $item['source_post_id'], $dest_post_id, $run['dest_lang'], $strict );
		}

		return array(
			'success' => true,
			'message' => null,
		);
	}

	protected static function field_defs_for_type( array $fields, $type ) {
		switch ( $type ) {
			case 'title':
				return array_values(
					array_filter(
						$fields,
						static function ( $field ) {
							return 'core' === $field['source'] && 'post_title' === $field['key'];
						}
					)
				);
			case 'content':
				return array_values(
					array_filter(
						$fields,
						static function ( $field ) {
							return 'core' === $field['source'] && in_array( $field['key'], array( 'post_excerpt', 'post_content' ), true );
						}
					)
				);
			case 'acf':
				return array_values(
					array_filter(
						$fields,
						static function ( $field ) {
							return in_array( $field['source'], array( 'acf', 'acf_nested' ), true );
						}
					)
				);
			case 'rankmath':
				return array_values(
					array_filter(
						$fields,
						static function ( $field ) {
							return 'rankmath' === $field['source'];
						}
					)
				);
			case 'yoast':
				return array_values(
					array_filter(
						$fields,
						static function ( $field ) {
							return in_array( $field['source'], array( 'yoast', 'yoast_term' ), true );
						}
					)
				);
		}
		return array();
	}

	/**
	 * 'yoast' data type: the post's own Yoast meta goes through the generic text
	 * writer; each term's Yoast meta is written to that term's translation in
	 * the destination language (terms with no translation are left alone).
	 *
	 * @param array  $fields       Item fields.
	 * @param string $dest_lang    Destination language.
	 * @param int    $dest_post_id Destination post id.
	 * @param array  $translations Preview map.
	 * @param bool   $strict       Custom mode.
	 * @return array{success:bool, message:?string}
	 */
	protected static function apply_yoast( array $fields, $dest_lang, $dest_post_id, array $translations, $strict ) {
		$defs  = self::field_defs_for_type( $fields, 'yoast' );
		$post  = array_values(
			array_filter(
				$defs,
				static function ( $field ) {
					return 'yoast' === $field['source'];
				}
			)
		);
		$terms = array_values(
			array_filter(
				$defs,
				static function ( $field ) {
					return 'yoast_term' === $field['source'];
				}
			)
		);

		$result = self::apply_text_field_group( $post, $dest_post_id, $translations, $strict );

		$skipped = array();
		foreach ( $terms as $field ) {
			if ( empty( $translations[ $field['key'] ] ) ) {
				continue;
			}
			$dest_term = Wpml::get_object_id( $field['term_id'], $field['taxonomy'], $dest_lang, false );
			if ( ! $dest_term || (int) $dest_term === (int) $field['term_id'] ) {
				$skipped[ $field['term_id'] ] = true;
				continue;
			}
			Fields::set_yoast_term_meta( $dest_term, $field['taxonomy'], $field['term_meta'], $translations[ $field['key'] ] );
		}

		// Yoast builds its front-end data from an indexable that is refreshed when
		// the post is saved; the meta above was written after the post's own save.
		if ( $post && defined( 'WPSEO_VERSION' ) ) {
			wp_update_post( array( 'ID' => $dest_post_id ) );
		}

		if ( $skipped ) {
			$note = sprintf( 'No %s translation for term(s) %s - their Yoast meta was not written.', $dest_lang, implode( ', ', array_keys( $skipped ) ) );
			return array(
				'success' => $result['success'],
				'message' => trim( (string) $result['message'] . ' ' . $note ),
			);
		}

		return $result;
	}

	/**
	 * @param array $field_defs   Field defs for one type.
	 * @param int   $dest_post_id Destination post id.
	 * @param array $translations Preview map.
	 * @param bool  $strict       Custom mode.
	 * @return array{success:bool, message:?string}
	 */
	protected static function apply_text_field_group( array $field_defs, $dest_post_id, array $translations, $strict ) {
		if ( empty( $field_defs ) ) {
			return array(
				'success' => true,
				'message' => null,
			);
		}

		$missing = array();
		foreach ( $field_defs as $field ) {
			if ( ! array_key_exists( $field['key'], $translations ) || '' === $translations[ $field['key'] ] ) {
				$missing[] = $field['key'];
			}
		}

		if ( $missing && $strict ) {
			return array(
				'success' => false,
				/* translators: %s: comma-separated field keys. */
				'message' => sprintf( __( 'Missing translation for: %s - nothing in this group was written.', 'perxel-ai-translate' ), implode( ', ', $missing ) ),
			);
		}

		foreach ( $field_defs as $field ) {
			if ( array_key_exists( $field['key'], $translations ) && '' !== $translations[ $field['key'] ] ) {
				Fields::set_value( $dest_post_id, $field, $translations[ $field['key'] ] );
			}
		}

		return array(
			'success' => true,
			/* translators: %s: comma-separated field keys. */
			'message' => $missing ? sprintf( __( 'Missing translation for: %s.', 'perxel-ai-translate' ), implode( ', ', $missing ) ) : null,
		);
	}

	protected static function combine_results( array $results ) {
		$failed   = array_filter(
			$results,
			static function ( $r ) {
				return ! $r['success'];
			}
		);
		$messages = array_filter(
			array_map(
				static function ( $r ) {
					return $r['message'];
				},
				$results
			)
		);

		return array(
			'success' => empty( $failed ),
			'message' => $messages ? implode( ' ', $messages ) : null,
		);
	}

	/**
	 * Sync the destination post's status to the source's, once every item in
	 * this run targeting the same destination has finished cleanly.
	 *
	 * @param array $run  Run row.
	 * @param array $item Just-written item.
	 */
	protected static function maybe_sync_dest_status( array $run, array $item ) {
		$dest_post_id = (int) $item['dest_post_id'];
		if ( ! $dest_post_id ) {
			return;
		}

		foreach ( Runs::items( $run['id'] ) as $sibling ) {
			if ( Terms::is_item( $sibling ) || (int) $sibling['dest_post_id'] !== $dest_post_id ) {
				continue;
			}
			if ( in_array( $sibling['status'], array( 'pending', 'translating' ), true ) ) {
				return;
			}
			if ( 'error' === $sibling['status'] ) {
				Runs::log( $run['id'], $item['id'], self::post_label( $item['source_post_id'], $item['post_type'] ) . ': another item for post #' . $dest_post_id . ' errored - leaving its status untouched for review' );
				return;
			}
		}

		$source_status = get_post_status( $item['source_post_id'] );
		$dest_status   = get_post_status( $dest_post_id );

		if ( ! $source_status || $source_status === $dest_status ) {
			return;
		}

		wp_update_post(
			array(
				'ID'          => $dest_post_id,
				'post_status' => $source_status,
			)
		);
		Runs::log( $run['id'], $item['id'], sprintf( '%s: matched destination post #%d status to source (%s)', self::post_label( $item['source_post_id'], $item['post_type'] ), $dest_post_id, $source_status ) );
	}
}

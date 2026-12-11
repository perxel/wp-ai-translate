<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-CLI front end: the same Confirm::create_run() / Translator path the Run
 * screen uses (every run lands in History), driven from a shell. Registered by
 * Plugin::boot() only when WP_CLI is defined.
 */
class Cli {

	// Statuses a post can be in and still be a translation source.
	const SOURCE_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Translate posts into one language.
	 *
	 * Posts that already have a translation in the target language are skipped,
	 * so running the same command again resumes where it stopped. A run that was
	 * cut short (--max-cost, a crash, Ctrl-C) can be continued with --run.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<code>]
	 * : Target WPML language code, e.g. en. Required unless --run is given.
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Default: every translatable post type.
	 *
	 * [--ids=<ids>]
	 * : Comma-separated post IDs to translate (any translatable type; combine with --post_type to filter).
	 *
	 * [--max-cost=<usd>]
	 * : Spend ceiling in USD. The posts are taken in order until the estimate reaches it, and the run stops once the real cost does.
	 *
	 * [--dry-run]
	 * : Print the estimate per post and the total, then exit. Calls no model.
	 *
	 * [--batch=<n>]
	 * : Posts per model request (1 = one at a time, up to 20). Default: the Batched setting.
	 *
	 * [--force]
	 * : Translate posts that already have a translation too (overwrites it).
	 *
	 * [--newest-first]
	 * : Take posts newest first instead of oldest first.
	 *
	 * [--run=<id>]
	 * : Continue an existing run (its pending, interrupted and, with --retry-errors, failed posts) instead of creating one.
	 *
	 * [--retry-errors]
	 * : With --run: put the run's failed posts back in the queue.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perxel-ai-translate run --lang=en --post_type=page,post --dry-run
	 *     wp perxel-ai-translate run --lang=en --post_type=page --max-cost=3 --batch=5
	 *     wp perxel-ai-translate run --lang=en --ids=12,45
	 *     wp perxel-ai-translate run --run=7
	 *
	 * @param array $args       Positional args (none).
	 * @param array $assoc_args Flags.
	 */
	public function run( $args, $assoc_args ) {
		unset( $args );
		self::prepare();

		$dry_run   = isset( $assoc_args['dry-run'] );
		$max_cost  = isset( $assoc_args['max-cost'] ) ? (float) $assoc_args['max-cost'] : null;
		$batch     = isset( $assoc_args['batch'] ) ? max( 1, min( Provider::MAX_BATCH_JOBS, (int) $assoc_args['batch'] ) ) : null;
		$spent_cap = $max_cost;

		if ( ! $dry_run && ! Settings::has_api_key() ) {
			\WP_CLI::error( 'No API key set for ' . Provider::choices()[ Settings::provider() ] . '. Run: wp perxel-ai-translate config --help' );
		}

		// Continue an existing run.
		if ( isset( $assoc_args['run'] ) ) {
			$run_id = absint( $assoc_args['run'] );
			$run    = $run_id ? Runs::get( $run_id ) : null;
			if ( ! $run ) {
				\WP_CLI::error( sprintf( 'Run #%d not found.', $run_id ) );
			}
			if ( isset( $assoc_args['retry-errors'] ) ) {
				foreach ( Runs::items( $run_id ) as $item ) {
					if ( 'error' === $item['status'] ) {
						Runs::update_item(
							$item['id'],
							array(
								'status'          => 'pending',
								'error_message'   => null,
								'has_warning'     => 0,
								'has_apply_error' => 0,
							)
						);
					}
				}
			}
			Runs::reclaim_stale( $run_id, 0 );
			$this->process( $run_id, $batch, $spent_cap );
			return;
		}

		$dest      = isset( $assoc_args['lang'] ) ? sanitize_text_field( $assoc_args['lang'] ) : '';
		$source    = (string) Wpml::get_default_language();
		$languages = Wpml::get_active_languages();
		if ( '' === $dest || ! isset( $languages[ $dest ] ) || $dest === $source ) {
			\WP_CLI::error( sprintf( '--lang must be an active WPML language other than the default (%s). Active: %s.', $source, implode( ', ', array_keys( $languages ) ) ) );
		}

		$translatable = PostTypes::get_translatable_post_types();
		$types        = isset( $assoc_args['post_type'] ) ? array_filter( array_map( 'trim', explode( ',', $assoc_args['post_type'] ) ) ) : $translatable;
		$bad          = array_diff( $types, $translatable );
		if ( $bad ) {
			\WP_CLI::error( sprintf( 'Not a translatable post type: %s. Translatable: %s.', implode( ', ', $bad ), implode( ', ', $translatable ) ) );
		}

		$ids_by_type = $this->select_ids( $types, $assoc_args, $source, $dest );
		if ( ! array_filter( $ids_by_type ) ) {
			\WP_CLI::success( 'Nothing to translate (everything selected already has a ' . $dest . ' translation; use --force to redo).' );
			return;
		}

		$config = array(
			'source_lang'  => $source,
			'dest_lang'    => $dest,
			'data_mode'    => 'full',
			'custom_types' => array(),
			'batched'      => null === $batch ? Settings::batched() : $batch > 1,
			'origin'       => 'cli',
		);

		$model = Settings::model();
		\WP_CLI::log( sprintf( '%s, model %s ($%s in / $%s out per 1M tokens), %s -> %s', Provider::choices()[ Settings::provider() ], $model['id'], $model['input'], $model['output'], $source, $dest ) );

		// Estimate, and trim to the budget.
		$total_cost = 0.0;
		$total_tok  = 0;
		$table      = array();
		$budget_hit = false;
		foreach ( $ids_by_type as $type => $ids ) {
			if ( ! $ids ) {
				continue;
			}
			$plan = Confirm::build_plan( $ids, $type, $config );
			$keep = array();
			foreach ( $plan['rows'] as $row ) {
				$counts = 'translate' === $row['state'] || 'structural' === $row['state'];
				if ( $counts && null !== $max_cost && $total_cost + $row['cost_usd'] > $max_cost ) {
					$budget_hit = true;
					continue;
				}
				if ( $counts ) {
					$total_cost += $row['cost_usd'];
					$total_tok  += $row['tokens'];
					$keep[]      = $row['id'];
				}
				$table[] = array(
					'type'     => $type,
					'id'       => $row['id'],
					'title'    => mb_substr( (string) $row['title'], 0, 50 ),
					'plan'     => $row['state'],
					'tokens'   => $row['tokens'],
					'est_cost' => sprintf( '$%.4f', $row['cost_usd'] ),
				);
			}
			$ids_by_type[ $type ] = $keep;
		}

		if ( $dry_run ) {
			\WP_CLI\Utils\format_items( 'table', $table, array( 'type', 'id', 'title', 'plan', 'tokens', 'est_cost' ) );
		}
		\WP_CLI::log( sprintf( 'Estimate: %s posts, ~%s tokens, ~$%.4f%s', number_format( count( array_merge( ...array_values( $ids_by_type ) ) ) ), number_format( $total_tok ), $total_cost, $budget_hit ? ' (trimmed to --max-cost; the rest stays untranslated)' : '' ) );

		$term_note = '';
		foreach ( $ids_by_type as $type => $ids ) {
			$term_items = $ids ? Terms::items_for_posts( $ids, $type, $source, $dest ) : array();
			if ( $term_items ) {
				$term_est   = Terms::estimate( $term_items, $source, $dest );
				$term_note .= sprintf( ' + %d %s term(s), ~$%.4f', count( $term_items ), $type, $term_est['cost_usd'] );
			}
		}
		if ( '' !== $term_note ) {
			\WP_CLI::log( 'Terms of those posts (new ones are translated with them):' . $term_note );
		}

		if ( $dry_run ) {
			return;
		}

		foreach ( $ids_by_type as $type => $ids ) {
			if ( ! $ids ) {
				continue;
			}
			$run_id = Confirm::create_run( $ids, $type, $config );
			if ( is_wp_error( $run_id ) ) {
				\WP_CLI::warning( $type . ': ' . $run_id->get_error_message() );
				continue;
			}
			\WP_CLI::log( sprintf( 'Run #%d: %d %s', $run_id, count( $ids ), $type ) );
			$spent = $this->process( $run_id, $batch, $spent_cap );
			if ( null !== $spent_cap ) {
				$spent_cap = max( 0.0, $spent_cap - $spent );
				if ( $spent_cap <= 0 ) {
					\WP_CLI::warning( 'Reached --max-cost; stopped.' );
					break;
				}
			}
		}
	}

	/**
	 * Run one chunk of a background run (started by an AI client) now.
	 *
	 * The same work a WP-Cron tick does. For hosts with a system cron, or to
	 * push a run along by hand. Prints what each tick did: done, more,
	 * yielded (a browser is driving it), locked (another tick is), capped
	 * (stopped at its cost limit) or paused.
	 *
	 * ## OPTIONS
	 *
	 * [--run=<id>]
	 * : One run. Default: every unfinished background run.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perxel-ai-translate tick
	 *     wp perxel-ai-translate tick --run=12
	 *
	 * @param array $args       Positional args (none).
	 * @param array $assoc_args Flags.
	 */
	public function tick( $args, $assoc_args ) {
		unset( $args );
		$ids = isset( $assoc_args['run'] ) ? array( absint( $assoc_args['run'] ) ) : Runs::unfinished_ids( 'ai' );
		if ( ! $ids ) {
			\WP_CLI::log( 'No unfinished background run.' );
			return;
		}
		foreach ( $ids as $run_id ) {
			$result = Background::tick( $run_id );
			$c      = Runs::counts( $run_id );
			\WP_CLI::log( sprintf( 'Run #%d: %s (%d done, %d pending, $%.4f)', $run_id, $result, $c['done'], $c['pending'] + $c['translating'], $c['cost_usd'] ) );
		}
	}

	/**
	 * Translate taxonomy terms (name, slug, description, Yoast term meta).
	 *
	 * Each new term is created in the target language and joined to the source
	 * term's WPML translation group. Terms that already have a translation are
	 * left alone. `run` does this for the terms of the posts it translates;
	 * this command does it for whole taxonomies, used or not.
	 *
	 * ## OPTIONS
	 *
	 * --lang=<code>
	 * : Target language (an active WPML language other than the default).
	 *
	 * [--taxonomy=<names>]
	 * : Comma-separated taxonomies. Default: every WPML-translated taxonomy.
	 *
	 * [--dry-run]
	 * : List the terms and the estimated cost, change nothing.
	 *
	 * [--batch=<n>]
	 * : Terms per model request (1 = one at a time). Default: the Settings choice.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perxel-ai-translate terms --lang=en --dry-run
	 *     wp perxel-ai-translate terms --lang=en --taxonomy=category,project_type
	 *
	 * @param array $args       Positional args (none).
	 * @param array $assoc_args Flags.
	 */
	public function terms( $args, $assoc_args ) {
		unset( $args );
		self::prepare();

		$dest      = isset( $assoc_args['lang'] ) ? sanitize_text_field( $assoc_args['lang'] ) : '';
		$source    = (string) Wpml::get_default_language();
		$languages = Wpml::get_active_languages();
		if ( '' === $dest || ! isset( $languages[ $dest ] ) || $dest === $source ) {
			\WP_CLI::error( sprintf( '--lang must be an active WPML language other than the default (%s). Active: %s.', $source, implode( ', ', array_keys( $languages ) ) ) );
		}

		$translated = Terms::taxonomies();
		$taxonomies = isset( $assoc_args['taxonomy'] ) ? array_filter( array_map( 'trim', explode( ',', $assoc_args['taxonomy'] ) ) ) : $translated;
		$bad        = array_diff( $taxonomies, $translated );
		if ( $bad ) {
			\WP_CLI::error( sprintf( 'Not a WPML-translated taxonomy: %s. Translated: %s.', implode( ', ', $bad ), implode( ', ', $translated ) ) );
		}

		$items = Terms::items_for_taxonomies( $taxonomies, $source, $dest );
		if ( ! $items ) {
			\WP_CLI::success( 'Nothing to translate: every term already has a ' . $dest . ' translation.' );
			return;
		}

		$estimate = Terms::estimate( $items, $source, $dest );
		if ( isset( $assoc_args['dry-run'] ) ) {
			$table = array();
			foreach ( $items as $item ) {
				$table[] = array(
					'taxonomy' => Terms::taxonomy_of( $item['post_type'] ),
					'id'       => $item['source_post_id'],
					'name'     => mb_substr( (string) $item['before']['name'], 0, 50 ),
				);
			}
			\WP_CLI\Utils\format_items( 'table', $table, array( 'taxonomy', 'id', 'name' ) );
		}
		\WP_CLI::log( sprintf( 'Estimate: %d terms, ~%s tokens, ~$%.4f', count( $items ), number_format( $estimate['tokens'] ), $estimate['cost_usd'] ) );
		if ( isset( $assoc_args['dry-run'] ) ) {
			return;
		}

		$batch  = isset( $assoc_args['batch'] ) ? max( 1, (int) $assoc_args['batch'] ) : null;
		$run_id = Terms::create_run(
			$items,
			array(
				'source_lang' => $source,
				'dest_lang'   => $dest,
				'batched'     => null === $batch ? Settings::batched() : $batch > 1,
			)
		);
		if ( is_wp_error( $run_id ) ) {
			\WP_CLI::error( $run_id->get_error_message() );
		}
		\WP_CLI::log( sprintf( 'Run #%d: %d terms', $run_id, count( $items ) ) );
		$this->process( $run_id, $batch, null );
	}

	/**
	 * Point internal links in translated content at the translated pages.
	 *
	 * Replaces the URLs of the site's own source-language posts and terms in the
	 * target language's content (post content and excerpt, block JSON included)
	 * with the target-language permalinks. A run does this for its own posts
	 * when it ends; use this for content translated earlier, or after more
	 * pages were translated. No model calls, no cost.
	 *
	 * ## OPTIONS
	 *
	 * --lang=<code>
	 * : Target language.
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Default: every translatable type.
	 *
	 * [--dry-run]
	 * : List the posts that would change, change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perxel-ai-translate links --lang=en --dry-run
	 *     wp perxel-ai-translate links --lang=en --post_type=page,project
	 *
	 * @param array $args       Positional args (none).
	 * @param array $assoc_args Flags.
	 */
	public function links( $args, $assoc_args ) {
		unset( $args );
		self::prepare();

		$dest      = isset( $assoc_args['lang'] ) ? sanitize_text_field( $assoc_args['lang'] ) : '';
		$source    = (string) Wpml::get_default_language();
		$languages = Wpml::get_active_languages();
		if ( '' === $dest || ! isset( $languages[ $dest ] ) || $dest === $source ) {
			\WP_CLI::error( sprintf( '--lang must be an active WPML language other than the default (%s). Active: %s.', $source, implode( ', ', array_keys( $languages ) ) ) );
		}

		$translatable = PostTypes::get_translatable_post_types();
		$types        = isset( $assoc_args['post_type'] ) ? array_filter( array_map( 'trim', explode( ',', $assoc_args['post_type'] ) ) ) : $translatable;
		$bad          = array_diff( $types, $translatable );
		if ( $bad ) {
			\WP_CLI::error( sprintf( 'Not a translatable post type: %s. Translatable: %s.', implode( ', ', $bad ), implode( ', ', $translatable ) ) );
		}

		$ids = array();
		foreach ( $types as $type ) {
			$found = get_posts(
				array(
					'post_type'   => $type,
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			);
			foreach ( $found as $id ) {
				if ( Wpml::get_post_language( $id ) === $dest ) {
					$ids[] = $id;
				}
			}
		}

		$dry_run = isset( $assoc_args['dry-run'] );
		$changed = Links::localize_posts( $ids, $source, $dest, $dry_run );
		if ( $changed ) {
			\WP_CLI\Utils\format_items( 'table', $changed, array( 'id', 'post_type', 'title', 'links' ) );
		}
		\WP_CLI::success( sprintf( '%d link(s) in %d of %d %s post(s)%s.', array_sum( wp_list_pluck( $changed, 'links' ) ), count( $changed ), count( $ids ), $dest, $dry_run ? ' would change' : ' changed' ) );
	}

	/**
	 * List the latest runs with their cost.
	 *
	 * ## OPTIONS
	 *
	 * [--number=<n>]
	 * : How many runs. Default 10.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perxel-ai-translate runs
	 *     wp perxel-ai-translate runs --number=3 --format=json
	 *
	 * @param array $args       Positional args (none).
	 * @param array $assoc_args Flags.
	 */
	public function runs( $args, $assoc_args ) {
		unset( $args );
		$number = isset( $assoc_args['number'] ) ? max( 1, (int) $assoc_args['number'] ) : 10;
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';

		$rows = array();
		foreach ( Runs::list_runs( $number ) as $run ) {
			$c      = Runs::counts( $run['id'] );
			$rows[] = array(
				'id'      => $run['id'],
				'created' => $run['created_at'],
				'model'   => $run['model'],
				'langs'   => $run['source_lang'] . '>' . $run['dest_lang'],
				'status'  => $run['status'],
				'posts'   => $c['total'],
				'done'    => $c['done'],
				'pending' => $c['pending'] + $c['translating'],
				'errors'  => $c['error'],
				'tokens'  => $c['prompt_tokens'] + $c['completion_tokens'],
				'cost'    => sprintf( '$%.4f', $c['cost_usd'] ),
			);
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'created', 'model', 'langs', 'status', 'posts', 'done', 'pending', 'errors', 'tokens', 'cost' ) );
	}

	/**
	 * Show or set the plugin's settings without the admin screen.
	 *
	 * With no flags it shows the settings (keys masked). The settings live in
	 * one option, `pxat_settings` (an array), which `wp option` / `wp eval` can
	 * also set directly:
	 *
	 *     provider                     "openrouter" (default) or "anthropic"
	 *     anthropic_api_key            Anthropic key (OpenRouter's is api_key)
	 *     anthropic_model_id           e.g. claude-sonnet-5-5 (OpenRouter's is model_id)
	 *     anthropic_model_input/output USD per 1M tokens; 0 = use the built-in price table
	 *     prompt                       the glossary and translation notes, one text, appended to every request
	 *     batched                      true / false
	 *
	 * ## OPTIONS
	 *
	 * [--provider=<provider>]
	 * : openrouter or anthropic.
	 *
	 * [--model=<id>]
	 * : Model id for the (new) provider.
	 *
	 * [--key-stdin]
	 * : Read the API key for the (new) provider from standard input, so it never shows in the process list or shell history.
	 *
	 * [--notes=<text>]
	 * : Glossary and translation notes (replaces the current text).
	 *
	 * [--notes-file=<path>]
	 * : Same, read from a file.
	 *
	 * [--batched=<0|1>]
	 * : Several posts per model request.
	 *
	 * [--input-price=<usd>]
	 * : USD per 1M input tokens (Anthropic; 0 = built-in table).
	 *
	 * [--output-price=<usd>]
	 * : USD per 1M output tokens (Anthropic; 0 = built-in table).
	 *
	 * [--test]
	 * : Check the key and the model with the provider (free calls) and store the result.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perxel-ai-translate config
	 *     printf '%s' "$KEY" | wp perxel-ai-translate config --provider=anthropic --key-stdin --model=claude-sonnet-5-5 --batched=1 --test
	 *     wp perxel-ai-translate config --notes-file=glossary.txt
	 *
	 * @param array $args       Positional args (none).
	 * @param array $assoc_args Flags.
	 */
	public function config( $args, $assoc_args ) {
		unset( $args );
		$changed = false;

		if ( isset( $assoc_args['provider'] ) ) {
			if ( ! isset( Provider::choices()[ $assoc_args['provider'] ] ) ) {
				\WP_CLI::error( 'Provider must be one of: ' . implode( ', ', array_keys( Provider::choices() ) ) );
			}
			Settings::update( array( 'provider' => $assoc_args['provider'] ) );
			$changed = true;
		}

		// From here on the logical names write to the provider just chosen.
		if ( isset( $assoc_args['key-stdin'] ) ) {
			$key = trim( (string) stream_get_contents( STDIN ) );
			if ( '' === $key ) {
				\WP_CLI::error( 'No key on standard input.' );
			}
			Settings::update(
				array(
					'api_key'          => $key,
					'api_key_verified' => false,
				)
			);
			$changed = true;
		}

		if ( isset( $assoc_args['model'] ) ) {
			Settings::update(
				array(
					'model_id'       => sanitize_text_field( $assoc_args['model'] ),
					'model_verified' => false,
					'model_label'    => '',
				)
			);
			$changed = true;
		}

		if ( isset( $assoc_args['input-price'] ) || isset( $assoc_args['output-price'] ) ) {
			$prices = array();
			if ( isset( $assoc_args['input-price'] ) ) {
				$prices['model_input'] = max( 0.0, (float) $assoc_args['input-price'] );
			}
			if ( isset( $assoc_args['output-price'] ) ) {
				$prices['model_output'] = max( 0.0, (float) $assoc_args['output-price'] );
			}
			Settings::update( $prices );
			$changed = true;
		}

		$notes = null;
		if ( isset( $assoc_args['notes-file'] ) ) {
			if ( ! is_readable( $assoc_args['notes-file'] ) ) {
				\WP_CLI::error( 'Cannot read ' . $assoc_args['notes-file'] );
			}
			$notes = (string) file_get_contents( $assoc_args['notes-file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file path given on the command line.
		} elseif ( isset( $assoc_args['notes'] ) ) {
			$notes = (string) $assoc_args['notes'];
		}
		if ( null !== $notes ) {
			Settings::update( array( 'prompt' => sanitize_textarea_field( $notes ) ) );
			$changed = true;
		}

		if ( isset( $assoc_args['batched'] ) ) {
			Settings::update( array( 'batched' => (bool) (int) $assoc_args['batched'] ) );
			$changed = true;
		}

		if ( isset( $assoc_args['test'] ) ) {
			$this->test();
			$changed = true;
		}

		$s     = Settings::active();
		$model = Settings::model();
		$mask  = static function ( $key ) {
			return '' === $key ? '(not set)' : substr( $key, 0, 7 ) . '...' . substr( $key, -4 );
		};

		\WP_CLI::log( 'provider          ' . Settings::provider() );
		\WP_CLI::log( 'api key           ' . $mask( (string) $s['api_key'] ) . ( $s['api_key_verified'] ? ' (verified)' : ' (not verified)' ) );
		\WP_CLI::log( 'model             ' . $model['id'] . ( Settings::model_verified() ? ' (verified)' : ' (not verified)' ) );
		\WP_CLI::log( sprintf( 'price per 1M      $%s in / $%s out', $model['input'], $model['output'] ) );
		\WP_CLI::log( 'batched           ' . ( Settings::batched() ? 'yes' : 'no' ) );
		\WP_CLI::log( 'notes             ' . ( '' === trim( (string) $s['prompt'] ) ? '(none)' : mb_strlen( $s['prompt'] ) . ' characters' ) );

		if ( $changed ) {
			\WP_CLI::success( 'Settings saved.' );
		}
	}

	/**
	 * Check the stored key and model with the active provider, like the Test
	 * button, and store the result.
	 */
	protected function test() {
		$key = Settings::api_key();
		$res = Provider::test_api_key( $key );
		if ( is_wp_error( $res ) ) {
			Settings::update( array( 'api_key_verified' => false ) );
			\WP_CLI::error( 'Key check failed: ' . $res->get_error_message() );
		}
		Settings::update( array( 'api_key_verified' => true ) );

		$id  = Settings::model()['id'];
		$res = Provider::test_model( $id );
		if ( is_wp_error( $res ) ) {
			Settings::update( array( 'model_verified' => false ) );
			\WP_CLI::error( 'Model check failed: ' . $res->get_error_message() );
		}

		$keep = Provider::ANTHROPIC === Settings::provider() && $res['input'] <= 0;
		Settings::update(
			array(
				'model_id'         => $res['id'],
				'model_verified'   => true,
				'model_label'      => $res['label'],
				'model_input'      => $keep ? Settings::model()['input'] : $res['input'],
				'model_output'     => $keep ? Settings::model()['output'] : $res['output'],
				'model_context'    => $res['context'],
				'model_max_output' => $res['max_output'],
			)
		);
		\WP_CLI::log( 'Key and model OK: ' . $res['label'] );
	}

	/**
	 * Run as an administrator (so posts are written the way an editor's save
	 * would, kses included), no time limit, source language active.
	 */
	protected static function prepare() {
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- guarded; a CLI run has no web timeout, this just lifts a configured one.
			set_time_limit( 0 );
		}

		if ( ! get_current_user_id() ) {
			$admins = get_users(
				array(
					'role'    => 'administrator',
					'number'  => 1,
					'orderby' => 'ID',
				)
			);
			if ( $admins ) {
				wp_set_current_user( $admins[0]->ID );
			}
		}

		Wpml::switch_language( Wpml::get_default_language() );
	}

	/**
	 * Which source posts to translate, per post type, in order.
	 *
	 * @param string[] $types      Post types.
	 * @param array    $assoc_args Flags (ids, force, newest-first).
	 * @param string   $source     Source language.
	 * @param string   $dest       Target language.
	 * @return array<string,int[]> post type => ids
	 */
	protected function select_ids( array $types, array $assoc_args, $source, $dest ) {
		$only_ids = isset( $assoc_args['ids'] ) ? array_filter( array_map( 'absint', explode( ',', $assoc_args['ids'] ) ) ) : array();
		$force    = isset( $assoc_args['force'] );
		$order    = isset( $assoc_args['newest-first'] ) ? 'DESC' : 'ASC';
		$out      = array();
		$skipped  = 0;

		foreach ( $types as $type ) {
			$ids = get_posts(
				array(
					'post_type'   => $type,
					'post_status' => self::SOURCE_STATUSES,
					'numberposts' => -1,
					'fields'      => 'ids',
					'orderby'     => 'ID',
					'order'       => $order,
					'include'     => $only_ids,
				)
			);

			// get_posts() is not language-filtered: keep the source language only.
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $id ) use ( $source ) {
						$lang = Wpml::get_post_language( $id );
						return ! $lang || $lang === $source;
					}
				)
			);

			if ( ! $force ) {
				$before   = count( $ids );
				$ids      = array_values(
					array_filter(
						$ids,
						static function ( $id ) use ( $type, $dest ) {
							$existing = Wpml::get_object_id( $id, $type, $dest, false );
							return ! $existing || (int) $existing === (int) $id;
						}
					)
				);
				$skipped += $before - count( $ids );
			}

			$out[ $type ] = $ids;
		}

		if ( $skipped ) {
			\WP_CLI::log( sprintf( 'Skipping %d post(s) that already have a %s translation.', $skipped, $dest ) );
		}

		return $out;
	}

	/**
	 * Work through a run's pending items like the browser loop does, printing
	 * one line per post.
	 *
	 * @param int        $run_id Run id.
	 * @param int|null   $batch  Posts per request, null = the run's setting.
	 * @param float|null $cap    Stop once this run has cost this much (USD).
	 * @return float Cost of this run so far.
	 */
	protected function process( $run_id, $batch, $cap ) {
		$run    = Runs::get( $run_id );
		$worker = wp_generate_uuid4();
		$total  = Runs::counts( $run_id )['total'];
		$seen   = 0;

		while ( true ) {
			if ( $run['batched'] && ( null === $batch || $batch > 1 ) ) {
				$limit         = null === $batch ? Provider::MAX_BATCH_JOBS : $batch;
				$pending_ids   = Runs::peek_pending_ids( $run_id, Provider::MAX_BATCH_JOBS );
				$pending_items = array_filter( array_map( array( Runs::class, 'item' ), $pending_ids ) );
				$group_ids     = array_slice( Translator::select_batch_ids( $pending_items, $run ), 0, $limit );
				$claimed       = Runs::claim_ids( $run_id, $worker, $group_ids );
			} else {
				$claimed = Runs::claim_ids( $run_id, $worker, Runs::peek_pending_ids( $run_id, 1 ) );
			}

			if ( empty( $claimed ) ) {
				break;
			}

			$t0 = microtime( true );
			if ( $run['batched'] && ( null === $batch || $batch > 1 ) && count( $claimed ) > 0 ) {
				$updated = Translator::process_items( $run, $claimed );
			} else {
				$updated = array( Translator::process_item( $run, $claimed[0] ) );
			}
			Runs::add_active_seconds( $run_id, microtime( true ) - $t0 );

			foreach ( $updated as $item ) {
				++$seen;
				\WP_CLI::log(
					sprintf(
						'[%d/%d] %s #%d %s: %s%s',
						$seen,
						$total,
						$item['post_type'],
						$item['source_post_id'],
						mb_substr( Terms::is_item( $item ) ? Terms::label( $item['source_post_id'], Terms::taxonomy_of( $item['post_type'] ) ) : (string) get_the_title( $item['source_post_id'] ), 0, 40 ),
						$item['status'],
						'error' === $item['status'] ? ' - ' . $item['error_message'] : sprintf( ' ($%.4f)', (float) $item['cost_usd'] )
					)
				);
			}

			if ( null !== $cap && Runs::counts( $run_id )['cost_usd'] >= $cap ) {
				\WP_CLI::warning( sprintf( 'Run #%d reached the cost cap; stopping. Continue with: wp perxel-ai-translate run --run=%d', $run_id, $run_id ) );
				break;
			}
		}

		Runs::maybe_finish( $run_id );
		$c = Runs::counts( $run_id );
		\WP_CLI::log( sprintf( 'Run #%d: %d done, %d failed, %d skipped, %d pending - %s tokens, $%.4f', $run_id, $c['done'], $c['error'], $c['skipped'], $c['pending'] + $c['translating'], number_format( $c['prompt_tokens'] + $c['completion_tokens'] ), $c['cost_usd'] ) );

		return (float) $c['cost_usd'];
	}
}

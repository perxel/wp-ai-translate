<?php

namespace Perxel_Ai_Translate;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * This plugin's tools for Perxel WP MCP (its module API 1): any MCP client,
 * the AI chat and WP-CLI can see which languages a post has, estimate a
 * translation, start one on this plugin's AI key with a money cap (it runs in
 * the background, see Background) and follow it.
 *
 * Loaded only from inside the `pxwm_register_tools` action (Plugin::boot()),
 * so with Perxel WP MCP absent this file is never read. It calls nothing of
 * Perxel WP MCP but the registry it is handed and \Perxel_Wp_Mcp\Api.
 */
class Ai_Tools {

	const MODULE = 'perxel-ai-translate';
	const GROUP  = 'translate';

	const MAX_POSTS      = 50;
	const MAX_LANGUAGES  = 5;
	const MAX_RUNS       = 10;
	const MAX_UNFINISHED = 5;
	const CEILING        = 25.0;

	/**
	 * Whether the Perxel WP MCP that is loaded speaks module API 1.
	 *
	 * @return bool
	 */
	public static function api_ok() {
		if ( ! did_action( 'pxwm_loaded' ) || ! defined( 'PXWM_API_VERSION' ) ) {
			return false;
		}
		/**
		 * The module API version this plugin sees (tests force an unsupported one).
		 *
		 * @param int $version PXWM_API_VERSION.
		 */
		$version = (int) apply_filters( 'pxat_wp_mcp_api_version', (int) constant( 'PXWM_API_VERSION' ) );
		return 1 === $version;
	}

	/**
	 * The notice on the Settings screen when Perxel WP MCP is there but its
	 * module API isn't one this plugin knows.
	 *
	 * @return string '' when there is nothing to say.
	 */
	public static function notice() {
		if ( ! did_action( 'pxwm_loaded' ) || self::api_ok() ) {
			return '';
		}
		return __( 'Perxel WP MCP tools need Perxel WP MCP with module API 1. The translation tools are not offered to AI clients until the two plugins match.', 'perxel-ai-translate' );
	}

	/**
	 * Add the group and the tools.
	 *
	 * @param object $registry Perxel WP MCP's Registry.
	 */
	public static function register( $registry ) {
		if ( ! self::api_ok() || ! is_object( $registry ) || ! method_exists( $registry, 'add' ) ) {
			return;
		}

		$registry->group(
			self::GROUP,
			array(
				'label'  => 'Translation',
				'after'  => 'seo',
				'module' => self::MODULE,
			)
		);

		foreach ( self::definitions() as $name => $def ) {
			$registry->add(
				$name,
				$def + array(
					'group'  => self::GROUP,
					'module' => self::MODULE,
				)
			);
		}
	}

	/**
	 * @return array[] name => definition.
	 */
	public static function definitions() {
		$ids    = array(
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'minItems'    => 1,
			'maxItems'    => self::MAX_POSTS,
			'description' => 'Post IDs (1-50) in the default language, or translations of them (their source is used). Several post types may be mixed.',
		);
		$langs  = array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'minItems'    => 1,
			'maxItems'    => self::MAX_LANGUAGES,
			'description' => 'WPML language codes to translate into (1-5), e.g. ["vi"]. See translation_languages.',
		);
		$types  = array(
			'type'        => 'array',
			'items'       => array(
				'type' => 'string',
				'enum' => Fields::DATA_TYPES,
			),
			'description' => 'What to translate. Default: everything (title, content, ACF, Rank Math, Yoast, taxonomy, featured image), which also creates the translation as a draft when there is none. A subset only updates translations that exist already.',
		);
		$over   = array(
			'type'        => 'boolean',
			'description' => 'Translate posts that already have a translation in that language again (overwrites it). Default false: they are skipped and listed.',
		);
		$run_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		return array(
			'translation_languages'  => array(
				'label'        => 'Translation languages',
				'description'  => 'The site\'s WPML languages (the default one is the source of every translation), the post types WPML translates, and the AI provider and model Perxel AI Translate would use. Administrators also see the AI key\'s remaining credit. Writes nothing, calls no model.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => new \stdClass(),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'languages' ),
				'cap'          => 'edit_posts',
				'default'      => true,
				'readonly'     => true,
				'idempotent'   => true,
			),
			'translation_status'     => array(
				'label'        => 'Translation status',
				'description'  => 'For posts, the state of each language: source, missing, translated or outdated (the source changed after the translation was last written; `basis` says how that was told: pat_run = Perxel AI Translate\'s own history, post_dates = the two posts\' modified dates), with the translation\'s ID, status and edit link. Give `post`, `posts` (up to 50), or `post_type` (+ `limit`, newest first, up to 50). Refuses a post you can\'t edit.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'posts'     => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems' => 1,
							'maxItems' => self::MAX_POSTS,
						),
						'post_type' => array( 'type' => 'string' ),
						'limit'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_POSTS,
						),
					),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'status' ),
				'cap'          => 'edit_posts',
				'permission'   => array( __CLASS__, 'can_edit_given' ),
				'default'      => true,
				'readonly'     => true,
				'idempotent'   => true,
			),
			'estimate_translation'   => array(
				'label'        => 'Estimate a translation',
				'description'  => 'What translate_posts would do and cost, without doing it: per language the posts, tokens and USD, per post translate / structural / skip with the reason, the total, the model and its rates. No model call, nothing stored. Refuses the same input translate_posts refuses (unknown or default language, a post that isn\'t translatable or that you can\'t edit).',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_ids'   => $ids,
						'languages'  => $langs,
						'data_types' => $types,
						'overwrite'  => $over,
					),
					'required'             => array( 'post_ids', 'languages' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'estimate' ),
				'cap'          => 'edit_posts',
				'permission'   => array( __CLASS__, 'can_edit_given' ),
				'default'      => true,
				'readonly'     => true,
				'idempotent'   => true,
			),
			'translate_posts'        => array(
				'label'        => 'Translate posts (spends money)',
				'description'  => 'Start translating posts into languages with Perxel AI Translate. This spends money on the site\'s own AI key: `max_cost` (USD) is required; the call is refused when the estimate is above it or the key has less credit than the estimate. It returns at once with the run IDs: the translation runs in the background (WP-Cron), one run per post type and language. Follow it with get_translation_run. Each run stops itself at its share of max_cost, at most one chunk over (the real cost can exceed the estimate). A new translation is created as a draft. Posts that already have a translation are skipped unless overwrite is true. Refuses: an unknown, default or hidden language, a post type WPML doesn\'t translate, a post already waiting in another run for that language, more than 10 runs at once or more than 5 unfinished background runs. To translate with your own model at no cost to the site, use Perxel WP MCP\'s create_translation / get_texts / set_texts when they are listed.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_ids'   => $ids,
						'languages'  => $langs,
						'data_types' => $types,
						'overwrite'  => $over,
						'max_cost'   => array(
							'type'        => 'number',
							'minimum'     => 0,
							'description' => 'Most this call may spend, in USD (above 0, at most 25). Split across the runs by their estimates.',
						),
					),
					'required'             => array( 'post_ids', 'languages', 'max_cost' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'translate' ),
				'cap'          => 'manage_options',
				'permission'   => array( __CLASS__, 'can_edit_given' ),
				'default'      => false,
			),
			'get_translation_run'    => array(
				'label'        => 'Follow a translation run',
				'description'  => 'A translation run: status (running / done / stopped / paused), why it stopped, counts, cost so far against its cap, the background runner (seconds since its last tick, next tick), each post (up to 100) with its translation and error, and the last 15 log lines. When a running run\'s runner looks idle (no tick for 90 s) this call reschedules it and says nudged: true, so polling keeps a run going on a site whose cron only fires on visits.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array( 'run_id' => $run_id ),
					'required'             => array( 'run_id' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'get_run' ),
				'cap'          => 'manage_options',
				'default'      => true,
				'readonly'     => true,
			),
			'list_translation_runs'  => array(
				'label'        => 'List translation runs',
				'description'  => 'The latest translation runs, newest first (default 10, at most 50): status, languages, counts, cost, cap, who started it and when, and where it was started (ui = the admin screens, cli = WP-CLI, ai = an AI client). Nudges idle background runs like get_translation_run.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						),
					),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'list_runs' ),
				'cap'          => 'manage_options',
				'default'      => true,
				'readonly'     => true,
			),
			'cancel_translation_run' => array(
				'label'        => 'Cancel a translation run',
				'description'  => 'Cancel a run, as the Cancel button in AI Translate > History does: posts still waiting are skipped ("Run cancelled."), the run is stopped, its background ticks removed. A post being translated right now finishes. Translations already written stay. Cancelling a run that has ended changes nothing.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array( 'run_id' => $run_id ),
					'required'             => array( 'run_id' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'cancel_run' ),
				'cap'          => 'manage_options',
				'default'      => true,
				'idempotent'   => true,
			),
			'resume_translation_run' => array(
				'label'        => 'Resume a paused translation run',
				'description'  => 'Continue a paused run (paused after 3 failed posts in a row, or because the user who started it can no longer run translations; you become its owner then): interrupted posts go back in the queue, with retry_errors: true the failed ones too, and the background runner starts again. It keeps its cost cap. Refused for a run that is running, done or stopped.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'run_id'       => $run_id,
						'retry_errors' => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'run_id' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'resume_run' ),
				'cap'          => 'manage_options',
				'default'      => true,
			),
		);
	}

	/*
	---------------------------------------------------------------------
	 * Permission
	 * ------------------------------------------------------------------- */

	/**
	 * The object check: every post named in the input must be one the user can edit.
	 *
	 * @param array $in Input.
	 * @return true|WP_Error
	 */
	public static function can_edit_given( $in ) {
		$ids = array();
		if ( isset( $in['post'] ) ) {
			$ids[] = (int) $in['post'];
		}
		foreach ( array( 'posts', 'post_ids' ) as $key ) {
			if ( isset( $in[ $key ] ) && is_array( $in[ $key ] ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $in[ $key ] ) );
			}
		}
		foreach ( array_unique( $ids ) as $id ) {
			$ok = \Perxel_Wp_Mcp\Api::can_edit( $id );
			if ( true !== $ok ) {
				return $ok;
			}
		}
		return true;
	}

	/*
	---------------------------------------------------------------------
	 * Read tools
	 * ------------------------------------------------------------------- */

	/**
	 * The translation_languages tool.
	 *
	 * @return array
	 */
	public static function languages() {
		$default = (string) Wpml::get_default_language();
		$hidden  = Wpml::hidden_languages();
		$langs   = array();
		foreach ( Wpml::get_active_languages() as $code => $lang ) {
			$langs[] = array(
				'code'    => (string) $code,
				'name'    => (string) ( $lang['translated_name'] ?? $code ),
				'native'  => (string) ( $lang['native_name'] ?? $code ),
				'hidden'  => in_array( $code, $hidden, true ),
				'default' => $code === $default,
			);
		}

		$types = array();
		foreach ( PostTypes::labelled() as $name => $label ) {
			$types[] = array(
				'name'  => $name,
				'label' => $label,
			);
		}

		$model = Settings::model();
		$out   = array(
			'default_language' => $default,
			'languages'        => $langs,
			'post_types'       => $types,
			'provider'         => Settings::provider(),
			'model'            => array(
				'id'                => $model['id'],
				'label'             => $model['label'],
				'usd_per_1m_input'  => $model['input'],
				'usd_per_1m_output' => $model['output'],
				'verified'          => Settings::model_verified(),
			),
			'key_set'          => Settings::has_api_key(),
			'batched'          => Settings::batched(),
		);

		if ( current_user_can( 'manage_options' ) ) {
			$budget        = Settings::has_api_key() ? Provider::key_budget() : null;
			$out['credit'] = $budget
				? array(
					'limit_usd'     => round( (float) $budget['limit'], 4 ),
					'remaining_usd' => round( (float) $budget['remaining'], 4 ),
				)
				: null;
			if ( ! $budget ) {
				$out['credit_note'] = 'The key reports no credit limit (or it could not be read).';
			}
		}

		return $out;
	}

	/**
	 * The translation_status tool.
	 *
	 * @param array $in Input.
	 * @return array|WP_Error
	 */
	public static function status( $in ) {
		$default = (string) Wpml::get_default_language();
		$ids     = array();

		if ( isset( $in['post'] ) ) {
			$ids[] = (int) $in['post'];
		}
		if ( isset( $in['posts'] ) ) {
			$ids = array_merge( $ids, array_map( 'intval', (array) $in['posts'] ) );
		}
		if ( ! $ids && isset( $in['post_type'] ) ) {
			$type = sanitize_key( $in['post_type'] );
			if ( ! in_array( $type, PostTypes::get_translatable_post_types(), true ) ) {
				return self::error( 'pxat_bad_type', sprintf( 'WPML doesn\'t translate "%1$s" on this site. Translatable post types: %2$s.', $type, implode( ', ', PostTypes::get_translatable_post_types() ) ) );
			}
			$previous = Wpml::get_current_language();
			Wpml::switch_language( $default );
			$found = get_posts(
				array(
					'post_type'   => $type,
					'post_status' => Cli::SOURCE_STATUSES,
					'numberposts' => isset( $in['limit'] ) ? (int) $in['limit'] : 20,
					'orderby'     => 'date',
					'order'       => 'DESC',
					'fields'      => 'ids',
				)
			);
			Wpml::switch_language( $previous );
			$ids = array_values(
				array_filter(
					array_map( 'intval', $found ),
					static function ( $id ) {
						return current_user_can( 'edit_post', $id );
					}
				)
			);
		}
		if ( ! $ids ) {
			return self::error( 'pxat_no_posts', 'Give `post`, `posts` or `post_type` (posts of a type WPML translates).' );
		}

		$langs = array_keys( Wpml::get_active_languages() );
		$out   = array();
		foreach ( array_unique( $ids ) as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				return self::error( 'pxat_not_found', sprintf( 'No post with ID %d.', $id ), 404 );
			}
			if ( ! in_array( $post->post_type, PostTypes::get_translatable_post_types(), true ) ) {
				return self::error( 'pxat_bad_type', sprintf( 'Post %1$d is a "%2$s", which WPML doesn\'t translate on this site.', $id, $post->post_type ) );
			}
			$source = Wpml::get_object_id( $id, $post->post_type, $default, false );
			$source = $source ? get_post( $source ) : null;
			$row    = array(
				'id'        => $id,
				'title'     => $post->post_title,
				'post_type' => $post->post_type,
				'language'  => (string) Wpml::get_post_language( $id ),
			);
			if ( ! $source || Wpml::get_post_language( $source->ID ) !== $default ) {
				$row['note'] = sprintf( 'This post has no %s (default language) version, so it is not a translation source.', $default );
				$out[]       = $row;
				continue;
			}
			if ( $source->ID !== $id ) {
				$row['source_id'] = $source->ID;
			}
			$row['source_modified'] = gmdate( 'Y-m-d H:i:s', self::modified_time( $source ) );
			$row['languages']       = array();
			foreach ( $langs as $code ) {
				$row['languages'][ $code ] = self::language_state( $source, (string) $code, $default );
			}
			$out[] = $row;
		}

		return array(
			'default_language' => $default,
			'posts'            => $out,
		);
	}

	/**
	 * @param \WP_Post $source  Source post (default language).
	 * @param string   $code    Language.
	 * @param string   $default_lang Default language.
	 * @return array {state, id?, status?, edit_link?, basis?}
	 */
	protected static function language_state( $source, $code, $default_lang ) {
		if ( $code === $default_lang ) {
			return array(
				'state' => 'source',
				'id'    => $source->ID,
			);
		}
		$dest_id = Wpml::get_object_id( $source->ID, $source->post_type, $code, false );
		$dest    = $dest_id && (int) $dest_id !== (int) $source->ID ? get_post( $dest_id ) : null;
		if ( ! $dest ) {
			return array( 'state' => 'missing' );
		}

		$source_time = self::modified_time( $source );
		$done_at     = Runs::last_done_at( $source->ID, $code );
		if ( '' !== $done_at ) {
			$basis = 'pat_run';
			$since = strtotime( get_gmt_from_date( $done_at ) . ' UTC' );
		} else {
			$basis = 'post_dates';
			$since = self::modified_time( $dest );
		}

		return array(
			'state'     => $source_time > $since ? 'outdated' : 'translated',
			'id'        => $dest->ID,
			'status'    => $dest->post_status,
			'edit_link' => (string) get_edit_post_link( $dest->ID, 'raw' ),
			'basis'     => $basis,
		);
	}

	/**
	 * When a post was last modified, as a timestamp. A draft that was never
	 * saved again has no GMT date (0000-00-00): its site-time date is used.
	 *
	 * @param \WP_Post $post Post.
	 * @return int
	 */
	protected static function modified_time( $post ) {
		$gmt = (string) $post->post_modified_gmt;
		if ( '' === $gmt || 0 === strpos( $gmt, '0000' ) ) {
			$gmt = get_gmt_from_date( (string) $post->post_modified );
		}
		return (int) strtotime( $gmt . ' UTC' );
	}

	/**
	 * The estimate_translation tool.
	 *
	 * @param array $in Input.
	 * @return array|WP_Error
	 */
	public static function estimate( $in ) {
		$job = self::prepare( $in, false );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$model = Settings::model();

		return array(
			'model'     => array(
				'id'                => $model['id'],
				'label'             => $model['label'],
				'usd_per_1m_input'  => $model['input'],
				'usd_per_1m_output' => $model['output'],
			),
			'languages' => array_values( $job['by_language'] ),
			'posts'     => $job['rows'],
			'skipped'   => $job['skipped'],
			'total'     => array(
				'posts'    => $job['eligible'],
				'tokens'   => $job['tokens'],
				'cost_usd' => round( $job['cost'], 6 ),
			),
		);
	}

	/*
	---------------------------------------------------------------------
	 * Runs
	 * ------------------------------------------------------------------- */

	/**
	 * The translate_posts tool.
	 *
	 * @param array $in Input.
	 * @return array|WP_Error
	 */
	public static function translate( $in ) {
		$max_cost = (float) ( $in['max_cost'] ?? 0 );
		/**
		 * The most one translate_posts call may set as max_cost (USD).
		 *
		 * @param float $ceiling Default 25.
		 */
		$ceiling = (float) apply_filters( 'pxat_ai_max_cost_ceiling', self::CEILING );
		if ( $max_cost <= 0 ) {
			return self::error( 'pxat_max_cost', 'max_cost must be above 0 (USD): the most this call may spend on the site\'s AI key.' );
		}
		if ( $max_cost > $ceiling ) {
			return self::error( 'pxat_max_cost', sprintf( 'max_cost %1$s is above this site\'s limit per call (%2$s). Translate fewer posts per call.', self::usd( $max_cost ), self::usd( $ceiling ) ) );
		}
		if ( ! Settings::has_api_key() ) {
			return self::error( 'pxat_no_key', 'Perxel AI Translate has no AI key set. An administrator adds one in AI Translate > Settings.', 409 );
		}

		$job = self::prepare( $in, true );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( ! $job['groups'] ) {
			return self::error( 'pxat_nothing_to_do', 'Nothing to translate: ' . self::skipped_words( $job['skipped'] ), 409 );
		}

		if ( $job['cost'] > $max_cost ) {
			return self::error( 'pxat_over_max_cost', sprintf( 'The estimate is %1$s (%2$d post(s), %3$s tokens with %4$s), above max_cost %5$s. Raise max_cost to at least %1$s, or translate fewer posts.', self::usd( $job['cost'] ), $job['eligible'], number_format( $job['tokens'] ), Settings::model()['id'], self::usd( $max_cost ) ) );
		}

		$budget = Provider::key_budget();
		if ( $budget && (float) $budget['remaining'] < $job['cost'] ) {
			return self::error( 'pxat_no_credit', sprintf( 'The AI key has %1$s of credit left, less than the estimate %2$s. Top up the key, or translate fewer posts.', self::usd( $budget['remaining'] ), self::usd( $job['cost'] ) ), 409 );
		}

		$unfinished = count( Runs::unfinished_ids( 'ai' ) );
		if ( $unfinished + count( $job['groups'] ) > self::MAX_UNFINISHED ) {
			return self::error( 'pxat_too_many_runs', sprintf( 'This would make %1$d unfinished background runs; at most %2$d run at once (%3$d now). Wait for them to finish (list_translation_runs) or cancel one.', $unfinished + count( $job['groups'] ), self::MAX_UNFINISHED, $unfinished ), 409 );
		}

		// Each run's cap: its share of max_cost by estimate; the last takes the rest, so they sum to max_cost.
		$runs    = array();
		$changes = array();
		$skipped = $job['skipped'];
		$left    = $max_cost;
		$count   = count( $job['groups'] );
		$i       = 0;
		foreach ( $job['groups'] as $group ) {
			++$i;
			$share = $job['cost'] > 0 ? $max_cost * $group['cost'] / $job['cost'] : $max_cost / $count;
			$cap   = $i === $count ? $left : round( $share, 6 );
			$left  = round( $left - $cap, 6 );

			$run_id = Confirm::create_run(
				$group['ids'],
				$group['post_type'],
				array(
					'source_lang'  => $job['source'],
					'dest_lang'    => $group['language'],
					'data_mode'    => $job['data_mode'],
					'custom_types' => $job['custom_types'],
					'batched'      => Settings::batched(),
					'origin'       => 'ai',
					'max_cost'     => $cap,
				)
			);
			if ( is_wp_error( $run_id ) ) {
				foreach ( $group['ids'] as $id ) {
					$skipped[] = array(
						'id'       => $id,
						'language' => $group['language'],
						'reason'   => $run_id->get_error_message(),
					);
				}
				continue;
			}
			Runs::log( $run_id, 0, sprintf( 'Started by an AI client through Perxel WP MCP; runs in the background; cost cap $%s.', self::plain_usd( $cap ) ) );
			Background::start( $run_id );

			$label     = self::type_label( $group['post_type'], count( $group['ids'] ) );
			$runs[]    = array(
				'run_id'       => $run_id,
				'status'       => Runs::get( $run_id )['status'],
				'language'     => $group['language'],
				'post_type'    => $group['post_type'],
				'posts'        => count( $group['ids'] ),
				'est_cost_usd' => round( $group['cost'], 6 ),
				'cap_usd'      => $cap,
			);
			$changes[] = sprintf( 'Started translation run #%1$d: %2$d %3$s to %4$s (about %5$s, stops at %6$s)', $run_id, count( $group['ids'] ), $label, $group['language'], self::usd( $group['cost'] ), self::usd( $cap ) );
		}

		if ( ! $runs ) {
			return self::error( 'pxat_nothing_to_do', 'No run was started: ' . self::skipped_words( $skipped ), 409 );
		}

		return array(
			'runs'          => $runs,
			'skipped'       => $skipped,
			'est_total_usd' => round( $job['cost'], 6 ),
			'max_cost'      => $max_cost,
			'changes'       => $changes,
			'next'          => 'Call get_translation_run with run_id to follow it.',
		);
	}

	/**
	 * The get_translation_run tool.
	 *
	 * @param array $in Input.
	 * @return array|WP_Error
	 */
	public static function get_run( $in ) {
		$run = Runs::get( (int) $in['run_id'] );
		if ( ! $run ) {
			return self::error( 'pxat_not_found', sprintf( 'No translation run #%d (list_translation_runs shows the latest).', (int) $in['run_id'] ), 404 );
		}

		$nudged = 'ai' === $run['origin'] && Background::nudge( $run );
		$run    = Runs::get( $run['id'] );
		$state  = Runs::state( $run['id'] );
		$counts = $state['counts'];

		$items = array();
		foreach ( Runs::items( $run['id'] ) as $item ) {
			if ( count( $items ) >= 100 ) {
				break;
			}
			$items[] = array(
				'source_post_id' => $item['source_post_id'],
				'title'          => (string) get_the_title( $item['source_post_id'] ),
				'dest_post_id'   => $item['dest_post_id'],
				'status'         => $item['status'],
				'cost_usd'       => round( $item['cost_usd'], 6 ),
				'error'          => 'error' === $item['status'] || 'skipped' === $item['status'] ? (string) $item['error_message'] : '',
				'warning'        => $item['has_warning'],
			);
		}

		$lines = array();
		foreach ( array_slice( Runs::log_lines( $run['id'] ), -15 ) as $line ) {
			$lines[] = '[' . $line['logged_at'] . '] ' . $line['message'];
		}

		$out = array(
			'run_id'      => $run['id'],
			'status'      => $run['status'],
			'phase'       => $state['phase'],
			'origin'      => $run['origin'],
			'source_lang' => $run['source_lang'],
			'dest_lang'   => $run['dest_lang'],
			'model'       => $run['model'],
			'counts'      => array(
				'total'   => $counts['total'],
				'pending' => $counts['pending'] + $counts['translating'],
				'done'    => $counts['done'],
				'error'   => $counts['error'],
				'skipped' => $counts['skipped'],
			),
			'cost_usd'    => round( $counts['cost_usd'], 6 ),
			'cap_usd'     => $run['max_cost'] > 0 ? $run['max_cost'] : null,
			'stop_reason' => $run['stop_reason'],
			'stopped_why' => Progress::stop_label( $run ),
			'runner'      => Background::runner( $run ) + array( 'nudged' => $nudged ),
			'items'       => $items,
			'log_tail'    => $lines,
		);
		if ( $counts['total'] > count( $items ) ) {
			$out['items_truncated'] = true;
		}
		return $out;
	}

	/**
	 * The list_translation_runs tool.
	 *
	 * @param array $in Input.
	 * @return array
	 */
	public static function list_runs( $in ) {
		$out = array();
		foreach ( Runs::list_runs( isset( $in['limit'] ) ? (int) $in['limit'] : 10 ) as $run ) {
			if ( 'ai' === $run['origin'] && Background::nudge( $run ) ) {
				$run = Runs::get( $run['id'] );
			}
			$c     = Runs::counts( $run['id'] );
			$out[] = array(
				'run_id'      => $run['id'],
				'status'      => $run['status'],
				'stop_reason' => $run['stop_reason'],
				'origin'      => $run['origin'],
				'languages'   => $run['source_lang'] . ' > ' . $run['dest_lang'],
				'posts'       => $c['total'],
				'done'        => $c['done'],
				'pending'     => $c['pending'] + $c['translating'],
				'errors'      => $c['error'],
				'cost_usd'    => round( $c['cost_usd'], 6 ),
				'cap_usd'     => $run['max_cost'] > 0 ? $run['max_cost'] : null,
				'created_by'  => $run['created_by_name'],
				'created_at'  => $run['created_at'],
			);
		}
		return array( 'runs' => $out );
	}

	/**
	 * The cancel_translation_run tool.
	 *
	 * @param array $in Input.
	 * @return array|WP_Error
	 */
	public static function cancel_run( $in ) {
		$run = Runs::get( (int) $in['run_id'] );
		if ( ! $run ) {
			return self::error( 'pxat_not_found', sprintf( 'No translation run #%d.', (int) $in['run_id'] ), 404 );
		}
		$counts = Runs::counts( $run['id'] );
		if ( 'stopped' === $run['status'] || ( 0 === $counts['pending'] && 0 === $counts['translating'] ) ) {
			return array(
				'run_id'  => $run['id'],
				'status'  => $run['status'],
				'skipped' => 0,
				'changes' => array(),
				'note'    => sprintf( 'Run #%1$d has already ended (%2$s); nothing changed.', $run['id'], $run['status'] ),
			);
		}
		$skipped = Background::cancel( $run['id'] );
		return array(
			'run_id'  => $run['id'],
			'status'  => Runs::get( $run['id'] )['status'],
			'skipped' => $skipped,
			'changes' => array( sprintf( 'Cancelled translation run #%1$d: %2$d post(s) skipped, %3$d translation(s) already written stay', $run['id'], $skipped, $counts['done'] ) ),
		);
	}

	/**
	 * The resume_translation_run tool.
	 *
	 * @param array $in Input.
	 * @return array|WP_Error
	 */
	public static function resume_run( $in ) {
		$run = Runs::get( (int) $in['run_id'] );
		if ( ! $run ) {
			return self::error( 'pxat_not_found', sprintf( 'No translation run #%d.', (int) $in['run_id'] ), 404 );
		}
		if ( 'paused' !== $run['status'] ) {
			$why = 'running' === $run['status']
				? 'it is running; follow it with get_translation_run'
				: sprintf( 'it is %s; start a new one with translate_posts', $run['status'] );
			return self::error( 'pxat_not_paused', sprintf( 'Run #%1$d can\'t be resumed: %2$s.', $run['id'], $why ), 409 );
		}
		if ( 'user' === $run['stop_reason'] ) {
			Runs::set_owner( $run['id'], wp_get_current_user() );
		}
		$requeued = Background::resume( $run['id'], ! empty( $in['retry_errors'] ) );
		return array(
			'run_id'   => $run['id'],
			'status'   => Runs::get( $run['id'] )['status'],
			'requeued' => $requeued,
			'changes'  => array( sprintf( 'Resumed translation run #%1$d: %2$d post(s) back in the queue', $run['id'], $requeued ) ),
			'next'     => 'Call get_translation_run with run_id to follow it.',
		);
	}

	/*
	---------------------------------------------------------------------
	 * Validation and plan
	 * ------------------------------------------------------------------- */

	/**
	 * Check the input and plan it: one group per (post type, language).
	 *
	 * @param array $in     Input.
	 * @param bool  $to_run For translate_posts: also refuse posts waiting in another run.
	 * @return array|WP_Error {source, data_mode, custom_types, groups: [{post_type, language, ids, cost, tokens}],
	 *                        rows, skipped, by_language, eligible, tokens, cost}
	 */
	protected static function prepare( array $in, $to_run ) {
		$source = (string) Wpml::get_default_language();
		$active = Wpml::get_active_languages();
		$hidden = Wpml::hidden_languages();

		if ( count( $active ) < 2 ) {
			return self::error( 'pxat_languages', 'WPML needs at least two active languages on this site.', 409 );
		}

		$langs = array_values( array_unique( array_map( 'strval', (array) $in['languages'] ) ) );
		foreach ( $langs as $code ) {
			if ( ! isset( $active[ $code ] ) ) {
				return self::error( 'pxat_bad_language', sprintf( 'Unknown language "%1$s". Active languages: %2$s (default %3$s).', $code, implode( ', ', array_keys( $active ) ), $source ) );
			}
			if ( $code === $source ) {
				return self::error( 'pxat_bad_language', sprintf( '"%s" is the default language: every translation is made from it, so it can\'t be a target.', $code ) );
			}
			if ( in_array( $code, $hidden, true ) ) {
				return self::error( 'pxat_bad_language', sprintf( '"%s" is a hidden language on this site; translate into a visible one, or make it visible in WPML first.', $code ) );
			}
		}

		$types        = isset( $in['data_types'] ) ? array_values( array_intersect( Fields::DATA_TYPES, (array) $in['data_types'] ) ) : Fields::DATA_TYPES;
		$data_mode    = count( $types ) === count( Fields::DATA_TYPES ) ? 'full' : 'custom';
		$custom_types = 'custom' === $data_mode ? $types : array();
		if ( ! $types ) {
			return self::error( 'pxat_no_data', 'data_types is empty: name at least one of ' . implode( ', ', Fields::DATA_TYPES ) . ', or leave it out for everything.' );
		}

		$translatable = PostTypes::get_translatable_post_types();
		$by_type      = array();
		foreach ( array_values( array_unique( array_map( 'intval', (array) $in['post_ids'] ) ) ) as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				return self::error( 'pxat_not_found', sprintf( 'No post with ID %d.', $id ), 404 );
			}
			if ( ! in_array( $post->post_type, $translatable, true ) ) {
				return self::error( 'pxat_bad_type', sprintf( 'Post %1$d is a "%2$s", which WPML doesn\'t translate on this site. Translatable post types: %3$s.', $id, $post->post_type, implode( ', ', $translatable ) ) );
			}
			$resolved = Confirm::resolve_source_ids( array( $id ), $post->post_type, $source );
			if ( ! $resolved['resolved'] ) {
				return self::error( 'pxat_no_source', sprintf( 'Post %1$d has no %2$s (default language) version to translate from.', $id, $source ) );
			}
			$by_type[ $post->post_type ][] = (int) $resolved['resolved'][0];
		}

		if ( count( $by_type ) * count( $langs ) > self::MAX_RUNS ) {
			return self::error( 'pxat_too_many_runs', sprintf( 'That is %1$d runs (one per post type and language); at most %2$d per call.', count( $by_type ) * count( $langs ), self::MAX_RUNS ) );
		}

		$out = array(
			'source'       => $source,
			'data_mode'    => $data_mode,
			'custom_types' => $custom_types,
			'groups'       => array(),
			'rows'         => array(),
			'skipped'      => array(),
			'by_language'  => array(),
			'eligible'     => 0,
			'tokens'       => 0,
			'cost'         => 0.0,
		);

		foreach ( $langs as $code ) {
			$out['by_language'][ $code ] = array(
				'language' => $code,
				'posts'    => 0,
				'tokens'   => 0,
				'cost_usd' => 0.0,
			);
			foreach ( $by_type as $type => $ids ) {
				$ids  = array_values( array_unique( $ids ) );
				$keep = array();
				foreach ( $ids as $id ) {
					if ( $to_run ) {
						$waiting = Runs::waiting_run( $id, $code );
						if ( $waiting ) {
							return self::error( 'pxat_already_waiting', sprintf( 'Post %1$d ("%2$s") is already waiting in run #%3$d for %4$s. Follow it with get_translation_run, or cancel that run first.', $id, get_the_title( $id ), $waiting, $code ), 409 );
						}
					}
					$existing = Wpml::get_object_id( $id, $type, $code, false );
					if ( empty( $in['overwrite'] ) && $existing && (int) $existing !== (int) $id && 'full' === $data_mode ) {
						$out['skipped'][] = array(
							'id'       => $id,
							'language' => $code,
							'reason'   => sprintf( 'already has a %1$s translation (#%2$d); pass overwrite: true to translate it again', $code, $existing ),
						);
						continue;
					}
					$keep[] = $id;
				}
				if ( ! $keep ) {
					continue;
				}

				$plan = Confirm::build_plan(
					$keep,
					$type,
					array(
						'source_lang'  => $source,
						'dest_lang'    => $code,
						'data_mode'    => $data_mode,
						'custom_types' => $custom_types,
					)
				);

				$group_ids = array();
				foreach ( $plan['rows'] as $row ) {
					$state         = in_array( $row['state'], array( 'translate', 'structural' ), true ) ? $row['state'] : 'skip';
					$out['rows'][] = array(
						'id'        => (int) $row['id'],
						'title'     => (string) $row['title'],
						'post_type' => $type,
						'language'  => $code,
						'state'     => $state,
						'reason'    => 'skip' === $state ? ( '' !== (string) ( $row['skip_reason'] ?? '' ) ? (string) $row['skip_reason'] : 'Nothing to translate.' ) : '',
						'tokens'    => (int) $row['tokens'],
						'cost_usd'  => round( (float) $row['cost_usd'], 6 ),
					);
					if ( 'skip' === $state ) {
						$out['skipped'][] = array(
							'id'       => (int) $row['id'],
							'language' => $code,
							'reason'   => end( $out['rows'] )['reason'],
						);
						continue;
					}
					$group_ids[] = (int) $row['id'];
				}

				$out['by_language'][ $code ]['posts']    += count( $group_ids );
				$out['by_language'][ $code ]['tokens']   += (int) $plan['total_tokens'];
				$out['by_language'][ $code ]['cost_usd'] += (float) $plan['total_cost_usd'];
				$out['eligible']                         += count( $group_ids );
				$out['tokens']                           += (int) $plan['total_tokens'];
				$out['cost']                             += (float) $plan['total_cost_usd'];

				if ( $group_ids ) {
					$out['groups'][] = array(
						'post_type' => $type,
						'language'  => $code,
						'ids'       => $group_ids,
						'cost'      => (float) $plan['total_cost_usd'],
						'tokens'    => (int) $plan['total_tokens'],
					);
				}
			}
			$out['by_language'][ $code ]['cost_usd'] = round( $out['by_language'][ $code ]['cost_usd'], 6 );
		}

		return $out;
	}

	/*
	---------------------------------------------------------------------
	 * Words
	 * ------------------------------------------------------------------- */

	/**
	 * @param string $code    Error code.
	 * @param string $message Plain words.
	 * @param int    $status  HTTP-like status.
	 * @return WP_Error
	 */
	protected static function error( $code, $message, $status = 400 ) {
		return \Perxel_Wp_Mcp\Api::error( $code, $message, $status );
	}

	/**
	 * @param array[] $skipped {id, language, reason}.
	 * @return string
	 */
	protected static function skipped_words( array $skipped ) {
		$parts = array();
		foreach ( $skipped as $s ) {
			$parts[] = sprintf( 'post %1$d (%2$s): %3$s', $s['id'], $s['language'], $s['reason'] );
		}
		return $parts ? implode( '; ', $parts ) . '.' : 'no post qualifies.';
	}

	/**
	 * @param string $type  Post type.
	 * @param int    $count How many.
	 * @return string "pages" / "page".
	 */
	protected static function type_label( $type, $count ) {
		$object = get_post_type_object( $type );
		if ( ! $object ) {
			return $type;
		}
		return strtolower( 1 === $count ? $object->labels->singular_name : $object->labels->name );
	}

	/**
	 * @param float $usd Amount.
	 * @return string "$0.25", "$0.0012".
	 */
	protected static function usd( $usd ) {
		return '$' . self::plain_usd( $usd );
	}

	/**
	 * @param float $usd Amount.
	 * @return string "0.25", "0.0012".
	 */
	protected static function plain_usd( $usd ) {
		$usd = (float) $usd;
		if ( $usd > 0 && $usd < 0.01 ) {
			$out = rtrim( rtrim( number_format( $usd, 8, '.', '' ), '0' ), '.' );
			return '0' === $out ? '0.00000001' : $out;
		}
		return number_format( $usd, 2, '.', '' );
	}
}

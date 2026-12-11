<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin settings storage. One option (PXAT_OPTION_KEY) holding an array.
 * Read through the typed accessors, never get_option() directly.
 *
 * The translation model is a setting, not code - `model_id` plus the pricing /
 * limits the "Test model" button fetched for it.
 *
 * Two providers are stored side by side: OpenRouter under the plain names
 * (`api_key`, `model_id`, ...) and Anthropic under `anthropic_`-prefixed ones.
 * `provider` says which is active. The accessors, `get()` and `update()` speak
 * "logical" names (`api_key`, `model_id`, ...) and map them to the active
 * provider's stored keys, so callers never branch on the provider.
 */
class Settings {

	// Logical per-provider settings: stored plain for OpenRouter, `anthropic_`-prefixed for Anthropic.
	const PROVIDER_KEYS = array(
		'api_key',
		'api_key_verified',
		'api_key_limit',
		'api_key_remaining',
		'model_id',
		'model_verified',
		'model_label',
		'model_input',
		'model_output',
		'model_context',
		'model_max_output',
	);

	public static function defaults() {
		return array(
			'provider'                    => Provider::OPENROUTER,
			'anthropic_api_key'           => '',
			'anthropic_api_key_verified'  => false,
			'anthropic_api_key_limit'     => 0.0,
			'anthropic_api_key_remaining' => 0.0,
			'anthropic_model_id'          => PXAT_DEFAULT_ANTHROPIC_MODEL,
			'anthropic_model_verified'    => false,
			'anthropic_model_label'       => '',
			'anthropic_model_input'       => 0.0,
			'anthropic_model_output'      => 0.0,
			'anthropic_model_context'     => 0,
			'anthropic_model_max_output'  => 0,
			'api_key'                     => '',
			'api_key_verified'            => false,
			'api_key_limit'               => 0.0,  // USD credit ceiling on the key; 0 = none / unknown.
			'api_key_remaining'           => 0.0, // USD left against that ceiling.
			'prompt'                      => '',
			'batched'                     => true,
			'model_id'                    => PXAT_DEFAULT_MODEL,
			'model_verified'              => false,
			'model_label'                 => '',
			'model_input'                 => 0.0,  // USD per 1M prompt tokens.
			'model_output'                => 0.0,  // USD per 1M completion tokens.
			'model_context'               => 0,    // Context length, tokens.
			'model_max_output'            => 0,    // Max completion tokens, 0 = unknown.
		);
	}

	/**
	 * @return array Saved settings merged over defaults.
	 */
	public static function all() {
		$saved = get_option( PXAT_OPTION_KEY, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * The active provider id (Provider::OPENROUTER or Provider::ANTHROPIC).
	 *
	 * @return string
	 */
	public static function provider() {
		$provider = (string) ( self::all()['provider'] ?? '' );
		return Provider::ANTHROPIC === $provider ? Provider::ANTHROPIC : Provider::OPENROUTER;
	}

	/**
	 * Stored option key for a logical per-provider setting.
	 *
	 * @param string $key      A PROVIDER_KEYS name, or any other key (returned as is).
	 * @param string $provider Provider id; defaults to the active one.
	 * @return string
	 */
	public static function stored_key( $key, $provider = '' ) {
		$provider = '' !== $provider ? $provider : self::provider();
		if ( Provider::ANTHROPIC === $provider && in_array( $key, self::PROVIDER_KEYS, true ) ) {
			return 'anthropic_' . $key;
		}
		return $key;
	}

	/**
	 * Settings as the Settings screen and the rest of the plugin see them: the
	 * logical per-provider names carry the ACTIVE provider's values.
	 *
	 * @return array
	 */
	public static function active() {
		$all = self::all();
		foreach ( self::PROVIDER_KEYS as $key ) {
			$all[ $key ] = $all[ self::stored_key( $key ) ];
		}
		return $all;
	}

	/**
	 * @param string $key One of the defaults keys (a logical per-provider name reads the active provider's value).
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return $all[ self::stored_key( $key ) ] ?? null;
	}

	public static function api_key() {
		return (string) self::get( 'api_key' );
	}

	public static function has_api_key() {
		return '' !== trim( self::api_key() );
	}

	/**
	 * Whether runs send several posts per model request (faster for many short
	 * posts; one bad response affects a group). A global preference, snapshotted
	 * into each run.
	 *
	 * @return bool
	 */
	public static function batched() {
		return (bool) self::get( 'batched' );
	}

	/**
	 * The configured model, shaped like the old per-model array so call sites
	 * change little.
	 *
	 * @return array { id, label, input, output, context, max_output }
	 */
	public static function model() {
		$all = self::all();
		$all = self::active();
		$def = Provider::ANTHROPIC === self::provider() ? PXAT_DEFAULT_ANTHROPIC_MODEL : PXAT_DEFAULT_MODEL;
		$id  = '' !== trim( (string) $all['model_id'] ) ? trim( (string) $all['model_id'] ) : $def;

		$input   = (float) $all['model_input'];
		$output  = (float) $all['model_output'];
		$context = (int) $all['model_context'];
		$max     = (int) $all['model_max_output'];
		$label   = '' !== $all['model_label'] ? (string) $all['model_label'] : $id;

		// Anthropic's API returns no prices: fall back to the built-in table
		// (editable in Settings) whenever the saved rates are still empty.
		if ( Provider::ANTHROPIC === self::provider() ) {
			$known = Anthropic::price( $id );
			if ( $known ) {
				$input   = $input > 0 ? $input : $known['input'];
				$output  = $output > 0 ? $output : $known['output'];
				$context = $context > 0 ? $context : $known['context'];
				$max     = $max > 0 ? $max : $known['max_output'];
				$label   = $label !== $id ? $label : $known['label'];
			}
		}

		return array(
			'id'         => $id,
			'label'      => $label,
			'input'      => $input,
			'output'     => $output,
			'context'    => $context,
			'max_output' => $max > 0 ? $max : PXAT_DEFAULT_MAX_OUTPUT,
		);
	}

	public static function model_verified() {
		if ( (bool) self::get( 'model_verified' ) && '' !== trim( (string) self::get( 'model_label' ) ) ) {
			return true;
		}
		// An Anthropic model with a built-in price counts as known without a Test.
		return Provider::ANTHROPIC === self::provider() && null !== Anthropic::price( self::model()['id'] );
	}

	// The API key's credit headroom reads as "low" below this fraction left.
	const API_KEY_LOW = 0.20;

	/**
	 * Status tone for the API key row: 'muted' when unverified, 'good' when
	 * verified (and, if the key reports a credit limit, still has headroom),
	 * 'warn' under API_KEY_LOW of that limit, 'bad' at zero.
	 *
	 * @return string One of muted|good|warn|bad.
	 */
	public static function api_key_tone() {
		if ( ! self::get( 'api_key_verified' ) ) {
			return 'muted';
		}
		$limit = (float) self::get( 'api_key_limit' );
		if ( $limit <= 0 ) {
			return 'good';
		}
		$remaining = (float) self::get( 'api_key_remaining' );
		if ( $remaining <= 0 ) {
			return 'bad';
		}
		return $remaining / $limit < self::API_KEY_LOW ? 'warn' : 'good';
	}

	/**
	 * @param array $values Partial or full settings (logical per-provider names write to the active provider).
	 */
	public static function update( array $values ) {
		// A provider switch in the same call decides where the logical names go.
		$provider = isset( $values['provider'] ) ? (string) $values['provider'] : '';
		$mapped   = array();
		foreach ( $values as $key => $value ) {
			$mapped[ self::stored_key( $key, $provider ) ] = $value;
		}
		update_option( PXAT_OPTION_KEY, wp_parse_args( $mapped, self::all() ) );
	}

	/**
	 * Store a complete settings array as is (no logical-name mapping), e.g.
	 * the result of sanitize().
	 *
	 * @param array $values Full settings, stored keys.
	 */
	public static function replace( array $values ) {
		update_option( PXAT_OPTION_KEY, $values );
	}

	public static function reset() {
		update_option( PXAT_OPTION_KEY, self::defaults() );
	}

	/**
	 * Sanitise a raw settings-form submission into a storable array. The
	 * verified flags are trusted from hidden inputs the Test buttons set, and
	 * cleared here whenever the key or model id differs from what was verified.
	 *
	 * @param array $raw $_POST-shaped input (already unslashed).
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$current  = self::all();
		$provider = isset( $raw['provider'] ) && Provider::ANTHROPIC === $raw['provider'] ? Provider::ANTHROPIC : Provider::OPENROUTER;
		$def      = Provider::ANTHROPIC === $provider ? PXAT_DEFAULT_ANTHROPIC_MODEL : PXAT_DEFAULT_MODEL;
		$model_id = isset( $raw['model_id'] ) ? trim( sanitize_text_field( $raw['model_id'] ) ) : '';
		$cur      = static function ( $key ) use ( $current, $provider ) {
			return $current[ Settings::stored_key( $key, $provider ) ];
		};

		// The Test buttons set these hidden inputs to 1 on success and the
		// Settings JS clears them the moment the key / model field is edited.
		$key_verified   = ! empty( $raw['api_key_verified'] );
		$model_verified = ! empty( $raw['model_verified'] ) && '' !== trim( (string) ( $raw['model_label'] ?? '' ) );

		// Key credit figures are written to the option by the "Test" AJAX handler
		// and are not posted as form fields, so carry the stored values through a
		// plain save - but drop them the moment the key stops being verified.
		$key_limit     = $key_verified ? (float) $cur( 'api_key_limit' ) : 0.0;
		$key_remaining = $key_verified ? (float) $cur( 'api_key_remaining' ) : 0.0;

		// The form carries the ACTIVE provider's values under the logical names;
		// the other provider's stored values pass through untouched.
		$out = array_merge(
			$current,
			array(
				'provider' => $provider,
				'prompt'   => isset( $raw['prompt'] ) ? sanitize_textarea_field( $raw['prompt'] ) : '',
				'batched'  => ! empty( $raw['batched'] ),
			)
		);

		$values = array(
			'api_key'           => isset( $raw['api_key'] ) ? sanitize_text_field( $raw['api_key'] ) : '',
			'api_key_verified'  => $key_verified,
			'api_key_limit'     => $key_limit,
			'api_key_remaining' => $key_remaining,
			'model_id'          => '' !== $model_id ? $model_id : $def,
			'model_verified'    => $model_verified,
			'model_label'       => isset( $raw['model_label'] ) ? sanitize_text_field( $raw['model_label'] ) : '',
			'model_input'       => isset( $raw['model_input'] ) ? max( 0.0, (float) $raw['model_input'] ) : (float) $cur( 'model_input' ),
			'model_output'      => isset( $raw['model_output'] ) ? max( 0.0, (float) $raw['model_output'] ) : (float) $cur( 'model_output' ),
			'model_context'     => isset( $raw['model_context'] ) ? absint( $raw['model_context'] ) : (int) $cur( 'model_context' ),
			'model_max_output'  => isset( $raw['model_max_output'] ) ? absint( $raw['model_max_output'] ) : (int) $cur( 'model_max_output' ),
		);

		foreach ( $values as $key => $value ) {
			$out[ self::stored_key( $key, $provider ) ] = $value;
		}

		return $out;
	}
}

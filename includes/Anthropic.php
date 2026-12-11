<?php

namespace Perxel_Ai_Translate;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Anthropic Messages API client (https://api.anthropic.com/v1/messages), called
 * with wp_remote_post and the `x-api-key` header. Same contract as OpenRouter:
 * failures come back as WP_Error, never thrown.
 *
 * Anthropic's API returns no prices, so PRICES holds USD per million tokens per
 * model id (checked 2026-11-03). They are only the starting values: the Prices
 * fields on the Settings screen override them, and the `pxat_anthropic_prices`
 * filter extends the table. Each run snapshots the rates it started with, and
 * its real cost is computed from the `usage` the API sends back.
 */
class Anthropic implements Client {

	const API_URL     = 'https://api.anthropic.com/v1/messages';
	const MODELS_URL  = 'https://api.anthropic.com/v1/models';
	const API_VERSION = '2023-06-01';
	const MAX_RETRIES = 3;

	// One non-streaming request is capped here even where a model could write
	// more, so a batch never runs past what a single HTTP request can hold open.
	const MAX_TOKENS_CAP = 32000;

	// Anthropic is slow on a long batch: never wait less than this.
	const MIN_TIMEOUT = 240;

	/**
	 * Built-in price table. input / output: USD per 1M tokens; context and
	 * max_output in tokens (max_output is the practical per-request cap used
	 * here, not the model's absolute limit).
	 */
	const PRICES = array(
		'claude-fable-5-2'  => array(
			'label'      => 'Claude Fable 5.2',
			'input'      => 8.0,
			'output'     => 40.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-fable-5-1'  => array(
			'label'      => 'Claude Fable 5.1',
			'input'      => 10.0,
			'output'     => 50.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-fable-5'    => array(
			'label'      => 'Claude Fable 5',
			'input'      => 10.0,
			'output'     => 50.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-opus-5-5'   => array(
			'label'      => 'Claude Opus 5.5',
			'input'      => 4.0,
			'output'     => 20.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-opus-5'     => array(
			'label'      => 'Claude Opus 5',
			'input'      => 5.0,
			'output'     => 25.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-opus-4-8'   => array(
			'label'      => 'Claude Opus 4.8',
			'input'      => 5.0,
			'output'     => 25.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-opus-4-7'   => array(
			'label'      => 'Claude Opus 4.7',
			'input'      => 5.0,
			'output'     => 25.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-opus-4-6'   => array(
			'label'      => 'Claude Opus 4.6',
			'input'      => 5.0,
			'output'     => 25.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-sonnet-5-5' => array(
			'label'      => 'Claude Sonnet 5.5',
			'input'      => 2.0,
			'output'     => 10.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-sonnet-5'   => array(
			'label'      => 'Claude Sonnet 5',
			'input'      => 2.0,
			'output'     => 10.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-sonnet-4-6' => array(
			'label'      => 'Claude Sonnet 4.6',
			'input'      => 3.0,
			'output'     => 15.0,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-haiku-5-5'  => array(
			'label'      => 'Claude Haiku 5.5',
			'input'      => 0.10,
			'output'     => 0.50,
			'context'    => 1000000,
			'max_output' => 32000,
		),
		'claude-haiku-4-5'  => array(
			'label'      => 'Claude Haiku 4.5',
			'input'      => 1.0,
			'output'     => 5.0,
			'context'    => 200000,
			'max_output' => 32000,
		),
	);

	/**
	 * @param string $model_id Anthropic model id.
	 * @return array|null {label, input, output, context, max_output} or null for an id not in the table.
	 */
	public static function price( $model_id ) {
		/**
		 * Filters the built-in Anthropic price table (model id => label, input, output, context, max_output).
		 *
		 * @param array $prices Default Anthropic::PRICES.
		 */
		$prices = apply_filters( 'pxat_anthropic_prices', self::PRICES );
		return isset( $prices[ $model_id ] ) ? $prices[ $model_id ] : null;
	}

	public function id() {
		return Provider::ANTHROPIC;
	}

	public function label() {
		return 'Anthropic';
	}

	/**
	 * Request headers shared by every call.
	 *
	 * @param string $api_key Anthropic API key.
	 * @return array
	 */
	protected function headers( $api_key ) {
		return array(
			'x-api-key'         => $api_key,
			'anthropic-version' => self::API_VERSION,
			'content-type'      => 'application/json',
		);
	}

	public function send( $system, $user, $model_id, $timeout, $log = null ) {
		if ( ! is_callable( $log ) ) {
			$log = static function ( $message ) {};
		}

		$api_key  = Settings::api_key();
		$model_id = '' !== trim( (string) $model_id ) ? trim( (string) $model_id ) : Settings::model()['id'];

		if ( '' === trim( $api_key ) ) {
			return new WP_Error(
				'pxat_no_api_key',
				sprintf(
					/* translators: %s: plugin name. */
					__( 'No Anthropic API key configured. Add one on the %s settings screen.', 'perxel-ai-translate' ),
					PXAT_NAME
				)
			);
		}

		$max_tokens = min( self::MAX_TOKENS_CAP, max( 1024, (int) Settings::model()['max_output'] ) );

		$body = array(
			'model'      => $model_id,
			'max_tokens' => $max_tokens,
			'system'     => $system,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => $user,
				),
			),
		);

		// The 5.x models think by default; translation is a single pass, so ask
		// for the lowest effort (no sampling parameters: the newest models reject them).
		if ( preg_match( '/^claude-(fable|opus|sonnet|haiku)-5/', $model_id ) ) {
			$body['output_config'] = array( 'effort' => 'low' );
		}

		$attempt = 0;

		while ( true ) {
			$log( 0 === $attempt ? 'request sent to Anthropic' : sprintf( 'retry %d to Anthropic', $attempt ) );

			$started  = microtime( true );
			$response = wp_remote_post(
				self::API_URL,
				array(
					'timeout' => max( (int) $timeout, self::MIN_TIMEOUT ),
					'headers' => $this->headers( $api_key ),
					'body'    => wp_json_encode( $body ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$log( 'request failed: ' . $response->get_error_message() );
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			// 429 rate limited, 529 overloaded, 5xx: back off and retry.
			if ( ( 429 === $code || 529 === $code || $code >= 500 ) && $attempt < self::MAX_RETRIES ) {
				++$attempt;
				$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
				$wait = $wait > 0 ? min( $wait, 30 ) : $attempt * 3;
				$log( sprintf( 'Anthropic returned HTTP %d, waiting %ds before retry %d/%d', $code, $wait, $attempt, self::MAX_RETRIES ) );
				sleep( $wait ); // phpcs:ignore WordPress.PHP.NoSilentErrors, WordPressVIPMinimum.Performance.SleepFunction -- deliberate short back-off between retries of an admin-triggered request.
				continue;
			}

			$raw  = wp_remote_retrieve_body( $response );
			$json = json_decode( $raw, true );

			if ( $code < 200 || $code >= 300 ) {
				$message = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : substr( $raw, 0, 500 );
				$log( sprintf( 'Anthropic returned HTTP %d', $code ) );
				return new WP_Error(
					'pxat_api_error',
					sprintf(
						/* translators: 1: HTTP status code, 2: error message. */
						__( 'Anthropic API error (HTTP %1$d): %2$s', 'perxel-ai-translate' ),
						$code,
						$message
					)
				);
			}

			$elapsed = microtime( true ) - $started;
			$stop    = isset( $json['stop_reason'] ) ? (string) $json['stop_reason'] : '';

			$text = '';
			foreach ( (array) ( $json['content'] ?? array() ) as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$text .= $block['text'];
				}
			}

			if ( 'refusal' === $stop ) {
				$log( 'Anthropic declined the request (stop_reason refusal)' );
				return new WP_Error( 'pxat_refusal', __( 'Anthropic declined to translate this content.', 'perxel-ai-translate' ) );
			}

			if ( '' === $text ) {
				$log( sprintf( 'unexpected response shape from Anthropic (after %.1fs)', $elapsed ) );
				return new WP_Error(
					'pxat_bad_response',
					__( 'Unexpected response from Anthropic: ', 'perxel-ai-translate' ) . substr( $raw, 0, 500 )
				);
			}

			$parsed = self::decode_json_object( $text );
			if ( null === $parsed ) {
				$log( 'could not parse translated JSON from the model reply' );
				return new WP_Error(
					'pxat_parse_error',
					__( 'Could not parse the translated JSON: ', 'perxel-ai-translate' ) . substr( $text, 0, 500 )
				);
			}

			$usage    = isset( $json['usage'] ) && is_array( $json['usage'] ) ? $json['usage'] : array();
			$prompt   = (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 ) + (int) ( $usage['cache_read_input_tokens'] ?? 0 );
			$complete = (int) ( $usage['output_tokens'] ?? 0 );

			$log(
				sprintf(
					'responded in %.1fs - %s prompt + %s completion tokens, %s',
					$elapsed,
					number_format( $prompt ),
					number_format( $complete ),
					'max_tokens' === $stop
						? 'response was cut off at the output limit - some fields may be missing'
						: 'finished normally'
				)
			);

			return array(
				'data'          => $parsed,
				'usage'         => array(
					'prompt_tokens'     => $prompt,
					'completion_tokens' => $complete,
					'total_tokens'      => $prompt + $complete,
				),
				'provider'      => 'Anthropic',
				'model'         => isset( $json['model'] ) && is_string( $json['model'] ) ? $json['model'] : $model_id,
				'finish_reason' => 'max_tokens' === $stop ? 'length' : $stop,
				'elapsed'       => $elapsed,
			);
		}
	}

	/**
	 * Decode the model's reply into a JSON object, tolerating a code fence or a
	 * line of chatter around it (Anthropic has no JSON-only response mode here).
	 *
	 * @param string $text Reply text.
	 * @return array|null
	 */
	public static function decode_json_object( $text ) {
		$text = trim( $text );
		$out  = json_decode( $text, true );
		if ( is_array( $out ) ) {
			return $out;
		}

		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false === $start || false === $end || $end <= $start ) {
			return null;
		}

		$out = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		return is_array( $out ) ? $out : null;
	}

	/**
	 * Check a model id with Anthropic's model endpoint (free) and attach the
	 * price from the built-in table. An id the table does not know comes back
	 * with prices 0: enter them in Settings.
	 *
	 * @param string $model_id Anthropic model id.
	 * @return array|WP_Error
	 */
	public function test_model( $model_id ) {
		$model_id = trim( (string) $model_id );
		if ( '' === $model_id ) {
			return new WP_Error( 'pxat_no_model', __( 'Enter a model id first.', 'perxel-ai-translate' ) );
		}

		$api_key = Settings::api_key();
		if ( '' === trim( $api_key ) ) {
			return new WP_Error( 'pxat_no_api_key', __( 'Enter an API key first.', 'perxel-ai-translate' ) );
		}

		$response = wp_remote_get(
			self::MODELS_URL . '/' . rawurlencode( $model_id ),
			array(
				'timeout' => 20,
				'headers' => $this->headers( $api_key ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 404 === $code ) {
			return new WP_Error(
				'pxat_model_unknown',
				sprintf(
					/* translators: %s: model id. */
					__( 'Anthropic has no model with the id "%s".', 'perxel-ai-translate' ),
					$model_id
				)
			);
		}

		if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
			$message = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : __( 'Could not reach Anthropic to check the model.', 'perxel-ai-translate' );
			return new WP_Error( 'pxat_model_lookup_failed', $message );
		}

		$known = self::price( $model_id );

		return array(
			'id'         => $model_id,
			'label'      => isset( $json['display_name'] ) ? (string) $json['display_name'] : ( $known ? $known['label'] : $model_id ),
			'input'      => $known ? (float) $known['input'] : 0.0,
			'output'     => $known ? (float) $known['output'] : 0.0,
			'context'    => isset( $json['max_input_tokens'] ) ? (int) $json['max_input_tokens'] : ( $known ? (int) $known['context'] : 0 ),
			'max_output' => $known ? (int) $known['max_output'] : self::MAX_TOKENS_CAP,
		);
	}

	/**
	 * Validate a key by listing one model (free). Anthropic reports no credit
	 * limit through the API, so the info array is empty.
	 *
	 * @param string $api_key Key to check.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array|WP_Error
	 */
	public function test_api_key( $api_key, $timeout = 20 ) {
		if ( empty( $api_key ) ) {
			return new WP_Error( 'pxat_no_api_key', __( 'Enter an API key first.', 'perxel-ai-translate' ) );
		}

		$response = wp_remote_get(
			self::MODELS_URL . '?limit=1',
			array(
				'timeout' => (int) $timeout,
				'headers' => $this->headers( $api_key ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : substr( $raw, 0, 300 );
			/* translators: 1: HTTP status code, 2: error message. */
			return new WP_Error( 'pxat_invalid_key', sprintf( __( 'HTTP %1$d: %2$s', 'perxel-ai-translate' ), $code, $message ) );
		}

		return array();
	}

	public function key_budget() {
		// No credit endpoint: a spend limit lives on the workspace, not the key.
		return null;
	}
}

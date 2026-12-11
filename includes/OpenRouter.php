<?php

namespace Perxel_Ai_Translate;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OpenRouter chat-completions client. Every call is wrapped uniformly: non-200
 * and unparseable responses both come back as a WP_Error with the raw text,
 * never a thrown exception; the caller logs it and moves on.
 */
class OpenRouter implements Client {

	const API_URL     = 'https://openrouter.ai/api/v1/chat/completions';
	const MAX_RETRIES = 2;

	public function id() {
		return Provider::OPENROUTER;
	}

	public function label() {
		return 'OpenRouter';
	}

	/**
	 * Shared HTTP/retry/parsing core behind Provider::translate() and
	 * Provider::translate_batch().
	 *
	 * @param string   $system   System prompt.
	 * @param string   $user     User message (the JSON payload).
	 * @param string   $model_id OpenRouter model id.
	 * @param int      $timeout  Request timeout in seconds.
	 * @param callable $log      Optional status callback.
	 * @return array|WP_Error {data: decoded JSON object, usage: {...}} on success.
	 */
	public function send( $system, $user, $model_id, $timeout, $log = null ) {
		$messages = array(
			array(
				'role'    => 'system',
				'content' => $system,
			),
			array(
				'role'    => 'user',
				'content' => $user,
			),
		);

		if ( ! is_callable( $log ) ) {
			$log = static function ( $message ) {};
		}

		$api_key  = Settings::api_key();
		$model_id = '' !== trim( (string) $model_id ) ? trim( (string) $model_id ) : Settings::model()['id'];

		if ( empty( $api_key ) ) {
			return new WP_Error(
				'pxat_no_api_key',
				sprintf(
					/* translators: %s: plugin name. */
					__( 'No OpenRouter API key configured. Add one on the %s settings screen.', 'perxel-ai-translate' ),
					PXAT_NAME
				)
			);
		}

		$body = array(
			'model'           => $model_id,
			'response_format' => array( 'type' => 'json_object' ),
			'messages'        => $messages,
			// Translation is a single-pass task, so keep any thinking budget to a
			// minimum ('low' rather than 'disabled' - some models reject a hard
			// disable), and route to whichever provider serves the model fastest.
			'reasoning'       => array( 'effort' => 'low' ),
			'provider'        => array( 'sort' => 'throughput' ),
		);

		$attempt = 0;

		while ( true ) {
			$log( 0 === $attempt ? 'request sent to OpenRouter' : sprintf( 'retry %d to OpenRouter', $attempt ) );

			$started  = microtime( true );
			$response = wp_remote_post(
				self::API_URL,
				array(
					'timeout' => $timeout,
					'headers' => array(
						'Authorization' => 'Bearer ' . $api_key,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( $body ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$log( 'request failed: ' . $response->get_error_message() );
				return $response;
			}

			$code = wp_remote_retrieve_response_code( $response );

			if ( 429 === $code && $attempt < self::MAX_RETRIES ) {
				++$attempt;
				$wait = $attempt * 2;
				$log( sprintf( 'rate limited (HTTP 429), waiting %ds before retry %d/%d', $wait, $attempt, self::MAX_RETRIES ) );
				sleep( $wait ); // phpcs:ignore WordPress.PHP.NoSilentErrors, WordPressVIPMinimum.Performance.SleepFunction -- deliberate short back-off between retries of an admin-triggered request.
				continue;
			}

			if ( $code < 200 || $code >= 300 ) {
				$raw = wp_remote_retrieve_body( $response );

				// A few models reject any `reasoning` control at all. Drop it and
				// retry once rather than failing the whole translation.
				if ( 400 === $code && isset( $body['reasoning'] ) && false !== stripos( $raw, 'reasoning' ) && $attempt < self::MAX_RETRIES ) {
					unset( $body['reasoning'] );
					++$attempt;
					$log( 'model rejected the reasoning setting, retrying without it' );
					continue;
				}

				$log( sprintf( 'OpenRouter returned HTTP %d', $code ) );
				return new WP_Error(
					'pxat_api_error',
					sprintf(
						/* translators: 1: HTTP status code, 2: raw error body. */
						__( 'OpenRouter API error (HTTP %1$d): %2$s', 'perxel-ai-translate' ),
						$code,
						substr( $raw, 0, 500 )
					)
				);
			}

			$elapsed = microtime( true ) - $started;

			$raw     = wp_remote_retrieve_body( $response );
			$json    = json_decode( $raw, true );
			$content = isset( $json['choices'][0]['message']['content'] ) ? $json['choices'][0]['message']['content'] : null;

			if ( null === $content ) {
				$log( sprintf( 'unexpected response shape from OpenRouter (after %.1fs)', $elapsed ) );
				return new WP_Error(
					'pxat_bad_response',
					__( 'Unexpected response from OpenRouter: ', 'perxel-ai-translate' ) . substr( $raw, 0, 500 )
				);
			}

			$parsed = json_decode( $content, true );
			if ( null === $parsed || ! is_array( $parsed ) ) {
				$log( 'could not parse translated JSON from the model reply' );
				return new WP_Error(
					'pxat_parse_error',
					__( 'Could not parse the translated JSON: ', 'perxel-ai-translate' ) . substr( $content, 0, 500 )
				);
			}

			$usage    = isset( $json['usage'] ) && is_array( $json['usage'] ) ? $json['usage'] : array();
			$prompt   = isset( $usage['prompt_tokens'] ) ? (int) $usage['prompt_tokens'] : 0;
			$complete = isset( $usage['completion_tokens'] ) ? (int) $usage['completion_tokens'] : 0;

			$provider = isset( $json['provider'] ) && is_string( $json['provider'] ) ? $json['provider'] : '';
			$resolved = isset( $json['model'] ) && is_string( $json['model'] ) ? $json['model'] : $model_id;
			$finish   = isset( $json['choices'][0]['finish_reason'] ) ? (string) $json['choices'][0]['finish_reason'] : '';

			$log(
				sprintf(
					'responded in %.1fs%s - %s prompt + %s completion tokens, %s',
					$elapsed,
					'' !== $provider ? ' via ' . $provider : '',
					number_format( $prompt ),
					number_format( $complete ),
					'length' === $finish
						? 'response was cut off at the model output limit - some fields may be missing'
						: 'finished normally'
				)
			);

			return array(
				'data'          => $parsed,
				'usage'         => array(
					'prompt_tokens'     => $prompt,
					'completion_tokens' => $complete,
					'total_tokens'      => isset( $usage['total_tokens'] ) ? (int) $usage['total_tokens'] : $prompt + $complete,
				),
				'provider'      => $provider,
				'model'         => $resolved,
				'finish_reason' => $finish,
				'elapsed'       => $elapsed,
			);
		}
	}

	/**
	 * Validate a model id against OpenRouter's model catalogue and pull its
	 * pricing / limits. Costs nothing (a GET on the public list).
	 *
	 * @param string $model_id OpenRouter model id, e.g. "google/gemini-2.0-flash-001".
	 * @return array|WP_Error { id, label, input, output, context, max_output } on success.
	 */
	public function test_model( $model_id ) {
		$model_id = trim( (string) $model_id );
		if ( '' === $model_id ) {
			return new WP_Error( 'pxat_no_model', __( 'Enter a model id first.', 'perxel-ai-translate' ) );
		}

		$response = wp_remote_get(
			'https://openrouter.ai/api/v1/models',
			array( 'timeout' => 20 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || empty( $json['data'] ) || ! is_array( $json['data'] ) ) {
			return new WP_Error( 'pxat_model_lookup_failed', __( 'Could not reach OpenRouter to check the model.', 'perxel-ai-translate' ) );
		}

		foreach ( $json['data'] as $model ) {
			if ( ! isset( $model['id'] ) || $model['id'] !== $model_id ) {
				continue;
			}

			$pricing    = isset( $model['pricing'] ) && is_array( $model['pricing'] ) ? $model['pricing'] : array();
			$max_output = 0;
			if ( isset( $model['top_provider']['max_completion_tokens'] ) ) {
				$max_output = (int) $model['top_provider']['max_completion_tokens'];
			}

			return array(
				'id'         => $model_id,
				'label'      => isset( $model['name'] ) ? (string) $model['name'] : $model_id,
				// OpenRouter quotes USD per token; the plugin shows per 1M.
				'input'      => isset( $pricing['prompt'] ) ? (float) $pricing['prompt'] * 1000000 : 0.0,
				'output'     => isset( $pricing['completion'] ) ? (float) $pricing['completion'] * 1000000 : 0.0,
				'context'    => isset( $model['context_length'] ) ? (int) $model['context_length'] : 0,
				'max_output' => $max_output,
			);
		}

		return new WP_Error(
			'pxat_model_unknown',
			sprintf(
				/* translators: %s: model id. */
				__( 'OpenRouter has no model with the id "%s".', 'perxel-ai-translate' ),
				$model_id
			)
		);
	}

	/**
	 * Validates a key against OpenRouter's own key-info endpoint (no completion
	 * call, so it costs nothing).
	 *
	 * @param string $api_key The key to check.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array|WP_Error Key info array ({ label, usage, limit, limit_remaining, is_free_tier }) on success.
	 */
	public function test_api_key( $api_key, $timeout = 20 ) {
		if ( empty( $api_key ) ) {
			return new WP_Error( 'pxat_no_api_key', __( 'Enter an API key first.', 'perxel-ai-translate' ) );
		}

		$response = wp_remote_get(
			'https://openrouter.ai/api/v1/auth/key',
			array(
				'timeout' => (int) $timeout,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$message = isset( $json['error']['message'] ) ? $json['error']['message'] : substr( $raw, 0, 300 );
			/* translators: 1: HTTP status code, 2: error message. */
			return new WP_Error( 'pxat_invalid_key', sprintf( __( 'HTTP %1$d: %2$s', 'perxel-ai-translate' ), $code, $message ) );
		}

		return isset( $json['data'] ) && is_array( $json['data'] ) ? $json['data'] : array();
	}

	/**
	 * The stored API key's credit ceiling, from OpenRouter's key-info endpoint.
	 * A cheap GET, no cost. Returns null when the key has no limit set, or the
	 * lookup fails / times out - callers treat null as "do not gate".
	 *
	 * @return array{limit:float, remaining:float}|null
	 */
	public function key_budget() {
		$key = Settings::api_key();
		if ( '' === trim( $key ) ) {
			return null;
		}

		$data = $this->test_api_key( $key, 8 );
		if ( is_wp_error( $data ) || empty( $data['limit'] ) ) {
			return null;
		}

		$limit     = (float) $data['limit'];
		$remaining = isset( $data['limit_remaining'] ) && null !== $data['limit_remaining']
			? (float) $data['limit_remaining']
			: max( 0.0, $limit - (float) ( $data['usage'] ?? 0 ) );

		return array(
			'limit'     => $limit,
			'remaining' => $remaining,
		);
	}
}

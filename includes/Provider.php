<?php

namespace Perxel_Ai_Translate;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one door to the AI provider. Holds what OpenRouter and Anthropic share
 * (system prompts, batch sizing, token and cost estimates) and hands the actual
 * request to the active Client, chosen by Settings::provider(). Translator,
 * Confirm and Admin call this class only.
 */
class Provider {

	const OPENROUTER = 'openrouter';
	const ANTHROPIC  = 'anthropic';

	// Rough rule of thumb (fine for Latin-script text); real usage always comes
	// back from the API's own `usage` field once a job runs.
	const CHARS_PER_TOKEN = 4;

	// A batched request carries several posts' worth of content, so it gets
	// more time than a single-job request's 90s.
	const BATCH_TIMEOUT = 180;

	// Hard ceiling on how many posts get grouped into one batch request.
	const MAX_BATCH_JOBS = 20;

	// A batch is filled against this fraction of the model's max_output_tokens.
	const BATCH_OUTPUT_SAFETY_FACTOR = 0.5;

	/**
	 * @return string[] Provider id => label.
	 */
	public static function choices() {
		return array(
			self::OPENROUTER => 'OpenRouter',
			self::ANTHROPIC  => 'Anthropic',
		);
	}

	/**
	 * @return Client The client for the provider chosen in Settings.
	 */
	public static function client() {
		return Settings::provider() === self::ANTHROPIC ? new Anthropic() : new OpenRouter();
	}

	/**
	 * @param array    $payload     field_key => source text.
	 * @param string   $source_lang WPML language code.
	 * @param string   $dest_lang   WPML language code.
	 * @param string   $model_id    Model id.
	 * @param callable $log         Optional status callback.
	 * @return array|WP_Error {fields: field_key => translated text, usage: {...}} on success.
	 */
	public static function translate( array $payload, $source_lang, $dest_lang, $model_id, $log = null ) {
		$result = self::client()->send(
			self::build_system_prompt( Settings::get( 'prompt' ), $source_lang, $dest_lang ),
			wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
			$model_id,
			90,
			$log
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'fields' => $result['data'],
			'usage'  => $result['usage'],
		);
	}

	/**
	 * Batched translate: $payload nests several posts' field maps under their
	 * own job_id key in one request.
	 *
	 * @param array    $payload     job_id => {field_key => source text}.
	 * @param string   $source_lang Source WPML language code.
	 * @param string   $dest_lang   Destination WPML language code.
	 * @param string   $model_id    Model id.
	 * @param callable $log         Optional status callback.
	 * @param string   $extra       Extra instructions for this request only, after the saved notes.
	 * @return array|WP_Error {results: job_id => {field_key => translated text}, usage: {...}} on success.
	 */
	public static function translate_batch( array $payload, $source_lang, $dest_lang, $model_id, $log = null, $extra = '' ) {
		$result = self::client()->send(
			self::build_batch_system_prompt( trim( (string) Settings::get( 'prompt' ) . "\n" . $extra ), $source_lang, $dest_lang ),
			wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
			$model_id,
			self::BATCH_TIMEOUT,
			$log
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'results' => $result['data'],
			'usage'   => $result['usage'],
		);
	}

	public static function test_model( $model_id ) {
		return self::client()->test_model( $model_id );
	}

	public static function test_api_key( $api_key, $timeout = 20 ) {
		return self::client()->test_api_key( $api_key, $timeout );
	}

	public static function key_budget() {
		return self::client()->key_budget();
	}

	/**
	 * @param int $max_output_tokens The model's completion-token ceiling (Settings::model()['max_output']).
	 * @return int Token budget one batched request should stay under.
	 */
	public static function get_batch_output_budget( $max_output_tokens ) {
		$max_output_tokens = (int) $max_output_tokens > 0 ? (int) $max_output_tokens : PXAT_DEFAULT_MAX_OUTPUT;
		return (int) floor( $max_output_tokens * self::BATCH_OUTPUT_SAFETY_FACTOR );
	}

	/**
	 * Pre-flight token estimate for one job, mirroring what translate() sends.
	 *
	 * @param array $payload             field_key => source text.
	 * @param int   $system_prompt_chars mb_strlen() of the exact system prompt.
	 * @return array {prompt_tokens, completion_tokens}
	 */
	public static function estimate_job_tokens( array $payload, $system_prompt_chars ) {
		$user_chars = mb_strlen( wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ) );

		return array(
			'prompt_tokens'     => (int) ceil( ( $system_prompt_chars + $user_chars ) / self::CHARS_PER_TOKEN ),
			'completion_tokens' => (int) ceil( $user_chars / self::CHARS_PER_TOKEN ),
		);
	}

	/**
	 * @param int   $prompt_tokens     Prompt token count.
	 * @param int   $completion_tokens Completion token count.
	 * @param float $input_rate        USD per 1M prompt tokens.
	 * @param float $output_rate       USD per 1M completion tokens.
	 * @return float USD cost.
	 */
	public static function estimate_cost( $prompt_tokens, $completion_tokens, $input_rate, $output_rate ) {
		return ( $prompt_tokens / 1000000 ) * (float) $input_rate + ( $completion_tokens / 1000000 ) * (float) $output_rate;
	}

	/**
	 * @param string $user_prompt Extra instructions appended to the system prompt.
	 * @param string $source_lang Source language code.
	 * @param string $dest_lang   Destination language code.
	 * @return string
	 */
	public static function build_system_prompt( $user_prompt, $source_lang, $dest_lang ) {
		$system = 'You are a professional translator. Translate the values of the JSON object provided by the '
			. "user from \"{$source_lang}\" to \"{$dest_lang}\". Keep the exact same JSON keys. Some values contain "
			. 'HTML tags and page-builder shortcodes (e.g. [vc_row], [vc_column][/vc_column]); preserve '
			. 'all tags, shortcodes and their attributes exactly as-is, only translate the human-readable text '
			. 'content between/inside them. Keep %%placeholders%% (e.g. %%sitename%%) exactly as they are. '
			. 'Translate every title and heading, including ones written in capitals: never return a text unchanged unless it is only a brand or proper name, or already in the target language. '
			. 'Return ONLY a single JSON object with the same keys as the input and '
			. 'translated string values, no extra commentary, no markdown code fences.';

		if ( ! empty( $user_prompt ) ) {
			$system .= "\n\nAdditional instructions:\n" . $user_prompt;
		}

		return $system;
	}

	/**
	 * Same contract as build_system_prompt(), one level deeper: the user message
	 * is job_id => {field_key: text} for several posts at once.
	 *
	 * @param string $user_prompt Extra instructions appended to the system prompt.
	 * @param string $source_lang Source language code.
	 * @param string $dest_lang   Destination language code.
	 * @return string
	 */
	public static function build_batch_system_prompt( $user_prompt, $source_lang, $dest_lang ) {
		$system = 'You are a professional translator. You will receive a JSON object mapping several item IDs to '
			. "field objects. For every item, translate the values of its field object from \"{$source_lang}\" to "
			. '"' . $dest_lang . '". Keep the exact same item IDs, and the exact same field keys within each item. '
			. 'Some values contain HTML tags and page-builder shortcodes (e.g. [vc_row], '
			. '[vc_column][/vc_column]); preserve all tags, shortcodes and their attributes exactly as-is, only '
			. 'translate the human-readable text content between/inside them. Keep %%placeholders%% (e.g. %%sitename%%) '
			. 'exactly as they are. Translate every title and heading, including ones written in capitals: never return a '
			. 'text unchanged unless it is only a brand or proper name, or already in the target language. Return ONLY a single JSON object '
			. 'with the same item IDs, each mapped to an object with the same field keys and translated string '
			. 'values, no extra commentary, no markdown code fences.';

		if ( ! empty( $user_prompt ) ) {
			$system .= "\n\nAdditional instructions:\n" . $user_prompt;
		}

		return $system;
	}
}

<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What every AI provider (OpenRouter, Anthropic) has to offer. Provider holds
 * everything shared - prompts, batching, token and cost estimates - and calls
 * the active client for the actual request, so nothing else branches on the
 * provider. Clients never throw: failures come back as WP_Error.
 */
interface Client {

	/**
	 * @return string Provider id (Provider::OPENROUTER or Provider::ANTHROPIC).
	 */
	public function id();

	/**
	 * @return string Human-readable provider name.
	 */
	public function label();

	/**
	 * One request: a system prompt and a JSON user message in, a decoded JSON
	 * object out.
	 *
	 * @param string        $system   System prompt.
	 * @param string        $user     User message (the JSON payload).
	 * @param string        $model_id Model id.
	 * @param int           $timeout  Request timeout in seconds.
	 * @param callable|null $log      Optional status callback.
	 * @return array|\WP_Error {data, usage {prompt_tokens, completion_tokens, total_tokens}, provider, model, finish_reason, elapsed}
	 */
	public function send( $system, $user, $model_id, $timeout, $log = null );

	/**
	 * Check a model id and read its limits (and prices, where the provider has them). Free.
	 *
	 * @param string $model_id Model id.
	 * @return array|\WP_Error {id, label, input, output, context, max_output}
	 */
	public function test_model( $model_id );

	/**
	 * Check an API key. Free.
	 *
	 * @param string $api_key Key to check.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array|\WP_Error Key info (may carry limit / usage / limit_remaining), empty when the provider reports none.
	 */
	public function test_api_key( $api_key, $timeout = 20 );

	/**
	 * Credit ceiling of the stored key, or null when unknown / unlimited.
	 *
	 * @return array{limit:float, remaining:float}|null
	 */
	public function key_budget();
}

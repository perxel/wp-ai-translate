<?php
/**
 * Plugin Name: PXAT test stub provider (dev only)
 * Description: Plan 009 tests. Answers OpenRouter's chat-completions and key-info requests with
 * canned data, so the checks spend nothing. Copied into mu-plugins by tests/local-run.sh for the
 * block and removed in its teardown. Never shipped (tests/ is in .distignore).
 *
 * Switches (option `pxat_test_stub`, an array): sleep (s per call), price (USD per post, needs the
 * model rates 1/1 per 1M: prompt tokens = price * 1e6), fail_next (answer 429 to that many calls),
 * credit (null: the key reports no limit; a number: limit_remaining), no_cron (WP-Cron runs no
 * event and pxat_bg_spawn_cron is off), time_box (pxat_bg_time_box).
 * Each answered call adds a row `pxat_test_call_<uniq>` = the post title (atomic, safe across
 * processes), so a test counts model calls per post.
 * A post with the meta `_pxat_test_noedit` can't be edited by anyone but administrators.
 *
 * @package Perxel_AI_Translate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return array The stub's switches.
 */
function pxat_test_stub() {
	$s = get_option( 'pxat_test_stub', array() );
	return ( is_array( $s ) ? $s : array() ) + array(
		'sleep'     => 0,
		'price'     => 0.0001,
		'fail_next' => 0,
		'credit'    => null,
		'no_cron'   => false,
		'time_box'  => 0,
	);
}

/**
 * Prefix every string of a (nested) array with "[<lang>] ".
 *
 * @param mixed  $value Value.
 * @param string $lang  Language code.
 * @return mixed
 */
function pxat_test_translate( $value, $lang ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $k => $v ) {
			$value[ $k ] = pxat_test_translate( $v, $lang );
		}
		return $value;
	}
	return is_string( $value ) && '' !== trim( $value ) ? '[' . $lang . '] ' . $value : $value;
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 0 === strpos( $url, 'https://openrouter.ai/api/v1/auth/key' ) ) {
			$credit = pxat_test_stub()['credit'];
			$data   = null === $credit
				? array(
					'label'           => 'stub',
					'usage'           => 0,
					'limit'           => null,
					'limit_remaining' => null,
				)
				: array(
					'label'           => 'stub',
					'usage'           => 10 - (float) $credit,
					'limit'           => 10,
					'limit_remaining' => (float) $credit,
				);
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( array( 'data' => $data ) ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		}
		if ( 'https://openrouter.ai/api/v1/chat/completions' !== $url ) {
			return $pre;
		}

		$s = pxat_test_stub();
		if ( $s['sleep'] > 0 ) {
			sleep( (int) $s['sleep'] );
		}
		if ( $s['fail_next'] > 0 ) {
			$s['fail_next'] = (int) $s['fail_next'] - 1;
			update_option( 'pxat_test_stub', $s, false );
			return array(
				'headers'  => array(),
				'body'     => '{"error":{"message":"Rate limited (stub)"}}',
				'response' => array(
					'code'    => 429,
					'message' => 'Too Many Requests',
				),
				'cookies'  => array(),
			);
		}

		$body   = json_decode( (string) $args['body'], true );
		$system = (string) $body['messages'][0]['content'];
		$user   = json_decode( (string) $body['messages'][1]['content'], true );
		$batch  = false !== strpos( $system, 'several item IDs' );
		$lang   = preg_match( '/ to "([a-z-]+)"/i', $system, $m ) ? $m[1] : 'xx';

		$jobs = $batch ? $user : array( $user );
		foreach ( $jobs as $job ) {
			$title = is_array( $job ) && isset( $job['post_title'] ) ? (string) $job['post_title'] : '(no title)';
			add_option( 'pxat_test_call_' . str_replace( '.', '', uniqid( '', true ) ), $title, '', false );
		}

		$tokens = (int) round( (float) $s['price'] * 1000000 * count( $jobs ) );
		$reply  = array(
			'id'      => 'stub',
			'model'   => (string) $body['model'],
			'choices' => array(
				array(
					'message'       => array(
						'role'    => 'assistant',
						'content' => wp_json_encode( pxat_test_translate( $user, $lang ), JSON_UNESCAPED_UNICODE ),
					),
					'finish_reason' => 'stop',
				),
			),
			'usage'   => array(
				'prompt_tokens'     => $tokens,
				'completion_tokens' => 0,
				'total_tokens'      => $tokens,
			),
		);
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $reply ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	},
	10,
	3
);

add_filter(
	'pre_get_ready_cron_jobs',
	static function ( $pre ) {
		return pxat_test_stub()['no_cron'] ? array() : $pre;
	}
);
add_filter(
	'pxat_bg_spawn_cron',
	static function ( $spawn ) {
		return pxat_test_stub()['no_cron'] ? false : $spawn;
	}
);
add_filter(
	'pxat_bg_time_box',
	static function ( $box ) {
		$t = (int) pxat_test_stub()['time_box'];
		return $t > 0 ? $t : $box;
	}
);
add_filter(
	'map_meta_cap',
	static function ( $caps, $cap, $user_id, $args ) {
		if ( 'edit_post' === $cap && ! empty( $args[0] ) && get_post_meta( (int) $args[0], '_pxat_test_noedit', true ) && ! user_can( $user_id, 'manage_options' ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	},
	10,
	4
);

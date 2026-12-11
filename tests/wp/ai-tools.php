<?php
/**
 * Plan 009 checks (dev only, not shipped): the Perxel WP MCP tools and the background runner,
 * on a WPML site with tests/wp/stub-provider.php in mu-plugins (no real model call).
 *
 *   wp eval-file tests/wp/ai-tools.php <phase> --user=<administrator>
 *
 * Phases: c1 c2 c3 c4 c5 c6 c7 c8 c9 c10 c12 c13 c14 (self-contained checks), prep_mcp, prep11,
 * tick11, claim11, verify11, prep12, tick12, verify12, prep15, verify15, verify_real, cleanup.
 * tests/local-run.sh runs them in order. Each check prints "ok N ..." or "FAIL N ...".
 *
 * @package Perxel_AI_Translate
 */

use Perxel_Ai_Translate\Ai_Tools;
use Perxel_Ai_Translate\Background;
use Perxel_Ai_Translate\Confirm;
use Perxel_Ai_Translate\Runs;
use Perxel_Ai_Translate\Settings;
use Perxel_Ai_Translate\Wpml;

// phpcs:disable -- test script, not shipped.

$GLOBALS['pxat_t_fail'] = 0;

function pxat_t_ok( $n, $label, $cond, $detail = '' ) {
	if ( ! $cond ) {
		++$GLOBALS['pxat_t_fail'];
	}
	echo ( $cond ? 'ok ' : 'FAIL ' ) . $n . ' ' . $label . ( $cond || '' === $detail ? '' : ' - ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) ) . "\n";
}

function pxat_t_admin() {
	return (int) get_user_by( 'login', 'pxat-009-admin' )->ID;
}

function pxat_t_editor() {
	return (int) get_user_by( 'login', 'editor' )->ID;
}

/**
 * A tool call through Perxel WP MCP, as a user.
 */
function pxat_t_call( $tool, $in, $user = 0 ) {
	wp_set_current_user( $user ? $user : pxat_t_admin() );
	return \Perxel_Wp_Mcp\Tools::call( $tool, $in, 'test' );
}

function pxat_t_err( $r ) {
	return is_wp_error( $r ) ? $r->get_error_message() : wp_json_encode( $r );
}

function pxat_t_stub( array $set = array() ) {
	update_option( 'pxat_test_stub', array_merge( array( 'no_cron' => true ), $set ), false );
}

function pxat_t_calls( $title = null ) {
	global $wpdb;
	if ( null === $title ) {
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'pxat\\_test\\_call\\_%'" );
	}
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'pxat\\_test\\_call\\_%%' AND option_value = %s", $title ) );
}

function pxat_t_clear_calls() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'pxat\\_test\\_call\\_%'" );
	wp_cache_flush();
}

function pxat_t_content( $label ) {
	return "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Heading of {$label}</h3>\n<!-- /wp:heading -->\n\n"
		. "<!-- wp:paragraph -->\n<p>A <strong>bold</strong> word and a <a href=\"https://example.com/\">link</a> in {$label}.</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:button {\"backgroundColor\":\"black\",\"className\":\"pxat-test-button\"} -->\n<div class=\"wp-block-button pxat-test-button\"><a class=\"wp-block-button__link has-black-background-color has-background wp-element-button\">Click {$label}</a></div>\n<!-- /wp:button -->";
}

/**
 * Draft posts titled "pxat-test <label> <i>", in the default language.
 *
 * @return int[]
 */
function pxat_t_posts( $n, $label, $type = 'page' ) {
	wp_set_current_user( pxat_t_admin() );
	$ids = array();
	for ( $i = 1; $i <= $n; $i++ ) {
		$title = "pxat-test {$label} {$i}";
		$id    = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => pxat_t_content( "{$label} {$i}" ),
			)
		);
		if ( Wpml::get_post_language( $id ) !== Wpml::get_default_language() ) {
			do_action(
				'wpml_set_element_language_details',
				array(
					'element_id'    => $id,
					'element_type'  => 'post_' . $type,
					'trid'          => false,
					'language_code' => Wpml::get_default_language(),
				)
			);
		}
		$ids[] = (int) $id;
	}
	return $ids;
}

/**
 * A translation made by hand (no PAT history).
 */
function pxat_t_manual_translation( $source_id, $lang ) {
	$src  = get_post( $source_id );
	$id   = wp_insert_post(
		array(
			'post_type'    => $src->post_type,
			'post_status'  => 'draft',
			'post_title'   => '[manual] ' . $src->post_title,
			'post_content' => $src->post_content,
		)
	);
	$trid = Wpml::get_element_trid( $source_id, $src->post_type );
	Wpml::set_element_language_details( $id, $src->post_type, $trid, $lang, Wpml::get_default_language() );
	return (int) $id;
}

/**
 * Tick until the run is no longer moving.
 *
 * @return string[] Each tick's answer.
 */
function pxat_t_drive( $run_id, $max = 30 ) {
	$out = array();
	for ( $i = 0; $i < $max; $i++ ) {
		$r     = Background::tick( $run_id );
		$out[] = $r;
		if ( ! in_array( $r, array( 'more', 'yielded', 'locked' ), true ) ) {
			break;
		}
	}
	return $out;
}

function pxat_t_start( $ids, $max_cost = 1.0, $extra = array(), $user = 0 ) {
	return pxat_t_call(
		'translate_posts',
		array_merge(
			array(
				'post_ids'  => $ids,
				'languages' => array( 'vi' ),
				'max_cost'  => $max_cost,
			),
			$extra
		),
		$user
	);
}

function pxat_t_dest( $source_id, $lang = 'vi' ) {
	$id = Wpml::get_object_id( $source_id, get_post_type( $source_id ), $lang, false );
	return $id && (int) $id !== (int) $source_id ? get_post( $id ) : null;
}

function pxat_t_cfg( $lang = 'vi' ) {
	return array(
		'source_lang'  => Wpml::get_default_language(),
		'dest_lang'    => $lang,
		'data_mode'    => 'full',
		'custom_types' => array(),
		'batched'      => false,
	);
}

// ------------------------------------------------------------------------------------------

$pxat_phase = isset( $args[0] ) ? (string) $args[0] : '';
Wpml::switch_language( Wpml::get_default_language() );
if ( 'cleanup' !== $pxat_phase ) {
	update_option( 'pxwm_abilities', array( 'translate_posts' => true ) );
}
if ( ! in_array( $pxat_phase, array( 'tick11', 'claim11', 'tick12', 'verify11', 'verify12', 'verify15', 'verify_real', 'cleanup', 'prep_real' ), true ) ) {
	pxat_t_stub();
	pxat_t_clear_calls();
	Settings::update( array( 'batched' => false ) );
}

switch ( $pxat_phase ) {

	case 'c1':
		$r = new \Perxel_Wp_Mcp\Registry();
		add_filter( 'pxat_wp_mcp_api_version', '__return_zero' );
		Ai_Tools::register( $r );
		pxat_t_ok( 1, 'module API version treated as 0: no tool registered, no fatal', array() === $r->tools(), array_keys( $r->tools() ) );
		pxat_t_ok( 1, 'and the Settings notice says why', false !== strpos( Ai_Tools::notice(), 'module API 1' ), Ai_Tools::notice() );
		remove_filter( 'pxat_wp_mcp_api_version', '__return_zero' );
		pxat_t_ok( 1, 'with API 1 there is no notice', '' === Ai_Tools::notice() );
		break;

	case 'c2':
		$defs = \Perxel_Wp_Mcp\Tools::definitions();
		$ours = array_filter(
			$defs,
			static function ( $d ) {
				return 'translate' === $d['group'];
			}
		);
		pxat_t_ok( 2, 'the 8 tools are registered in group translate', 8 === count( $ours ), array_keys( $ours ) );
		$groups = \Perxel_Wp_Mcp\Tools::groups();
		$prev   = isset( $groups['languages'] ) ? 'languages' : 'seo'; // Perxel WP MCP's Languages group (plan 008) sits right after SEO.
		pxat_t_ok( 2, "group \"Translation\" right after {$prev}", isset( $groups['translate'] ) && 'Translation' === $groups['translate'] && array_search( 'translate', array_keys( $groups ), true ) === array_search( $prev, array_keys( $groups ), true ) + 1, $groups );
		$caps = array();
		foreach ( $ours as $name => $d ) {
			$caps[ $name ] = $d['cap'];
		}
		pxat_t_ok(
			2,
			'caps: 3 reads edit_posts, 5 run tools manage_options',
			'edit_posts' === $caps['translation_languages'] && 'edit_posts' === $caps['translation_status'] && 'edit_posts' === $caps['estimate_translation']
				&& 'manage_options' === $caps['translate_posts'] && 'manage_options' === $caps['get_translation_run'] && 'manage_options' === $caps['list_translation_runs']
				&& 'manage_options' === $caps['cancel_translation_run'] && 'manage_options' === $caps['resume_translation_run'],
			$caps
		);
		pxat_t_ok( 2, 'translate_posts is off by default, the rest on', false === $ours['translate_posts']['default'] && 7 === count( array_filter( wp_list_pluck( $ours, 'default' ) ) ) );
		pxat_t_ok( 2, 'module perxel-ai-translate', array( 'perxel-ai-translate' ) === array_values( array_unique( wp_list_pluck( $ours, 'module' ) ) ) );
		break;

	case 'prep_mcp':
		$ids = pxat_t_posts( 3, 'mcp' );
		update_post_meta( $ids[1], '_pxat_test_noedit', 1 );
		pxat_t_manual_translation( $ids[2], 'vi' ); // A post that has a translation (the short-address checks).
		echo wp_json_encode(
			array(
				'post'       => $ids[0],
				'noedit'     => $ids[1],
				'translated' => $ids[2],
			)
		) . "\n";
		break;

	case 'prep_real':
		echo 'post ' . pxat_t_posts( 1, 'real' )[0] . "\n";
		break;

	case 'c3':
		$a = pxat_t_call( 'translation_languages', array() );
		pxat_t_ok( 3, 'translation_languages: default en', ! is_wp_error( $a ) && 'en' === $a['default_language'], pxat_t_err( $a ) );
		pxat_t_ok( 3, 'vi active', ! is_wp_error( $a ) && in_array( 'vi', wp_list_pluck( $a['languages'], 'code' ), true ) );
		pxat_t_ok( 3, 'model and key present, admin sees the credit field', ! is_wp_error( $a ) && '' !== $a['model']['id'] && true === $a['key_set'] && array_key_exists( 'credit', $a ) );
		$e = pxat_t_call( 'translation_languages', array(), pxat_t_editor() );
		pxat_t_ok( 3, 'an Editor sees no credit figure', ! is_wp_error( $e ) && ! array_key_exists( 'credit', $e ), pxat_t_err( $e ) );

		// pat_run basis.
		$ids = pxat_t_posts( 3, 'c3' );
		$s   = pxat_t_call( 'translation_status', array( 'posts' => $ids ) );
		$st  = is_wp_error( $s ) ? array() : array_map(
			static function ( $p ) {
				return $p['languages']['vi']['state'] . '/' . $p['languages']['en']['state'];
			},
			$s['posts']
		);
		pxat_t_ok( 3, 'three new posts: vi missing, en source', array( 'missing/source', 'missing/source', 'missing/source' ) === $st, $st ? $st : pxat_t_err( $s ) );
		$run = pxat_t_start( $ids );
		foreach ( is_wp_error( $run ) ? array() : $run['runs'] as $r ) {
			pxat_t_drive( $r['run_id'] );
		}
		$s  = pxat_t_call( 'translation_status', array( 'posts' => $ids ) );
		$st = is_wp_error( $s ) ? array() : array_map(
			static function ( $p ) {
				return $p['languages']['vi']['state'] . '/' . $p['languages']['vi']['basis'];
			},
			$s['posts']
		);
		pxat_t_ok( 3, 'after a run: translated (basis pat_run)', array( 'translated/pat_run', 'translated/pat_run', 'translated/pat_run' ) === $st, $st ? $st : pxat_t_err( $s ) );
		sleep( 2 );
		wp_update_post(
			array(
				'ID'         => $ids[0],
				'post_title' => 'pxat-test c3 1 edited',
			)
		);
		$s = pxat_t_call( 'translation_status', array( 'post' => $ids[0] ) );
		pxat_t_ok( 3, 'source edited after: outdated (pat_run)', ! is_wp_error( $s ) && 'outdated' === $s['posts'][0]['languages']['vi']['state'] && 'pat_run' === $s['posts'][0]['languages']['vi']['basis'], pxat_t_err( $s ) );

		// post_dates basis.
		$p  = pxat_t_posts( 1, 'c3 manual' )[0];
		$tr = pxat_t_manual_translation( $p, 'vi' );
		$s  = pxat_t_call( 'translation_status', array( 'post' => $p ) );
		pxat_t_ok( 3, 'a hand-made translation: translated (basis post_dates)', ! is_wp_error( $s ) && 'translated' === $s['posts'][0]['languages']['vi']['state'] && 'post_dates' === $s['posts'][0]['languages']['vi']['basis'] && $tr === $s['posts'][0]['languages']['vi']['id'], pxat_t_err( $s ) );
		sleep( 2 );
		wp_update_post(
			array(
				'ID'           => $p,
				'post_excerpt' => 'changed',
			)
		);
		$s = pxat_t_call( 'translation_status', array( 'post' => $p ) );
		pxat_t_ok( 3, 'source edited after: outdated (post_dates)', ! is_wp_error( $s ) && 'outdated' === $s['posts'][0]['languages']['vi']['state'], pxat_t_err( $s ) );

		update_post_meta( $p, '_pxat_test_noedit', 1 );
		$s = pxat_t_call( 'translation_status', array( 'post' => $p ), pxat_t_editor() );
		pxat_t_ok( 3, 'an Editor can\'t read a post they can\'t edit', is_wp_error( $s ), pxat_t_err( $s ) );
		$s = pxat_t_call( 'translation_status', array( 'post_type' => 'page', 'limit' => 5 ) );
		pxat_t_ok( 3, 'post_type + limit lists the newest pages', ! is_wp_error( $s ) && count( $s['posts'] ) >= 1 && count( $s['posts'] ) <= 5, pxat_t_err( $s ) );
		break;

	case 'c4':
		$ids    = pxat_t_posts( 3, 'c4' );
		$before = Runs::count_runs();
		$e      = pxat_t_call(
			'estimate_translation',
			array(
				'post_ids'  => $ids,
				'languages' => array( 'vi' ),
			)
		);
		$plan   = Confirm::build_plan( $ids, 'page', pxat_t_cfg() );
		pxat_t_ok( 4, 'estimate total = Confirm::build_plan() total', ! is_wp_error( $e ) && abs( $e['total']['cost_usd'] - round( $plan['total_cost_usd'], 6 ) ) < 1e-9 && $e['total']['tokens'] === $plan['total_tokens'] && 3 === $e['total']['posts'], is_wp_error( $e ) ? pxat_t_err( $e ) : array( $e['total'], $plan['total_cost_usd'], $plan['total_tokens'] ) );
		pxat_t_ok( 4, 'per post rows say translate', ! is_wp_error( $e ) && array( 'translate', 'translate', 'translate' ) === wp_list_pluck( $e['posts'], 'state' ) );
		pxat_t_ok( 4, 'no model call, no run row', 0 === pxat_t_calls() && Runs::count_runs() === $before );
		break;

	case 'c5':
		$ids    = pxat_t_posts( 2, 'c5' );
		$before = Runs::count_runs();
		$cases  = array(
			'missing max_cost'                   => array( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi' ) ) ),
			'max_cost below the estimate'        => array( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi' ), 'max_cost' => 0.0000001 ) ),
			'unknown language'                   => array( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'xx' ), 'max_cost' => 1 ) ),
			'default language'                   => array( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'en' ), 'max_cost' => 1 ) ),
			'a post that does not exist'         => array( 'translate_posts', array( 'post_ids' => array( 99999999 ), 'languages' => array( 'vi' ), 'max_cost' => 1 ) ),
			'more than 50 ids'                   => array( 'translate_posts', array( 'post_ids' => range( 1, 51 ), 'languages' => array( 'vi' ), 'max_cost' => 1 ) ),
			'more than 5 languages'              => array( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi', 'vi', 'vi', 'vi', 'vi', 'vi' ), 'max_cost' => 1 ) ),
			'max_cost above the 25 USD ceiling'  => array( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi' ), 'max_cost' => 26 ) ),
		);
		foreach ( $cases as $label => $c ) {
			$r = pxat_t_call( $c[0], $c[1] );
			pxat_t_ok( 5, 'refused: ' . $label, is_wp_error( $r ), pxat_t_err( $r ) );
			if ( is_wp_error( $r ) ) {
				echo '   words: ' . $r->get_error_message() . "\n";
			}
		}
		$r = pxat_t_call( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi' ), 'max_cost' => 0.0000001 ) );
		pxat_t_ok( 5, 'the max_cost refusal gives the estimate', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'The estimate is $' ) );

		pxat_t_stub( array( 'credit' => 0.0000001 ) );
		$r = pxat_t_call( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi' ), 'max_cost' => 1 ) );
		pxat_t_ok( 5, 'refused: key credit below the estimate', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'credit' ), pxat_t_err( $r ) );
		pxat_t_stub();

		$hide = static function ( $value, $key = '' ) {
			return 'hidden_languages' === $key ? array( 'vi' ) : $value;
		};
		add_filter( 'wpml_setting', $hide, 999, 2 );
		$r = pxat_t_call( 'translate_posts', array( 'post_ids' => $ids, 'languages' => array( 'vi' ), 'max_cost' => 1 ) );
		remove_filter( 'wpml_setting', $hide, 999 );
		pxat_t_ok( 5, 'refused: a hidden language', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'hidden' ), pxat_t_err( $r ) );

		$att = wp_insert_post(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'pxat-test c5 attachment',
			)
		);
		$r   = pxat_t_call( 'translate_posts', array( 'post_ids' => array( $att ), 'languages' => array( 'vi' ), 'max_cost' => 1 ) );
		pxat_t_ok( 5, 'refused: a post type WPML does not translate', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'translate' ), pxat_t_err( $r ) );
		wp_delete_post( $att, true );
		pxat_t_ok( 5, 'nothing was created by the refusals', Runs::count_runs() === $before && 0 === pxat_t_calls() );

		// Already waiting in another run.
		$first = pxat_t_start( array( $ids[0] ) );
		$r     = pxat_t_start( array( $ids[0] ) );
		pxat_t_ok( 5, 'refused: a post already waiting in another run (named)', ! is_wp_error( $first ) && is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'run #' . $first['runs'][0]['run_id'] ), pxat_t_err( $r ) );
		if ( ! is_wp_error( $first ) ) {
			Background::cancel( $first['runs'][0]['run_id'] );
		}

		// Existing translations.
		$tr = pxat_t_manual_translation( $ids[0], 'vi' );
		$r  = pxat_t_start( $ids );
		pxat_t_ok( 5, 'overwrite false: the translated post is listed in skipped, the other one runs', ! is_wp_error( $r ) && 1 === count( $r['skipped'] ) && $ids[0] === $r['skipped'][0]['id'] && 1 === $r['runs'][0]['posts'], pxat_t_err( $r ) );
		if ( ! is_wp_error( $r ) ) {
			Background::cancel( $r['runs'][0]['run_id'] );
		}
		$r = pxat_t_start( array( $ids[0] ) );
		pxat_t_ok( 5, 'overwrite false and nothing left: refused in words', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'already has a vi translation' ), pxat_t_err( $r ) );
		break;

	case 'c6':
		$pages  = pxat_t_posts( 2, 'c6' );
		$posts  = pxat_t_posts( 1, 'c6 post', 'post' );
		$t0     = microtime( true );
		$r      = pxat_t_start( array_merge( $pages, $posts ), 0.5 );
		$ms     = (int) ( ( microtime( true ) - $t0 ) * 1000 );
		pxat_t_ok( 6, "translate_posts returns at once ({$ms} ms < 3000)", ! is_wp_error( $r ) && $ms < 3000, pxat_t_err( $r ) );
		if ( is_wp_error( $r ) ) {
			break;
		}
		pxat_t_ok( 6, 'two runs (page and post), status running', 2 === count( $r['runs'] ) && array( 'running', 'running' ) === wp_list_pluck( $r['runs'], 'status' ) );
		pxat_t_ok( 6, 'zero model calls', 0 === pxat_t_calls() );
		$sched = true;
		$cap   = 0.0;
		$rows  = true;
		foreach ( $r['runs'] as $run ) {
			$sched = $sched && (bool) wp_next_scheduled( 'pxat_bg_tick', array( $run['run_id'] ) );
			$row   = Runs::get( $run['run_id'] );
			$rows  = $rows && 'ai' === $row['origin'] && abs( $row['max_cost'] - $run['cap_usd'] ) < 1e-6;
			$cap  += $row['max_cost'];
		}
		pxat_t_ok( 6, 'a pxat_bg_tick is scheduled for each run', $sched );
		pxat_t_ok( 6, 'run rows: origin ai, max_cost = the cap', $rows );
		pxat_t_ok( 6, 'the caps sum to max_cost', abs( $cap - 0.5 ) < 1e-6, $cap );
		pxat_t_ok( 6, 'changes line', 0 === strpos( $r['changes'][0], 'Started translation run #' ) && false !== strpos( $r['changes'][0], 'stops at $' ), $r['changes'] );
		$audit = \Perxel_Wp_Mcp\Audit::recent( 0, 5 );
		$found = false;
		foreach ( $audit as $row ) {
			$found = $found || ( 'translate_posts' === $row['tool'] && $row['changes'] === $r['changes'] );
		}
		pxat_t_ok( 6, 'a Perxel WP MCP audit row with the changes', $found );
		foreach ( $r['runs'] as $run ) {
			Background::cancel( $run['run_id'] );
		}
		break;

	case 'c7':
		foreach ( array( false, true ) as $batched ) {
			$tag = $batched ? 'batched' : 'unbatched';
			Settings::update( array( 'batched' => $batched ) );
			pxat_t_clear_calls();
			$ids = pxat_t_posts( 5, "c7 {$tag}" );
			$r   = pxat_t_start( $ids );
			if ( is_wp_error( $r ) ) {
				pxat_t_ok( 7, "{$tag}: started", false, pxat_t_err( $r ) );
				continue;
			}
			$run_id = $r['runs'][0]['run_id'];
			pxat_t_ok( 7, "{$tag}: the run is " . ( $batched ? 'batched' : 'one post per request' ), Runs::get( $run_id )['batched'] === $batched );
			$ticks = pxat_t_drive( $run_id );
			pxat_t_ok( 7, "{$tag}: ticks drive it to done (" . implode( ',', $ticks ) . ')', 'done' === end( $ticks ) && 'done' === Runs::get( $run_id )['status'] );
			$once = true;
			$same = true;
			$lang = true;
			foreach ( $ids as $i => $id ) {
				$once = $once && 1 === pxat_t_calls( get_the_title( $id ) );
				$dest = pxat_t_dest( $id );
				$lang = $lang && $dest && 'draft' === $dest->post_status && 'vi' === Wpml::get_post_language( $dest->ID );
				$same = $same && $dest && str_replace( '[vi] ', '', $dest->post_content ) === get_post( $id )->post_content && false !== strpos( $dest->post_content, '[vi] ' );
			}
			pxat_t_ok( 7, "{$tag}: each post translated exactly once", $once, pxat_t_calls() . ' calls' );
			pxat_t_ok( 7, "{$tag}: drafts in vi", $lang );
			pxat_t_ok( 7, "{$tag}: block markup byte-identical outside the text", $same );
			$g = pxat_t_call( 'get_translation_run', array( 'run_id' => $run_id ) );
			pxat_t_ok( 7, "{$tag}: get_translation_run: done, 5 done, cost the stub reported", ! is_wp_error( $g ) && 'done' === $g['status'] && 5 === $g['counts']['done'] && abs( $g['cost_usd'] - 0.0005 ) < 1e-6 && 5 === count( $g['items'] ), is_wp_error( $g ) ? pxat_t_err( $g ) : array( $g['status'], $g['counts'], $g['cost_usd'] ) );
			$tail = is_wp_error( $g ) ? '' : implode( "\n", $g['log_tail'] );
			pxat_t_ok( 7, "{$tag}: log tail present, without post text", '' !== $tail && false === strpos( $tail, 'bold' ) && false === strpos( $tail, 'Heading of' ) );
			pxat_t_ok( 7, "{$tag}: no tick left scheduled", ! wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ) );
		}
		break;

	case 'c8':
		pxat_t_stub(
			array(
				'sleep'    => 2,
				'time_box' => 3,
			)
		);
		$ids    = pxat_t_posts( 3, 'c8' );
		$r      = pxat_t_start( $ids );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		$first  = Background::tick( $run_id );
		$done   = Runs::counts( $run_id )['done'];
		pxat_t_ok( 8, "time box 3 s, 2 s per call: the first tick did {$done} item(s) and said {$first}", 'more' === $first && $done >= 1 && $done <= 2 );
		pxat_t_ok( 8, 'and rescheduled itself', (bool) wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ) );
		$ticks = pxat_t_drive( $run_id );
		pxat_t_ok( 8, 'the next ticks finish it (' . implode( ',', $ticks ) . ')', 'done' === Runs::get( $run_id )['status'] && 3 === Runs::counts( $run_id )['done'] );
		break;

	case 'c9':
		pxat_t_stub( array( 'price' => 0.10 ) );
		$ids    = pxat_t_posts( 6, 'c9' );
		$r      = pxat_t_start( $ids, 0.25 );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		pxat_t_ok( 9, 'started with max_cost 0.25', $run_id > 0, pxat_t_err( $r ) );
		$ticks = pxat_t_drive( $run_id );
		$run   = Runs::get( $run_id );
		$c     = Runs::counts( $run_id );
		pxat_t_ok( 9, 'the run stops by itself: stopped, stop_reason max_cost (' . implode( ',', $ticks ) . ')', 'stopped' === $run['status'] && 'max_cost' === $run['stop_reason'] && in_array( 'capped', $ticks, true ) );
		pxat_t_ok( 9, sprintf( 'cost $%.2f <= cap + one chunk ($0.35), done %d, skipped %d', $c['cost_usd'], $c['done'], $c['skipped'] ), $c['cost_usd'] <= 0.35 + 1e-9 && $c['skipped'] >= 1 && $c['done'] + $c['skipped'] === 6 );
		$words = '';
		foreach ( Runs::items( $run_id ) as $item ) {
			if ( 'skipped' === $item['status'] ) {
				$words = (string) $item['error_message'];
			}
		}
		pxat_t_ok( 9, 'the rest skipped with the words', 0 === strpos( $words, 'Stopped: cost limit reached ($' ), $words );
		$g = pxat_t_call( 'get_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_ok( 9, 'get_translation_run says so', ! is_wp_error( $g ) && 'stopped' === $g['status'] && 'max_cost' === $g['stop_reason'] && '' !== $g['stopped_why'] && 0.25 === (float) $g['cap_usd'] );
		pxat_t_ok( 9, 'no tick left scheduled', ! wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ) );
		break;

	case 'c10':
		$ids    = pxat_t_posts( 3, 'c10' );
		$r      = pxat_t_start( $ids );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		$c      = pxat_t_call( 'cancel_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_ok( 10, 'cancel: 3 skipped, stopped', ! is_wp_error( $c ) && 3 === $c['skipped'] && 'stopped' === Runs::get( $run_id )['status'], pxat_t_err( $c ) );
		$msgs = array_unique( wp_list_pluck( Runs::items( $run_id ), 'error_message' ) );
		pxat_t_ok( 10, 'with "Run cancelled." (the History button\'s words: one code path, Background::cancel -> Runs::cancel)', array( 'Run cancelled.' ) === array_values( $msgs ), $msgs );
		pxat_t_ok( 10, 'no tick scheduled', ! wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ) );
		$t = Background::tick( $run_id );
		pxat_t_ok( 10, "a tick afterwards answers {$t} and spends nothing", 'done' === $t && 0 === pxat_t_calls() && 0.0 === Runs::spent( $run_id ) );
		$c2 = pxat_t_call( 'cancel_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_ok( 10, 'cancelling twice is fine (no change, no audit line)', ! is_wp_error( $c2 ) && array() === $c2['changes'] && 0 === $c2['skipped'], pxat_t_err( $c2 ) );
		break;

	case 'prep11':
		pxat_t_stub( array( 'sleep' => 3 ) );
		$ids = pxat_t_posts( 4, 'c11' );
		$r   = pxat_t_start( $ids );
		update_option( 'pxat_test_run11', is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'], false );
		echo 'run ' . get_option( 'pxat_test_run11' ) . "\n";
		break;

	case 'tick11':
		$t = Background::tick( (int) get_option( 'pxat_test_run11' ) );
		add_option( 'pxat_test_tick11_' . str_replace( '.', '', uniqid( '', true ) ), $t, '', false );
		echo "tick11: {$t}\n";
		break;

	case 'claim11':
		// The browser's claim path, as Progress::ajax_process() does it.
		$run_id = (int) get_option( 'pxat_test_run11' );
		$worker = wp_generate_uuid4();
		$n      = 0;
		for ( $i = 0; $i < 10; $i++ ) {
			$run     = Runs::get( $run_id );
			$claimed = Runs::claim_ids( $run_id, $worker, Runs::peek_pending_ids( $run_id, 1 ) );
			if ( ! $claimed ) {
				break;
			}
			\Perxel_Ai_Translate\Translator::process_item( $run, $claimed[0] );
			++$n;
		}
		echo "claim11: processed {$n}\n";
		break;

	case 'verify11':
		global $wpdb;
		$run_id  = (int) get_option( 'pxat_test_run11' );
		$answers = $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'pxat\\_test\\_tick11\\_%'" );
		$once    = true;
		foreach ( Runs::items( $run_id ) as $item ) {
			$once = $once && 1 === pxat_t_calls( get_the_title( $item['source_post_id'] ) );
		}
		pxat_t_ok( 11, 'two ticks + the browser claim at once: every item translated exactly once', $once && 4 === Runs::counts( $run_id )['done'], array( pxat_t_calls(), Runs::counts( $run_id ) ) );
		pxat_t_ok( 11, 'one of the ticks answered locked (' . implode( ',', $answers ) . ')', in_array( 'locked', $answers, true ) );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'pxat\\_test\\_tick11\\_%'" );

		pxat_t_stub();
		pxat_t_clear_calls();
		$ids    = pxat_t_posts( 1, 'c11 yield' );
		$r      = pxat_t_start( $ids );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		Background::browser_seen( $run_id );
		$t = Background::tick( $run_id );
		pxat_t_ok( 11, "with the browser flag set the tick answers {$t} and claims nothing", 'yielded' === $t && 1 === Runs::counts( $run_id )['pending'] && 0 === pxat_t_calls() );
		delete_transient( 'pxat_browser_' . $run_id );
		Background::cancel( $run_id );
		break;

	case 'prep12':
		pxat_t_stub( array( 'sleep' => 30 ) );
		$ids = pxat_t_posts( 1, 'c12' );
		$r   = pxat_t_start( $ids );
		update_option( 'pxat_test_run12', is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'], false );
		echo 'run ' . get_option( 'pxat_test_run12' ) . "\n";
		break;

	case 'tick12':
		echo 'tick12: ' . Background::tick( (int) get_option( 'pxat_test_run12' ) ) . "\n";
		break;

	case 'verify12':
		global $wpdb;
		$run_id = (int) get_option( 'pxat_test_run12' );
		$items  = Runs::items( $run_id );
		pxat_t_ok( 12, 'the killed tick left the item translating', 'translating' === $items[0]['status'], $items[0]['status'] );
		// The stale window passing (90 s), without waiting for it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET claimed_at = %s WHERE run_id = %d', \Perxel_Ai_Translate\Db::items(), gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 600 ), $run_id ) );
		pxat_t_stub();
		$ticks = pxat_t_drive( $run_id );
		$title = get_the_title( $items[0]['source_post_id'] );
		pxat_t_ok( 12, 'the next tick requeues and finishes it (' . implode( ',', $ticks ) . ')', 'done' === Runs::get( $run_id )['status'] && 1 === Runs::counts( $run_id )['done'] );
		pxat_t_ok( 12, 'one model call answered (the killed one never was)', 1 === pxat_t_calls( $title ) );

		// An item that died after its translation was stored: no second model call.
		pxat_t_clear_calls();
		$ids    = pxat_t_posts( 1, 'c12 preview' );
		$r      = pxat_t_start( $ids );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		$hold   = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$hold->get_var( "SELECT GET_LOCK('pxat_ai_translate_write', 0)" );
		Background::tick( $run_id ); // Translates, then can't write for 15 s: error, preview stored.
		$hold->get_var( "SELECT RELEASE_LOCK('pxat_ai_translate_write')" );
		$item = Runs::items( $run_id )[0];
		pxat_t_ok( 12, 'write blocked: the item errored with its translation stored', 'error' === $item['status'] && ! empty( $item['preview'] ), $item['status'] );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'translating', claimed_at = %s WHERE id = %d", \Perxel_Ai_Translate\Db::items(), gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 600 ), $item['id'] ) );
		Runs::set_stop( $run_id, 'running', '' );
		$ticks = pxat_t_drive( $run_id );
		pxat_t_ok( 12, 'requeued, written from the stored translation, no second model call', 'done' === Runs::items( $run_id )[0]['status'] && 1 === pxat_t_calls( get_the_title( $ids[0] ) ), array( $ticks, pxat_t_calls() ) );
		break;

	case 'c13':
		pxat_t_stub( array( 'fail_next' => 100 ) );
		$ids    = pxat_t_posts( 4, 'c13' );
		$r      = pxat_t_start( $ids );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		$ticks  = pxat_t_drive( $run_id );
		$run    = Runs::get( $run_id );
		pxat_t_ok( 13, '429s: paused after 3 failed posts in a row (' . implode( ',', $ticks ) . ')', 'paused' === $run['status'] && 'errors' === $run['stop_reason'] && 3 === Runs::counts( $run_id )['error'] );
		pxat_t_ok( 13, 'not rescheduled', ! wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ) );
		pxat_t_stub();
		$res = pxat_t_call(
			'resume_translation_run',
			array(
				'run_id'       => $run_id,
				'retry_errors' => true,
			)
		);
		pxat_t_ok( 13, 'resume with retry_errors requeues the 3', ! is_wp_error( $res ) && 3 === $res['requeued'] && 'running' === $res['status'], pxat_t_err( $res ) );
		$ticks = pxat_t_drive( $run_id );
		pxat_t_ok( 13, 'and the run finishes (' . implode( ',', $ticks ) . ')', 'done' === Runs::get( $run_id )['status'] && 4 === Runs::counts( $run_id )['done'] );
		$res = pxat_t_call( 'resume_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_ok( 13, 'a done run refuses resume in words', is_wp_error( $res ) && false !== strpos( $res->get_error_message(), 'done' ), pxat_t_err( $res ) );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		$u = wp_insert_user(
			array(
				'user_login' => 'pxat-009-gone',
				'user_email' => 'pxat-009-gone@pxwm-tests.invalid',
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'administrator',
			)
		);
		$ids    = pxat_t_posts( 1, 'c13 gone' );
		$r      = pxat_t_start( $ids, 1.0, array(), $u );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		wp_delete_user( $u );
		$t   = Background::tick( $run_id );
		$run = Runs::get( $run_id );
		pxat_t_ok( 13, "a run whose creator was deleted pauses with that reason ({$t})", 'paused' === $t && 'user' === $run['stop_reason'], pxat_t_err( $r ) );
		$res = pxat_t_call( 'resume_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_drive( $run_id );
		pxat_t_ok( 13, 'resumed by an administrator, who becomes its owner, it finishes', ! is_wp_error( $res ) && pxat_t_admin() === (int) Runs::get( $run_id )['created_by'] && 'done' === Runs::get( $run_id )['status'], pxat_t_err( $res ) );
		break;

	case 'c14':
		$ids    = pxat_t_posts( 1, 'c14' );
		$r      = pxat_t_start( $ids );
		$run_id = is_wp_error( $r ) ? 0 : $r['runs'][0]['run_id'];
		wp_clear_scheduled_hook( 'pxat_bg_tick', array( $run_id ) );
		$state            = get_option( 'pxat_bg_state', array() );
		$state[ $run_id ] = array(
			'tick'   => time() - 120,
			'errors' => 0,
		);
		update_option( 'pxat_bg_state', $state, false );
		$g = pxat_t_call( 'get_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_ok( 14, 'last tick 2 minutes ago: get_translation_run nudges', ! is_wp_error( $g ) && true === $g['runner']['nudged'] && (bool) wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ), pxat_t_err( $g ) );
		$g = pxat_t_call( 'get_translation_run', array( 'run_id' => $run_id ) );
		pxat_t_ok( 14, 'a second call within 90 s doesn\'t', ! is_wp_error( $g ) && false === $g['runner']['nudged'] );
		$l = pxat_t_call( 'list_translation_runs', array( 'limit' => 3 ) );
		pxat_t_ok( 14, 'list_translation_runs lists it (origin ai)', ! is_wp_error( $l ) && $run_id === $l['runs'][0]['run_id'] && 'ai' === $l['runs'][0]['origin'] );
		Background::cancel( $run_id );
		break;

	case 'prep15':
		$ids = pxat_t_posts( 2, 'c15' );
		wp_set_current_user( pxat_t_admin() );
		$run_id = Confirm::create_run( $ids, 'page', pxat_t_cfg() );
		update_option( 'pxat_test_run15', is_wp_error( $run_id ) ? 0 : $run_id, false );
		echo 'run ' . get_option( 'pxat_test_run15' ) . "\n";
		break;

	case 'verify15':
		$run_id = (int) get_option( 'pxat_test_run15' );
		$run    = Runs::get( $run_id );
		$c      = Runs::counts( $run_id );
		pxat_t_ok( 15, 'the browser loop (admin-ajax pxat_process) finished the run', 'done' === $run['status'] && 2 === $c['done'], $c );
		pxat_t_ok( 15, 'origin ui, no cap', 'ui' === $run['origin'] && 0.0 === $run['max_cost'] );
		$drafts = true;
		foreach ( Runs::items( $run_id ) as $item ) {
			$dest   = pxat_t_dest( $item['source_post_id'] );
			$drafts = $drafts && $dest && 'draft' === $dest->post_status;
		}
		pxat_t_ok( 15, 'drafts created', $drafts );
		pxat_t_ok( 15, 'in History', in_array( $run_id, wp_list_pluck( Runs::list_runs( 20 ), 'id' ), true ) );
		pxat_t_ok( 15, 'no background event for it', ! wp_next_scheduled( 'pxat_bg_tick', array( $run_id ) ) );
		pxat_t_ok( 15, 'cost counted', abs( $c['cost_usd'] - 0.0002 ) < 1e-6, $c['cost_usd'] );
		pxat_t_ok( 15, 'the browser flag was set', false !== get_transient( 'pxat_browser_' . $run_id ) );
		break;

	case 'verify_real':
		$source = (int) ( $args[1] ?? 0 );
		$dest   = pxat_t_dest( $source );
		pxat_t_ok( 'R', 'the Vietnamese draft exists', $dest && 'draft' === $dest->post_status && 'vi' === Wpml::get_post_language( $dest->ID ) );
		if ( $dest ) {
			$c = $dest->post_content;
			pxat_t_ok( 'R', 'real text, no stub prefix, different from the English', false === strpos( $c, '[vi]' ) && $c !== get_post( $source )->post_content );
			pxat_t_ok( 'R', 'heading, bold and link kept', false !== strpos( $c, '<!-- wp:heading {"level":3} -->' ) && false !== strpos( $c, '<h3 class="wp-block-heading">' ) && false !== strpos( $c, '<strong>' ) && false !== strpos( $c, '<a href="https://example.com/">' ) );
			echo '   title: ' . $dest->post_title . "\n";
			echo '   text: ' . wp_strip_all_tags( $c ) . "\n";
		}
		break;

	case 'cleanup':
		global $wpdb;
		$dest = array();
		if ( class_exists( 'Perxel_Ai_Translate\Runs' ) ) {
			foreach ( Runs::list_runs( 1000 ) as $run ) {
				foreach ( Runs::items( $run['id'] ) as $item ) {
					$dest[] = (int) $item['dest_post_id'];
				}
			}
		}
		$like = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE '%pxat-test%'" );
		$n    = 0;
		foreach ( array_unique( array_filter( array_merge( $dest, array_map( 'intval', $like ) ) ) ) as $id ) {
			if ( get_post( $id ) && wp_delete_post( $id, true ) ) {
				++$n;
			}
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'pxat\\_test\\_%'" );
		echo "cleanup: {$n} posts deleted\n";
		break;

	default:
		echo "unknown phase {$pxat_phase}\n";
		$GLOBALS['pxat_t_fail'] = 1;
}

if ( $GLOBALS['pxat_t_fail'] ) {
	echo "phase {$pxat_phase}: {$GLOBALS['pxat_t_fail']} failed\n";
}

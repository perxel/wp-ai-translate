<?php
/**
 * Plan 009 check 16 (dev only, not shipped): the run model's defaults and Runs::cancel().
 *
 *   wp eval-file tests/wp/run-model.php --user=<administrator>
 *
 * Makes one `pxat-test` draft page, a run the old way (no origin, no cap), checks the new
 * columns' defaults and that Runs::cancel() does what the History "Cancel run" button did
 * (pending items skipped with "Run cancelled.", status stopped), then deletes it all.
 * Prints one "ok N ..." / "FAIL N ..." line per check.
 *
 * @package Perxel_AI_Translate
 */

use Perxel_Ai_Translate\Confirm;
use Perxel_Ai_Translate\Runs;
use Perxel_Ai_Translate\Wpml;

$pxat_fail = 0;
$pxat_ok   = static function ( $label, $cond, $detail = '' ) use ( &$pxat_fail ) {
	if ( ! $cond ) {
		++$pxat_fail;
	}
	echo ( $cond ? 'ok ' : 'FAIL ' ) . '16 ' . $label . ( $cond || '' === $detail ? '' : ' - ' . $detail ) . "\n";
};

$pxat_post = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'pxat-test run model',
		'post_content' => "<!-- wp:paragraph -->\n<p>Run model check.</p>\n<!-- /wp:paragraph -->",
	)
);
$pxat_langs = array_keys( Wpml::get_active_languages() );
$pxat_dest  = current( array_diff( $pxat_langs, array( Wpml::get_default_language() ) ) );

$pxat_run = Confirm::create_run(
	array( $pxat_post ),
	'page',
	array(
		'source_lang'  => Wpml::get_default_language(),
		'dest_lang'    => $pxat_dest,
		'data_mode'    => 'full',
		'custom_types' => array(),
		'batched'      => false,
	)
);
$pxat_ok( 'a run is created the old way', is_int( $pxat_run ), is_wp_error( $pxat_run ) ? $pxat_run->get_error_message() : '' );
if ( is_int( $pxat_run ) ) {
	$pxat_row = Runs::get( $pxat_run );
	$pxat_ok( 'origin defaults to ui', 'ui' === $pxat_row['origin'], $pxat_row['origin'] );
	$pxat_ok( 'max_cost defaults to 0 (no cap)', 0.0 === $pxat_row['max_cost'], (string) $pxat_row['max_cost'] );
	$pxat_ok( 'stop_reason empty', '' === $pxat_row['stop_reason'] );
	$pxat_items = Runs::items( $pxat_run );
	$pxat_ok( 'the item has its estimate (est_cost >= 0) in the payload', isset( $pxat_items[0]['est_cost'] ) && $pxat_items[0]['est_cost'] >= 0 );

	$pxat_skipped = Runs::cancel( $pxat_run, __( 'Run cancelled.', 'perxel-ai-translate' ) );
	$pxat_items   = Runs::items( $pxat_run );
	$pxat_ok( 'cancel skips the pending item', 1 === $pxat_skipped && 'skipped' === $pxat_items[0]['status'] );
	$pxat_ok( 'with the words "Run cancelled."', 'Run cancelled.' === $pxat_items[0]['error_message'], (string) $pxat_items[0]['error_message'] );
	$pxat_ok( 'and the run is stopped', 'stopped' === Runs::get( $pxat_run )['status'] );
	Runs::maybe_finish( $pxat_run );
	$pxat_ok( 'a stopped run stays stopped after maybe_finish()', 'stopped' === Runs::get( $pxat_run )['status'] );
	$pxat_ok( 'cancelling twice is fine', 0 === Runs::cancel( $pxat_run, 'Run cancelled.' ) && 'stopped' === Runs::get( $pxat_run )['status'] );
	Runs::delete( $pxat_run );
}
wp_delete_post( $pxat_post, true );
echo $pxat_fail ? "run-model: {$pxat_fail} failed\n" : "run-model: all passed\n";

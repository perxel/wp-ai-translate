<?php
// php tests/test-untranslated-titles.php - an all-caps title returned unchanged is asked for again; slug follows the title.
namespace Perxel_Ai_Translate {
	class Runs {
		public static $log = array();
		public static function log( $run, $item, $msg ) {
			self::$log[] = $msg;
		}
	}
	/** A model stub: answers from a script, records every request. */
	class Provider {
		public static $calls  = array();
		public static $answer = array();
		public static function translate_batch( $payload, $src, $dst, $model, $log = null, $extra = '' ) {
			self::$calls[] = array( $payload, $extra );
			$res           = array();
			foreach ( $payload as $id => $keys ) {
				foreach ( $keys as $k => $v ) {
					$res[ $id ][ $k ] = self::$answer[ $v ] ?? $v;
				}
			}
			return array( 'results' => $res, 'usage' => array( 'prompt_tokens' => 100, 'completion_tokens' => 20 ) );
		}
	}
}
namespace {
	require __DIR__ . '/bootstrap.php';
	foreach ( array( 'Wpml', 'PostSync', 'Fields', 'Terms', 'Translator' ) as $f ) {
		require dirname( __DIR__ ) . "/includes/$f.php";
	}
	use Perxel_Ai_Translate\Fields;
	use Perxel_Ai_Translate\Translator;
	use Perxel_Ai_Translate\Provider;

	function get_post( $id ) {
		return isset( $GLOBALS['t']['posts'][ $id ] ) ? (object) $GLOBALS['t']['posts'][ $id ] : null;
	}
	function wp_update_post( $a ) {
		foreach ( $a as $k => $v ) {
			$GLOBALS['t']['posts'][ $a['ID'] ][ $k ] = $v;
		}
	}
	function get_post_field( $f, $id ) {
		return $GLOBALS['t']['posts'][ $id ][ $f ] ?? '';
	}

	// -- detection
	$yes = array(
		array( 'GIẢI QUẦN VỢT - OGCG & FRIENDS', 'GIẢI QUẦN VỢT - OGCG & FRIENDS' ),
		array( 'GIẢI QUẦN VỢT - OGCG & FRIENDS', 'Giải quần vợt - OGCG & Friends' ),
		array( 'Kiểm tra kĩ thuật %%sep%% %%sitename%%', 'Kiểm tra kĩ thuật %%sitename%%' ),
	);
	foreach ( $yes as $i => $c ) {
		check( "unchanged vi title is caught #$i", Fields::looks_untranslated( $c[0], $c[1] ) );
	}
	$no = array(
		array( 'GIẢI QUẦN VỢT - OGCG & FRIENDS', 'TENNIS TOURNAMENT - OGCG & FRIENDS' ),
		array( 'PENTHOUSE CITYGARDEN', 'PENTHOUSE CITYGARDEN' ),
		array( 'OGCG', 'OGCG' ),
	);
	check( 'translated title passes', ! Fields::looks_untranslated( $no[0][0], $no[0][1] ) );
	check( 'plain-ASCII brand/name stays', ! Fields::looks_untranslated( $no[1][0], $no[1][1] ) && ! Fields::looks_untranslated( $no[2][0], $no[2][1] ) );
	check( 'empty source is never flagged', ! Fields::looks_untranslated( '', '' ) );
	check( 'a one-word accented name is not flagged', ! Fields::looks_untranslated( 'Đà', 'Đà' ) );

	// -- retry: single-post item with title + content; the model skipped the title.
	$GLOBALS['t']['posts'][1] = array( 'post_type' => 'post', 'post_title' => 'GIẢI QUẦN VỢT - OGCG & FRIENDS', 'post_name' => 'giai-quan-vot', 'post_content' => '', 'post_excerpt' => '' );
	$GLOBALS['t']['posts'][2] = array( 'post_type' => 'post', 'post_title' => 'LỄ KHỞI CÔNG', 'post_name' => 'le-khoi-cong', 'post_content' => '', 'post_excerpt' => '' );
	$run   = array( 'id' => 1, 'source_lang' => 'vi', 'dest_lang' => 'en', 'model' => 'm' );
	$field = array( 'key' => 'post_title', 'source' => 'core' );
	$mk    = function ( $id ) use ( $field ) {
		return array( 'id' => 10 + $id, 'source_post_id' => $id, 'post_type' => 'post', 'fields' => array( $field ) );
	};
	Provider::$answer = array( 'GIẢI QUẦN VỢT - OGCG & FRIENDS' => 'TENNIS TOURNAMENT - OGCG & FRIENDS' );

	$out = Translator::retry_unchanged( $run, array(
		11 => array( 'item' => $mk( 1 ), 'translations' => array( 'post_title' => 'GIẢI QUẦN VỢT - OGCG & FRIENDS' ) ),
		12 => array( 'item' => $mk( 2 ), 'translations' => array( 'post_title' => 'GROUNDBREAKING CEREMONY' ) ),
	) );
	check( 'one extra request, only for the unchanged title', 1 === count( Provider::$calls ) && array( '11' => array( 'post_title' => 'GIẢI QUẦN VỢT - OGCG & FRIENDS' ) ) === Provider::$calls[0][0] );
	check( 'the retry instruction names the languages', false !== strpos( Provider::$calls[0][1], '"vi"' ) && false !== strpos( Provider::$calls[0][1], '"en"' ) );
	check( 'the second answer replaces the first', 'TENNIS TOURNAMENT - OGCG & FRIENDS' === $out[11]['translations']['post_title'] );
	check( 'a good title is untouched', 'GROUNDBREAKING CEREMONY' === $out[12]['translations']['post_title'] );
	check( 'the retry cost is attributed to the retried item', 100 === $out[11]['prompt_tokens'] && 20 === $out[11]['completion_tokens'] && 0 === $out[12]['prompt_tokens'] );

	// Still unchanged after the retry: kept, logged, no endless loop (one retry only).
	Provider::$calls  = array();
	Provider::$answer = array();
	$out = Translator::retry_unchanged( $run, array( 11 => array( 'item' => $mk( 1 ), 'translations' => array( 'post_title' => 'GIẢI QUẦN VỢT - OGCG & FRIENDS' ) ) ) );
	check( 'asked once only, first answer kept', 1 === count( Provider::$calls ) && 'GIẢI QUẦN VỢT - OGCG & FRIENDS' === $out[11]['translations']['post_title'] );

	// Nothing suspicious: no request.
	Provider::$calls = array();
	Translator::retry_unchanged( $run, array( 12 => array( 'item' => $mk( 2 ), 'translations' => array( 'post_title' => 'GROUNDBREAKING CEREMONY' ) ) ) );
	check( 'no suspicious title, no request', array() === Provider::$calls );

	// A term's name goes through the same check.
	t_add_term( 5, 'category', 'vi', 1, 'TIN TỨC' );
	$term_item = array( 'id' => 50, 'source_post_id' => 5, 'post_type' => 'term:category', 'fields' => array( array( 'key' => 'name', 'source' => 'term', 'taxonomy' => 'category' ) ) );
	Provider::$answer = array( 'TIN TỨC' => 'NEWS' );
	$out = Translator::retry_unchanged( $run, array( 50 => array( 'item' => $term_item, 'translations' => array( 'name' => 'TIN TỨC' ) ) ) );
	check( 'unchanged term name is retried', 'NEWS' === $out[50]['translations']['name'] );

	// -- slug follows the translated title (posts included), and reports when it does not stick.
	use Perxel_Ai_Translate\PostSync;
	check( 'slug set from the translated title', null === PostSync::apply_slug( 1, 'Tennis Tournament - OGCG & Friends' ) && 'tennis-tournament-ogcg-friends' === $GLOBALS['t']['posts'][1]['post_name'] );
	check( 'a unique-suffix slug is fine', null === PostSync::apply_slug( 2, 'Le Khoi Cong' ) );
	check( 'an empty slug (no Latin letters) leaves the post alone', null === PostSync::apply_slug( 2, '！！' ) && 'le-khoi-cong' === $GLOBALS['t']['posts'][2]['post_name'] );

	finish();
}

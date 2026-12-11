<?php
// php tests/test-terms.php - term items: selection, write (WPML trid, slug clash), attach to posts written first.
namespace Perxel_Ai_Translate {
	class Runs {
		public static $items = array();
		public static $log   = array();
		public static function items( $run_id ) {
			return self::$items;
		}
		public static function log( $run, $item, $msg ) {
			self::$log[] = $msg;
		}
		public static function update_item( $id, array $changes ) {
			foreach ( self::$items as &$i ) {
				if ( $i['id'] === $id ) {
					$i = array_merge( $i, $changes );
					return $i;
				}
			}
			return $changes;
		}
	}
}
namespace {
	require __DIR__ . '/bootstrap.php';
	foreach ( array( 'Wpml', 'PostSync', 'Fields', 'Terms' ) as $f ) {
		require dirname( __DIR__ ) . "/includes/$f.php";
	}
	use Perxel_Ai_Translate\Runs;
	use Perxel_Ai_Translate\Terms;
	use Perxel_Ai_Translate\Fields;

	define( 'WPSEO_VERSION', '29.0' );
	function wpml_taxonomy_translated() {}

	// vi terms: 4 Căn hộ, 2 F&B (slug f-b), 7 parent of 8 (category). en: 24 for 4 already.
	t_add_term( 4, 'project_type', 'vi', 1, 'Can ho' );
	t_add_term( 24, 'project_type', 'en', 1, 'Apartments' );
	t_add_term( 2, 'project_type', 'vi', 2, 'F&B' );
	$GLOBALS['t']['terms'][2]['slug']        = 'f-b';
	$GLOBALS['t']['terms'][2]['description'] = 'Nha hang';
	t_add_term( 7, 'category', 'vi', 3, 'Tin tuc' );
	t_add_term( 8, 'category', 'vi', 4, 'Su kien', 7 );
	t_add_term( 30, 'category', 'en', 9, 'Third language only' ); // Not a source-language term.
	$GLOBALS['t']['options']['wpseo_taxonomy_meta'] = array( 'project_type' => array( 2 => array( 'wpseo_desc' => 'F&B projects %%sitename%%' ) ) );

	$items = Terms::items_for( array( 'project_type' => array( 4, 2 ), 'category' => array( 8, 30 ) ), 'vi', 'en' );
	$ids   = array_map( function ( $i ) { return $i['post_type'] . ':' . $i['source_post_id']; }, $items );
	check( 'translated term 4 is skipped, third-language term 30 skipped', array( 'term:project_type:2', 'term:category:7', 'term:category:8' ) === $ids );
	check( 'parent 7 is added and comes before child 8', array_search( 'term:category:7', $ids, true ) < array_search( 'term:category:8', $ids, true ) );
	$fb = $items[0];
	check( 'fields: name, description, Yoast desc', array( 'name', 'description', 'yoast_term:project_type:2:wpseo_desc' ) === array_column( $fb['fields'], 'key' ) );
	check( 'payload carries the source text', 'F&B' === Fields::payload_for( 2, $fb['fields'] )['name'] );

	// Write term 2: the English name "F&B" gives the same slug as the Vietnamese term -> retried as f-b-en.
	$run = array( 'id' => 1, 'dest_lang' => 'en', 'source_lang' => 'vi' );
	Runs::$items = array( array( 'id' => 11, 'source_post_id' => 2, 'post_type' => 'term:project_type', 'fields' => $fb['fields'], 'status' => 'translating',
		'preview' => array( 'name' => 'F&B', 'description' => 'Restaurants', 'yoast_term:project_type:2:wpseo_desc' => 'F&B projects %%sitename%%' ) ) );
	// A post written earlier in the run, in term 2, with its English copy 50.
	$GLOBALS['t']['posts'][5]  = array( 'post_type' => 'project' );
	$GLOBALS['t']['posts'][50] = array( 'post_type' => 'project' );
	$GLOBALS['t']['rel'][5]    = array( 2 );
	$GLOBALS['t']['rel'][50]   = array();
	Runs::$items[] = array( 'id' => 12, 'source_post_id' => 5, 'dest_post_id' => 50, 'post_type' => 'project', 'status' => 'done' );

	$GLOBALS['t']['lang'] = 'vi';
	$out = Terms::write_item( $run, Runs::$items[0] );
	check( 'item done ' . ( $out['error_message'] ?? '' ), 'done' === $out['status'] );
	$new = $out['dest_post_id'];
	check( 'new term is in English and in the source term\'s group', 'en' === $GLOBALS['t']['terms'][ $new ]['lang'] && 2 === $GLOBALS['t']['terms'][ $new ]['trid'] );
	check( 'wpml sees it as the translation', $new === \Perxel_Ai_Translate\Wpml::get_object_id( 2, 'project_type', 'en', false ) );
	check( 'slug clash got the language suffix', 'f-b-en' === $GLOBALS['t']['terms'][ $new ]['slug'] );
	check( 'name and description translated', 'Restaurants' === $GLOBALS['t']['terms'][ $new ]['description'] );
	check( 'Yoast term meta written for the new term', 'F&B projects %%sitename%%' === $GLOBALS['t']['options']['wpseo_taxonomy_meta']['project_type'][ $new ]['wpseo_desc'] );
	check( 'post written earlier got the new term', array( $new ) === $GLOBALS['t']['rel'][50] );
	check( 'language restored', 'vi' === $GLOBALS['t']['lang'] );

	// Missing name -> error, nothing created.
	$before = count( $GLOBALS['t']['terms'] );
	$bad    = Terms::write_item( $run, array_merge( Runs::$items[0], array( 'preview' => array( 'name' => ' ' ) ) ) );
	check( 'empty name is an error and creates nothing', 'error' === $bad['status'] && count( $GLOBALS['t']['terms'] ) === $before );

	// Child term takes its parent's translation as parent.
	$GLOBALS['t']['terms'][7]['trid'] = 3;
	$p = Terms::write_item( $run, array( 'id' => 21, 'source_post_id' => 7, 'post_type' => 'term:category', 'fields' => array(), 'preview' => array( 'name' => 'News' ) ) );
	$c = Terms::write_item( $run, array( 'id' => 22, 'source_post_id' => 8, 'post_type' => 'term:category', 'fields' => array(), 'preview' => array( 'name' => 'Events' ) ) );
	check( 'child created under the translated parent', $p['dest_post_id'] === $GLOBALS['t']['terms'][ $c['dest_post_id'] ]['parent'] );

	finish();
}

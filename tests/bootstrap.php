<?php
/**
 * A tiny in-memory WordPress + WPML for the plain-PHP tests in this folder
 * (run with `php tests/test-*.php`). It is not WordPress: it only models what
 * the code under test touches, including the WPML behaviours that bit us
 * (term ids converted to the current language, other languages' terms hidden
 * from a "replace").
 *
 * @package perxel-ai-translate
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t'] = array(
	'lang'      => 'vi',
	'terms'     => array(), // id => [taxonomy, lang, trid, name, slug, description, parent].
	'rel'       => array(), // post id => [term ids].
	'meta'      => array(), // [post id][key] => value.
	'posts'     => array(), // id => [post_type, lang, trid, title, name, content, status].
	'options'   => array(),
	'next_term' => 100,
	'log'       => array(),
);

function __( $text ) {
	return $text;
}
function esc_html__( $text ) {
	return $text;
}
function apply_filters( $hook, $value ) {
	$a = func_get_args();
	switch ( $hook ) {
		case 'wpml_current_language':
			return $GLOBALS['t']['lang'];
		case 'wpml_default_language':
			return 'vi';
		case 'wpml_object_id':
			return t_object_id( $a[1], $a[4] ?? $GLOBALS['t']['lang'], (bool) $a[3] );
		case 'wpml_element_trid':
			return t_trid_by_ttid( (int) $a[2] );
	}
	return $value;
}
function do_action( $hook ) {
	$a = func_get_args();
	if ( 'wpml_switch_language' === $hook ) {
		$GLOBALS['t']['lang'] = $a[1];
	}
	if ( 'wpml_set_element_language_details' === $hook ) {
		$d = $a[1];
		if ( 0 === strpos( $d['element_type'], 'tax_' ) ) {
			$id                                  = $d['element_id'];
			$GLOBALS['t']['terms'][ $id ]['trid'] = $d['trid'];
			$GLOBALS['t']['terms'][ $id ]['lang'] = $d['language_code'];
		}
	}
}
function t_object_id( $id, $lang, $orig ) {
	$t = $GLOBALS['t']['terms'];
	if ( ! isset( $t[ $id ] ) ) {
		return $orig ? $id : null;
	}
	foreach ( $t as $tid => $row ) {
		if ( $row['trid'] === $t[ $id ]['trid'] && $row['lang'] === $lang ) {
			return $tid;
		}
	}
	return $orig ? $id : null;
}
function t_trid_by_ttid( $tt ) {
	return $GLOBALS['t']['terms'][ $tt ]['trid'] ?? null;
}
/** Term id == term_taxonomy_id in the fake. */
function t_add_term( $id, $taxonomy, $lang, $trid, $name = '', $parent = 0 ) {
	$GLOBALS['t']['terms'][ $id ] = array(
		'taxonomy'    => $taxonomy,
		'lang'        => $lang,
		'trid'        => $trid,
		'name'        => $name,
		'slug'        => strtolower( $name ),
		'description' => '',
		'parent'      => $parent,
	);
}
function get_object_taxonomies( $type ) {
	return array( 'project_type', 'category' );
}
function get_term( $id, $taxonomy = '' ) {
	$t = $GLOBALS['t']['terms'][ $id ] ?? null;
	if ( ! $t ) {
		return null;
	}
	return (object) array(
		'term_id'          => $id,
		'term_taxonomy_id' => $id,
		'taxonomy'         => $t['taxonomy'],
		'name'             => $t['name'],
		'slug'             => $t['slug'],
		'description'      => $t['description'],
		'parent'           => $t['parent'],
	);
}
function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
class WP_Error {
	public $code;
	public $msg;
	public $data;
	public function __construct( $code = '', $msg = '', $data = null ) {
		$this->code = $code;
		$this->msg  = $msg;
		$this->data = $data;
	}
	public function get_error_message() {
		return $this->msg;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_data() {
		return $this->data;
	}
}
/** WPML's behaviour: ids become the current language's counterparts; "replace" only sees the current language's terms. */
function wp_set_object_terms( $post, $ids, $taxonomy, $append = false ) {
	$lang = $GLOBALS['t']['lang'];
	$want = array();
	foreach ( (array) $ids as $id ) {
		$c = t_object_id( $id, $lang, false );
		if ( $c ) {
			$want[] = $c;
		}
	}
	$have = $GLOBALS['t']['rel'][ $post ] ?? array();
	if ( ! $append ) {
		$have = array_filter(
			$have,
			function ( $tid ) use ( $lang, $taxonomy ) {
				$row = $GLOBALS['t']['terms'][ $tid ];
				return $row['taxonomy'] !== $taxonomy || $row['lang'] !== $lang; // Other languages' terms stay, hidden from the replace.
			}
		);
	}
	$GLOBALS['t']['rel'][ $post ] = array_values( array_unique( array_merge( $have, $want ) ) );
	return $want;
}
function clean_object_term_cache() {}
function wp_update_term_count_now() {}
function get_post_type( $id ) {
	return $GLOBALS['t']['posts'][ $id ]['post_type'] ?? 'post';
}
function get_post_meta( $id, $key ) {
	return $GLOBALS['t']['meta'][ $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['t']['meta'][ $id ][ $key ] = $value;
}

class T_Db {
	public $term_relationships = 'tr';
	public $term_taxonomy      = 'tt';
	public function prepare( $sql, ...$args ) {
		return array( $sql, $args );
	}
	public function get_col( $q ) {
		list( , $args ) = $q;
		$post           = $args[2];
		$tax            = $args[3];
		$out            = array();
		foreach ( $GLOBALS['t']['rel'][ $post ] ?? array() as $tid ) {
			if ( $GLOBALS['t']['terms'][ $tid ]['taxonomy'] === $tax ) {
				$out[] = $tid;
			}
		}
		return $out;
	}
	public function delete( $table, $where ) {
		$GLOBALS['t']['rel'][ $where['object_id'] ] = array_values( array_diff( $GLOBALS['t']['rel'][ $where['object_id'] ] ?? array(), array( $where['term_taxonomy_id'] ) ) );
	}
}
$GLOBALS['wpdb'] = new T_Db();

$GLOBALS['fails'] = 0;
function check( $label, $cond ) {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$GLOBALS['fails'];
	}
}
function finish() {
	echo $GLOBALS['fails'] ? "\n{$GLOBALS['fails']} FAILED\n" : "\nall passed\n";
	exit( $GLOBALS['fails'] ? 1 : 0 );
}

// ---- terms -----------------------------------------------------------------
function sanitize_title( $s ) {
	return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' );
}
function wp_list_pluck( $list, $field ) {
	return array_map(
		function ( $i ) use ( $field ) {
			return $i[ $field ];
		},
		$list
	);
}
function is_taxonomy_hierarchical( $taxonomy ) {
	return 'category' === $taxonomy;
}
function get_ancestors( $id, $taxonomy ) {
	$out = array();
	while ( ! empty( $GLOBALS['t']['terms'][ $id ]['parent'] ) ) {
		$id    = $GLOBALS['t']['terms'][ $id ]['parent'];
		$out[] = $id;
	}
	return $out;
}
function get_option( $name, $default = false ) {
	return $GLOBALS['t']['options'][ $name ] ?? $default;
}
function update_option( $name, $value ) {
	$GLOBALS['t']['options'][ $name ] = $value;
}
/** Names and slugs are unique per taxonomy and language (WPML), slugs per taxonomy (WP). */
function wp_insert_term( $name, $taxonomy, $args = array() ) {
	$lang = $GLOBALS['t']['lang'];
	$slug = $args['slug'] ?? sanitize_title( $name );
	foreach ( $GLOBALS['t']['terms'] as $id => $row ) {
		if ( $row['taxonomy'] === $taxonomy && ( $row['slug'] === $slug || ( $row['lang'] === $lang && $row['name'] === $name ) ) ) {
			return new WP_Error( 'term_exists', 'A term with the name provided already exists.', $id );
		}
	}
	$id = $GLOBALS['t']['next_term']++;
	t_add_term( $id, $taxonomy, $lang, 'auto-' . $id, $name, $args['parent'] ?? 0 );
	$GLOBALS['t']['terms'][ $id ]['slug']        = $slug;
	$GLOBALS['t']['terms'][ $id ]['description'] = $args['description'] ?? '';
	return array( 'term_id' => $id, 'term_taxonomy_id' => $id );
}
function wp_update_term( $id, $taxonomy, $args = array() ) {
	foreach ( $args as $k => $v ) {
		$GLOBALS['t']['terms'][ $id ][ $k ] = $v;
	}
	return array( 'term_id' => $id );
}

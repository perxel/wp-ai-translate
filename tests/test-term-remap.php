<?php
// php tests/test-term-remap.php - the translated post's terms (PostSync::sync_taxonomies).
require __DIR__ . '/bootstrap.php';
require dirname( __DIR__ ) . '/includes/Wpml.php';
require dirname( __DIR__ ) . '/includes/PostSync.php';

use Perxel_Ai_Translate\PostSync;

// Terms: 4 Căn hộ (vi) <-> 24 Apartments (en); 2 F&B (vi) <-> 22 F&B (en); 9 has no English copy.
t_add_term( 4, 'project_type', 'vi', 1, 'Can ho' );
t_add_term( 24, 'project_type', 'en', 1, 'Apartments' );
t_add_term( 2, 'project_type', 'vi', 2, 'F&B' );
t_add_term( 22, 'project_type', 'en', 2, 'F&B' );
t_add_term( 9, 'category', 'vi', 3, 'Tin' );
$GLOBALS['t']['posts'][10] = array( 'post_type' => 'project' );
$GLOBALS['t']['posts'][20] = array( 'post_type' => 'project' );
$GLOBALS['t']['rel'][10]   = array( 4, 9 );
$GLOBALS['t']['meta'][10]['_yoast_wpseo_primary_project_type'] = 4;

// The English post starts as a copy: it still carries Vietnamese term 2.
$GLOBALS['t']['rel'][20] = array( 2 );
$GLOBALS['t']['lang']    = 'vi'; // The admin language is the source language.

$r = PostSync::sync_taxonomies( 10, 20, 'project', 'en', false );
sort( $GLOBALS['t']['rel'][20] );
check( 'success, not strict', $r['success'] );
check( 'term with no translation is reported', false !== strpos( (string) $r['message'], 'term 9' ) );
check( 'English post has exactly the English term', array( 24 ) === $GLOBALS['t']['rel'][20] );
check( 'the stray Vietnamese term was removed', ! in_array( 2, $GLOBALS['t']['rel'][20], true ) );
check( 'WPML language restored', 'vi' === $GLOBALS['t']['lang'] );
check( 'primary term remapped', 24 === $GLOBALS['t']['meta'][20]['_yoast_wpseo_primary_project_type'] );
check( 'source post untouched', array( 4, 9 ) === $GLOBALS['t']['rel'][10] );

// Strict mode: nothing written when a term has no translation.
$GLOBALS['t']['rel'][20] = array();
$r                       = PostSync::sync_taxonomies( 10, 20, 'project', 'en', true );
check( 'strict mode fails and writes nothing', ! $r['success'] && array() === $GLOBALS['t']['rel'][20] );

// A source-language term with no counterpart stays (nothing to replace it with).
$GLOBALS['t']['rel'][20] = array( 9 );
PostSync::write_terms( 20, 'category', array(), 'en' );
check( 'term without counterpart is kept', array( 9 ) === $GLOBALS['t']['rel'][20] );

finish();

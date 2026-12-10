<?php
// php tests/test-links.php - Links::replace on the content forms found on ogcg.vn.
require __DIR__ . '/bootstrap.php';
require dirname( __DIR__ ) . '/includes/Links.php';

use Perxel_Ai_Translate\Links;

$o   = 'https://ogcg.vn';
$map = array(
	$o . '/dich-vu/nha-o/'                 => $o . '/en/services/residential/',
	$o . '/cong-trinh/'                    => $o . '/en/projects/',
	$o . '/cong-trinh/bep-co-tam/'         => $o . '/en/projects/co-tam-kitchen/',
	$o . '/loai-cong-trinh/villa-penthouse/' => $o . '/en/project-type/villa-penthouse-en/',
	$o . '/'                               => $o . '/en/',
	$o . '/lien-he/'                       => $o . '/en/contact/',
);
$run = function ( $c ) use ( $map, $o ) {
	return Links::replace( $c, $map, $o );
};

// Nectar column link (root-relative, double quotes) as stored on ogcg.vn.
list( $out, $n ) = $run( '<div class="x"><a href="/dich-vu/nha-o/" class="nectar__link">Nhà ở</a></div>' );
check( 'relative href in an HTML attribute', '<div class="x"><a href="/en/services/residential/" class="nectar__link">Nhà ở</a></div>' === $out && 1 === $n );

// Block comment JSON: escaped slashes, absolute and relative.
list( $out, $n ) = $run( '<!-- wp:nectar-blocks/button {"link":{"url":"https:\/\/ogcg.vn\/cong-trinh\/","type":"url"},"alt":{"url":"\/lien-he\/"}} -->' );
check( 'escaped absolute and relative URLs in block JSON', false !== strpos( $out, '"url":"https:\/\/ogcg.vn\/en\/projects\/"' ) && false !== strpos( $out, '"url":"\/en\/contact\/"' ) && 2 === $n );

// Whole URLs only: a longer URL starting with a mapped one is not cut.
list( $out, $n ) = $run( '<a href="/cong-trinh/bep-co-tam/">a</a><a href="/cong-trinh/other/">b</a><a href="/cong-trinh/">c</a>' );
check( 'longest URL wins, an unmapped longer URL is left alone', '<a href="/en/projects/co-tam-kitchen/">a</a><a href="/cong-trinh/other/">b</a><a href="/en/projects/">c</a>' === $out && 2 === $n );

// Single quotes, no trailing slash, query and fragment, a CSS url().
list( $out ) = $run( "<a href='/cong-trinh'>a</a><a href=\"/cong-trinh/?x=1#top\">b</a><a href=\"/lien-he#form\">c</a><div style=\"background:url(/cong-trinh/)\"></div>" );
check( 'single quotes, no slash, ?query, #fragment, url()', "<a href='/en/projects'>a</a><a href=\"/en/projects/?x=1#top\">b</a><a href=\"/en/contact#form\">c</a><div style=\"background:url(/en/projects/)\"></div>" === $out );

// Absolute URLs with a fragment / in text; the home page.
list( $out ) = $run( '<a href="https://ogcg.vn/">Home</a> <a href="https://ogcg.vn">Home 2</a> see https://ogcg.vn/lien-he/ now' );
check( 'absolute home and text URL', '<a href="https://ogcg.vn/en/">Home</a> <a href="https://ogcg.vn/en">Home 2</a> see https://ogcg.vn/en/contact/ now' === $out );

// Things that must not change.
$same = '<p>Đường /cong-trinh/ ở đâu?</p><span data-x="/">a</span><a href="https://ogcg.vn/wp-content/uploads/a.jpg">i</a><a href="https://example.com/cong-trinh/">ext</a><a href="/en/projects/">done</a>';
list( $out, $n ) = $run( $same );
check( 'prose, a lone "/", uploads, other hosts and already-English URLs untouched', $same === $out && 0 === $n );

// Idempotent.
list( $once ) = $run( '<a href="/dich-vu/nha-o/">x</a>' );
list( $twice ) = $run( $once );
check( 'running twice changes nothing more', $once === $twice );

list( $out ) = $run( '<a href="/loai-cong-trinh/villa-penthouse/">v</a>' );
check( 'term URL', '<a href="/en/project-type/villa-penthouse-en/">v</a>' === $out );

list( $out, $n ) = Links::replace( 'x', array(), $o );
check( 'empty map is a no-op', 'x' === $out && 0 === $n );

finish();

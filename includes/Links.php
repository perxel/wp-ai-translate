<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Internal links in translated content. The model leaves a link's URL alone
 * (it is markup), so a translated page still points at the source language's
 * pages and terms. Once the destination posts exist, every URL of the site's
 * own source-language posts and terms in the translated content is swapped for
 * the destination-language permalink.
 *
 * Content is matched as it is stored: absolute and root-relative URLs, with or
 * without the trailing slash, in HTML attributes (double or single quoted) and
 * in block comment JSON, where the slashes are escaped (`https:\/\/...`).
 * A URL only matches whole (the next character ends it), never as the start of
 * a longer one, and a relative URL only right after a quote or a parenthesis,
 * so prose is not touched.
 */
class Links {

	/**
	 * Replace source-language URLs by their translations in $content.
	 *
	 * @param string               $content Stored post content.
	 * @param array<string,string> $map     Absolute source URL => absolute destination URL.
	 * @param string               $origin  The site's scheme and host, e.g. https://example.com (root-relative URLs are resolved against it).
	 * @return array{0:string, 1:int} The new content and how many URLs changed.
	 */
	public static function replace( $content, array $map, $origin ) {
		$content = (string) $content;
		$origin  = rtrim( (string) $origin, '/' );
		$abs     = array();
		$rel     = array();

		foreach ( $map as $from => $to ) {
			if ( $from === $to || '' === $from || '' === $to ) {
				continue;
			}
			foreach ( array( true, false ) as $slash ) {
				$f = $slash ? $from : rtrim( $from, '/' );
				$t = $slash ? $to : rtrim( $to, '/' );
				if ( '' === $f || ( ! $slash && $f === $from ) ) {
					continue;
				}
				$abs[ $f ] = $t;
				if ( '' !== $origin && 0 === strpos( $f, $origin . '/' ) && 0 === strpos( $t, $origin . '/' ) ) {
					$rel[ substr( $f, strlen( $origin ) ) ] = substr( $t, strlen( $origin ) );
				}
			}
		}

		$count               = 0;
		list( $content, $n ) = self::swap( $content, $abs, '' );
		$count              += $n;
		// Relative URLs follow a quote: plain, or JSON-escaped inside a block attribute (`\u0022`, as in Nectar's `content`).
		list( $content, $n ) = self::swap( $content, $rel, '(?<=["\'(]|\\\\u0022|\\\\u0027)' );
		$count              += $n;

		return array( $content, $count );
	}

	/**
	 * @param string               $content Content.
	 * @param array<string,string> $pairs   From => to (plain and slash-escaped forms are both matched).
	 * @param string               $before  A regex lookbehind the match must follow, or ''.
	 * @return array{0:string, 1:int}
	 */
	protected static function swap( $content, array $pairs, $before ) {
		$lookup = array();
		foreach ( $pairs as $from => $to ) {
			if ( '/' === $from ) {
				continue; // A lone "/" is far too common in markup and JSON to treat as a link.
			}
			$lookup[ $from ]                            = $to;
			$lookup[ str_replace( '/', '\\/', $from ) ] = str_replace( '/', '\\/', $to );
		}
		if ( ! $lookup ) {
			return array( $content, 0 );
		}

		// Longest first, so a URL wins over a shorter one that is its start.
		uksort(
			$lookup,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$alternatives = implode( '|', array_map( 'preg_quote', array_keys( $lookup ), array_fill( 0, count( $lookup ), '~' ) ) );
		// The URL must end here: a quote, space, #, ?, &, <, ) or a backslash that is not an escaped slash.
		$end     = '(?=["\'\s#?&<)]|\\\\(?!/)|$)';
		$pattern = '~' . $before . '(?:' . $alternatives . ')' . $end . '~u';
		$count   = 0;

		$out = preg_replace_callback(
			$pattern,
			static function ( $m ) use ( $lookup, &$count ) {
				++$count;
				return $lookup[ $m[0] ];
			},
			$content
		);

		return null === $out ? array( $content, 0 ) : array( $out, $count );
	}

	/**
	 * Source URL => destination URL for every source-language post and term
	 * that has a translation.
	 *
	 * @param string $source_lang Source language.
	 * @param string $dest_lang   Destination language.
	 * @return array<string,string>
	 */
	public static function build_map( $source_lang, $dest_lang ) {
		$map     = array();
		$current = Wpml::get_current_language();

		foreach ( PostTypes::get_translatable_post_types() as $post_type ) {
			$ids = get_posts(
				array(
					'post_type'   => $post_type,
					'post_status' => 'publish',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				$lang = Wpml::get_post_language( $id );
				$dest = Wpml::get_object_id( $id, $post_type, $dest_lang, false );
				if ( ( $lang && $lang !== $source_lang ) || ! $dest || (int) $dest === (int) $id ) {
					continue;
				}
				Wpml::switch_language( $source_lang );
				$from = get_permalink( $id );
				Wpml::switch_language( $dest_lang );
				$to = get_permalink( $dest );
				if ( $from && $to ) {
					$map[ $from ] = $to;
				}
			}
		}

		foreach ( Terms::taxonomies() as $taxonomy ) {
			Wpml::switch_language( 'all' );
			$ids = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			if ( is_wp_error( $ids ) ) {
				continue;
			}
			foreach ( $ids as $id ) {
				$dest = Wpml::get_object_id( (int) $id, $taxonomy, $dest_lang, false );
				$src  = Wpml::get_object_id( (int) $id, $taxonomy, $source_lang, false );
				if ( ! $dest || (int) $dest === (int) $id || (int) $src !== (int) $id ) {
					continue;
				}
				Wpml::switch_language( $source_lang );
				$from = get_term_link( (int) $id, $taxonomy );
				Wpml::switch_language( $dest_lang );
				$to = get_term_link( (int) $dest, $taxonomy );
				if ( ! is_wp_error( $from ) && ! is_wp_error( $to ) ) {
					$map[ $from ] = $to;
				}
			}
		}

		Wpml::switch_language( $current );
		return $map;
	}

	/**
	 * Fix the links of the given destination posts.
	 *
	 * @param int[]  $dest_post_ids Destination post ids.
	 * @param string $source_lang   Source language.
	 * @param string $dest_lang     Destination language.
	 * @param bool   $dry_run       Count only.
	 * @return array[] One entry per changed post: id, post_type, title, links.
	 */
	public static function localize_posts( array $dest_post_ids, $source_lang, $dest_lang, $dry_run = false ) {
		$map = self::build_map( $source_lang, $dest_lang );
		if ( ! $map ) {
			return array();
		}
		$parts  = wp_parse_url( home_url() );
		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		$changed = array();
		foreach ( array_unique( array_map( 'intval', $dest_post_ids ) ) as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}

			$update = array( 'ID' => $id );
			$links  = 0;
			foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
				list( $new, $n ) = self::replace( $post->$field, $map, $origin );
				if ( $n ) {
					$update[ $field ] = wp_slash( $new ); // wp_update_post() unslashes: keep the backslashes of block JSON.
					$links           += $n;
				}
			}
			if ( ! $links ) {
				continue;
			}
			if ( ! $dry_run ) {
				wp_update_post( $update );
			}
			$changed[] = array(
				'id'        => $id,
				'post_type' => $post->post_type,
				'title'     => $post->post_title,
				'links'     => $links,
			);
		}

		return $changed;
	}

	/**
	 * After a run: its written destination posts (the run's content may link to
	 * pages translated later in the same run, which is why this waits for the end).
	 *
	 * @param array $run Run row.
	 * @return int Posts changed.
	 */
	public static function localize_run( array $run ) {
		$types = 'full' === $run['data_mode'] ? Fields::DATA_TYPES : $run['custom_types'];
		if ( ! in_array( 'content', $types, true ) ) {
			return 0;
		}

		$ids = array();
		foreach ( Runs::items( $run['id'] ) as $item ) {
			if ( ! Terms::is_item( $item ) && 'done' === $item['status'] && $item['dest_post_id'] ) {
				$ids[] = (int) $item['dest_post_id'];
			}
		}
		if ( ! $ids ) {
			return 0;
		}

		$changed = self::localize_posts( $ids, $run['source_lang'], $run['dest_lang'] );
		$links   = array_sum( wp_list_pluck( $changed, 'links' ) );
		Runs::log( $run['id'], 0, sprintf( 'Internal links: %d link(s) in %d post(s) now point to the %s pages', $links, count( $changed ), $run['dest_lang'] ) );

		return count( $changed );
	}
}

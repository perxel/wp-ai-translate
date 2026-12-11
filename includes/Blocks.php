<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block-editor content (`<!-- wp:name {json} --> ... <!-- /wp:name -->`) split
 * into the readable text it holds and everything else.
 *
 * Only readable text goes to the model, as an ordered map of short segments.
 * Block comments, their JSON, every HTML tag and attribute stay exactly where
 * they are and are never sent, so they come back byte for byte. Three places
 * hold visible copy and are translated in place:
 *
 *  - text between the HTML tags (runs of text and inline tags like <strong>
 *    are one segment, so a sentence is translated whole);
 *  - `alt` and `title` attribute values of the other tags (an <img>);
 *  - string values inside a block's JSON that are visible copy: Nectar's
 *    `content`, button `text`, image `alt` / `title`, screen-reader text, and
 *    the text fields of SCF/ACF blocks (`data`). Replacing one swaps just that
 *    string literal in the raw JSON, re-encoded the way WordPress does.
 *
 * An identical string anywhere in the content is one segment, so the HTML copy
 * and the attribute copy of the same text (Nectar keeps both) stay in step.
 * No WordPress functions are needed, so it can be tested on its own.
 */
class Blocks {

	// WordPress's own block-comment pattern (WP_Block_Parser).
	const COMMENT_RE = '/<!--\s+(?P<closer>\/)?wp:(?P<ns>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>\{(?:(?:[^}]+)|}+(?=})|(?!}\s+\/?-->).)*+\})?\s*(?P<void>\/)?-->/s';

	// Tags whose text is part of the sentence around them.
	const INLINE_TAGS = array( 'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'dfn', 'em', 'i', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr' );

	// Tags whose contents are never copy.
	const SKIP_TAGS = array( 'script', 'style', 'svg', 'textarea', 'pre', 'noscript', 'iframe' );

	// Block attributes (top level) that hold visible copy.
	const COPY_KEYS = array( 'content', 'text', 'label', 'placeholder', 'caption', 'heading', 'description', 'screenReaderText', 'buttonText' );

	// Nested block attributes that hold visible copy.
	const COPY_PATHS = array( 'image.alt', 'image.title', 'link.screenReaderText' );

	// Keys of an SCF/ACF block's `data` that are settings, not copy.
	const DENY_DATA_KEY = '/(^|_)(url|href|link|target|layout|source|post_type|taxonomy|type|transition|mode|style|icon|class|classes|id|ids|slug|name|align|size|color|image|images|order|orderby|filter|loop|autoplay|term|ratio|display|chosen|links|photos|posts|slides)$/i';

	/**
	 * @param string $content Post content.
	 * @return bool Whether it holds block markup.
	 */
	public static function has_blocks( $content ) {
		return false !== strpos( (string) $content, '<!-- wp:' );
	}

	/**
	 * @param string $content Block markup.
	 * @return array<string,string> Segment key => source text, in document order.
	 */
	public static function segments( $content ) {
		return self::parse( $content )['segments'];
	}

	/**
	 * Put translations back. A segment that is missing, empty, or came back with
	 * different HTML tags keeps its source text (and is reported in $warnings).
	 *
	 * @param string   $content      The source block markup.
	 * @param array    $translations Segment key => translated text.
	 * @param string[] $warnings     Filled with one line per segment that was kept as is.
	 * @return string
	 */
	public static function rebuild( $content, array $translations, &$warnings = array() ) {
		$parsed = self::parse( $content );
		$out    = '';

		foreach ( $parsed['parts'] as $part ) {
			if ( isset( $part['raw'] ) ) {
				$out .= $part['raw'];
				continue;
			}

			$key    = $part['seg'];
			$source = $parsed['segments'][ $key ];
			$text   = $source;

			if ( isset( $translations[ $key ] ) && is_string( $translations[ $key ] ) && '' !== trim( $translations[ $key ] ) ) {
				// Keep the source's outer spaces (a JSON copy can end in one its HTML twin keeps outside the text).
				preg_match( '/^(\s*).*?(\s*)$/su', $source, $ws );
				$candidate = $ws[1] . trim( $translations[ $key ] ) . $ws[2];
				if ( self::tags( $candidate ) === self::tags( $source ) ) {
					$text = $candidate;
				} else {
					$warnings[ $key ] = sprintf( '%s: HTML tags changed in translation, kept the source', $key );
				}
			} else {
				$warnings[ $key ] = sprintf( '%s: no translation returned, kept the source', $key );
			}

			if ( $text === $source && isset( $part['orig'] ) ) {
				$out .= $part['orig']; // Unchanged text goes back as the original bytes.
			} elseif ( 'json' === $part['enc'] ) {
				$out .= self::json_token( $text );
			} elseif ( 'attr' === $part['enc'] ) {
				$out .= self::attr_token( $text, $part['q'] );
			} else {
				$out .= $text;
			}
		}

		return $out;
	}

	/**
	 * Split block markup into raw parts and segment references.
	 *
	 * @param string $content Block markup.
	 * @return array{parts:array, segments:array<string,string>}
	 */
	protected static function parse( $content ) {
		$content  = (string) $content;
		$parts    = array();
		$segments = array();
		$by_text  = array();

		// Registers a source string as a segment (same text = same key).
		$register = static function ( $text ) use ( &$segments, &$by_text ) {
			if ( ! isset( $by_text[ $text ] ) ) {
				$key              = sprintf( 's%04d', count( $segments ) + 1 );
				$by_text[ $text ] = $key;
				$segments[ $key ] = $text;
			}
			return $by_text[ $text ];
		};

		$raw = static function ( $text ) use ( &$parts ) {
			if ( '' === $text ) {
				return;
			}
			$last = count( $parts ) - 1;
			if ( $last >= 0 && isset( $parts[ $last ]['raw'] ) ) {
				$parts[ $last ]['raw'] .= $text;
			} else {
				$parts[] = array( 'raw' => $text );
			}
		};

		$offset = 0;
		preg_match_all( self::COMMENT_RE, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		foreach ( $matches as $m ) {
			$start = $m[0][1];
			$whole = $m[0][0];

			// HTML between the previous comment and this one.
			self::html_parts( substr( $content, $offset, $start - $offset ), $raw, $register, $parts );
			$offset = $start + strlen( $whole );

			$attrs = isset( $m['attrs'] ) && '' !== $m['attrs'][0] ? $m['attrs'][0] : '';
			if ( '' === $attrs || ! empty( $m['closer'][0] ) ) {
				$raw( $whole );
				continue;
			}

			$decoded = json_decode( $attrs, true );
			if ( ! is_array( $decoded ) ) {
				$raw( $whole );
				continue;
			}

			$block      = ( isset( $m['ns'] ) ? $m['ns'][0] : '' ) . $m['name'][0];
			$attrs_from = $m['attrs'][1] - $start;
			$tokens     = array();
			$scan_at    = 0;
			self::scan_value( $attrs, $scan_at, array(), $tokens );

			$cursor = 0;
			$raw( substr( $whole, 0, $attrs_from ) );
			foreach ( $tokens as $t ) {
				if ( ! self::is_copy( $block, $t['path'], $t['value'], $decoded ) ) {
					continue;
				}
				$raw( substr( $attrs, $cursor, $t['start'] - $cursor ) );
				$parts[] = array(
					'seg'  => $register( $t['value'] ),
					'enc'  => 'json',
					'orig' => substr( $attrs, $t['start'], $t['end'] - $t['start'] ),
				);
				$cursor  = $t['end'];
			}
			$raw( substr( $attrs, $cursor ) . substr( $whole, $attrs_from + strlen( $attrs ) ) );
		}

		self::html_parts( substr( $content, $offset ), $raw, $register, $parts );

		return array(
			'parts'    => $parts,
			'segments' => $segments,
		);
	}

	/**
	 * Split an HTML stretch into raw markup and text segments.
	 *
	 * @param string   $html     HTML.
	 * @param callable $raw      Appends raw text to the parts.
	 * @param callable $register Registers a segment, returns its key.
	 * @param array    $parts    Parts list (by reference).
	 */
	protected static function html_parts( $html, $raw, $register, array &$parts ) {
		if ( '' === $html ) {
			return;
		}

		$pieces = preg_split( '/(<!--.*?-->|<[^>]+>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$run    = '';
		$skip   = null;

		$flush = static function () use ( &$run, $raw, $register, &$parts ) {
			if ( '' === $run ) {
				return;
			}
			$visible = html_entity_decode( preg_replace( '/<[^>]*>/', '', $run ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( ! preg_match( '/\pL/u', $visible ) ) {
				$raw( $run );
			} else {
				preg_match( '/^(\s*)(.*?)(\s*)$/su', $run, $w );
				$raw( $w[1] );
				$parts[] = array(
					'seg' => $register( $w[2] ),
					'enc' => 'html',
				);
				$raw( $w[3] );
			}
			$run = '';
		};

		foreach ( $pieces as $i => $piece ) {
			if ( '' === $piece ) {
				continue;
			}

			// Even indexes are text, odd ones the tags between them.
			if ( 0 === $i % 2 ) {
				if ( null !== $skip ) {
					$raw( $piece );
				} else {
					$run .= $piece;
				}
				continue;
			}

			$name    = preg_match( '/^<(\/?)\s*([a-zA-Z][a-zA-Z0-9-]*)/', $piece, $t ) ? strtolower( $t[2] ) : '';
			$closing = isset( $t[1] ) && '/' === $t[1];

			if ( null !== $skip ) {
				$raw( $piece );
				if ( $closing && $name === $skip ) {
					$skip = null;
				}
				continue;
			}

			if ( '' !== $name && in_array( $name, self::INLINE_TAGS, true ) ) {
				$run .= $piece;
				continue;
			}

			$flush();
			self::tag_parts( $piece, $raw, $register, $parts );

			if ( ! $closing && in_array( $name, self::SKIP_TAGS, true ) && '/>' !== substr( $piece, -2 ) ) {
				$skip = $name;
			}
		}

		$flush();
	}

	/**
	 * A tag between text runs (not an inline one): its `alt` and `title`
	 * attribute values are copy, the rest stays raw. Nectar keeps an image's alt
	 * and title in the block's JSON too; the same text is the same segment, so
	 * the HTML and JSON copies get one translation and the editor still finds
	 * them equal (otherwise it marks the block "invalid content").
	 *
	 * @param string   $tag      One HTML tag.
	 * @param callable $raw      Appends raw text to the parts.
	 * @param callable $register Registers a segment, returns its key.
	 * @param array    $parts    Parts list (by reference).
	 */
	protected static function tag_parts( $tag, $raw, $register, array &$parts ) {
		if ( '/' === substr( $tag, 1, 1 ) || ! preg_match_all( '/\s(?:alt|title)=(["\'])(.*?)\1/s', $tag, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			$raw( $tag );
			return;
		}

		$cursor = 0;
		foreach ( $m as $a ) {
			$value = $a[2][0];
			$text  = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( ! preg_match( '/\pL/u', $text ) ) {
				continue;
			}
			$raw( substr( $tag, $cursor, $a[2][1] - $cursor ) );
			$parts[] = array(
				'seg'  => $register( $text ),
				'enc'  => 'attr',
				'q'    => $a[1][0],
				'orig' => $value,
			);
			$cursor  = $a[2][1] + strlen( $value );
		}
		$raw( substr( $tag, $cursor ) );
	}

	/**
	 * A string as an HTML attribute value, escaped the way the block editor
	 * serializes one (`&`, the quote, `>`), so the saved block still validates.
	 *
	 * @param string $text  Text.
	 * @param string $quote The attribute's quote character.
	 * @return string Without the quotes.
	 */
	protected static function attr_token( $text, $quote ) {
		$text = preg_replace( '/&(?!(?:[a-z][a-z0-9]*|#\d+|#x[0-9a-f]+);)/i', '&amp;', $text );
		$text = str_replace( '>', '&gt;', $text );
		return '"' === $quote ? str_replace( '"', '&quot;', $text ) : str_replace( "'", '&#039;', $text );
	}

	/**
	 * Find every string VALUE in a raw JSON object: its path, its byte range
	 * (quotes included) and its decoded text. Keys are skipped.
	 *
	 * @param string $json   Raw JSON.
	 * @param int    $i      Read position (by reference).
	 * @param array  $path   Keys leading here.
	 * @param array  $out    Result (by reference).
	 */
	protected static function scan_value( $json, &$i, array $path, array &$out ) {
		$n = strlen( $json );
		while ( $i < $n && ctype_space( $json[ $i ] ) ) {
			++$i;
		}
		if ( $i >= $n ) {
			return;
		}

		$c = $json[ $i ];

		if ( '{' === $c || '[' === $c ) {
			$is_obj = '{' === $c;
			$close  = $is_obj ? '}' : ']';
			$index  = 0;
			++$i;
			while ( $i < $n ) {
				while ( $i < $n && ( ctype_space( $json[ $i ] ) || ',' === $json[ $i ] ) ) {
					++$i;
				}
				if ( $i >= $n ) {
					return;
				}
				if ( $close === $json[ $i ] ) {
					++$i;
					return;
				}
				if ( $is_obj ) {
					$key_end = self::string_end( $json, $i );
					$key     = json_decode( substr( $json, $i, $key_end - $i ), true );
					$i       = $key_end;
					while ( $i < $n && ( ctype_space( $json[ $i ] ) || ':' === $json[ $i ] ) ) {
						++$i;
					}
					self::scan_value( $json, $i, array_merge( $path, array( (string) $key ) ), $out );
				} else {
					self::scan_value( $json, $i, array_merge( $path, array( $index++ ) ), $out );
				}
			}
			return;
		}

		if ( '"' === $c ) {
			$end   = self::string_end( $json, $i );
			$value = json_decode( substr( $json, $i, $end - $i ), true );
			if ( is_string( $value ) ) {
				$out[] = array(
					'path'  => $path,
					'start' => $i,
					'end'   => $end,
					'value' => $value,
				);
			}
			$i = $end;
			return;
		}

		// A number, true, false or null.
		while ( $i < $n && ! in_array( $json[ $i ], array( ',', '}', ']' ), true ) && ! ctype_space( $json[ $i ] ) ) {
			++$i;
		}
	}

	/**
	 * @param string $json Raw JSON.
	 * @param int    $i    Index of a string's opening quote.
	 * @return int Index just past its closing quote.
	 */
	protected static function string_end( $json, $i ) {
		$n = strlen( $json );
		for ( $j = $i + 1; $j < $n; $j++ ) {
			if ( '\\' === $json[ $j ] ) {
				++$j;
			} elseif ( '"' === $json[ $j ] ) {
				return $j + 1;
			}
		}
		return $n;
	}

	/**
	 * Whether a string in a block's JSON is visible copy.
	 *
	 * @param string $block   Block name, e.g. nectar-blocks/text.
	 * @param array  $path    Keys to the string.
	 * @param string $value   The string.
	 * @param array  $attrs   The block's whole decoded attributes.
	 * @return bool
	 */
	protected static function is_copy( $block, array $path, $value, array $attrs ) {
		$copy = false;

		if ( preg_match( '/\pL/u', $value ) && ! preg_match( '#^(https?:|/|\#|var\(|rgba?\(|\.|[\w-]+\.(svg|png|jpe?g|webp|gif)$)#i', $value ) ) {
			$dotted = implode( '.', $path );

			if ( 1 === count( $path ) && in_array( $path[0], self::COPY_KEYS, true ) ) {
				$copy = true;
			} elseif ( in_array( $dotted, self::COPY_PATHS, true ) ) {
				$copy = true;
			} elseif ( 'data' === $path[0] && isset( $path[1] ) && is_array( $attrs['data'] ?? null ) ) {
				$copy = self::is_data_copy( $path, $value, $attrs['data'] );
			}
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters whether a string in a block's JSON attributes is translated.
			 *
			 * @param bool   $copy  Whether it is visible copy.
			 * @param string $block Block name.
			 * @param array  $path  Keys to the string.
			 * @param string $value The string.
			 */
			$copy = (bool) apply_filters( 'pxat_block_attribute_is_copy', $copy, $block, $path, $value );
		}

		return $copy;
	}

	/**
	 * An SCF/ACF block keeps its field values in `data` (field name => value,
	 * with `_name` => field key beside it). Ask ACF for the field's type when it
	 * is loaded, otherwise guess from the name and the text.
	 *
	 * @param array  $path  Keys to the string, starting with data.
	 * @param string $value The string.
	 * @param array  $data  The block's data object.
	 * @return bool
	 */
	protected static function is_data_copy( array $path, $value, array $data ) {
		$name = (string) $path[1];
		if ( '_' === substr( $name, 0, 1 ) ) {
			return false;
		}

		// A link field: only its title is copy.
		if ( 3 === count( $path ) ) {
			return 'title' === $path[2];
		}
		if ( 2 !== count( $path ) ) {
			return false;
		}

		$field_key = isset( $data[ '_' . $name ] ) && is_string( $data[ '_' . $name ] ) ? $data[ '_' . $name ] : '';
		if ( '' !== $field_key && function_exists( 'acf_get_field' ) ) {
			$field = acf_get_field( $field_key );
			if ( is_array( $field ) && ! empty( $field['type'] ) ) {
				return in_array( $field['type'], Fields::ACF_TEXT_TYPES, true );
			}
		}

		if ( preg_match( self::DENY_DATA_KEY, $name ) ) {
			return false;
		}

		// A single plain ASCII word is a setting (latest, wide), not a sentence.
		return (bool) preg_match( '/\s|[^\x00-\x7F]|<\w+/', $value );
	}

	/**
	 * @param string $html HTML.
	 * @return string[] Every tag in it, in order.
	 */
	protected static function tags( $html ) {
		preg_match_all( '/<[^>]*>/', $html, $m );
		return $m[0];
	}

	/**
	 * A string as a JSON literal inside a block comment: json_encode, then the
	 * extra escapes WordPress's serialize_block_attributes() applies.
	 *
	 * @param string $text Text.
	 * @return string With the surrounding quotes.
	 */
	protected static function json_token( $text ) {
		$json = json_encode( $text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress needed here; a plain string cannot fail.
		$json = str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
		// The two outer quotes were escaped by the last replacement: restore them.
		if ( '\\u0022' === substr( $json, 0, 6 ) ) {
			$json = '"' . substr( $json, 6 );
		}
		if ( '\\u0022' === substr( $json, -6 ) ) {
			$json = substr( $json, 0, -6 ) . '"';
		}
		return $json;
	}
}

<?php

namespace RoosterLMS\Import\Lms\Content;

use RoosterLMS\Import\Lms\VideoSource;

defined( 'ABSPATH' ) || exit;

final class ContentPipeline {

	public const IFRAME_HOSTS = array( 'www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com', 'youtube-nocookie.com', 'player.vimeo.com' );

	private array $report = array();

	public function __construct( private readonly Rules $rules, private readonly bool $trusted = false ) {}

	public static function for_source( string $source, ?Rules $rules, bool $trusted ): self {
		$rules = apply_filters( 'rooster_lms_lms_content_rules', $rules, $source );
		return new self( $rules instanceof Rules ? $rules : new class() extends Rules {}, $trusted );
	}

	public static function trusted( bool $adopted, int $author_id ): bool {
		return ! $adopted || ( $author_id > 0 && user_can( $author_id, 'unfiltered_html' ) );
	}

	public function convert( string $html ): array {
		$this->report = array();
		$out          = wp_check_invalid_utf8( $html, true );
		$out          = $this->blocks( $out );
		$out          = $this->shortcodes( $out );
		$out          = $this->sanitise( $out );
		ksort( $this->report );
		return array(
			'html'    => $out,
			'changed' => $out !== $html,
			'report'  => $this->report,
		);
	}

	private function blocks( string $html ): string {
		$spaces = $this->rules->block_namespaces();
		if ( array() === $spaces || ! has_blocks( $html ) ) {
			return $html;
		}
		$found = false;
		foreach ( $spaces as $space ) {
			if ( str_contains( $html, '<!-- wp:' . $space . '/' ) ) {
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return $html;
		}
		return serialize_blocks( $this->walk_blocks( parse_blocks( $html ) ) );
	}

	private function walk_blocks( array $blocks ): array {
		$map = $this->rules->blocks();
		$out = array();
		foreach ( $blocks as $i => $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( '' !== $name && $this->is_source_block( $name ) && 'unwrap' === ( $map[ $name ]['rule'] ?? '' ) ) {
				$this->count( 'block:' . $name . ':unwrap' );
				foreach ( $this->walk_blocks( (array) ( $block['innerBlocks'] ?? array() ) ) as $inner ) {
					$out[] = $inner;
				}
				continue;
			}
			$out[] = $block;
		}
		$blocks = $out;
		foreach ( $blocks as $i => $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( '' !== $name && $this->is_source_block( $name ) ) {
				$rule = $map[ $name ] ?? null;
				if ( null !== $rule && 'block' === ( $rule['rule'] ?? '' ) && '' !== (string) ( $rule['to'] ?? '' ) ) {
					$this->count( 'block:' . $name . ':block' );
					$blocks[ $i ] = array(
						'blockName'    => (string) $rule['to'],
						'attrs'        => self::map_attrs( (array) ( $block['attrs'] ?? array() ), (array) ( $rule['attrs'] ?? array() ), (array) ( $rule['fixed'] ?? array() ) ),
						'innerBlocks'  => array(),
						'innerHTML'    => '',
						'innerContent' => array(),
					);
					continue;
				}
				$this->count( null === $rule ? 'unknown_block:' . $name : 'block:' . $name . ':remove' );
				$comment      = '<!-- rooster-lms: ' . esc_html( $name ) . ' (' . ( null === $rule ? 'unknown' : esc_html( (string) ( $rule['reason'] ?? 'removed' ) ) ) . ') -->';
				$blocks[ $i ] = array(
					'blockName'    => 'core/html',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $comment,
					'innerContent' => array( $comment ),
				);
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $i ]['innerBlocks'] = $this->walk_blocks( $block['innerBlocks'] );
			}
		}
		return $blocks;
	}

	private function is_source_block( string $name ): bool {
		foreach ( $this->rules->block_namespaces() as $space ) {
			if ( str_starts_with( $name, $space . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	private function shortcodes( string $html ): string {
		if ( ! str_contains( $html, '[' ) ) {
			return $html;
		}
		$map  = $this->rules->shortcodes();
		$tags = array_keys( $map );
		$pre  = $this->rules->shortcode_prefixes();
		if ( array() !== $pre && preg_match_all( '/\[\/?([A-Za-z0-9_-]+)/', $html, $m ) ) {
			foreach ( array_unique( $m[1] ) as $tag ) {
				foreach ( $pre as $prefix ) {
					if ( str_starts_with( strtolower( $tag ), strtolower( $prefix ) ) ) {
						$tags[] = $tag;
						break;
					}
				}
			}
		}
		$tags = array_values( array_unique( array_map( 'strval', $tags ) ) );
		if ( array() === $tags ) {
			return $html;
		}
		$regex = '/' . get_shortcode_regex( $tags ) . '/s';
		return (string) preg_replace_callback(
			$regex,
			function ( array $m ) use ( $map ): string {
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return $m[0];
				}
				$tag     = $m[2];
				$rule    = $map[ $tag ] ?? null;
				$content = $m[5] ?? '';
				if ( null === $rule ) {
					$this->count( 'unknown_shortcode:' . $tag );
					return '<!-- rooster-lms: shortcode ' . esc_html( $tag ) . ' (unknown) -->';
				}
				$kind = (string) ( $rule['rule'] ?? 'remove' );
				$this->count( 'shortcode:' . $tag . ':' . $kind );
				switch ( $kind ) {
					case 'shortcode':
						$attrs = self::map_attrs( (array) ( shortcode_parse_atts( $m[3] ) ?: array() ), (array) ( $rule['attrs'] ?? array() ), (array) ( $rule['fixed'] ?? array() ) );
						$out   = '[' . sanitize_key( (string) ( $rule['to'] ?? '' ) );
						foreach ( $attrs as $key => $value ) {
							$out .= ' ' . sanitize_key( (string) $key ) . '="' . str_replace( array( '"', '[', ']' ), '', (string) ( is_scalar( $value ) ? $value : '' ) ) . '"';
						}
						return $out . ']';
					case 'unwrap':
						return '' === $content ? '' : $this->shortcodes( $content );
					case 'text':
						return (string) ( $rule['text'] ?? '' );
					default:
						return '<!-- rooster-lms: shortcode ' . esc_html( $tag ) . ' (' . esc_html( (string) ( $rule['reason'] ?? 'removed' ) ) . ') -->';
				}
			},
			$html
		);
	}

	private function sanitise( string $html ): string {
		if ( $this->trusted ) {
			return $html;
		}
		$kept = array();
		$html = (string) preg_replace_callback(
			'/<iframe\b[^>]*>.*?<\/iframe>|<iframe\b[^>]*\/?>/is',
			function ( array $m ) use ( &$kept ): string {
				$frame = self::safe_iframe( $m[0] );
				if ( '' === $frame ) {
					$this->count( 'iframe_dropped' );
					return '';
				}
				$kept[] = $frame;
				return '%%ROOSTER_IFRAME_' . ( count( $kept ) - 1 ) . '%%';
			},
			$html
		);
		$safe = wp_kses_post( $html );
		if ( $safe !== $html ) {
			list( $tags, $attrs )   = self::tags( $html );
			list( $left, $remains ) = self::tags( $safe );
			$removed                = 0;
			foreach ( $tags as $tag => $n ) {
				$removed += max( 0, $n - ( $left[ $tag ] ?? 0 ) );
			}
			$counts = array(
				'kses_removed'    => $removed,
				'kses_attributes' => max( 0, $attrs - $remains ),
			);
			foreach ( $counts as $key => $n ) {
				if ( $n > 0 ) {
					$this->report[ $key ] = ( $this->report[ $key ] ?? 0 ) + $n;
				}
			}
		}
		$html = $safe;
		foreach ( $kept as $i => $frame ) {
			$html = str_replace( '%%ROOSTER_IFRAME_' . $i . '%%', $frame, $html );
		}
		return $html;
	}

	private static function tags( string $html ): array {
		$tags  = array();
		$attrs = 0;
		if ( preg_match_all( '/<([a-zA-Z][a-zA-Z0-9-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $tag ) {
				$name          = strtolower( $tag[1] );
				$tags[ $name ] = ( $tags[ $name ] ?? 0 ) + 1;
				$attrs        += (int) preg_match_all( '/\s[a-zA-Z_:][-a-zA-Z0-9_:.]*\s*=/', $tag[2] );
			}
		}
		return array( $tags, $attrs );
	}

	public static function safe_iframe( string $tag ): string {
		if ( 1 !== preg_match( '/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $tag, $src ) ) {
			return '';
		}
		$url  = html_entity_decode( $src[1], ENT_QUOTES );
		$url  = str_starts_with( $url, '//' ) ? 'https:' . $url : $url;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! in_array( $host, self::IFRAME_HOSTS, true ) ) {
			return '';
		}
		$attrs = ' src="' . esc_url( $url ) . '"';
		foreach ( array( 'title', 'width', 'height', 'allow' ) as $name ) {
			if ( 1 === preg_match( '/\b' . $name . '\s*=\s*["\']([^"\']*)["\']/i', $tag, $v ) ) {
				$attrs .= ' ' . $name . '="' . esc_attr( $v[1] ) . '"';
			}
		}
		if ( 1 === preg_match( '/\ballowfullscreen\b/i', $tag ) ) {
			$attrs .= ' allowfullscreen';
		}
		return '<iframe' . $attrs . '></iframe>';
	}

	public function extract_media( string $html ): ?array {
		$body = trim( $html );
		if ( '' === $body ) {
			return null;
		}
		if ( has_blocks( $body ) ) {
			$blocks = array_values( array_filter( parse_blocks( $body ), static fn( array $b ): bool => null !== $b['blockName'] || '' !== trim( (string) $b['innerHTML'] ) ) );
			if ( 1 !== count( $blocks ) ) {
				return null;
			}
			$block = $blocks[0];
			$name  = (string) $block['blockName'];
			if ( 'core/embed' === $name && is_string( $block['attrs']['url'] ?? null ) ) {
				$body = (string) $block['attrs']['url'];
			} elseif ( 'core/video' === $name && 1 === preg_match( '/<video\b[^>]*\bsrc="([^"]+)"/i', (string) $block['innerHTML'], $m ) ) {
				$body = html_entity_decode( $m[1], ENT_QUOTES );
			} elseif ( in_array( $name, array( 'core/shortcode', 'core/html', 'core/paragraph', 'core/freeform' ), true ) ) {
				$body = trim( (string) $block['innerHTML'] );
			} else {
				return null;
			}
		}
		$body = trim( (string) preg_replace( '#</?p\b[^>]*>#i', '', $body ) );
		$tags = array_merge( array( 'video', 'embed' ), $this->rules->video_shortcodes() );
		if ( 1 === preg_match( '/^' . get_shortcode_regex( $tags ) . '$/s', $body, $m ) ) {
			$atts = shortcode_parse_atts( $m[3] );
			$atts = is_array( $atts ) ? $atts : array();
			$url  = '';
			foreach ( array( 'src', 'mp4', 'url', 'webm', 'm4v' ) as $key ) {
				if ( is_string( $atts[ $key ] ?? null ) && '' !== $atts[ $key ] ) {
					$url = $atts[ $key ];
					break;
				}
			}
			$url   = '' !== $url ? $url : trim( (string) ( $m[5] ?? '' ) );
			$media = '' !== $url ? VideoSource::parse( $url ) : null;
			$media = $media ?? ( in_array( $m[2], array( 'video', 'embed' ), true ) ? null : VideoSource::parse( $body ) );
		} elseif ( 1 === preg_match( '/^<iframe\b[^>]*>\s*(<\/iframe>)?$/is', $body ) ) {
			$media = VideoSource::parse( $body );
		} elseif ( 1 === preg_match( '#^https?://\S+$#i', $body ) ) {
			$media = VideoSource::parse( $body );
		} else {
			return null;
		}
		return null === $media ? null : array(
			'media' => $media,
			'html'  => '',
		);
	}

	public function convert_elementor( string $json ): array {
		$this->report = array();
		$data         = json_decode( $json, true );
		$changed      = false;
		if ( is_array( $data ) && array() !== $this->rules->elementor_prefixes() ) {
			$data = $this->walk_elements( $data, $changed );
		}
		ksort( $this->report );
		return array(
			'json'    => $changed ? (string) wp_json_encode( $data ) : $json,
			'changed' => $changed,
			'report'  => $this->report,
		);
	}

	private function walk_elements( array $elements, bool &$changed ): array {
		$map = $this->rules->elementor();
		foreach ( $elements as $i => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$type = (string) ( $element['widgetType'] ?? '' );
			if ( '' !== $type && $this->is_source_widget( $type ) ) {
				$changed  = true;
				$rule     = $map[ $type ] ?? null;
				$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
				$advanced = array_filter( $settings, static fn( $k ): bool => str_starts_with( (string) $k, '_' ), ARRAY_FILTER_USE_KEY );
				if ( null !== $rule && 'widget' === ( $rule['rule'] ?? '' ) && '' !== (string) ( $rule['to'] ?? '' ) ) {
					$this->count( 'widget:' . $type . ':widget' );
					$element['widgetType'] = (string) $rule['to'];
					$element['settings']   = array_merge( self::map_attrs( $settings, (array) ( $rule['settings'] ?? array() ), (array) ( $rule['fixed'] ?? array() ) ), $advanced );
				} else {
					$this->count( null === $rule ? 'unknown_widget:' . $type : 'widget:' . $type . ':drop' );
					$element['widgetType'] = 'html';
					$element['settings']   = array_merge( array( 'html' => '<!-- rooster-lms: ' . esc_html( $type ) . ' (' . ( null === $rule ? 'unknown' : esc_html( (string) ( $rule['reason'] ?? 'removed' ) ) ) . ') -->' ), $advanced );
				}
			}
			if ( is_array( $element['elements'] ?? null ) && array() !== $element['elements'] ) {
				$element['elements'] = $this->walk_elements( $element['elements'], $changed );
			}
			$elements[ $i ] = $element;
		}
		return $elements;
	}

	private function is_source_widget( string $type ): bool {
		foreach ( $this->rules->elementor_prefixes() as $prefix ) {
			if ( str_starts_with( $type, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function map_attrs( array $source, array $map, array $fixed ): array {
		$out = array();
		foreach ( $map as $ours => $theirs ) {
			if ( array_key_exists( (string) $theirs, $source ) ) {
				$out[ (string) $ours ] = $source[ (string) $theirs ];
			}
		}
		return array_merge( $out, $fixed );
	}

	private function count( string $key ): void {
		$this->report[ $key ] = ( $this->report[ $key ] ?? 0 ) + 1;
	}
}

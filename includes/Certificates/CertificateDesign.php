<?php

namespace RoosterLMS\Certificates;

defined( 'ABSPATH' ) || exit;

final class CertificateDesign {

	public const VERSION = 2;

	public const PAPERS       = array( 'a4', 'letter' );
	public const ORIENTATIONS = array( 'landscape', 'portrait' );
	public const FITS         = array( 'cover', 'contain', 'stretch' );
	public const TONES        = array( 'white', 'dark' );
	public const SOURCES      = array( 'image', 'org_logo', 'org_signature_1', 'org_signature_2', 'site_logo' );

	public const ANCHORS = array( 'c', 'tl', 'tc', 'tr', 'bl', 'bc', 'br' );

	public const ELEMENTS_MAX = 8;
	public const VEIL_MAX     = 90;
	public const WIDTH_MIN    = 5;
	public const WIDTH_MAX    = 200;
	public const CAPTION_MAX  = 120;

	private const V1_LOGOS     = array( 'none', 'org', 'site', 'image' );
	private const V1_POSITIONS = array( 'tl', 'tc', 'tr', 'bl', 'bc', 'br' );
	private const V1_SIZE_MIN  = 10;
	private const V1_SIZE_MAX  = 90;
	private const V1_INSET     = 20;

	private const V1_SOURCES = array(
		'org'   => 'org_logo',
		'site'  => 'site_logo',
		'image' => 'image',
	);

	public function __construct(
		public readonly string $paper = 'a4',
		public readonly string $orientation = 'landscape',
		public readonly string $bg_color = '',
		public readonly int $bg_image = 0,
		public readonly string $bg_fit = 'cover',
		public readonly string $veil_tone = 'white',
		public readonly int $veil_strength = 0,
		public readonly array $elements = array(),
		public readonly string $bg_art = ''
	) {
	}

	public static function from( $raw ): self {
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		$raw = is_array( $raw ) ? $raw : array();
		if ( self::VERSION !== (int) ( $raw['v'] ?? 0 ) ) {
			$raw = self::from_v1( $raw );
		}
		$bg       = is_array( $raw['bg'] ?? null ) ? $raw['bg'] : array();
		$veil     = is_array( $raw['veil'] ?? null ) ? $raw['veil'] : array();
		$elements = array();
		$ids      = array();
		foreach ( is_array( $raw['elements'] ?? null ) ? array_values( $raw['elements'] ) : array() as $item ) {
			if ( count( $elements ) >= self::ELEMENTS_MAX ) {
				break;
			}
			$element = self::element( $item, $ids );
			if ( null !== $element ) {
				$ids[ $element['id'] ] = true;
				$elements[]            = $element;
			}
		}
		return new self(
			self::pick( $raw['paper'] ?? null, self::PAPERS, 'a4' ),
			self::pick( $raw['orientation'] ?? null, self::ORIENTATIONS, 'landscape' ),
			is_string( $bg['color'] ?? null ) ? (string) sanitize_hex_color( (string) $bg['color'] ) : '',
			absint( $bg['image'] ?? 0 ),
			self::pick( $bg['fit'] ?? null, self::FITS, 'cover' ),
			self::pick( $veil['tone'] ?? null, self::TONES, 'white' ),
			max( 0, min( self::VEIL_MAX, (int) round( (float) ( is_numeric( $veil['strength'] ?? null ) ? $veil['strength'] : 0 ) ) ) ),
			$elements,
			Artwork::pick( $bg['art'] ?? '' )
		);
	}

	private static function from_v1( array $v1 ): array {
		$out  = array(
			'v'           => self::VERSION,
			'paper'       => 'a4',
			'orientation' => 'landscape',
			'bg'          => array(
				'color' => $v1['bg_color'] ?? '',
				'image' => $v1['bg_image'] ?? 0,
				'fit'   => $v1['bg_fit'] ?? 'cover',
			),
			'elements'    => array(),
		);
		$logo = self::pick( $v1['logo'] ?? null, self::V1_LOGOS, 'none' );
		if ( 'none' === $logo ) {
			return $out;
		}
		$pos               = self::pick( $v1['logo_pos'] ?? null, self::V1_POSITIONS, 'tc' );
		list( $w, $h )     = self::sheet_mm( 'a4', 'landscape' );
		$x                 = array(
			'l' => self::V1_INSET / $w * 100,
			'c' => 50,
			'r' => ( $w - self::V1_INSET ) / $w * 100,
		)[ $pos[1] ];
		$y                 = 't' === $pos[0] ? self::V1_INSET / $h * 100 : ( $h - self::V1_INSET ) / $h * 100;
		$out['elements'][] = array(
			'id'     => 'e1',
			'source' => self::V1_SOURCES[ $logo ],
			'image'  => 'image' === $logo ? absint( $v1['logo_image'] ?? 0 ) : 0,
			'x'      => $x,
			'y'      => $y,
			'w'      => max( self::V1_SIZE_MIN, min( self::V1_SIZE_MAX, absint( $v1['logo_size'] ?? 30 ) ) ),
			'anchor' => $pos,
		);
		return $out;
	}

	private static function element( $item, array $ids ): ?array {
		if ( ! is_array( $item ) || ! in_array( $item['source'] ?? null, self::SOURCES, true ) ) {
			return null;
		}
		$id = is_string( $item['id'] ?? null ) ? (string) $item['id'] : '';
		if ( 1 !== preg_match( '/^[a-z0-9]{1,8}$/', $id ) || isset( $ids[ $id ] ) ) {
			$n = 1;
			while ( isset( $ids[ 'e' . $n ] ) ) {
				++$n;
			}
			$id = 'e' . $n;
		}
		$num     = static fn( $v, float $min, float $max, float $fallback ): float => round( max( $min, min( $max, is_numeric( $v ) ? (float) $v : $fallback ) ), 4 );
		$caption = is_array( $item['caption'] ?? null ) ? $item['caption'] : array();
		$text    = static fn( $v ): string => is_string( $v ) ? mb_substr( sanitize_text_field( $v ), 0, self::CAPTION_MAX ) : '';
		$image   = 'image' === $item['source'];
		return array(
			'id'      => $id,
			'source'  => (string) $item['source'],
			'image'   => $image ? absint( $item['image'] ?? 0 ) : 0,
			'x'       => $num( $item['x'] ?? null, 0, 100, 50 ),
			'y'       => $num( $item['y'] ?? null, 0, 100, 50 ),
			'w'       => round( $num( $item['w'] ?? null, self::WIDTH_MIN, self::WIDTH_MAX, 40 ), 1 ),
			'anchor'  => self::pick( $item['anchor'] ?? null, self::ANCHORS, 'c' ),
			'caption' => array(
				'name' => $image ? $text( $caption['name'] ?? null ) : '',
				'role' => $image ? $text( $caption['role'] ?? null ) : '',
			),
		);
	}

	private static function pick( $value, array $allowed, string $fallback ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	public static function sheet_mm( string $paper, string $orientation ): array {
		$size = 'letter' === $paper ? array( 279.4, 215.9 ) : array( 297.0, 210.0 );
		return 'portrait' === $orientation ? array( $size[1], $size[0] ) : $size;
	}

	public function sheet(): array {
		return self::sheet_mm( $this->paper, $this->orientation );
	}

	public function to_array(): array {
		$elements = array();
		foreach ( $this->elements as $e ) {
			$item = array(
				'id'     => $e['id'],
				'source' => $e['source'],
			);
			if ( 'image' === $e['source'] ) {
				$item['image'] = $e['image'];
			}
			$item += array(
				'x' => $e['x'],
				'y' => $e['y'],
				'w' => $e['w'],
			);
			if ( 'c' !== $e['anchor'] ) {
				$item['anchor'] = $e['anchor'];
			}
			if ( '' !== $e['caption']['name'] || '' !== $e['caption']['role'] ) {
				$item['caption'] = $e['caption'];
			}
			$elements[] = $item;
		}
		$bg = array(
			'color' => $this->bg_color,
			'image' => $this->bg_image,
			'fit'   => $this->bg_fit,
		);
		if ( '' !== $this->bg_art ) {
			$bg['art'] = $this->bg_art;
		}
		return array(
			'v'           => self::VERSION,
			'paper'       => $this->paper,
			'orientation' => $this->orientation,
			'bg'          => $bg,
			'veil'        => array(
				'tone'     => $this->veil_tone,
				'strength' => $this->veil_strength,
			),
			'elements'    => $elements,
		);
	}

	public function is_plain(): bool {
		return 'a4' === $this->paper && 'landscape' === $this->orientation && '' === $this->bg_color && 0 === $this->bg_image
			&& '' === $this->bg_art && 0 === $this->veil_strength && array() === $this->elements;
	}

	public function with_background_image( int $image, string $fit ): self {
		return new self( $this->paper, $this->orientation, $this->bg_color, max( 0, $image ), self::pick( $fit, self::FITS, 'cover' ), $this->veil_tone, $this->veil_strength, $this->elements, $this->bg_art );
	}

	public function sheet_style(): string {
		$css = '' !== $this->bg_color ? 'background-color:' . $this->bg_color . ';' : '';
		$src = ImageRules::print_url( $this->bg_image );
		if ( '' !== $src ) {
			$size = array(
				'cover'   => 'cover',
				'contain' => 'contain',
				'stretch' => '100% 100%',
			)[ $this->bg_fit ];
			$css .= 'background-image:url("' . esc_url_raw( $src ) . '");background-size:' . $size . ';background-position:center;background-repeat:no-repeat;';
		} elseif ( '' !== $this->art_url() ) {
			$css .= 'background-image:url("' . esc_url_raw( $this->art_url() ) . '");background-size:cover;background-position:center;background-repeat:no-repeat;';
		}
		return $css;
	}

	public function art_url(): string {
		return '' === ImageRules::print_url( $this->bg_image ) ? Artwork::url( $this->bg_art ) : '';
	}

	public function sheet_classes(): array {
		$classes = array( 'is-' . $this->paper, 'is-' . $this->orientation );
		if ( '' !== ImageRules::print_url( $this->bg_image ) ) {
			$classes[] = 'has-image';
		} elseif ( '' !== $this->art_url() ) {
			$classes[] = 'has-image';
			$classes[] = 'has-art';
			if ( Artwork::is_dark( $this->bg_art ) ) {
				$classes[] = 'is-art-dark';
			}
		}
		if ( $this->veil_strength > 0 ) {
			$classes[] = 'has-veil';
			if ( 'dark' === $this->veil_tone ) {
				$classes[] = 'is-veil-dark';
			}
		}
		return $classes;
	}

	public function page_css(): string {
		list( $w, $h ) = $this->sheet();
		$css           = '.rooster-lms-certificate-page__sheet{width:' . self::num( $w ) . 'mm;aspect-ratio:' . self::num( $w ) . ' / ' . self::num( $h ) . ';' . $this->sheet_style() . '}';
		$css          .= '@page{size:' . ( 'letter' === $this->paper ? 'letter' : 'A4' ) . ' ' . $this->orientation . ';margin:0}';
		$css          .= '@media print{.rooster-lms-certificate-page__sheet{width:' . self::num( $w ) . 'mm;height:' . self::num( $h ) . 'mm}}';
		if ( $this->veil_strength > 0 ) {
			$css .= '.rooster-lms-certificate-page__veil{background:rgba(' . ( 'dark' === $this->veil_tone ? '0,0,0' : '255,255,255' ) . ',' . self::num( $this->veil_strength / 100 ) . ')}';
		}
		foreach ( $this->elements as $e ) {
			$css .= '#rooster-lms-cert-el-' . $e['id'] . '{' . self::place( $e ) . 'width:' . self::num( (float) $e['w'] ) . 'mm}';
		}
		return $css;
	}

	public static function place( array $e ): string {
		$a    = 'c' === $e['anchor'] ? 'cc' : (string) $e['anchor'];
		$css  = 'r' === $a[1] ? 'right:' . self::num( 100 - (float) $e['x'] ) . '%;' : 'left:' . self::num( (float) $e['x'] ) . '%;';
		$css .= 'b' === $a[0] ? 'bottom:' . self::num( 100 - (float) $e['y'] ) . '%;' : 'top:' . self::num( (float) $e['y'] ) . '%;';
		if ( 'cc' === $a ) {
			$css .= 'transform:translate(-50%,-50%);';
		} elseif ( 'c' === $a[1] ) {
			$css .= 'transform:translateX(-50%);';
		}
		return $css;
	}

	private static function num( float $v ): string {
		$s = rtrim( rtrim( sprintf( '%.4F', $v ), '0' ), '.' );
		return '' === $s || '-0' === $s ? '0' : $s;
	}
}

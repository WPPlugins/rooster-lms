<?php

namespace RoosterLMS\Certificates;

defined( 'ABSPATH' ) || exit;

final class CertificateDesign {

	public const FITS      = array( 'cover', 'contain', 'stretch' );
	public const LOGOS     = array( 'none', 'org', 'site', 'image' );
	public const POSITIONS = array( 'tl', 'tc', 'tr', 'bl', 'bc', 'br' );

	public const SIZE_MIN = 10;
	public const SIZE_MAX = 90;

	public function __construct(
		public readonly string $bg_color = '',
		public readonly int $bg_image = 0,
		public readonly string $bg_fit = 'cover',
		public readonly string $logo = 'none',
		public readonly int $logo_image = 0,
		public readonly string $logo_pos = 'tc',
		public readonly int $logo_size = 30
	) {}

	public static function from( $raw ): self {
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		$raw   = is_array( $raw ) ? $raw : array();
		$color = is_string( $raw['bg_color'] ?? null ) ? (string) sanitize_hex_color( (string) $raw['bg_color'] ) : '';
		$pick  = static fn( string $key, array $allowed, string $default ): string => in_array( $raw[ $key ] ?? null, $allowed, true ) ? (string) $raw[ $key ] : $default;
		return new self(
			$color,
			absint( $raw['bg_image'] ?? 0 ),
			$pick( 'bg_fit', self::FITS, 'cover' ),
			$pick( 'logo', self::LOGOS, 'none' ),
			absint( $raw['logo_image'] ?? 0 ),
			$pick( 'logo_pos', self::POSITIONS, 'tc' ),
			max( self::SIZE_MIN, min( self::SIZE_MAX, absint( $raw['logo_size'] ?? 30 ) ) )
		);
	}

	public function to_array(): array {
		return array(
			'bg_color'   => $this->bg_color,
			'bg_image'   => $this->bg_image,
			'bg_fit'     => $this->bg_fit,
			'logo'       => $this->logo,
			'logo_image' => $this->logo_image,
			'logo_pos'   => $this->logo_pos,
			'logo_size'  => $this->logo_size,
		);
	}

	public function is_plain(): bool {
		return '' === $this->bg_color && 0 === $this->bg_image && 'none' === $this->logo;
	}

	public function sheet_style(): string {
		$css = '' !== $this->bg_color ? 'background-color:' . $this->bg_color . ';' : '';
		$src = $this->bg_image > 0 ? wp_get_attachment_image_url( $this->bg_image, 'full' ) : false;
		if ( is_string( $src ) && '' !== $src ) {
			$size = array(
				'cover'   => 'cover',
				'contain' => 'contain',
				'stretch' => '100% 100%',
			)[ $this->bg_fit ];
			$css .= 'background-image:url("' . esc_url_raw( $src ) . '");background-size:' . $size . ';background-position:center;background-repeat:no-repeat;';
		}
		return $css;
	}

	public function logo_html( int $org_logo, string $alt ): string {
		$id = match ( $this->logo ) {
			'org' => $org_logo,
			'site' => (int) get_theme_mod( 'custom_logo' ),
			'image' => $this->logo_image,
			default => 0,
		};
		$src = $id > 0 ? wp_get_attachment_image_url( $id, 'large' ) : false;
		if ( ! is_string( $src ) || '' === $src ) {
			return '';
		}
		return '<img class="rooster-lms-certificate-page__logo is-' . esc_attr( $this->logo_pos ) . '" src="' . esc_url( $src ) . '" alt="' . esc_attr( $alt ) . '" style="width:' . (int) $this->logo_size . 'mm" />';
	}
}

<?php

namespace RoosterLMS\Certificates;

defined( 'ABSPATH' ) || exit;

final class ImageRules {

	public const DPI_PRINT   = 300;
	public const DPI_MINIMUM = 150;
	public const MAX_BYTES   = 8388608;

	public const LEVEL_PRINT   = 'print';
	public const LEVEL_SOFT    = 'soft';
	public const LEVEL_REFUSED = 'refused';

	public const ROLE_BACKGROUND = 'background';
	public const ROLE_ELEMENT    = 'element';

	public const TYPES = array(
		self::ROLE_BACKGROUND => array( 'image/jpeg', 'image/png', 'image/webp' ),
		self::ROLE_ELEMENT    => array( 'image/png', 'image/webp', 'image/jpeg' ),
	);

	public static function sheet_mm( string $paper, string $orientation ): array {
		return CertificateDesign::sheet_mm( $paper, $orientation );
	}

	public static function required_px( string $paper, string $orientation, int $dpi = self::DPI_PRINT ): array {
		list( $w, $h ) = self::sheet_mm( $paper, $orientation );
		return array( (int) round( $w / 25.4 * $dpi ), (int) round( $h / 25.4 * $dpi ) );
	}

	public static function check( int $attachment_id, float $placed_w_mm, string $role ): array {
		$image = self::image( $attachment_id );
		if ( null === $image ) {
			return self::refused( __( 'This file is not an image the certificate can use.', 'rooster-lms' ) );
		}
		$dpi = $placed_w_mm > 0 ? self::dpi( $image['width'], $placed_w_mm ) : 0;
		return self::judge( $image, $dpi, $role, array() );
	}

	public static function check_background( int $attachment_id, string $paper, string $orientation, string $fit ): array {
		$image = self::image( $attachment_id );
		if ( null === $image ) {
			return self::refused( __( 'This file is not an image the certificate can use.', 'rooster-lms' ) );
		}
		list( $w, $h ) = self::sheet_mm( $paper, $orientation );
		$across        = self::dpi( $image['width'], $w );
		$down          = self::dpi( $image['height'], $h );
		$dpi           = 'contain' === $fit ? max( $across, $down ) : min( $across, $down );
		$notes         = array();
		$image_land    = $image['width'] > $image['height'];
		$sheet_land    = 'landscape' === $orientation;
		if ( 'cover' === $fit && $image['width'] !== $image['height'] && $image_land !== $sheet_land ) {
			$notes[] = $image_land
				? __( 'A landscape image covering a portrait sheet is cropped at its sides.', 'rooster-lms' )
				: __( 'A portrait image covering a landscape sheet is cropped at its top and bottom.', 'rooster-lms' );
		}
		$result = self::judge( $image, $dpi, self::ROLE_BACKGROUND, $notes );
		if ( self::LEVEL_PRINT !== $result['level'] && in_array( $image['type'], self::TYPES[ self::ROLE_BACKGROUND ], true ) ) {
			list( $px_w, $px_h ) = self::required_px( $paper, $orientation );
			/* translators: 1: paper and orientation, e.g. "A4 landscape"; 2: width in pixels; 3: height in pixels. */
			$result['notes'][] = sprintf( __( 'For print quality on %1$s the image needs %2$s × %3$s px.', 'rooster-lms' ), self::paper_label( $paper, $orientation ), number_format_i18n( $px_w ), number_format_i18n( $px_h ) );
		}
		return $result;
	}

	public static function guard( CertificateDesign $posted, CertificateDesign $stored ): array {
		if ( $posted->bg_image <= 0 ) {
			return array( $posted, '' );
		}
		$same = $posted->bg_image === $stored->bg_image && $posted->bg_fit === $stored->bg_fit && $posted->paper === $stored->paper && $posted->orientation === $stored->orientation;
		if ( $same ) {
			return array( $posted, '' );
		}
		$check = self::check_background( $posted->bg_image, $posted->paper, $posted->orientation, $posted->bg_fit );
		if ( self::LEVEL_REFUSED !== $check['level'] ) {
			return array( $posted, '' );
		}
		/* translators: %s: why the image was refused. */
		$reason = sprintf( __( 'The background was not changed: %s', 'rooster-lms' ), implode( ' ', $check['notes'] ) );
		return array( $posted->with_background_image( $stored->bg_image, $stored->bg_fit ), $reason );
	}

	public static function config(): array {
		$sheets = array();
		foreach ( CertificateDesign::PAPERS as $paper ) {
			foreach ( CertificateDesign::ORIENTATIONS as $orientation ) {
				$sheets[ $paper . '-' . $orientation ] = array(
					'mm'      => self::sheet_mm( $paper, $orientation ),
					'print'   => self::required_px( $paper, $orientation ),
					'minimum' => self::required_px( $paper, $orientation, self::DPI_MINIMUM ),
					'label'   => self::paper_label( $paper, $orientation ),
				);
			}
		}
		return array(
			'dpi'      => array(
				'print'   => self::DPI_PRINT,
				'minimum' => self::DPI_MINIMUM,
			),
			'types'    => array(
				'background' => self::TYPES[ self::ROLE_BACKGROUND ],
				'element'    => array( 'image/png', 'image/webp' ),
				'warned'     => array( 'image/jpeg' ),
			),
			'maxBytes' => self::MAX_BYTES,
			'sheets'   => $sheets,
		);
	}

	public static function paper_label( string $paper, string $orientation ): string {
		$portrait = 'portrait' === $orientation;
		if ( 'letter' === $paper ) {
			return $portrait ? __( 'US Letter portrait', 'rooster-lms' ) : __( 'US Letter landscape', 'rooster-lms' );
		}
		return $portrait ? __( 'A4 portrait', 'rooster-lms' ) : __( 'A4 landscape', 'rooster-lms' );
	}

	private static function judge( array $image, int $dpi, string $role, array $notes ): array {
		$background = self::ROLE_ELEMENT !== $role;
		if ( ! in_array( $image['type'], self::TYPES[ $background ? self::ROLE_BACKGROUND : self::ROLE_ELEMENT ], true ) ) {
			$notes[] = $background
				? __( 'Use a JPEG, PNG or WebP image.', 'rooster-lms' )
				: __( 'Use a PNG or WebP image with a transparent background.', 'rooster-lms' );
			return array(
				'dpi'   => $dpi,
				'level' => self::LEVEL_REFUSED,
				'notes' => $notes,
			);
		}
		$level = self::DPI_PRINT <= $dpi ? self::LEVEL_PRINT : self::LEVEL_SOFT;
		if ( $background && $dpi < self::DPI_MINIMUM ) {
			$level = self::LEVEL_REFUSED;
			/* translators: 1: the image's dots per inch where it prints; 2: the least that is accepted. */
			$notes[] = sprintf( __( 'It prints at %1$d dpi: too low to print, at least %2$d dpi is needed.', 'rooster-lms' ), $dpi, self::DPI_MINIMUM );
		} elseif ( self::LEVEL_SOFT === $level ) {
			/* translators: 1: the image's dots per inch where it prints; 2: the dots per inch that print sharp. */
			$notes[] = sprintf( __( 'It prints at %1$d dpi: fine on screen, soft in print (%2$d dpi prints sharp).', 'rooster-lms' ), $dpi, self::DPI_PRINT );
		}
		if ( ! $background && 'image/jpeg' === $image['type'] ) {
			$level   = self::LEVEL_PRINT === $level ? self::LEVEL_SOFT : $level;
			$notes[] = __( 'A JPEG has no transparency: it prints with a white box around it. A PNG or WebP prints cleanly.', 'rooster-lms' );
		}
		if ( $image['bytes'] > self::MAX_BYTES ) {
			$level   = self::LEVEL_PRINT === $level ? self::LEVEL_SOFT : $level;
			$notes[] = __( 'The file is over 8 MB: the certificate opens slowly. Save it smaller.', 'rooster-lms' );
		}
		if ( $background && self::LEVEL_PRINT === $level && array() !== $notes ) {
			$level = self::LEVEL_SOFT;
		}
		return array(
			'dpi'   => $dpi,
			'level' => $level,
			'notes' => array_values( $notes ),
		);
	}

	private static function refused( string $note ): array {
		return array(
			'dpi'   => 0,
			'level' => self::LEVEL_REFUSED,
			'notes' => array( $note ),
		);
	}

	private static function dpi( int $px, float $mm ): int {
		return $mm > 0 ? (int) round( $px / ( $mm / 25.4 ) ) : 0;
	}

	public static function print_url( int $attachment_id ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}
		if ( '' !== self::original_path( $attachment_id ) ) {
			$url = wp_get_original_image_url( $attachment_id );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		$url = wp_get_attachment_image_url( $attachment_id, 'full' );
		return is_string( $url ) ? $url : '';
	}

	private static function original_path( int $attachment_id ): string {
		$full = get_attached_file( $attachment_id );
		if ( ! is_string( $full ) || ! preg_match( '/-scaled\.[a-z0-9]+$/i', $full ) ) {
			return '';
		}
		$original = wp_get_original_image_path( $attachment_id );
		return is_string( $original ) && $original !== $full && is_file( $original ) ? $original : '';
	}

	private static function image( int $attachment_id ): ?array {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return null;
		}
		$meta  = wp_get_attachment_metadata( $attachment_id );
		$type  = (string) get_post_mime_type( $attachment_id );
		$width = is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0;
		$high  = is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0;
		$bytes = is_array( $meta ) ? (int) ( $meta['filesize'] ?? 0 ) : 0;
		$file  = get_attached_file( $attachment_id );
		$orig  = self::original_path( $attachment_id );
		if ( '' !== $orig ) {
			$size = wp_getimagesize( $orig );
			if ( is_array( $size ) && (int) $size[0] > 0 && (int) $size[1] > 0 ) {
				$width = (int) $size[0];
				$high  = (int) $size[1];
				$file  = $orig;
				$bytes = 0;
			}
		}
		if ( $width <= 0 || $high <= 0 || ! str_starts_with( $type, 'image/' ) ) {
			return null;
		}
		if ( $bytes <= 0 ) {
			$bytes = is_string( $file ) && is_file( $file ) ? (int) filesize( $file ) : 0;
		}
		return array(
			'width'  => $width,
			'height' => $high,
			'type'   => $type,
			'bytes'  => $bytes,
		);
	}
}

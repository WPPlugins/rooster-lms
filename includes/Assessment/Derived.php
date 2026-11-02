<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class Derived {

	public const MEDIA_IMAGE = 1;

	public const MEDIA_AUDIO = 2;

	public const MEDIA_VIDEO = 4;

	public static function option_count( array $options ): int {
		$n = 0;
		foreach ( $options as $option ) {
			if ( is_array( $option ) && 0 === (int) ( $option['side'] ?? 0 ) ) {
				++$n;
			}
		}
		return min( 255, $n );
	}

	public static function word_count( string ...$texts ): int {
		$n = 0;
		foreach ( $texts as $text ) {
			if ( '' === $text ) {
				continue;
			}
			$plain = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$plain = (string) preg_replace( '/\[\[\d{1,3}\]\]|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', ' ', $plain );
			$n    += (int) preg_match_all( '/[\p{L}\p{N}]+(?:[\'’\-][\p{L}\p{N}]+)*/u', $plain );
		}
		return min( 65535, $n );
	}

	public static function words_of_display( string $text, array $options, array $meta ): int {
		$texts = array( $text );
		foreach ( $options as $option ) {
			if ( is_array( $option ) ) {
				$texts[] = (string) ( $option['label'] ?? '' );
			}
		}
		if ( isset( $meta['stimulus']['text'] ) && is_string( $meta['stimulus']['text'] ) ) {
			$texts[] = $meta['stimulus']['text'];
		}
		return self::word_count( ...$texts );
	}

	public static function words_of_texts( array $texts ): int {
		$list = array( (string) ( $texts['text'] ?? '' ) );
		foreach ( (array) ( $texts['labels'] ?? array() ) as $key => $label ) {
			$key = (string) $key;
			if ( '_stimulus' === $key || ( ! str_starts_with( $key, '_' ) && ! str_starts_with( $key, 'fb:' ) ) ) {
				$list[] = (string) $label;
			}
		}
		return self::word_count( ...$list );
	}

	public static function media( array $meta, array $options, callable $mime_of ): int {
		$bits = 0;
		if ( (int) ( $meta['image'] ?? 0 ) > 0 ) {
			$bits |= self::MEDIA_IMAGE;
		}
		foreach ( $options as $option ) {
			if ( is_array( $option ) && (int) ( $option['image'] ?? 0 ) > 0 ) {
				$bits |= self::MEDIA_IMAGE;
				break;
			}
		}
		foreach ( array( (int) ( $meta['media'] ?? 0 ), (int) ( $meta['stimulus']['media'] ?? 0 ) ) as $attachment ) {
			if ( $attachment <= 0 ) {
				continue;
			}
			$mime = strtolower( (string) $mime_of( $attachment ) );
			if ( str_starts_with( $mime, 'audio/' ) ) {
				$bits |= self::MEDIA_AUDIO;
			} elseif ( str_starts_with( $mime, 'video/' ) ) {
				$bits |= self::MEDIA_VIDEO;
			} elseif ( str_starts_with( $mime, 'image/' ) ) {
				$bits |= self::MEDIA_IMAGE;
			}
		}
		return $bits;
	}

	public static function mime_of( int $attachment_id ): string {
		$mime = get_post_mime_type( $attachment_id );
		return is_string( $mime ) ? $mime : '';
	}

	public static function of_display( QuestionDisplay $display, ?callable $mime_of = null ): array {
		$mime_of ??= array( self::class, 'mime_of' );
		return array(
			'option_count' => self::option_count( $display->options ),
			'word_count'   => self::words_of_display( $display->text, $display->options, $display->meta ),
			'media'        => self::media( $display->meta, $display->options, $mime_of ),
		);
	}
}

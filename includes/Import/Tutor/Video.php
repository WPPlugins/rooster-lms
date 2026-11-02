<?php

namespace RoosterLMS\Import\Tutor;

use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\VideoSource;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaSource;

defined( 'ABSPATH' ) || exit;

final class Video {

	public static function media( $video ): ?array {
		if ( ! is_array( $video ) ) {
			return null;
		}
		$source = strtolower( RawReader::str( $video['source'] ?? '' ) );
		$source = str_starts_with( $source, 'source_' ) ? substr( $source, 7 ) : $source;
		$value  = match ( $source ) {
			'youtube' => RawReader::str( $video['source_youtube'] ?? '' ),
			'vimeo' => RawReader::str( $video['source_vimeo'] ?? '' ),
			'embedded' => RawReader::str( $video['source_embedded'] ?? '' ),
			'external_url' => RawReader::str( $video['source_external_url'] ?? '' ),
			'shortcode' => RawReader::str( $video['source_shortcode'] ?? '' ),
			'html5' => (string) RawReader::int( $video['source_video_id'] ?? 0 ),
			default => '',
		};
		if ( '' === $value || '0' === $value ) {
			return null;
		}
		$out = array(
			'kind'          => MediaKind::VIDEO,
			'source'        => MediaSource::EXTERNAL,
			'attachment_id' => 0,
			'url'           => '',
			'embed'         => '',
			'ref'           => '',
			'poster_id'     => self::attachment( $video['poster'] ?? null ),
		);
		if ( 'html5' === $source ) {
			$id = (int) $value;
			if ( 'attachment' !== get_post_type( $id ) ) {
				return null;
			}
			$out['source']        = MediaSource::FILE;
			$out['attachment_id'] = $id;
		} elseif ( 'shortcode' === $source ) {
			$out['source'] = MediaSource::SHORTCODE;
			$out['embed']  = $value;
		} else {
			$parsed = VideoSource::parse( $value );
			if ( null === $parsed ) {
				return null;
			}
			$out['source'] = $parsed['source'];
			$out['url']    = $parsed['url'];
			$out['embed']  = $parsed['embed'];
			$out['ref']    = $parsed['ref'];
		}
		$seconds = self::runtime( $video['runtime'] ?? null );
		if ( null !== $seconds ) {
			$out['duration_sec'] = $seconds;
		}
		return $out;
	}

	public static function runtime( $runtime ): ?int {
		if ( ! is_array( $runtime ) ) {
			return null;
		}
		$sec = RawReader::int( $runtime['hours'] ?? 0 ) * 3600 + RawReader::int( $runtime['minutes'] ?? 0 ) * 60 + RawReader::int( $runtime['seconds'] ?? 0 );
		return $sec > 0 ? $sec : null;
	}

	public static function attachment( $value ): int {
		$id = is_numeric( $value ) ? (int) $value : ( is_string( $value ) && '' !== trim( $value ) ? (int) attachment_url_to_postid( trim( $value ) ) : 0 );
		return $id > 0 && 'attachment' === get_post_type( $id ) ? $id : 0;
	}
}

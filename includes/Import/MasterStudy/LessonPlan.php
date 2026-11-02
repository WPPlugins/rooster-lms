<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class LessonPlan {

	public const SECTIONS = 'sections';
	public const LESSONS  = 'lessons';
	public const SCOS     = 'scos';
	public const SINGLE   = 'single';

	private const TONOS = array(
		'ά' => 'α',
		'έ' => 'ε',
		'ή' => 'η',
		'ί' => 'ι',
		'ό' => 'ο',
		'ύ' => 'υ',
		'ώ' => 'ω',
		'ΐ' => 'ϊ',
		'ΰ' => 'ϋ',
		'Ά' => 'Α',
		'Έ' => 'Ε',
		'Ή' => 'Η',
		'Ί' => 'Ι',
		'Ό' => 'Ο',
		'Ύ' => 'Υ',
		'Ώ' => 'Ω',
	);

	public static function build( array $plans, string $home, array $fallback ): array {
		$plans = array_filter( $plans, 'is_array' );
		if ( ! isset( $plans[ $home ] ) ) {
			$home = (string) array_key_first( $plans );
		}
		$base     = $plans[ $home ] ?? null;
		$kind     = is_array( $base ) ? (string) ( $base['kind'] ?? self::SINGLE ) : self::SINGLE;
		$mismatch = false;
		if ( self::SINGLE !== $kind ) {
			foreach ( $plans as $plan ) {
				if ( self::shape( $plan ) !== self::shape( $base ) ) {
					$mismatch = true;
				}
			}
		}
		if ( null === $base || self::SINGLE === $kind || $mismatch ) {
			$titles = array();
			foreach ( array_unique( array_merge( array_keys( $plans ), array_keys( $fallback ) ) ) as $lang ) {
				$plan            = $plans[ $lang ] ?? null;
				$title           = is_array( $plan ) && self::SINGLE === (string) ( $plan['kind'] ?? '' ) ? (string) ( $plan['lessons'][0]['title'] ?? '' ) : '';
				$title           = '' !== $title ? $title : ( is_array( $plan ) ? (string) ( $plan['title'] ?? '' ) : '' );
				$titles[ $lang ] = '' !== $title ? $title : (string) ( $fallback[ $lang ] ?? '' );
			}
			return array(
				'kind'     => self::SINGLE,
				'reason'   => $mismatch ? 'mismatch' : ( is_array( $base ) ? (string) ( $base['reason'] ?? '' ) : 'no_plan' ),
				'mismatch' => $mismatch,
				'sections' => array(),
				'lessons'  => array(
					array(
						'section' => -1,
						'flags'   => 0,
						'keys'    => array_fill_keys( array_keys( $plans ), '' ),
						'titles'  => $titles,
					),
				),
			);
		}
		$sections = array();
		foreach ( (array) $base['sections'] as $j => $unused ) {
			$row = array();
			foreach ( $plans as $lang => $plan ) {
				$row[ $lang ] = self::section_title( (string) ( $plan['sections'][ $j ]['title'] ?? '' ) );
			}
			$sections[] = $row;
		}
		$lessons = array();
		foreach ( (array) $base['lessons'] as $k => $lesson ) {
			$keys   = array();
			$titles = array();
			foreach ( $plans as $lang => $plan ) {
				$keys[ $lang ]   = (string) ( $plan['lessons'][ $k ]['key'] ?? '' );
				$title           = trim( (string) ( $plan['lessons'][ $k ]['title'] ?? '' ) );
				$titles[ $lang ] = '' !== $title ? $title : trim( (string) ( $fallback[ $lang ] ?? '' ) . ' ' . ( $k + 1 ) );
			}
			$lessons[] = array(
				'section' => (int) ( $lesson['section'] ?? -1 ),
				'flags'   => (int) ( $lesson['flags'] ?? 0 ),
				'keys'    => $keys,
				'titles'  => $titles,
			);
		}
		return array(
			'kind'     => $kind,
			'reason'   => '',
			'mismatch' => false,
			'sections' => $sections,
			'lessons'  => $lessons,
		);
	}

	public static function section_title( string $title ): string {
		$title = trim( (string) preg_replace( '/\s+/u', ' ', $title ) );
		return mb_strtoupper( strtr( $title, self::TONOS ), 'UTF-8' );
	}

	public static function signature( array $plan ): string {
		$lessons = array();
		foreach ( $plan['lessons'] as $lesson ) {
			$keys   = $lesson['keys'];
			$titles = $lesson['titles'];
			ksort( $keys );
			ksort( $titles );
			$lessons[] = array( $lesson['section'], $lesson['flags'], $keys, $titles );
		}
		$sections = array();
		foreach ( $plan['sections'] as $row ) {
			ksort( $row );
			$sections[] = $row;
		}
		return sha1( (string) wp_json_encode( array( $plan['kind'], $sections, $lessons ) ) );
	}

	private static function shape( array $plan ): string {
		return (string) wp_json_encode(
			array(
				(string) ( $plan['kind'] ?? '' ),
				count( (array) ( $plan['sections'] ?? array() ) ),
				array_map( static fn( $l ): int => (int) ( is_array( $l ) ? ( $l['section'] ?? -1 ) : -1 ), (array) ( $plan['lessons'] ?? array() ) ),
			)
		);
	}
}

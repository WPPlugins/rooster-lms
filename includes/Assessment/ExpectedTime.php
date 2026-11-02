<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class ExpectedTime {

	public const BASE = array(
		'single'    => 20,
		'truefalse' => 10,
		'multiple'  => 30,
		'gaps'      => 30,
		'short'     => 30,
		'order'     => 40,
		'match'     => 45,
		'essay'     => 300,
		'rating'    => 10,
		'h5p'       => 60,
		'hotspot'   => 20,
		'label'     => 40,
		'mark'      => 30,
	);

	public const BASE_DEFAULT = 30;

	public const WPM_DEFAULT = 200;

	public static function of( array $question, string $lang ): int {
		$own = $question['expected_time_sec'] ?? null;
		if ( is_numeric( $own ) && (int) $own > 0 ) {
			return (int) $own;
		}
		$type    = self::type_slug( $question['qtype'] ?? null );
		$skill   = $question['skill_time_sec'] ?? null;
		$words   = self::words( $question, $lang );
		$wpm     = (int) ( Settings::get( 'reading_wpm' ) ?? self::WPM_DEFAULT );
		$seconds = self::compute( $type, is_numeric( $skill ) && (int) $skill > 0 ? (int) $skill : null, $words, $wpm );
		$filtered = apply_filters( 'rooster_lms_expected_time', $seconds, $question, $lang );
		return is_numeric( $filtered ) ? max( 1, (int) round( (float) $filtered ) ) : $seconds;
	}

	public static function compute( string $type, ?int $skill_time, int $words, int $wpm ): int {
		$base = null !== $skill_time && $skill_time > 0 ? $skill_time : ( self::BASE[ $type ] ?? self::BASE_DEFAULT );
		$wpm  = $wpm > 0 ? $wpm : self::WPM_DEFAULT;
		return max( 1, (int) round( $base + max( 0, $words ) / $wpm * 60 ) );
	}

	public static function facts( array $question_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $question_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT q.id, q.qtype, q.expected_time_sec, k.default_time_sec, s.lang, s.word_count FROM %i q LEFT JOIN %i k ON k.id = q.eff_skill_id LEFT JOIN %i s ON s.version_id = q.version_id WHERE q.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ), Db::table( 'skills' ), Db::table( 'question_snapshots' ) ), $ids ) ) as $row ) {
			$id = (int) $row['id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'                => $id,
					'qtype'             => (int) $row['qtype'],
					'expected_time_sec' => null === $row['expected_time_sec'] ? null : (int) $row['expected_time_sec'],
					'skill_time_sec'    => null === $row['default_time_sec'] ? null : (int) $row['default_time_sec'],
					'words'             => array(),
				);
			}
			if ( null !== $row['lang'] ) {
				$out[ $id ]['words'][ (string) $row['lang'] ] = (int) $row['word_count'];
			}
		}
		return $out;
	}

	private static function words( array $question, string $lang ): int {
		$words = is_array( $question['words'] ?? null ) ? $question['words'] : array();
		if ( isset( $words[ $lang ] ) && is_numeric( $words[ $lang ] ) ) {
			return (int) $words[ $lang ];
		}
		if ( isset( $words[''] ) && is_numeric( $words[''] ) ) {
			return (int) $words[''];
		}
		return is_numeric( $question['word_count'] ?? null ) ? (int) $question['word_count'] : 0;
	}

	private static function type_slug( $type ): string {
		if ( $type instanceof QuestionType ) {
			return $type->slug();
		}
		if ( is_int( $type ) || ( is_string( $type ) && ctype_digit( $type ) ) ) {
			$case = QuestionType::tryFrom( (int) $type );
			return null === $case ? '' : $case->slug();
		}
		return is_string( $type ) ? $type : '';
	}
}

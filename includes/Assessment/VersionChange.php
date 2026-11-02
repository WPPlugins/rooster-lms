<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum VersionChange: int {
	case KEY       = 1;
	case TYPE      = 2;
	case POINTS    = 4;
	case STRUCTURE = 8;
	case FORCED    = 16;

	public static function between( QuestionKey $a, float $pa, QuestionDisplay $da, QuestionKey $b, float $pb, QuestionDisplay $db, int $revision_bumped ): int {
		$mask = 0;
		if ( $a->type !== $b->type ) {
			$mask |= self::TYPE->value;
		} elseif ( $a->to_json() !== $b->to_json() ) {
			$mask |= self::KEY->value;
		}
		if ( abs( round( $pa, 2 ) - round( $pb, 2 ) ) >= 0.005 ) {
			$mask |= self::POINTS->value;
		}
		$sets = static function ( array $values ): array {
			sort( $values, SORT_STRING );
			return $values;
		};
		if ( $a->type === $b->type ) {
			$structure = $sets( $da->uuids( 0 ) ) !== $sets( $db->uuids( 0 ) ) || $sets( $da->uuids( 1 ) ) !== $sets( $db->uuids( 1 ) ) || $sets( $da->gaps ) !== $sets( $db->gaps );
		} else {
			$structure = $a->type->uses_options() && $b->type->uses_options() && $sets( $da->uuids( 0 ) ) !== $sets( $db->uuids( 0 ) );
		}
		if ( $structure ) {
			$mask |= self::STRUCTURE->value;
		}
		if ( $revision_bumped > 0 ) {
			$mask |= self::FORCED->value;
		}
		return $mask;
	}

	public static function slugs( int $mask ): array {
		$out = array();
		foreach ( self::cases() as $case ) {
			if ( 0 !== ( $mask & $case->value ) ) {
				$out[] = $case->slug();
			}
		}
		return $out;
	}

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::KEY => __( 'Answer key', 'rooster-lms' ),
			self::TYPE => __( 'Question type', 'rooster-lms' ),
			self::POINTS => __( 'Points', 'rooster-lms' ),
			self::STRUCTURE => __( 'Options added or removed', 'rooster-lms' ),
			self::FORCED => __( 'Saved as a new version', 'rooster-lms' ),
		};
	}
}

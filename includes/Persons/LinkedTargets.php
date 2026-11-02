<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class LinkedTargets {

	public const OPTION = 'rooster_lms_person_targets';

	public const CAP = 2000;

	private const TYPES = array( 1, 2, 3 );

	private static bool $dirty = false;

	private static bool $hooked = false;

	public static function changed(): void {
		self::$dirty = true;
		if ( ! self::$hooked && function_exists( 'add_action' ) ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'settle' ) );
		}
	}

	public static function settle(): void {
		if ( self::$dirty ) {
			self::rebuild();
		}
	}

	public static function rebuild(): void {
		self::$dirty = false;
		try {
			$rows = Db::rows(

					'SELECT DISTINCT target_type AS t, target_id AS id FROM %i WHERE state = %d AND target_type IN (%d, %d, %d) UNION SELECT DISTINCT g.owner_type AS t, g.owner_id AS id FROM %i g JOIN %i l ON l.target_type = %d AND l.target_id = g.id AND l.state = %d WHERE g.state IN (%d, %d) AND g.owner_type IN (%d, %d, %d)',
					Db::table( 'person_links' ),
					LinkState::ACTIVE->value,
					PersonTarget::COURSE->value,
					PersonTarget::LESSON->value,
					PersonTarget::CATEGORY->value,
					Db::table( 'person_groups' ),
					Db::table( 'person_links' ),
					PersonTarget::COMMITTEE->value,
					LinkState::ACTIVE->value,
					GroupState::ACTIVE->value,
					GroupState::HIDDEN->value,
					PersonTarget::COURSE->value,
					PersonTarget::LESSON->value,
					PersonTarget::CATEGORY->value

			);
		} catch ( \RoosterLMS\Data\DbError $e ) {
			unset( $e );
			return;
		}
		$index = array_fill_keys( self::TYPES, array() );
		foreach ( $rows as $row ) {
			$type = (int) $row['t'];
			if ( isset( $index[ $type ] ) ) {
				$index[ $type ][] = (int) $row['id'];
			}
		}
		foreach ( $index as $type => $ids ) {
			$ids = array_values( array_unique( $ids ) );
			sort( $ids );
			$index[ $type ] = count( $ids ) > self::CAP ? null : $ids;
		}
		if ( get_option( self::OPTION, null ) !== $index ) {
			update_option( self::OPTION, $index, true );
		}
	}

	public static function any( array $refs ): bool {
		if ( array() === $refs ) {
			return false;
		}
		if ( self::$dirty ) {
			self::rebuild();
		}
		$index = get_option( self::OPTION, null );
		if ( ! is_array( $index ) ) {
			return true;
		}
		foreach ( $refs as $ref ) {
			$type = $ref[0];
			if ( ! in_array( $type->value, self::TYPES, true ) ) {
				return true;
			}
			$list = $index[ $type->value ] ?? null;
			if ( ! is_array( $list ) || in_array( (int) $ref[1], $list, true ) ) {
				return true;
			}
		}
		return false;
	}
}

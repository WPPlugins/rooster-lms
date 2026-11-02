<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Data\Db;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

final class OrgMatch {

	private const STOP = array( 'ομαδα', 'εργο', 'επιτροπη', 'ο', 'η', 'το', 'οι', 'τα', 'του', 'τησ', 'των', 'τον', 'την', 'και', 'για', 'στο', 'στη', 'στην', 'team', 'group', 'project', 'committee', 'board', 'working', 'the', 'of', 'and', 'for' );

	private const ENDINGS = array( 'εισ', 'ου', 'ων', 'ασ', 'ησ', 'οσ', 'εσ', 'ισ', 'υσ', 'σ', 'α', 'η', 'ο', 'ε', 'ι', 'υ', 'ω' );

	private const ORGS_READ = 500;

	private static ?array $stop = null;

	private static ?array $orgs = null;

	public static function stem( string $word ): string {
		if ( 1 === preg_match( '/^[a-z0-9]+$/', $word ) ) {
			return strlen( $word ) > 3 && str_ends_with( $word, 's' ) && ! str_ends_with( $word, 'ss' ) ? substr( $word, 0, -1 ) : $word;
		}
		foreach ( self::ENDINGS as $ending ) {
			$cut = mb_strlen( $ending, 'UTF-8' );
			if ( str_ends_with( $word, $ending ) && mb_strlen( $word, 'UTF-8' ) - $cut >= 3 ) {
				return mb_substr( $word, 0, -$cut, 'UTF-8' );
			}
		}
		return $word;
	}

	public static function tokens( string $name ): array {
		if ( null === self::$stop ) {
			self::$stop = array();
			foreach ( self::STOP as $word ) {
				self::$stop[ self::stem( $word ) ] = true;
			}
		}
		$out = array();
		foreach ( explode( ' ', Fold::fold( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) ) as $word ) {
			if ( mb_strlen( $word, 'UTF-8' ) < 2 || isset( self::$stop[ $word ] ) ) {
				continue;
			}
			$stem = self::stem( $word );
			if ( ! isset( self::$stop[ $stem ] ) && ! in_array( $stem, $out, true ) ) {
				$out[] = $stem;
			}
		}
		return $out;
	}

	public static function best( string $name, array $orgs ): int {
		$want = self::tokens( $name );
		if ( array() === $want ) {
			return 0;
		}
		$best  = 0;
		$score = null;
		$tie   = false;
		foreach ( $orgs as $id => $org ) {
			$have   = self::tokens( (string) $org );
			$shared = count( array_intersect( $want, $have ) );
			if ( 0 === $shared || ( $shared < count( $have ) && $shared < count( $want ) ) ) {
				continue;
			}
			$key = array( $shared, -abs( count( $have ) - count( $want ) ) );
			if ( null === $score || $key > $score ) {
				$score = $key;
				$best  = (int) $id;
				$tie   = false;
			} elseif ( $key === $score ) {
				$tie = true;
			}
		}
		return $tie ? 0 : $best;
	}

	public static function orgs(): array {
		if ( null === self::$orgs ) {
			self::$orgs = array();
			foreach ( Db::rows( 'SELECT id, name FROM %i WHERE status = %d ORDER BY id LIMIT %d', Db::table( 'orgs' ), OrgStatus::ACTIVE->value, self::ORGS_READ ) as $row ) {
				self::$orgs[ (int) $row['id'] ] = (string) $row['name'];
			}
		}
		return self::$orgs;
	}

	public static function forget(): void {
		self::$orgs = null;
	}
}

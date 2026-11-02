<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Lineage {

	public static function of( int $question_id ): string {
		$row = Db::row( 'SELECT global_uuid, origin_uuid FROM %i WHERE id = %d', Db::table( 'questions' ), $question_id );
		return null === $row ? '' : self::from_row( $row );
	}

	public static function of_many( array $question_ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $question_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, global_uuid, origin_uuid FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = self::from_row( $row );
		}
		return $out;
	}

	public static function from_row( array $row ): string {
		$origin = (string) ( $row['origin_uuid'] ?? '' );
		if ( '' !== $origin ) {
			return $origin;
		}
		$global = (string) ( $row['global_uuid'] ?? '' );
		return '' !== $global ? $global : (string) ( $row['uuid'] ?? '' );
	}

	public static function identities_for( array $block_uuids ): array {
		$uuids = array_values( array_unique( array_map( 'strval', $block_uuids ) ) );
		if ( array() === $uuids ) {
			return array();
		}
		$heads = array();
		foreach ( Db::rows( 'SELECT uuid, global_uuid, origin_uuid FROM %i WHERE uuid IN (' . implode( ',', array_fill( 0, count( $uuids ), '%s' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'questions' ) ), $uuids ) ) as $row ) {
			if ( ! isset( $heads[ (string) $row['uuid'] ] ) ) {
				$heads[ (string) $row['uuid'] ] = self::from_row( $row );
			}
		}
		$out = array();
		foreach ( $uuids as $uuid ) {
			$out[ $uuid ] = isset( $heads[ $uuid ] )
				? array(
					'global_uuid' => wp_generate_uuid4(),
					'origin_uuid' => $heads[ $uuid ],
				)
				: array(
					'global_uuid' => $uuid,
					'origin_uuid' => null,
				);
		}
		return $out;
	}

	public static function identity_values( string $block_uuid ): SqlPart {
		$identity = self::identities_for( array( $block_uuid ) )[ $block_uuid ];
		$part     = SqlPart::of( '%s, %s, ', $block_uuid, $identity['global_uuid'] );
		return null === $identity['origin_uuid'] ? $part->add( 'NULL' ) : $part->add( SqlPart::of( '%s', $identity['origin_uuid'] ) );
	}

	public static function record_copies( int $from_unit, int $to_unit, array $map ): int {
		if ( array() === $map ) {
			return 0;
		}
		$olds = array_keys( $map );
		$rows = Db::rows( 'SELECT uuid, global_uuid, origin_uuid FROM %i WHERE unit_id = %d AND uuid IN (' . implode( ',', array_fill( 0, count( $olds ), '%s' ) ) . ')', array_merge( array( Db::table( 'questions' ), $from_unit ), $olds ) );
		if ( array() === $rows ) {
			return 0;
		}
		$cases = array();
		$news  = array();
		foreach ( $rows as $row ) {
			$new     = $map[ (string) $row['uuid'] ];
			$cases[] = SqlPart::of( 'WHEN %s THEN %s', $new, self::from_row( $row ) );
			$news[]  = SqlPart::of( '%s', $new );
		}
		return Db::query(
			SqlPart::of( 'UPDATE %i SET origin_uuid = CASE uuid ', Db::table( 'questions' ) )
				->add( SqlPart::join( ' ', $cases ) )
				->add( SqlPart::of( ' END WHERE unit_id = %d AND uuid IN (', $to_unit ) )
				->add( SqlPart::join( ', ', $news ) )
				->add( ')' )
		);
	}

	public static function diverge_if_changed( int $question_id, int $version_id ): bool {
		return array() !== self::diverge_many( array( $question_id => $version_id ) );
	}

	public static function diverge_many( array $versions ): array {
		$pairs = array();
		foreach ( $versions as $question => $version ) {
			if ( (int) $question > 0 && (int) $version > 0 ) {
				$pairs[ (int) $question ] = (int) $version;
			}
		}
		if ( array() === $pairs ) {
			return array();
		}
		$rows  = Db::rows(
			'SELECT c.id, cv.changes, cv.answer_key AS c_key, cs.display AS c_display, h.id AS h_id, hv.answer_key AS h_key, hs.display AS h_display FROM %i c JOIN %i cv ON cv.question_id = c.id AND cv.id IN (' . implode( ',', array_fill( 0, count( $pairs ), '%d' ) ) . ") LEFT JOIN %i cs ON cs.version_id = cv.id AND cs.lang = '' LEFT JOIN %i h ON h.global_uuid = c.origin_uuid AND h.id <> c.id LEFT JOIN %i hv ON hv.id = h.version_id LEFT JOIN %i hs ON hs.version_id = h.version_id AND hs.lang = '' WHERE c.origin_uuid IS NOT NULL AND c.id IN (" . implode( ',', array_fill( 0, count( $pairs ), '%d' ) ) . ')',
			array_merge(
				array( Db::table( 'questions' ), Db::table( 'question_versions' ) ),
				array_values( $pairs ),
				array( Db::table( 'question_snapshots' ), Db::table( 'questions' ), Db::table( 'question_versions' ), Db::table( 'question_snapshots' ) ),
				array_keys( $pairs )
			)
		);
		$split = array();
		foreach ( $rows as $row ) {
			if ( self::diverges( (int) $row['changes'], (string) $row['c_key'], null === $row['c_display'] ? null : (string) $row['c_display'], null === $row['h_id'] ? null : (string) $row['h_key'], null === $row['h_display'] ? null : (string) $row['h_display'] ) ) {
				$split[] = (int) $row['id'];
			}
		}
		if ( array() !== $split ) {
			Db::query( 'UPDATE %i SET origin_uuid = NULL, calib_epoch = 1 WHERE id IN (' . implode( ',', array_fill( 0, count( $split ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ) ), $split ) );
		}
		return $split;
	}

	public static function diverges( int $changes, string $key, ?string $display, ?string $head_key, ?string $head_disp ): bool {
		if ( 0 !== ( $changes & ( VersionChange::TYPE->value | VersionChange::STRUCTURE->value ) ) ) {
			return true;
		}
		if ( null === $head_key ) {
			return false;
		}
		$mine   = QuestionKey::from_json( $key );
		$theirs = QuestionKey::from_json( $head_key );
		if ( $mine->type !== $theirs->type ) {
			return true;
		}
		$a = null === $display ? null : QuestionDisplay::from_json( $display );
		$b = null === $head_disp ? null : QuestionDisplay::from_json( $head_disp );
		if ( null === $a || null === $b || self::uuid_sets( $a ) === self::uuid_sets( $b ) ) {
			return $mine->to_json() !== $theirs->to_json();
		}
		return self::equivalence( $mine, $a ) !== self::equivalence( $theirs, $b );
	}

	public static function equivalence( QuestionKey $key, QuestionDisplay $display ): string {
		$tokens = array();
		$seen   = array();
		foreach ( $display->options as $option ) {
			$label           = Normaliser::fold( trim( html_entity_decode( wp_strip_all_tags( (string) ( $option['label'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), true, true );
			$base            = (int) ( $option['side'] ?? 0 ) . ':' . $label;
			$seen[ $base ]   = ( $seen[ $base ] ?? 0 ) + 1;
			$uuid            = (string) $option['uuid'];
			$tokens[ $uuid ] = $base . '#' . $seen[ $base ];
		}
		foreach ( array_values( $display->gaps ) as $i => $gap ) {
			$tokens[ (string) $gap ] = 'g#' . ( $i + 1 );
		}
		$swap = static function ( $value ) use ( &$swap, $tokens ) {
			if ( is_string( $value ) ) {
				return $tokens[ $value ] ?? $value;
			}
			if ( ! is_array( $value ) ) {
				return $value;
			}
			if ( array_is_list( $value ) ) {
				return array_map( $swap, $value );
			}
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $tokens[ (string) $k ] ?? (string) $k ] = $swap( $v );
			}
			ksort( $out, SORT_STRING );
			return $out;
		};
		$data = json_decode( $key->to_json(), true );
		$data = $swap( is_array( $data ) ? $data : array() );
		foreach ( array( 'correct', 'answers' ) as $set ) {
			if ( isset( $data[ $set ] ) && is_array( $data[ $set ] ) ) {
				sort( $data[ $set ], SORT_STRING );
			}
		}
		$sides = array( array(), array() );
		foreach ( $display->options as $option ) {
			$side             = 1 === (int) ( $option['side'] ?? 0 ) ? 1 : 0;
			$sides[ $side ][] = $tokens[ (string) $option['uuid'] ];
		}
		sort( $sides[0], SORT_STRING );
		sort( $sides[1], SORT_STRING );
		return sha1( (string) wp_json_encode( array( $data, $sides, count( $display->gaps ) ) ) );
	}

	private static function uuid_sets( QuestionDisplay $display ): array {
		$left  = $display->uuids( 0 );
		$right = $display->uuids( 1 );
		$gaps  = array_values( array_map( 'strval', $display->gaps ) );
		sort( $left, SORT_STRING );
		sort( $right, SORT_STRING );
		sort( $gaps, SORT_STRING );
		return array( $left, $right, $gaps );
	}
}

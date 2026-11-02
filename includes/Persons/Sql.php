<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class Sql {

	public static function update( string $table, int $id, array $set ): int {
		if ( array() === $set ) {
			return 0;
		}
		$parts = array();
		$args  = array( Db::table( $table ) );
		foreach ( $set as $column => $value ) {
			if ( null === $value ) {
				$parts[] = '%i = NULL';
				$args[]  = $column;
				continue;
			}
			$parts[] = '%i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[]  = $column;
			$args[]  = is_int( $value ) ? $value : (string) $value;
		}
		$args[] = $id;
		return Db::query( 'UPDATE %i SET ' . implode( ', ', $parts ) . ' WHERE id = %d', $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- constant SQL with %i column names and placeholders only; every value is a replacement.
	}

	public static function in( array $ids ): SqlPart {
		global $wpdb;
		$ids = array_values( array_map( 'intval', $ids ) );
		return SqlPart::of( ' IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids );
	}

	public static function insert( string $table, array $row ): int {
		$columns = array();
		$marks   = array();
		$names   = array();
		$values  = array();
		foreach ( $row as $column => $value ) {
			$columns[] = '%i';
			$names[]   = $column;
			if ( null === $value ) {
				$marks[] = 'NULL';
				continue;
			}
			$marks[]  = is_int( $value ) ? '%d' : '%s';
			$values[] = is_int( $value ) ? $value : (string) $value;
		}
		Db::query( 'INSERT INTO %i (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $marks ) . ')', array_merge( array( Db::table( $table ) ), $names, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant SQL with %i column names and placeholders only; every value is a replacement.
		return Db::insert_id();
	}

	public static function duplicate( DbError $e, ErrorCode $code, array $data = array() ): never {
		if ( 1062 === $e->errno ) {
			DomainError::raise( $code, $data );
		}
		throw $e;
	}

	public static function managed_groups_where( int $user_id ): SqlPart {
		global $wpdb;
		$scope = \RoosterLMS\Orgs\OrgScope::for_user( $user_id );
		if ( $scope->is_site_wide() ) {
			return SqlPart::of( '' );
		}
		$parts = array();
		foreach ( $scope->scoped_org_ids( \RoosterLMS\Orgs\MemberRole::MANAGER->value ) as $org_id ) {
			if ( $scope->can_manage( $org_id ) ) {
				$parts[] = SqlPart::of( '( ( g.owner_type = %d AND g.owner_id = %d ) OR ( g.owner_type = %d AND g.owner_id IN ( SELECT u.id FROM %i u WHERE u.org_id = %d ) ) )', PersonTarget::ORG->value, $org_id, PersonTarget::ORG_UNIT->value, Db::table( 'org_units' ), $org_id );
				continue;
			}
			$units = $scope->unit_scope( $org_id, \RoosterLMS\Orgs\MemberRole::MANAGER->value );
			if ( is_array( $units ) && array() !== $units ) {
				$parts[] = SqlPart::of( '( g.owner_type = %d AND g.owner_id IN ( SELECT p.descendant_id FROM %i p WHERE 1 = 1', PersonTarget::ORG_UNIT->value, Db::table( 'org_unit_paths' ) )->add( SqlPart::and_in( 'p.ancestor_id', $units ) )->add( ' ) )' );
			}
		}
		return array() === $parts ? SqlPart::of( ' AND 1 = 0' ) : SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' );
	}

	public static function translated_names( string $lang ): array {
		$none = array(
			'join'   => SqlPart::of( '' ),
			'family' => '',
			'given'  => '',
		);
		if ( \RoosterLMS\I18n\Strings::writes_stored( $lang ) ) {
			return $none;
		}
		$provider = \RoosterLMS\I18n\Providers::current();
		$group    = \RoosterLMS\I18n\Strings::group( \RoosterLMS\I18n\TextObject::PERSON );
		$family   = $provider->string_sql( $group, \RoosterLMS\I18n\Strings::string_name_sql( \RoosterLMS\I18n\TextObject::PERSON, 'p.id' ), $lang, 'rlpf' );
		if ( $family['join']->is_empty() ) {
			return $none;
		}
		$prefix = explode( '-0-', \RoosterLMS\I18n\Strings::string_name( \RoosterLMS\I18n\TextObject::PERSON, 0, 'given_name' ), 2 )[0];
		$given  = $provider->string_sql( $group, "CONCAT('" . esc_sql( $prefix ) . "-', p.id, '-given_name')", $lang, 'rlpg' );
		return array(
			'join'   => $family['join']->add( $given['join'] ),
			'family' => $family['value'],
			'given'  => ! $given['join']->is_empty() ? $given['value'] : '',
		);
	}
}

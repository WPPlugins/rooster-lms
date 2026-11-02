<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class FieldValues {

	public const TABLE = 'member_field_values';

	public const UNIT_SEP   = "\x1F";
	public const RECORD_SEP = "\x1E";

	public const RIDE_ALIAS     = 'rl_fields';
	public const RIDE_MAX_ALIAS = 'rl_fields_max';

	public const PARKED_ALIAS = 'rl_parked';

	public const PROBE_BATCH = 500;

	public const INCOMPLETE_JOIN  = 'join';
	public const INCOMPLETE_WALK  = 'walk';
	public const INCOMPLETE_COUNT = 'count';
	public const INCOMPLETE_ROW   = 'row';

	private const PARKED_IDS_MAX = 1000;

	public const ORGS_OPTION = 'rooster_lms_regf_value_orgs';

	public static function ready(): bool {
		return Migrator::field_values_ready();
	}

	private static function assert_ready(): void {
		if ( ! self::ready() ) {
			$error = new DbError( 'schema 32 not installed yet', 0, self::TABLE );
			throw $error;
		}
	}

	private static function table(): string {
		return Db::table( self::TABLE );
	}

	public static function clean( string $value ): string {
		return mb_substr( trim( (string) preg_replace( '/[\x00-\x1F]+/u', '', $value ) ), 0, FieldDef::TEXT_MAX );
	}

	public static function vkey( FieldDef $def, string $value ): string {
		switch ( $def->kind ) {
			case 'number':
				return self::number_key( $value );
			case 'date':
				return substr( $value, 0, 10 );
			case 'select':
				return str_pad( (string) (int) $value, 5, '0', STR_PAD_LEFT );
			case 'yesno':
				return '1' === $value ? '1' : '0';
			default:
				return mb_substr( Fold::fold( $value ), 0, FieldDef::UNIQUE_MAX );
		}
	}

	public static function number_key( string $value ): string {
		$negative = str_starts_with( $value, '-' );
		$parts    = explode( '.', ltrim( $value, '-+' ), 2 );
		$int      = substr( str_pad( preg_replace( '/\D/', '', $parts[0] ) ?? '', 12, '0', STR_PAD_LEFT ), -12 );
		$frac     = substr( str_pad( preg_replace( '/\D/', '', $parts[1] ?? '' ) ?? '', 4, '0' ), 0, 4 );
		$digits   = $int . $frac;
		if ( $negative && trim( $digits, '0' ) !== '' ) {
			return 'n' . strtr( $digits, '0123456789', '9876543210' );
		}
		return 'p' . $digits;
	}

	public static function write( Org $org, int $user_id, array $values, int $actor_id, bool $current ): int {
		self::assert_ready();
		global $wpdb;
		$set   = FieldSet::for_settings( $org->settings );
		$now   = Transaction::now();
		$rows  = array();
		$args  = array( self::table() );
		$clear = array();
		foreach ( $values as $field_id => $value ) {
			$def = $set->field( (int) $field_id );
			if ( null === $def ) {
				continue;
			}
			$value = null === $value ? '' : self::clean( (string) $value );
			if ( '' === $value ) {
				$clear[] = $def->id;
				continue;
			}
			$rows[] = '(%d, %d, %d, %d, %s, %s, %s, %d)';
			array_push( $args, $org->id, $user_id, $def->id, $current ? 1 : 0, $value, self::vkey( $def, $value ), $now, $actor_id );
		}
		$sent = 0;
		if ( array() !== $rows ) {
			$cur = $current ? 'cur = VALUES(cur), ' : '';
			Db::query( SqlPart::of( 'INSERT INTO %i (org_id, user_id, field_id, cur, value, vkey, updated_at, updated_by) VALUES ' . implode( ', ', $rows ), $args )->add( ' ON DUPLICATE KEY UPDATE ' . $cur . 'value = VALUES(value), vkey = VALUES(vkey), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the VALUES list is constant placeholder tuples; every value is a replacement.
			++$sent;
			self::mark( $org->id );
		}
		if ( array() !== $clear ) {
			Db::query( 'DELETE FROM %i WHERE org_id = %d AND user_id = %d AND field_id IN (' . implode( ',', array_fill( 0, count( $clear ), '%d' ) ) . ')', array_merge( array( self::table(), $org->id, $user_id ), $clear ) );
			++$sent;
		}
		return $sent;
	}

	public static function ride_sql( string $alias ): SqlPart {
		return self::ride( $alias, false );
	}

	public static function ride_current_sql( string $alias ): SqlPart {
		return self::ride( $alias, true );
	}

	private static function ride( string $alias, bool $current ): SqlPart {
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		if ( ! self::ready() ) {
			return SqlPart::of( 'NULL AS ' . self::RIDE_ALIAS . ', 0 AS ' . self::RIDE_MAX_ALIAS );
		}
		global $wpdb;
		return SqlPart::of( '( SELECT GROUP_CONCAT( rlfv.field_id, CHAR(31 USING utf8mb4), rlfv.value ORDER BY rlfv.field_id SEPARATOR ' . "'\x1E'" . ' ) FROM %i rlfv WHERE rlfv.org_id = ', self::table() )->add( $alias . '.org_id AND rlfv.user_id = ' . $alias . '.user_id' . ( $current ? ' AND rlfv.cur = 1' : '' ) . ' ) AS ' . self::RIDE_ALIAS . ', @@SESSION.group_concat_max_len AS ' . self::RIDE_MAX_ALIAS );
	}

	public static function parked_sql( string $alias ): SqlPart {
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		if ( ! self::ready() ) {
			return SqlPart::of( 'NULL AS ' . self::PARKED_ALIAS );
		}
		global $wpdb;
		return SqlPart::of( '( SELECT GROUP_CONCAT( rlfq.field_id ORDER BY rlfq.field_id ) FROM %i rlfq WHERE rlfq.org_id = ', self::table() )->add( $alias . '.org_id AND rlfq.user_id = ' . $alias . '.user_id AND rlfq.cur = 0 ) AS ' . self::PARKED_ALIAS );
	}

	public static function parse_parked( array $row ): array {
		$raw = isset( $row[ self::PARKED_ALIAS ] ) ? (string) $row[ self::PARKED_ALIAS ] : '';
		if ( '' === $raw || ! empty( $row['left_at'] ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', explode( ',', $raw ) ), static fn( int $id ): bool => $id > 0 ) );
	}

	public static function parse_ride( ?string $raw ): array {
		$out = array();
		if ( null === $raw || '' === $raw ) {
			return $out;
		}
		foreach ( explode( self::RECORD_SEP, $raw ) as $pair ) {
			$at = strpos( $pair, self::UNIT_SEP );
			if ( false !== $at ) {
				$out[ (int) substr( $pair, 0, $at ) ] = substr( $pair, $at + 1 );
			}
		}
		return $out;
	}

	public static function is_cut( ?string $raw, int $max ): bool {
		return null !== $raw && $max > 0 && strlen( $raw ) >= $max;
	}

	public static function from_rows( int $org_id, array $rows ): array {
		return self::rows_values( $org_id, $rows, false );
	}

	public static function from_current_rows( int $org_id, array $rows ): array {
		return self::rows_values( $org_id, $rows, true );
	}

	private static function rows_values( int $org_id, array $rows, bool $current ): array {
		$out = array();
		$cut = array();
		foreach ( $rows as $row ) {
			$user = (int) ( $row['user_id'] ?? 0 );
			$raw  = isset( $row[ self::RIDE_ALIAS ] ) ? (string) $row[ self::RIDE_ALIAS ] : null;
			if ( self::is_cut( $raw, (int) ( $row[ self::RIDE_MAX_ALIAS ] ?? 0 ) ) ) {
				$cut[] = $user;
				continue;
			}
			$out[ $user ] = self::parse_ride( $raw );
		}
		if ( array() !== $cut ) {
			$out = self::read_values( $org_id, $cut, $current ) + $out;
		}
		return $out;
	}

	public static function read( int $org_id, array $user_ids ): array {
		return self::read_values( $org_id, $user_ids, false );
	}

	public static function read_current( int $org_id, array $user_ids ): array {
		return self::read_values( $org_id, $user_ids, true );
	}

	private static function read_values( int $org_id, array $user_ids, bool $current ): array {
		$out = array_fill_keys( array_map( 'intval', $user_ids ), array() );
		if ( array() === $out || ! self::ready() ) {
			return $out;
		}
		global $wpdb;
		$ids = array_keys( $out );
		foreach ( Db::rows( SqlPart::of( 'SELECT user_id, field_id, value FROM %i WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table(), $org_id ), $ids ) )->add( ( $current ? ' AND cur = 1' : '' ) ) ) as $row ) {
			$out[ (int) $row['user_id'] ][ (int) $row['field_id'] ] = (string) $row['value'];
		}
		return $out;
	}

	public static function exists_many( int $org_id, array $field_ids ): array {
		$field_ids = array_values( array_unique( array_filter( array_map( 'intval', $field_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$out       = array_fill_keys( $field_ids, false );
		if ( array() === $field_ids || ! self::ready() ) {
			return $out;
		}
		foreach ( Db::col( 'SELECT field_id FROM %i WHERE org_id = %d AND field_id IN (' . implode( ',', array_fill( 0, count( $field_ids ), '%d' ) ) . ') GROUP BY field_id', array_merge( array( self::table(), $org_id ), $field_ids ) ) as $id ) {
			$out[ (int) $id ] = true;
		}
		return $out;
	}

	public static function of_user( int $user_id ): array {
		if ( $user_id <= 0 || ! self::ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT org_id, field_id, value FROM %i WHERE user_id = %d ORDER BY org_id, field_id', self::table(), $user_id ) as $row ) {
			$out[ (int) $row['org_id'] ][ (int) $row['field_id'] ] = (string) $row['value'];
		}
		return $out;
	}

	public static function incomplete_parts( string $alias, Org $org, array $failing_units ): array {
		list( $joins, $test ) = self::incomplete_predicate( $alias, $org, $failing_units, self::INCOMPLETE_JOIN );
		return array( $joins, SqlPart::of( ' AND ' )->add( $test ) );
	}

	public static function incomplete_predicate( string $alias, Org $org, array $failing_units, string $form = self::INCOMPLETE_JOIN ): array {
		global $wpdb;
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		$set   = FieldSet::for_settings( $org->settings );
		$joins = SqlPart::of( '' );
		$any   = array();
		if ( $set->core_required( 'job_role' ) ) {
			$any[] = SqlPart::of( 'COALESCE( ' . $alias . '.job_role_id, 0 ) = 0' );
		}
		$units = array_values( array_unique( array_map( 'intval', $failing_units ) ) );
		if ( in_array( 0, $units, true ) ) {
			$any[] = SqlPart::of( '( ' . $alias . '.location_id IS NULL OR ' . $alias . '.location_id = 0 )' );
		}
		$units = array_values( array_filter( $units, static fn( int $u ): bool => $u > 0 ) );
		if ( array() !== $units ) {
			$any[] = SqlPart::of( $alias . '.location_id IN (' . implode( ',', $units ) . ')' );
		}
		if ( self::ready() && $set->has_fields() && self::INCOMPLETE_ROW === $form ) {
			$required = array();
			foreach ( $set->fields() as $def ) {
				if ( $def->required() ) {
					$required[] = $def->id;
				}
			}
			$held  = array() === $required ? SqlPart::of( '0' ) : SqlPart::of( 'COALESCE( SUM( rlfr.cur = 1 AND rlfr.field_id IN (' )->add( SqlPart::in_list( $required ) )->add( SqlPart::of( ') ), 0 ) < %d', count( $required ) ) );
			$any[] = SqlPart::of( '( SELECT ' )->add( $held )->add( SqlPart::of( ' OR COALESCE( MIN( rlfr.cur ), 1 ) = 0 FROM %i rlfr WHERE rlfr.org_id = %i.org_id AND rlfr.user_id = %i.user_id )', self::table(), $alias, $alias ) );
		} elseif ( self::ready() && $set->has_fields() ) {
			foreach ( $set->fields() as $def ) {
				if ( ! $def->required() ) {
					continue;
				}
				$a = 'rlfi' . $def->id;
				if ( self::INCOMPLETE_COUNT === $form ) {
					$any[] = SqlPart::of( '%i.user_id NOT IN ( SELECT %i.user_id FROM %i %i WHERE %i.org_id = %d AND %i.field_id = %d AND %i.cur = 1 )', $alias, $a, self::table(), $a, $a, $org->id, $a, $def->id, $a );
					continue;
				}
				$joins = $joins->add( SqlPart::of( ' LEFT JOIN %i %i ON %i.org_id = %i.org_id AND %i.user_id = %i.user_id AND %i.field_id = %d AND %i.cur = 1', self::table(), $a, $a, $alias, $a, $alias, $a, $def->id, $a ) );
				$any[] = SqlPart::of( $a . '.user_id IS NULL' );
			}
			$any[] = self::INCOMPLETE_WALK === $form
				? SqlPart::of( '( SELECT MIN( rlfp.cur ) FROM %i rlfp WHERE rlfp.org_id = %i.org_id AND rlfp.user_id = %i.user_id ) = 0', self::table(), $alias, $alias )
				: self::parked_in_sql( $alias, $org->id, $set );
		}
		return array( $joins, array() === $any ? SqlPart::of( '0 = 1' ) : SqlPart::of( '( ' )->add( SqlPart::join( ' OR ', $any ) )->add( ' )' ) );
	}

	private static function parked_in_sql( string $alias, int $org_id, FieldSet $set ): SqlPart {
		global $wpdb;
		$last = max( 1, $set->next - 1 );
		foreach ( $set->fields() as $def ) {
			$last = max( $last, $def->id );
		}
		$ids = $last <= self::PARKED_IDS_MAX ? ' AND rlfp.field_id IN (' . implode( ',', range( 1, $last ) ) . ')' : '';
		return SqlPart::of( '%i.user_id IN ( SELECT rlfp.user_id FROM %i rlfp WHERE rlfp.org_id = %d', $alias, self::table(), $org_id )->add( $ids . ' AND rlfp.cur = 0 )' );
	}

	public static function blank_parts( string $alias, int $field_id ): array {
		global $wpdb;
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		return array(
			SqlPart::of( ' LEFT JOIN %i rlfb ON rlfb.org_id = %i.org_id AND rlfb.user_id = %i.user_id AND rlfb.field_id = %d AND rlfb.cur = 1', self::table(), $alias, $alias, $field_id ),
			' AND rlfb.user_id IS NULL',
		);
	}

	public static function exists_any( int $org_id, int $field_id ): bool {
		if ( ! self::ready() ) {
			return false;
		}
		return null !== Db::value( 'SELECT 1 FROM %i WHERE org_id = %d AND field_id = %d LIMIT 1', self::table(), $org_id, $field_id );
	}

	public static function count_field( int $org_id, int $field_id ): int {
		if ( ! self::ready() ) {
			return 0;
		}
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND field_id = %d', self::table(), $org_id, $field_id );
	}

	public static function duplicate_count( int $org_id, int $field_id ): int {
		if ( ! self::ready() ) {
			return 0;
		}
		return (int) Db::value( 'SELECT COALESCE(SUM(n), 0) FROM ( SELECT COUNT(*) AS n FROM %i WHERE org_id = %d AND field_id = %d AND cur = 1 GROUP BY vkey HAVING COUNT(*) > 1 ) d', self::table(), $org_id, $field_id );
	}

	public static function probe_unique( int $org_id, int $field_id, array $vkeys, int $except_user = 0 ): array {
		$vkeys = array_values( array_unique( array_filter( array_map( 'strval', $vkeys ), static fn( string $k ): bool => '' !== $k ) ) );
		if ( array() === $vkeys || ! self::ready() ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( $vkeys, self::PROBE_BATCH ) as $chunk ) {
			foreach ( Db::rows( 'SELECT vkey, user_id FROM %i WHERE org_id = %d AND field_id = %d AND cur = 1 AND vkey IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') AND user_id <> %d', array_merge( array( self::table(), $org_id, $field_id ), $chunk, array( $except_user ) ) ) as $row ) {
				$out[ (string) $row['vkey'] ] = (int) $row['user_id'];
			}
		}
		return $out;
	}

	public static function has_values( int $org_id ): bool {
		$ids = get_option( self::ORGS_OPTION, array() );
		return is_array( $ids ) && in_array( $org_id, array_map( 'intval', $ids ), true );
	}

	private static function mark( int $org_id ): void {
		if ( $org_id <= 0 || self::has_values( $org_id ) ) {
			return;
		}
		Transaction::after_commit( static fn() => self::persist_mark( $org_id ) );
	}

	private static function persist_mark( int $org_id ): void {
		if ( self::has_values( $org_id ) ) {
			return;
		}
		try {
			Transaction::run(
				static function () use ( $org_id ): void {
					global $wpdb;
					$raw = Db::value( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, self::ORGS_OPTION );
					$ids = null === $raw ? array() : maybe_unserialize( (string) $raw );
					$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
					if ( ! in_array( $org_id, $ids, true ) ) {
						$ids[] = $org_id;
					}
					update_option( self::ORGS_OPTION, array_values( array_unique( $ids ) ), true );
				}
			);
		} catch ( \Throwable $e ) {
			error_log( 'rooster-lms: registration values mark failed, ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, the class only (P10).
		}
	}

	public static function canonical( FieldDef $def, string $input ): ?string {
		$value = self::clean( $input );
		if ( '' === $value ) {
			return '';
		}
		if ( 'text' === $def->kind ) {
			$text = trim( (string) preg_replace( '/[\x00-\x1F]+/u', '', $input ) );
			return mb_strlen( $text, 'UTF-8' ) > max( 1, min( FieldDef::TEXT_MAX, $def->max ) ) ? null : $value;
		}
		switch ( $def->kind ) {
			case 'number':
				$value = str_replace( array( ' ', ',' ), array( '', '.' ), $value );
				if ( 1 !== preg_match( '/^([+-]?)(\d{1,12})(?:\.(\d{0,4}))?$/', $value, $m ) ) {
					return null;
				}
				$int  = ltrim( $m[2], '0' );
				$frac = rtrim( $m[3] ?? '', '0' );
				$out  = ( '' === $int ? '0' : $int ) . ( '' === $frac ? '' : '.' . $frac );
				return '-' === $m[1] && '0' !== $out ? '-' . $out : $out;
			case 'date':
				if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					return null;
				}
				$min = '' !== $def->min_date ? $def->min_date : '1900-01-01';
				$max = '' !== $def->max_date ? $def->max_date : '2100-12-31';
				return $value < $min || $value > $max ? null : $value;
			case 'select':
				foreach ( $def->opts as $opt ) {
					if ( (string) (int) $opt['id'] === $value || ( isset( $opt['key'] ) && (string) $opt['key'] === $value ) ) {
						return (string) (int) $opt['id'];
					}
				}
				return null;
			case 'yesno':
				$lower = strtolower( $value );
				if ( in_array( $lower, array( '1', 'yes', 'true' ), true ) ) {
					return '1';
				}
				return in_array( $lower, array( '0', 'no', 'false' ), true ) ? '0' : null;
			default:
				return $value;
		}
	}

	public static function display( FieldDef $def, string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		if ( 'yesno' === $def->kind ) {
			return '1' === $value ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' );
		}
		if ( 'select' === $def->kind ) {
			foreach ( $def->opts as $opt ) {
				if ( (int) $opt['id'] === (int) $value ) {
					$label = (string) ( $opt['shown'] ?? $opt['label'] ?? '' );
					/* translators: %s: a choice of a registration field that is no longer offered. */
					return empty( $opt['retired'] ) ? $label : sprintf( __( '%s (retired)', 'rooster-lms' ), $label );
				}
			}
			return '';
		}
		return $value;
	}

	public static function cell( FieldDef $def, string $value ): string {
		if ( 'select' === $def->kind ) {
			foreach ( $def->opts as $opt ) {
				if ( (int) $opt['id'] === (int) $value ) {
					return (string) ( $opt['shown'] ?? $opt['label'] ?? '' );
				}
			}
			return '';
		}
		return 'yesno' === $def->kind ? self::display( $def, $value ) : $value;
	}

	public static function describe( Org $org, int $field_id, string $value, string $lang ): array {
		$def = FieldSet::of( $org, $lang )->field( $field_id );
		if ( null === $def ) {
			return array(
				'label' => __( 'Deleted field', 'rooster-lms' ),
				'value' => $value,
			);
		}
		return array(
			'label' => $def->shown(),
			'value' => self::display( $def, $value ),
		);
	}

	public static function schedule_purge( int $org_id, array $field_ids ): void {
		$field_ids = array_values( array_unique( array_filter( array_map( 'intval', $field_ids ), static fn( int $id ): bool => $id > 0 && $id <= FieldSet::MAX_ID ) ) );
		if ( $org_id <= 0 || array() === $field_ids || ! self::ready() ) {
			return;
		}
		FieldPurge::queue( $org_id, $field_ids );
	}

	public static function filters( FieldSet $set, array $filters ): array {
		$out = array();
		foreach ( $filters as $key => $raw ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^x([1-9][0-9]{0,4})(~?)$/', $key, $m ) || ! is_scalar( $raw ) ) {
				continue;
			}
			$def = $set->field( (int) $m[1] );
			$raw = (string) $raw;
			if ( null === $def || '' === trim( $raw ) ) {
				continue;
			}
			if ( '~' === $m[2] ) {
				if ( ! in_array( $def->kind, array( 'text', 'number', 'date' ), true ) ) {
					continue;
				}
				$value = self::clean( $raw );
				$out[] = array(
					'id'     => $def->id,
					'prefix' => true,
					'vkey'   => 'text' === $def->kind ? mb_substr( Fold::fold( $value ), 0, FieldDef::UNIQUE_MAX ) : '',
					'value'  => 'number' === $def->kind ? str_replace( ',', '.', $value ) : $value,
				);
				continue;
			}
			$value = self::canonical( $def, $raw );
			$out[] = array(
				'id'     => $def->id,
				'prefix' => false,
				'vkey'   => null === $value ? self::UNIT_SEP : self::vkey( $def, $value ),
				'value'  => null === $value ? '' : $value,
			);
		}
		return $out;
	}

	public static function where_sql( string $alias, int $org_id, array $filters ): SqlPart {
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		if ( array() === $filters || '' === $alias || ! self::ready() ) {
			return SqlPart::of( '' );
		}
		$org = \RoosterLMS\Domain\Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$sql = SqlPart::of( '' );
		foreach ( self::filters( FieldSet::for_settings( $org->settings ), $filters ) as $i => $filter ) {
			$a    = 'rlfw' . (int) $i;
			$sql = $sql->add( SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i %i WHERE %i.org_id = %i.org_id AND %i.user_id = %i.user_id AND %i.field_id = %d AND %i.cur = 1', self::table(), $a, $a, $alias, $a, $alias, $a, $filter['id'], $a )->add( self::match_sql( $a, $filter ) )->add( ' )' ) );
		}
		return $sql;
	}

	public static function filter_count_sql( int $org_id, array $filters ): ?SqlPart {
		$org = array() === $filters || ! self::ready() ? null : \RoosterLMS\Domain\Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return null;
		}
		$list = self::filters( FieldSet::for_settings( $org->settings ), $filters );
		if ( 1 !== count( $list ) ) {
			return null;
		}
		global $wpdb;
		return SqlPart::of( 'SELECT COUNT(*) FROM %i rlfc WHERE rlfc.org_id = %d AND rlfc.field_id = %d AND rlfc.cur = 1', self::table(), $org_id, $list[0]['id'] )->add( self::match_sql( 'rlfc', $list[0] ) );
	}

	private static function match_sql( string $a, array $filter ): SqlPart {
		global $wpdb;
		if ( $filter['prefix'] ) {
			return '' !== $filter['vkey']
				? SqlPart::of( ' AND %i.vkey LIKE %s', $a, $wpdb->esc_like( $filter['vkey'] ) . '%' )
				: SqlPart::of( ' AND %i.value LIKE %s', $a, $wpdb->esc_like( $filter['value'] ) . '%' );
		}
		$sql = SqlPart::of( ' AND %i.vkey = %s', $a, $filter['vkey'] );
		if ( mb_strlen( Fold::fold( $filter['value'] ) ) > FieldDef::UNIQUE_MAX ) {
			$sql = $sql->add( SqlPart::of( ' AND %i.value = %s', $a, $filter['value'] ) );
		}
		return $sql;
	}

	public static function drive_sql( string $alias, int $org_id, array $filters ): ?array {
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		$org   = '' === $alias || ! self::ready() ? null : \RoosterLMS\Domain\Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return null;
		}
		$list = self::filters( FieldSet::for_settings( $org->settings ), $filters );
		usort( $list, static fn( array $a, array $b ): int => (int) $a['prefix'] <=> (int) $b['prefix'] );
		$first = $list[0] ?? null;
		if ( null === $first ) {
			return null;
		}
		global $wpdb;
		return array(
			SqlPart::of( 'FROM %i rlfd STRAIGHT_JOIN %i %i ON %i.org_id = rlfd.org_id AND %i.user_id = rlfd.user_id', self::table(), Db::table( 'org_members' ), $alias, $alias, $alias ),
			SqlPart::of( ' AND rlfd.org_id = %d AND rlfd.field_id = %d AND rlfd.cur = 1', $org_id, $first['id'] )->add( self::match_sql( 'rlfd', $first ) ),
		);
	}

	public static function holders_sql( string $alias, int $org_id, int $field_id, string $dir ): array {
		global $wpdb;
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		$dir   = 'DESC' === strtoupper( $dir ) ? 'DESC' : 'ASC';
		return array(
			SqlPart::of( 'FROM %i rlfs STRAIGHT_JOIN %i %i ON %i.org_id = rlfs.org_id AND %i.user_id = rlfs.user_id', self::table(), Db::table( 'org_members' ), $alias, $alias, $alias ),
			SqlPart::of( ' AND rlfs.org_id = %d AND rlfs.field_id = %d AND rlfs.cur = 1', $org_id, $field_id ),
			'rlfs.vkey ' . $dir . ', rlfs.user_id ' . $dir,
		);
	}

	public static function blank_sql( string $alias, int $field_id ): SqlPart {
		global $wpdb;
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		return SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i rlfb WHERE rlfb.org_id = %i.org_id AND rlfb.user_id = %i.user_id AND rlfb.field_id = %d AND rlfb.cur = 1 )', self::table(), $alias, $alias, $field_id );
	}

	public static function sort_key_sql( string $alias, int $field_id ): SqlPart {
		global $wpdb;
		$alias = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );
		return SqlPart::of( '( SELECT rlfk.vkey FROM %i rlfk WHERE rlfk.org_id = %i.org_id AND rlfk.user_id = %i.user_id AND rlfk.field_id = %d AND rlfk.cur = 1 )', self::table(), $alias, $alias, $field_id );
	}

	public static function incomplete_sql( string $alias, Org $org, array $failing_units ): SqlPart {
		return SqlPart::of( ' AND ' )->add( self::incomplete_predicate( $alias, $org, $failing_units, self::INCOMPLETE_COUNT )[1] );
	}

	public static function facets( int $org_id, int $field_id ): array {
		if ( ! self::ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT vkey, COUNT(*) AS n FROM %i WHERE org_id = %d AND field_id = %d AND cur = 1 GROUP BY vkey', self::table(), $org_id, $field_id ) as $row ) {
			$out[ (int) $row['vkey'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function parked( int $org_id, int $user_id ): array {
		if ( ! self::ready() ) {
			return array();
		}
		return array_map( 'intval', Db::col( 'SELECT field_id FROM %i WHERE org_id = %d AND user_id = %d AND cur = 0 ORDER BY field_id', self::table(), $org_id, $user_id ) );
	}

	public static function restore( Org $org, int $user_id, array $field_ids, ?array $probed = null ): array {
		self::assert_ready();
		$field_ids = array_values( array_unique( array_filter( array_map( 'intval', $field_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $field_ids ) {
			return array();
		}
		$clash = null === $probed ? self::restore_clashes( $org->id, $user_id, $field_ids ) : array_values( array_map( 'intval', $probed ) );
		$free  = array_values( array_diff( $field_ids, $clash ) );
		if ( array() !== $free ) {
			Db::query( 'UPDATE %i SET cur = 1 WHERE org_id = %d AND user_id = %d AND cur = 0 AND field_id IN (' . implode( ',', array_fill( 0, count( $free ), '%d' ) ) . ')', array_merge( array( self::table(), $org->id, $user_id ), $free ) );
		}
		return $clash;
	}

	public static function restore_clashes( int $org_id, int $user_id, array $field_ids ): array {
		$field_ids = array_values( array_unique( array_filter( array_map( 'intval', $field_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $field_ids || ! self::ready() ) {
			return array();
		}
		return array_map( 'intval', Db::col( 'SELECT a.field_id FROM %i a WHERE a.org_id = %d AND a.user_id = %d AND a.cur = 0 AND a.field_id IN (' . implode( ',', array_fill( 0, count( $field_ids ), '%d' ) ) . ') AND EXISTS ( SELECT 1 FROM %i b WHERE b.org_id = a.org_id AND b.field_id = a.field_id AND b.cur = 1 AND b.vkey = a.vkey AND b.user_id <> a.user_id ) ORDER BY a.field_id', array_merge( array( self::table(), $org_id, $user_id ), $field_ids, array( self::table() ) ) ) );
	}

	public static function membership_changed( Org $org, int $user_id, bool $joined, bool $park = false ): array {
		if ( ! self::ready() ) {
			return array();
		}
		$set = FieldSet::for_settings( $org->settings );
		if ( ! $set->has_fields() ) {
			return array();
		}
		if ( ! $joined ) {
			Db::query( 'UPDATE %i SET cur = 0 WHERE org_id = %d AND user_id = %d AND cur = 1', self::table(), $org->id, $user_id );
			return array();
		}
		$unique = self::unique_ids( $set );
		if ( array() === $unique ) {
			Db::query( 'UPDATE %i SET cur = 1 WHERE org_id = %d AND user_id = %d AND cur = 0', self::table(), $org->id, $user_id );
			return array();
		}
		$held = $park
			? Db::col( 'SELECT field_id FROM %i WHERE org_id = %d AND user_id = %d AND field_id IN (' . implode( ',', array_fill( 0, count( $unique ), '%d' ) ) . ') ORDER BY field_id', array_merge( array( self::table(), $org->id, $user_id ), $unique ) )
			: Db::col( 'SELECT a.field_id FROM %i a WHERE a.org_id = %d AND a.user_id = %d AND a.field_id IN (' . implode( ',', array_fill( 0, count( $unique ), '%d' ) ) . ') AND EXISTS ( SELECT 1 FROM %i b WHERE b.org_id = a.org_id AND b.field_id = a.field_id AND b.cur = 1 AND b.vkey = a.vkey AND b.user_id <> a.user_id ) ORDER BY a.field_id', array_merge( array( self::table(), $org->id, $user_id ), $unique, array( self::table() ) ) );
		$held = array_map( 'intval', $held );
		if ( array() === $held ) {
			Db::query( 'UPDATE %i SET cur = 1 WHERE org_id = %d AND user_id = %d AND cur = 0', self::table(), $org->id, $user_id );
		} else {
			Db::query( 'UPDATE %i SET cur = IF( field_id IN (' . implode( ',', array_fill( 0, count( $held ), '%d' ) ) . '), 0, 1 ) WHERE org_id = %d AND user_id = %d', array_merge( array( self::table() ), $held, array( $org->id, $user_id ) ) );
		}
		return $held;
	}

	private static function unique_ids( FieldSet $set ): array {
		$out = array();
		foreach ( $set->fields() as $def ) {
			if ( $def->unique ) {
				$out[] = $def->id;
			}
		}
		return $out;
	}

	public static function nightly( Org $org ): array {
		if ( ! self::ready() ) {
			return array( 0, 0 );
		}
		$set = FieldSet::for_settings( $org->settings );
		if ( ! $set->has_fields() ) {
			return array( 0, 0 );
		}
		global $wpdb;
		$unique   = self::unique_ids( $set );
		$keep     = array() === $unique ? SqlPart::of( '' ) : SqlPart::of( ' AND t.field_id NOT IN (' . implode( ',', array_fill( 0, count( $unique ), '%d' ) ) . ')', $unique );
		$repaired = Db::query( SqlPart::of( 'UPDATE %i t LEFT JOIN %i m ON m.org_id = t.org_id AND m.user_id = t.user_id SET t.cur = IF( m.user_id IS NOT NULL AND m.left_at IS NULL, 1, 0 ) WHERE t.org_id = %d AND ( ( t.cur = 1 AND ( m.user_id IS NULL OR m.left_at IS NOT NULL ) ) OR ( t.cur = 0 AND m.user_id IS NOT NULL AND m.left_at IS NULL', self::table(), Db::table( 'org_members' ), $org->id )->add( $keep )->add( ' ) )' ) );
		$dupes    = 0;
		foreach ( $unique as $field_id ) {
			$rows = Db::rows( 'SELECT user_id, vkey FROM %i WHERE org_id = %d AND field_id = %d AND cur = 1 AND vkey IN ( SELECT d.vkey FROM ( SELECT vkey FROM %i WHERE org_id = %d AND field_id = %d AND cur = 1 GROUP BY vkey HAVING COUNT(*) > 1 ) d ) ORDER BY vkey, updated_at, user_id', self::table(), $org->id, $field_id, self::table(), $org->id, $field_id );
			$seen = array();
			$park = array();
			foreach ( $rows as $row ) {
				++$dupes;
				$vkey = (string) $row['vkey'];
				if ( isset( $seen[ $vkey ] ) ) {
					$park[] = (int) $row['user_id'];
				}
				$seen[ $vkey ] = true;
			}
			foreach ( array_chunk( $park, self::PROBE_BATCH ) as $chunk ) {
				$repaired += Db::query( 'UPDATE %i SET cur = 0 WHERE org_id = %d AND field_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( self::table(), $org->id, $field_id ), $chunk ) );
			}
		}
		return array( $repaired, $dupes );
	}

	public static function purge_field( int $org_id, int $field_id, int $chunk = 1000 ): int {
		if ( $org_id <= 0 || $field_id <= 0 || ! self::ready() ) {
			return 0;
		}
		$chunk = max( 1, $chunk );
		$total = 0;
		do {
			$n      = Db::query( 'DELETE FROM %i WHERE org_id = %d AND field_id = %d LIMIT %d', self::table(), $org_id, $field_id, $chunk );
			$total += $n;
		} while ( $n >= $chunk );
		return $total;
	}

	public static function delete_org_chunk( int $org_id, int $limit ): int {
		if ( $org_id <= 0 || ! self::ready() ) {
			return 0;
		}
		return Db::query( 'DELETE FROM %i WHERE org_id = %d LIMIT %d', self::table(), $org_id, max( 1, $limit ) );
	}

	public static function delete_org( int $org_id ): int {
		$total = 0;
		do {
			$n      = self::delete_org_chunk( $org_id, 1000 );
			$total += $n;
		} while ( $n >= 1000 );
		return $total;
	}

	public static function erase_user( int $user_id ): int {
		if ( $user_id <= 0 || ! self::ready() ) {
			return 0;
		}
		$total = 0;
		do {
			$n      = Db::query( 'DELETE FROM %i WHERE user_id = %d LIMIT 1000', self::table(), $user_id );
			$total += $n;
		} while ( $n >= 1000 );
		return $total;
	}
}

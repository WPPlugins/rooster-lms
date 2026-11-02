<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Snapshot {

	public const OPTION = 'rooster_lms_lms_snapshot_';

	public static function take( LmsSource $source ): array {
		global $wpdb;
		$out     = array();
		$signals = $source->signals();
		foreach ( array_unique( array_merge( $signals->tables, $signals->optional_tables ) ) as $table ) {
			if ( RawReader::has_table( $table ) ) {
				$row                      = Db::row( 'CHECKSUM TABLE %i', $wpdb->prefix . $table );
				$out[ 'table:' . $table ] = (string) ( $row['Checksum'] ?? '' );
			}
		}
		$scope = $source->inventory_scope();
		foreach ( array(
			'postmeta' => array( $wpdb->postmeta, 'meta_id', 'meta_key', 'meta_value', $scope['postmeta_prefixes'] ?? array() ),
			'usermeta' => array( $wpdb->usermeta, 'umeta_id', 'meta_key', 'meta_value', $scope['usermeta_prefixes'] ?? array() ),
			'options'  => array( $wpdb->options, 'option_id', 'option_name', 'option_value', $scope['option_prefixes'] ?? array() ),
		) as $part => $def ) {
			$skip = SqlPart::of( '' );
			if ( 'options' === $part ) {
				foreach ( $scope['taxonomies'] ?? array() as $taxonomy ) {
					$skip = $skip->add( SqlPart::of( ' AND option_name <> %s', $taxonomy . '_children' ) );
				}
			}
			foreach ( $def[4] as $prefix ) {
				$row                          = Db::row( SqlPart::of( "SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(CONCAT(%i, '|', %i, '|', %i))), 0) AS h FROM %i WHERE %i LIKE %s", $def[1], $def[2], $def[3], $def[0], $def[2], $wpdb->esc_like( (string) $prefix ) . '%' )->add( $skip ) );
				$out[ $part . ':' . $prefix ] = ( $row['n'] ?? '0' ) . ':' . ( $row['h'] ?? '0' );
			}
		}
		ksort( $out );
		return $out;
	}

	public static function store( LmsSource $source, int $run_id, array $parts ): void {
		update_option(
			self::OPTION . $source->id(),
			array(
				'run'   => $run_id,
				'parts' => $parts,
			),
			false
		);
	}

	public static function stored( LmsSource $source ): ?array {
		$value = get_option( self::OPTION . $source->id(), null );
		if ( ! is_array( $value ) || ! isset( $value['parts'] ) || ! is_array( $value['parts'] ) ) {
			return null;
		}
		return array(
			'run'   => (int) ( $value['run'] ?? 0 ),
			'parts' => array_map( 'strval', $value['parts'] ),
		);
	}

	public static function forget( LmsSource $source, int $run_id ): void {
		$stored = self::stored( $source );
		if ( null !== $stored && $stored['run'] === $run_id ) {
			delete_option( self::OPTION . $source->id() );
		}
	}

	public static function changed( LmsSource $source ): ?array {
		$stored = self::stored( $source );
		if ( null === $stored ) {
			return null;
		}
		$now  = self::take( $source );
		$diff = array();
		foreach ( array_unique( array_merge( array_keys( $stored['parts'] ), array_keys( $now ) ) ) as $part ) {
			if ( ( $stored['parts'][ $part ] ?? null ) !== ( $now[ $part ] ?? null ) ) {
				$diff[] = (string) $part;
			}
		}
		return $diff;
	}
}

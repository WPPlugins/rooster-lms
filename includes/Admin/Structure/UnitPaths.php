<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;

defined( 'ABSPATH' ) || exit;

final class UnitPaths {

	public static function select( string $unit_col ): SqlPart {
		global $wpdb;
		return SqlPart::of( '( SELECT GROUP_CONCAT( p.ancestor_id ORDER BY p.depth DESC ) FROM %i p WHERE p.descendant_id = ', Db::table( 'org_unit_paths' ) )->add( SqlName::column( $unit_col ) . ' ) AS rl_chain' );
	}

	public static function labels( array $chains, string $lang, string $sep = ' / ' ): array {
		$parsed = array();
		$all    = array();
		foreach ( $chains as $key => $chain ) {
			$ids = array();
			foreach ( explode( ',', (string) $chain ) as $id ) {
				if ( (int) $id > 0 ) {
					$ids[]            = (int) $id;
					$all[ (int) $id ] = true;
				}
			}
			$parsed[ $key ] = $ids;
		}
		$repo  = Services::org_unit_repo();
		$units = array() === $all ? array() : $repo->get_many( array_keys( $all ) );
		$plain = array();
		foreach ( $units as $id => $unit ) {
			if ( ! $unit->is_root() ) {
				$plain[ $id ] = $unit->name;
			}
		}
		$name_lang = '' === $lang || Strings::writes_stored( $lang ) ? '' : $lang;
		$names     = '' === $name_lang || array() === $plain ? $plain : $repo->names( array_keys( $plain ), $name_lang ) + $plain;
		$out       = array();
		foreach ( $parsed as $key => $ids ) {
			$parts = array();
			foreach ( $ids as $id ) {
				if ( isset( $names[ $id ] ) ) {
					$parts[] = $names[ $id ];
				}
			}
			$out[ $key ] = implode( $sep, $parts );
		}
		return $out;
	}
}

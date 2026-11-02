<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class UnitSettings {

	private array $by_org = array();

	public function looks( int $org_id ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		if ( ! isset( $this->by_org[ $org_id ] ) ) {
			$out = array();
			foreach ( Db::rows( "SELECT unit_id, ui_template FROM %i WHERE org_id = %d AND ui_template <> '' /* outside-tx */", Db::table( 'org_unit_settings' ), $org_id ) as $row ) {
				$out[ (int) $row['unit_id'] ] = (string) $row['ui_template'];
			}
			$this->by_org[ $org_id ] = $out;
		}
		return $this->by_org[ $org_id ];
	}

	public function look_of( int $unit_id ): string {
		if ( $unit_id <= 0 ) {
			return '';
		}
		return (string) Db::value( "SELECT s.ui_template FROM %i p JOIN %i s ON s.unit_id = p.ancestor_id WHERE p.descendant_id = %d AND s.ui_template <> '' ORDER BY p.depth LIMIT 1 /* outside-tx */", Db::table( 'org_unit_paths' ), Db::table( 'org_unit_settings' ), $unit_id );
	}

	public function set_look( int $org_id, int $unit_id, string $key, Actor $actor ): string {
		\RoosterLMS\Domain\Authorize::org_write( $actor, $org_id );
		if ( '' !== $key && ( 1 !== preg_match( OrgSettings::LOOK_KEY, $key ) || ! \RoosterLMS\UI\Looks::exists( $key ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'look' ) );
		}
		if ( $unit_id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return \RoosterLMS\Data\Transaction::run(
			function () use ( $org_id, $unit_id, $key, $actor ): string {
				$org = '' === $key ? null : \RoosterLMS\Domain\Services::org_repo()->get( $org_id );
				if ( null !== $org && ! $org->settings->unit_looks ) {
					\RoosterLMS\Domain\Services::orgs()->update_settings( $org_id, array( 'unit_looks' => true ), $actor );
				}
				$row = Db::row( 'SELECT u.org_id, u.parent_id, s.ui_template FROM %i u LEFT JOIN %i s ON s.unit_id = u.id WHERE u.id = %d FOR UPDATE', Db::table( 'org_units' ), Db::table( 'org_unit_settings' ), $unit_id );
				if ( null === $row || (int) $row['org_id'] !== $org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( 0 === (int) $row['parent_id'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
				}
				$old = (string) ( $row['ui_template'] ?? '' );
				if ( $old === $key ) {
					return $old;
				}
				if ( '' === $key ) {
					Db::query( 'DELETE FROM %i WHERE unit_id = %d', Db::table( 'org_unit_settings' ), $unit_id );
				} else {
					Db::query( 'INSERT INTO %i (unit_id, org_id, ui_template, updated_at) VALUES (%d, %d, %s, %s) ON DUPLICATE KEY UPDATE ui_template = VALUES(ui_template), updated_at = VALUES(updated_at)', Db::table( 'org_unit_settings' ), $unit_id, $org_id, $key, \RoosterLMS\Data\Transaction::now() );
				}
				unset( $this->by_org[ $org_id ] );
				return $old;
			}
		);
	}

	public function forget(): void {
		$this->by_org = array();
	}

	private static function not_built(): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_built' ) );
	}
}

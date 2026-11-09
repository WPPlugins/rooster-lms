<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class UnitActions {

	public const ACTIONS = array(
		'rooster_lms_unit_restore' => 'restore',
		'rooster_lms_unit_delete'  => 'delete',
		'rooster_lms_units_bulk'   => 'bulk',
	);

	public const REASONS = array(
		'parent_archived' => 'unit_parent_archived',
		'depth'           => 'unit_too_deep',
		'level'           => 'unit_pool_refused',
		'pool'            => 'unit_pool_nested',
		'type'            => 'unit_type_invalid',
	);

	public function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
	}

	public function restore(): void {
		$id     = AdminPost::verify( 'rooster_lms_unit_restore', AdminModule::ORGS_CAP );
		$back   = AdminPost::back( self::tab_of( $id ) );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::org_units()->restore( $id, AdminPost::actor(), Request::posted_int( 'type_id' ) );
				return 'object_restored';
			},
			Notices::in_mode( self::REASONS, self::type_mode_of( $id ) )
		);
		AdminPost::redirect( $back, $result[0], $result[1] );
	}

	private static function type_mode_of( int $unit_id ): bool {
		$unit = Services::org_unit_repo()->get( $unit_id );
		return null !== $unit && (bool) Services::org_repo()->get( $unit->org_id )?->settings->type_mode();
	}

	public function delete(): void {
		RowHandlers::delete(
			'rooster_lms_unit_delete',
			AdminModule::ORGS_CAP,
			static fn( int $id ) => Services::org_units()->delete( $id, AdminPost::actor() ),
			static fn( int $id ): string => self::tab_of( $id ),
			static fn( int $id ): string => self::archivable( $id ) ? 'rooster_lms_unit_archive' : '',
			self::REASONS
		);
	}

	public function bulk(): void {
		$actor   = AdminPost::actor();
		$service = Services::org_units();
		$typed   = false;
		RowHandlers::bulk(
			'rooster_lms_units_bulk',
			AdminModule::ORGS_CAP,
			array(
				Bulk::ARCHIVE => static fn( int $id ) => $service->archive( $id, $actor ),
				Bulk::RESTORE => static fn( int $id ) => $service->restore( $id, $actor ),
				Bulk::DELETE  => static fn( int $id ) => $service->delete( $id, $actor ),
			),
			AdminModule::page_url( AdminModule::ORGS_SLUG ),
			static function ( array $ids ) use ( &$typed ): void {
				$typed = self::type_mode_of( (int) ( $ids[0] ?? 0 ) );
			},
			static fn( int $id ): string => (string) Services::org_unit_repo()->get( $id )?->name,
			array(
				'parent_archived' => static fn(): string => __( 'the unit above it is archived', 'rooster-lms' ),
				'has_children'    => static fn(): string => __( 'it has units below it', 'rooster-lms' ),
				'level'           => static function () use ( &$typed ): string {
					return (string) ( Notices::get( $typed ? 'unit_pool_refused_type' : 'unit_pool_refused' )['message'] ?? '' );
				},
			) + self::REASONS,
			static fn( int $id ): bool => self::archivable( $id )
		);
	}

	private static function archivable( int $id ): bool {
		return true === Services::org_unit_repo()->get( $id )?->is_active();
	}

	public static function tab_of( int $unit_id ): string {
		$unit = Services::org_unit_repo()->get( $unit_id );
		if ( null === $unit ) {
			return AdminModule::page_url( AdminModule::ORGS_SLUG );
		}
		return AdminModule::page_url(
			AdminModule::ORGS_SLUG,
			array(
				'action' => 'edit',
				'org'    => $unit->org_id,
				'tab'    => 'structure',
			)
		);
	}
}
